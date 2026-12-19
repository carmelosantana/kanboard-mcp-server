<?php

declare(strict_types=1);

namespace McpServerTests;

use McpServerVendor\PHPAgents\Mcp\Server\CallContext;
use McpServerVendor\PHPAgents\Mcp\Server\Server;
use McpServerVendor\PHPAgents\Mcp\Server\ToolRegistry;
use Kanboard\Core\ObjectStorage\ObjectStorageInterface;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\McpServer\Mcp\KanboardAuthenticator;
use Kanboard\Plugin\McpServer\Mcp\ProcedureCaller;
use Kanboard\Plugin\McpServer\Tools\Folded;
use Kanboard\ServiceProvider\ExternalLinkProvider;
use PHPUnit\Framework\TestCase;
use Pimple\Container;

require_once __DIR__ . '/KanboardFixture.php';
require_once __DIR__ . '/../vendor-mcp-server/autoload.php';

final class ReadFoldsTest extends TestCase
{
    private Container $container;
    private Server $server;
    private array $user;
    private array $admin;
    private array $files = [];
    private int $storageReads = 0;

    protected function setUp(): void
    {
        $this->container = KanboardFixture::container();
        $this->container->register(new ExternalLinkProvider());
        $storage = $this->createStub(ObjectStorageInterface::class);
        $storage->method('put')->willReturnCallback(function ($path, $data): void {
            $this->files[$path] = $data;
        });
        $storage->method('get')->willReturnCallback(function ($path): string {
            ++$this->storageReads;
            return $this->files[$path];
        });
        $this->container['objectStorage'] = $storage;

        $this->admin = $this->identity('read-admin', Role::APP_ADMIN);
        $this->user = $this->identity('read-agent', Role::APP_USER);
    }

    protected function tearDown(): void
    {
        KanboardFixture::release($this->container ?? null);
    }

    public function testGroupedReadsDescribeTheSameArgumentsAsTheirIndividualTools(): void
    {
        $this->fixture();
        $tools = array_column($this->dispatch('tools/list', [], 'full')['result']['tools'], null, 'name');
        foreach (\Kanboard\Plugin\McpServer\Tools\GoProfile::catalog() as $entry) {
            if (!in_array($entry['tool'], ['board_read', 'metadata_read', 'tag_read', 'project_read'], true)
                || $entry['action'] === 'list') {
                continue;
            }
            $properties = $tools[$entry['tool']]['inputSchema']['properties'];
            foreach ($entry['inputSchema']['properties'] as $key => $field) {
                $usage = in_array($key, $entry['inputSchema']['required'] ?? [], true) ? 'required' : 'optional';
                self::assertStringContainsString($entry['action'] . " ($usage)", $properties[$key]['description']);
                self::assertSame(str_ends_with($key, "_id") ? "integer" : $field["type"], $properties[$key]['type']);
            }
        }
    }

