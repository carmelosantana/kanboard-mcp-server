<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Tools\Composite;

use CarmeloSantana\PHPAgents\Mcp\Server\Tool;
use CarmeloSantana\PHPAgents\Mcp\Server\ToolError;
use CarmeloSantana\PHPAgents\Mcp\Server\ToolRegistry;
use Kanboard\Plugin\McpServer\Mcp\ProcedureCaller;
use Pimple\Container;
use Throwable;

final class Promote
{
    public static function register(ToolRegistry $registry, ProcedureCaller $caller, Container $container): void
    {
        $registry->add(new Tool(
            'promote',
            'Promote a subtask to its own task in the same project, carrying its time before removing the original.',
            [
                'type' => 'object',
                'properties' => ['subtask_id' => ['type' => 'integer', 'minimum' => 1]],
                'required' => ['subtask_id'],
            ],
            static fn (array $args) => self::promote($caller, $container, (int) $args['subtask_id']),
            annotations: ['destructiveHint' => false],
            profiles: ['full', 'admin'],
        ));
    }

    private static function promote(ProcedureCaller $caller, Container $container, int $subtaskId): array
    {
        $source = ['subtask_id' => $subtaskId];
        if (empty($caller->call('getSubtask', $source))) {
            throw new ToolError('Subtask not found');
        }

        $db = $container['db'];
        $db->startTransaction();
        try {
            // Lock the source before rereading it so concurrent promotions cannot both carry its time.
            if ($db->execute('UPDATE subtasks SET time_spent = time_spent WHERE id = ?', [$subtaskId]) === false) {
                throw new ToolError('Could not lock the subtask for promotion');
            }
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
            $carryId = (int) $caller->call('createSubtask', $task + [
                'title' => "⏱ carried from subtask $subtaskId",
                'user_id' => $owner,
                'time_spent' => (float) ($subtask['time_spent'] ?? 0),
                'status' => 2,
            ]);
            if ($carryId < 1) {
                throw new ToolError('Could not carry the subtask time');
            }
            $caller->call('removeSubtask', $source);
            $db->closeTransaction();
            return $task;
        } catch (Throwable $error) {
            $db->cancelTransaction();
            throw $error;
        }
    }
}
