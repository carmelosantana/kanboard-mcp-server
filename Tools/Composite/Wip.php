<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Tools\Composite;

use McpServerVendor\PHPAgents\Mcp\Server\Tool;
use McpServerVendor\PHPAgents\Mcp\Server\ToolError;
use McpServerVendor\PHPAgents\Mcp\Server\ToolRegistry;
use Kanboard\Plugin\McpServer\Mcp\ProcedureCaller;
use Kanboard\Plugin\McpServer\Mcp\Scrub;
use Pimple\Container;

final class Wip
{
    public static function register(ToolRegistry $registry, ProcedureCaller $caller, Container $container): void
    {
        $registry->add(new Tool(
            'wip',
            'List the work in progress that needs attention, most urgent first: tasks (tickets) that are '
                . 'stale, blocked, unowned, done but still open, or worked on without a claim. Covers the agents '
                . 'you own, or your owner\'s if you are an agent, and unowned tasks, in your active projects. '
                . 'Returns the flags, a suggested fix and the evidence. It stops at 25 rows unless you set limit; '
                . 'include_unflagged adds healthy In progress tasks. Needs the Agents plugin. For a plain list, use '
                . 'task_read.',
            [
                'type' => 'object',
                'properties' => [
                    'project_ids' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1]],
                    'include_unflagged' => ['type' => 'boolean', 'default' => false],
                    'limit' => ['type' => 'integer', 'minimum' => 0, 'default' => 25, 'description' => 'Maximum rows. Use 0 for all rows.'],
                ],
            ],
            static function (array $args) use ($caller): array {
                $params = ['scope' => 'agents'];
                if (!empty($args['project_ids'])) {
                    $params['project_ids'] = array_map('intval', $args['project_ids']);
                }
                if (!empty($args['include_unflagged'])) {
                    $params['include_unflagged'] = true;
                }
                $result = $caller->call('getWipFlags', $params);
                if (!is_array($result['rows'] ?? null)) {
                    throw new ToolError('getWipFlags did not return WIP rows');
                }
                $limit = (int) ($args['limit'] ?? 25);
                if ($limit > 0) {
                    $result['rows'] = array_slice($result['rows'], 0, $limit);
                }

                $result['rows'] = array_map(self::withoutPaths(...), $result['rows']);

                return Scrub::secrets($result);
            },
            annotations: ['readOnlyHint' => true, 'destructiveHint' => false],
            profiles: ['full', 'admin'],
        ));
    }

    /** Agents' locations also hold the session's transcript file and socket, which are paths on someone's machine. */
    private static function withoutPaths(mixed $row): mixed
    {
        foreach (['fix', 'evidence'] as $part) {
            if (is_array($row[$part]['location'] ?? null)) {
                $row[$part]['location'] = array_filter(
                    array_intersect_key($row[$part]['location'], ['state' => 1, 'host' => 1, 'session_id' => 1]),
                    static fn (mixed $value): bool => $value === null || (is_scalar($value) && strpbrk((string) $value, '/\\') === false),
                );
            }
        }

        return $row;
    }
}