    public function testEveryFoldedGoReadHasExactlyOneActionAndEveryActionAnswers(): void
    {
        [
            'project_id' => $project_id,
            'task_id' => $task_id,
            'subtask_id' => $subtask_id,
            'link_id' => $link_id,
            'label' => $label,
            'task_link_id' => $task_link_id,
            'external_id' => $external_id,
            'project_file_id' => $project_file_id,
            'task_file_id' => $task_file_id,
            'column_id' => $column_id,
            'category_id' => $category_id,
            'swimlane_id' => $swimlane_id,
            'swimlane_name' => $swimlane_name,
        ] = $this->fixture();
        $action_name = array_key_first($this->container['actionManager']->getAvailableActions());
        $user_id = (int) $this->user['id'];

        // Each case supplies the legacy name and the arguments for its job on the fixture.
        $cases = [
            'task_read' => [
                'list' => [
                    ['get_tasks', ['project_name' => 'Read fixture']],
                    ['get_all_tasks', ['project_id' => $project_id, 'status_id' => 1]],
                ],
                'by_reference' => [['get_task_by_reference', compact('project_id') + ['reference' => 'REF-7']]],
                'overdue' => [['get_overdue_tasks', [], 'admin']],
            ],
            'subtask_read' => [
                'get' => [['get_subtask', compact('subtask_id')]],
                'timer' => [['has_subtask_timer', compact('subtask_id')]],
                'time_spent' => [['get_subtask_time_spent', compact('subtask_id', 'user_id')]],
            ],
            'link_read' => [
                'types' => [['get_all_links', [], 'admin']],
                'by_label' => [['get_link_by_label', compact('label'), 'admin']],
                'by_id' => [['get_link_by_id', compact('link_id'), 'admin']],
                'task_link' => [['get_task_link_by_id', compact('task_link_id')]],
                'external_types' => [['get_external_task_link_types', []]],
                'external_deps' => [['get_ext_link_provider_deps', ['provider' => 'weblink']]],
                'external_get' => [['get_external_task_link_by_id', compact('task_id') + ['link_id' => $external_id]]],
                'external_list' => [['get_all_external_task_links', compact('task_id')]],
            ],
            'tag_read' => [
                'all' => [['get_all_tags', []]],
                'by_project' => [['get_tags_by_project', compact('project_id')]],
            ],
            'metadata_read' => [
                'task' => [['get_task_metadata', compact('task_id')]],
                'task_by_name' => [['get_task_metadata_by_name', compact('task_id') + ['name' => 'stage']]],
                'project' => [['get_project_metadata', compact('project_id')]],
                'project_by_name' => [['get_project_metadata_by_name', compact('project_id') + ['name' => 'stage']]],
            ],
            'file_read' => [
                'project_list' => [['get_all_project_files', compact('project_id')]],
                'project_get' => [['get_project_file', compact('project_id') + ['file_id' => $project_file_id]]],
                'project_download' => [['download_project_file', compact('project_id') + ['file_id' => $project_file_id]]],
                'task_list' => [['get_all_task_files', compact('task_id')]],
                'task_get' => [['get_task_file', ['file_id' => $task_file_id]]],
                'task_download' => [['download_task_file', ['file_id' => $task_file_id]]],
            ],
            'project_read' => [
                'list' => [
                    ['get_projects', []],
                    ['get_all_projects', ['scope' => 'all'], 'admin'],
                    ['get_my_projects_list', ['scope' => 'mine']],
                ],
                'by_id' => [['get_project_by_id', compact('project_id')]],
                'by_name' => [['get_project_by_name', ['name' => 'Read fixture']]],
                'by_identifier' => [['get_project_by_identifier', ['identifier' => 'read-fixture']]],
                'activity' => [['get_project_activity', compact('project_id')]],
                'my_activity' => [['get_my_activity_stream', []]],
                'my_overdue' => [['get_my_overdue_tasks', []]],
                'user_role' => [['get_project_user_role', compact('project_id', 'user_id')]],
                'roles' => [['get_project_roles', []]],
                'progress' => [['get_project_progress', compact('project_id')]],
                'task_progress' => [['get_task_progress', compact('task_id')]],
                'milestone_progress' => [['get_milestone_progress', compact('task_id')]],
                'xp' => [['get_user_xp', compact('user_id', 'project_id') + ['from' => '2026-01-01', 'to' => '2026-01-31']]],
                'xp_leaderboard' => [['get_xp_leaderboard', compact('project_id')]],
                'members' => [['get_project_users', compact('project_id')]],
                'assignable' => [['get_assignable_users', compact('project_id') + ['prepend_unassigned' => true]]],
            ],
            'board_read' => [
                'board' => [['get_board', compact('project_id')]],
                'column' => [['get_column', compact('column_id')]],
                'categories' => [['get_categories', compact('project_id')]],
                'category' => [['get_category', compact('category_id')]],
                'swimlanes' => [['get_swimlanes', compact('project_id')]],
                'active_swimlanes' => [['get_active_swimlanes', compact('project_id')]],
                'swimlane' => [['get_swimlane', compact('swimlane_id')]],
                'swimlane_by_name' => [['get_swimlane_by_name', compact('project_id') + ['name' => $swimlane_name]]],
                'colors' => [['get_color_list', []]],
                'actions' => [['get_actions', compact('project_id')]],
                'available_actions' => [['get_available_actions', []]],
                'compatible_events' => [['get_compatible_action_events', compact('action_name')]],
            ],
        ];

        $mapped = [];
        foreach ($cases as $actions) {
            foreach ($actions as $calls) {
                array_push($mapped, ...array_column($calls, 0));
            }
        }

        $inventory = json_decode(file_get_contents(__DIR__ . '/../Tools/go-tools.json'), true, flags: JSON_THROW_ON_ERROR);
        $expected = [];
        foreach ($inventory as $row) {
            if (str_ends_with($row['tool'], '_read') && !in_array($row['tool'], ['user_read', 'chat_read'], true)) {
                $expected[] = $row['old'];
            }
        }
        self::assertEqualsCanonicalizing($expected, $mapped);

        foreach (['full', 'admin'] as $profile) {
            $listed = array_column($this->dispatch('tools/list', [], $profile)['result']['tools'], null, 'name');
            self::assertEqualsCanonicalizing(array_keys($cases), array_keys($listed));
            foreach ($cases as $name => $actions) {
                self::assertTrue($listed[$name]['annotations']['readOnlyHint'], $name);
                self::assertFalse($listed[$name]['annotations']['destructiveHint'], $name);
                self::assertEqualsCanonicalizing(array_keys($actions), $listed[$name]['inputSchema']['properties']['action']['enum'], $name);
            }
        }

        foreach ($cases as $name => $actions) {
            foreach ($actions as $action => $calls) {
                foreach ($calls as $call) {
                    [$oldName, $arguments] = $call;
                    $this->value($name, $action, $arguments, $call[2] ?? 'full', $oldName);
                }
            }
        }

        self::assertSame($task_id, (int) $this->value('task_read', 'by_reference', compact('project_id') + ['reference' => 'REF-7'])['id']);
        self::assertFalse($this->value('subtask_read', 'timer', compact('subtask_id')));
        self::assertSame('ready', $this->value('metadata_read', 'task_by_name', compact('task_id') + ['name' => 'stage']));
        self::assertSame([$project_id => 'Read fixture'], $this->value('project_read', 'list', ['scope' => 'mine']));
        $project = $this->value('project_read', 'by_id', compact('project_id'));
        self::assertSame('Read fixture', $project['name']);
        self::assertArrayNotHasKey('token', $project);
        self::assertSame(
            compact('user_id', 'project_id') + ['from' => '2026-01-01', 'to' => '2026-01-31'],
            $this->value('project_read', 'xp', compact('user_id', 'project_id') + ['from' => '2026-01-01', 'to' => '2026-01-31']),
        );
    }

