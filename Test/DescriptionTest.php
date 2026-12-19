<?php

declare(strict_types=1);

namespace McpServerTests;

use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Plugin\AgentChat\Plugin as AgentChatPlugin;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/ControllerTest.php';

/**
 * The built-in tools follow the description rules that provider plugins follow. Clients that defer tools search
 * names and descriptions only, so an action missing from the description cannot be found.
 */
final class DescriptionTest extends McpRequestTestCase
{
    /** The words a single-purpose tool's description needs besides those of its own name. */
    private const WORDS = [
        'create_comment' => ['comment', 'task'],
        'create_subtask' => ['subtask', 'task'],
        'create_task' => ['create', 'task', 'project'],
        'create_task_link' => ['link', 'tasks', 'relation'],
        'close_task' => ['close', 'task'],
        'get_all_subtasks' => ['list', 'subtasks', 'task'],
        'get_all_task_links' => ['list', 'linked', 'task'],
        'get_columns' => ['list', 'columns', 'project', 'board'],
        'get_comment' => ['read', 'comment'],
        'get_me' => ['user', 'profile', 'role'],
        'get_task' => ['get', 'task', 'id'],
        'get_task_comments' => ['read', 'comments', 'task'],
        'get_task_tags' => ['list', 'tags', 'task'],
        'move_task_position' => ['move', 'task', 'column', 'swimlane', 'position'],
        'promote' => ['promote', 'subtask', 'task'],
        'read_inbox' => ['read', 'unread', 'messages', 'chat'],
        'search_tasks' => ['search', 'tasks', 'project'],
        'send_message' => ['post', 'message', 'chat', 'room'],
        'update_subtask' => ['edit', 'subtask', 'status', 'assignee'],
        'update_task' => ['edit', 'task', 'title', 'description', 'assignee'],
        'whoami' => ['user', 'roles', 'token', 'agent', 'versions'],
        'wip' => ['work in progress', 'stale', 'blocked', 'unowned', 'agents'],
    ];

