<?php

declare(strict_types=1);

namespace McpServerTests;

use Kanboard\Core\Security\Role;
use Kanboard\Plugin\McpServer\Auth\MachineKeyStore;
use Kanboard\Plugin\McpServer\Auth\TokenStore;
use Kanboard\Plugin\McpServer\Ops\Audit;
use Kanboard\Plugin\McpServer\Ops\Limits;

require_once __DIR__ . '/ControllerTest.php';
require_once __DIR__ . '/MachineFixture.php';

final class MachineKeyAuthTest extends McpRequestTestCase
{
    private const NOT_THAT_ACCOUNT = 'This key cannot act as that account.';

    private MachineFixture $agents;
    private int $owner;
    private int $codex;
    private int $claude;
    private int $keyId;
    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agents = new MachineFixture($this->container);
        $this->owner = KanboardFixture::agent($this->container, 'owner', 'unused-1');
        $this->codex = KanboardFixture::agent($this->container, 'fixture.codex', 'unused-2');
        $this->claude = KanboardFixture::agent($this->container, 'fixture.claude', 'unused-3');
        $this->agents->allowed[$this->owner] = [$this->codex => 'fixture.codex', $this->claude => 'fixture.claude'];
        [$this->keyId, $this->key] = $this->agents->key($this->owner, [$this->codex, $this->claude]);
    }

    public function testOneKeyActsAsEachTickedAgentAndWhoamiDescribesTheMachine(): void
    {
        foreach ([$this->codex => 'fixture.codex', $this->claude => 'fixture.claude'] as $id => $username) {
            [$status, , $body] = $this->tool($username, 'whoami');
            self::assertSame(200, $status, $body);
            self::assertStringNotContainsString('kbkey_', $body);
            $who = $this->content($body);
            self::assertSame($username, $who['user']['username']);
            $row = $this->agents->store->verify($this->key);
            self::assertSame([
                'id' => $this->keyId, 'scope' => 'write', 'type' => 'machine', 'name' => 'Laptop',
                'expires_at' => $row['expires_at'], 'agents' => ['fixture.claude', 'fixture.codex'],
            ], $who['credential']);
            self::assertNotNull($row['last_used_at']);
            $audit = $this->audit();
            self::assertSame([$id, 'whoami', 'ok', $this->keyId],
                [(int) $audit['user_id'], $audit['tool'], $audit['outcome'], (int) $audit['machine_key_id']]);
        }
    }

    public function testAMachineKeyNeverPassesForATokenWithTheSameId(): void
    {
        (new TokenStore($this->container['db']))->issue($this->codex, 'May create agents', 'write', null);
        self::assertSame(200, $this->tool('fixture.codex', 'whoami')[0]);
        self::assertNull($this->container['mcpServerTokenId']);
        self::assertSame($this->keyId, $this->container['mcpServerMachineKey']['id']);
        self::assertSame(200, $this->request('/mcp', $this->mcpTokenAuthorization('fixture.codex', 'write'))[0]);
        self::assertNull($this->container['mcpServerMachineKey']);
    }

    public function testAReadOnlyKeyCannotWrite(): void
    {
        [, $this->key] = $this->agents->key($this->owner, [$this->codex], 'read');
        self::assertSame(200, $this->tool('fixture.codex', 'whoami')[0]);
        $names = array_column($this->content($this->call('fixture.codex')[2], 'tools'), 'name');
        self::assertContains('get_task', $names);
        self::assertNotContains('create_task', $names);
        $reply = $this->tool('fixture.codex', 'create_task', ['title' => 'No', 'project_id' => 1])[2];
        self::assertTrue(json_decode($reply, true)['result']['isError']);
    }

    public function testAGenuineKeyIsRefusedForEveryOtherAccountWithOneReply(): void
    {
        [, $this->key] = $this->agents->key($this->owner, [$this->codex]);
        $log = MachineFixture::errorLog(function (): void {
            foreach (['fixture.claude', 'owner', 'route-admin', 'nobody', "not-utf8-\xff"] as $username) {
                $this->refused(403, self::NOT_THAT_ACCOUNT, $username);
            }
            $this->container['userLockingModel']->lock('fixture.codex', 30);
            $this->refused(403, self::NOT_THAT_ACCOUNT, 'fixture.codex');
            $this->container['db']->table('users')->eq('id', $this->codex)->update(['nb_failed_login' => 0, 'lock_expiration_date' => 0]);
            self::assertSame(200, $this->call('fixture.codex')[0]);
            $this->agents->allowed[$this->owner] = [];
            $this->refused(403, self::NOT_THAT_ACCOUNT, 'fixture.codex');
        });
        self::assertStringNotContainsString('authentication failure', $log);
    }

    public function testExpiredAndRevokedKeysSaySoEvenForAnUntickedAccount(): void
    {
        $this->container['db']->table(MachineKeyStore::TABLE)->eq('id', $this->keyId)->update(['expires_at' => time()]);
        $this->refused(401, 'This machine key has expired. Renew it in Kanboard.', 'fixture.codex');
        $this->refused(401, 'This machine key has expired. Renew it in Kanboard.', 'owner');
        $this->agents->store->revoke($this->keyId, null);
        $this->refused(401, 'This machine key was revoked.', 'fixture.codex');
    }

    public function testTheAdminEndpointsAreClosedToMachineKeys(): void
    {
        foreach (['/mcp/admin', '/mcp/go-admin'] as $path) {
            $this->refused(403, 'Machine keys cannot use the admin endpoints.', 'fixture.codex', $path);
        }
        foreach (['/mcp/core', '/mcp/go', '/mcp/health'] as $path) {
            self::assertSame(200, $this->call('fixture.codex', $path)[0], $path);
        }
    }

    public function testAMachineIsToldWhenAgentsCannotAnswer(): void
    {
        foreach (['0.12.0', ''] as $version) {
            $this->agents->version = $version;
            $this->refused(503, 'Machine keys need Agents 0.13.0.', 'fixture.codex');
        }
    }

    public function testAnUnfinishedKeyCanOnlyCallWhoami(): void
    {
        [, $this->key] = $this->agents->key($this->owner, [$this->codex], finish: false);
        self::assertSame(200, $this->tool('fixture.codex', 'whoami')[0]);
        $this->refused(403, self::NOT_THAT_ACCOUNT, 'fixture.claude');
        foreach (['/mcp', '/mcp/health'] as $path) {
            $this->refused(403, 'Finish connecting this machine.', 'fixture.codex', $path);
        }
        self::assertSame(403, $this->tool('fixture.codex', 'get_me')[0]);
        $this->agents->store->finish($this->key);
        self::assertSame(200, $this->call('fixture.codex')[0]);
    }

    public function testRefusedMachineKeysNeverLockTheirAddress(): void
    {
        [$revokedId, $revoked] = $this->agents->key($this->owner, [$this->codex]);
        $this->agents->store->revoke($revokedId, null);
        [$expiredId, $expired] = $this->agents->key($this->owner, [$this->codex]);
        $this->container['db']->table(MachineKeyStore::TABLE)->eq('id', $expiredId)->update(['expires_at' => time()]);
        $working = $this->key;
        $this->agents->allowed[$this->owner] = [$this->codex => 'fixture.codex'];
        $log = MachineFixture::errorLog(function () use ($revoked, $expired, $working): void {
            for ($i = 0; $i < 10; ++$i) {
                self::assertSame(403, $this->call('fixture.claude')[0]);
                $this->key = $expired;
                self::assertSame(401, $this->call('fixture.codex')[0]);
                $this->key = $revoked;
                self::assertSame(401, $this->call('fixture.codex')[0]);
                $this->key = $working;
            }
        });
        self::assertStringNotContainsString('authentication failure', $log);
        self::assertSame(200, $this->call('fixture.codex')[0]);
        self::assertSame(0, $this->container['db']->table('mcpserver_auth_reservations')->count());
    }

    public function testGuessedSecretsStillMeetTheFailedSignInLimits(): void
    {
        $this->key = 'kbkey_' . $this->keyId . '_' . str_repeat('0', 64);
        $log = MachineFixture::errorLog(function (): void {
            for ($i = 0; $i < 3; ++$i) {
                [$status, , $body] = $this->call('fixture.codex');
                self::assertSame([401, 'Invalid credentials.'], [$status, $body]);
            }
        });
        self::assertSame(3, substr_count($log, 'user fixture.codex authentication failure with IP address:'));
        self::assertSame(429, $this->call('fixture.codex')[0]);
        self::assertNull($this->audit()['machine_key_id']);
    }

    public function testRefusalsUseAnAllowancePerKeyAndEachAgentKeepsItsOwn(): void
    {
        $this->container['configModel']->save([Limits::MODE => 'enforce', Limits::USER => 2]);
        $this->container['memoryCache']->flush();
        foreach (['fixture.codex', 'fixture.claude'] as $username) {
            self::assertSame([200, 200, 429], [$this->call($username)[0], $this->call($username)[0], $this->call($username)[0]]);
        }
        self::assertSame([403, 403, 429], [$this->call('owner')[0], $this->call('owner')[0], $this->call('nobody')[0]]);
    }

    private function refused(int $status, string $message, string $username, string $path = '/mcp'): void
    {
        $_SESSION = [];
        [$got, $headers, $body] = $this->call($username, $path);
        self::assertSame([$status, $message], [$got, $body], $username);
        self::assertSame($status === 401, isset($headers['www-authenticate']));
        self::assertFalse($this->container['userSession']->isLogged());
        $audit = $this->audit();
        self::assertSame([null, null, 'denied'], [$audit['user_id'], $audit['tool'], $audit['outcome']]);
        self::assertSame((int) explode('_', $this->key)[1], (int) $audit['machine_key_id']);
    }

    private function call(string $username, string $path = '/mcp'): array
    {
        return $this->request($path, "Bearer $username:$this->key");
    }

    private function tool(string $username, string $name, array $arguments = []): array
    {
        return $this->request('/mcp', "Bearer $username:$this->key", 'tools/call', ['name' => $name, 'arguments' => (object) $arguments]);
    }

    private function content(string $body, ?string $key = null): array
    {
        $result = json_decode($body, true, flags: JSON_THROW_ON_ERROR)['result'];
        return $key === null ? json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR) : $result[$key];
    }

    private function audit(): array
    {
        return $this->container['db']->table(Audit::TABLE)->desc('id')->findOne();
    }
}
