<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Tools\Composite;

use McpServerVendor\PHPAgents\Mcp\Server\Tool;
use McpServerVendor\PHPAgents\Mcp\Server\ToolError;
use McpServerVendor\PHPAgents\Mcp\Server\ToolRegistry;
use Kanboard\Model\TaskModel;
use Kanboard\Plugin\McpServer\Mcp\ProcedureCaller;
use Pimple\Container;

final class SeedPlan
{
    public static function register(ToolRegistry $registry, ProcedureCaller $caller, Container $container): void
    {
        $registry->add(new Tool(
            'seed_plan',
            'Seed a Ready ticket from inline plan Markdown and add any missing milestone subtasks.',
            [
                'type' => 'object',
                'properties' => [
                    'plan_markdown' => ['type' => 'string'],
                    'plan_path' => ['type' => 'string', 'description' => 'Source path used to identify the plan by basename.'],
                    'project_id' => ['type' => 'integer', 'minimum' => 1],
                ],
                'required' => ['plan_markdown', 'plan_path', 'project_id'],
            ],
            static fn (array $args) => self::seed($caller, $args),
            annotations: ['destructiveHint' => false, 'idempotentHint' => true],
            profiles: ['full', 'admin'],
        ));
    }

    private static function seed(ProcedureCaller $caller, array $args): array
    {
        $project = ['project_id' => (int) $args['project_id']];
        $file = basename($args['plan_path']);
        $key = pathinfo($file, PATHINFO_FILENAME);
        if ($key === '' || $key === '.') {
            throw new ToolError('plan_path must identify a plan file');
        }

        $markdown = str_replace(["\r\n", "\r"], "\n", $args['plan_markdown']);
        preg_match('/^#[ \t]+([^\n]+)/m', $markdown, $heading);
        $title = trim($heading[1] ?? '');
        if ($title === '') {
            throw new ToolError('plan_markdown must have a top-level title');
        }

        $userId = (int) $caller->call('getMe', [])['id'];
        $columns = array_column($caller->call('getColumns', $project), 'id', 'title');
        // Repeated runs are idempotent when run sequentially. Concurrent seeding is unsupported.
        $taskId = self::find($caller, $project, $key);
        if ($taskId === null) {
            if (!isset($columns['Ready'])) {
                throw new ToolError('The project needs a Ready column');
            }
            preg_match('/^\*\*Goal:\*\*[ \t]*([^\n]*)/m', $markdown, $goal);
            $taskId = (int) $caller->call('createTask', $project + [
                'title' => $title,
                'description' => rtrim("Seeded from $file. " . ($goal[1] ?? '')),
                'owner_id' => $userId,
                'column_id' => (int) $columns['Ready'],
            ]);
            if ($taskId < 1) {
                throw new ToolError('Could not create the plan ticket');
            }
            $caller->call('saveTaskMetadata', ['task_id' => $taskId, 'values' => ['seed_source' => $key]]);
        }

        $task = ['task_id' => $taskId];
        $existing = array_column($caller->call('getAllSubtasks', $task), 'title');
        foreach (array_diff(self::milestones($markdown), $existing) as $milestone) {
            $caller->call('createSubtask', $task + ['title' => $milestone, 'user_id' => $userId]);
        }
        return $task;
    }

    private static function find(ProcedureCaller $caller, array $project, string $key): ?int
    {
        foreach ([TaskModel::STATUS_OPEN, TaskModel::STATUS_CLOSED] as $statusId) {
            foreach ($caller->call('getAllTasks', $project + ['status_id' => $statusId]) as $task) {
                $id = (int) $task['id'];
                $metadata = (array) $caller->call('getTaskMetadata', ['task_id' => $id]);
                if (($metadata['seed_source'] ?? null) === $key) {
                    return $id;
                }
            }
        }

        return null;
    }

    private static function milestones(string $markdown): array
    {
        preg_match_all('/^### (Task [0-9]+:)[ \t]*([^\n]*)/m', $markdown, $headings, PREG_SET_ORDER);
        if ($headings !== []) {
            return array_unique(array_map(static fn (array $heading) => rtrim($heading[1] . ' ' . $heading[2]), $headings));
        }

        if (preg_match('/^##[ \t]+Milestones[^\n]*\n(.*?)(?=^## |\z)/ims', $markdown, $section) !== 1) {
            return [];
        }
        preg_match_all('/^- +([^\n]+)/m', $section[1], $bullets);
        return array_unique(array_filter(array_map('trim', $bullets[1]), static fn (string $title) => $title !== ''));
    }
}