    public function testDownloadsReturnMetadataAndBase64AtTheLimit(): void
    {
        $fixture = $this->fixture(cap: 5);
        foreach ($this->downloads($fixture) as [$action, $args, $filename]) {
            $result = $this->value('file_read', $action, $args);
            self::assertSame($filename, $result['name']);
            self::assertSame(5, (int) $result['size']);
            self::assertSame(base64_encode("a\0bcd"), $result['base64']);
        }
    }

    public function testOversizeDownloadsReportTheirSizeBeforeReadingStorage(): void
    {
        $fixture = $this->fixture(cap: 4);
        foreach ($this->downloads($fixture) as [$action, $args]) {
            $result = $this->call('file_read', $action, $args)['result'];
            self::assertTrue($result['isError']);
            self::assertSame(5, $result['structuredContent']['data']['size']);
        }
        self::assertSame(0, $this->storageReads);
    }

    public function testDownloadsCheckActualBytesWhenMetadataIsStale(): void
    {
        $fixture = $this->fixture(cap: 5);
        foreach (array_keys($this->files) as $path) {
            $this->files[$path] .= 'x';
        }
        foreach ($this->downloads($fixture) as [$action, $args]) {
            $result = $this->call('file_read', $action, $args)['result'];
            self::assertTrue($result['isError']);
            self::assertSame(['size' => 6, 'limit' => 5], $result['structuredContent']['data']);
        }
    }

    public function testProjectFileReadsRequireMatchingProjectAndAdminListRequiresAdminLane(): void
    {
        $fixture = $this->fixture();
        $other = (int) $this->container['projectModel']->create(['name' => 'Other project']);
        $this->container['projectUserRoleModel']->addUser($other, (int) $this->user['id'], Role::PROJECT_MANAGER);
        foreach (['project_get', 'project_download'] as $action) {
            $result = $this->call('file_read', $action, ['project_id' => $other, 'file_id' => $fixture['project_file_id']])['result'];
            self::assertTrue($result['isError']);
        }
        self::assertSame(0, $this->storageReads);
        self::assertTrue($this->call('project_read', 'list', ['scope' => 'all'])['result']['isError']);
        self::assertTrue($this->call('project_read', 'list', ['scope' => 'all'], 'admin', $this->user)['result']['isError']);
    }

