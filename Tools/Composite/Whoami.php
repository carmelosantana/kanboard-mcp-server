<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Tools\Composite;

use McpServerVendor\PHPAgents\Mcp\Server\CallContext;
use McpServerVendor\PHPAgents\Mcp\Server\Tool;
use McpServerVendor\PHPAgents\Mcp\Server\ToolRegistry;
use Kanboard\Plugin\Agents\Model\AgentTable;
use Kanboard\Plugin\McpServer\Mcp\ProcedureCaller;
use Kanboard\Plugin\McpServer\Mcp\Scrub;
use Kanboard\Plugin\McpServer\Plugin;
use Kanboard\Plugin\McpServer\Tools\Providers;
use PicoDb\SQLException;
use Pimple\Container;

final class Whoami
{
    public static function register(ToolRegistry $registry, ProcedureCaller $caller, Container $container): void
    {
        $registry->add(new Tool(
            'whoami',
            'Show who you are on Kanboard: your user, application and project roles, token or machine key, '
                . 'agent roster entry, the server versions, and any plugin tools this server refused to load. Use it to check the account before writing. For the '
                . 'user profile alone, use get_me.',
            ['type' => 'object', 'properties' => (object) []],
            static function (array $args, CallContext $context) use ($caller, $container): array {
                $user = $caller->call('getMe', []);
                $userId = (int) $user['id'];
                $projectRoles = [];
                foreach ($caller->call('getMyProjectsList', []) as $projectId => $name) {
                    $projectRoles[$projectId] = $caller->call('getProjectUserRole', [
                        'project_id' => (int) $projectId, 'user_id' => $userId,
                    ]);
                }

                $refused = Providers::refusalsFor($container, $context->profile);

                return [
                    'user' => Scrub::secrets($user),
                    'credential' => self::credential($container),
                    'roles' => ['application' => $user['role'], 'projects' => (object) $projectRoles],
                    'agent' => self::agent($container, $userId),
                    'kanboard_version' => $caller->call('getVersion', []),
                    'server_version' => Plugin::VERSION,
                ] + ($refused === [] ? [] : ['refused_tools' => $refused]);
            },
            annotations: ['readOnlyHint' => true, 'destructiveHint' => false],
            profiles: ['full', 'core', 'admin'],
        ));
    }

    private static function credential(Container $container): ?array
    {
        $machine = $container['mcpServerMachineKey'] ?? null;
        if ($machine !== null) {
            return [
                'id' => $machine['id'],
                'scope' => $machine['scope'],
                'type' => 'machine',
                'name' => $machine['name'],
                'expires_at' => $machine['expires_at'],
                'agents' => $machine['agents'],
            ];
        }
        return isset($container['mcpServerTokenId']) ? [
            'id' => $container['mcpServerTokenId'],
            'scope' => $container['mcpServerTokenScope'],
            'type' => 'token',
        ] : null;
    }

    public static function agent(Container $container, int $userId): ?array
    {
        if (!class_exists(AgentTable::class)) {
            return null;
        }
        // The roster API is admin-only. Look up only the authenticated caller through the Agents model.
        try {
            $row = (new AgentTable($container))->getByAgent($userId);
        } catch (SQLException $error) {
            // The class can load when Agents has not been migrated.
            return null;
        }

        return $row === null ? null : [
            'agent_user_id' => (int) $row['agent_user_id'],
            'owner_user_id' => (int) $row['owner_user_id'],
            'kind' => $row['kind'],
        ];
    }
}
