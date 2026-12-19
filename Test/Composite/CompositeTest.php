<?php

declare(strict_types=1);

namespace McpServerTests;

use McpServerVendor\PHPAgents\Mcp\Server\CallContext;
use McpServerVendor\PHPAgents\Mcp\Server\Server;
use McpServerVendor\PHPAgents\Mcp\Server\ToolRegistry;
use Kanboard\Api\Procedure\TaskProcedure;
use Kanboard\Core\Base;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Agents\Model\AgentTable;
use Kanboard\Plugin\McpServer\Mcp\ProcedureCaller;
use Kanboard\Plugin\McpServer\Plugin;
use PHPUnit\Framework\TestCase;
use Pimple\Container;

require_once __DIR__ . '/../KanboardFixture.php';

/** Stand-in for the optional Agents table model when the harness only mounts McpServer. */
final class FixtureAgentTable extends Base
{
    public function getByAgent(int $id): ?array
    {
        return $this->db->table('agents')->eq('agent_user_id', $id)->findOne() ?: null;
    }
}

final class CompositeTest extends TestCase
{
    private Container $container;
    private ProcedureCaller $caller;
    private Server $server;
    private array $actor;

    protected function setUp(): void
    {
        $this->container = KanboardFixture::container();
        if (!class_exists(AgentTable::class)) {
            class_alias(FixtureAgentTable::class, AgentTable::class);
        }
        $this->container['db']->execute('CREATE TABLE agents (agent_user_id INTEGER, owner_user_id INTEGER, kind VARCHAR(20))');
        (new Plugin($this->container))->initialize();
        $this->caller = new ProcedureCaller($this->container);
        $registry = new ToolRegistry();
        ($this->container['mcpServerRegisterTools'])($registry, 'full');
        $this->server = new Server($registry);
        $this->actor = $this->user('workflow-agent', Role::APP_MANAGER);
        $this->container['userSession']->initialize($this->actor);
    }

    protected function tearDown(): void
    {
        KanboardFixture::release($this->container ?? null);
    }

    public function testPromoteCarriesTimeAndRemovesOnlyTheSelectedSubtask(): void
    {
        $project_id = $this->project();
        $owner_id = $this->actor['id'];
        $task_id = $this->caller->call('createTask', compact('project_id', 'owner_id') + ['title' => 'Parent']);
        $subtask_id = (int) $this->caller->call('createSubtask', compact('task_id') + ['title' => 'Grown milestone', 'time_spent' => 1.5]);
        $sibling = $this->caller->call('createSubtask', compact('task_id') + ['title' => 'Sibling']);
        $new = $this->value('promote', compact('subtask_id'))['task_id'];
        $result = $this->caller->call('getTask', ['task_id' => $new]);
        self::assertSame('Grown milestone', $result['title']);
        self::assertSame((int) $project_id, (int) $result['project_id']);
        self::assertSame($owner_id, (int) $result['owner_id']);

        $carried = $this->caller->call('getAllSubtasks', ['task_id' => $new]);
        self::assertCount(1, $carried);
        self::assertSame("⏱ carried from subtask $subtask_id", $carried[0]['title']);
        self::assertSame(1.5, (float) $carried[0]['time_spent']);
        self::assertSame(2, (int) $carried[0]['status']);
        self::assertSame([(int) $sibling], array_map('intval', array_column($this->caller->call('getAllSubtasks', compact('task_id')), 'id')));
    }

    public function testPromotePreservesTheOriginalWhenCreatingTheReplacementOrTimeCarryFails(): void
    {
        $project_id = $this->project();
        $task_id = $this->caller->call('createTask', compact('project_id') + ['title' => 'Parent']);
        $subtask_id = (int) $this->caller->call('createSubtask', compact('task_id') + ['title' => 'Milestone', 'time_spent' => 1]);
        $handler = $this->container['api']->getProcedureHandler();
        $handler->withCallback('createTask', static fn ($project_id, $title, $owner_id) => 0);
        $handler->withCallback('createSubtask', static fn () => self::fail('Time was carried without a replacement'));
        self::assertSame('Could not create the replacement task', $this->call('promote', compact('subtask_id'))['content'][0]['text']);
        self::assertSame($subtask_id, (int) $this->caller->call('getSubtask', compact('subtask_id'))['id']);

        $replacementId = 0;
        $handler->withCallback('createTask', function ($project_id, $title, $owner_id) use (&$replacementId) {
            return $replacementId = (int) (new TaskProcedure($this->container))
                ->createTask($title, $project_id, owner_id: $owner_id);
        });
        $handler->withCallback('createSubtask', static fn ($task_id, $title, $user_id, $time_spent, $status) => false);
        $result = $this->call('promote', compact('subtask_id'));
        self::assertTrue($result['isError']);
        self::assertGreaterThan(0, $replacementId);
        self::assertStringContainsString("new task $replacementId", $result['content'][0]['text']);
        self::assertSame('Milestone', $this->caller->call('getTask', ['task_id' => $replacementId])['title']);
        self::assertSame($subtask_id, (int) $this->caller->call('getSubtask', compact('subtask_id'))['id']);
    }

