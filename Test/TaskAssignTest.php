<?php

declare(strict_types=1);

namespace McpServerTests;

use McpServerVendor\PHPAgents\Mcp\Server\CallContext;
use McpServerVendor\PHPAgents\Mcp\Server\Server;
use McpServerVendor\PHPAgents\Mcp\Server\ToolRegistry;
use Kanboard\Core\Security\Role;
use Kanboard\Model\TaskModel;
use Kanboard\Plugin\McpServer\Mcp\ProcedureCaller;
use Kanboard\Plugin\McpServer\Mcp\TaskAssignment;
use Kanboard\Plugin\McpServer\Tools\Folded;
use Kanboard\Plugin\McpServer\Tools\Hot;
use PHPUnit\Framework\TestCase;
use Pimple\Container;

require_once __DIR__ . '/KanboardFixture.php';
require_once __DIR__ . '/../vendor-mcp-server/autoload.php';

/**
 * Two agents claiming one task: the first wins, the second is told who holds it. The owner changes in one
 * conditional UPDATE, so the same holds when the two calls arrive at once.
 */
final class TaskAssignTest extends TestCase
{
    private Container $container;
    private Server $server;
    private array $alice;
    private array $bob;
    private array $viewer;
    private int $project;
    private int $task;
    /** @var list<array<string, mixed>> */
    private array $assigneeEvents = [];

    protected function setUp(): void
    {
        $this->container = KanboardFixture::container();
        $this->alice = $this->user('claim-alice');
        $this->bob = $this->user('claim-bob');
        $this->viewer = $this->user('claim-viewer');

        $this->project = (int) $this->container['projectModel']->create(['name' => 'Claims']);
        $roles = $this->container['projectUserRoleModel'];
        $roles->addUser($this->project, $this->alice['id'], Role::PROJECT_MEMBER);
        $roles->addUser($this->project, $this->bob['id'], Role::PROJECT_MEMBER);
        $roles->addUser($this->project, $this->viewer['id'], Role::PROJECT_VIEWER);
        $this->task = (int) $this->container['taskCreationModel']->create(['title' => 'Up for grabs', 'project_id' => $this->project]);

        $this->container['dispatcher']->addListener(TaskModel::EVENT_ASSIGNEE_CHANGE, function ($event): void {
            $this->assigneeEvents[] = $event->getAll();
        });

        $registry = new ToolRegistry();
        $caller = new ProcedureCaller($this->container);
        Hot::register($registry, $caller);
        Folded::registerWrites($registry, $caller, $this->container);
        $this->server = new Server($registry);
    }

    protected function tearDown(): void
    {
        KanboardFixture::release($this->container ?? null);
    }

    public function testSecondClaimIsRefusedAndNamesTheHolder(): void
    {
        self::assertFalse($this->assign($this->alice, $this->alice['id'])['isError']);

        $second = $this->assign($this->bob, $this->bob['id']);
        self::assertTrue($second['isError']);
        self::assertSame(
            "Conflict: task {$this->task} is assigned to claim-alice (user {$this->alice['id']}). "
            . 'Pass force=true to task_write assign to reassign it.',
            $second['content'][0]['text'],
        );
        self::assertSame($this->alice['id'], $this->owner());
    }

    public function testClaimingYourOwnTaskAgainSucceeds(): void
    {
        self::assertFalse($this->assign($this->alice, $this->alice['id'])['isError']);
        $again = $this->assign($this->alice, $this->alice['id']);
        self::assertFalse($again['isError'], $again['content'][0]['text']);
        self::assertSame($this->alice['id'], $this->owner());
        self::assertCount(1, $this->assigneeEvents);
    }

    public function testHolderHandsTheTaskOverWithoutForce(): void
    {
        $this->assign($this->alice, $this->alice['id']);
        $handover = $this->assign($this->alice, $this->bob['id']);
        self::assertFalse($handover['isError'], $handover['content'][0]['text']);
        self::assertSame($this->bob['id'], $this->owner());
    }

