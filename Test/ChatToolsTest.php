<?php

declare(strict_types=1);

namespace McpServerTests;

use McpServerVendor\PHPAgents\Mcp\Server\CallContext;
use McpServerVendor\PHPAgents\Mcp\Server\Server;
use McpServerVendor\PHPAgents\Mcp\Server\ToolRegistry;
use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\AgentChat\Model\ParentSlotModel;
use Kanboard\Plugin\AgentChat\Plugin as AgentChatPlugin;
use Kanboard\Plugin\Agents\Model\AgentTable;
use Kanboard\Plugin\McpServer\Mcp\KanboardAuthenticator;
use Kanboard\Plugin\McpServer\Plugin;
use Kanboard\Plugin\McpServer\Tools\Chat;
use PHPUnit\Framework\TestCase;
use Pimple\Container;

require_once __DIR__ . '/KanboardFixture.php';
require_once __DIR__ . '/../vendor-mcp-server/autoload.php';

/**
 * The chat and lease tools over AgentChat's models. They need AgentChat (and Agents for the roster), so most
 * tests skip without them; the missing-AgentChat test runs either way.
 */
final class ChatToolsTest extends TestCase
{
    private const CHAT_TOOLS = ['send_message', 'read_inbox', 'chat_read', 'chat_write'];

    private Container $container;
    private ?Server $server = null;
    /** @var array<string, array{id: int, token: string}> */
    private array $users = [];
    private int $projectId = 0;

    protected function setUp(): void
    {
        $this->container = KanboardFixture::container();
    }

    protected function tearDown(): void
    {
        KanboardFixture::release($this->container ?? null);
    }

    public function testChatToolsAreHotOrGroupedInTheirProfiles(): void
    {
        $this->chatFixture();
        foreach (['core', 'full', 'admin'] as $profile) {
            $tools = $this->tools($profile);
            foreach (['send_message', 'read_inbox'] as $hot) {
                self::assertArrayHasKey($hot, $tools, $profile);
                self::assertFalse($tools[$hot]['_meta']['anthropic/alwaysLoad'] ?? false, "$profile $hot");
            }
            self::assertSame($profile !== 'core', isset($tools['chat_read'], $tools['chat_write']), $profile);
        }

        $tools = $this->tools('full');
        self::assertContains('body', $tools['send_message']['inputSchema']['required']);
        self::assertContains('room', $tools['send_message']['inputSchema']['required']);
        self::assertSame(['room', 'leases'], $tools['chat_read']['inputSchema']['properties']['action']['enum']);
        self::assertTrue($tools['chat_read']['annotations']['readOnlyHint']);
        self::assertSame(
            ['reserve_paths', 'release_paths', 'claim_project'],
            $tools['chat_write']['inputSchema']['properties']['action']['enum'],
        );
        self::assertFalse($tools['chat_write']['annotations']['destructiveHint']);
        $repo = $tools['chat_write']['inputSchema']['properties']['repo']['description'];
        self::assertStringContainsString('reserve_paths (required)', $repo);
    }

    public function testReservePathsRequiresRepoAndProject(): void
    {
        $this->chatFixture();
        $error = $this->error('agent', 'chat_write', ['action' => 'reserve_paths', 'project_id' => $this->projectId, 'paths' => ['src/a.php']]);
        self::assertSame('reserve_paths requires repo', $error);
        $error = $this->error('agent', 'chat_write', ['action' => 'reserve_paths', 'repo' => '/r/.git', 'paths' => ['src/a.php']]);
        self::assertSame('reserve_paths requires project_id', $error);
        self::assertSame(0, $this->container['db']->table('agentchat_leases')->count());
    }

