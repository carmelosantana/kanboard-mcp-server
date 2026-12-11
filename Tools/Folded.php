<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Tools;

use McpServerVendor\PHPAgents\Mcp\Server\CallContext;
use McpServerVendor\PHPAgents\Mcp\Server\Tool;
use McpServerVendor\PHPAgents\Mcp\Server\ToolError;
use McpServerVendor\PHPAgents\Mcp\Server\ToolRegistry;
use Closure;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Plugin\McpServer\Mcp\ProcedureCaller;
use Kanboard\Plugin\McpServer\Mcp\Scrub;
use Kanboard\Plugin\McpServer\Ops\Metrics;
use Pimple\Container;

final class Folded
{
    private const DEFAULT_MAX_FILE_BYTES = 1024 * 1024;

    public static function register(ToolRegistry $registry, ProcedureCaller $caller, FoldSpec $spec): void
    {
        $readOnly = str_ends_with($spec->name, '_read');
        $annotations = ['destructiveHint' => false];
        if ($readOnly) {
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

                ProcedureCaller::guardIds($params);
                $result = is_string($target) ? $caller->call($target, $params) : $target($params, $context);
                return Scrub::secrets($result);
            },
            annotations: $annotations + $spec->annotations,
            profiles: $spec->profiles,
        ));
    }

    public static function registerReads(ToolRegistry $registry, ProcedureCaller $caller, Container $container): void
    {
        $schemas = array_fill_keys([
            'project_id', 'task_id', 'status_id', 'subtask_id', 'user_id', 'link_id', 'task_link_id',
            'file_id', 'column_id', 'category_id', 'swimlane_id',
        ], ['type' => 'integer']);
        $schemas += array_fill_keys([
            'project_name', 'reference', 'label', 'provider', 'name', 'identifier', 'from', 'to', 'action_name',
        ], ['type' => 'string']);
        $schemas += [
            'scope' => [
                'type' => 'string',
                'enum' => ['visible', 'mine', 'all'],
                'description' => 'Visible project details by default, mine for an ID-to-name map, or all on the admin endpoint.',
            ],
            'prepend_unassigned' => ['type' => 'boolean'],
        ];
        $schemas['project_name']['description'] = 'Use project_name or project_id for task list.';
        $schemas['status_id']['description'] = 'Defaults to open tasks (1). Use 0 for closed tasks.';
        $schemas['from']['description'] = 'Start date (YYYY-MM-DD). Provide with to.';
        $schemas['to']['description'] = 'End date (YYYY-MM-DD). Provide with from.';

        self::group($registry, $caller, $schemas, 'task_read', 'List tasks in a project, look up a reference, or find overdue tasks.', [
            'list' => [
                static fn (array $args) => self::taskList($caller, $args),
                [], ['project_id', 'project_name', 'status_id'],
            ],
            'by_reference' => ['getTaskByReference', ['project_id', 'reference']],
            'overdue' => [
                static fn (array $args, CallContext $context) => self::overdue($caller, $args, $context),
                [], ['project_id'],
            ],
        ]);

        self::group($registry, $caller, $schemas, 'subtask_read', 'Read a subtask, timer state, or tracked time. Timer and time spent default to the caller.', [
            'get' => ['getSubtask', ['subtask_id']],
            'timer' => [
                static fn (array $args, CallContext $context) => self::hasTimer($caller, $args + ['user_id' => (int) $context->user['id']]),
                ['subtask_id'], ['user_id'],
            ],
            'time_spent' => [
                static fn (array $args, CallContext $context) => $caller->call('getSubtaskTimeSpent', $args + ['user_id' => (int) $context->user['id']]),
                ['subtask_id'], ['user_id'],
            ],
        ]);

        self::group($registry, $caller, $schemas, 'link_read', 'Read relation types and a task’s internal or external links.', [
            'types' => ['getAllLinks'],
            'by_label' => ['getLinkByLabel', ['label']],
            'by_id' => ['getLinkById', ['link_id']],
            'task_link' => ['getTaskLinkById', ['task_link_id']],
            'external_types' => ['getExternalTaskLinkTypes'],
            'external_deps' => ['getExternalTaskLinkProviderDependencies', ['provider'], [], ['provider' => 'providerName']],
            'external_get' => [
                static function (array $args) use ($caller): array {
                    $link = $caller->call('getExternalTaskLinkById', $args);
                    self::requireOwner($link, 'task_id', $args['task_id'], 'External link');
                    return $link;
                },
                ['task_id', 'link_id'],
            ],
            'external_list' => ['getAllExternalTaskLinks', ['task_id']],
        ]);

        self::group($registry, $caller, $schemas, 'tag_read', 'List all tags or a project’s tags.', [
            'all' => ['getAllTags'],
            'by_project' => ['getTagsByProject', ['project_id']],
        ]);

        self::group($registry, $caller, $schemas, 'metadata_read', 'Read all metadata or a named value on a task or project.', [
            'task' => ['getTaskMetadata', ['task_id']],
            'task_by_name' => ['getTaskMetadataByName', ['task_id', 'name']],
            'project' => ['getProjectMetadata', ['project_id']],
            'project_by_name' => ['getProjectMetadataByName', ['project_id', 'name']],
        ]);

        self::group($registry, $caller, $schemas, 'file_read', 'List attachments, read attachment metadata, or download metadata plus base64 contents within the file size limit.', [
            'project_list' => ['getAllProjectFiles', ['project_id']],
            'project_get' => [
                static fn (array $args) => self::fileMetadata($caller, 'Project', $args),
                ['project_id', 'file_id'],
            ],
            'project_download' => [
                static fn (array $args) => self::download($caller, $container, 'Project', $args),
                ['project_id', 'file_id'],
            ],
            'task_list' => ['getAllTaskFiles', ['task_id']],
            'task_get' => [
                static fn (array $args) => self::fileMetadata($caller, 'Task', $args),
                ['file_id'], ['task_id'],
            ],
            'task_download' => [
                static fn (array $args) => self::download($caller, $container, 'Task', $args),
                ['file_id'], ['task_id'],
            ],
        ]);

        self::group($registry, $caller, $schemas, 'project_read', 'Read projects, activity, member roles, progress, and XP. Progress and XP require TimeReport.', [
            'list' => [
                static fn (array $args, CallContext $context) => self::projectList($caller, $args['scope'] ?? 'visible', $context),
                [], ['scope'],
            ],
            'by_id' => ['getProjectById', ['project_id']],
            'by_name' => ['getProjectByName', ['name']],
            'by_identifier' => ['getProjectByIdentifier', ['identifier']],
            'activity' => ['getProjectActivity', ['project_id']],
            'my_activity' => ['getMyActivityStream'],
            'my_overdue' => ['getMyOverdueTasks'],
            'user_role' => ['getProjectUserRole', ['project_id', 'user_id']],
            'roles' => ['getProjectRoles'],
            'progress' => ['getProjectProgress', ['project_id']],
            'task_progress' => ['getTaskProgress', ['task_id']],
            'milestone_progress' => ['getMilestoneProgress', ['task_id']],
            'xp' => ['getUserXp', ['user_id'], ['project_id', 'from', 'to']],
            'xp_leaderboard' => ['getXpLeaderboard', ['project_id'], ['from', 'to']],
            'members' => ['getProjectUsers', ['project_id']],
            'assignable' => ['getAssignableUsers', ['project_id'], ['prepend_unassigned']],
        ]);

        self::group($registry, $caller, $schemas, 'board_read', 'Read board structure, colors, and automatic actions.', [
            'board' => ['getBoard', ['project_id']],
            'column' => ['getColumn', ['column_id']],
            'categories' => ['getAllCategories', ['project_id']],
            'category' => ['getCategory', ['category_id']],
            'swimlanes' => ['getAllSwimlanes', ['project_id']],
            'active_swimlanes' => ['getActiveSwimlanes', ['project_id']],
            'swimlane' => ['getSwimlane', ['swimlane_id']],
            'swimlane_by_name' => ['getSwimlaneByName', ['project_id', 'name']],
            'colors' => ['getColorList'],
            'actions' => ['getActions', ['project_id']],
            'available_actions' => ['getAvailableActions'],
            'compatible_events' => ['getCompatibleActionEvents', ['action_name']],
        ]);
    }

    public static function registerWrites(ToolRegistry $registry, ProcedureCaller $caller, Container $container): void
    {
        $schemas = array_fill_keys([
            'id', 'task_id', 'subtask_id', 'project_id', 'user_id', 'owner_id', 'opposite_task_id',
            'task_link_id', 'link_id', 'opposite_link_id', 'tag_id', 'group_id', 'column_id', 'category_id',
            'swimlane_id', 'position', 'task_limit', 'priority_start', 'priority_end', 'priority_default',
        ], ['type' => 'integer']);
        $schemas += array_fill_keys([
            'name', 'title', 'content', 'description', 'due_date', 'start_date', 'end_date', 'identifier', 'email',
            'label', 'opposite_label', 'url', 'dependency', 'type', 'tag', 'color_id', 'filename', 'blob',
            'role', 'event_name', 'action_name',
        ], ['type' => 'string']);
        $schemas += [
            'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
            'values' => ['type' => 'object'],
            'params' => ['type' => 'object'],
        ];
        $schemas['user_id']['description'] = 'Target user for assignment or project membership.';
        $schemas['owner_id']['description'] = 'Target assignee for a task or owner for a project update.';
        $schemas['due_date']['description'] = 'Due date (YYYY-MM-DD).';
        $schemas['blob']['description'] = 'Base64-encoded file contents.';
        $taskPlacement = ['swimlane_id', 'column_id', 'category_id', 'owner_id'];

        $schemas['force'] = [
            'type' => 'boolean',
            'description' => 'Reassign a task that another user holds. Without it, assign only takes a task that is unassigned or yours.',
        ];
        $taskWrite = 'Assign, schedule, reopen, transfer, or copy a task. assign is a claim: it is refused with a Conflict '
            . 'naming the holder when another user already holds the task.';
        self::group($registry, $caller, $schemas, 'task_write', $taskWrite, [
            'assign' => [
                static fn (array $args) => $caller->assignTask((int) $args['task_id'], (int) $args['user_id'], $args['force'] ?? false),
                ['task_id', 'user_id'], ['force'],
            ],
            'set_due' => ['updateTask', ['task_id', 'due_date'], [], ['task_id' => 'id', 'due_date' => 'date_due']],
            'open' => ['openTask', ['task_id']],
            'transfer' => [
                static fn (array $args) => self::relocateTask($caller, $container, 'moveTaskToProject', $args),
                ['task_id', 'project_id'], $taskPlacement,
            ],
            'copy' => [
                static fn (array $args) => self::relocateTask($caller, $container, 'duplicateTaskToProject', $args),
                ['task_id', 'project_id'], $taskPlacement,
            ],
        ]);

        $session = $container['userSession'];
        self::group($registry, $caller, $schemas, 'subtask_write', 'Start or stop the caller’s subtask timer.', [
            'start_timer' => [
                static fn (array $args) => $caller->call('setSubtaskStartTime', $args + ['user_id' => $session->getId()]),
                ['subtask_id'],
            ],
            'stop_timer' => [
                static fn (array $args) => $caller->call('setSubtaskEndTime', $args + ['user_id' => $session->getId()]),
                ['subtask_id'],
            ],
        ]);

        // Kanboard checks the comment author against the session and records file uploads under that session.
        self::group($registry, $caller, $schemas, 'comment_write', 'Edit a comment authored by the caller.', [
            'update' => ['updateComment', ['id', 'content']],
        ]);
        self::group($registry, $caller, $schemas, 'file_write', 'Upload a base64 attachment to a project or task as the caller.', [
            'project_upload' => ['createProjectFile', ['project_id', 'filename', 'blob']],
            'task_upload' => ['createTaskFile', ['project_id', 'task_id', 'filename', 'blob']],
        ]);

        self::group($registry, $caller, $schemas, 'link_write', 'Edit a task relation, manage relation types, or write external task links.', [
            'update_task_link' => [
                static fn (array $args) => self::callOwnedWrite(
                    $caller, 'updateTaskLink', $args, $container['taskLinkModel']->getById($args['task_link_id']), 'task_id',
                ),
                ['task_link_id', 'task_id', 'opposite_task_id', 'link_id'],
            ],
            'create_type' => ['createLink', ['label'], ['opposite_label']],
            'update_type' => ['updateLink', ['link_id', 'opposite_link_id', 'label']],
            'external_create' => ['createExternalTaskLink', ['task_id', 'url', 'dependency'], ['type', 'title']],
            'external_update' => [
                static fn (array $args) => self::callOwnedWrite(
                    $caller, 'updateExternalTaskLink', $args, $container['taskExternalLinkModel']->getById($args['link_id']), 'task_id',
                ),
                ['task_id', 'link_id'], ['title', 'url', 'dependency'],
            ],
        ]);

        $tagSchemas = array_replace($schemas, ['color_id' => ['type' => ['integer', 'string']]]);
        self::group($registry, $caller, $tagSchemas, 'tag_write', 'Create or rename a tag, or replace a task’s tags.', [
            'create' => ['createTag', ['project_id', 'tag'], ['color_id']],
            'update' => ['updateTag', ['tag_id', 'tag'], ['color_id']],
            'set_task_tags' => [
                static fn (array $args) => self::callOwnedWrite(
                    $caller, 'setTaskTags', $args, $container['taskFinderModel']->getById($args['task_id']), 'project_id',
                ),
                ['project_id', 'task_id', 'tags'],
            ],
        ]);

        // Older core versions check metadata writes under the metadata procedure's default ACL.
        self::group($registry, $caller, $schemas, 'metadata_write', 'Save task or project metadata.', [
            'task' => [
                static function (array $args) use ($caller, $container): mixed {
                    $project = $container['taskFinderModel']->getProjectId($args['task_id']);
                    self::authorizeProjectWrite($container, (int) $project, 'TaskProcedure', 'updateTask');
                    return $caller->call('saveTaskMetadata', $args);
                },
                ['task_id', 'values'],
            ],
            'project' => [
                static function (array $args) use ($caller, $container): mixed {
                    self::authorizeProjectWrite($container, (int) $args['project_id'], 'ProjectProcedure', 'updateProject');
                    return $caller->call('saveProjectMetadata', $args);
                },
                ['project_id', 'values'],
            ],
        ]);

        $projectDetails = ['description', 'identifier', 'start_date', 'end_date', 'priority_default', 'priority_start', 'priority_end', 'email'];
        self::group($registry, $caller, $schemas, 'project_write', 'Manage projects, public access, and membership.', [
            'create' => ['createProject', ['name'], $projectDetails],
            'create_private' => ['createMyPrivateProject', ['name'], ['description']],
            'update' => ['updateProject', ['project_id'], [...$projectDetails, 'name', 'owner_id']],
            'enable' => ['enableProject', ['project_id']],
            'disable' => ['disableProject', ['project_id']],
            'public_on' => ['enableProjectPublicAccess', ['project_id']],
            'public_off' => ['disableProjectPublicAccess', ['project_id']],
            'member_add' => ['addProjectUser', ['project_id', 'user_id'], ['role']],
            'member_role' => ['changeProjectUserRole', ['project_id', 'user_id', 'role']],
            'group_add' => ['addProjectGroup', ['project_id', 'group_id'], ['role']],
            'group_role' => ['changeProjectGroupRole', ['project_id', 'group_id', 'role']],
        ]);

        self::group($registry, $caller, $schemas, 'board_write', 'Manage columns, categories, swimlanes, and automatic actions.', [
            'column_create' => ['addColumn', ['project_id', 'title'], ['task_limit', 'description']],
            'column_update' => ['updateColumn', ['column_id', 'title'], ['task_limit', 'description']],
            'columns_reorder' => [
                static fn (array $args) => self::callOwnedWrite(
                    $caller, 'changeColumnPosition', $args, $container['columnModel']->getById($args['column_id']), 'project_id',
                ),
                ['project_id', 'column_id', 'position'],
            ],
            'category_create' => ['createCategory', ['project_id', 'name'], ['color_id']],
            'category_update' => [
                static function (array $args) use ($caller): mixed {
                    $category = $caller->call('getCategory', ['category_id' => $args['id']]);
                    return $caller->call('updateCategory', $args + ['name' => $category['name'], 'color_id' => $category['color_id']]);
                },
                ['category_id'], ['name', 'color_id'], ['category_id' => 'id'],
            ],
            'swimlane_create' => ['addSwimlane', ['project_id', 'name'], ['description']],
            'swimlane_update' => [
                static function (array $args) use ($caller, $container): mixed {
                    $swimlane = $container['swimlaneModel']->getById($args['swimlane_id']);
                    return self::callOwnedWrite($caller, 'updateSwimlane', $args + ['name' => $swimlane['name'] ?? null], $swimlane, 'project_id');
                },
                ['project_id', 'swimlane_id'], ['name', 'description'],
            ],
            'swimlane_position' => [
                static fn (array $args) => self::callOwnedWrite(
                    $caller, 'changeSwimlanePosition', $args, $container['swimlaneModel']->getById($args['swimlane_id']), 'project_id',
                ),
                ['project_id', 'swimlane_id', 'position'],
            ],
            'swimlane_enable' => ['enableSwimlane', ['project_id', 'swimlane_id']],
            'swimlane_disable' => ['disableSwimlane', ['project_id', 'swimlane_id']],
            'action_create' => ['createAction', ['project_id', 'event_name', 'action_name', 'params']],
        ]);
    }

    public static function registerAdmin(ToolRegistry $registry, ProcedureCaller $caller, Container $container): void
    {
        $schemas = array_fill_keys(['user_id', 'group_id', 'agent_user_id'], ['type' => 'integer']);
        $schemas += array_fill_keys(['username', 'password', 'name', 'email', 'role', 'kind', 'label', 'external_id'], ['type' => 'string']);
        $schemas['owner_user_id'] = [
            'type' => 'integer',
            'description' => 'Human owner of an agent. Omit or pass 0 to list agents for all owners.',
        ];

        self::adminGroup($registry, $caller, $container, $schemas, 'user_read', 'Read users, agent roster, groups, and application roles.', [
            'list' => ['getAllUsers'],
            'get' => ['getUser', ['user_id']],
            'by_name' => ['getUserByName', ['username']],
            'agents' => [static fn (array $args) => self::callRoster($caller, 'getAgents', $args), [], ['owner_user_id']],
            'groups' => ['getAllGroups'],
            'group' => ['getGroup', ['group_id']],
            'member_groups' => ['getMemberGroups', ['user_id']],
            'group_members' => ['getGroupMembers', ['group_id']],
            'app_roles' => ['getApplicationRoles'],
        ]);

        self::adminGroup($registry, $caller, $container, $schemas, 'user_write', 'Manage users, roster agents, groups, and group membership.', [
            'create' => ['createUser', ['username', 'password'], ['name', 'email', 'role']],
            'update' => ['updateUser', ['user_id'], ['username', 'name', 'email', 'role'], ['user_id' => 'id']],
            'enable' => ['enableUser', ['user_id']],
            'disable' => ['disableUser', ['user_id']],
            'agent_create' => [
                static function (array $args) use ($caller): array {
                    if (!is_string($args['kind'])) {
                        throw new ToolError('kind must be a string');
                    }

                    $agent = self::callRoster($caller, 'createAgent', $args);
                    return [
                        'ok' => $agent['ok'],
                        'agent_user_id' => $agent['agent_user_id'],
                        'username' => $agent['username'],
                        'owner_user_id' => $args['owner_user_id'],
                        'kind' => strtolower(trim($args['kind'])),
                        'note' => "The issued token was discarded. Generate a new personal token for {$agent['username']}"
                            . ' under Users > API access, then install it with install-token.sh.',
                    ];
                },
                ['owner_user_id', 'kind'], ['label'],
            ],
            'agent_disable' => [static fn (array $args) => self::callRoster($caller, 'disableAgent', $args), ['agent_user_id']],
            'group_create' => ['createGroup', ['name'], ['external_id']],
            'group_update' => ['updateGroup', ['group_id'], ['name', 'external_id']],
            'group_member_add' => ['addGroupMember', ['group_id', 'user_id']],
        ]);
    }

    private static function adminGroup(
        ToolRegistry $registry,
        ProcedureCaller $caller,
        Container $container,
        array $schemas,
        string $name,
        string $description,
        array $actions,
    ): void {
        $session = $container['userSession'];
        foreach ($actions as $nameOfAction => $action) {
            $target = $action[0];
            $actions[$nameOfAction][0] = static function (array $args, CallContext $context) use ($session, $caller, $target): mixed {
                if (!$session->isLogged() || !$session->isAdmin()) {
                    throw new ToolError('Access denied');
                }

                return is_string($target) ? $caller->call($target, $args) : $target($args, $context);
            };
        }
        self::group($registry, $caller, $schemas, $name, $description, $actions, ['admin']);
    }

    private static function callRoster(ProcedureCaller $caller, string $procedure, array $args): array
    {
        $result = $caller->call($procedure, $args);
        if (($result['ok'] ?? false) !== true) {
            throw new ToolError($procedure . ' refused: ' . ($result['reason'] ?? 'unexpected response'));
        }

        return $result;
    }

    private static function callOwnedWrite(ProcedureCaller $caller, string $procedure, array $args, ?array $row, string $ownerKey): mixed
    {
        if (empty($row[$ownerKey]) || (int) $row[$ownerKey] !== (int) $args[$ownerKey]) {
            throw new ToolError('Access denied');
        }

        try {
            return $caller->call($procedure, $args);
        } catch (ToolError $error) {
            // Return the same denial for missing records, mismatched owners, and denied project access.
            if ($error->getPrevious() instanceof AccessDeniedException) {
                throw new ToolError('Access denied', previous: $error);
            }
            throw $error;
        }
    }

    private static function relocateTask(ProcedureCaller $caller, Container $container, string $method, array $args): mixed
    {
        // Kanboard's relocation procedures authorize the destination project.
        $source = (int) $container['taskFinderModel']->getProjectId($args['task_id']);
        self::authorizeProjectWrite($container, $source, 'TaskProcedure', $method);
        return $caller->call($method, $args);
    }

    private static function authorizeProjectWrite(Container $container, int $project, string $procedure, string $method): void
    {
        $role = $container['projectUserRoleModel']->getUserRole($project, $container['userSession']->getId());
        if (!$project || !$container['apiProjectAuthorization']->isAllowed($procedure, $method, $role)) {
            throw new ToolError('Access denied');
        }
    }

    /** @param array<string, array{0: string|Closure, 1?: list<string>, 2?: list<string>, 3?: array<string, string>}> $actions */
    private static function group(
        ToolRegistry $registry,
        ProcedureCaller $caller,
        array $schemas,
        string $name,
        string $description,
        array $actions,
        array $profiles = ['full', 'admin'],
    ): void {
        $actions = array_map(static fn (array $action): array => $action + [1 => [], 2 => [], 3 => []], $actions);
        self::register($registry, $caller, new FoldSpec($name, $description, $actions, $schemas, profiles: $profiles));
    }

    private static function taskList(ProcedureCaller $caller, array $args): mixed
    {
        if (isset($args['project_id']) === isset($args['project_name'])) {
            throw new ToolError('list requires one of project_id or project_name', -32602);
        }
        if (isset($args['project_name'])) {
            $project = $caller->call('getProjectByName', ['name' => $args['project_name']]);
            $args['project_id'] = (int) $project['id'];
            unset($args['project_name']);
        }
        return $caller->call('getAllTasks', $args);
    }

    private static function overdue(ProcedureCaller $caller, array $args, CallContext $context): array
    {
        if (isset($args['project_id'])) {
            return $caller->call('getOverdueTasksByProject', $args);
        }
        if ($context->profile === 'admin') {
            return $caller->call('getOverdueTasks', []);
        }

        $tasks = [];
        foreach ($caller->call('getMyProjectsList', []) as $projectId => $name) {
            array_push($tasks, ...$caller->call('getOverdueTasksByProject', ['project_id' => (int) $projectId]));
        }
        return $tasks;
    }

    private static function hasTimer(ProcedureCaller $caller, array $args): bool
    {
        try {
            return $caller->call('hasSubtaskTimer', $args);
        } catch (ToolError $error) {
            // ProcedureCaller treats false as a failure. For this predicate it means the timer is off.
            if ($error->getPrevious() === null && $error->getMessage() === 'hasSubtaskTimer returned false') {
                return false;
            }
            throw $error;
        }
    }

    private static function projectList(ProcedureCaller $caller, string $scope, CallContext $context): array|object
    {
        if ($scope === 'all') {
            if ($context->profile !== 'admin') {
                throw new ToolError('The all scope requires the admin endpoint');
            }
            return $caller->call('getAllProjects', []);
        }

        $projects = $caller->call('getMyProjectsList', []);
        if ($scope === 'mine') {
            return $projects;
        }

        $visible = [];
        foreach ($projects as $projectId => $name) {
            $visible[] = $caller->call('getProjectById', ['project_id' => (int) $projectId]);
        }
        return $visible;
    }

    private static function fileMetadata(ProcedureCaller $caller, string $kind, array $args): array
    {
        $params = $kind === 'Project' ? $args : ['file_id' => $args['file_id']];
        $file = $caller->call("get{$kind}File", $params);
        if (empty($file)) {
            throw new ToolError('File not found');
        }
        $ownerKey = strtolower($kind) . '_id';
        if (isset($args[$ownerKey])) {
            self::requireOwner($file, $ownerKey, $args[$ownerKey], 'File');
        }
        return $file;
    }

    private static function requireOwner(array $row, string $key, int $id, string $label): void
    {
        if (!isset($row[$key]) || (int) $row[$key] !== $id) {
            throw new ToolError("$label not found in the supplied $key");
        }
    }

    private static function download(ProcedureCaller $caller, Container $container, string $kind, array $args): array
    {
        $file = self::fileMetadata($caller, $kind, $args);
        $limit = (int) $container['configModel']->get('mcpserver_max_file_bytes', self::DEFAULT_MAX_FILE_BYTES);
        self::checkFileSize((int) $file['size'], $limit);

        $params = $kind === 'Project' ? $args : ['file_id' => $args['file_id']];
        $base64 = $caller->call("download{$kind}File", $params);
        if ($base64 === '' && (int) $file['size'] > 0) {
            throw new ToolError('File contents could not be read');
        }
        $size = intdiv(strlen($base64), 4) * 3 - strspn(strrev(substr($base64, -2)), '=');
        self::checkFileSize($size, $limit);
        (new Metrics($container['db']))->recordFileDownloadSize($size);
        return array_replace($file, ['size' => $size, 'base64' => $base64]);
    }

    private static function checkFileSize(int $size, int $limit): void
    {
        if ($size > $limit) {
            throw new ToolError("File size of $size bytes exceeds the $limit-byte download limit", data: ['size' => $size, 'limit' => $limit], errorCode: -32000);
        }
    }
}