    public function testAssigningSomeoneElsesTaskNeedsForce(): void
    {
        $this->assign($this->alice, $this->alice['id']);
        $third = $this->user('claim-carol');
        $this->container['projectUserRoleModel']->addUser($this->project, $third['id'], Role::PROJECT_MEMBER);

        $refused = $this->assign($this->bob, $third['id']);
        self::assertTrue($refused['isError']);
        self::assertStringStartsWith('Conflict: ', $refused['content'][0]['text']);
        self::assertSame($this->alice['id'], $this->owner());

        $forced = $this->assign($this->bob, $third['id'], ['force' => true]);
        self::assertFalse($forced['isError'], $forced['content'][0]['text']);
        self::assertSame($third['id'], $this->owner());
    }

    public function testAssigningTheCurrentHolderAgainIsNotAConflict(): void
    {
        $this->assign($this->alice, $this->alice['id']);
        $same = $this->assign($this->bob, $this->alice['id']);
        self::assertFalse($same['isError'], $same['content'][0]['text']);
        self::assertSame($this->alice['id'], $this->owner());
    }

    public function testWinningClaimFiresOneAssigneeChangeAndTheLoserNone(): void
    {
        $this->assign($this->alice, $this->alice['id']);
        $this->assign($this->bob, $this->bob['id']);

        self::assertCount(1, $this->assigneeEvents);
        self::assertSame($this->alice['id'], (int) $this->assigneeEvents[0]['task']['owner_id']);
        self::assertSame($this->alice['id'], (int) $this->assigneeEvents[0]['changes']['owner_id']);
    }

    public function testHotUpdateTaskCannotTakeAHeldTask(): void
    {
        $this->assign($this->alice, $this->alice['id']);

        $taken = $this->tool($this->bob, 'update_task', [
            'id' => $this->task, 'owner_id' => $this->bob['id'], 'title' => 'Mine now',
        ]);
        self::assertTrue($taken['isError']);
        self::assertStringStartsWith('Conflict: ', $taken['content'][0]['text']);
        $task = $this->container['taskFinderModel']->getById($this->task);
        self::assertSame($this->alice['id'], (int) $task['owner_id']);
        // The refusal comes before any other field is written.
        self::assertSame('Up for grabs', $task['title']);
    }

    public function testHotUpdateTaskClaimsAnUnassignedTaskAndWritesTheOtherFields(): void
    {
        $result = $this->tool($this->bob, 'update_task', [
            'id' => $this->task, 'owner_id' => $this->bob['id'], 'title' => 'Claimed and renamed',
        ]);
        self::assertFalse($result['isError'], $result['content'][0]['text']);
        $task = $this->container['taskFinderModel']->getById($this->task);
        self::assertSame($this->bob['id'], (int) $task['owner_id']);
        self::assertSame('Claimed and renamed', $task['title']);
    }

    public function testHotUpdateTaskLeavesTheOwnerAloneWhenAnotherFieldIsRefused(): void
    {
        // Kanboard's validation refuses a reference over 191 characters.
        $result = $this->tool($this->bob, 'update_task', [
            'id' => $this->task, 'owner_id' => $this->bob['id'], 'reference' => str_repeat('r', 200),
        ]);
        self::assertTrue($result['isError']);
        self::assertSame(0, $this->owner());
        self::assertSame([], $this->assigneeEvents);
    }

    public function testTaskMovedToAnotherProjectAfterTheChecksIsNotAssigned(): void
    {
        $other = (int) $this->container['projectModel']->create(['name' => 'Elsewhere']);
        $holder = $this->user('claim-elsewhere');
        // The task leaves the project the caller was authorized for, and gains a holder there, before the UPDATE.
        $assignment = new TaskAssignment($this->container, function () use ($other, $holder): void {
            $this->container['db']->table(TaskModel::TABLE)->eq('id', $this->task)
                ->update(['project_id' => $other, 'owner_id' => $holder['id']]);
        });
        $this->container['userSession']->initialize($this->bob);

        foreach ([false, true] as $force) {
            try {
                $assignment->assign($this->task, $this->bob['id'], $force);
                self::fail('Assigned a task in a project the caller cannot write');
            } catch (\McpServerVendor\PHPAgents\Mcp\Server\ToolError $error) {
                self::assertSame('Access denied', $error->getMessage());
            }
        }
        self::assertSame($holder['id'], $this->owner());
        self::assertSame([], $this->assigneeEvents);
    }

