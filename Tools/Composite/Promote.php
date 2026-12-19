<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Tools\Composite;

use McpServerVendor\PHPAgents\Mcp\Server\Tool;
use McpServerVendor\PHPAgents\Mcp\Server\ToolError;
use McpServerVendor\PHPAgents\Mcp\Server\ToolRegistry;
use Kanboard\Plugin\McpServer\Mcp\ProcedureCaller;
use Pimple\Container;
use Throwable;

final class Promote
{
    public static function register(ToolRegistry $registry, ProcedureCaller $caller, Container $container): void
    {
        $registry->add(new Tool(
            'promote',
            'Promote a subtask to its own task (card) in the same project, and return the new task id. It '
                . 'carries the title, assignee and time spent, then deletes the subtask. The new task starts in the '
                . 'first column. If carrying time fails, both records remain and the error gives the new task ID '
                . 'for cleanup. To copy a whole task, use task_write.',
            [
                'type' => 'object',
                'properties' => ['subtask_id' => ['type' => 'integer', 'minimum' => 1]],
                'required' => ['subtask_id'],
            ],
            static fn (array $args) => self::promote($caller, (int) $args['subtask_id']),
            annotations: ['destructiveHint' => false],
            profiles: ['full', 'admin'],
        ));
    }

    private static function promote(ProcedureCaller $caller, int $subtaskId): array
    {
        $source = ['subtask_id' => $subtaskId];
        $subtask = $caller->call('getSubtask', $source);
        if (empty($subtask)) {
            throw new ToolError('Subtask not found');
        }

        $parent = $caller->call('getTask', ['task_id' => (int) $subtask['task_id']]);
        $owner = (int) ($subtask['user_id'] ?? 0) ?: (int) $parent['owner_id'];
        $taskId = (int) $caller->call('createTask', [
            'project_id' => (int) $parent['project_id'],
            'title' => $subtask['title'],
            'owner_id' => $owner,
        ]);
        if ($taskId < 1) {
            throw new ToolError('Could not create the replacement task');
        }

        $task = ['task_id' => $taskId];
        $carryError = "Could not carry time from subtask $subtaskId. The original was preserved and new task $taskId was left for manual cleanup.";
        try {
            $carryId = (int) $caller->call('createSubtask', $task + [
                'title' => "⏱ carried from subtask $subtaskId",
                'user_id' => $owner,
                'time_spent' => (float) ($subtask['time_spent'] ?? 0),
                'status' => 2,
            ]);
        } catch (Throwable $error) {
            throw new ToolError($carryError, previous: $error);
        }
        if ($carryId < 1) {
            throw new ToolError($carryError);
        }

        $caller->call('removeSubtask', $source);
        return $task;
    }
}
