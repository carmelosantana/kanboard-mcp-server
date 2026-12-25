<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Tools;

use McpServerVendor\PHPAgents\Mcp\Server\CallContext;
use McpServerVendor\PHPAgents\Mcp\Server\ToolError;
use McpServerVendor\PHPAgents\Mcp\Server\ToolRegistry;
use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use JsonRPC\Exception\ResponseException;
use Kanboard\Plugin\McpServer\Mcp\ProcedureCaller;
use Kanboard\Plugin\McpServer\Ops\FailureLog;
use Pimple\Container;
use Pimple\Exception\UnknownIdentifierException;
use Psr\Log\LoggerInterface;
use stdClass;

final class Providers
{
    private const RESERVED_CHAT_NAMES = ['chat_read', 'chat_write', 'send_message', 'read_inbox'];
    // Vault's agent procedures return or take secrets under owner grants. No manifest may put them behind a tool.
    private const VAULT_PROCEDURES = ['getvaultentries', 'getvaultsecret', 'createvaultentry', 'updatevaultentry'];
    // Codex strips every argument description from a larger schema.
    private const SCHEMA_BYTES = 5000;

    public static function register(ToolRegistry $registry, ProcedureCaller $caller, Container $container): void
    {
        if (!isset($container['pluginLoader'])) {
            return;
        }
        $write = ($container['mcpServerTokenScope'] ?? 'write') === 'write';
        // Read by whoami and the settings page, so a missing tool can be explained without Kanboard's log.
        $refusals = [];

        foreach ($container['pluginLoader']->getPlugins() as $plugin => $instance) {
            $root = PLUGINS_DIR . '/' . $plugin;
            $file = is_file($root . '/mcp-tools.json') ? $root . '/mcp-tools.json' : $root . '/docs/mcp-tools.json';
            if (!is_file($file)) {
                continue;
            }

            try {
                if (method_exists($instance, 'isMcpProviderEnabled') && $instance->isMcpProviderEnabled() !== true) {
                    continue;
                }
                $json = @file_get_contents($file);
                if ($json === false) {
                    throw new ManifestError('could not read manifest');
                }
                $manifest = json_decode($json, flags: JSON_THROW_ON_ERROR);
                $handlers = method_exists($instance, 'getMcpHandlers') ? $instance->getMcpHandlers() : [];
                [$specs, $refused] = self::specs($manifest, $registry, $caller, $handlers, $container['logger'], $plugin);
                $enabled = static fn (string $tool): bool => !method_exists($instance, 'isMcpToolEnabled') || $instance->isMcpToolEnabled($tool) === true;
                // A read-only token gets only the local reads that opt in. The controller filters by readOnlyHint too.
                $specs = array_filter($specs, static fn (FoldSpec $spec): bool => ($write || $spec->readTokens) && $enabled($spec->name));
                $refused = array_filter($refused, $enabled, ARRAY_FILTER_USE_KEY);
            } catch (\Throwable $error) {
                $container['logger']->warning("McpServer refused provider $plugin: " . $error->getMessage());
                $refusals[] = ['plugin' => $plugin, 'tool' => null, 'reason' => self::reason($error)];
                continue;
            }
            foreach ($refused as $tool => $refusal) {
                $container['logger']->warning("McpServer refused $plugin tool $tool: " . $refusal['reason']);
                $refusals[] = ['plugin' => $plugin, 'tool' => $tool] + $refusal;
            }

            // Validate the entire manifest before adding any tools.
            foreach ($specs as $spec) {
                Folded::register($registry, $caller, $spec);
                $bytes = strlen(json_encode($spec->inputSchema(), JSON_THROW_ON_ERROR));
                if ($bytes > self::SCHEMA_BYTES) {
                    $container['logger']->warning("McpServer: $plugin tool $spec->name publishes a $bytes-byte input schema. "
                        . 'Some clients drop its argument descriptions above ' . self::SCHEMA_BYTES . ' bytes.');
                }
            }
        }
        $container['mcpServerRefusals'] = $refusals;
    }