    public function testLeasesReplayRefuseOverlapsAndOnlyTheHolderOrAnAdminReleases(): void
    {
        $this->chatFixture();
        $reserve = ['action' => 'reserve_paths', 'project_id' => $this->projectId, 'repo' => '/srv/repo/.git', 'paths' => ['src/Chat'], 'reason' => '#1 chat'];
        $granted = $this->value('agent', 'chat_write', $reserve);
        $lease = $granted['lease'];
        self::assertSame('chat-agent', $lease['agent']);
        self::assertSame($this->projectId, $lease['project_id']);
        self::assertSame(['src/Chat'], $lease['paths']);
        self::assertSame('/srv/repo/.git', $lease['repo']);
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.000Z$/', $lease['created_at']);
        self::assertSame(3600, strtotime($lease['expires_at']) - strtotime($lease['created_at']));
        self::assertArrayNotHasKey('existing', $granted);

        // No key given: the key derives from the project, repo and paths, so a retry returns the same lease.
        $retry = $this->value('agent', 'chat_write', $reserve);
        self::assertTrue($retry['existing']);
        self::assertSame($lease['id'], $retry['lease']['id']);

        $capped = $this->value('agent2', 'chat_write', ['action' => 'reserve_paths', 'project_id' => $this->projectId, 'repo' => '/srv/other/.git', 'paths' => ['x'], 'ttl_s' => 99999]);
        self::assertSame(3600, strtotime($capped['lease']['expires_at']) - strtotime($capped['lease']['created_at']));

        $refused = $this->error('agent2', 'chat_write', ['action' => 'reserve_paths', 'project_id' => $this->projectId, 'repo' => '/srv/repo/.git', 'paths' => ['src/Chat/Tools.php']]);
        self::assertStringStartsWith('leased by another agent', $refused);
        self::assertStringContainsString('chat-agent', $refused);
        self::assertStringContainsString('ttl_s', $this->error('agent', 'chat_write', ['action' => 'reserve_paths', 'project_id' => $this->projectId, 'repo' => '/r', 'paths' => ['y'], 'ttl_s' => 0]));

        $live = $this->value('human', 'chat_read', ['action' => 'leases'])['leases'];
        self::assertSame([$lease['id'], $capped['lease']['id']], array_column($live, 'id'));

        self::assertSame('held by another agent', $this->error('agent2', 'chat_write', ['action' => 'release_paths', 'id' => $lease['id']]));
        self::assertSame('held by another agent', $this->error('human', 'chat_write', ['action' => 'release_paths', 'id' => $lease['id']]));
        self::assertSame('no such live lease', $this->error('outsider', 'chat_write', ['action' => 'release_paths', 'id' => $lease['id']]));
        self::assertSame(['released' => $lease['id']], $this->value('agent', 'chat_write', ['action' => 'release_paths', 'id' => $lease['id']]));
        self::assertSame('no such live lease', $this->error('agent', 'chat_write', ['action' => 'release_paths', 'id' => $lease['id']]));
        self::assertSame([$capped['lease']['id']], array_column($this->value('agent', 'chat_read', ['action' => 'leases'])['leases'], 'id'));

        $admin = $this->user('chat-admin', null);
        $this->container['userModel']->update(['id' => $admin['id'], 'role' => Role::APP_ADMIN]);
        $this->users['admin'] = $admin;
        self::assertSame(['released' => $capped['lease']['id']], $this->value('admin', 'chat_write', ['action' => 'release_paths', 'id' => $capped['lease']['id']]));
    }

