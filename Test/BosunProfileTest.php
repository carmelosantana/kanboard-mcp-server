<?php

declare(strict_types=1);

namespace McpServerTests;

use Kanboard\Plugin\McpServer\Plugin;
use McpServerVendor\PHPAgents\Mcp\Server\ToolError;
use PHPUnit\Framework\TestCase;
use Pimple\Container;

require_once __DIR__ . '/KanboardFixture.php';

final class BosunProfileTest extends TestCase
{
    private Container $container;

    protected function setUp(): void
    {
        $this->container = KanboardFixture::container();
        (new Plugin($this->container))->initialize();
        $this->container['bosun'] = new class {
            public ?array $identity = ['owner_id' => 1, 'agent_id' => 2, 'project_id' => 1, 'kind' => 'bosun'];

            public function authorize(int $assignmentId, int $generation): ?array
            {
                return $assignmentId === 7 && $generation === 3 ? $this->identity : null;
            }
        };
    }

    protected function tearDown(): void
    {
        KanboardFixture::release($this->container ?? null);
    }

    public function testIdentityComesFromTheCurrentGrantOnEveryCall(): void
    {
        self::assertTrue(isset($this->container['mcpBosun']));
        $profile = $this->container['mcpBosun'];
        $expected = $this->container['bosun']->identity + ['scope' => 'read'];
        $this->container['bosun']->identity['token'] = 'must stay private';
        self::assertSame($expected, $profile->call(7, 3, 'whoami', []));

        $this->container['bosun']->identity = null;
        $this->expectException(ToolError::class);
        $profile->call(7, 3, 'whoami', []);
    }

    public function testSearchPagesOnlyOpenTasksInTheAssignedProject(): void
    {
        $project = (int) $this->container['projectModel']->create(['name' => 'Assigned']);
        $other = (int) $this->container['projectModel']->create(['name' => 'Elsewhere']);
        $this->container['bosun']->identity['project_id'] = $project;
        $first = $this->task($project, 'First');
        $this->task($other, 'Out of scope');
        $this->task($project, 'Closed', 0);
        $second = $this->task($project, 'Second');
        $third = $this->task($project, 'Third');

        $search = fn (int $after) => $this->container['mcpBosun']->call(7, 3, 'search_tasks', ['after' => $after, 'limit' => 2]);
        self::assertSame(['tasks' => [$first, $second]], $search(0));
        self::assertSame(['tasks' => [$third]], $search($second['id']));
        self::assertSame(['tasks' => []], $search($third['id']));
    }

    private function task(int $project, string $title, int $active = 1): array
    {
        $id = (int) $this->container['taskCreationModel']->create([
            'project_id' => $project, 'title' => $title, 'description' => 'Out of scope',
        ]);
        self::assertGreaterThan(0, $id);
        $status = ['date_due' => 1700000000, 'is_active' => $active];
        $this->container['db']->table('tasks')->eq('id', $id)->update($status);
        return ['id' => $id, 'project_id' => $project, 'title' => $title] + $status;
    }

    public function testSingleTaskLookupChecksTheCurrentProjectAndReturnsClosedStatus(): void
    {
        $project = (int) $this->container['projectModel']->create(['name' => 'Assigned']);
        $other = (int) $this->container['projectModel']->create(['name' => 'Elsewhere']);
        $this->container['bosun']->identity['project_id'] = $project;
        $task = $this->task($project, 'Completed', 0);
        $get = fn (int $id) => $this->container['mcpBosun']->call(7, 3, 'get_task', ['task_id' => $id]);
        self::assertSame($task, $get($task['id']));
        $this->container['db']->table('tasks')->eq('id', $task['id'])->update(['project_id' => $other]);
        self::assertSame([], $get($task['id']));
        self::assertSame([], $get($task['id'] + 1));

        $this->expectException(ToolError::class);
        $this->container['mcpBosun']->call(7, 2, 'get_task', ['task_id' => $task['id']]);
    }

    public function testRefusesAllOtherToolsAndUnrecognizedOrInvalidArguments(): void
    {
        foreach ([
            ['whoami', ['project_id' => 2]],
            ['search_tasks', ['after' => 0, 'limit' => 100, 'query' => 'anything']],
            ['search_tasks', ['after' => 0, 'limit' => 101]],
            ['search_tasks', ['after' => 0, 'limit' => 0]],
            ['search_tasks', ['after' => -1, 'limit' => 1]],
            ['search_tasks', ['limit' => 1]],
            ['get_task', ['task_id' => 1, 'project_id' => 2]],
            ['get_task', ['task_id' => 1.0]],
            ['get_task', ['task_id' => '1']],
            ['get_task', ['task_id' => 0]],
            ['update_task', ['id' => 1, 'title' => 'Forbidden']],
            ['get_me', []],
            ['get_projects', []],
            ['getTask', ['task_id' => 1]],
        ] as [$tool, $args]) {
            try {
                $this->container['mcpBosun']->call(7, 3, $tool, $args);
                self::fail('Unexpected success for ' . $tool . ' ' . json_encode($args));
            } catch (ToolError $error) {
                self::assertSame('Bosun tool call failed', $error->getMessage());
            }
        }
    }

    public function testOnlyThreeReadToolsAreDiscoverableAndOnlyWithAGrant(): void
    {
        $profile = $this->container['mcpBosun'];
        self::assertTrue(is_callable([$profile, 'listTools']));
        $tools = $profile->listTools(7, 3);
        self::assertSame(['whoami', 'search_tasks', 'get_task'], array_column($tools, 'name'));
        foreach ($tools as $tool) {
            self::assertTrue($tool['annotations']['readOnlyHint']);
            self::assertFalse($tool['inputSchema']['additionalProperties']);
        }

        unset($this->container['bosun']);
        $this->expectException(ToolError::class);
        $profile->listTools(7, 3);
    }
}
