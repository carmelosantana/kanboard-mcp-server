<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Tools;

use Kanboard\Plugin\McpServer\Mcp\ProcedureCaller;
use Kanboard\Plugin\McpServer\Mcp\Scrub;
use McpServerVendor\PHPAgents\Mcp\Server\CallContext;
use McpServerVendor\PHPAgents\Mcp\Server\SchemaValidator;
use McpServerVendor\PHPAgents\Mcp\Server\Tool;
use McpServerVendor\PHPAgents\Mcp\Server\ToolError;
use McpServerVendor\PHPAgents\Mcp\Server\ToolRegistry;

/** The opt-in Go vocabulary reuses the same handlers and permission checks as the compact routes. */
final class GoProfile
{
    // These procedures have no compact equivalent. Only these literal names may be called directly.
    private const EXTRA = [
        'get_available_action_events' => 'getAvailableActionEvents',
        'get_default_task_color' => 'getDefaultTaskColor',
        'get_default_task_colors' => 'getDefaultTaskColors',
        'get_my_dashboard' => 'getMyDashboard',
        'get_my_projects' => 'getMyProjects',
        'get_opposite_link_id' => 'getOppositeLinkId',
        'get_overdue_tasks_by_project' => 'getOverdueTasksByProject',
        'get_project_activities' => 'getProjectActivities',
        'get_project_by_email' => 'getProjectByEmail',
        'get_swimlane_by_id' => 'getSwimlaneById',
        'get_timezone' => 'getTimezone',
        'is_active_user' => 'isActiveUser',
        'is_group_member' => 'isGroupMember',
        'create_ldap_user' => 'createLdapUser',
        'remove_user' => 'removeUser',
        'remove_all_project_files' => 'removeAllProjectFiles',
        'remove_all_task_files' => 'removeAllTaskFiles',
    ];

    public static function catalog(): array
    {
        static $catalog;
        return $catalog ??= array_column(json_decode(
            file_get_contents(__DIR__ . '/go-tools.json'), true, flags: JSON_THROW_ON_ERROR,
        ), null, 'old');
    }

    public static function adapt(ToolRegistry $source, string $profile, ProcedureCaller $caller): ToolRegistry
    {
        $registry = new ToolRegistry();
        foreach (self::catalog() as $name => $entry) {
            $target = $source->find($entry['tool']);
            $procedure = self::EXTRA[$name] ?? null;
            $read = $procedure !== null && ProcedureCaller::isReadProcedure($procedure);
            if ($profile !== 'admin' && (($procedure !== null && !$read) || ($entry['admin'] && $name !== 'get_me'))) {
                continue;
            }
            if ($procedure === null && $target === null) {
                continue; // Optional AgentChat, or an admin-only action.
            }
            if ($procedure === null && $name === $target->name) {
                $registry->add($target);
                continue;
            }
            $action = $entry['action'];
            $schema = $entry['inputSchema'];
            $description = match ($name) {
                'create_test_task' => 'Create a task with the same permissions as create_task.',
                'create_agent' => 'Create an agent. Issue a separate token for its client.',
                'claim_project' => 'Claim your agent session for this project room.',
                'list_leases' => 'List active leases in projects you can view.',
                'get_projects' => 'List projects visible to you.',
                'assign_task' => 'Claim a task. Set force only for an intentional reassignment.',
                default => $entry['description'],
            };
            $confirm = null;
            if ($entry['tool'] === 'delete') {
                if (!in_array($action, $target->inputSchema['properties']['kind']['enum'], true)) {
                    continue;
                }
                $confirm = Delete::idParameter($action);
            } elseif ($procedure && str_starts_with($name, 'remove_')) {
                $confirm = $schema['required'][0];
            }
            if ($confirm !== null) {
                $schema['properties']['confirm_id'] = ['type' => 'integer', 'minimum' => 1];
                $schema['required'][] = 'confirm_id';
                $description .= " Repeat $confirm as confirm_id to confirm.";
            }
            if ($name === 'reserve_paths') {
                $schema = $target->inputSchema;
                unset($schema['properties']['action'], $schema['properties']['id']);
                $schema['required'] = ['project_id', 'repo', 'paths'];
                $description = 'Reserve repo-relative paths in a Kanboard project for up to 3600 seconds.';
            }
            if ($name === 'read_room') {
                $schema['properties']['room']['description'] = 'Project room, e.g. project:94.';
            }
            if (in_array($name, ['get_categories', 'create_column', 'create_category', 'assign_user_to_project'], true)) {
                $schema['properties']['project_id']['type'] = ['integer', 'string'];
            }
            if ($name === 'create_tag' || $name === 'update_tag') {
                $schema['properties']['color_id']['type'] = 'string';
            }
            if ($name === 'assign_task') {
                $schema['properties']['force'] = $target->inputSchema['properties']['force'];
            }
            $fields = $schema['properties'];
            $schema['properties'] = (object) $fields;
            $registry->add(new Tool($name, $description, $schema,
                static function (array $args, CallContext $ctx) use ($name, $fields, $target, $action, $confirm, $caller, $procedure): mixed {
                    $args = array_intersect_key($args, $fields);
                    if ($confirm !== null && $args['confirm_id'] !== $args[$confirm]) {
                        throw new ToolError("confirm_id must match $confirm", -32602);
                    }
                    if ($procedure !== null) {
                        unset($args['confirm_id']);
                        return Scrub::secrets($caller->call($procedure, $args));
                    }
                    if ($confirm !== null) {
                        $args = ['kind' => $action, 'id' => $args[$confirm]] + $args;
                    } elseif ($action !== null) {
                        $args = ['action' => $action] + $args;
                    }
                    if (is_string($args['project_id'] ?? null) && ctype_digit($args['project_id'])) {
                        $args['project_id'] = (int) $args['project_id'];
                    }
                    if ($name === 'update_user') {
                        $args['user_id'] = $args['id'];
                    }
                    if ($name === 'get_my_projects_list') {
                        $args['scope'] = 'mine';
                    } elseif ($name === 'get_all_projects' || ($name === 'get_projects' && $ctx->profile === 'admin')) {
                        $args['scope'] = 'all';
                    }
                    // The transport normalized JSON objects into PHP arrays before calling us.
                    $check = $args;
                    foreach (['params', 'values'] as $key) {
                        if (isset($check[$key])) {
                            $check[$key] = (object) $check[$key];
                        }
                    }
                    if (($error = SchemaValidator::validate($target->inputSchema, (object) $check)) !== null) {
                        throw new ToolError($error, -32602);
                    }
                    $result = ($target->handler)($args, $ctx);
                    return match ($name) {
                        'get_version' => $result['kanboard_version'],
                        'download_task_file', 'download_project_file' => $result['base64'],
                        default => $result,
                    };
                },
                annotations: $procedure === null ? $target->annotations : ['readOnlyHint' => $read, 'destructiveHint' => $confirm !== null],
                profiles: [$profile],
            ));
        }
        return $registry;
    }
}