    /** The plain words for each action of a grouped tool, and for each kind of `delete`. */
    private const ACTIONS = [
        'artifact' => [
            'publish' => 'publish', 'read' => 'read', 'list' => 'list', 'contract' => 'contract', 'import' => 'import',
            'comments' => 'comments', 'reply' => 'reply', 'submissions' => 'form and poll answers', 'share' => 'public link',
        ],
        'delete' => [
            'artifact' => 'artifact', 'task' => 'task', 'subtask' => 'subtask', 'comment' => 'comment', 'task_link' => 'task link',
            'external_link' => 'external link', 'link_type' => 'link type', 'tag' => 'tag', 'task_metadata' => 'metadata',
            'project_metadata' => 'project metadata', 'task_file' => 'file', 'project_file' => 'project file', 'column' => 'column',
            'category' => 'category', 'swimlane' => 'swimlane', 'action' => 'automatic action', 'project' => 'project',
            'project_member' => 'member', 'project_group' => 'group', 'group' => 'user group', 'group_member' => 'group member',
        ],
        'task_read' => ['list' => 'list', 'overdue' => 'overdue', 'by_reference' => 'reference'],
        'task_write' => ['assign' => 'assign', 'set_due' => 'due date', 'open' => 'reopen', 'transfer' => 'move', 'copy' => 'copy'],
        'subtask_read' => ['get' => 'one subtask', 'timer' => 'timer', 'time_spent' => 'hours'],
        'subtask_write' => ['start_timer' => 'start', 'stop_timer' => 'stop'],
        'comment_write' => ['update' => 'edit'],
        'link_read' => [
            'task_link' => 'task link', 'external_list' => 'external_list', 'external_get' => 'external_get',
            'external_types' => 'external_types', 'external_deps' => 'external_deps', 'types' => 'relation types',
            'by_id' => 'by_id', 'by_label' => 'by_label',
        ],
        'link_write' => [
            'update_task_link' => 'link between tasks', 'create_type' => 'add', 'update_type' => 'rename',
            'external_create' => 'attach', 'external_update' => 'edit',
        ],
        'tag_read' => ['all' => 'all tags', 'by_project' => 'project'],
        'tag_write' => ['create' => 'create', 'update' => 'rename', 'set_task_tags' => 'tags on a task'],
        'metadata_read' => ['task' => 'task', 'task_by_name' => 'by name', 'project' => 'project', 'project_by_name' => 'by name'],
        'metadata_write' => ['task' => 'task', 'project' => 'project'],
        'file_read' => [
            'task_list' => 'list', 'project_list' => 'project', 'task_get' => 'details', 'project_get' => 'details',
            'task_download' => 'download', 'project_download' => 'download',
        ],
        'file_write' => ['task_upload' => 'upload', 'project_upload' => 'project'],
        'project_read' => [
            'list' => 'list', 'by_id' => 'id', 'by_name' => 'name', 'by_identifier' => 'identifier', 'members' => 'members',
            'assignable' => 'assignable', 'roles' => 'roles', 'user_role' => 'roles', 'activity' => 'activity',
            'my_activity' => 'my_activity', 'my_overdue' => 'overdue tasks', 'progress' => 'progress',
            'task_progress' => 'task_progress', 'milestone_progress' => 'milestone_progress', 'xp' => 'xp', 'xp_leaderboard' => 'xp_leaderboard',
        ],
        'project_write' => [
            'create' => 'create', 'create_private' => 'private', 'update' => 'edit', 'enable' => 'enable', 'disable' => 'disable',
            'public_on' => 'public link', 'public_off' => 'public link', 'member_add' => 'members', 'member_role' => 'role',
            'group_add' => 'groups', 'group_role' => 'role',
        ],
        'board_read' => [
            'board' => 'board', 'column' => 'columns', 'swimlane' => 'swimlanes', 'swimlane_by_name' => 'swimlanes', 'swimlanes' => 'swimlanes',
            'active_swimlanes' => 'active_swimlanes', 'categories' => 'categories', 'category' => 'categories', 'colors' => 'colors',
            'actions' => 'automatic actions', 'available_actions' => 'available_actions', 'compatible_events' => 'compatible_events',
        ],
        'board_write' => [
            'column_create' => 'create', 'column_update' => 'edit', 'columns_reorder' => 'reorder', 'category_create' => 'categories',
            'category_update' => 'categories', 'swimlane_create' => 'swimlanes', 'swimlane_update' => 'swimlanes',
            'swimlane_position' => 'reorder', 'swimlane_enable' => 'enable', 'swimlane_disable' => 'disable',
            'action_create' => 'automatic actions',
        ],
        'chat_read' => ['room' => 'room', 'leases' => 'leases'],
        'chat_write' => ['reserve_paths' => 'reserve', 'release_paths' => 'release', 'claim_project' => 'claim'],
        'user_read' => [
            'list' => 'list', 'get' => 'get', 'by_name' => 'by username', 'agents' => 'agents', 'groups' => 'groups', 'group' => 'group',
            'member_groups' => 'groups of a user', 'group_members' => 'members', 'app_roles' => 'application roles',
        ],
        'user_write' => [
            'create' => 'create', 'update' => 'edit', 'enable' => 'enable', 'disable' => 'disable', 'agent_create' => 'agents',
            'agent_disable' => 'agents', 'group_create' => 'groups', 'group_update' => 'groups', 'group_member_add' => 'members',
        ],
    ];

    /** Pairs that answer nearly the same request, so each description names the other tool. */
    private const NEIGHBOURS = [
        'get_task' => ['search_tasks', 'task_read'], 'task_read' => ['get_task', 'search_tasks'], 'search_tasks' => ['task_read'],
        'create_task' => ['update_task'], 'create_comment' => ['comment_write'], 'comment_write' => ['create_comment'],
        'create_subtask' => ['create_task'], 'get_all_subtasks' => ['subtask_read'], 'subtask_read' => ['get_all_subtasks'],
        'subtask_write' => ['create_subtask', 'update_subtask'], 'update_subtask' => ['subtask_write'],
        'update_task' => ['task_write', 'move_task_position'], 'task_write' => ['update_task', 'move_task_position'],
        'move_task_position' => ['task_write'], 'create_task_link' => ['link_write'], 'link_write' => ['create_task_link'],
        'get_all_task_links' => ['link_read'], 'link_read' => ['get_all_task_links'], 'get_task_tags' => ['tag_read', 'tag_write'],
        'tag_read' => ['get_task_tags'], 'get_columns' => ['board_read'], 'board_read' => ['get_columns'],
        'get_me' => ['whoami'], 'whoami' => ['get_me'], 'close_task' => ['task_write', 'delete'],
        'read_inbox' => ['chat_read', 'send_message'], 'chat_read' => ['read_inbox'], 'chat_write' => ['send_message'],
    ];

    private const CORE_BYTES = 20_000;

    protected function setUp(): void
    {
        parent::setUp();
        if (class_exists(AgentChatPlugin::class)) {
            (new SchemaHandler($this->container))->loadSchema('AgentChat');
        }
    }