    /**
     * The refusals one credential may read: tools it would have been offered. A reason for a whole manifest can name
     * other tools, so it stays on the settings page and in the log.
     *
     * @return list<array{plugin: string, tool: ?string, reason: string}>
     */
    public static function refusalsFor(Container $container, string $profile): array
    {
        $write = ($container['mcpServerTokenScope'] ?? 'write') === 'write';
        $visible = [];
        foreach ($container['mcpServerRefusals'] ?? [] as $refusal) {
            if ($refusal['tool'] === null) {
                if ($write) {
                    $visible[] = ['reason' => 'an administrator can read why under Settings > MCP Server'] + $refusal;
                }
            } elseif (($write || $refusal['readTokens']) && in_array($profile, $refusal['profiles'], true)) {
                $visible[] = $refusal;
            }
        }

        return array_map(static fn (array $refusal): array => [
            'plugin' => $refusal['plugin'], 'tool' => $refusal['tool'], 'reason' => $refusal['reason'],
        ], $visible);
    }

    /**
     * What this server would refuse in a manifest, for a plugin's own tests. An empty list means every tool loads.
     * Names already taken by a built-in tool or another plugin show up only on a running server.
     *
     * @param mixed $manifest mcp-tools.json, decoded to objects
     * @param array<string, \Closure> $handlers
     * @return list<array{tool: ?string, reason: string}>
     */
    public static function check(mixed $manifest, array $handlers, Container $container): array
    {
        require_once __DIR__ . '/../vendor-mcp-server/autoload.php';
        try {
            [, $refused] = self::specs($manifest, new ToolRegistry(), new ProcedureCaller($container), $handlers, $container['logger'], 'check');
        } catch (ManifestError $error) {
            return [['tool' => null, 'reason' => $error->getMessage()]];
        }

        return array_map(static fn (string $tool): array => ['tool' => $tool, 'reason' => $refused[$tool]['reason']], array_keys($refused));
    }

    /** A plugin's own exception can quote paths or settings, so only the log has it. */
    private static function reason(\Throwable $error): string
    {
        return match (true) {
            $error instanceof ManifestError => $error->getMessage(),
            $error instanceof \JsonException => 'mcp-tools.json is not valid JSON',
            default => "could not be loaded, see Kanboard's log",
        };
    }

