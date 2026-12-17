<?php

declare(strict_types=1);

namespace McpServerTests;

use McpServerVendor\PHPAgents\Mcp\Server\ToolError;
use Kanboard\Plugin\McpServer\Mcp\ProcedureCaller;
use Kanboard\Plugin\McpServer\Ops\BodyLimit;
use Kanboard\Plugin\McpServer\Ops\Limits;

require_once __DIR__ . '/ControllerTest.php';

final class ReadOnlyScopeTest extends McpRequestTestCase
{
    public function testWrongKbmcpTokensHitTheFailedAuthLimit(): void
    {
        self::assertTrue($this->container['configModel']->save([Limits::FAILED_IP_USER => '3']));
        $this->container['memoryCache']->flush();
        $authorization = $this->mcpTokenAuthorization('route-member', 'read');
        $last = $authorization[-1];
        $wrong = substr($authorization, 0, -1) . ($last === '0' ? '1' : '0');
        $server = ['REMOTE_ADDR' => '192.0.2.4'];

        for ($i = 0; $i < 3; ++$i) {
            [$status] = $this->request('/mcp', $wrong, server: $server);
            self::assertSame(401, $status);
        }
        [$status, $headers] = $this->request('/mcp', $authorization, server: $server);
        self::assertSame(429, $status);
        self::assertGreaterThan(0, (int) ($headers['retry-after'] ?? 0));
    }

    public function testMcpTokenRequestStillCapsTheBodyAt8MiB(): void
    {
        $authorization = $this->mcpTokenAuthorization('route-member', 'read');
        [$status] = $this->request('/mcp', $authorization, server: [
            'CONTENT_LENGTH' => (string) (BodyLimit::HARD_MAX + 1),
        ]);

        self::assertSame(413, $status);
        self::assertSame(0, $this->container['db']->table('mcpserver_limit_windows')->count());
        self::assertNull($this->container['db']->table('mcpserver_tokens')->findOne()['last_used_at']);
    }

    public function testReadTokenListsOnlyReadOnlyTools(): void
    {
        $read = $this->mcpTokenAuthorization('route-admin', 'read');
        $write = $this->mcpTokenAuthorization('route-admin', 'write');
        foreach (['/mcp', '/mcp/admin'] as $path) {
            [$status, , $body] = $this->request($path, $read);
            self::assertSame(200, $status);
            $tools = json_decode($body, true, flags: JSON_THROW_ON_ERROR)['result']['tools'];
            self::assertNotEmpty($tools, $path);
            self::assertContains('get_task', array_column($tools, 'name'), $path);
            self::assertNotContains('create_task', array_column($tools, 'name'), $path);
            foreach ($tools as $tool) {
                self::assertTrue($tool['annotations']['readOnlyHint'] ?? false, $path . ' ' . $tool['name']);
            }

            [$status, , $body] = $this->request($path, $write);
            self::assertSame(200, $status);
            $tools = json_decode($body, true, flags: JSON_THROW_ON_ERROR)['result']['tools'];
            self::assertContains('create_task', array_column($tools, 'name'), $path);
        }
    }

    public function testReadTokenCannotCallAWriteTool(): void
    {
        $projectName = 'Scope fixture';
        $ownerId = (int) $this->container['userModel']->getByUsername('route-admin')['id'];
        $projectId = (int) $this->container['projectModel']->create(['name' => $projectName], $ownerId, true);
        self::assertGreaterThan(0, $projectId);
        [$status, , $body] = $this->request(
            '/mcp',
            $this->mcpTokenAuthorization('route-admin', 'read'),
            'tools/call',
            ['name' => 'create_task', 'arguments' => ['project_name' => $projectName, 'title' => 'Write scope required']],
        );
        self::assertSame(200, $status);
        $result = json_decode($body, true, flags: JSON_THROW_ON_ERROR)['result'];
        self::assertSame('unknown tool', $result['content'][0]['text']);
        self::assertTrue($result['isError']);
        self::assertSame(0, $this->container['db']->table('tasks')->eq('project_id', $projectId)->count());
    }

    public function testReadScopeRefusesWriteProceduresInTheCaller(): void
    {
        $user = $this->container['userModel']->getByUsername('route-admin');
        $this->container['userSession']->initialize($user);
        $projectId = (int) $this->container['projectModel']->create(['name' => 'Scope fixture'], (int) $user['id'], true);
        self::assertGreaterThan(0, $projectId);
        $params = ['project_id' => $projectId, 'title' => 'Write scope required'];
        $caller = new ProcedureCaller($this->container);

        $this->container['mcpServerTokenScope'] = 'read';
        self::assertSame('route-admin', $caller->call('getMe', [])['username']);
        try {
            $caller->call('createTask', $params);
            self::fail('The caller accepted a write procedure under read scope.');
        } catch (ToolError $error) {
            self::assertSame('read-only token', $error->getMessage());
        }
        self::assertSame(0, $this->container['db']->table('tasks')->eq('project_id', $projectId)->count());

        $this->container['mcpServerTokenScope'] = 'write';
        self::assertSame('route-admin', $caller->call('getMe', [])['username']);
        self::assertGreaterThan(0, $caller->call('createTask', $params));
    }

    /** @dataProvider unknownScopeValues */
    #[\PHPUnit\Framework\Attributes\DataProvider('unknownScopeValues')]
    public function testUnknownScopeValuesAreTreatedAsReadOnly(string $scope): void
    {
        $user = $this->container['userModel']->getByUsername('route-admin');
        $this->container['userSession']->initialize($user);
        $projectId = (int) $this->container['projectModel']->create(['name' => 'Scope fixture'], (int) $user['id'], true);
        self::assertGreaterThan(0, $projectId);
        $this->container['mcpServerTokenScope'] = $scope;

        $this->expectException(ToolError::class);
        $this->expectExceptionMessage('read-only token');
        (new ProcedureCaller($this->container))->call('createTask', ['project_id' => $projectId, 'title' => 'Write scope required']);
    }

