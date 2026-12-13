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
        // Reuse the captured Go schemas, including the order and descriptions of their fields.
        $definitions = array_column(json_decode(
            file_get_contents(__DIR__ . '/../docs/go-tools.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        ), null, 'name');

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
            $description = match ($name) {
                'artifact' => str_replace(', remove and import', ' and import', $definition['description'])
                    . ' To remove an artifact, use delete with kind=artifact. Read local files on the client and pass their contents inline.',
                'create_comment' => 'Create a new comment. Returns its id and a ready-to-paste cite.',
                'update_task', 'update_subtask' => $definition['description']
                    . '. Empty strings, zero values, and empty lists are ignored. These values cannot clear fields or unassign users.'
                    . ($name === 'update_task' ? ' owner_id is a claim: it is refused with a Conflict naming the holder when another'
                        . ' user holds the task (task_write assign with force=true reassigns).' : ''),
                default => $definition['description'],
            };

            $registry->add(new Tool(
                $name,
                $description,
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
                hot: true,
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