    /**
     * An unsupported argument schema costs only its own tool. Any other broken rule refuses the whole manifest.
     *
     * @return array{array<string, FoldSpec>, array<string, array{reason: string, profiles: list<string>, readTokens: bool}>} Tools, and refused ones, by name
     */
    private static function specs(
        mixed $manifest,
        ToolRegistry $registry,
        ProcedureCaller $caller,
        array $handlers,
        LoggerInterface $logger,
        string $plugin,
    ): array
    {
        if (!$manifest instanceof stdClass
            || !self::nonemptyString($manifest->plugin ?? null)
            || !self::nonemptyString($manifest->version ?? null)
            || !is_array($manifest->tools ?? null) || $manifest->tools === []
            || !($manifest->errors ?? null) instanceof stdClass) {
            throw new ManifestError('invalid manifest metadata, tools or errors');
        }

        $errors = (array) $manifest->errors;
        foreach ($errors as $code => $error) {
            if (!preg_match('/^-?\d+$/D', (string) $code)
                || !$error instanceof stdClass
                || !self::nonemptyString($error->message ?? null)
                || !self::identifiers($error->data ?? null)) {
                throw new ManifestError('invalid error declaration');
            }
        }

        $specs = [];
        $refused = [];
        foreach ($manifest->tools as $tool) {
            if (!$tool instanceof stdClass
                || !self::nonemptyString($tool->name ?? null)
                || !preg_match('/^[A-Za-z0-9_.-]{1,128}$/D', $tool->name)
                || !self::nonemptyString($tool->description ?? null)
                || !($tool->annotations ?? null) instanceof stdClass
                || array_any((array) $tool->annotations, static fn (mixed $value): bool => !is_bool($value))
                || !is_array($tool->actions ?? null) || $tool->actions === []) {
                throw new ManifestError('invalid grouped tool declaration');
            }

            $name = $tool->name;
            if (in_array($name, self::RESERVED_CHAT_NAMES, true)) {
                throw new ManifestError("tool name $name is reserved");
            }
            if ($registry->find($name) !== null || isset($specs[$name]) || isset($refused[$name])) {
                throw new ManifestError("tool name $name is already registered");
            }
            $confirm = self::confirmedArgument($tool);
            $readTokens = self::readTokens($tool);
            if (property_exists($tool, 'title') && (!self::nonemptyString($tool->title)
                || !preg_match('/^[^\p{Cc}\p{Zl}\p{Zp}]{1,64}$/Du', $tool->title))) {
                throw new ManifestError('a title is one line of at most 64 characters');
            }

            $profiles = property_exists($tool, 'profiles') ? $tool->profiles : ['full'];
            if (!self::identifiers($profiles) || $profiles === [] || array_diff($profiles, ['full', 'core', 'admin'])) {
                throw new ManifestError('invalid tool profiles');
            }

            $actions = self::actions($tool->actions, $errors, $caller, $handlers, $confirm, $logger, "$plugin $name");
            $schemas = [];
            foreach ((array) ($tool->argumentSchemas ?? []) as $key => $schema) {
                try {
                    $schemas[$key] = ArgumentSchema::parse($schema);
                } catch (ManifestError $error) {
                    $refused[$name] = ['reason' => "argument $key: " . $error->getMessage(), 'profiles' => $profiles, 'readTokens' => $readTokens];
                    continue 2;
                }
            }
            if ($confirm !== null && in_array($schemas[$confirm]['type'] ?? null, ['boolean', 'array', 'object'], true)) {
                throw new ManifestError('confirm must name a string or number argument');
            }
            $specs[$name] = new FoldSpec($name, $tool->description, $actions, $schemas, annotations: (array) $tool->annotations, profiles: $profiles, readTokens: $readTokens, confirm: $confirm, title: $tool->title ?? null);
        }

        return [$specs, $refused];
    }

    private static function actions(
        array $declarations,
        array $errors,
        ProcedureCaller $caller,
        array $handlers,
        ?string $confirm,
        LoggerInterface $logger,
        string $label,
    ): array
    {
        $actions = [];
        foreach ($declarations as $action) {
            if (!$action instanceof stdClass
                || !self::identifier($action->name ?? null)
                || isset($action->procedure) === isset($action->handler)
                || !self::identifier($action->procedure ?? $action->handler ?? null)
                || isset($actions[$action->name])) {
                throw new ManifestError('invalid or duplicate action name or procedure');
            }
            self::refuseDestructive($action);
            // Normalize camelCase and acronym boundaries so the same check covers snake_case.
            $words = preg_replace('/(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', '_', [$action->name, $action->procedure ?? '']);
            // A confirmed tool may name its actions and handlers freely. Core's delete procedures stay with the
            // built-in delete tool, which checks ownership where they do not. PHP resolves a procedure's method in
            // any case, so RemoveTask is removeTask.
            if (($confirm === null && preg_grep('/(?:^|_)(?:delete|remove|purge|clear|destroy|drop)(?:$|_)/i', $words))
                || ($confirm === null && preg_match('/^(?:delete|remove)(?:$|_|[A-Z])/', $action->handler ?? ''))
                || preg_match('/^(?:delete|remove)/i', $action->procedure ?? '')) {
                throw new ManifestError('destructive actions belong in delete');
            }

            $required = $action->params->required ?? null;
            $optional = $action->params->optional ?? null;
            if (!self::identifiers($required) || !self::identifiers($optional)
                || array_intersect($required, $optional) || in_array('action', [...$required, ...$optional], true)) {
                throw new ManifestError('invalid or overlapping action parameters');
            }
            if ($confirm !== null && (!in_array($confirm, $required, true) || in_array('confirm', [...$required, ...$optional], true))) {
                throw new ManifestError("every action must require $confirm, and confirm is added by the server");
            }
            if (!is_array($action->errors ?? null) || array_any(
                $action->errors, static fn (mixed $code): bool => !is_int($code) || !isset($errors[$code]),
            )) {
                throw new ManifestError('invalid action error reference');
            }

            if (isset($action->handler)) {
                $handler = $handlers[$action->handler] ?? null;
                if (!$handler instanceof \Closure || $action->errors !== []) {
                    throw new ManifestError('invalid local handler');
                }
                $actions[$action->name] = [self::guarded($handler, $logger, "$label $action->name"), $required, $optional, []];
                continue;
            }
            $procedure = $action->procedure;
            if (in_array(strtolower($procedure), self::VAULT_PROCEDURES, true)) {
                throw new ManifestError("Vault's $procedure is not available to provider tools");
            }
            $allowedCodes = $action->errors;
            $target = static function (array $args) use ($caller, $procedure, $allowedCodes): mixed {
                try {
                    return $caller->call($procedure, $args);
                } catch (ToolError $error) {
                    if ($error->getPrevious() instanceof ResponseException && !in_array($error->errorCode, $allowedCodes, true)) {
                        throw new ToolError('tool failed', previous: $error);
                    }
                    throw $error;
                }
            };
            $actions[$action->name] = [$target, $required, $optional, []];
        }

        return $actions;
    }

