<?php

declare(strict_types=1);

namespace McpServerTests;

use McpServerVendor\PHPAgents\Mcp\Server\CallContext;
use McpServerVendor\PHPAgents\Mcp\Server\Server;
use McpServerVendor\PHPAgents\Mcp\Server\ToolRegistry;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\ObjectStorage\ObjectStorageInterface;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\McpServer\Mcp\ProcedureCaller;
use Kanboard\Plugin\McpServer\Tools\Delete;
use Kanboard\Plugin\McpServer\Tools\Folded;
use Kanboard\ServiceProvider\ExternalLinkProvider;
use PHPUnit\Framework\TestCase;
use Pimple\Container;

require_once __DIR__ . '/KanboardFixture.php';
require_once __DIR__ . '/../vendor-mcp-server/autoload.php';

final class DeleteToolTest extends TestCase
{
    private Container $container;
    private array $admin;
    private array $viewer;
    private int $project;
    private int $task;

    protected function setUp(): void
    {
        $c = $this->container = KanboardFixture::container();
        $c->register(new ExternalLinkProvider());
        $c['objectStorage'] = $this->createMock(ObjectStorageInterface::class);
        $this->admin = $this->user('delete-manager', Role::APP_ADMIN);
        $this->viewer = $this->user('delete-viewer', Role::APP_USER);
        $c['userSession']->initialize($this->admin);
        $this->project = (int) $c['projectModel']->create(['name' => 'Delete fixture'], $this->admin['id'], true);
        $c['projectUserRoleModel']->addUser($this->project, $this->viewer['id'], Role::PROJECT_VIEWER);
        $this->task = (int) $c['taskCreationModel']->create(['title' => 'Delete fixture', 'project_id' => $this->project]);
    }

    protected function tearDown(): void
    {
        KanboardFixture::release($this->container ?? null);
    }

    public function testConfirmationMustBePresentAndStrictlyMatchBeforeDeleting(): void
    {
        $arguments = ['kind' => 'task', 'id' => $this->task, 'confirm_id' => $this->task];
        foreach (array_keys($arguments) as $field) {
            $response = $this->call(array_diff_key($arguments, [$field => true]));
            self::assertSame(-32602, $response['error']['code']);
            self::assertStringContainsString($field, $response['error']['message']);
        }
        foreach ([$this->task + 1, (float) $this->task] as $wrongId) {
            $response = $this->call(array_replace($arguments, ['confirm_id' => $wrongId]));
            self::assertTrue($response['result']['isError']);
            self::assertStringContainsString('confirm_id', $response['result']['content'][0]['text']);
        }

        self::assertNotEmpty($this->container['taskFinderModel']->getById($this->task));
        $this->assertDeleted($this->call($arguments));
        self::assertEmpty($this->container['taskFinderModel']->getById($this->task));
    }

    public function testAdminKindsAreExcludedAndRejectedOnBothOtherProfiles(): void
    {
        $adminKinds = ['group', 'group_member'];
        $adminEnum = $this->definition('admin')['inputSchema']['properties']['kind']['enum'];
        $fullEnum = $this->definition('full')['inputSchema']['properties']['kind']['enum'];
        self::assertEqualsCanonicalizing(array_values(array_diff($adminEnum, $adminKinds)), $fullEnum);
        foreach (['full', 'core'] as $profile) {
            $enum = $this->definition($profile)['inputSchema']['properties']['kind']['enum'];
            foreach ($adminKinds as $kind) {
                self::assertNotContains($kind, $enum);
                $response = $this->call(['kind' => $kind, 'id' => 1, 'confirm_id' => 1, 'group_id' => 1], $profile);
                self::assertSame(-32602, $response['error']['code']);
                self::assertStringContainsString('kind', $response['error']['message']);
            }
        }
    }

    public function testDeleteHasDestructiveAndNonIdempotentAnnotations(): void
    {
        foreach (['full', 'core', 'admin'] as $profile) {
            $annotations = $this->definition($profile)['annotations'];
            self::assertTrue($annotations['destructiveHint']);
            self::assertFalse($annotations['idempotentHint']);
        }
    }

