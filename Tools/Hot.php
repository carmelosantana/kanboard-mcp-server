<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Tools;

use BadFunctionCallException;
use McpServerVendor\PHPAgents\Mcp\Server\CallContext;
use McpServerVendor\PHPAgents\Mcp\Server\Tool;
use McpServerVendor\PHPAgents\Mcp\Server\ToolError;
use McpServerVendor\PHPAgents\Mcp\Server\ToolRegistry;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\McpServer\Mcp\ProcedureCaller;
use Kanboard\Plugin\McpServer\Mcp\Scrub;

final class Hot
{
    private const TOOLS = [
        'artifact' => null,
        'close_task' => 'closeTask',
        'create_comment' => 'createComment',
        'create_subtask' => 'createSubtask',
        'create_task' => 'createTask',
        'create_task_link' => 'createTaskLink',
        'get_all_subtasks' => 'getAllSubtasks',
        'get_all_task_links' => 'getAllTaskLinks',
        'get_columns' => 'getColumns',
        'get_comment' => 'getComment',
        'get_me' => 'getMe',
        'get_task' => 'getTask',
        'get_task_comments' => 'getAllComments',
        'get_task_tags' => 'getTaskTags',
        'move_task_position' => 'moveTaskPosition',
        'search_tasks' => 'searchTasks',
        'update_subtask' => 'updateSubtask',
        'update_task' => 'updateTask',
    ];

    /**
     * Clients that defer tools match on name and description only, so each one says in plain words what it does and
     * names the tool to use instead. The core list carries all of them: keep them short (DescriptionTest).
     */
    private const DESCRIPTIONS = [
        'artifact' => 'Publish, read, list, import, share and comment on Broadside artifacts: HTML or Markdown pages inside '
            . 'a Kanboard project. Call contract once before writing a page. publish (inline html or markdown) and '
            . 'import (existing content, restyled to fit) return the page\'s url; artifact_id adds a new version. '
            . 'file_path is refused: pass file contents inline. submissions returns form and poll answers, share '
            . 'turns the public link on or off. comments and submissions return 100 rows by default, at most 500; '
            . 'page with since_id. reply posts a comment, or answers one with parent_id. To remove an artifact, use delete. Needs the Broadside '
            . 'plugin.',
        'close_task' => 'Close a finished task (card, ticket) by id. It stays in its column, and all its subtasks are marked '
            . 'done. To reopen it, use task_write open; to remove it for good, use delete.',
        'create_comment' => 'Add a comment to a task (card, ticket) as yourself, in Markdown. Returns its id and a ready-to-paste '
            . 'cite. To edit a comment you wrote, use comment_write.',
        'create_subtask' => 'Add a subtask (checklist item) to a task and return its id. Optionally set the assignee, status and '
            . 'hours. For a separate card, use create_task.',
        'create_task' => 'Create a task (card, ticket, issue) in a project and return its id. Needs the project\'s exact name, '
            . 'not its id. Without column_id and swimlane_id it goes to the first of each. You are its creator. To '
            . 'change an existing task, use update_task.',
        'create_task_link' => 'Link two tasks with a relation such as blocks or relates to. link_id is the id of the relation type; '
            . 'only application administrators can list those, with link_read types. The other task gets the '
            . 'opposite relation. Returns the task link id. To attach a URL, use link_write.',
        'get_all_subtasks' => 'List the subtasks (checklist items) of a task with their ids, status (0 todo, 1 in progress, 2 '
            . 'done), assignee and hours. For one subtask or a running timer, use subtask_read.',
        'get_all_task_links' => 'List the tasks linked to a task, with the relation, title, project, column and assignee. In each row '
            . 'id is the link and task_id is the other task. For URLs attached to a task, use link_read '
            . 'external_list.',
        'get_columns' => 'List the columns of a project board in order, with ids, titles and task limits. Pass project_id as a '
            . 'string. For swimlanes, categories or the whole board, use board_read.',
        'get_comment' => 'Read one full comment by id, with its author and dates. Find ids with get_task_comments and '
            . 'index_only.',
        'get_me' => 'Get your own Kanboard user profile: id, username, name, email and application role. For project '
            . 'roles, token scope and server versions, use whoami.',
        'get_task' => 'Get one task (card, ticket) by its id: title, description, dates, priority, url and the ids of its '
            . 'project, column and assignee. Comments, subtasks and tags have their own tools. To find a task by '
            . 'words use search_tasks; by project or external reference, task_read.',
        'get_task_comments' => 'Read the comments on a task, oldest first. Threads can be tens of KB: pass last for the newest N, or '
            . 'index_only for ids, authors and 120-character previews, then get_comment for one full comment.',
        'get_task_tags' => 'List the tags (labels) on one task, as a map of tag id to name. For all the tags of a project, use '
            . 'tag_read; to change a task\'s tags, use tag_write.',
        'move_task_position' => 'Move a task (card) to another column, swimlane or position on the same board. position starts at 1; '
            . 'swimlane_id 0 keeps the current swimlane. Moving alone does not close it: use close_task. To move it '
            . 'to another project, use task_write transfer.',
        'search_tasks' => 'Search the tasks (cards, tickets) of one project with Kanboard\'s filter syntax. Plain words match '
            . 'titles by default; filters include status:open, assignee:me, column:, tag:, due: and description:. '
            . 'Finds closed tasks too unless you add status:open, with no paging. To list a project without a '
            . 'query, use task_read.',
        'update_subtask' => 'Edit a subtask: title, assignee, status (1 in progress, 2 done) or hours. Empty strings, zero '
            . 'values, and empty lists are ignored, so this cannot clear fields or unassign users, or set status '
            . 'back to 0 (todo). To run a timer, use subtask_write.',
        'update_task' => 'Edit a task (card, ticket): title, description, assignee, dates, color, priority, category or tags '
            . '(replaces the list). Empty strings, zero values, and empty lists are ignored, so this cannot clear '
            . 'fields or unassign users. owner_id is a claim: it is refused with a Conflict naming the holder when '
            . 'another user holds the task. To reassign, unassign or clear the due date, use task_write; to change '
            . 'column, move_task_position.',
    ];

