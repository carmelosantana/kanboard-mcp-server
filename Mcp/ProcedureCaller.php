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
    public function __construct(private readonly Container $container)
    {
    }

    public function call(string $procedure, array $params): mixed
    {
        // Kanboard skips procedure authorization for the app token's anonymous session.
        if (!$this->container['userSession']->isLogged()) {
            throw new ToolError('not authenticated');
        }

        try {
            $result = $this->container['api']->getProcedureHandler()->executeProcedure($procedure, $params);
        } catch (AccessDeniedException $error) {
            throw new ToolError('Access denied: ' . $error->getMessage(), previous: $error);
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
}