    /**
     * Whether read-only tokens may call the tool. Procedures never qualify: a plugin's own procedures are not
     * on the reviewed read list in ProcedureCaller.
     */
    private static function readTokens(stdClass $tool): bool
    {
        if (!property_exists($tool, 'readTokens') || $tool->readTokens === false) {
            return false;
        }
        if ($tool->readTokens !== true || ($tool->annotations->readOnlyHint ?? false) !== true
            || array_any($tool->actions, static fn (mixed $action): bool => !isset($action->handler) || isset($action->procedure))) {
            throw new ManifestError('readTokens needs readOnlyHint true and only local handlers');
        }

        return true;
    }

    /** Turns a local handler's exceptions into what its caller may see. A ToolError already is that. */
    private static function guarded(\Closure $handler, LoggerInterface $logger, string $label): \Closure
    {
        return static function (array $args, CallContext $context) use ($handler, $logger, $label): mixed {
            try {
                return $handler($args, $context);
            } catch (ToolError $error) {
                throw $error;
            } catch (AccessDeniedException $error) {
                throw new ToolError('Access denied', previous: $error);
            } catch (\Throwable $error) {
                // Pimple reports a missing service as an InvalidArgumentException: a bug, not the caller's input.
                if ($error instanceof InvalidArgumentException && !$error instanceof UnknownIdentifierException) {
                    throw new ToolError($error->getMessage(), -32602, previous: $error);
                }
                FailureLog::write($logger, $label, $error);
                throw new ToolError('tool failed', previous: $error);
            }
        };
    }

    /** The argument a destructive tool's caller must repeat as `confirm`, or null for any other tool. */
    private static function confirmedArgument(stdClass $tool): ?string
    {
        if (($tool->annotations->destructiveHint ?? false) !== true) {
            self::refuseDestructive($tool);
            if (property_exists($tool, 'confirm')) {
                throw new ManifestError('confirm needs destructiveHint true');
            }
            return null;
        }
        if (($tool->annotations->readOnlyHint ?? false) !== false) {
            throw new ManifestError('a destructive tool cannot be read-only');
        }
        $confirm = $tool->confirm ?? null;
        if (!self::identifier($confirm) || in_array($confirm, ['action', 'confirm'], true)) {
            throw new ManifestError('destructive tools need confirm to name a required argument');
        }

        return $confirm;
    }

    private static function refuseDestructive(stdClass $declaration): void
    {
        if (($declaration->annotations->destructiveHint ?? false)
            || ($declaration->destructiveHint ?? false)
            || ($declaration->destructive ?? false)) {
            throw new ManifestError('destructive actions belong in delete');
        }
    }

    private static function nonemptyString(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '';
    }

    private static function identifier(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $value) === 1;
    }

    private static function identifiers(mixed $value): bool
    {
        return is_array($value)
            && array_all($value, self::identifier(...))
            && count($value) === count(array_unique($value));
    }
}
