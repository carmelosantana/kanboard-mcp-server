<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Tools;

use CarmeloSantana\PHPAgents\Mcp\Server\ToolRegistry;
use InvalidArgumentException;
use JsonException;
use Kanboard\Plugin\McpServer\Mcp\ProcedureCaller;
use Kanboard\Plugin\McpServer\Mcp\Scrub;
use Pimple\Container;
use stdClass;

final class Providers
{
    public static function register(ToolRegistry $registry, ProcedureCaller $caller, Container $container): void
    {
        if (!isset($container['pluginLoader'])) {
            return;
        }

        foreach (array_keys($container['pluginLoader']->getPlugins()) as $plugin) {
            $file = PLUGINS_DIR . '/' . $plugin . '/docs/mcp-tools.json';
            if (!is_file($file)) {
                continue;
            }

            try {
                $json = @file_get_contents($file);
                if ($json === false) {
                    throw new InvalidArgumentException('could not read manifest');
                }
                $manifest = json_decode($json, flags: JSON_THROW_ON_ERROR);
                $specs = self::specs($manifest, $registry, $caller);
            } catch (InvalidArgumentException | JsonException $error) {
                $container['logger']->warning("McpServer refused provider $plugin: " . $error->getMessage());
                continue;
            }

            // Validate the entire manifest before adding any tools.
            foreach ($specs as $spec) {
                Folded::register($registry, $caller, $spec);
            }
        }
    }

    /** @return list<FoldSpec> */
    private static function specs(mixed $manifest, ToolRegistry $registry, ProcedureCaller $caller): array
    {
        if (!$manifest instanceof stdClass
            || !self::nonemptyString($manifest->plugin ?? null)
            || !self::nonemptyString($manifest->version ?? null)
            || !is_array($manifest->tools ?? null) || $manifest->tools === []
            || !($manifest->errors ?? null) instanceof stdClass) {
            throw new InvalidArgumentException('invalid manifest metadata, tools or errors');
        }

        $errors = (array) $manifest->errors;
        foreach ($errors as $code => $error) {
            if (!preg_match('/^-?\d+$/D', (string) $code)
                || !$error instanceof stdClass
                || !self::nonemptyString($error->message ?? null)
                || !self::identifiers($error->data ?? null)) {
                throw new InvalidArgumentException('invalid error declaration');
            }
        }

        $specs = [];
        foreach ($manifest->tools as $tool) {
            if (!$tool instanceof stdClass
                || !self::nonemptyString($tool->name ?? null)
                || !preg_match('/^[A-Za-z0-9_.-]{1,128}$/D', $tool->name)
                || !self::nonemptyString($tool->description ?? null)
                || !($tool->annotations ?? null) instanceof stdClass
                || array_any((array) $tool->annotations, static fn (mixed $value): bool => !is_bool($value))
                || !is_array($tool->actions ?? null) || $tool->actions === []) {
                throw new InvalidArgumentException('invalid grouped tool declaration');
            }

            $name = $tool->name;
            if ($registry->find($name) !== null || isset($specs[$name])) {
                throw new InvalidArgumentException("tool name $name is already registered");
            }
            self::refuseDestructive($tool);

            $profiles = property_exists($tool, 'profiles') ? $tool->profiles : ['full'];
            if (!self::identifiers($profiles) || $profiles === [] || array_diff($profiles, ['full', 'core', 'admin'])) {
                throw new InvalidArgumentException('invalid tool profiles');
            }

            $actions = self::actions($tool->actions, $errors, $caller, str_ends_with($name, '_read'));
            $specs[$name] = new FoldSpec($name, $tool->description, $actions, annotations: (array) $tool->annotations, profiles: $profiles);
        }

        return array_values($specs);
    }

    private static function actions(array $declarations, array $errors, ProcedureCaller $caller, bool $scrubbedByFold): array
    {
        $actions = [];
        foreach ($declarations as $action) {
            if (!$action instanceof stdClass
                || !self::identifier($action->name ?? null)
                || !self::identifier($action->procedure ?? null)
                || isset($actions[$action->name])) {
                throw new InvalidArgumentException('invalid or duplicate action name or procedure');
            }
            self::refuseDestructive($action);
            if (preg_match('/(?:^|_)(?:delete|remove)(?:$|_|[A-Z])/', $action->name)
                || preg_match('/^(?:delete|remove)(?:$|_|[A-Z])/', $action->procedure)) {
                throw new InvalidArgumentException('destructive actions belong in delete');
            }

            $required = $action->params->required ?? null;
            $optional = $action->params->optional ?? null;
            if (!self::identifiers($required) || !self::identifiers($optional)
                || array_intersect($required, $optional) || in_array('action', [...$required, ...$optional], true)) {
                throw new InvalidArgumentException('invalid or overlapping action parameters');
            }
            if (!is_array($action->errors ?? null) || array_any(
                $action->errors, static fn (mixed $code): bool => !is_int($code) || !isset($errors[$code]),
            )) {
                throw new InvalidArgumentException('invalid action error reference');
            }

            $procedure = $action->procedure;
            $target = $scrubbedByFold ? $procedure : static fn (array $args): mixed => Scrub::secrets($caller->call($procedure, $args));
            $actions[$action->name] = [$target, $required, $optional, []];
        }

        return $actions;
    }

    private static function refuseDestructive(stdClass $declaration): void
    {
        if (($declaration->annotations->destructiveHint ?? false)
            || ($declaration->destructiveHint ?? false)
            || ($declaration->destructive ?? false)) {
            throw new InvalidArgumentException('destructive actions belong in delete');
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
