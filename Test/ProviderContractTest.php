<?php

declare(strict_types=1);

namespace McpServerTests;

use Kanboard\Core\Log\Logger;
use Kanboard\Plugin\McpServer\Mcp\ProcedureCaller;

require_once __DIR__ . '/ControllerTest.php';

/** The provider contract added in 0.7.0: read tokens, confirmed destructive tools, schemas, errors and opt-outs. */
final class ProviderContractTest extends McpRequestTestCase
{
    private Logger $logger;
    /** @var array<string, object> */
    private array $plugins = [];
    private array $directories = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->container['logger'] = $this->logger = KanboardFixture::recordingLogger();
        $this->container['pluginLoader'] = new class($this->plugins) {
            public function __construct(private array &$plugins)
            {
            }

            public function getPlugins(): array
            {
                return $this->plugins;
            }
        };
    }

    protected function tearDown(): void
    {
        foreach ($this->directories as $directory) {
            unlink($directory . '/mcp-tools.json');
            rmdir($directory);
        }
        parent::tearDown();
    }

    /** The manifests released before 0.7.0 list exactly what McpServer 0.6.1 listed (fixture recorded from it). */
    public function testReleasedManifestsListTheSameDefinitionsAs061(): void
    {
        $fixtures = __DIR__ . '/fixtures/manifests';
        $names = [];
        foreach (['Packet', 'Agents', 'Deploy', 'Primer', 'Herbarium'] as $plugin) {
            $json = file_get_contents("$fixtures/$plugin.json");
            $manifest = json_decode($json, flags: JSON_THROW_ON_ERROR);
            $handlers = [];
            foreach ($manifest->tools as $tool) {
                $names[] = $tool->name;
                foreach ($tool->actions as $action) {
                    if (isset($action->handler)) {
                        $handlers[$action->handler] = static fn (array $args): array => $args;
                    }
                }
            }
            $this->provide($manifest, $handlers, 'Mcp' . $plugin . 'Fixture');
        }

        $listed = [];
        foreach (['/mcp', '/mcp/core', '/mcp/admin'] as $path) {
            $listed[$path] = array_intersect_key($this->tools($path, $this->adminHeader), array_flip($names));
        }
        self::assertSame([], $this->logger->messages);
        self::assertCount(count($names), $listed['/mcp'] + $listed['/mcp/admin']);
        if (getenv('RECORD_MANIFEST_FIXTURE')) {
            file_put_contents("$fixtures/listed.json", json_encode($listed, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        }
        self::assertSame(json_decode(file_get_contents("$fixtures/listed.json"), true, flags: JSON_THROW_ON_ERROR), $listed);

        // None of them opted in, so a read token still sees none of them.
        $read = $this->tools('/mcp/admin', $this->mcpTokenAuthorization('route-admin', 'read'));
        self::assertSame([], array_intersect(array_keys($read), $names));
    }

    public function testReadTokenCallsOnlyTheLocalReadsThatOptIn(): void
    {
        $seen = [];
        $this->provide($this->manifest(
            $this->tool('fixture_reports', ['annotations' => ['readOnlyHint' => true], 'readTokens' => true]),
            $this->tool('fixture_private', ['annotations' => ['readOnlyHint' => true]]),
            $this->tool('fixture_declined', ['annotations' => ['readOnlyHint' => true], 'readTokens' => false]),
            $this->tool('fixture_update'),
        ), ['run' => static function (array $args) use (&$seen): array {
            $seen[] = $args;
            return ['done' => true];
        }]);
        $read = $this->mcpTokenAuthorization('route-member', 'read');

        $provided = static fn (array $tools): array => array_values(preg_grep('/^fixture_/', array_keys($tools)));
        self::assertSame(['fixture_reports'], $provided($this->tools('/mcp', $read)));
        self::assertSame(
            ['fixture_reports', 'fixture_private', 'fixture_declined', 'fixture_update'],
            $provided($this->tools('/mcp', $this->memberHeader)),
        );
        self::assertSame(['done' => true], $this->value('fixture_reports', ['item_id' => 7], $read));
        self::assertSame([['item_id' => 7]], $seen);
        foreach (['fixture_private', 'fixture_declined', 'fixture_update'] as $name) {
            self::assertSame('unknown tool', $this->call($name, ['item_id' => 7], $read)['content'][0]['text'], $name);
        }
        self::assertCount(1, $seen);
    }

    public function testUnknownTokenScopeGetsOnlyWhatAReadTokenGets(): void
    {
        $this->provide($this->manifest(
            $this->tool('fixture_reports', ['annotations' => ['readOnlyHint' => true], 'readTokens' => true]),
            $this->tool('fixture_update'),
        ));
        $header = $this->mcpTokenAuthorization('route-member', 'read');
        $this->container['db']->table('mcpserver_tokens')->eq('scope', 'read')->update(['scope' => 'WRITE']);

        $tools = $this->tools('/mcp', $header);
        self::assertArrayHasKey('fixture_reports', $tools);
        self::assertArrayNotHasKey('fixture_update', $tools);
    }

    public static function readTokenEvasions(): array
    {
        $readOnly = ['annotations' => ['readOnlyHint' => true], 'readTokens' => true];
        $action = static fn (array $overrides): array => $overrides
            + ['name' => 'other', 'params' => ['required' => [], 'optional' => []], 'errors' => []];
        return [
            'no readOnlyHint' => [['annotations' => [], 'readTokens' => true]],
            'readOnlyHint false' => [['annotations' => ['readOnlyHint' => false], 'readTokens' => true]],
            'readOnlyHint as a string' => [['annotations' => ['readOnlyHint' => 'true'], 'readTokens' => true]],
            'readOnlyHint as an integer' => [['annotations' => ['readOnlyHint' => 1], 'readTokens' => true]],
            'a name ending in _read is not a declaration' => [['name' => 'fixture_read', 'annotations' => [], 'readTokens' => true]],
            'readTokens as a string' => [['readTokens' => 'true'] + $readOnly],
            'readTokens as an integer' => [['readTokens' => 1] + $readOnly],
            'readTokens null' => [['readTokens' => null] + $readOnly],
            'readTokens as an object' => [['readTokens' => (object) []] + $readOnly],
            'a procedure action' => [['actions' => [$action(['procedure' => 'getMe'])]] + $readOnly],
            'a local action mixed with a procedure' => [
                ['actions' => [$action(['name' => 'run', 'handler' => 'run']), $action(['procedure' => 'createTask'])]] + $readOnly,
            ],
            'an action naming both' => [['actions' => [$action(['handler' => 'run', 'procedure' => 'createTask'])]] + $readOnly],
            'a destructive action name' => [['actions' => [$action(['name' => 'purge', 'handler' => 'run'])]] + $readOnly],
            'also destructive' => [['annotations' => ['readOnlyHint' => true, 'destructiveHint' => true], 'confirm' => 'item_id', 'readTokens' => true]],
            'also destructive without a confirm' => [['annotations' => ['readOnlyHint' => true, 'destructiveHint' => true], 'readTokens' => true]],
        ];
    }

    /** @dataProvider readTokenEvasions */
    #[\PHPUnit\Framework\Attributes\DataProvider('readTokenEvasions')]
    public function testReadTokensOnAnUnsafeToolRefusesTheWholeManifest(array $overrides): void
    {
        $this->provide($this->manifest($this->tool('fixture_safe'), $this->tool('fixture_bad', $overrides)));

        self::assertRefused($this->tools('/mcp', $this->memberHeader));
        self::assertRefused($this->tools('/mcp', $this->mcpTokenAuthorization('route-member', 'read')));
        self::assertStringContainsString('refused provider McpContractFixture', implode("\n", $this->logger->messages));
    }

    public function testReadHandlerStillMeetsTheReadProcedureList(): void
    {
        $container = $this->container;
        $admin = $container['userModel']->getByUsername('route-admin');
        $project = (int) $container['projectModel']->create(['name' => 'Scope fixture'], (int) $admin['id'], true);
        $this->provide($this->manifest($this->tool('fixture_reports', ['annotations' => ['readOnlyHint' => true], 'readTokens' => true])), [
            'run' => static function (array $args) use ($container, $project): mixed {
                $caller = new ProcedureCaller($container);
                return $args['item_id'] === 1 ? $caller->call('getMe', [])['username']
                    : $caller->call('createTask', ['project_id' => $project, 'title' => 'Write scope required']);
            },
        ]);
        $read = $this->mcpTokenAuthorization('route-admin', 'read');

        self::assertSame('route-admin', $this->value('fixture_reports', ['item_id' => 1], $read));
        $refused = $this->call('fixture_reports', ['item_id' => 2], $read);
        self::assertTrue($refused['isError']);
        self::assertSame('read-only token', $refused['content'][0]['text']);
        self::assertSame(0, $container['db']->table('tasks')->count());
        self::assertGreaterThan(0, $this->value('fixture_reports', ['item_id' => 2], $this->adminHeader));
    }

    private static function assertRefused(array $tools): void
    {
        self::assertArrayHasKey('get_task', $tools);
        self::assertSame([], preg_grep('/^fixture_/', array_keys($tools)));
    }

    /** A one-action tool named $name whose action `run` requires `item_id`. */
    private function tool(string $name, array $overrides = []): array
    {
        return $overrides + [
            'name' => $name,
            'description' => 'Fixture tool. Second sentence.',
            'annotations' => (object) [],
            'argumentSchemas' => ['item_id' => ['type' => 'integer']],
            'actions' => [['name' => 'run', 'handler' => 'run', 'params' => ['required' => ['item_id'], 'optional' => []], 'errors' => []]],
        ];
    }

    private function manifest(array ...$tools): object
    {
        // Empty PHP arrays encode as lists, but annotations and errors are objects.
        $tools = array_map(static fn (array $tool): array => ['annotations' => (object) $tool['annotations']] + $tool, $tools);
        return json_decode(json_encode(
            ['plugin' => 'Fixture', 'version' => '1.0.0', 'errors' => (object) [], 'tools' => $tools], JSON_THROW_ON_ERROR,
        ), flags: JSON_THROW_ON_ERROR);
    }

    private function provide(object $manifest, ?array $handlers = null, string $plugin = 'McpContractFixture', ?object $instance = null): void
    {
        $directory = PLUGINS_DIR . '/' . $plugin;
        if (!is_dir($directory)) {
            mkdir($directory);
            $this->directories[] = $directory;
        }
        file_put_contents($directory . '/mcp-tools.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        $this->plugins[$plugin] = $instance ?? new class($handlers ?? ['run' => static fn (array $args): array => $args]) {
            public function __construct(private array $handlers)
            {
            }

            public function getMcpHandlers(): array
            {
                return $this->handlers;
            }
        };
    }

    private function rpc(string $method, array $params, string $header, string $path = '/mcp'): array
    {
        [$status, , $body] = $this->request($path, $header, $method, $params);
        self::assertSame(200, $status);
        return json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    }

    private function tools(string $path, string $header): array
    {
        return array_column($this->rpc('tools/list', [], $header, $path)['result']['tools'], null, 'name');
    }

    private function call(string $name, array $arguments, ?string $header = null): array
    {
        $reply = $this->rpc('tools/call', ['name' => $name, 'arguments' => $arguments + ['action' => 'run']], $header ?? $this->memberHeader);
        self::assertArrayHasKey('result', $reply, json_encode($reply['error'] ?? null));
        return $reply['result'];
    }

    private function value(string $name, array $arguments, ?string $header = null): mixed
    {
        $result = $this->call($name, $arguments, $header);
        self::assertFalse($result['isError'], $result['content'][0]['text']);
        return json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
    }
}