    public function testEveryFoldedGoRemovalMapsToOneKindAndDispatches(): void
    {
        $go = json_decode(file_get_contents(__DIR__ . '/../docs/tools.json'), true, flags: JSON_THROW_ON_ERROR);
        $mapping = json_decode(file_get_contents(__DIR__ . '/fixtures/old-to-new.json'), true, flags: JSON_THROW_ON_ERROR);
        $foldedRemovals = [];
        foreach ($go as $row) {
            if ($row['final'] === 'fold' && preg_match('/^(remove|delete)_/', $row['name'])) {
                $foldedRemovals[] = $row['name'];
            }
        }
        $deleteRows = array_values(array_filter($mapping, static fn (array $row): bool => $row['tool'] === 'delete'));
        self::assertEqualsCanonicalizing($foldedRemovals, array_column($deleteRows, 'old'));

        $cases = $this->cases();
        $kinds = array_column($deleteRows, 'action');
        self::assertEqualsCanonicalizing(array_keys($cases), $kinds);
        self::assertEqualsCanonicalizing([...$kinds, 'artifact'], $this->definition('admin')['inputSchema']['properties']['kind']['enum']);

        foreach ($cases as $kind => [$id, $extra, $exists]) {
            self::assertNotEmpty($exists(), $kind);
            $profile = in_array($kind, ['group', 'group_member'], true) ? 'admin' : 'full';
            $this->assertDeleted($this->call(['kind' => $kind, 'id' => $id, 'confirm_id' => $id] + $extra, $profile), $kind);
            self::assertEmpty($exists(), $kind);
        }
    }

    public function testScopedDeletesCannotRemoveRecordsFromAnotherParent(): void
    {
        $otherProject = (int) $this->container['projectModel']->create(['name' => 'Other project'], $this->admin['id'], true);
        $otherTask = (int) $this->container['taskCreationModel']->create(['title' => 'Other task', 'project_id' => $otherProject]);
        $cases = $this->cases();
        foreach ([
            'external_link' => ['task_id' => $otherTask],
            'project_file' => ['project_id' => $otherProject],
            'swimlane' => ['project_id' => $otherProject],
        ] as $kind => $scope) {
            [$id, , $exists] = $cases[$kind];
            $response = $this->call(['kind' => $kind, 'id' => $id, 'confirm_id' => $id] + $scope);
            self::assertTrue($response['result']['isError'], $kind);
            self::assertNotEmpty($exists(), $kind);
        }
    }

    public function testDeletePreservesSessionPermissions(): void
    {
        $cases = $this->cases();
        foreach (['task_metadata', 'project_metadata', 'link_type', 'group_member', 'group'] as $kind) {
            [$id, $extra, $exists] = $cases[$kind];
            $profile = in_array($kind, ['group', 'group_member'], true) ? 'admin' : 'full';
            $response = $this->call(['kind' => $kind, 'id' => $id, 'confirm_id' => $id] + $extra, $profile, $this->viewer);
            self::assertTrue($response['result']['isError'], $kind);
            self::assertNotEmpty($exists(), $kind);
        }
    }

    public function testArtifactDeletionRequiresConfirmationAndUsesProcedurePermissionsInEachProfile(): void
    {
        $artifacts = [91 => true, 92 => true, 93 => true];
        $container = $this->container;
        $managerId = $this->admin['id'];
        $container['api']->getProcedureHandler()->withCallback(
            'artifactRemove',
            static function ($artifact_id) use ($container, $managerId, &$artifacts): bool {
                if ((int) $container['userSession']->getId() !== $managerId || !isset($artifacts[$artifact_id])) {
                    throw new AccessDeniedException();
                }
                unset($artifacts[$artifact_id]);
                return true;
            },
        );

        foreach (['core' => 91, 'full' => 92, 'admin' => 93] as $profile => $id) {
            self::assertContains('artifact', $this->definition($profile)['inputSchema']['properties']['kind']['enum']);
            $args = ['kind' => 'artifact', 'id' => $id, 'confirm_id' => $id];
            $unconfirmed = $this->call(array_replace($args, ['confirm_id' => $id + 1]), $profile);
            self::assertTrue($unconfirmed['result']['isError']);
            self::assertStringContainsString('confirm_id', $unconfirmed['result']['content'][0]['text']);
            $denied = $this->call($args, $profile, $this->viewer);
            self::assertTrue($denied['result']['isError']);
            self::assertSame('Access denied', $denied['result']['content'][0]['text']);
            self::assertArrayHasKey($id, $artifacts);
            $this->assertDeleted($this->call($args, $profile), 'artifact');
            self::assertArrayNotHasKey($id, $artifacts);
        }
    }

