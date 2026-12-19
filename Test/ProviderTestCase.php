<?php

declare(strict_types=1);

namespace McpServerTests;

use Closure;
use Kanboard\Core\Log\Logger;

require_once __DIR__ . '/ControllerTest.php';

/** Serves manifests from stand-in plugins and calls their tools over the MCP routes. */
abstract class ProviderTestCase extends McpRequestTestCase
{
    protected Logger $logger;
    /** @var array<string, object> */
    protected array $plugins = [];
    protected array $directories = [];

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

    protected function gated(Closure $enabled): object
    {
        return new class($enabled) {
            public function __construct(private Closure $enabled)
            {
            }

            public function getMcpHandlers(): array
            {
                return ['run' => static fn (array $args): array => $args];
            }

            public function isMcpToolEnabled(string $tool): mixed
            {
                return ($this->enabled)($tool);
            }
        };
    }

    protected static function assertRefused(array $tools): void
    {
        self::assertArrayHasKey('get_task', $tools);
        self::assertSame([], preg_grep('/^fixture_/', array_keys($tools)));
    }

    /** A one-action tool named $name whose action `run` requires `item_id`. */
    protected function tool(string $name, array $overrides = []): array
    {
        return $overrides + [
            'name' => $name,
            'description' => 'Fixture tool. Second sentence.',
            'annotations' => (object) [],
            'argumentSchemas' => ['item_id' => ['type' => 'integer']],
            'actions' => [['name' => 'run', 'handler' => 'run', 'params' => ['required' => ['item_id'], 'optional' => []], 'errors' => []]],
        ];
    }

    protected function manifest(array ...$tools): object
    {
        // Empty PHP arrays encode as lists, but annotations and errors are objects.
        $tools = array_map(static fn (array $tool): array => ['annotations' => (object) $tool['annotations']] + $tool, $tools);
        return json_decode(json_encode(
            ['plugin' => 'Fixture', 'version' => '1.0.0', 'errors' => (object) [], 'tools' => $tools], JSON_THROW_ON_ERROR,
        ), flags: JSON_THROW_ON_ERROR);
    }

    protected function provide(object $manifest, ?array $handlers = null, string $plugin = 'McpContractFixture', ?object $instance = null): void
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

    protected function rpc(string $method, array $params, string $header, string $path = '/mcp'): array
    {
        [$status, , $body] = $this->request($path, $header, $method, $params);
        self::assertSame(200, $status);
        return json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    }

    protected function tools(string $path, string $header): array
    {
        return array_column($this->rpc('tools/list', [], $header, $path)['result']['tools'], null, 'name');
    }

    protected function call(string $name, array $arguments, ?string $header = null): array
    {
        $reply = $this->rpc('tools/call', ['name' => $name, 'arguments' => $arguments + ['action' => 'run']], $header ?? $this->memberHeader);
        self::assertArrayHasKey('result', $reply, json_encode($reply['error'] ?? null));
        return $reply['result'];
    }

    /** The error code of a refused call, as a JSON-RPC error or a tool error; null when it succeeded. */
    protected function errorCode(string $name, array $arguments): ?int
    {
        $reply = $this->rpc('tools/call', ['name' => $name, 'arguments' => $arguments], $this->memberHeader);
        return $reply['error']['code'] ?? $reply['result']['structuredContent']['code'] ?? null;
    }

    protected function value(string $name, array $arguments, ?string $header = null): mixed
    {
        $result = $this->call($name, $arguments, $header);
        self::assertFalse($result['isError'], $result['content'][0]['text']);
        return json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
    }
}
