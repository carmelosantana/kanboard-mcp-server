<?php

declare(strict_types=1);

namespace McpServerTests;

use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Plugin\AgentChat\Plugin as AgentChatPlugin;
use Kanboard\Plugin\McpServer\Tools\Chat;

require_once __DIR__ . '/ControllerTest.php';

final class SurfaceTest extends McpRequestTestCase
{
    private const COMPOSITES = ['promote', 'wip', 'whoami'];
    // Counts before and after registering built-in workflows, with AgentChat loaded.
    private const ROUTES = [
        '/mcp' => [40, 43],
        '/mcp/core' => [21, 22],
        '/mcp/admin' => [42, 45],
    ];
    private const CHAT_TOOLS = ['send_message', 'read_inbox', 'chat_read', 'chat_write'];
    private const HOT_CHAT_TOOLS = ['send_message', 'read_inbox'];

    private bool $chat = false;

    protected function setUp(): void
    {
        parent::setUp();
        // The chat tools come with a loaded AgentChat. In a run without it, the counts drop by those tools.
        if (class_exists(AgentChatPlugin::class)) {
            (new SchemaHandler($this->container))->loadSchema('AgentChat');
        }
        // The same check production makes: an older AgentChat (no parent slots or leases) serves no chat tools.
        $this->chat = Chat::available($this->container);
    }

    public function testRoutesExposeCurrentToolsInTheirProfiles(): void
    {
        foreach (self::ROUTES as $path => [$count]) {
            $tools = $this->tools($path);
            $chat = $path === '/mcp/core' ? self::HOT_CHAT_TOOLS : self::CHAT_TOOLS;
            self::assertSame($this->chat ? $chat : [], array_values(array_intersect($chat, array_keys($tools))), $path);
            if ($path === '/mcp/core') {
                self::assertArrayNotHasKey('chat_read', $tools);
            }
            $count -= $this->chat ? 0 : count($chat);
            self::assertCount($count, array_diff_key($tools, array_flip(self::COMPOSITES)), $path);
            self::assertArrayHasKey('get_task', $tools);
            self::assertSame($path !== '/mcp/core', isset($tools['project_read']));
            self::assertSame($path === '/mcp/admin', isset($tools['user_read'], $tools['user_write']));
            self::assertArrayHasKey('delete', $tools, $path);
            $kinds = $tools['delete']['inputSchema']['properties']['kind']['enum'];
            self::assertContains('artifact', $kinds);
            self::assertSame($path === '/mcp/admin', in_array('group', $kinds, true));
            if ($path === '/mcp/core') {
                self::assertSame(['artifact'], $kinds);
            }
        }
    }

    public function testProfilesHaveThePlannedCountsWithCompositeRegistrations(): void
    {
        foreach (self::ROUTES as $path => [, $count]) {
            $tools = $this->tools($path);
            $count -= $this->chat ? 0 : count($path === '/mcp/core' ? self::HOT_CHAT_TOOLS : self::CHAT_TOOLS);
            self::assertCount($count, $tools, $path);
            $expected = $path === '/mcp/core' ? ['whoami'] : self::COMPOSITES;
            self::assertEqualsCanonicalizing($expected, array_intersect(array_keys($tools), self::COMPOSITES));
        }
    }

    public function testBoardAndPlanWorkflowsUseTheGroupedOperations(): void
    {
        $tools = $this->tools('/mcp');
        foreach (['create_board', 'seed_plan'] as $name) {
            self::assertArrayNotHasKey($name, $tools);
        }
        foreach (['project_write' => ['create', 'member_add', 'update'],
                  'board_write' => ['column_create', 'column_update', 'columns_reorder'],
                  'tag_write' => ['create'], 'metadata_write' => ['task']] as $name => $actions) {
            self::assertSame([], array_diff($actions, $tools[$name]['inputSchema']['properties']['action']['enum']));
        }
        foreach (['get_columns', 'create_task', 'create_subtask', 'get_all_subtasks'] as $name) {
            self::assertArrayHasKey($name, $tools);
        }
    }

    public function testOldToolNamesAndLegacyPathAreUnavailable(): void
    {
        foreach (array_keys(self::ROUTES) as $path) {
            [$status, , $body] = $this->request($path, $this->adminHeader, 'tools/call', ['name' => 'get_projects']);
            self::assertSame(200, $status, $path);
            $result = json_decode($body, true, flags: JSON_THROW_ON_ERROR)['result'];
            self::assertTrue($result['isError'], $path);
            self::assertSame('unknown tool', $result['content'][0]['text'], $path);
        }

        [$status] = $this->request('/mcp/legacy', $this->adminHeader);
        self::assertSame(404, $status);
    }

    public function testLegacyAndUnversionedListsKeepTheirOriginalShape(): void
    {
        foreach ([[], ['HTTP_MCP_PROTOCOL_VERSION' => '2025-11-25']] as $headers) {
            [$status, , $body] = $this->request('/mcp', $this->memberHeader, server: $headers);
            self::assertSame(200, $status);
            self::assertSame(['tools'], array_keys(json_decode($body, true, flags: JSON_THROW_ON_ERROR)['result']));
        }
    }

    private function tools(string $path): array
    {
        $authorization = $path === '/mcp/admin' ? $this->adminHeader : $this->memberHeader;
        [$status, , $body] = $this->request($path, $authorization, params: [
            '_meta' => ['io.modelcontextprotocol/protocolVersion' => '2026-07-28'],
        ]);
        self::assertSame(200, $status, $path);
        $result = json_decode($body, true, flags: JSON_THROW_ON_ERROR)['result'];
        self::assertSame('complete', $result['resultType']);
        self::assertSame('private', $result['cacheScope']);
        self::assertSame(0, $result['ttlMs']);
        return array_column($result['tools'], null, 'name');
    }
}