    public static function routes(): array
    {
        return ['full' => ['/mcp'], 'core' => ['/mcp/core'], 'admin' => ['/mcp/admin']];
    }

    /** @dataProvider routes */
    #[DataProvider('routes')]
    public function testSizesFitTheBudgetOfTheStrictestClients(string $path): void
    {
        $problems = [];
        foreach ($this->tools($path) as $name => $tool) {
            $text = $tool['description'];
            $sentence = preg_split('/(?<=\.)\s/', $text)[0];
            $schema = strlen(json_encode($tool['inputSchema'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            $problems[] = strlen($name) > 32 ? "$name: name over 32 characters" : null;
            $problems[] = mb_strlen($text) < 80 ? "$name: " . mb_strlen($text) . ' characters, under 80' : null;
            $problems[] = strlen($text) > 1000 ? "$name: " . strlen($text) . ' bytes, over 1,000' : null;
            $problems[] = mb_strlen($sentence) >= 250 ? "$name: first sentence of " . mb_strlen($sentence) . ' characters' : null;
            $problems[] = preg_match('/\.[A-Z]/', $text) ? "$name: no space between two sentences" : null;
            $problems[] = $schema >= 5000 ? "$name: input schema of $schema bytes" : null;
            foreach ($tool['inputSchema']['properties'] as $argument => $property) {
                // FoldSpec adds "Used by ..." itself. The limit is for the text written here.
                $written = preg_replace('/ ?Used by .*$/', '', $property['description'] ?? '');
                $problems[] = mb_strlen($written) > 160 ? "$name $argument: " . mb_strlen($written) . ' characters' : null;
            }
        }
        self::assertSame([], array_values(array_filter($problems)));
    }

    /** @dataProvider routes */
    #[DataProvider('routes')]
    public function testEveryActionIsNamedInTheDescription(string $path): void
    {
        $missing = [];
        foreach ($this->tools($path) as $name => $tool) {
            $properties = $tool['inputSchema']['properties'];
            $actions = $properties['action']['enum'] ?? $properties['kind']['enum'] ?? null;
            self::assertArrayHasKey($name, $actions === null ? self::WORDS : self::ACTIONS, "Add the words for $name.");
            $words = self::WORDS[$name] ?? [];
            foreach ($actions ?? [] as $action) {
                self::assertArrayHasKey($action, self::ACTIONS[$name], "Add the words for $name $action.");
                $words[] = self::ACTIONS[$name][$action];
            }
            foreach ($words as $word) {
                if (!self::has($tool['description'], $word)) {
                    $missing[] = "$name: $word";
                }
            }
        }
        self::assertSame([], $missing);
    }

    public function testNeighboursNameEachOtherAndEveryNamedToolExists(): void
    {
        $tools = $this->tools('/mcp/admin');
        $missing = [];
        foreach (array_intersect_key(self::NEIGHBOURS, $tools) as $name => $others) {
            foreach ($others as $other) {
                if (!self::has($tools[$name]['description'], $other)) {
                    $missing[] = "$name: $other";
                }
            }
        }
        self::assertSame([], $missing);

        $known = ['next_before', 'next_ring_at', 'next_ring_at_iso'];
        foreach ($tools as $name => $tool) {
            $properties = $tool['inputSchema']['properties'];
            $known = [...$known, $name, ...array_keys($properties), ...($properties['action']['enum'] ?? []), ...($properties['kind']['enum'] ?? [])];
        }
        // Without AgentChat its tools are not listed, and their neighbours are not either.
        foreach ($tools as $name => $tool) {
            preg_match_all('/\b[a-z]+(?:_[a-z]+)+\b/', $tool['description'], $names);
            self::assertSame([], array_values(array_diff($names[0], $known)), "$name names something that does not exist");
        }
    }

    /** Some clients load the whole core list into every conversation. */
    public function testCoreListStaysSmall(): void
    {
        [, , $body] = $this->request('/mcp/core', $this->memberHeader);
        self::assertLessThan(self::CORE_BYTES, strlen($body));
    }

    private static function has(string $text, string $words): bool
    {
        return preg_match('/(?<![\w])' . preg_quote($words, '/') . '(?![\w])/i', $text) === 1;
    }

    /** @return array<string, array<string, mixed>> */
    private function tools(string $path): array
    {
        [$status, , $body] = $this->request($path, $path === '/mcp/admin' ? $this->adminHeader : $this->memberHeader);
        self::assertSame(200, $status);
        return array_column(json_decode($body, true, flags: JSON_THROW_ON_ERROR)['result']['tools'], null, 'name');
    }
}