    public function testWipKeepsRankedFlagsAndPassesProjectOptionsToAgents(): void
    {
        $flags = ['stale', 'donesubs', 'mismatch', 'offboard', 'blocked', 'noowner'];
        $rows = [
            ['task_id' => 11, 'title' => 'Fix | pipes', 'project' => 'P1', 'column' => 'In progress', 'flags' => ['stale', 'noowner']],
            ['task_id' => 12, 'title' => 'Done-ish', 'project' => 'P1', 'column' => 'In progress', 'flags' => ['donesubs', 'mismatch']],
            ['task_id' => 13, 'title' => 'Orphan', 'project' => 'P2', 'column' => 'In progress', 'flags' => ['offboard', 'blocked', 'mystery']],
        ];
        $envelope = [
            'catalogue_version' => 'sha256:fixture', 'scope' => 'agents',
            'summary' => ['in_progress' => 3, 'flagged' => 3, 'ended' => null] + array_fill_keys($flags, 1),
            'rows' => $rows, 'unavailable_flags' => ['ended'], 'denied' => ['project_ids' => [20]],
        ];
        $handler = $this->container['api']->getProcedureHandler();
        $handler->withCallback('getWipFlags', static function ($scope, $project_ids, $include_unflagged) use ($envelope) {
            self::assertSame(['agents', [10, 20], true], [$scope, $project_ids, $include_unflagged]);
            return $envelope;
        });
        $args = ['project_ids' => [10, 20], 'include_unflagged' => true];
        self::assertSame($envelope, $this->value('wip', $args + ['limit' => 0]));
        self::assertSame(array_replace($envelope, ['rows' => array_slice($rows, 0, 2)]), $this->value('wip', $args + ['limit' => 2]));

        $handler->withCallback('getWipFlags', static fn ($scope, $project_ids, $include_unflagged) => ['reason' => 'forbidden']);
        self::assertTrue($this->call('wip', $args)['isError']);
    }

    public function testWipReturnsNoFilesystemPath(): void
    {
        $location = [
            'state' => 'working', 'host' => 'box', 'session_id' => 'sess-1', 'socket' => '/tmp/tmux-1000/default',
            'transcript' => '/home/alice/.claude/projects/x/sess-1.jsonl', 'added_later' => '/srv/log',
        ];
        $row = static fn (array $location): array => [
            'task_id' => 11, 'title' => 'Fix /etc/hosts docs',
            'fix' => ['action' => 'assign', 'url' => '/task/11', 'location' => $location],
            'evidence' => ['subtasks_done' => 1, 'location' => $location],
        ];
        $rows = [$row($location), $row(['session_id' => '/home/alice/sess-1.jsonl', 'host' => 'C:\\logs'] + $location)];
        $rows[] = ['fix' => ['location' => null]] + $rows[0];
        $this->container['api']->getProcedureHandler()->withCallback('getWipFlags', static fn ($scope) => ['rows' => $rows]);

        $safe = ['state' => 'working', 'host' => 'box', 'session_id' => 'sess-1'];
        $expected = [$row($safe), $row(['state' => 'working'])];
        $expected[] = ['fix' => ['location' => null]] + $expected[0];
        self::assertSame(['rows' => $expected], $this->value('wip', []));
    }

    public function testWhoamiIncludesCallerRolesRosterAndVersionsWithoutCredentials(): void
    {
        $owner_id = $this->user('human-owner', Role::APP_USER)['id'];
        $this->roster($owner_id);
        $project_id = $this->project();
        $this->container['userSession']->initialize($this->actor + ['token' => 'fixture-secret', 'api_access_token' => 'fixture-secret']);
        $result = $this->value('whoami');
        self::assertSame($this->actor, array_intersect_key($result['user'], $this->actor));
        self::assertSame(Role::APP_MANAGER, $result['roles']['application']);
        self::assertSame(Role::PROJECT_MANAGER, $result['roles']['projects'][$project_id]);
        self::assertSame($owner_id, $result['agent']['owner_user_id']);
        self::assertSame('codex', $result['agent']['kind']);
        self::assertSame(APP_VERSION, $result['kanboard_version']);
        self::assertSame(Plugin::VERSION, $result['server_version']);
        self::assertFalse(str_contains(json_encode($result), 'fixture-secret'));
    }

    private function user(string $username, string $role): array
    {
        $id = (int) $this->container['userModel']->create(compact('username', 'role'));
        return compact('id', 'username', 'role');
    }

    private function project(): int
    {
        return (int) $this->caller->call('createProject', ['name' => 'Composite fixture']);
    }

    private function roster(int $owner_user_id): void
    {
        $db = $this->container['db'];
        self::assertTrue($db->table('agents')->insert([
            'agent_user_id' => $this->actor['id'], 'owner_user_id' => $owner_user_id, 'kind' => 'codex',
        ]));
    }

    private function call(string $name, array $arguments = []): array
    {
        $response = $this->server->dispatch([
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $name, 'arguments' => (object) $arguments],
        ], new CallContext($this->actor, 'full'));
        self::assertArrayHasKey('result', $response);
        return $response['result'];
    }

    private function value(string $name, array $arguments = []): array
    {
        $result = $this->call($name, $arguments);
        self::assertFalse($result['isError'], $result['content'][0]['text']);
        return json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
    }
}
