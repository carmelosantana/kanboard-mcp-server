<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Mcp;

use BadFunctionCallException;
use CarmeloSantana\PHPAgents\Mcp\Server\ToolError;
use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use JsonRPC\Exception\ResponseException;
use Pimple\Container;

final class ProcedureCaller
{
    // Kanboard's ID columns are 32-bit INTEGER on MySQL and Postgres (SQLite stores 64 bits).
    private const ID_MIN = -2147483648;
    private const ID_MAX = 2147483647;
    /** A read must name one of these verbs; unknown verbs fail closed. */
    private const READ_VERBS = ['get', 'list', 'search', 'has', 'is'];
    private const WRITE_VERBS = [
        'create', 'update', 'remove', 'delete', 'add', 'save', 'set', 'move', 'open', 'close',
        'enable', 'disable', 'change', 'duplicate', 'assign', 'claim', 'send', 'reserve', 'release',
        'import', 'publish', 'share', 'apply', 'reorder', 'purge', 'clear', 'destroy', 'drop',
        'upload', 'register', 'lock', 'unlock', 'mark', 'submit', 'reply', 'post', 'archive', 'restore',
        'promote', 'convert', 'toggle', 'revoke', 'grant', 'reset', 'cancel', 'approve', 'reject',
        'invite', 'merge', 'start', 'stop',
    ];

    public function __construct(private readonly Container $container)
    {
    }

    public function call(string $procedure, array $params): mixed
    {
        // Kanboard skips procedure authorization for the app token's anonymous session.
        if (!$this->container['userSession']->isLogged()) {
            throw new ToolError('not authenticated');
        }
        if (($this->container['mcpServerTokenScope'] ?? 'write') !== 'write' && !self::isReadProcedure($procedure)) {
            throw new ToolError('read-only token');
        }
        self::guardIds($params);

        try {
            $result = $this->container['api']->getProcedureHandler()->executeProcedure($procedure, $params);
        } catch (AccessDeniedException $error) {
            throw new ToolError('Access denied', previous: $error);
        } catch (ResponseException $error) {
            throw new ToolError($error->getMessage(), $error->getCode(), $error->getData(), $error);
        } catch (InvalidArgumentException | BadFunctionCallException $error) {
            throw new ToolError($procedure . ': ' . $error->getMessage(), previous: $error);
        }

        if ($result === false) {
            throw new ToolError($procedure . ' returned false');
        }

        return $result;
    }

    public static function isReadProcedure(string $procedure): bool
    {
        $words = array_map(strtolower(...), preg_split('/_+|(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', $procedure));
        return array_intersect($words, self::READ_VERBS) !== [] && array_intersect($words, self::WRITE_VERBS) === [];
    }

    /**
     * Denies an ID no Kanboard record can have, as for any missing record. MySQL and Postgres raise an SQL error
     * for an out-of-range INTEGER, which would otherwise surface as "tool failed" instead of the uniform denial.
     */
    public static function guardIds(array $params): void
    {
        foreach ($params as $key => $value) {
            if (in_array($key, ['id', 'ids'], true) || str_ends_with((string) $key, '_id') || str_ends_with((string) $key, '_ids')) {
                self::guardIdValue($value);
            }
        }
    }

    private static function guardIdValue(mixed $value): void
    {
        if (is_array($value)) {
            foreach ($value as $id) {
                self::guardIdValue($id);
            }
        } elseif (is_numeric($value) && ($value < self::ID_MIN || $value > self::ID_MAX)) {
            throw new ToolError('Access denied');
        }
    }
}