    public static function unknownScopeValues(): array
    {
        return [[''], ['READ'], ['admin']];
    }

    public function testTokenWithUnknownScopeListsOnlyReadOnlyTools(): void
    {
        $ownerId = (int) $this->container['userModel']->getByUsername('route-admin')['id'];
        $tokenId = 123;
        $secret = bin2hex(random_bytes(32));
        self::assertTrue($this->container['db']->table('mcpserver_tokens')->insert([
            'id' => $tokenId,
            'user_id' => $ownerId,
            'name' => 'Unexpected scope fixture',
            'token_hash' => hash('sha256', $secret),
            'scope' => 'READ',
            'created_at' => time(),
        ]));

        [$status, , $body] = $this->request('/mcp', 'Bearer route-admin:kbmcp_' . $tokenId . '_' . $secret);
        self::assertSame(200, $status);
        $tools = json_decode($body, true, flags: JSON_THROW_ON_ERROR)['result']['tools'];
        self::assertContains('get_task', array_column($tools, 'name'));
        foreach ($tools as $tool) {
            self::assertTrue($tool['annotations']['readOnlyHint'] ?? false, $tool['name']);
        }
    }

    public function testEveryProcedureNameIsClassified(): void
    {
        foreach ([
            'getAllTasks', 'searchTasks', 'hasSubtaskTimer', 'getMe',
            'getLinkById', 'getAllTaskLinks', 'getSubtaskTimeSpent', 'isActiveUser', 'isGroupMember',
            'getAllProjects', 'getMyDashboard',
            'getWipFlags', 'downloadTaskFile', 'downloadProjectFile', 'getProjectProgress', 'getXpLeaderboard',
        ] as $procedure) {
            self::assertTrue(ProcedureCaller::isReadProcedure($procedure), $procedure);
        }
        foreach ([
            'createTask', 'updateTask', 'removeSubtask', 'openTask', 'closeTask', 'moveTaskPosition',
            'setTaskTags', 'saveTaskMetadata', 'addProjectUser', 'enableUser', 'disableProject',
            'changeProjectUserRole', 'duplicateTaskToProject', 'artifactPublish', 'artifactShare', 'artifactImport',
            'artifactCommentCreate',
            // A procedure is a read only when it names a read verb: unknown verbs fail closed.
            'contextNoteAppend', 'flushCache', 'editRecord', 'writeRecord', 'artifact', 'renameTask', 'getOrCreateTag',
            'listAndPurge', '',
            // Reads are an exact list: names that only look like reads are refused.
            'getAndMutate', 'listThenErase', 'artifactGet', 'artifactList', 'contextGet', 'getme', 'GetMe', 'getMe ',
        ] as $procedure) {
            self::assertFalse(ProcedureCaller::isReadProcedure($procedure), $procedure);
        }
        foreach ([
            'Delete', 'Assign', 'Claim', 'Send', 'Reserve', 'Release', 'Apply', 'Reorder', 'Purge', 'Clear',
            'Destroy', 'Drop', 'Upload', 'Register', 'Lock', 'Unlock', 'Mark', 'Submit', 'Reply', 'Post',
            'Archive', 'Restore', 'Promote', 'Convert', 'Toggle', 'Revoke', 'Grant', 'Reset', 'Cancel',
            'Approve', 'Reject', 'Invite', 'Merge', 'Start', 'Stop',
        ] as $verb) {
            $procedure = 'artifact' . $verb;
            self::assertFalse(ProcedureCaller::isReadProcedure($procedure), $procedure);
        }
    }

    /** Every action a read token is offered reaches its procedure: none is refused as a write. */
    public function testEveryActionOfEveryListedToolWorksWithAReadToken(): void
    {
        // Kanboard resolves the swimlane's parent project before checking its permissions.
        $admin = $this->container['userModel']->getByUsername('route-admin');
        $this->container['userSession']->initialize($admin);
        self::assertSame(1, (int) $this->container['projectModel']->create(['name' => 'Read fixture'], (int) $admin['id'], true));
        foreach (['/mcp', '/mcp/admin'] as $path) {
            $header = $this->mcpTokenAuthorization('route-admin', 'read');
            [, , $body] = $this->request($path, $header);
            $tools = json_decode($body, true, flags: JSON_THROW_ON_ERROR)['result']['tools'];
            self::assertNotEmpty($tools);
            foreach ($tools as $tool) {
                $properties = $tool['inputSchema']['properties'] ?? [];
                $arguments = [];
                foreach ($properties as $name => $schema) {
                    $arguments[$name] = match (true) {
                        isset($schema['enum']) => $schema['enum'][0],
                        ($schema['type'] ?? null) === 'integer' => 1,
                        ($schema['type'] ?? null) === 'boolean' => false,
                        ($schema['type'] ?? null) === 'array' => [],
                        ($schema['type'] ?? null) === 'object' => (object) [],
                        default => '2026-01-01',
                    };
                }
                $actions = $properties['action']['enum'] ?? [null];
                foreach ($actions as $action) {
                    if ($action !== null) {
                        $arguments['action'] = $action;
                    }
                    [, , $reply] = $this->request($path, $header, 'tools/call', ['name' => $tool['name'], 'arguments' => (object) $arguments]);
                    self::assertStringNotContainsString('read-only token', $reply, $path . ' ' . $tool['name'] . ' ' . ($action ?? ''));
                }
            }
        }
    }
}