    // The object keys keep collection results compatible with MCP structured content.
    private const COLLECTIONS = [
        'search_tasks' => 'tasks',
        'get_all_subtasks' => 'subtasks',
        'get_task_comments' => 'comments',
        'get_all_task_links' => 'links',
    ];

    private const ARTIFACT_ACTIONS = [
        'publish' => ['artifactPublish', ['project_id', 'title', 'artifact_id', 'task_id', 'source_url']],
        'read' => ['artifactGet', ['artifact_id', 'version']],
        'list' => ['artifactList', ['project_id']],
        'contract' => ['artifactGetContract', []],
        'import' => ['artifactImport', ['project_id', 'title', 'artifact_id', 'source_url']],
        'comments' => ['artifactCommentList', ['project_id', 'since_id', 'limit', 'artifact_id']],
        'reply' => ['artifactCommentCreate', ['artifact_id', 'body', 'parent_id', 'quote']],
        'submissions' => ['artifactSubmissionList', ['artifact_id', 'form_key', 'since_id', 'limit']],
        'share' => ['artifactShare', ['artifact_id', 'enabled']],
    ];

    public static function register(ToolRegistry $registry, ProcedureCaller $caller): void
    {
        $definitions = GoProfile::catalog();

        foreach (self::TOOLS as $name => $procedure) {
            $definition = $definitions[$name];
            $schema = $definition['inputSchema'];
            if ($name === 'create_task') {
                // The forwarded fields derive from this schema. Kanboard supplies the session creator.
                unset($schema['properties']['creator_id']);
            }
            if ($name === 'artifact') {
                $schema['properties']['action']['enum'] = array_values(array_intersect(
                    $schema['properties']['action']['enum'],
                    array_keys(self::ARTIFACT_ACTIONS),
                ));
            }
            $properties = $schema['properties'];
            if ($properties === []) {
                $schema['properties'] = (object) [];
            }

            $registry->add(new Tool(
                $name,
                self::DESCRIPTIONS[$name],
                $schema,
                static function (array $args, CallContext $context) use ($caller, $name, $procedure, $properties, $schema): mixed {
                    $args = array_intersect_key($args, $properties);
                    if ($name === 'artifact') {
                        return Scrub::secrets(self::artifact($caller, $args));
                    }

                    foreach ($args as $key => $value) {
                        if ($properties[$key]['type'] === 'number') {
                            $args[$key] = (int) $value;
                        }
                    }
                    if (in_array($name, ['create_task', 'update_task', 'create_subtask', 'update_subtask', 'create_comment'], true)) {
                        $args = array_intersect_key($args, array_flip($schema['required'])) + self::omitDefaults($args);
                    }

                    return Scrub::secrets(self::call($caller, $name, $procedure, $args, $context));
                },
                outputSchema: self::outputSchema($name),
                annotations: [
                    'readOnlyHint' => str_starts_with($name, 'get_') || $name === 'search_tasks',
                    'destructiveHint' => false,
                ],
                profiles: ['core', 'full', 'admin'],
            ));
        }
    }

