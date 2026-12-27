<?php

declare(strict_types=1);

namespace McpServerTests;

use Kanboard\Plugin\McpServer\Auth\MachineKeyStore;
use Kanboard\Plugin\McpServer\Ops\Audit;

require_once __DIR__ . '/ControllerTest.php';
require_once __DIR__ . '/MachineFixture.php';

final class MachineApiTest extends McpRequestTestCase
{
    private MachineFixture $agents;
    private int $owner;
    private int $codex;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agents = new MachineFixture($this->container);
        $this->owner = KanboardFixture::agent($this->container, 'owner', 'unused-1');
        $this->codex = KanboardFixture::agent($this->container, 'fixture.codex', 'unused-2');
        $this->agents->allowed[$this->owner] = [$this->codex => 'fixture.codex'];
    }

    public function testAMachineConnectsAsksForItsStatusAndFinishes(): void
    {
        $made = $this->agents->store->create($this->owner, 'Laptop', 'write', 90, [$this->codex]);
        $secret = bin2hex(random_bytes(32));
        $claim = ['code' => $made['code'], 'secret_hash' => hash('sha256', $secret)];
        [$status, $headers, $body] = $this->post('connect', $claim);
        $described = [
            'id' => $made['id'], 'name' => 'Laptop', 'scope' => 'write',
            'expires_at' => $this->row($made['id'])['expires_at'], 'finished' => false, 'agents' => ['fixture.codex'],
        ];
        self::assertSame([200, $described], [$status, $body]);
        self::assertSame('no-store', $headers['cache-control']);
        self::assertSame('198.51.100.4', $this->row($made['id'])['connected_ip']);
        self::assertSame(['machine/connect', 'ok', $made['id']], $this->audit());
        // The reply was lost: the same machine asks again, another one gets nothing.
        self::assertSame([200, $described], $this->reply('connect', $claim));
        self::assertSame(401, $this->reply('connect', ['secret_hash' => hash('sha256', 'other')] + $claim)[0]);

        $key = 'kbkey_' . $made['id'] . '_' . $secret;
        self::assertSame([200, $described], $this->reply('status', null, $key));
        $described['finished'] = true;
        self::assertSame([200, $described], $this->reply('finish', null, $key));
        self::assertSame([200, $described], $this->reply('finish', null, $key));
        self::assertSame(['machine/finish', 'ok', $made['id']], $this->audit());
    }

    public function testFinishNeedsTheNewKeyItself(): void
    {
        [$oldId, $old] = $this->agents->key($this->owner, [$this->codex]);
        [$newId, $new] = $this->agents->key($this->owner, [$this->codex], finish: false, replaces: $oldId);
        $before = $this->row($oldId)['expires_at'];
        self::assertSame(200, $this->reply('finish', null, $old)[0]);
        self::assertSame(401, $this->reply('finish', null, 'kbkey_' . $newId . '_' . str_repeat('0', 64))[0]);
        self::assertSame(401, $this->reply('finish', null, 'kbkey_' . $newId)[0]);
        self::assertSame(401, $this->reply('finish')[0]);
        self::assertNull($this->row($newId)['finished_at']);
        self::assertSame($before, $this->row($oldId)['expires_at']);
        self::assertSame(200, $this->reply('finish', null, $new)[0]);
        self::assertLessThanOrEqual(time() + 86400, $this->row($oldId)['expires_at']);
    }

    public function testWrongCodesAndKeysCountAsFailedSignIns(): void
    {
        $made = $this->agents->store->create($this->owner, 'Laptop', 'write', 90, [$this->codex]);
        $hash = hash('sha256', 'secret');
        $log = MachineFixture::errorLog(function () use ($hash): void {
            foreach (['WRNGC-WRNGC-WRNGC-WRNGC', 'short'] as $code) {
                self::assertSame([401, ['error' => 'This setup code is wrong, used or expired.']],
                    $this->reply('connect', ['code' => $code, 'secret_hash' => $hash]));
            }
            for ($i = 0; $i < 3; ++$i) {
                self::assertSame([401, ['error' => 'Invalid credentials.']], $this->reply('status', null, 'kbkey_9_' . str_repeat('0', 64)));
            }
        });
        self::assertSame(5, substr_count($log, 'authentication failure with IP address: 198.51.100.4'));
        [$status, $headers] = $this->post('connect', ['code' => $made['code'], 'secret_hash' => $hash]);
        self::assertSame(429, $status);
        self::assertGreaterThan(0, (int) $headers['retry-after']);
        self::assertNull($this->row($made['id'])['connected_at']);
        self::assertSame(200, $this->reply('connect', ['code' => $made['code'], 'secret_hash' => $hash], ip: '198.51.100.5')[0]);
    }

    public function testGenuineKeysThatStoppedAreToldWhyWithoutCounting(): void
    {
        [$id, $key] = $this->agents->key($this->owner, [$this->codex]);
        $this->container['db']->table(MachineKeyStore::TABLE)->eq('id', $id)->update(['expires_at' => time()]);
        $log = MachineFixture::errorLog(function () use ($id, $key): void {
            for ($i = 0; $i < 6; ++$i) {
                self::assertSame([401, ['error' => 'This machine key has expired. Renew it in Kanboard.']], $this->reply('status', null, $key));
            }
            self::assertSame(['machine/status', 'denied', $id], $this->audit());
            $this->agents->store->revoke($id, null);
            self::assertSame([401, ['error' => 'This machine key was revoked.']], $this->reply('finish', null, $key));
        });
        self::assertStringNotContainsString('authentication failure', $log);
    }

    public function testNothingIsClaimedWithoutTheAgentsPlugin(): void
    {
        $made = $this->agents->store->create($this->owner, 'Laptop', 'write', 90, [$this->codex]);
        $this->agents->version = '0.12.0';
        $claim = ['code' => $made['code'], 'secret_hash' => hash('sha256', 'secret')];
        self::assertSame([503, ['error' => 'Machine keys need Agents 0.13.0.']], $this->reply('connect', $claim));
        $this->agents->version = '0.13.0';
        self::assertSame(200, $this->reply('connect', $claim)[0]);
    }

    public function testMalformedAndOversizedRequestsAreRefused(): void
    {
        foreach (['', '[]', '{"code":1,"secret_hash":"x"}', '{"code":"A"}'] as $body) {
            self::assertSame([400, ['error' => 'Send a setup code and a secret hash.']], $this->reply('connect', $body));
        }
        self::assertSame(413, $this->reply('connect', str_repeat(' ', 4097))[0]);
        self::assertSame(405, $this->reply('connect', '{}', method: 'GET')[0]);
    }

    private function reply(string $action, array|string|null $body = null, ?string $key = null, string $ip = '198.51.100.4', string $method = 'POST'): array
    {
        [$status, , $reply] = $this->post($action, $body, $key, $ip, $method);
        return [$status, $reply];
    }

    private function post(string $action, array|string|null $body = null, ?string $key = null, string $ip = '198.51.100.4', string $method = 'POST'): array
    {
        [$status, $headers, $reply] = $this->request(
            "/mcp/machine/$action",
            $key === null ? null : "Bearer $key",
            server: ['REMOTE_ADDR' => $ip, 'REQUEST_METHOD' => $method, 'REQUEST_URI' => "/mcp/machine/$action",
                'SERVER_PROTOCOL' => 'HTTP/1.1', 'PHP_SELF' => '/index.php'],
            body: is_array($body) ? json_encode($body) : (string) $body,
        );
        self::assertSame('application/json', $headers['content-type']);
        return [$status, $headers, json_decode($reply, true, flags: JSON_THROW_ON_ERROR)];
    }

    private function row(int $id): array
    {
        return $this->container['db']->table(MachineKeyStore::TABLE)->eq('id', $id)->findOne();
    }

    private function audit(): array
    {
        $row = $this->container['db']->table(Audit::TABLE)->desc('id')->findOne();
        return [$row['tool'], $row['outcome'], (int) $row['machine_key_id']];
    }
}
