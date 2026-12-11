<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Mcp;

use McpServerVendor\PHPAgents\Mcp\Server\ToolError;
use Closure;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Api\Authorization\ProjectAuthorization;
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

    /**
     * The checks of assign() without the write: denies, or throws the Conflict a non-forced assign would get now.
     * A caller that has other fields to write first uses it to refuse a held task before writing anything.
     */
    public function check(int $taskId, int $ownerId): void
    {
        $task = $this->authorize($taskId, $ownerId);
        $holder = (int) $task['owner_id'];
        if (!in_array($holder, [0, $ownerId, (int) $this->container['userSession']->getId()], true)) {
            throw new ToolError($this->conflict($taskId, $holder));
        }
    }

    public function assign(int $taskId, int $ownerId, bool $force = false): bool
    {
        $task = $this->authorize($taskId, $ownerId);
        $projectId = (int) $task['project_id'];

        if ($this->beforeWrite !== null) {
            ($this->beforeWrite)();
        }

        $callerId = (int) $this->container['userSession']->getId();
        $now = time();
        // The new owner is left out of the match, so a changed row always means the assignee changed. The project
        // is in the match too: a task moved since the checks above is not assigned under the old project's rules.
        $sql = 'UPDATE ' . TaskModel::TABLE . ' SET owner_id = ?, date_modification = ?'
            . ' WHERE id = ? AND project_id = ? AND (owner_id IS NULL OR owner_id <> ?)';
        $values = [$ownerId, $now, $taskId, $projectId, $ownerId];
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
            $current = $this->container['taskFinderModel']->getById($taskId);
            // Gone, or moved out of the project the caller was authorized for: say no more than a denial.
            if (empty($current) || (int) $current['project_id'] !== $projectId) {
                throw new ToolError('Access denied');
            }
            $holder = (int) $current['owner_id'];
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

    /** @return array<string, mixed> the task, once the caller may assign it to $ownerId */
    private function authorize(int $taskId, int $ownerId): array
    {
        ProcedureCaller::guardSession($this->container, 'updateTask');
        ProcedureCaller::guardIds(['task_id' => $taskId, 'owner_id' => $ownerId]);

        // The checks of TaskProcedure::updateTask, made against the project of the one task row read here, which
        // is also the project the UPDATE is pinned to.
        $task = $this->container['taskFinderModel']->getById($taskId);
        if (empty($task)) {
            throw new ToolError('Access denied');
        }
        try {
            ProjectAuthorization::getInstance($this->container)->check('TaskProcedure', 'updateTask', (int) $task['project_id']);
        } catch (AccessDeniedException $error) {
            throw new ToolError('Access denied', previous: $error);
        }
        if ($ownerId !== 0 && !$this->container['projectPermissionModel']->isAssignable((int) $task['project_id'], $ownerId)) {
            throw new ToolError('updateTask returned false');
        }

        return $task;
    }

    private function conflict(int $taskId, int $holder): string
    {
        $user = $holder > 0 ? $this->container['userModel']->getById($holder) : null;
        $who = empty($user['username']) ? "user $holder" : "{$user['username']} (user $holder)";

        return "Conflict: task $taskId is assigned to $who. Pass force=true to task_write assign to reassign it.";
    }
}
