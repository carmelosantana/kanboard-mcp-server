<?php

declare(strict_types=1);

namespace McpServerTests;

use McpServerVendor\PHPAgents\Mcp\Server\CallContext;
use McpServerVendor\PHPAgents\Mcp\Server\Server;
use McpServerVendor\PHPAgents\Mcp\Server\ToolRegistry;
use Kanboard\Action\TaskAssignColorPriority;
use Kanboard\Core\ObjectStorage\ObjectStorageInterface;
use Kanboard\Core\Security\Role;
use Kanboard\Model\TaskModel;
use Kanboard\Plugin\McpServer\Mcp\ProcedureCaller;
use Kanboard\Plugin\McpServer\Tools\Folded;
use Kanboard\ServiceProvider\ExternalLinkProvider;
use PHPUnit\Framework\TestCase;
use Pimple\Container;

require_once __DIR__ . '/KanboardFixture.php';
require_once __DIR__ . '/../vendor-mcp-server/autoload.php';

final class WriteFoldsTest extends TestCase
{
    private Container $container;
    private Server $server;
    private array $writer;
    private array $viewer;

    protected function setUp(): void
    {
        $this->container = KanboardFixture::container();
        $this->container->register(new ExternalLinkProvider());
        $this->container['objectStorage'] = $this->createStub(ObjectStorageInterface::class);
        $this->writer = $this->user('write-manager', Role::APP_ADMIN);
        $this->viewer = $this->user('write-viewer', Role::APP_USER);

        $registry = new ToolRegistry();
        Folded::registerWrites($registry, new ProcedureCaller($this->container), $this->container);
        $this->server = new Server($registry);
    }

    protected function tearDown(): void
    {
        KanboardFixture::release($this->container ?? null);
    }

    public function testEveryWriteActionAnswersAndEveryFoldedGoWriteIsCovered(): void
    {
        $cases = $this->cases();
        $mapping = json_decode(file_get_contents(__DIR__ . '/../Tools/go-tools.json'), true, flags: JSON_THROW_ON_ERROR);
        $expected = [];
        foreach ($mapping as $row) {
            $tool = $row['tool'] ?? '';
            if (str_ends_with($tool, '_write') && !in_array($tool, ['user_write', 'chat_write'], true)) {
                $expected[$row['old']] = $tool . '.' . $row['action'];
            }
        }

        $listed = array_column($this->dispatch('tools/list', [], $this->writer)['result']['tools'], null, 'name');
        self::assertEqualsCanonicalizing(array_keys($cases), array_keys($listed));
        $covered = [];
        foreach ($cases as $tool => $actions) {
            self::assertEqualsCanonicalizing(array_keys($actions), $listed[$tool]['inputSchema']['properties']['action']['enum']);
            self::assertFalse($listed[$tool]['annotations']['destructiveHint']);
            foreach ($actions as $action => $calls) {
                foreach ($calls as [$old, $args]) {
                    self::assertArrayNotHasKey($old, $covered);
                    $covered[$old] = "$tool.$action";
                    $this->value($tool, $action, $args);
                }
            }
        }

        self::assertEquals($expected, $covered);
    }

    public function testViewerIsDeniedEveryProjectScopedProjectAndBoardWrite(): void
    {
        $cases = $this->cases();
        unset($cases['project_write']['create'], $cases['project_write']['create_private']);
        foreach (array_intersect_key($cases, array_flip(['project_write', 'board_write'])) as $tool => $actions) {
            foreach ($actions as $action => $calls) {
                foreach ($calls as [, $args]) {
                    $this->denial($tool, $action, $args);
                }
            }
        }
    }

    public function testPlainAppUserCanCreatePrivateProject(): void
    {
        $result = $this->call('project_write', 'create_private', ['name' => 'My private project'], $this->viewer);
        self::assertFalse($result['isError'], $result['content'][0]['text']);
        $projectId = json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
        $project = $this->container['projectModel']->getById($projectId);
        self::assertSame(1, (int) $project['is_private']);
        self::assertSame(Role::PROJECT_MANAGER, $this->container['projectUserRoleModel']->getUserRole($projectId, $this->viewer['id']));
    }

    public static function taskRelocations(): array
    {
        return ['transfer' => ['transfer'], 'copy' => ['copy']];
    }