    public static function scopedKinds(): array
    {
        return [
            'external link' => ['external_link'],
            'swimlane' => ['swimlane'],
            'project file' => ['project_file'],
            'task metadata' => ['task_metadata'],
        ];
    }

    /** @dataProvider scopedKinds */
    public function testMissingAndForeignDeleteTargetsHaveTheSameDenial(string $kind): void
    {
        [$foreignId, $extra, $exists] = $this->cases()[$kind];
        $caller = $this->user('outside-project', Role::APP_USER);
        foreach (['missing' => 999999, 'foreign' => $foreignId] as $target => $id) {
            $response = $this->call(['kind' => $kind, 'id' => $id, 'confirm_id' => $id] + $extra, 'full', $caller);
            self::assertTrue($response['result']['isError'], $target);
            self::assertSame('Access denied', $response['result']['content'][0]['text'], $target);
        }
        self::assertNotEmpty($exists());
    }

    public function testMissingAndForeignCategoryUpdatesHaveTheSameDenial(): void
    {
        [$foreignId] = $this->cases()['category'];
        $user = $this->user('outside-project', Role::APP_USER);
        $this->container['userSession']->initialize($user);
        $registry = new ToolRegistry();
        Folded::registerWrites($registry, new ProcedureCaller($this->container), $this->container);
        $server = new Server($registry);
        $context = new CallContext($user, 'full');

        foreach (['missing' => 999999, 'foreign' => $foreignId] as $target => $id) {
            $response = $server->dispatch(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
                'name' => 'board_write',
                'arguments' => ['action' => 'category_update', 'category_id' => $id, 'name' => 'Denied update'],
            ]], $context);
            self::assertTrue($response['result']['isError'], $target);
            self::assertSame('Access denied', $response['result']['content'][0]['text'], $target);
        }
    }

    private function cases(): array
    {
        $c = $this->container;
        $project = $this->project;
        $task = $this->task;
        $member = $this->viewer['id'];
        $otherTask = (int) $c['taskCreationModel']->create(['title' => 'Linked task', 'project_id' => $project]);
        $subtask = (int) $c['subtaskModel']->create(['task_id' => $task, 'title' => 'Subtask']);
        $comment = (int) $c['commentModel']->create(['task_id' => $task, 'user_id' => $this->admin['id'], 'comment' => 'Comment']);
        $linkType = (int) $c['linkModel']->create('Fixture type');
        $taskLink = (int) $c['taskLinkModel']->create($task, $otherTask, $linkType);
        $externalLink = (int) $c['taskExternalLinkModel']->create([
            'task_id' => $task, 'title' => 'Fixture link', 'url' => 'https://example.test/',
            'link_type' => 'weblink', 'dependency' => 'related',
        ]);
        $tag = (int) $c['tagModel']->create($project, 'fixture-tag');
        $c['taskMetadataModel']->save($task, ['fixture' => 'present']);
        $c['projectMetadataModel']->save($project, ['fixture' => 'present']);
        $taskFile = (int) $c['taskFileModel']->create($task, 'task.txt', 'fixture/task.txt', 5);
        $projectFile = (int) $c['projectFileModel']->create($project, 'project.txt', 'fixture/project.txt', 5);
        $column = (int) $c['columnModel']->create($project, 'Extra column');
        $category = (int) $c['categoryModel']->create(['project_id' => $project, 'name' => 'Fixture category']);
        $swimlane = (int) $c['swimlaneModel']->create($project, 'Fixture swimlane');
        $action = (int) $c['actionModel']->create(['project_id' => $project, 'event_name' => 'task.create', 'action_name' => 'Fixture', 'params' => []]);
        $group = (int) $c['groupModel']->create('Fixture group');
        $c['projectGroupRoleModel']->addGroup($project, $group, Role::PROJECT_MEMBER);
        $groupMember = $this->admin['id'];
        $c['groupMemberModel']->addUser($group, $groupMember);
        $removableTask = (int) $c['taskCreationModel']->create(['title' => 'Standalone task', 'project_id' => $project]);
        $removableProject = (int) $c['projectModel']->create(['name' => 'Standalone project'], $this->admin['id'], true);

        return [
            'task' => [$removableTask, [], fn () => $c['taskFinderModel']->getById($removableTask)],
            'subtask' => [$subtask, [], fn () => $c['subtaskModel']->getById($subtask)],
            'comment' => [$comment, [], fn () => $c['commentModel']->getById($comment)],
            'task_link' => [$taskLink, [], fn () => $c['taskLinkModel']->getById($taskLink)],
            'external_link' => [$externalLink, ['task_id' => $task], fn () => $c['taskExternalLinkModel']->getById($externalLink)],
            'link_type' => [$linkType, [], fn () => $c['linkModel']->getById($linkType)],
            'tag' => [$tag, [], fn () => $c['tagModel']->getById($tag)],
            'task_metadata' => [$task, ['name' => 'fixture'], fn () => $c['taskMetadataModel']->get($task, 'fixture')],
            'project_metadata' => [$project, ['name' => 'fixture'], fn () => $c['projectMetadataModel']->get($project, 'fixture')],
            'task_file' => [$taskFile, [], fn () => $c['taskFileModel']->getById($taskFile)],
            'project_file' => [$projectFile, ['project_id' => $project], fn () => $c['projectFileModel']->getById($projectFile)],
            'column' => [$column, [], fn () => $c['columnModel']->getById($column)],
            'category' => [$category, [], fn () => $c['categoryModel']->getById($category)],
            'swimlane' => [$swimlane, ['project_id' => $project], fn () => $c['swimlaneModel']->getById($swimlane)],
            'action' => [$action, [], fn () => $c['actionModel']->getById($action)],
            'project' => [$removableProject, [], fn () => $c['projectModel']->getById($removableProject)],
            'project_member' => [$member, ['project_id' => $project], fn () => $c['projectUserRoleModel']->getUserRole($project, $member)],
            'project_group' => [$group, ['project_id' => $project], fn () => $c['projectGroupRoleModel']->getGroups($project)],
            'group_member' => [$groupMember, ['group_id' => $group], fn () => $c['groupMemberModel']->isMember($group, $groupMember)],
            'group' => [$group, [], fn () => $c['groupModel']->getById($group)],
        ];
    }

    private function user(string $username, string $role): array
    {
        $id = (int) $this->container['userModel']->create(['username' => $username, 'role' => $role]);
        return compact('id', 'username', 'role');
    }

    private function definition(string $profile): array
    {
        $tools = $this->dispatch('tools/list', [], $profile, $this->admin)['result']['tools'];
        self::assertSame(['delete'], array_column($tools, 'name'));
        return $tools[0];
    }

    private function call(array $arguments, string $profile = 'full', ?array $user = null): array
    {
        return $this->dispatch('tools/call', ['name' => 'delete', 'arguments' => $arguments], $profile, $user ?? $this->admin);
    }

    private function dispatch(string $method, array $params, string $profile, array $user): array
    {
        $this->container['userSession']->initialize($user);
        $registry = new ToolRegistry();
        Delete::register($registry, new ProcedureCaller($this->container), $this->container, $profile);
        return (new Server($registry))->dispatch(
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params],
            new CallContext($user, $profile),
        );
    }

    private function assertDeleted(array $response, string $kind = 'task'): void
    {
        self::assertArrayHasKey('result', $response, json_encode($response));
        self::assertFalse($response['result']['isError'], "$kind " . $response['result']['content'][0]['text']);
        self::assertSame('true', $response['result']['content'][0]['text'], $kind);
    }
}
