<?php

declare(strict_types=1);

namespace McpServerTests;

use McpServerVendor\PHPAgents\Mcp\Server\CallContext;
use McpServerVendor\PHPAgents\Mcp\Server\SchemaValidator;
use McpServerVendor\PHPAgents\Mcp\Server\Server;
use McpServerVendor\PHPAgents\Mcp\Server\ToolRegistry;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\McpServer\Mcp\KanboardAuthenticator;
use Kanboard\Plugin\McpServer\Mcp\ProcedureCaller;
use Kanboard\Plugin\McpServer\Tools\Hot;
use PHPUnit\Framework\TestCase;
use Pimple\Container;

require_once __DIR__ . '/KanboardFixture.php';
require_once __DIR__ . '/../vendor-mcp-server/autoload.php';

final class HotToolsTest extends TestCase
{
    private Container $container;
    private Server $server;
    private array $user;
    private int $userId;

    protected function setUp(): void
    {
        $this->container = KanboardFixture::container();
        $token = bin2hex(random_bytes(16));
        $this->userId = KanboardFixture::agent($this->container, 'hot-agent', $token);
        $token = KanboardFixture::mcpToken($this->container, $this->userId);
        $user = (new KanboardAuthenticator($this->container))->authenticate('hot-agent', $token);
        self::assertNotNull($user);
        $this->user = $user;

        $registry = new ToolRegistry();
        Hot::register($registry, new ProcedureCaller($this->container));
        $this->server = new Server($registry);
    }

    protected function tearDown(): void
    {
        KanboardFixture::release($this->container ?? null);
    }

    public function testCoreToolsKeepTheirSchemasAndAllowClientDeferral(): void
    {
        $names = [
            'artifact', 'close_task', 'create_comment', 'create_subtask', 'create_task', 'create_task_link',
            'get_all_subtasks', 'get_all_task_links', 'get_columns', 'get_comment', 'get_me', 'get_task',
            'get_task_comments', 'get_task_tags', 'move_task_position', 'search_tasks', 'update_subtask',
            'update_task',
        ];
        // Preserve JSON objects, including get_me's empty properties object.
        $goTools = json_decode(file_get_contents(__DIR__ . '/../Tools/go-tools.json'), flags: JSON_THROW_ON_ERROR);
        $goSchemas = array_column($goTools, 'inputSchema', 'old');
        unset($goSchemas['create_task']->properties->creator_id);
        $action = $goSchemas['artifact']->properties->action;
        $action->enum = array_values(array_diff($action->enum, ['remove']));

        foreach (['core', 'full', 'admin'] as $profile) {
            $tools = $this->tools($profile);
            self::assertSame($names, array_keys($tools));
            foreach ($tools as $name => $tool) {
                self::assertSame(
                    json_encode($goSchemas[$name], JSON_THROW_ON_ERROR),
                    json_encode($tool['inputSchema'], JSON_THROW_ON_ERROR),
                    $name,
                );
                self::assertFalse($tool['_meta']['anthropic/alwaysLoad'] ?? false, $name);
            }
        }
    }

