<?php

declare(strict_types=1);

namespace McpServerTests;

use CarmeloSantana\PHPAgents\Mcp\Server\Tool;
use CarmeloSantana\PHPAgents\Mcp\Server\ToolRegistry;

require_once __DIR__ . '/ControllerTest.php';

final class SurfaceTest extends McpRequestTestCase
{
    private const COMPOSITES = ['seed_plan', 'promote', 'create_board', 'wip', 'whoami'];
    private const ROUTES = [
        '/mcp' => [36, 41],
        '/mcp/core' => [18, 19],
        '/mcp/admin' => [38, 43],
    ];

    public function testRoutesExposeCurrentToolsInTheirProfiles(): void
    {
        foreach (self::ROUTES as $path => [$count]) {
            $tools = $this->tools($path);
            self::assertCount($count, array_diff_key($tools, array_flip(self::COMPOSITES)), $path);
            self::assertArrayHasKey('get_task', $tools);
            self::assertSame($path !== '/mcp/core', isset($tools['project_read'], $tools['delete']));
            self::assertSame($path === '/mcp/admin', isset($tools['user_read'], $tools['user_write']));
            if (isset($tools['delete'])) {
                $kinds = $tools['delete']['inputSchema']['properties']['kind']['enum'];
                self::assertSame($path === '/mcp/admin', in_array('group', $kinds, true));
            }
        }
    }

    public function testProfilesHaveThePlannedCountsWithCompositeRegistrations(): void
    {
        $register = $this->container['mcpServerRegisterTools'];
        $this->container['mcpServerRegisterTools'] = $this->container->protect(
            static function (ToolRegistry $registry, string $profile) use ($register): void {
                $register($registry, $profile);
                foreach (self::COMPOSITES as $name) {
                    if ($registry->find($name) === null) {
                        $registry->add(new Tool(
                            $name,
                            'Composite test fixture',
                            ['type' => 'object'],
                            static fn () => [],
                            profiles: $name === 'whoami' ? ['full', 'core', 'admin'] : ['full', 'admin'],
                        ));
                    }
                }
            },
        );

        foreach (self::ROUTES as $path => [, $count]) {
            $tools = $this->tools($path);
            self::assertCount($count, $tools, $path);
            self::assertArrayHasKey('whoami', $tools);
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