    public function testLeasesStayInsideTheirProject(): void
    {
        $this->chatFixture();
        $other = (int) $this->container['projectModel']->create(['name' => 'Other chat project']);
        $this->container['projectUserRoleModel']->addUser($other, $this->users['outsider']['id'], Role::PROJECT_MEMBER);
        $mine = $this->value('agent', 'chat_write', ['action' => 'reserve_paths', 'project_id' => $this->projectId, 'repo' => '/srv/shared/.git', 'paths' => ['src'], 'reason' => 'secret plan'])['lease'];

        self::assertSame('Access denied', $this->error('outsider', 'chat_write', ['action' => 'reserve_paths', 'project_id' => $this->projectId, 'repo' => '/srv/x/.git', 'paths' => ['a']]));
        self::assertSame('Access denied', $this->error('viewer', 'chat_write', ['action' => 'reserve_paths', 'project_id' => $this->projectId, 'repo' => '/srv/x/.git', 'paths' => ['a']]));

        $elsewhere = $this->error('outsider', 'chat_write', ['action' => 'reserve_paths', 'project_id' => $other, 'repo' => '/srv/shared/.git', 'paths' => ['src/a.php']]);
        self::assertSame('held in another project', $elsewhere);

        $theirs = $this->value('outsider', 'chat_write', ['action' => 'reserve_paths', 'project_id' => $other, 'repo' => '/srv/shared/.git', 'paths' => ['docs']])['lease'];
        self::assertSame([$theirs['id']], array_column($this->value('outsider', 'chat_read', ['action' => 'leases'])['leases'], 'id'));
        self::assertSame([$mine['id']], array_column($this->value('viewer', 'chat_read', ['action' => 'leases'])['leases'], 'id'));
        self::assertSame([], $this->value('agent', 'chat_read', ['action' => 'leases', 'project_id' => $other])['leases']);
        self::assertSame([$mine['id']], array_column($this->value('agent', 'chat_read', ['action' => 'leases', 'project_id' => $this->projectId])['leases'], 'id'));

        // A key reused in another project says nothing about the first lease, even once access to it is gone.
        $this->container['projectUserRoleModel']->addUser($other, $this->users['agent']['id'], Role::PROJECT_MEMBER);
        $this->value('agent', 'chat_write', ['action' => 'reserve_paths', 'project_id' => $this->projectId, 'repo' => '/srv/k/.git', 'paths' => ['k'], 'reason' => 'hidden', 'idempotency_key' => 'once']);
        $this->container['projectUserRoleModel']->removeUser($this->projectId, $this->users['agent']['id']);
        self::assertSame('idempotency_key already used in another project', $this->error('agent', 'chat_write', ['action' => 'reserve_paths', 'project_id' => $other, 'repo' => '/srv/k/.git', 'paths' => ['k'], 'idempotency_key' => 'once']));
    }

    public function testAnAgentPostsInAProjectRoomOnlyFromItsClaimedParentSession(): void
    {
        $this->chatFixture();
        $room = 'project:' . $this->projectId;
        $claim = $this->value('agent', 'chat_write', ['action' => 'claim_project', 'project_id' => $this->projectId, 'session' => 'parent-1']);
        self::assertSame(['agent' => 'chat-agent', 'session' => 'parent-1'], $claim['parent']);

        self::assertStringContainsString('sender_session', $this->error('agent', 'send_message', ['room' => $room, 'body' => 'No session']));
        self::assertStringContainsString('parent-1', $this->error('agent', 'send_message', ['room' => $room, 'body' => 'Wrong session', 'sender_session' => 'child']));
        self::assertSame(0, $this->container['db']->table('agentchat_messages')->count());

        $sent = $this->value('agent', 'send_message', ['room' => $room, 'body' => 'From the parent', 'sender_session' => 'parent-1']);
        self::assertIsInt($sent['id']);
        self::assertSame($room, $sent['room']);
        self::assertSame([], $sent['rang']);
        self::assertSame('From the parent', $this->container['db']->table('agentchat_messages')->eq('id', $sent['id'])->findOneColumn('body_text'));

        $held = $this->error('agent', 'chat_write', ['action' => 'claim_project', 'project_id' => $this->projectId, 'session' => 'parent-2']);
        self::assertStringStartsWith('slot held', $held);
        self::assertStringContainsString('parent-1', $held);
    }

    public function testAPersonsPostRingsItsRecipientsAndReachesOnlyTheirParentSession(): void
    {
        $this->chatFixture();
        $room = 'project:' . $this->projectId;
        $this->value('agent', 'chat_write', ['action' => 'claim_project', 'project_id' => $this->projectId, 'session' => 'parent-1']);

        $sent = $this->value('human', 'send_message', ['room' => $room, 'body' => 'Status?', 'to' => ['chat-agent']]);
        self::assertSame(['chat-agent'], $sent['rang']);
        self::assertSame('@chat-agent Status?', $this->container['db']->table('agentchat_messages')->eq('id', $sent['id'])->findOneColumn('body_text'));
        $mentioned = $this->value('human', 'send_message', ['room' => $room, 'body' => '@chat-agent again', 'to' => ['chat-agent']]);
        self::assertSame('@chat-agent again', $this->container['db']->table('agentchat_messages')->eq('id', $mentioned['id'])->findOneColumn('body_text'));

        self::assertSame([], $this->value('agent', 'read_inbox', [])['messages']);
        self::assertSame([], $this->value('agent', 'read_inbox', ['session' => 'child'])['messages']);
        $peek = $this->value('agent', 'read_inbox', ['session' => 'parent-1', 'ack' => false]);
        self::assertSame([$sent['id'], $mentioned['id']], array_column($peek['messages'], 'id'));
        $first = $peek['messages'][0];
        self::assertSame($room, $first['room']);
        self::assertSame('chat-human', $first['from']);
        self::assertTrue($first['ring']);
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.000Z$/', $first['created_at']);
        self::assertSame([$sent['id'], $mentioned['id']], array_column($peek['open'], 'message_id'));

        self::assertCount(2, $this->value('agent', 'read_inbox', ['session' => 'parent-1'])['messages']);
        self::assertSame([], $this->value('agent', 'read_inbox', ['session' => 'parent-1'])['messages']);
    }