    public function testOutputSchemasDescribeRealKanboardResults(): void
    {
        $projectId = $this->project();
        $taskId = (int) $this->container['taskCreationModel']->create(['project_id' => $projectId, 'title' => 'Fixture task']);
        $oppositeId = (int) $this->container['taskCreationModel']->create(['project_id' => $projectId, 'title' => 'Linked task']);
        $this->container['subtaskModel']->create(['task_id' => $taskId, 'title' => 'Fixture subtask']);
        $this->container['commentModel']->create(['task_id' => $taskId, 'user_id' => $this->userId, 'comment' => 'Fixture comment']);
        $linkId = $this->container['linkModel']->getAll()[0]['id'];
        $this->container['taskLinkModel']->create($taskId, $oppositeId, $linkId);

        $tools = $this->tools();
        foreach ([
            'get_task' => [['task_id' => $taskId], null, 'title', 'Fixture task'],
            'search_tasks' => [['project_id' => $projectId, 'query' => 'Fixture'], 'tasks', 'title', 'Fixture task'],
            'get_all_subtasks' => [['task_id' => $taskId], 'subtasks', 'title', 'Fixture subtask'],
            'get_task_comments' => [['task_id' => $taskId], 'comments', 'comment', 'Fixture comment'],
            'get_all_task_links' => [['task_id' => $taskId], 'links', 'title', 'Linked task'],
        ] as $name => [$arguments, $listKey, $field, $expected]) {
            $result = $this->call($name, $arguments);
            $content = $result['structuredContent'];
            self::assertNull(SchemaValidator::validate($tools[$name]['outputSchema'], $content), $name);
            // Compare as the client receives both: MySQL and Postgres return FLOAT columns as 0.0, which JSON carries as 0.
            $wire = json_decode(json_encode($content, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($wire, json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR));
            $row = $listKey === null ? $content : $content[$listKey][0];
            self::assertSame($expected, $row[$field]);
        }

        $empty = $this->call('get_all_subtasks', ['task_id' => $oppositeId])['structuredContent'];
        self::assertSame(['subtasks' => []], $empty);
        self::assertNull(SchemaValidator::validate($tools['get_all_subtasks']['outputSchema'], $empty));
    }

    public function testProjectsResolveByNameAndColumnIdsKeepTheirGoStringInput(): void
    {
        $projectId = $this->project();
        $taskId = $this->value('create_task', [
            'project_name' => 'Hot tools fixture',
            'title' => 'Created by tool',
            'priority' => 1,
            'tags' => ['fixture'],
            'project_id' => $projectId + 1,
        ]);
        $task = $this->value('get_task', ['task_id' => $taskId]);
        self::assertSame($projectId, (int) $task['project_id']);
        self::assertSame('Created by tool', $task['title']);
        self::assertSame(1, (int) $task['priority']);
        self::assertNotEmpty($this->value('get_columns', ['project_id' => sprintf('%04d', $projectId)]));
        $invalid = $this->dispatch('tools/call', ['name' => 'get_columns', 'arguments' => ['project_id' => '1e2']]);
        self::assertTrue($invalid['result']['isError']);
        self::assertStringContainsString('project_id', $invalid['result']['content'][0]['text']);
    }

    public function testUpdatesPreserveFieldsGivenGoOmissionValues(): void
    {
        $projectId = $this->project();
        $taskId = $this->value('create_task', [
            'project_name' => 'Hot tools fixture',
            'title' => 'Original title',
            'description' => 'Keep this',
            'priority' => 1,
        ]);
        self::assertTrue($this->value('update_task', ['id' => $taskId, 'title' => 'Changed', 'description' => '', 'priority' => 0]));
        $task = $this->value('get_task', ['task_id' => $taskId]);
        self::assertSame($projectId, (int) $task['project_id']);
        self::assertSame('Changed', $task['title']);
        self::assertSame('Keep this', $task['description']);
        self::assertSame(1, (int) $task['priority']);

        $subtaskId = $this->value('create_subtask', ['task_id' => $taskId, 'title' => 'Subtask', 'status' => 1]);
        self::assertTrue($this->value('update_subtask', ['id' => $subtaskId, 'task_id' => $taskId, 'status' => 0, 'title' => 'Updated']));
        $subtask = $this->value('get_all_subtasks', ['task_id' => $taskId])['subtasks'][0];
        self::assertSame('Updated', $subtask['title']);
        self::assertSame(1, (int) $subtask['status']);
    }

    public function testCreateTaskUsesSessionCreatorEvenWhenGivenAnotherUser(): void
    {
        $projectId = $this->project();
        $otherUser = (int) $this->container['userModel']->create(['username' => 'other-creator', 'role' => Role::APP_USER]);
        $this->container['projectUserRoleModel']->addUser($projectId, $otherUser, Role::PROJECT_MEMBER);
        $taskId = $this->value('create_task', [
            'project_name' => 'Hot tools fixture',
            'title' => 'Session-owned task',
            'creator_id' => $otherUser,
        ]);
        $task = $this->value('get_task', ['task_id' => $taskId]);
        self::assertSame($this->userId, (int) $task['creator_id']);
        self::assertArrayNotHasKey('creator_id', $this->tools()['create_task']['inputSchema']['properties']);
    }

    public function testUpdateDescriptionsExplainGoOmissionValues(): void
    {
        $tools = $this->tools();
        foreach (['update_task', 'update_subtask'] as $name) {
            self::assertStringContainsString('Empty strings, zero values, and empty lists are ignored', $tools[$name]['description']);
            self::assertStringContainsString('clear fields or unassign', $tools[$name]['description']);
        }
    }

    public function testCommentDefaultsToCallerAndIndexReturnsOnlyNewestPreview(): void
    {
        $projectId = $this->project();
        $taskId = (int) $this->container['taskCreationModel']->create(['project_id' => $projectId, 'title' => 'Discuss']);
        $older = $this->value('create_comment', ['task_id' => $taskId, 'content' => 'Older comment']);
        $newer = $this->value('create_comment', ['task_id' => $taskId, 'content' => "First\r\n" . str_repeat('é', 120)]);
        self::assertSame("cite: #$taskId c" . $newer['id'], $newer['cite']);
        self::assertSame($this->userId, (int) $this->value('get_comment', ['comment_id' => $newer['id']])['user_id']);

        $all = $this->value('get_task_comments', ['task_id' => $taskId])['comments'];
        self::assertSame([$older['id'], $newer['id']], array_map('intval', array_column($all, 'id')));
        $result = $this->call('get_task_comments', ['task_id' => $taskId, 'last' => 1, 'index_only' => true]);
        $index = $result['structuredContent'];
        self::assertNull(SchemaValidator::validate($this->tools()['get_task_comments']['outputSchema'], $index));
        self::assertCount(1, $index['comments']);
        self::assertSame($newer['id'], (int) $index['comments'][0]['id']);
        self::assertSame('First ' . str_repeat('é', 114) . '…', $index['comments'][0]['preview']);
        self::assertArrayNotHasKey('comment', $index['comments'][0]);
    }

    public function testSubtaskUpdatesRequireTheCurrentParentTask(): void
    {
        $projectId = $this->project();
        $creator = $this->container['taskCreationModel'];
        $parent = (int) $creator->create(['project_id' => $projectId, 'title' => 'Parent task']);
        $other = (int) $creator->create(['project_id' => $projectId, 'title' => 'Other task']);
        $id = $this->value('create_subtask', ['task_id' => $parent, 'title' => 'Original']);

        $response = $this->dispatch('tools/call', [
            'name' => 'update_subtask',
            'arguments' => ['id' => $id, 'task_id' => $other, 'title' => 'Changed'],
        ]);
        self::assertTrue($response['result']['isError']);
        self::assertSame('Original', $this->value('get_all_subtasks', ['task_id' => $parent])['subtasks'][0]['title']);
    }

    public function testPositionMovesStayWithinTheTasksBoard(): void
    {
        $projectId = $this->project();
        $otherId = (int) $this->container['projectModel']->create(['name' => 'Other board']);
        $this->container['projectUserRoleModel']->addUser($otherId, $this->userId, Role::PROJECT_MANAGER);
        $taskId = (int) $this->container['taskCreationModel']->create(['project_id' => $projectId, 'title' => 'Move within board']);
        $columns = $this->value('get_columns', ['project_id' => (string) $projectId]);
        $otherColumns = $this->value('get_columns', ['project_id' => (string) $otherId]);
        $args = ['project_id' => $projectId, 'task_id' => $taskId, 'position' => 1, 'swimlane_id' => 0];
        self::assertTrue($this->value('move_task_position', $args + ['column_id' => (int) $columns[1]['id']]));

        $response = $this->dispatch('tools/call', [
            'name' => 'move_task_position',
            'arguments' => $args + ['column_id' => (int) $otherColumns[0]['id']],
        ]);
        self::assertTrue($response['result']['isError']);
        self::assertSame((int) $columns[1]['id'], (int) $this->value('get_task', ['task_id' => $taskId])['column_id']);
    }

    public function testGetMeScrubsSessionCredentials(): void
    {
        $me = $this->value('get_me', []);
        self::assertSame('hot-agent', $me['username']);
        foreach (['api_access_token', 'password', 'token', 'twofactor_secret'] as $field) {
            self::assertArrayNotHasKey($field, $me);
        }
    }

    public function testArtifactDispatchesByActionAndForwardsFalse(): void
    {
        $handler = $this->container['api']->getProcedureHandler();
        $handler->withCallback('artifactPublish', static fn ($project_id, $title, $body, $type) => compact('project_id', 'title', 'body', 'type'));
        $handler->withCallback('artifactImport', static fn ($project_id, $content, $format) => compact('project_id', 'content', 'format'));
        $handler->withCallback('artifactShare', static fn ($artifact_id, $enabled) => compact('artifact_id', 'enabled'));

        self::assertSame(
            ['project_id' => 3, 'title' => 'Page title', 'body' => '# Page', 'type' => 'markdown'],
            $this->value('artifact', ['action' => 'publish', 'project_id' => 3, 'title' => 'Page title', 'markdown' => '# Page', 'limit' => 10]),
        );
        self::assertSame(
            ['project_id' => 3, 'content' => '# Page', 'format' => 'markdown'],
            $this->value('artifact', ['action' => 'import', 'project_id' => 3, 'content' => '# Page', 'format' => 'markdown']),
        );
        self::assertSame('0', $this->value('artifact', ['action' => 'import', 'project_id' => 3, 'content' => '# Page', 'format' => '0'])['format']);
        self::assertSame(
            ['artifact_id' => 9, 'enabled' => false],
            $this->value('artifact', ['action' => 'share', 'artifact_id' => 9, 'enabled' => false]),
        );
    }

    public function testArtifactFilePathMustBeReadOnTheClient(): void
    {
        $response = $this->dispatch('tools/call', [
            'name' => 'artifact',
            'arguments' => ['action' => 'publish', 'project_id' => 3, 'file_path' => 'local-page.md'],
        ]);
        self::assertTrue($response['result']['isError']);
        self::assertStringContainsString('inline', $response['result']['content'][0]['text']);
    }

    public function testArtifactRejectsRemoveAction(): void
    {
        $response = $this->dispatch('tools/call', [
            'name' => 'artifact',
            'arguments' => ['action' => 'remove', 'artifact_id' => 9],
        ]);
        self::assertArrayHasKey('error', $response);
        self::assertSame(-32602, $response['error']['code']);
        self::assertStringContainsString('action', $response['error']['message']);
    }

    private function project(): int
    {
        $id = $this->container['projectModel']->create(['name' => 'Hot tools fixture']);
        $this->container['projectUserRoleModel']->addUser($id, $this->userId, Role::PROJECT_MANAGER);
        return (int) $id;
    }

    private function tools(string $profile = 'core'): array
    {
        $tools = $this->dispatch('tools/list', profile: $profile)['result']['tools'];
        $tools = array_column($tools, null, 'name');
        ksort($tools);
        return $tools;
    }

    private function value(string $name, array $arguments): mixed
    {
        return json_decode($this->call($name, $arguments)['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
    }

    private function call(string $name, array $arguments): array
    {
        $response = $this->dispatch('tools/call', ['name' => $name, 'arguments' => (object) $arguments]);
        self::assertArrayHasKey('result', $response, json_encode($response));
        $result = $response['result'];
        self::assertFalse($result['isError'], $result['content'][0]['text']);
        return $result;
    }

    private function dispatch(string $method, array $params = [], string $profile = 'core'): array
    {
        return $this->server->dispatch([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => $method,
            'params' => $params,
        ], new CallContext($this->user, $profile));
    }
}
