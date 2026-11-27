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

    public function __construct(private readonly Container $container)
    {
    }

    public function call(string $procedure, array $params): mixed
    {
        // Kanboard skips procedure authorization for the app token's anonymous session.
        if (!$this->container['userSession']->isLogged()) {
            throw new ToolError('not authenticated');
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
