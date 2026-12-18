<?php

declare(strict_types=1);

namespace McpServerTests;

use JsonRPC\Exception\ResponseException;
use Kanboard\Core\Log\Logger;
use Kanboard\Core\Plugin\Base;
use Kanboard\Core\Plugin\Loader;

require_once __DIR__ . '/ControllerTest.php';

final class ProvidersTest extends McpRequestTestCase
{
    private string $pluginDir;
    private Logger $logger;

    protected function setUp(): void
    {
        parent::setUp();
        if ((new \ReflectionMethod(Logger::class, 'log'))->hasReturnType()) {
            $this->logger = new class extends Logger {
                public array $messages = [];

                public function log($level, \Stringable|string $message, array $context = []): void
                {
                    $this->messages[] = $message;
                }
            };
        } else {
            $this->logger = new class extends Logger {
                public array $messages = [];

                public function log($level, $message, array $context = [])
                {
                    $this->messages[] = $message;
                }
            };
        }
        $this->container['logger'] = $this->logger;
        $this->container['pluginLoader'] = new class($this->container) extends Loader {
            public function loadPlugin($pluginName)
            {
                return new class($this->container) extends Base {
                    public bool $enabled = true;

                    public function isMcpProviderEnabled(): bool
                    {
                        return $this->enabled;
                    }

                    public function getMcpHandlers(): array
                    {
                        return ['preview' => static fn (array $args): array => [
                            'project' => $args['project_id'], 'password' => 'private',
                        ]];
                    }

                    public function initialize()
                    {
                        $handler = $this->api->getProcedureHandler();
                        $handler->withCallback('contextGet', static function (int $task_id = 0, int $budget = 100): array {
                            if ($budget === 0) {
                                throw new ResponseException('internal failure', -32099, null, ['debug' => 'private']);
                            }
                            if ($budget < 100) {
                                throw new ResponseException('context_overflow', -32001, null, ['needed' => 100, 'budget' => $budget]);
                            }
                            return ['task_id' => $task_id, 'api_access_token' => 'fixture-secret'];
                        });
                        $handler->withCallback('contextDocList', static fn (int $project_id, string $query = ''): array => [
                            'project_id' => $project_id, 'query' => $query,
                        ]);
                        $handler->withCallback('contextNoteAppend', static function (string $scope_type, int $scope_id, string $body): array {
                            if ($body === '') {
                                throw new ResponseException('context_overflow', -32001, null, ['debug' => 'private']);
                            }
                            return ['body' => $body];
                        });
                    }
                };
            }
        };

        $this->pluginDir = PLUGINS_DIR . '/McpProviderFixture';
        mkdir($this->pluginDir . '/docs', 0777, true);
    }

    protected function tearDown(): void
    {
        if (isset($this->pluginDir) && is_dir($this->pluginDir . '/docs')) {
            if (is_file($this->pluginDir . '/docs/mcp-tools.json')) {
                unlink($this->pluginDir . '/docs/mcp-tools.json');
            }
            if (is_file($this->pluginDir . '/mcp-tools.json')) {
                unlink($this->pluginDir . '/mcp-tools.json');
            }
            rmdir($this->pluginDir . '/docs');
            rmdir($this->pluginDir);
        }
        parent::tearDown();
    }

    public function testProviderCanOptOutOfDiscoveryForThisCredential(): void
    {
        file_put_contents($this->pluginDir . '/mcp-tools.json', json_encode($this->manifest(), JSON_THROW_ON_ERROR));
        $loader = $this->container['pluginLoader'];
        $loader->initializePlugin('McpProviderFixture');
        $loader->getPlugins()['McpProviderFixture']->enabled = false;
        self::assertArrayNotHasKey('context_read', $this->tools('/mcp'));
    }