    public function testReadInboxPassesOpenTasksRemindersAndTheQueueNoticeThrough(): void
    {
        // Mutations: drop or rename a field of the model's inbox, turn next_ring_at into a string, or lose the notice.
        $this->chatFixture();
        $room = 'project:' . $this->projectId;
        $agentId = $this->users['agent']['id'];
        $this->value('agent', 'chat_write', ['action' => 'claim_project', 'project_id' => $this->projectId, 'session' => 'parent-1']);
        $due = $this->value('human', 'send_message', ['room' => $room, 'body' => 'Due', 'to' => ['chat-agent']])['id'];
        $later = $this->value('human', 'send_message', ['room' => $room, 'body' => 'Later', 'to' => ['chat-agent']])['id'];
        $db = $this->container['db'];
        $db->table('agentchat_inbox')->eq('user_id', $agentId)->eq('message_id', $due)->update(['acked' => 1, 'next_ring_at' => time() - 5]);
        $db->table(ParentSlotModel::PRIMARY_TABLE)->eq('project_id', $this->projectId)->eq('user_id', $agentId)->update(['omitted_notice' => 4]);

        $model = (new ParentSlotModel($this->container))->readInbox($agentId, 'parent-1', ack: false);
        $tool = $this->value('agent', 'read_inbox', ['session' => 'parent-1', 'ack' => false]);

        // The fixture really produced a re-ring, open tasks and an omission notice.
        self::assertSame([$due], array_column($model['reminders'], 'message_id'));
        self::assertSame(1, $model['reminders'][0]['rerings']);
        self::assertSame([$due, $later], array_column($model['open'], 'message_id'));
        self::assertStringContainsString('4', json_encode($model['notice'] ?? array_column($model['messages'], 'body')));

        foreach ($tool['open'] as $i => $open) {
            self::assertSame($model['open'][$i]['next_ring_at'], $open['next_ring_at'], 'epoch seconds');
            self::assertSame(gmdate('Y-m-d\\TH:i:s.000\\Z', $model['open'][$i]['next_ring_at']), $open['next_ring_at_iso']);
            unset($tool['open'][$i]['next_ring_at_iso']);
        }
        foreach ($tool['messages'] as $i => $message) {
            self::assertSame(gmdate('Y-m-d\\TH:i:s.000\\Z', $model['messages'][$i]['created_at']), $message['created_at']);
            $tool['messages'][$i]['created_at'] = $model['messages'][$i]['created_at'];
        }
        self::assertSame($model, $tool, 'everything else, notice included, passes through as AgentChat returns it');
    }

    public function testReadInboxCarriesTheSenderSessionReplyHint(): void
    {
        $this->chatFixture();
        $room = 'project:' . $this->projectId;
        $this->value('agent', 'chat_write', ['action' => 'claim_project', 'project_id' => $this->projectId, 'session' => 'parent-1']);
        $this->value('agent2', 'chat_write', ['action' => 'claim_project', 'project_id' => $this->projectId, 'session' => 'parent-2']);
        $this->value('agent', 'send_message', ['room' => $room, 'body' => 'Over to you', 'to' => ['chat-agent2'], 'sender_session' => 'parent-1']);

        $inbox = $this->value('agent2', 'read_inbox', ['session' => 'parent-2', 'ack' => false]);
        self::assertSame($room, $inbox['messages'][0]['room']);
        self::assertSame('parent-1', $inbox['messages'][0]['sender_session']);
        self::assertSame('parent-1', $inbox['open'][0]['sender_session']);
    }