    public function testUnassigningATaskDeletedMeanwhileIsNotReportedAsDone(): void
    {
        $assignment = new TaskAssignment($this->container, function (): void {
            $this->container['db']->table(TaskModel::TABLE)->eq('id', $this->task)->remove();
        });
        $this->container['userSession']->initialize($this->alice);

        $this->expectException(\McpServerVendor\PHPAgents\Mcp\Server\ToolError::class);
        $this->expectExceptionMessage('Access denied');
        $assignment->assign($this->task, 0);
    }

    public function testViewerAndOutsiderAreDeniedBeforeTheOwnerChanges(): void
    {
        $outsider = $this->user('claim-outsider');
        foreach ([$this->viewer, $outsider] as $user) {
            foreach ([[], ['force' => true]] as $extra) {
                $result = $this->assign($user, $this->alice['id'], $extra);
                self::assertTrue($result['isError']);
                self::assertSame('Access denied', $result['content'][0]['text']);
            }
        }
        self::assertSame(0, $this->owner());
        self::assertSame([], $this->assigneeEvents);
    }

    public function testTargetMustBeAssignableInTheProject(): void
    {
        $outsider = $this->user('claim-stranger');
        foreach ([$outsider['id'], $this->viewer['id'], 999999] as $target) {
            $result = $this->assign($this->alice, $target);
            self::assertTrue($result['isError']);
            self::assertSame('updateTask returned false', $result['content'][0]['text']);
        }
        self::assertSame(0, $this->owner());
    }

    public function testMissingTaskIsDeniedLikeAnyOther(): void
    {
        $result = $this->tool($this->alice, 'task_write', ['action' => 'assign', 'task_id' => 999999, 'user_id' => $this->alice['id']]);
        self::assertTrue($result['isError']);
        self::assertSame('Access denied', $result['content'][0]['text']);
    }

    public function testReadOnlyTokenCannotClaim(): void
    {
        $this->container['mcpServerTokenScope'] = 'read';
        $result = $this->assign($this->alice, $this->alice['id']);
        self::assertTrue($result['isError']);
        self::assertSame('read-only token', $result['content'][0]['text']);
        self::assertSame(0, $this->owner());
    }

    public function testLostRaceIsAConflictWhenTheOwnerChangesAfterTheRead(): void
    {
        // The other agent's write lands between this call's read and its UPDATE.
        $assignment = new TaskAssignment($this->container, function (): void {
            $this->container['db']->table(TaskModel::TABLE)->eq('id', $this->task)->update(['owner_id' => $this->alice['id']]);
        });
        $this->container['userSession']->initialize($this->bob);

        try {
            $assignment->assign($this->task, $this->bob['id']);
            self::fail('The losing claim was accepted');
        } catch (\McpServerVendor\PHPAgents\Mcp\Server\ToolError $error) {
            self::assertStringStartsWith("Conflict: task {$this->task} is assigned to claim-alice", $error->getMessage());
        }
        self::assertSame($this->alice['id'], $this->owner());
        self::assertSame([], $this->assigneeEvents);
    }

    private function assign(array $as, int $userId, array $extra = []): array
    {
        return $this->tool($as, 'task_write', ['action' => 'assign', 'task_id' => $this->task, 'user_id' => $userId] + $extra);
    }

    private function tool(array $as, string $name, array $arguments): array
    {
        $this->container['userSession']->initialize($as);
        $response = $this->server->dispatch(
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $arguments]],
            new CallContext($as, 'full'),
        );
        self::assertArrayHasKey('result', $response, json_encode($response));
        return $response['result'];
    }

    private function owner(): int
    {
        return (int) $this->container['taskFinderModel']->getById($this->task)['owner_id'];
    }

    private function user(string $username): array
    {
        $role = Role::APP_USER;
        $id = (int) $this->container['userModel']->create(['username' => $username, 'role' => $role]);
        return compact('id', 'username', 'role');
    }
}