    public function testPackagedProviderRegistersTypedLocalHandlersWithoutJsonRpc(): void
    {
        $manifest = $this->manifest();
        $tool = $manifest->tools[0];
        $tool->argumentSchemas = (object) ['project_id' => ['type' => 'integer', 'minimum' => 1]];
        $action = $tool->actions[1];
        unset($action->procedure);
        $action->handler = 'preview';
        file_put_contents($this->pluginDir . '/mcp-tools.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        $this->container['pluginLoader']->initializePlugin('McpProviderFixture');
        $tools = $this->tools('/mcp');
        self::assertArrayHasKey('context_read', $tools);
        self::assertSame('integer', $tools['context_read']['inputSchema']['properties']['project_id']['type']);
        self::assertSame(['project' => 7], $this->callResult('context_read', ['action' => 'list', 'project_id' => 7]));
        [, , $body] = $this->request('/mcp', $this->memberHeader, 'tools/call', [
            'name' => 'context_read', 'arguments' => ['action' => 'list', 'project_id' => '7'],
        ]);
        self::assertSame(-32602, json_decode($body, true, flags: JSON_THROW_ON_ERROR)['error']['code']);
        $action->handler = 'initialize';
        file_put_contents($this->pluginDir . '/mcp-tools.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        self::assertArrayNotHasKey('context_read', $this->tools('/mcp'));
    }

    public function testLoadedPluginRegistersGroupedToolsWithTheirProfiles(): void
    {
        $this->install();
        $full = $this->tools('/mcp');
        self::assertCount(41, $full);
        self::assertSame(['get', 'list'], $full['context_read']['inputSchema']['properties']['action']['enum']);
        self::assertTrue($full['context_read']['annotations']['readOnlyHint']);
        self::assertTrue($full['context_read']['annotations']['idempotentHint']);
        self::assertFalse($full['context_write']['annotations']['destructiveHint']);
        self::assertArrayNotHasKey('context_read', $this->tools('/mcp/admin'));
        self::assertArrayHasKey('context_write', $this->tools('/mcp/admin'));
        self::assertCount(20, $this->tools('/mcp/core'));

        $listed = $this->callResult('context_read', ['action' => 'list', 'project_id' => 7, 'query' => 'runbook', 'task_id' => 9]);
        self::assertSame(['project_id' => 7, 'query' => 'runbook'], $listed);
        self::assertSame(-32602, $this->call('context_read', ['action' => 'list'])['structuredContent']['code']);
        self::assertSame(['task_id' => 7], $this->callResult('context_read', ['action' => 'get', 'task_id' => 7]));
        self::assertSame(['body' => 'note'], $this->callResult('context_write', [
            'action' => 'note_append', 'scope_type' => 'task', 'scope_id' => 7, 'body' => 'note',
        ]));
        $overflow = $this->call('context_read', ['action' => 'get', 'budget' => 50]);
        self::assertTrue($overflow['isError']);
        self::assertSame([
            'code' => -32001, 'message' => 'context_overflow', 'data' => ['needed' => 100, 'budget' => 50],
        ], $overflow['structuredContent']);
    }

    public function testUnloadedPluginLeavesFrozenCountsUnchanged(): void
    {
        $this->writeManifest($this->manifest());
        foreach (['/mcp' => 39, '/mcp/core' => 20, '/mcp/admin' => 41] as $path => $count) {
            $tools = $this->tools($path);
            self::assertCount($count, $tools);
            self::assertArrayNotHasKey('context_read', $tools);
            self::assertArrayNotHasKey('context_write', $tools);
        }
    }

    public function testDestructiveDeclarationRefusesTheWholeProviderAndLogsWhy(): void
    {
        $manifest = $this->manifest();
        $manifest->tools[1]->annotations->destructiveHint = true;
        $this->install($manifest);

        self::assertCount(39, $this->tools('/mcp'));
        self::assertStringContainsString('destructive', implode('\n', $this->logger->messages));
    }

    public static function destructiveActionNames(): array
    {
        return [
            ['delete_note'],
            ['note_remove'],
            ['purgeNotes'],
            ['noteClearAll'],
            ['destroy'],
            ['DROP_notes'],
        ];
    }

    /** @dataProvider destructiveActionNames */
    #[\PHPUnit\Framework\Attributes\DataProvider('destructiveActionNames')]
    public function testDestructiveActionNameRefusesTheWholeProvider(string $name): void
    {
        $manifest = $this->manifest();
        $manifest->tools[1]->actions[0]->name = $name;
        $this->install($manifest);

        self::assertCount(39, $this->tools('/mcp'));
        self::assertStringContainsString('destructive', implode('\n', $this->logger->messages));
    }

    public function testCollisionWithAnAdminToolRefusesTheProviderOnTheFullRoute(): void
    {
        $manifest = $this->manifest();
        $manifest->tools[1]->name = 'user_write';
        $this->install($manifest);

        self::assertCount(39, $this->tools('/mcp'));
        self::assertArrayNotHasKey('user_write', $this->tools('/mcp'));
        $adminTools = $this->tools('/mcp/admin');
        self::assertCount(41, $adminTools);
        self::assertContains('group_create', $adminTools['user_write']['inputSchema']['properties']['action']['enum']);
        self::assertStringContainsString('already registered', implode('\n', $this->logger->messages));
    }

    public function testMalformedManifestRefusesTheWholeProvider(): void
    {
        $manifest = $this->manifest();
        $manifest->tools[1]->actions[0]->params->required = (object) ['scope_id' => true];
        $this->install($manifest);

        self::assertCount(39, $this->tools('/mcp'));
        self::assertStringContainsString('parameters', implode('\n', $this->logger->messages));
    }

    public static function reservedChatNames(): array
    {
        return [['chat_read'], ['chat_write'], ['send_message'], ['read_inbox']];
    }

    /** @dataProvider reservedChatNames */
    #[\PHPUnit\Framework\Attributes\DataProvider('reservedChatNames')]
    public function testReservedChatNameRefusesTheWholeProvider(string $name): void
    {
        $manifest = $this->manifest();
        $manifest->tools[1]->name = $name;
        $this->install($manifest);

        $tools = $this->tools('/mcp');
        self::assertArrayNotHasKey('context_read', $tools);
        self::assertArrayNotHasKey($name, $tools);
        self::assertStringContainsString($name, implode('\n', $this->logger->messages));
    }

    public static function undeclaredErrors(): array
    {
        return [
            'unknown code' => ['context_read', ['action' => 'get', 'budget' => 0]],
            'code declared by a different action' => ['context_write', [
                'action' => 'note_append', 'scope_type' => 'task', 'scope_id' => 7, 'body' => '',
            ]],
        ];
    }

    /** @dataProvider undeclaredErrors */
    #[\PHPUnit\Framework\Attributes\DataProvider('undeclaredErrors')]
    public function testUndeclaredErrorsReturnOnlyGenericText(string $tool, array $arguments): void
    {
        $this->install();
        $genericError = ['content' => [['type' => 'text', 'text' => 'tool failed']], 'isError' => true];

        self::assertSame($genericError, $this->call($tool, $arguments));
    }

    private function manifest(): object
    {
        return json_decode(file_get_contents(__DIR__ . '/fixtures/provider-plugin/docs/mcp-tools.json'), flags: JSON_THROW_ON_ERROR);
    }

    private function install(?object $manifest = null): void
    {
        $this->writeManifest($manifest ?? $this->manifest());
        $this->container['pluginLoader']->initializePlugin('McpProviderFixture');
        self::assertArrayHasKey('McpProviderFixture', $this->container['pluginLoader']->getPlugins());
    }

    private function writeManifest(object $manifest): void
    {
        file_put_contents($this->pluginDir . '/docs/mcp-tools.json', json_encode($manifest, JSON_THROW_ON_ERROR));
    }

    public function testReadTokensGetNoProviderTools(): void
    {
        $this->install();
        [$status, , $body] = $this->request('/mcp', $this->mcpTokenAuthorization('route-member', 'read'));
        self::assertSame(200, $status);
        $names = array_column(json_decode($body, true, flags: JSON_THROW_ON_ERROR)['result']['tools'], 'name');
        self::assertNotContains('context_read', $names);
        self::assertContains('task_read', $names);
        [, , $body] = $this->request('/mcp', $this->mcpTokenAuthorization('route-member', 'write'));
        self::assertContains('context_read', array_column(json_decode($body, true, flags: JSON_THROW_ON_ERROR)['result']['tools'], 'name'));
    }

    private function tools(string $path): array
    {
        [$status, , $body] = $this->request($path, $path === '/mcp/admin' ? $this->adminHeader : $this->memberHeader);
        self::assertSame(200, $status);
        return array_column(json_decode($body, true, flags: JSON_THROW_ON_ERROR)['result']['tools'], null, 'name');
    }

    private function call(string $name, array $arguments): array
    {
        [$status, , $body] = $this->request('/mcp', $this->memberHeader, 'tools/call', ['name' => $name, 'arguments' => $arguments]);
        self::assertSame(200, $status);
        return json_decode($body, true, flags: JSON_THROW_ON_ERROR)['result'];
    }

    private function callResult(string $name, array $arguments): array
    {
        $result = $this->call($name, $arguments);
        self::assertFalse($result['isError'], $result['content'][0]['text']);
        return json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
    }
}
