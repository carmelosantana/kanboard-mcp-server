<?php

declare(strict_types=1);

namespace McpServerTests;

require_once __DIR__ . '/ControllerTest.php';

final class SurfaceTest extends McpRequestTestCase
{
    private const COMPOSITES = ['seed_plan', 'promote', 'create_board', 'wip', 'whoami'];
    private const ROUTES = [
        '/mcp' => [36, 41],
        '/mcp/core' => [19, 20],
        '/mcp/admin' => [38, 43],
    ];

    public function testRoutesExposeCurrentToolsInTheirProfiles(): void
    {
        foreach (self::ROUTES as $path => [$count]) {
            $tools = $this->tools($path);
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
            self::assertCount($count, $tools, $path);
            $expected = $path === '/mcp/core' ? ['whoami'] : self::COMPOSITES;
            self::assertEqualsCanonicalizing($expected, array_intersect(array_keys($tools), self::COMPOSITES));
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

    private function tools(string $path): array
    {
        $authorization = $path === '/mcp/admin' ? $this->adminHeader : $this->memberHeader;
        [$status, , $body] = $this->request($path, $authorization);
        self::assertSame(200, $status, $path);
        return array_column(json_decode($body, true, flags: JSON_THROW_ON_ERROR)['result']['tools'], null, 'name');
    }
}
