<?php

declare(strict_types=1);

namespace McpServerTests;

use McpServerVendor\PHPAgents\Mcp\Server\CallContext;
use McpServerVendor\PHPAgents\Mcp\Server\Server;
use McpServerVendor\PHPAgents\Mcp\Server\ToolError;
use McpServerVendor\PHPAgents\Mcp\Server\ToolRegistry;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\McpServer\Mcp\ProcedureCaller;
use Kanboard\Plugin\McpServer\Tools\Folded;
use PHPUnit\Framework\TestCase;
use Pimple\Container;

require_once __DIR__ . '/KanboardFixture.php';
require_once __DIR__ . '/../vendor-mcp-server/autoload.php';

final class AdminToolsTest extends TestCase
{
    private Container $container;
    private ToolRegistry $registry;
    private Server $server;
    private array $admin;
    private array $member;

    protected function setUp(): void
    {
        $this->container = KanboardFixture::container();
        $this->admin = $this->user('admin-tools-admin', Role::APP_ADMIN);
        $this->member = $this->user('admin-tools-member', Role::APP_USER);

        $this->registry = new ToolRegistry();
        $caller = new ProcedureCaller($this->container);
        Folded::registerReads($this->registry, $caller, $this->container);
        Folded::registerWrites($this->registry, $caller, $this->container);
        Folded::registerAdmin($this->registry, $caller, $this->container);
        $this->server = new Server($this->registry);
    }

    protected function tearDown(): void
    {
        KanboardFixture::release($this->container ?? null);
    }

    public function testAdminToolsAreListedOnlyOnTheAdminProfile(): void
    {
        $mapping = json_decode(file_get_contents(__DIR__ . '/../Tools/go-tools.json'), true, flags: JSON_THROW_ON_ERROR);
        $adminTools = $this->tools('admin');
        foreach (['user_read', 'user_write'] as $name) {
            self::assertArrayHasKey($name, $adminTools);
            $rows = array_filter($mapping, static fn (array $row): bool => $row['tool'] === $name);
            self::assertEqualsCanonicalizing(array_column($rows, 'action'), $adminTools[$name]['inputSchema']['properties']['action']['enum']);
            self::assertFalse($adminTools[$name]['annotations']['destructiveHint']);
        }
        self::assertTrue($adminTools['user_read']['annotations']['readOnlyHint']);

        foreach (['full', 'core'] as $profile) {
            $tools = $this->tools($profile);
            self::assertArrayNotHasKey('user_read', $tools);
            self::assertArrayNotHasKey('user_write', $tools);
        }
    }

    public function testNonAdminCallsByNameGetUnknownToolOnFullProfile(): void
    {
        $user_id = $this->member['id'];
        foreach (['user_read' => 'get', 'user_write' => 'disable'] as $name => $action) {
            $result = $this->call($name, compact('action', 'user_id'), 'full', $this->member);
            self::assertTrue($result['isError']);
            self::assertSame('unknown tool', $result['content'][0]['text']);
        }
        self::assertTrue((bool) $this->container['userModel']->getById($user_id)['is_active']);
    }

    public function testUserReadGetScrubsTheStoredPersonalToken(): void
    {
        $user_id = $this->member['id'];
        $token = bin2hex(random_bytes(32));
        self::assertTrue($this->container['db']->table('users')->eq('id', $user_id)->update(['api_access_token' => $token]));
        self::assertTrue($this->container['userModel']->getById($user_id)['api_access_token'] === $token);

        $result = $this->call('user_read', ['action' => 'get', 'user_id' => $user_id]);
        self::assertFalse($result['isError'], $result['content'][0]['text']);
        $row = json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($user_id, (int) $row['id']);
        self::assertSame($this->member['username'], $row['username']);
        self::assertArrayNotHasKey('api_access_token', $row);
        self::assertFalse(str_contains($result['content'][0]['text'], $token));
    }

    public function testAdminProfileAloneDoesNotGrantAdminAccess(): void
    {
        $user_id = $this->member['id'];
        foreach (['user_read' => 'get', 'user_write' => 'disable'] as $name => $action) {
            $result = $this->call($name, compact('action', 'user_id'), 'admin', $this->member);
            self::assertTrue($result['isError']);
            self::assertSame('Access denied', $result['content'][0]['text']);
        }
        self::assertTrue((bool) $this->container['userModel']->getById($user_id)['is_active']);
    }