    private function fixture(int $cap = 1024): array
    {
        $c = $this->container;
        $c['configModel']->save(['mcpserver_max_file_bytes' => (string) $cap]);
        $c['memoryCache']->flush(); // Sign-in has already read the settings, as Kanboard's boot does.
        $project_id = (int) $c['projectModel']->create(['name' => 'Read fixture', 'identifier' => 'read-fixture']);
        foreach ([$this->user, $this->admin] as $user) {
            $c['projectUserRoleModel']->addUser($project_id, (int) $user['id'], Role::PROJECT_MANAGER);
        }
        $task_id = (int) $c['taskCreationModel']->create([
            'project_id' => $project_id, 'title' => 'Read task', 'reference' => 'REF-7', 'date_due' => time() - 86400,
            'owner_id' => (int) $this->user['id'],
        ]);
        $linked = (int) $c['taskCreationModel']->create(['project_id' => $project_id, 'title' => 'Linked task']);
        $subtask_id = (int) $c['subtaskModel']->create(['task_id' => $task_id, 'title' => 'Read subtask']);
        $type = $c['linkModel']->getAll()[0];
        $link_id = (int) $type['id'];
        $label = $type['label'];
        $task_link_id = (int) $c['taskLinkModel']->create($task_id, $linked, $link_id);
        $external_id = (int) $c['taskExternalLinkModel']->create([
            'task_id' => $task_id, 'title' => 'Read link', 'url' => 'https://example.test/', 'link_type' => 'weblink',
            'dependency' => 'related',
        ]);
        $c['tagModel']->create($project_id, 'important');
        $c['taskMetadataModel']->save($task_id, ['stage' => 'ready']);
        $c['projectMetadataModel']->save($project_id, ['stage' => 'active']);
        $project_file_id = (int) $c['projectFileModel']->uploadContent($project_id, 'project.txt', "a\0bcd", false);
        $task_file_id = (int) $c['taskFileModel']->uploadContent($task_id, 'task.txt', "a\0bcd", false);
        $column_id = (int) $c['columnModel']->getAll($project_id)[0]['id'];
        $category_id = (int) $c['categoryModel']->create(['project_id' => $project_id, 'name' => 'Fixture category']);
        $swimlane = $c['swimlaneModel']->getAll($project_id)[0];
        $swimlane_id = (int) $swimlane['id'];
        $swimlane_name = $swimlane['name'];

        // Wire TimeReport's procedure contract on the core-only fixture.
        $handler = $c['api']->getProcedureHandler();
        $handler->withCallback('getProjectProgress', static fn ($project_id) => compact('project_id'));
        $handler->withCallback('getTaskProgress', static fn ($task_id) => compact('task_id'));
        $handler->withCallback('getMilestoneProgress', static fn ($task_id) => compact('task_id'));
        $handler->withCallback('getUserXp', static fn ($user_id, $project_id = null, $from = null, $to = null) => compact('user_id', 'project_id', 'from', 'to'));
        $handler->withCallback('getXpLeaderboard', static fn ($project_id, $from = null, $to = null) => compact('project_id', 'from', 'to'));

        $registry = new ToolRegistry();
        Folded::registerReads($registry, new ProcedureCaller($c), $c);
        $this->server = new Server($registry);

        return compact('project_id', 'task_id', 'subtask_id', 'link_id', 'label', 'task_link_id', 'external_id',
            'project_file_id', 'task_file_id', 'column_id', 'category_id', 'swimlane_id', 'swimlane_name');
    }

    private function identity(string $name, string $role): array
    {
        $token = bin2hex(random_bytes(16));
        $id = KanboardFixture::agent($this->container, $name, $token);
        $token = KanboardFixture::mcpToken($this->container, $id);
        $this->container['db']->table('users')->eq('id', $id)->update(['role' => $role]);
        $user = (new KanboardAuthenticator($this->container))->authenticate($name, $token);
        self::assertNotNull($user);
        return $user;
    }

    private function downloads(array $fixture): array
    {
        return [
            ['project_download', ['project_id' => $fixture['project_id'], 'file_id' => $fixture['project_file_id']], 'project.txt'],
            ['task_download', ['task_id' => $fixture['task_id'], 'file_id' => $fixture['task_file_id']], 'task.txt'],
        ];
    }

    private function value(string $tool, string $action, array $args, string $profile = 'full', string $oldName = ''): mixed
    {
        $response = $this->call($tool, $action, $args, $profile);
        $label = "$tool.$action $oldName";
        self::assertArrayHasKey('result', $response, $label . ' ' . json_encode($response));
        $result = $response['result'];
        self::assertFalse($result['isError'], $label . ' ' . $result['content'][0]['text']);
        return json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
    }

    private function call(string $tool, string $action, array $args, string $profile = 'full', ?array $user = null): array
    {
        return $this->dispatch('tools/call', ['name' => $tool, 'arguments' => ['action' => $action] + $args], $profile, $user);
    }

    private function dispatch(string $method, array $params, string $profile, ?array $user = null): array
    {
        $user ??= $profile === 'admin' ? $this->admin : $this->user;
        $this->container['userSession']->initialize($user);
        return $this->server->dispatch(
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params],
            new CallContext($user, $profile),
        );
    }
}
