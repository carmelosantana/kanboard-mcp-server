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
use Pimple\Container;

final class Folded
{
    private const DEFAULT_MAX_FILE_BYTES = 1024 * 1024;

    public static function register(ToolRegistry $registry, ProcedureCaller $caller, FoldSpec $spec): void
    {
        $annotations = ['destructiveHint' => $spec->confirm !== null];
        if ($spec->confirm !== null) {
            // Whatever its name or manifest says. Read-only tokens are filtered by this hint.
            $annotations['readOnlyHint'] = false;
        } elseif (str_ends_with($spec->name, '_read')) {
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

                if ($spec->confirm !== null) {
                    $value = $args[$spec->confirm] ?? null;
                    // Other JSON types would cast to a string the caller never had to repeat, such as null to ''.
                    if ((!is_string($value) && !is_int($value) && !is_float($value)) || ($args['confirm'] ?? null) !== (string) $value) {
                        throw new ToolError("confirm must repeat the value of $spec->confirm", -32602);
                    }
                }

                $params = [];
                foreach (array_merge($required, $optional) as $argument) {
                    if (array_key_exists($argument, $args)) {
                        $schema = $spec->argumentSchemas[$argument] ?? [];
                        $violation = ArgumentSchema::violation($schema, $args[$argument], $argument);
                        if ($violation !== null) {
                            throw new ToolError($violation, -32602);
                        }
                        if (is_array($args[$argument]) && ($schema['type'] ?? null) === 'object' && isset($schema['additionalProperties'])) {
                            ProcedureCaller::guardIds($args[$argument]);
                        }
                        $params[$renames[$argument] ?? $argument] = $args[$argument];
                    }
                }

                ProcedureCaller::guardIds($params);
                $result = is_string($target) ? $caller->call($target, $params) : $target($params, $context);
                return Scrub::secrets($result);
            },
            // The bundled Tool has no title of its own, so it is published as the older title annotation.
            annotations: $annotations + $spec->annotations + ($spec->title === null ? [] : ['title' => $spec->title]),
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
        $schemas['provider']['description'] = 'A provider from external_types, such as weblink.';
        $schemas['action_name']['description'] = 'An action from available_actions.';

        self::group($registry, $caller, $schemas, 'task_read', 'List the tasks (cards, tickets) of a project, look up a task by its external reference, or find '
            . 'overdue tasks. list needs project_id or project_name, and returns open tasks only unless status_id '
            . 'is 0 (closed); there is no paging. overdue covers one project or all of yours, and every project on '
            . 'the admin endpoint. For one task by id, use get_task; to filter by words, assignee or tag, '
            . 'search_tasks; for overdue tasks assigned to you, project_read my_overdue.', [
            'list' => [
                static fn (array $args) => self::taskList($caller, $args),
                [], ['project_id', 'project_name', 'status_id'],
            ],
            'overdue' => [
                static fn (array $args, CallContext $context) => self::overdue($caller, $args, $context),
                [], ['project_id'],
            ],
        ] + GoProfile::reads('task_read'));

        self::group($registry, $caller, $schemas, 'subtask_read', 'Read one subtask by id, check whether a timer is running on it, or get the hours that running timer '
            . 'has counted. timer and time_spent look at your own timer unless you pass user_id. time_spent is 0 '
            . 'when no timer is running: the total is the time_spent field that get returns. For all the subtasks '
            . 'of a task, use get_all_subtasks.', [
            'timer' => [
                static fn (array $args, CallContext $context) => $caller->call('hasSubtaskTimer', $args + ['user_id' => (int) $context->user['id']]),
                ['subtask_id'], ['user_id'],
            ],
            'time_spent' => [
                static fn (array $args, CallContext $context) => $caller->call('getSubtaskTimeSpent', $args + ['user_id' => (int) $context->user['id']]),
                ['subtask_id'], ['user_id'],
            ],
        ] + GoProfile::reads('subtask_read'));

        self::group($registry, $caller, $schemas, 'link_read', 'Read one task link, the external links (URLs) on a task, or the relation types. external_list lists '
            . 'a task\'s URLs and external_get reads one; external_types and external_deps give the type and '
            . 'dependency values that link_write external_create takes. types, by_id and by_label read relation '
            . 'types such as blocks, for application administrators only. For the tasks linked to a task, use '
            . 'get_all_task_links.', [
            'external_deps' => ['getExternalTaskLinkProviderDependencies', ['provider'], [], ['provider' => 'providerName']],
            'external_get' => [
                static function (array $args) use ($caller): array {
                    $link = $caller->call('getExternalTaskLinkById', $args);
                    self::requireOwner($link, 'task_id', $args['task_id'], 'External link');
                    return $link;
                },
                ['task_id', 'link_id'],
            ],
        ] + GoProfile::reads('link_read'));

        self::group($registry, $caller, $schemas, 'tag_read', 'List tags (labels) with their ids and colors: all tags you can see, or the tags of one project. all '
            . 'returns the global tags and those of your active projects, or every tag for an administrator. by_project '
            . 'leaves out global tags. For the tags on one task, use get_task_tags.', GoProfile::reads('tag_read'));

        self::group($registry, $caller, $schemas, 'metadata_read', 'Read the custom metadata (name and value pairs) stored on a task or a project, all of it or one '
            . 'value by name. A name that is not set returns an empty string. For normal fields such as title or '
            . 'assignee, use get_task or project_read.', GoProfile::reads('metadata_read'));

        self::group($registry, $caller, $schemas, 'file_read', 'List the files attached to a task or a project, get the details of one file, or download it with its '
            . 'contents as base64. A download over the server\'s file size limit (1 MiB by default) is refused, so '
            . 'check size with task_get or project_get first. To attach a file, use file_write.', [
            'project_get' => [
                static fn (array $args) => self::fileMetadata($caller, 'Project', $args),
                ['project_id', 'file_id'],
            ],
            'project_download' => [
                static fn (array $args) => self::download($caller, $container, 'Project', $args),
                ['project_id', 'file_id'],
            ],
            'task_get' => [
                static fn (array $args) => self::fileMetadata($caller, 'Task', $args),
                ['file_id'], ['task_id'],
            ],
            'task_download' => [
                static fn (array $args) => self::download($caller, $container, 'Task', $args),
                ['file_id'], ['task_id'],
            ],
        ] + GoProfile::reads('file_read'));

        self::group($registry, $caller, $schemas, 'project_read', 'List projects (boards), get one by id, name or identifier, or read its members, roles, activity and '
            . 'progress. list returns your projects in full, disabled ones too; scope mine gives an id to name map. '
            . 'members lists everyone with access, assignable leaves out viewers. activity returns the last 50 '
            . 'events of a project, my_activity the last 100 across your active projects, my_overdue the overdue tasks assigned to '
            . 'you. progress, task_progress, milestone_progress, xp and xp_leaderboard need the TimeReport plugin. '
            . 'For columns or cards, use get_columns or board_read.', [
            'list' => [
                static fn (array $args, CallContext $context) => self::projectList($caller, $args['scope'] ?? 'visible', $context),
                [], ['scope'],
            ],
        ] + GoProfile::reads('project_read'));

        self::group($registry, $caller, $schemas, 'board_read', 'Read the structure of a project board: columns, swimlanes, categories, task colors and automatic '
            . 'actions. board returns the active swimlanes with every task in them, closed ones too, so it can be '
            . 'large; to list tasks, use task_read. swimlanes includes disabled ones, active_swimlanes does not. '
            . 'actions lists a project\'s automatic actions (project managers only); available_actions and '
            . 'compatible_events give the names that board_write action_create takes. For columns alone, use '
            . 'get_columns.', GoProfile::reads('board_read'));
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
        $schemas['user_id']['description'] = 'Target user for assignment or project membership. For assign, 0 unassigns.';
        $schemas['owner_id']['description'] = 'Target assignee for a task or owner for a project update.';
        $schemas['due_date']['description'] = 'Due date (YYYY-MM-DD). Empty clears it.';
        $schemas['blob']['description'] = 'Base64-encoded file contents.';
        $schemas['role']['description'] = 'project-manager, project-member or project-viewer.';
        $schemas['dependency']['description'] = 'A value from link_read external_deps, such as related.';
        $schemas['values']['description'] = 'Names mapped to values.';
        $schemas['action_name']['description'] = 'An action from board_read available_actions.';
        $schemas['event_name']['description'] = 'An event from board_read compatible_events.';
        $schemas['params']['description'] = 'Exactly the parameters the automatic action requires.';
        $taskPlacement = ['swimlane_id', 'column_id', 'category_id', 'owner_id'];

        $schemas['force'] = [
            'type' => 'boolean',
            'description' => 'Reassign a task that another user holds. Without it, assign only takes a task that is unassigned or yours.',
        ];
        $taskWrite = 'Assign, unassign or reopen a task (card, ticket), set its due date, or move or copy it to another '
            . 'project. assign is a claim: it is refused with a Conflict naming the holder when another user '
            . 'already holds the task. user_id 0 unassigns. set_due with an empty due_date clears it. transfer '
            . 'moves the task and reopens it if it was closed; copy returns the new task id. Both match column, '
            . 'swimlane and category by name unless you give ids. To close a task, use close_task; for other '
            . 'fields, update_task; within a board, move_task_position.';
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
        self::group($registry, $caller, $schemas, 'subtask_write', 'Start or stop your own timer on a subtask. start_timer fails if your timer is already running on it; '
            . 'stop_timer adds the hours to the subtask\'s time spent. To add a subtask use create_subtask, to edit '
            . 'or finish one use update_subtask.', [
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
        self::group($registry, $caller, $schemas, 'comment_write', 'Edit a comment that you wrote on a task. update replaces its whole text, and is refused for another '
            . 'user\'s comment. To add a comment, use create_comment; to remove yours, use delete with kind comment.', [
            'update' => ['updateComment', ['id', 'content']],
        ]);
        self::group($registry, $caller, $schemas, 'file_write', 'Upload a file (attachment) to a task or a project as yourself, with its contents as base64, and '
            . 'return the file id. The whole request must stay under 8 MiB, or the server\'s own limit if that is '
            . 'lower. To list or download files, use file_read; to remove one, use delete.', [
            'project_upload' => ['createProjectFile', ['project_id', 'filename', 'blob']],
            'task_upload' => ['createTaskFile', ['project_id', 'task_id', 'filename', 'blob']],
        ]);

        self::group($registry, $caller, $schemas, 'link_write', 'Change a link between tasks, attach or edit an external link (URL) on a task, or manage relation '
            . 'types. update_task_link sets the other task and the relation of an existing link. external_create '
            . 'detects the type unless you give one; link_read external_deps lists the dependency values. '
            . 'create_type and update_type add and rename relation types such as blocks, for application '
            . 'administrators only. To link two tasks, use create_task_link; to remove a link, use delete.', [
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
        self::group($registry, $caller, $tagSchemas, 'tag_write', 'Create a tag (label) in a project, rename or recolor a tag, or set the tags on a task. set_task_tags '
            . 'takes tag names and replaces every tag on the task: it creates missing tags, and an empty list '
            . 'removes them all. update clears the tag\'s color unless you pass color_id. To read tags, use tag_read '
            . 'or get_task_tags; to delete a tag, use delete.', [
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
        self::group($registry, $caller, $schemas, 'metadata_write', 'Save custom metadata (name and value pairs) on a task or a project. The names you pass are added or '
            . 'overwritten and the others are kept. On a project it needs the project manager role. To remove a '
            . 'name, use delete with kind task_metadata or project_metadata. For normal fields such as title, use '
            . 'update_task or project_write.', [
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
        self::group($registry, $caller, $schemas, 'project_write', 'Create a project (board), edit it, enable or disable it, turn its public link on or off, and manage '
            . 'its members and groups. create needs the application manager role; create_private makes a private '
            . 'project for yourself. The other actions need the project manager role. public_on lets anyone with '
            . 'the link see the board. member_add and group_add give a user or group access, as project-member '
            . 'unless you pass a role; member_role and group_role change it. disable keeps the data. To delete a '
            . 'project or remove a member, use delete; for columns, board_write.', [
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

        self::group($registry, $caller, $schemas, 'board_write', 'Set up a project board: create and edit columns, categories and swimlanes, reorder columns and '
            . 'swimlanes, enable or disable swimlanes, and add automatic actions. Needs the project manager role. '
            . 'column_update resets task_limit to 0 and empties the description unless you pass them; '
            . 'category_update and swimlane_update keep what you leave out. columns_reorder and swimlane_position '
            . 'move one item, with positions from 1. To delete any of these, use delete; to move a task, use '
            . 'move_task_position.', [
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
        $schemas['role']['description'] = 'app-admin, app-manager or app-user.';
        $schemas['kind']['description'] = 'Client name such as claude or codex: lowercase letters, digits and hyphens.';

        self::adminGroup($registry, $caller, $container, $schemas, 'user_read', 'List users, get one by id or by username, or read agents, user groups and application roles. For '
            . 'application administrators only. agents lists the roster of the Agents plugin with each agent\'s '
            . 'owner. group_members lists the members of a group, member_groups the groups of a user. For the '
            . 'members of a project, use project_read; for yourself, whoami.', [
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

        self::adminGroup($registry, $caller, $container, $schemas, 'user_write', 'Create, edit, enable or disable users and agents, and manage user groups and their members. For '
            . 'application administrators only. A new user gets the app-user role unless you pass one. update '
            . 'cannot change a password. agent_create adds an agent owned by a person to the roster of the Agents '
            . 'plugin and returns no token: an administrator creates its MCP token in Kanboard. It can disable a '
            . 'user but never delete one. To delete a group or remove its members, use delete; for project access, '
            . 'project_write.', [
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
                        'note' => "The issued token was discarded. Create a named MCP token for {$agent['username']}"
                            . ' under Profile > MCP tokens as an administrator, then install it with install-token.sh.',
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
        return array_replace($file, ['size' => $size, 'base64' => $base64]);
    }

    private static function checkFileSize(int $size, int $limit): void
    {
        if ($size > $limit) {
            throw new ToolError("File size of $size bytes exceeds the $limit-byte download limit", data: ['size' => $size, 'limit' => $limit], errorCode: -32000);
        }
    }
}