    private static function call(ProcedureCaller $caller, string $name, string $procedure, array $args, CallContext $context): mixed
    {
        $taskId = $args['task_id'] ?? null;
        if ($name === 'get_task_comments') {
            $result = $caller->call($procedure, ['task_id' => $taskId]);
            return ['comments' => self::comments($result, $args['last'] ?? 0, $args['index_only'] ?? false)];
        }
        if ($name === 'create_task') {
            $project = $caller->call('getProjectByName', ['name' => $args['project_name']]);
            $args['project_id'] = self::projectId((string) ($project['id'] ?? ''));
            unset($args['project_name']);
        }
        if ($name === 'get_columns') {
            $args['project_id'] = self::projectId($args['project_id']);
        }
        if ($name === 'update_subtask') {
            $subtask = $caller->call('getSubtask', ['subtask_id' => $args['id']]);
            if (!isset($subtask['task_id']) || (int) $subtask['task_id'] !== $taskId) {
                throw new ToolError('Subtask does not belong to task_id', -32602);
            }
        }
        if ($name === 'move_task_position') {
            self::checkBoardPosition($caller, $args);
        }
        if ($name === 'update_task' && isset($args['owner_id'])) {
            $ownerId = $args['owner_id'];
            unset($args['owner_id']);
            if (array_keys($args) === ['id']) {
                return $caller->assignTask($args['id'], $ownerId);
            }
            // A held task is refused before any field is written. The other fields go first, so a field Kanboard
            // refuses leaves the assignee alone; the claim itself is the last, atomic step.
            $caller->checkTaskAssignment($args['id'], $ownerId);
            $caller->call($procedure, $args);
            return $caller->assignTask($args['id'], $ownerId);
        }
        if ($name === 'create_comment') {
            $args['user_id'] ??= (int) $context->user['id'];
            if (isset($args['visibility']) && !in_array($args['visibility'], [Role::APP_USER, Role::APP_MANAGER, Role::APP_ADMIN], true)) {
                throw new ToolError('Invalid visibility', -32602);
            }
        }

        $result = $caller->call($procedure, $args);
        if ($name === 'create_comment') {
            $id = (int) $result;
            return ['id' => $id, 'cite' => "cite: #$taskId c$id"];
        }
        if (isset(self::COLLECTIONS[$name])) {
            return [self::COLLECTIONS[$name] => $result];
        }
        if ($name === 'get_task' && empty($result)) {
            throw new ToolError('Task not found');
        }
        return $result;
    }

    private static function checkBoardPosition(ProcedureCaller $caller, array $args): void
    {
        // The position procedure authorizes the supplied project before updating by task ID.
        $task = $caller->call('getTask', ['task_id' => $args['task_id']]);
        $column = $caller->call('getColumn', ['column_id' => $args['column_id']]);
        $projectId = $args['project_id'];
        if ((int) ($task['project_id'] ?? 0) !== $projectId || (int) ($column['project_id'] ?? 0) !== $projectId) {
            throw new ToolError('Task and column must belong to project_id', -32602);
        }
        if ($args['swimlane_id'] !== 0) {
            $swimlane = $caller->call('getSwimlane', ['swimlane_id' => $args['swimlane_id']]);
            if ((int) ($swimlane['project_id'] ?? 0) !== $projectId) {
                throw new ToolError('Swimlane must belong to project_id', -32602);
            }
        }
    }

