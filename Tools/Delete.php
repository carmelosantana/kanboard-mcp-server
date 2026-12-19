<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Tools;

use McpServerVendor\PHPAgents\Mcp\Server\Tool;
use McpServerVendor\PHPAgents\Mcp\Server\ToolError;
use McpServerVendor\PHPAgents\Mcp\Server\ToolRegistry;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Api\Authorization\ProjectAuthorization;
use Kanboard\Api\Authorization\TaskAuthorization;
use Kanboard\Plugin\McpServer\Mcp\ProcedureCaller;
use Pimple\Container;

final class Delete
{
    // Each kind gives the procedure, its ID parameter, any required scope or key,
    // and the model to verify ownership with when the procedure accepts a parent ID.
    private const KINDS = [
        'task' => ['removeTask', 'task_id'],
        'subtask' => ['removeSubtask', 'subtask_id'],
        'comment' => ['removeComment', 'comment_id'],
        'task_link' => ['removeTaskLink', 'task_link_id'],
        'external_link' => ['removeExternalTaskLink', 'link_id', 'task_id', 'taskExternalLinkModel'],
        'link_type' => ['removeLink', 'link_id'],
        'tag' => ['removeTag', 'tag_id'],
        'task_metadata' => ['removeTaskMetadata', 'task_id', 'name'],
        'project_metadata' => ['removeProjectMetadata', 'project_id', 'name'],
        'task_file' => ['removeTaskFile', 'file_id'],
        'project_file' => ['removeProjectFile', 'file_id', 'project_id', 'projectFileModel'],
        'column' => ['removeColumn', 'column_id'],
        'category' => ['removeCategory', 'category_id'],
        'swimlane' => ['removeSwimlane', 'swimlane_id', 'project_id', 'swimlaneModel'],
        'action' => ['removeAction', 'action_id'],
        'project' => ['removeProject', 'project_id'],
        'project_member' => ['removeProjectUser', 'user_id', 'project_id'],
        'project_group' => ['removeProjectGroup', 'group_id', 'project_id'],
    ];

    private const ADMIN_KINDS = [
        'group' => ['removeGroup', 'group_id'],
        'group_member' => ['removeGroupMember', 'user_id', 'group_id'],
    ];

    public static function idParameter(string $kind): string
    {
        return (self::KINDS + self::ADMIN_KINDS)[$kind][1];
    }

    /** The host builds a separate registry for each route profile to advertise its own enum. */
    public static function register(ToolRegistry $registry, ProcedureCaller $caller, Container $container, string $profile): void
    {
        $kinds = ['artifact' => ['artifactRemove', 'artifact_id']] + match ($profile) {
            'core' => [],
            'admin' => self::KINDS + self::ADMIN_KINDS,
            default => self::KINDS,
        };
        $id = ['type' => 'integer', 'minimum' => 1];
        $properties = [
            'kind' => ['type' => 'string', 'enum' => array_keys($kinds)],
            'id' => $id + ['description' => $profile === 'core'
                ? 'Artifact ID.'
                : 'Target ID. For metadata, use the task or project ID. For membership, use the user or group being removed.'],
            'confirm_id' => $id + ['description' => 'Repeat the target ID to confirm deletion.'],
        ];
        if ($profile !== 'core') {
            $properties += [
                'task_id' => $id + ['description' => 'Parent task for external_link.'],
                'project_id' => $id + ['description' => 'Parent project for project_file, swimlane, project_member, and project_group.'],
                'name' => ['type' => 'string', 'description' => 'Key for task_metadata and project_metadata.'],
            ];
        }
        if ($profile === 'admin') {
            $properties['group_id'] = $id + ['description' => 'Parent group for group_member.'];
        }

        $registry->add(new Tool(
            'delete',
            $profile === 'core'
                ? 'Permanently delete a Broadside artifact (a page in a project). Repeat its id as confirm_id. '
                    . 'No tool brings it back.'
                : 'Permanently delete one Kanboard record, or remove a user or group from a project. kind is a '
                    . 'task, subtask, comment, task link, external link, link type, tag, task or project metadata, '
                    . 'task or project file, column, category, swimlane, automatic action, artifact, project, '
                    . 'project member or project group. Nothing can be undone: to finish a task use close_task, to '
                    . 'retire a project use project_write disable. Repeat id as confirm_id. Only your own comments '
                    . 'can be deleted, and link types only by application administrators. Empty a column or '
                    . 'swimlane first.'
                    . ($profile === 'admin' ? ' Here kind can also be a user group or a group member.' : ''),
            ['type' => 'object', 'properties' => $properties, 'required' => ['kind', 'id', 'confirm_id']],
            static function (array $args) use ($caller, $container, $kinds): mixed {
                if ($args['confirm_id'] !== $args['id']) {
                    throw new ToolError('confirm_id must match id', -32602);
                }

                ProcedureCaller::guardIds($args);
                $kind = $args['kind'];
                [$procedure, $idParameter, $extra, $ownerModel] = $kinds[$kind] + [2 => null, 3 => null];
                $params = [$idParameter => $args['id']];
                if ($extra !== null) {
                    if (!isset($args[$extra])) {
                        throw new ToolError("$kind requires $extra", -32602);
                    }
                    $params[$extra] = $args[$extra];
                }

                // Older Kanboard versions authorize against the supplied parent without checking the record.
                if ($ownerModel !== null) {
                    $row = $container[$ownerModel]->getById($args['id']);
                    if (!isset($row[$extra]) || (int) $row[$extra] !== (int) $args[$extra]) {
                        throw new ToolError('Access denied');
                    }
                }

                self::authorizeMetadataRemoval($container, $kind, $args['id']);
                return $caller->call($procedure, $params);
            },
            annotations: ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => false],
            profiles: [$profile],
        ));
    }

    private static function authorizeMetadataRemoval(Container $container, string $kind, int|float $id): void
    {
        // Older metadata procedures use the default read-level project ACL for removal.
        try {
            match ($kind) {
                'task_metadata' => TaskAuthorization::getInstance($container)->check('TaskProcedure', 'updateTask', $id),
                'project_metadata' => ProjectAuthorization::getInstance($container)->check('ProjectProcedure', 'updateProject', $id),
                default => null,
            };
        } catch (AccessDeniedException $error) {
            throw new ToolError('Access denied', previous: $error);
        }
    }
}
