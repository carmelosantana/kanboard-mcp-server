<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Mcp;

use McpServerVendor\PHPAgents\Mcp\Server\ToolError;
use Closure;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Api\Authorization\TaskAuthorization;
use Kanboard\Model\TaskModel;
use Pimple\Container;

/**
 * Changes a task's assignee without overwriting somebody else's claim.
 *
 * Kanboard's updateTask reads the task and then writes the owner, so two agents claiming one task at once both
 * got `true` and the later write won. Here the owner changes in a single UPDATE that only matches while the task
 * is unassigned or held by the caller; a caller who matches nothing is told who holds the task. `force` drops
 * that condition, for a deliberate reassignment.
 */
final class TaskAssignment
{
    /** @param (Closure(): void)|null $beforeWrite runs between the read and the UPDATE; tests use it to lose the race */
    public function __construct(
        private readonly Container $container,
        private readonly ?Closure $beforeWrite = null,
    ) {
    }

    public function assign(int $taskId, int $ownerId, bool $force = false): bool
    {
        ProcedureCaller::guardSession($this->container, 'updateTask');
        ProcedureCaller::guardIds(['task_id' => $taskId, 'owner_id' => $ownerId]);

        // The same checks, in the same order, as TaskProcedure::updateTask.
        try {
            TaskAuthorization::getInstance($this->container)->check('TaskProcedure', 'updateTask', $taskId);
        } catch (AccessDeniedException $error) {
            throw new ToolError('Access denied', previous: $error);
        }
        $task = $this->container['taskFinderModel']->getById($taskId);
        if (empty($task)) {
            throw new ToolError('Access denied');
        }
        if ($ownerId !== 0 && !$this->container['projectPermissionModel']->isAssignable((int) $task['project_id'], $ownerId)) {
            throw new ToolError('updateTask returned false');
        }

        if ($this->beforeWrite !== null) {
            ($this->beforeWrite)();
        }

        $callerId = (int) $this->container['userSession']->getId();
        $now = time();
        // The new owner is left out of the match, so a changed row always means the assignee changed.
        $sql = 'UPDATE ' . TaskModel::TABLE . ' SET owner_id = ?, date_modification = ?'
            . ' WHERE id = ? AND (owner_id IS NULL OR owner_id <> ?)';
        $values = [$ownerId, $now, $taskId, $ownerId];
        if (!$force) {
            $held = array_values(array_diff([0, $callerId], [$ownerId]));
            $sql .= ' AND (owner_id IS NULL OR owner_id IN (' . implode(', ', array_fill(0, count($held), '?')) . '))';
            $values = [...$values, ...$held];
        }

        $statement = $this->container['db']->execute($sql, $values);
        if ($statement === false) {
            throw new ToolError('updateTask returned false');
        }
        if ($statement->rowCount() === 0) {
            $holder = (int) ($this->container['taskFinderModel']->getById($taskId)['owner_id'] ?? 0);
            if ($holder === $ownerId) {
                return true;
            }
            throw new ToolError($this->conflict($taskId, $holder));
        }

        // What TaskModificationModel::update fires when only the assignee changes.
        $this->container['queueManager']->push($this->container['taskEventJob']->withParams(
            $taskId,
            [TaskModel::EVENT_ASSIGNEE_CHANGE],
            ['owner_id' => $ownerId, 'date_modification' => $now],
            [],
            $task,
        ));

        return true;
    }

    private function conflict(int $taskId, int $holder): string
    {
        $user = $holder > 0 ? $this->container['userModel']->getById($holder) : null;
        $who = empty($user['username']) ? "user $holder" : "{$user['username']} (user $holder)";

        return "Conflict: task $taskId is assigned to $who. Pass force=true to task_write assign to reassign it.";
    }
}