    public function testChatToolsWaitForAgentChatSchemaSeven(): void
    {
        // Leases gained their project in schema 7; the lease tools pass it on every reserve.
        $this->chatFixture();
        (new SchemaHandler($this->container))->setSchemaVersion('AgentChat', 6);
        $registry = new ToolRegistry();
        Chat::register($registry, $this->container);
        foreach (self::CHAT_TOOLS as $name) {
            self::assertNull($registry->find($name), $name);
        }
    }

    public function testRoomPagesNewestFirstAndReturnsOneMessageInFull(): void
    {
        $this->chatFixture();
        $room = 'project:' . $this->projectId;
        $ids = [];
        foreach (['First', 'Second', str_repeat('é', 250)] as $body) {
            $ids[] = $this->value('human', 'send_message', ['room' => $room, 'body' => $body])['id'];
        }

        $page = $this->value('agent', 'chat_read', ['action' => 'room', 'room' => $room, 'limit' => 2]);
        self::assertSame($room, $page['room']);
        self::assertSame([$ids[2], $ids[1]], array_column($page['messages'], 'id'));
        self::assertSame(str_repeat('é', 200) . '…', $page['messages'][0]['preview']);
        self::assertSame(250, $page['messages'][0]['chars']);
        self::assertSame('chat-human', $page['messages'][1]['from']);
        self::assertSame($ids[1], $page['next_before']);

        $older = $this->value('agent', 'chat_read', ['action' => 'room', 'room' => $room, 'limit' => 2, 'before' => $page['next_before']]);
        self::assertSame([$ids[0]], array_column($older['messages'], 'id'));
        self::assertArrayNotHasKey('next_before', $older);

        $full = $this->value('agent', 'chat_read', ['action' => 'room', 'room' => $room, 'id' => $ids[2]]);
        self::assertSame(str_repeat('é', 250), $full['body']);
        self::assertSame($ids[2], $full['id']);
        self::assertStringContainsString('no message', $this->error('agent', 'chat_read', ['action' => 'room', 'room' => $room, 'id' => 999]));
        self::assertStringContainsString('room', $this->error('agent', 'chat_read', ['action' => 'room', 'room' => 'team']));
    }

    public function testProjectAccessIsDeniedWithoutRevealingWhetherTheProjectExists(): void
    {
        $this->chatFixture();
        $room = 'project:' . $this->projectId;
        foreach ([$room, 'project:99999'] as $target) {
            self::assertSame('Access denied', $this->error('outsider', 'send_message', ['room' => $target, 'body' => 'Hi']));
            self::assertSame('Access denied', $this->error('outsider', 'chat_read', ['action' => 'room', 'room' => $target]));
            $projectId = (int) substr($target, 8);
            self::assertSame('Access denied', $this->error('outsider', 'chat_write', ['action' => 'claim_project', 'project_id' => $projectId, 'session' => 's']));
        }
        self::assertSame('Access denied', $this->error('outsider', 'chat_write', ['action' => 'claim_project', 'project_id' => 3000000000, 'session' => 's']));

        // A viewer reads the room but cannot post in it.
        self::assertSame([], $this->value('viewer', 'chat_read', ['action' => 'room', 'room' => $room])['messages']);
        self::assertSame('Access denied', $this->error('viewer', 'send_message', ['room' => $room, 'body' => 'Hi']));
        self::assertSame(0, $this->container['db']->table('agentchat_messages')->count());
    }

