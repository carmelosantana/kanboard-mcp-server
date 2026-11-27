<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Tools;

use CarmeloSantana\PHPAgents\Mcp\Server\CallContext;
use CarmeloSantana\PHPAgents\Mcp\Server\Tool;
use CarmeloSantana\PHPAgents\Mcp\Server\ToolError;
use CarmeloSantana\PHPAgents\Mcp\Server\ToolRegistry;
use Closure;
use Kanboard\Plugin\McpServer\Mcp\ProcedureCaller;
use Kanboard\Plugin\McpServer\Mcp\Scrub;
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
            static function (array $args, CallContext $context) use ($spec, $caller, $readOnly): mixed {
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

                $result = is_string($target) ? $caller->call($target, $params) : $target($params, $context);
                return $readOnly ? Scrub::secrets($result) : $result;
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

        self::readGroup($registry, $caller, $schemas, 'task_read', 'List tasks in a project, look up a reference, or find overdue tasks.', [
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

        self::readGroup($registry, $caller, $schemas, 'subtask_read', 'Read a subtask, timer state, or tracked time. Timer and time spent default to the caller.', [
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

        self::readGroup($registry, $caller, $schemas, 'link_read', 'Read relation types and a task’s internal or external links.', [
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

        self::readGroup($registry, $caller, $schemas, 'tag_read', 'List all tags or a project’s tags.', [
            'all' => ['getAllTags'],
            'by_project' => ['getTagsByProject', ['project_id']],
        ]);

        self::readGroup($registry, $caller, $schemas, 'metadata_read', 'Read all metadata or a named value on a task or project.', [
            'task' => ['getTaskMetadata', ['task_id']],
            'task_by_name' => ['getTaskMetadataByName', ['task_id', 'name']],
            'project' => ['getProjectMetadata', ['project_id']],
            'project_by_name' => ['getProjectMetadataByName', ['project_id', 'name']],
        ]);

        self::readGroup($registry, $caller, $schemas, 'file_read', 'List attachments, read attachment metadata, or download metadata plus base64 contents within the file size limit.', [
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

        self::readGroup($registry, $caller, $schemas, 'project_read', 'Read projects, activity, member roles, progress, and XP. Progress and XP require TimeReport.', [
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

        self::readGroup($registry, $caller, $schemas, 'board_read', 'Read board structure, colors, and automatic actions.', [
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

    /** @param array<string, array{0: string|Closure, 1?: list<string>, 2?: list<string>, 3?: array<string, string>}> $actions */
    private static function readGroup(
        ToolRegistry $registry,
        ProcedureCaller $caller,
        array $schemas,
        string $name,
        string $description,
        array $actions,
    ): void {
        $actions = array_map(static fn (array $action): array => $action + [1 => [], 2 => [], 3 => []], $actions);
        self::register($registry, $caller, new FoldSpec($name, $description, $actions, $schemas, profiles: ['full', 'admin']));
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
        return array_replace($file, ['size' => $size, 'base64' => $base64]);
    }

    private static function checkFileSize(int $size, int $limit): void
    {
        if ($size > $limit) {
            throw new ToolError("File size of $size bytes exceeds the $limit-byte download limit", data: ['size' => $size, 'limit' => $limit], errorCode: -32000);
        }
    }
}