    private static function projectId(string $value): int
    {
        if (!preg_match('/^([+-]?)([0-9]+)$/D', $value, $parts)) {
            throw new ToolError('Invalid project_id', -32602);
        }

        $digits = ltrim($parts[2], '0');
        $decimal = $digits === '' ? '0' : ($parts[1] === '-' ? '-' : '') . $digits;
        $id = (int) $decimal;
        if ((string) $id !== $decimal) {
            throw new ToolError('Invalid project_id', -32602);
        }
        return $id;
    }

    private static function omitDefaults(array $args): array
    {
        return array_filter($args, static fn (mixed $value): bool => !in_array($value, ['', 0, 0.0, []], true));
    }

    private static function comments(array $comments, int $last, bool $indexOnly): array
    {
        usort($comments, static fn (array $a, array $b): int =>
            [(int) $a['date_creation'], (int) $a['id']] <=> [(int) $b['date_creation'], (int) $b['id']]);
        if ($last > 0) {
            $comments = array_slice($comments, -$last);
        }
        if (!$indexOnly) {
            return $comments;
        }

        return array_map(static function (array $comment): array {
            $preview = implode(' ', preg_split('/[\r\n]+/', $comment['comment'], flags: PREG_SPLIT_NO_EMPTY));
            if (mb_strlen($preview, 'UTF-8') > 120) {
                $preview = mb_substr($preview, 0, 120, 'UTF-8') . '…';
            }

            return array_intersect_key($comment, array_flip(['id', 'user_id', 'username', 'name', 'date_creation']))
                + ['preview' => $preview];
        }, $comments);
    }

    private static function outputSchema(string $name): ?array
    {
        $id = ['type' => ['integer', 'string']];
        $text = ['type' => 'string'];
        $fields = match ($name) {
            'get_task', 'search_tasks' => ['id' => $id, 'project_id' => $id, 'title' => $text],
            'get_all_subtasks' => ['id' => $id, 'task_id' => $id, 'title' => $text],
            'get_task_comments' => ['id' => $id, 'user_id' => $id, 'date_creation' => $id],
            'get_all_task_links' => ['id' => $id, 'task_id' => $id, 'title' => $text, 'label' => $text],
            default => null,
        };
        if ($fields === null) {
            return null;
        }

        $row = ['type' => 'object', 'properties' => $fields, 'required' => array_keys($fields)];
        if ($name === 'get_task_comments') {
            $row['properties'] += ['comment' => $text, 'preview' => $text];
            $row['anyOf'] = [['required' => ['comment']], ['required' => ['preview']]];
        }
        if ($name === 'get_task') {
            return $row;
        }

        $key = self::COLLECTIONS[$name];
        return [
            'type' => 'object',
            'properties' => [$key => ['type' => 'array', 'items' => $row]],
            'required' => [$key],
        ];
    }

    private static function artifact(ProcedureCaller $caller, array $args): mixed
    {
        $action = $args['action'];
        [$procedure, $fields] = self::ARTIFACT_ACTIONS[$action];
        $params = self::omitDefaults(array_intersect_key($args, array_flip($fields)));

        if ($action === 'publish' || $action === 'import') {
            if (($args['file_path'] ?? '') !== '') {
                throw new ToolError('Read file_path on the client and pass the contents inline', -32602);
            }
            if ($action === 'publish') {
                $html = $args['html'] ?? '';
                $body = $html !== '' ? $html : ($args['markdown'] ?? '');
                if ($body === '') {
                    throw new ToolError('Give inline html or markdown', -32602);
                }
                $params += ['body' => $body, 'type' => $html !== '' ? 'html' : 'markdown'];
            } else {
                if (($args['content'] ?? '') === '') {
                    throw new ToolError('Give inline content', -32602);
                }
                $format = $args['format'] ?? '';
                $params += ['content' => $args['content'], 'format' => $format === '' ? 'html' : $format];
            }
        }
        if ($action === 'share' && !isset($params['enabled'])) {
            throw new ToolError('share needs enabled: true or false', -32602);
        }

        try {
            return $caller->call($procedure, $params);
        } catch (ToolError $error) {
            if ($error->errorCode === -32601 || $error->getPrevious() instanceof BadFunctionCallException) {
                throw new ToolError("Broadside plugin not installed on this Kanboard (method $procedure)", previous: $error);
            }
            throw $error;
        }
    }
}