    /** @dataProvider taskRelocations */
    #[\PHPUnit\Framework\Attributes\DataProvider('taskRelocations')]
    public function testRelocationRequiresWriteAccessInSource(string $action): void
    {
        $args = $this->cases()['task_write'][$action][0][1];
        $source = (int) $this->container['taskFinderModel']->getProjectId($args['task_id']);
        $roles = $this->container['projectUserRoleModel'];
        $roles->addUser($args['project_id'], $this->viewer['id'], Role::PROJECT_MEMBER);
        $this->denial('task_write', $action, $args);
        self::assertSame($source, (int) $this->container['taskFinderModel']->getProjectId($args['task_id']));

        $roles->changeUserRole($source, $this->viewer['id'], Role::PROJECT_MEMBER);
        $result = $this->call('task_write', $action, $args, $this->viewer);
        self::assertFalse($result['isError'], $result['content'][0]['text']);
        $task = $action === 'copy' ? json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR) : $args['task_id'];
        self::assertSame($args['project_id'], (int) $this->container['taskFinderModel']->getProjectId($task));
    }

    public static function guardedWrites(): array
    {
        return [
            'task link' => ['link_write', 'update_task_link'],
            'external link' => ['link_write', 'external_update'],
            'task tags' => ['tag_write', 'set_task_tags'],
            'column position' => ['board_write', 'columns_reorder'],
            'swimlane update' => ['board_write', 'swimlane_update'],
            'swimlane position' => ['board_write', 'swimlane_position'],
            'task metadata' => ['metadata_write', 'task'],
            'project metadata' => ['metadata_write', 'project'],
        ];
    }

    /** @dataProvider guardedWrites */
    #[\PHPUnit\Framework\Attributes\DataProvider('guardedWrites')]
    public function testViewerCannotWriteGuardedRecords(string $tool, string $action): void
    {
        $cases = $this->cases();
        $args = $cases[$tool][$action][0][1];
        $writableProject = $cases['task_write']['copy'][0][1]['project_id'];
        $this->container['projectUserRoleModel']->addUser($writableProject, $this->viewer['id'], Role::PROJECT_MANAGER);

        // Use a writable task or project for the procedure's ACL check while the other record stays view-only.
        if ($tool === 'link_write' || $action === 'set_task_tags') {
            $args['task_id'] = (int) $this->container['taskCreationModel']->create([
                'title' => 'Writable task', 'project_id' => $writableProject,
            ]);
        } elseif ($tool === 'board_write') {
            $args['project_id'] = $writableProject;
        }

        $this->denial($tool, $action, $args);
    }

    public function testMissingAndForeignTaskLinksHaveTheSameDenial(): void
    {
        $cases = $this->cases();
        $args = $cases['link_write']['update_task_link'][0][1];
        $foreign = $this->denial('link_write', 'update_task_link', $args);
        $project = $cases['task_write']['copy'][0][1]['project_id'];
        $this->container['projectUserRoleModel']->addUser($project, $this->viewer['id'], Role::PROJECT_MEMBER);
        $args['task_id'] = (int) $this->container['taskCreationModel']->create([
            'title' => 'Writable task', 'project_id' => $project,
        ]);

        $mismatched = $this->denial('link_write', 'update_task_link', $args);
        $args['task_link_id'] = 999999;
        $missing = $this->call('link_write', 'update_task_link', $args, $this->viewer);
        self::assertTrue($missing['isError']);
        self::assertSame(array_fill(0, 3, 'Access denied'), [$foreign, $mismatched, $missing['content'][0]['text']]);
    }

    public function testCommentWriteRejectsCreateWithSpoofedIdentity(): void
    {
        $task = $this->cases()['task_write']['copy'][0][1]['task_id'];
        $arguments = [
            'action' => 'create',
            'task_id' => $task,
            'content' => 'Spoofed comment',
            'user_id' => $this->viewer['id'],
            'owner_id' => $this->viewer['id'],
        ];
        $response = $this->dispatch('tools/call', ['name' => 'comment_write', 'arguments' => $arguments], $this->writer);
        self::assertSame(-32602, $response['error']['code']);
        self::assertSame('action is not an allowed value', $response['error']['message']);
        self::assertCount(1, $this->container['commentModel']->getAll($task));
    }

    public function testCommentEditCannotImpersonateAnotherAuthor(): void
    {
        $cases = $this->cases();
        $comment = $cases['comment_write']['update'][0][1];
        $project = $cases['project_write']['update'][0][1]['project_id'];
        $this->container['projectUserRoleModel']->changeUserRole($project, $this->viewer['id'], Role::PROJECT_MEMBER);
        $result = $this->call('comment_write', 'update', $comment + [
            'user_id' => $this->writer['id'],
            'owner_id' => $this->writer['id'],
        ], $this->viewer);
        self::assertTrue($result['isError']);
        $row = $this->container['commentModel']->getById($comment['id']);
        self::assertSame($this->writer['id'], (int) $row['user_id']);
        self::assertSame('Before', $row['comment']);
    }

    public function testWritesUseTheSessionIdentityForAttribution(): void
    {
        $cases = $this->cases();
        $caller = $this->writer['id'];
        $other = $this->viewer['id'];
        $identity = ['owner_id' => $other, 'user_id' => $other, 'creator_id' => $other];

        foreach (['project_upload' => 'projectFileModel', 'task_upload' => 'taskFileModel'] as $action => $model) {
            $file = $this->value('file_write', $action, $cases['file_write'][$action][0][1] + $identity);
            self::assertSame($caller, (int) $this->container[$model]->getById($file)['user_id']);
        }

        $copy = $this->value('task_write', 'copy', $cases['task_write']['copy'][0][1] + ['creator_id' => $other]);
        self::assertSame($caller, (int) $this->container['taskFinderModel']->getById($copy)['creator_id']);

        $this->value('subtask_write', 'start_timer', $cases['subtask_write']['start_timer'][0][1] + $identity);
        $subtask = $cases['subtask_write']['start_timer'][0][1]['subtask_id'];
        self::assertTrue($this->container['subtaskTimeTrackingModel']->hasTimer($subtask, $caller));
        self::assertFalse($this->container['subtaskTimeTrackingModel']->hasTimer($subtask, $other));
    }

    private function cases(): array
    {
        $c = $this->container;
        $user_id = $this->viewer['id'];
        $otherMember = $this->user('write-member', Role::APP_USER)['id'];
        $aliasMember = $this->user('write-alias-member', Role::APP_USER)['id'];
        $project_id = (int) $c['projectModel']->create(['name' => 'Write fixture'], $this->writer['id'], true);
        $destination = (int) $c['projectModel']->create(['name' => 'Destination'], $this->writer['id'], true);
        $c['projectUserRoleModel']->addUser($project_id, $user_id, Role::PROJECT_VIEWER);
        $group_id = (int) $c['groupModel']->create('Write group');
        $task_id = (int) $c['taskCreationModel']->create([
            'title' => 'Write task', 'project_id' => $project_id, 'creator_id' => $user_id,
        ]);
        $opposite_task_id = (int) $c['taskCreationModel']->create(['title' => 'Linked task', 'project_id' => $project_id]);
        $moving = (int) $c['taskCreationModel']->create(['title' => 'Moving task', 'project_id' => $project_id]);
        $c['taskStatusModel']->close($task_id);
        $subtask_id = (int) $c['subtaskModel']->create(['title' => 'Timer', 'task_id' => $task_id]);
        $comment_id = (int) $c['commentModel']->create(['task_id' => $task_id, 'user_id' => $this->writer['id'], 'comment' => 'Before']);
        $link_id = (int) $c['linkModel']->getAll()[0]['id'];
        $task_link_id = (int) $c['taskLinkModel']->create($task_id, $opposite_task_id, $link_id);
        $externalLink = (int) $c['taskExternalLinkModel']->create([
            'task_id' => $task_id, 'title' => 'Fixture link', 'url' => 'https://example.test/',
            'link_type' => 'weblink', 'dependency' => 'related',
        ]);
        $tag_id = (int) $c['tagModel']->create($project_id, 'old-tag');
        $column_id = (int) $c['columnModel']->getAll($project_id)[0]['id'];
        $category_id = (int) $c['categoryModel']->create(['project_id' => $project_id, 'name' => 'Old category']);
        $swimlane_id = (int) $c['swimlaneModel']->create($project_id, 'Old swimlane');
        $action_name = '\\' . TaskAssignColorPriority::class;
        $event_name = TaskModel::EVENT_CREATE_UPDATE;
        $file = ['filename' => 'fixture.txt', 'blob' => base64_encode("a\0b")];

        return [
            'task_write' => [
                'assign' => [['assign_task', compact('task_id') + ['user_id' => $this->writer['id']]]],
                'set_due' => [['set_task_due_date', compact('task_id') + ['due_date' => '2027-01-01']]],
                'open' => [['open_task', compact('task_id')]],
                'transfer' => [['move_task_to_project', ['task_id' => $moving, 'project_id' => $destination]]],
                'copy' => [['duplicate_task_to_project', compact('task_id') + ['project_id' => $destination]]],
            ],
            'subtask_write' => [
                'start_timer' => [['set_subtask_start_time', compact('subtask_id')]],
                'stop_timer' => [['set_subtask_end_time', compact('subtask_id')]],
            ],
            'comment_write' => [
                'update' => [['update_comment', ['id' => $comment_id, 'content' => 'Updated comment']]],
            ],
            'link_write' => [
                'update_task_link' => [['update_task_link', compact('task_link_id', 'task_id', 'opposite_task_id', 'link_id')]],
                'create_type' => [['create_link', ['label' => 'Write relation']]],
                'update_type' => [['update_link', compact('link_id') + ['opposite_link_id' => 0, 'label' => 'Updated relation']]],
                'external_create' => [['create_external_task_link', compact('task_id') + ['url' => 'https://example.test/new', 'type' => 'weblink', 'dependency' => 'related', 'title' => 'New link']]],
                'external_update' => [['update_external_task_link', compact('task_id') + ['link_id' => $externalLink, 'title' => 'Updated link']]],
            ],
            'tag_write' => [
                'create' => [['create_tag', compact('project_id') + ['tag' => 'new-tag']]],
                'update' => [['update_tag', compact('tag_id') + ['tag' => 'renamed-tag']]],
                'set_task_tags' => [['set_task_tags', compact('project_id', 'task_id') + ['tags' => ['new-tag']]]],
            ],
            'metadata_write' => [
                'task' => [['save_task_metadata', compact('task_id') + ['values' => ['stage' => 'ready']]]],
                'project' => [['save_project_metadata', compact('project_id') + ['values' => ['stage' => 'ready']]]],
            ],
            'file_write' => [
                'project_upload' => [['create_project_file', compact('project_id') + $file]],
                'task_upload' => [['create_task_file', compact('project_id', 'task_id') + $file]],
            ],
            'project_write' => [
                'create' => [['create_project', ['name' => 'New project']]],
                'create_private' => [['create_my_private_project', ['name' => 'New private project']]],
                'update' => [['update_project', compact('project_id') + ['description' => 'Updated description']]],
                'disable' => [['disable_project', compact('project_id')]],
                'enable' => [['enable_project', compact('project_id')]],
                'public_on' => [['enable_project_public_access', compact('project_id')]],
                'public_off' => [['disable_project_public_access', compact('project_id')]],
                'member_add' => [
                    ['add_project_user', compact('project_id') + ['user_id' => $otherMember]],
                    ['assign_user_to_project', compact('project_id') + ['user_id' => $aliasMember]],
                ],
                'member_role' => [['change_project_user_role', compact('project_id', 'user_id') + ['role' => Role::PROJECT_MEMBER]]],
                'group_add' => [['add_project_group', compact('project_id', 'group_id')]],
                'group_role' => [['change_project_group_role', compact('project_id', 'group_id') + ['role' => Role::PROJECT_VIEWER]]],
            ],
            'board_write' => [
                'column_create' => [['create_column', compact('project_id') + ['title' => 'New column']]],
                'column_update' => [['update_column', compact('column_id') + ['title' => 'Updated column']]],
                'columns_reorder' => [['reorder_columns', compact('project_id', 'column_id') + ['position' => 2]]],
                'category_create' => [['create_category', compact('project_id') + ['name' => 'New category']]],
                'category_update' => [['update_category', compact('category_id') + ['name' => 'Updated category']]],
                'swimlane_create' => [['create_swimlane', compact('project_id') + ['name' => 'New swimlane']]],
                'swimlane_update' => [['update_swimlane', compact('project_id', 'swimlane_id') + ['name' => 'Updated swimlane']]],
                'swimlane_position' => [['change_swimlane_position', compact('project_id', 'swimlane_id') + ['position' => 1]]],
                'swimlane_disable' => [['disable_swimlane', compact('project_id', 'swimlane_id')]],
                'swimlane_enable' => [['enable_swimlane', compact('project_id', 'swimlane_id')]],
                'action_create' => [['create_action', compact('project_id', 'event_name', 'action_name') + ['params' => ['priority' => 1, 'color_id' => 'blue']]]],
            ],
        ];
    }

    private function user(string $username, string $role): array
    {
        $id = (int) $this->container['userModel']->create(['username' => $username, 'role' => $role]);
        return compact('id', 'username', 'role');
    }

    private function value(string $tool, string $action, array $args): mixed
    {
        $result = $this->call($tool, $action, $args, $this->writer);
        $text = $result['content'][0]['text'];
        self::assertFalse($result['isError'], "$tool.$action $text");
        return json_decode($text, true, flags: JSON_THROW_ON_ERROR);
    }

    private function call(string $tool, string $action, array $args, array $user): array
    {
        $params = ['name' => $tool, 'arguments' => ['action' => $action] + $args];
        $response = $this->dispatch('tools/call', $params, $user);
        self::assertArrayHasKey('result', $response, "$tool.$action " . json_encode($response));
        return $response['result'];
    }

    private function denial(string $tool, string $action, array $args): string
    {
        $result = $this->call($tool, $action, $args, $this->viewer);
        self::assertTrue($result['isError'], "$tool.$action");
        $message = $result['content'][0]['text'];
        self::assertStringStartsWith('Access denied', $message, "$tool.$action");
        return $message;
    }

    private function dispatch(string $method, array $params, array $user): array
    {
        $this->container['userSession']->initialize($user);
        return $this->server->dispatch(
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params],
            new CallContext($user, 'full'),
        );
    }
}
