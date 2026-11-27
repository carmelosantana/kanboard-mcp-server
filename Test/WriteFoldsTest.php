<?php

declare(strict_types=1);

namespace McpServerTests;

use CarmeloSantana\PHPAgents\Mcp\Server\CallContext;
use CarmeloSantana\PHPAgents\Mcp\Server\Server;
use CarmeloSantana\PHPAgents\Mcp\Server\ToolRegistry;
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
        $this->container['objectStorage'] = $this->createMock(ObjectStorageInterface::class);
        $this->writer = $this->user('write-manager', Role::APP_ADMIN);
        $this->viewer = $this->user('write-viewer', Role::APP_USER);

        $registry = new ToolRegistry();
        Folded::registerWrites($registry, new ProcedureCaller($this->container), $this->container);
        $this->server = new Server($registry);
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    public function testEveryWriteActionAnswersAndEveryFoldedGoWriteIsCovered(): void
    {
        $cases = $this->cases();
        $mapping = json_decode(file_get_contents(__DIR__ . '/fixtures/old-to-new.json'), true, flags: JSON_THROW_ON_ERROR);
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

    public function testViewerIsDeniedEveryProjectAndBoardWrite(): void
    {
        foreach (array_intersect_key($this->cases(), array_flip(['project_write', 'board_write'])) as $tool => $actions) {
            foreach ($actions as $action => $calls) {
                foreach ($calls as [, $args]) {
                    $result = $this->call($tool, $action, $args, $this->viewer);
                    self::assertTrue($result['isError'], "$tool.$action");
                    self::assertStringStartsWith('Access denied', $result['content'][0]['text'], "$tool.$action");
                }
            }
        }
    }

    public function testWritesUseTheSessionIdentityForAttribution(): void
    {
        $cases = $this->cases();
        $caller = $this->writer['id'];
        $other = $this->viewer['id'];
        $identity = ['owner_id' => $other, 'user_id' => $other, 'creator_id' => $other];

        $comment = $cases['comment_write']['update'][0][1];
        $this->value('comment_write', 'update', $comment + $identity);
        $row = $this->container['commentModel']->getById($comment['id']);
        self::assertSame($caller, (int) $row['user_id']);
        self::assertSame($comment['content'], $row['comment']);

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

    private function dispatch(string $method, array $params, array $user): array
    {
        $this->container['userSession']->initialize($user);
        return $this->server->dispatch(
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params],
            new CallContext($user, 'full'),
        );
    }
}