    public function testWithoutAgentChatTheChatToolsAreNotRegisteredAndTheRestStillWorks(): void
    {
        // AgentChat's classes may be installed in this run, but its schema is not loaded: not a loaded plugin.
        $registry = new ToolRegistry();
        Chat::register($registry, $this->container);
        foreach (self::CHAT_TOOLS as $name) {
            self::assertNull($registry->find($name), $name);
        }

        $token = bin2hex(random_bytes(16));
        $id = KanboardFixture::agent($this->container, 'no-chat', $token);
        $token = KanboardFixture::mcpToken($this->container, $id);
        $user = (new KanboardAuthenticator($this->container))->authenticate('no-chat', $token);
        (new Plugin($this->container))->initialize();
        $registry = new ToolRegistry();
        ($this->container['mcpServerRegisterTools'])($registry, 'full');
        foreach (self::CHAT_TOOLS as $name) {
            self::assertNull($registry->find($name), $name);
        }
        $server = new Server($registry);
        $response = $server->dispatch(
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'get_me', 'arguments' => (object) []]],
            new CallContext($user, 'full'),
        );
        self::assertFalse($response['result']['isError']);

        if (class_exists(AgentChatPlugin::class)) {
            (new SchemaHandler($this->container))->loadSchema('AgentChat');
        }
        if (Chat::available($this->container)) {
            // A loaded schema whose plugin the loader did not load (removed, or failed to initialize).
            $this->container['pluginLoader'] = new class {
                public function getPlugins(): array
                {
                    return [];
                }
            };
            $registry = new ToolRegistry();
            Chat::register($registry, $this->container);
            self::assertNull($registry->find('send_message'));
        }
    }

    private function chatFixture(): void
    {
        if (!class_exists(AgentChatPlugin::class) || !class_exists(AgentTable::class)) {
            self::markTestSkipped('AgentChat and Agents are not installed in this run');
        }
        require_once PLUGINS_DIR . '/AgentChat/vendor-chatparts/autoload.php';
        $schema = new SchemaHandler($this->container);
        $schema->loadSchema('Agents');
        $schema->loadSchema('AgentChat');
        // The same check production makes: an older AgentChat (no parent slots or leases) serves no chat tools.
        if (!Chat::available($this->container)) {
            self::markTestSkipped('The installed AgentChat predates the chat tools');
        }

        $this->projectId = (int) $this->container['projectModel']->create(['name' => 'Chat fixture']);
        $owner = $this->user('chat-human', Role::PROJECT_MEMBER);
        $this->users['human'] = $owner;
        $this->users['agent'] = $this->user('chat-agent', Role::PROJECT_MEMBER);
        $this->users['agent2'] = $this->user('chat-agent2', Role::PROJECT_MEMBER);
        $this->users['viewer'] = $this->user('chat-viewer', Role::PROJECT_VIEWER);
        $this->users['outsider'] = $this->user('chat-outsider', null);
        $roster = new AgentTable($this->container);
        $roster->adopt($owner['id'], $this->users['agent']['id'], 'claude');
        $roster->adopt($owner['id'], $this->users['agent2']['id'], 'codex');

        $registry = new ToolRegistry();
        Chat::register($registry, $this->container);
        $this->server = new Server($registry);
    }

    /** @return array{id: int, token: string, username: string} */
    private function user(string $username, ?string $projectRole): array
    {
        $token = bin2hex(random_bytes(16));
        $id = KanboardFixture::agent($this->container, $username, $token);
        $token = KanboardFixture::mcpToken($this->container, $id);
        if ($projectRole !== null) {
            $this->container['projectUserRoleModel']->addUser($this->projectId, $id, $projectRole);
        }
        return ['id' => $id, 'token' => $token, 'username' => $username];
    }

    private function tools(string $profile): array
    {
        return array_column($this->dispatch('human', 'tools/list', [], $profile)['result']['tools'], null, 'name');
    }

    private function value(string $as, string $name, array $arguments): mixed
    {
        $result = $this->call($as, $name, $arguments);
        self::assertFalse($result['isError'], $result['content'][0]['text']);
        return json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
    }

    private function error(string $as, string $name, array $arguments): string
    {
        $result = $this->call($as, $name, $arguments);
        self::assertTrue($result['isError'], $result['content'][0]['text']);
        return $result['content'][0]['text'];
    }

    private function call(string $as, string $name, array $arguments): array
    {
        $response = $this->dispatch($as, 'tools/call', ['name' => $name, 'arguments' => (object) $arguments]);
        self::assertArrayHasKey('result', $response, json_encode($response));
        $text = json_encode($response['result'], JSON_THROW_ON_ERROR);
        foreach ($this->users as $user) {
            self::assertStringNotContainsString($user['token'], $text, 'a token leaked');
        }
        return $response['result'];
    }

    private function dispatch(string $as, string $method, array $params, string $profile = 'full'): array
    {
        $user = $this->users[$as];
        $identity = (new KanboardAuthenticator($this->container))->authenticate($user['username'], $user['token']);
        self::assertNotNull($identity);
        return $this->server->dispatch(
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params],
            new CallContext($identity, $profile),
        );
    }
}
