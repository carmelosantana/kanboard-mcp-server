<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Tools\Composite;

use McpServerVendor\PHPAgents\Mcp\Server\Tool;
use McpServerVendor\PHPAgents\Mcp\Server\ToolError;
use McpServerVendor\PHPAgents\Mcp\Server\ToolRegistry;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\McpServer\Mcp\ProcedureCaller;
use Pimple\Container;

final class CreateBoard
{
    private const COLUMNS = [
        'Ideas' => ['Idea'],
        'Backlog' => ['To Do', 'Todo'],
        'Ready' => ['Ready to Plan', 'Ready to Build'],
        'In progress' => ['Work in progress', 'In Progress', 'Doing', 'WIP'],
        'Done' => ['Complete', 'Completed', 'Closed'],
    ];
    private const TAGS = ['blocked', 'needs-info', 'wontfix', 'hold'];

    public static function register(ToolRegistry $registry, ProcedureCaller $caller, Container $container): void
    {
        $registry->add(new Tool(
            'create_board',
            'Create or onboard a board as the calling agent and hand ownership to the designated owner. Requires application manager access.',
            [
                'type' => 'object',
                'properties' => [
                    'name' => ['type' => 'string'],
                    'identifier' => ['type' => 'string', 'description' => 'Alphanumeric identifier. Defaults to the name stripped of punctuation and spaces.'],
                    'description' => ['type' => 'string'],
                    'owner_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Defaults to the owner listed in the calling agent’s roster entry.'],
                ],
                'required' => ['name'],
            ],
            static fn (array $args) => self::create($caller, $container, $args),
            annotations: ['destructiveHint' => false, 'idempotentHint' => true],
            profiles: ['full', 'admin'],
        ));
    }

    private static function create(ProcedureCaller $caller, Container $container, array $args): array
    {
        $name = $args['name'];
        $identifier = strtoupper($args['identifier'] ?? '');
        if ($identifier === '') {
            $identifier = preg_replace('/[^A-Z0-9]/', '', strtoupper($name));
        }
        if (trim($name) === '' || preg_match('/\A[A-Z0-9]{1,50}\z/', $identifier) !== 1) {
            throw new ToolError('A board needs a name and an alphanumeric identifier of 1 to 50 characters');
        }

        $agentId = (int) $caller->call('getMe', [])['id'];
        $agent = Whoami::agent($container, $agentId);
        if ($agent === null) {
            throw new ToolError('Board creation requires a caller registered in Agents');
        }
        $ownerId = (int) ($args['owner_id'] ?? $agent['owner_user_id']);

        $existing = self::lookup($caller, $container, 'getProjectByIdentifier', 'getByIdentifier', compact('identifier'));
        if ($existing !== null && $existing['name'] !== $name) {
            throw new ToolError('The board identifier is already in use by a different board');
        }
        $existing ??= self::lookup($caller, $container, 'getProjectByName', 'getByName', compact('name'));
        if ($existing === null) {
            $parameters = compact('name', 'identifier');
            if (($args['description'] ?? '') !== '') {
                $parameters['description'] = $args['description'];
            }
            $projectId = (int) $caller->call('createProject', $parameters);
            if ($projectId < 1) {
                throw new ToolError('Could not create the board');
            }
        } else {
            $projectId = (int) $existing['id'];
        }

        $project = ['project_id' => $projectId];
        self::onboard($caller, $project, $agentId, $ownerId);

        // Only finish a handoff on a board the caller still owns.
        $current = $caller->call('getProjectById', $project);
        if ((int) $current['owner_id'] === $agentId && $ownerId !== $agentId) {
            $caller->call('updateProject', $project + ['owner_id' => $ownerId]);
        }

        return $project;
    }

    private static function lookup(
        ProcedureCaller $caller,
        Container $container,
        string $procedure,
        string $modelMethod,
        array $args,
    ): ?array {
        try {
            return $caller->call($procedure, $args);
        } catch (ToolError $error) {
            if ($error->getMessage() !== "$procedure returned false") {
                throw $error;
            }
            // Some Kanboard versions return false both for missing boards and for denied lookups.
            // The direct model lookup only lets us fail closed. The row is never returned.
            if ($container['projectModel']->$modelMethod(reset($args))) {
                throw new ToolError('Access denied');
            }
            return null;
        }
    }

    private static function onboard(ProcedureCaller $caller, array $project, int $agentId, int $ownerId): void
    {
        $columns = $caller->call('getColumns', $project);
        $exact = array_column($columns, null, 'title');
        $aliases = [];
        foreach ($columns as $column) {
            $aliases[strtolower($column['title'])] ??= $column;
        }
        $order = [];
        foreach (self::COLUMNS as $title => $alternateNames) {
            $column = $exact[$title] ?? null;
            if ($column === null) {
                foreach ($alternateNames as $alias) {
                    $column = $aliases[strtolower($alias)] ?? null;
                    if ($column !== null) {
                        break;
                    }
                }

                if ($column === null) {
                    $order[] = (int) $caller->call('addColumn', $project + ['title' => $title]);
                    continue;
                }
                $caller->call('updateColumn', [
                    'column_id' => (int) $column['id'],
                    'title' => $title,
                    'task_limit' => (int) $column['task_limit'],
                    'description' => (string) $column['description'],
                ]);
            }
            $order[] = (int) $column['id'];
        }

        $currentOrder = array_map('intval', array_column($columns, 'id'));
        foreach ($order as $index => $columnId) {
            if (($currentOrder[$index] ?? null) === $columnId) {
                continue;
            }
            $caller->call('changeColumnPosition', $project + ['column_id' => $columnId, 'position' => $index + 1]);
            $currentOrder = array_values(array_diff($currentOrder, [$columnId]));
            array_splice($currentOrder, $index, 0, [$columnId]);
        }

        $tags = array_column($caller->call('getTagsByProject', $project), 'name');
        foreach (array_diff(self::TAGS, $tags) as $tag) {
            $caller->call('createTag', $project + ['tag' => $tag]);
        }

        $members = (array) $caller->call('getProjectUsers', $project);
        if (!array_key_exists($ownerId, $members)) {
            try {
                $caller->call('addProjectUser', $project + ['user_id' => $ownerId, 'role' => Role::PROJECT_MANAGER]);
            } catch (ToolError $error) {
                $projectId = $project['project_id'];
                throw new ToolError("owner not found or not allowed (project ID: $projectId)", previous: $error);
            }
        }
        if ($agentId !== $ownerId && !array_key_exists($agentId, $members)) {
            $caller->call('addProjectUser', $project + ['user_id' => $agentId, 'role' => Role::PROJECT_MEMBER]);
        }
    }
}
