<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Tools;

use CarmeloSantana\PHPAgents\Mcp\Server\CallContext;
use CarmeloSantana\PHPAgents\Mcp\Server\Tool;
use CarmeloSantana\PHPAgents\Mcp\Server\ToolError;
use CarmeloSantana\PHPAgents\Mcp\Server\ToolRegistry;
use Kanboard\Plugin\McpServer\Mcp\ProcedureCaller;

final class Folded
{
    public static function register(ToolRegistry $registry, ProcedureCaller $caller, FoldSpec $spec): void
    {
        $annotations = ['destructiveHint' => false];
        if (str_ends_with($spec->name, '_read')) {
            $annotations['readOnlyHint'] = true;
        }

        $registry->add(new Tool(
            $spec->name,
            $spec->description,
            $spec->inputSchema(),
            static function (array $args, CallContext $context) use ($spec, $caller): mixed {
                $action = $args['action'];
                [$target, $required, $optional, $renames] = $spec->actions[$action];

                foreach ($required as $argument) {
                    if (!array_key_exists($argument, $args)) {
                        throw new ToolError("$action requires $argument", -32602);
                    }
                }

                $params = [];
                foreach (array_merge($required, $optional) as $argument) {
                    if (array_key_exists($argument, $args)) {
                        $params[$renames[$argument] ?? $argument] = $args[$argument];
                    }
                }

                return is_string($target) ? $caller->call($target, $params) : $target($params, $context);
            },
            annotations: $annotations + $spec->annotations,
            profiles: $spec->profiles,
        ));
    }
}