    public function testAgentActionsDispatchToRegisteredRosterProcedures(): void
    {
        $owner_user_id = $this->member['id'];
        $oneTimeToken = bin2hex(random_bytes(32));
        $handler = $this->container['api']->getProcedureHandler();
        $handler->withCallback('getAgents', static fn ($owner_user_id = 0) => ['ok' => true, 'agents' => [compact('owner_user_id')]]);
        $handler->withCallback('createAgent', static function ($owner_user_id, $kind, $label = '') use ($oneTimeToken) {
            self::assertGreaterThan(0, $owner_user_id);
            self::assertSame([' Codex ', 'Fixture agent'], [$kind, $label]);
            return [
                'ok' => true, 'agent_user_id' => 42, 'username' => 'fixture.codex', 'token' => $oneTimeToken,
                'api_access_token' => $oneTimeToken,
            ];
        });
        $handler->withCallback('disableAgent', static fn ($agent_user_id) => [
            'ok' => false, 'reason' => 'not_agent',
        ]);

        $roster = $this->value('user_read', ['action' => 'agents', 'owner_user_id' => $owner_user_id]);
        self::assertSame([compact('owner_user_id')], $roster['agents']);
        $result = $this->call('user_write', [
            'action' => 'agent_create', 'owner_user_id' => $owner_user_id, 'kind' => ' Codex ', 'label' => 'Fixture agent',
        ]);
        $content = $result['content'][0]['text'];
        self::assertFalse(str_contains($content, $oneTimeToken), 'The issued token was exposed in the response');
        self::assertFalse($result['isError'], $content);
        $agent = json_decode($content, true, flags: JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('token', $agent);
        self::assertArrayNotHasKey('api_access_token', $agent);
        self::assertTrue($agent['ok']);
        self::assertSame(42, $agent['agent_user_id']);
        self::assertSame('fixture.codex', $agent['username']);
        self::assertSame($owner_user_id, $agent['owner_user_id']);
        self::assertSame('codex', $agent['kind']);
        self::assertSame(
            'The issued token was discarded. Create a named MCP token for fixture.codex under Profile > MCP tokens as an administrator, then install it with install-token.sh.',
            $agent['note'],
        );

        $result = $this->call('user_write', ['action' => 'agent_disable', 'agent_user_id' => $owner_user_id]);
        self::assertTrue($result['isError']);
        self::assertStringContainsString('not_agent', $result['content'][0]['text']);
    }

    public function testAgentCreateRejectsNonStringKindBeforeCallingTheProcedure(): void
    {
        $handler = $this->container['api']->getProcedureHandler();
        $handler->withCallback('createAgent', static function ($owner_user_id, $kind): void {
            self::fail('createAgent was called with an invalid kind');
        });
        $this->container['userSession']->initialize($this->admin);
        $tool = $this->registry->find('user_write');

        $this->expectException(ToolError::class);
        $this->expectExceptionMessage('kind must be a string');
        ($tool->handler)(
            ['action' => 'agent_create', 'owner_user_id' => $this->member['id'], 'kind' => ['codex']],
            new CallContext($this->admin, 'admin'),
        );
    }

    public function testUserWriteScrubsNestedCredentialsFromProcedureResults(): void
    {
        $token = bin2hex(random_bytes(32));
        $handler = $this->container['api']->getProcedureHandler();
        $handler->withCallback('enableUser', static fn ($user_id) => [
            'user' => ['id' => $user_id, 'username' => 'fixture.user', 'token' => $token, 'api_access_token' => $token],
        ]);

        $user_id = $this->member['id'];
        $result = $this->call('user_write', ['action' => 'enable', 'user_id' => $user_id]);
        $content = $result['content'][0]['text'];
        self::assertFalse(str_contains($content, $token), 'A stored token was exposed in the response');
        self::assertFalse($result['isError'], $content);
        self::assertSame(
            ['user' => ['id' => $user_id, 'username' => 'fixture.user']],
            json_decode($content, true, flags: JSON_THROW_ON_ERROR),
        );
    }

    public function testAdminCanWriteUsersAndGroupMembershipThroughKanboard(): void
    {
        $user_id = $this->member['id'];
        $this->value('user_write', ['action' => 'update', 'user_id' => $user_id, 'name' => 'Updated member']);
        $row = $this->value('user_read', ['action' => 'by_name', 'username' => $this->member['username']]);
        self::assertSame('Updated member', $row['name']);

        $group_id = (int) $this->value('user_write', ['action' => 'group_create', 'name' => 'Admin tools group']);
        self::assertGreaterThan(0, $group_id);
        $this->value('user_write', ['action' => 'group_member_add'] + compact('group_id', 'user_id'));
        self::assertTrue($this->container['groupMemberModel']->isMember($group_id, $user_id));
    }

    private function user(string $username, string $role): array
    {
        $id = (int) $this->container['userModel']->create(['username' => $username, 'role' => $role]);
        return compact('id', 'username', 'role');
    }

    private function tools(string $profile): array
    {
        $result = $this->dispatch('tools/list', [], $profile, $this->admin);
        return array_column($result['tools'], null, 'name');
    }

    private function value(string $name, array $arguments): mixed
    {
        $result = $this->call($name, $arguments);
        self::assertFalse($result['isError'], $result['content'][0]['text']);
        return json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
    }

    private function call(string $name, array $arguments, string $profile = 'admin', ?array $user = null): array
    {
        return $this->dispatch('tools/call', compact('name', 'arguments'), $profile, $user ?? $this->admin);
    }

    private function dispatch(string $method, array $params, string $profile, array $user): array
    {
        $this->container['userSession']->initialize($user);
        $response = $this->server->dispatch(
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params],
            new CallContext($user, $profile),
        );
        self::assertArrayHasKey('result', $response, json_encode($response));
        return $response['result'];
    }
}
