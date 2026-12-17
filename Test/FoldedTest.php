<?php

declare(strict_types=1);

namespace McpServerTests;

use McpServerVendor\PHPAgents\Mcp\Server\CallContext;
use McpServerVendor\PHPAgents\Mcp\Server\Server;
use McpServerVendor\PHPAgents\Mcp\Server\ToolRegistry;
use Kanboard\Plugin\McpServer\Mcp\KanboardAuthenticator;
use Kanboard\Plugin\McpServer\Mcp\ProcedureCaller;
use Kanboard\Plugin\McpServer\Tools\Folded;
use Kanboard\Plugin\McpServer\Tools\FoldSpec;
use PHPUnit\Framework\TestCase;
use Pimple\Container;

require_once __DIR__ . '/KanboardFixture.php';
require_once __DIR__ . '/../vendor-mcp-server/autoload.php';

final class FoldedTest extends TestCase
{
    private Server $server;
    private CallContext $context;
    private Container $container;

    protected function setUp(): void
    {
        $container = $this->container = KanboardFixture::container();
        $token = bin2hex(random_bytes(16));
        $id = KanboardFixture::agent($container, 'fold-agent', $token);
        $token = KanboardFixture::mcpToken($container, $id);
        $user = (new KanboardAuthenticator($container))->authenticate('fold-agent', $token);
        self::assertNotNull($user);
        $this->context = new CallContext($user, 'full');

        $container['api']->getProcedureHandler()->withCallback(
            'foldFixtureUpdate',
            static fn (int $id, ?string $title = null): array => ['id' => $id, 'title' => $title],
        );

        $registry = new ToolRegistry();
        Folded::register($registry, new ProcedureCaller($container), new FoldSpec(
            'fixture_write',
            'Grouped fixture writes',
            [
                'update' => ['foldFixtureUpdate', ['task_id'], ['title'], ['task_id' => 'id']],
                'annotate' => [
                    static fn (array $params, CallContext $context): array => [
                        'params' => $params,
                        'caller' => $context->user['username'],
                        'user' => [
                            'username' => $context->user['username'],
                            'token' => 'fixture-token',
                            'api_access_token' => 'fixture-api-access-token',
                        ],
                    ],
                    ['task_id', 'note'],
                    [],
                    [],
                ],
            ],
            [
                'task_id' => ['type' => 'integer', 'description' => 'Task identifier'],
                'title' => ['type' => 'string'],
                'note' => ['type' => 'string'],
            ],
        ));
        $this->server = new Server($registry);
    }

    protected function tearDown(): void
    {
        KanboardFixture::release($this->container ?? null);
    }

    public function testSelectedActionRequiresItsOwnArguments(): void
    {
        $response = $this->call(['action' => 'annotate', 'task_id' => 42]);

        self::assertTrue($response['result']['isError']);
        $error = $response['result']['structuredContent'];
        self::assertSame(-32602, $error['code']);
        self::assertStringContainsString('annotate', $error['message']);
        self::assertStringContainsString('note', $error['message']);
    }

    public function testProcedureReceivesRenamedAndOptionalArguments(): void
    {
        $response = $this->call([
            'action' => 'update',
            'task_id' => 42,
            'title' => '',
            'note' => 'For annotate only',
        ]);

        self::assertFalse($response['result']['isError']);
        self::assertSame(
            ['id' => 42, 'title' => ''],
            json_decode($response['result']['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR),
        );
    }

    public function testHandlerReceivesSelectedArgumentsAndContext(): void
    {
        $response = $this->call(['action' => 'annotate', 'task_id' => 42, 'note' => 'Check', 'title' => 'Unused']);

        self::assertFalse($response['result']['isError']);
        $result = json_decode($response['result']['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['task_id' => 42, 'note' => 'Check'], $result['params']);
        self::assertSame('fold-agent', $result['caller']);
    }

    public function testWriteActionScrubsUserCredentials(): void
    {
        $response = $this->call(['action' => 'annotate', 'task_id' => 42, 'note' => 'Check']);

        self::assertFalse($response['result']['isError']);
        $result = json_decode($response['result']['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['username' => 'fold-agent'], $result['user']);
    }

    public function testUnknownActionIsRejected(): void
    {
        $response = $this->call(['action' => 'unknown', 'task_id' => 42]);

        self::assertSame(-32602, $response['error']['code']);
        self::assertStringContainsString('action', $response['error']['message']);
    }

    public function testListedSchemaDescribesActionSpecificArguments(): void
    {
        $response = $this->dispatch('tools/list');
        $schema = $response['result']['tools'][0]['inputSchema'];

        self::assertSame('object', $schema['type']);
        self::assertSame(['action'], $schema['required']);
        self::assertSame('string', $schema['properties']['action']['type']);
        self::assertSame(['update', 'annotate'], $schema['properties']['action']['enum']);
        self::assertSame('integer', $schema['properties']['task_id']['type']);
        $taskDescription = $schema['properties']['task_id']['description'];
        self::assertStringContainsString('Task identifier', $taskDescription);
        self::assertStringContainsString('update', $taskDescription);
        self::assertStringContainsString('annotate', $taskDescription);
        self::assertStringContainsString('update', $schema['properties']['title']['description']);
        self::assertStringNotContainsString('annotate', $schema['properties']['title']['description']);
        self::assertStringContainsString('annotate', $schema['properties']['note']['description']);
        self::assertStringNotContainsString('update', $schema['properties']['note']['description']);
    }

    private function call(array $arguments): array
    {
        return $this->dispatch('tools/call', ['name' => 'fixture_write', 'arguments' => $arguments]);
    }

    private function dispatch(string $method, array $params = []): array
    {
        return $this->server->dispatch([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => $method,
            'params' => $params,
        ], $this->context);
    }
}
