<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Mcp;

use BadFunctionCallException;
use McpServerVendor\PHPAgents\Mcp\Server\ToolError;
use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use JsonRPC\Exception\ResponseException;
use Kanboard\Plugin\Agents\Api\AgentAccessMiddleware;
use Pimple\Container;

final class ProcedureCaller
{
    // Kanboard's ID columns are 32-bit INTEGER on MySQL and Postgres (SQLite stores 64 bits).
    private const ID_MIN = -2147483648;
    private const ID_MAX = 2147483647;
    /**
     * The procedures a read-only token may call: Kanboard's own read API (Api/Procedure, reviewed by hand) and the
     * read procedures behind McpServer's built-in progress, XP and WIP tools. Provider plugins' procedures are not
     * here: read tokens get only their local read handlers. Add a name only after checking that it writes nothing.
     */
    private const READ_PROCEDURES = [
        'downloadProjectFile', 'downloadTaskFile', 'getActions', 'getActiveSwimlanes', 'getAllCategories',
        'getAllComments', 'getAllExternalTaskLinks', 'getAllGroups', 'getAllLinks', 'getAllProjectFiles',
        'getAllProjects', 'getAllSubtasks', 'getAllSwimlanes', 'getAllTags', 'getAllTaskFiles', 'getAllTaskLinks',
        'getAllTasks', 'getAllUsers', 'getApplicationRoles', 'getAssignableUsers', 'getAvailableActionEvents',
        'getAvailableActions', 'getBoard', 'getCategory', 'getColorList', 'getColumn', 'getColumns', 'getComment',
        'getCompatibleActionEvents', 'getDefaultTaskColor', 'getDefaultTaskColors', 'getExternalTaskLinkById',
        'getExternalTaskLinkProviderDependencies', 'getExternalTaskLinkTypes', 'getGroup', 'getGroupMembers',
        'getLinkById', 'getLinkByLabel', 'getMe', 'getMemberGroups', 'getMyActivityStream', 'getMyDashboard',
        'getMyOverdueTasks', 'getMyProjects', 'getMyProjectsList', 'getOppositeLinkId', 'getOverdueTasks',
        'getOverdueTasksByProject', 'getProjectActivities', 'getProjectActivity', 'getProjectByEmail',
        'getProjectById', 'getProjectByIdentifier', 'getProjectByName', 'getProjectFile', 'getProjectMetadata',
        'getProjectMetadataByName', 'getProjectRoles', 'getProjectUserRole', 'getProjectUsers', 'getSubtask',
        'getSubtaskTimeSpent', 'getSwimlane', 'getSwimlaneById', 'getSwimlaneByName', 'getTagsByProject', 'getTask',
        'getTaskByReference', 'getTaskFile', 'getTaskLinkById', 'getTaskMetadata', 'getTaskMetadataByName',
        'getTaskTags', 'getTimezone', 'getUser', 'getUserByName', 'getVersion', 'hasSubtaskTimer', 'isActiveUser',
        'isGroupMember', 'searchTasks',
        // Built-in read tools backed by suite plugins' procedures (getAgents: Agents' admin-only roster).
        'getMilestoneProgress', 'getProjectProgress', 'getTaskProgress', 'getUserXp', 'getXpLeaderboard',
        'getWipFlags', 'getAgents',
    ];

    public function __construct(private readonly Container $container)
    {
    }

    public function call(string $procedure, array $params): mixed
    {
        self::guardSession($this->container, $procedure);
        self::guardIds($params);

        try {
            // In-process calls skip the JSON-RPC middleware chain. Preserve Agents' owner grants
            // on project creation, even when it happens inside a composite tool.
            if (in_array($procedure, ['createProject', 'createMyPrivateProject'], true)
                && isset($this->container['pluginLoader']) && array_key_exists('Agents', $this->container['pluginLoader']->getPlugins())
                && class_exists(AgentAccessMiddleware::class)) {
                (new AgentAccessMiddleware($this->container))->execute(null, null, $procedure);
            }
            $result = $this->container['api']->getProcedureHandler()->executeProcedure($procedure, $params);
        } catch (AccessDeniedException $error) {
            throw new ToolError('Access denied', previous: $error);
        } catch (ResponseException $error) {
            throw new ToolError($error->getMessage(), $error->getCode(), $error->getData(), $error);
        } catch (InvalidArgumentException | BadFunctionCallException $error) {
            throw new ToolError($procedure . ': ' . $error->getMessage(), previous: $error);
        }

        if ($result === false && !in_array($procedure, ['isActiveUser', 'isGroupMember', 'hasSubtaskTimer'], true)) {
            throw new ToolError($procedure . ' returned false');
        }

        return $result;
    }

    /** Assigns a task without overwriting another user's claim; see TaskAssignment. */
    public function assignTask(int $taskId, int $ownerId, bool $force = false): bool
    {
        return (new TaskAssignment($this->container))->assign($taskId, $ownerId, $force);
    }

    /** Refuses, before anything is written, a task that assignTask would refuse now. */
    public function checkTaskAssignment(int $taskId, int $ownerId): void
    {
        (new TaskAssignment($this->container))->check($taskId, $ownerId);
    }

    /** The session and token-scope checks every call makes before it reaches Kanboard. */
    public static function guardSession(Container $container, string $procedure): void
    {
        // Kanboard skips procedure authorization for the app token's anonymous session.
        if (!$container['userSession']->isLogged()) {
            throw new ToolError('not authenticated');
        }
        if (($container['mcpServerTokenScope'] ?? 'write') !== 'write' && !self::isReadProcedure($procedure)) {
            throw new ToolError('read-only token');
        }
    }

    public static function isReadProcedure(string $procedure): bool
    {
        return in_array($procedure, self::READ_PROCEDURES, true);
    }

    /**
     * Denies an ID no Kanboard record can have, as for any missing record. MySQL and Postgres raise an SQL error
     * for an out-of-range INTEGER, which would otherwise surface as "tool failed" instead of the uniform denial.
     */
    public static function guardIds(array $params): void
    {
        foreach ($params as $key => $value) {
            if (in_array($key, ['id', 'ids'], true) || str_ends_with((string) $key, '_id') || str_ends_with((string) $key, '_ids')) {
                self::guardIdValue($value);
            }
        }
    }

    private static function guardIdValue(mixed $value): void
    {
        if (is_array($value)) {
            foreach ($value as $id) {
                self::guardIdValue($id);
            }
        } elseif (is_numeric($value) && ($value < self::ID_MIN || $value > self::ID_MAX)) {
            throw new ToolError('Access denied');
        }
    }
}
