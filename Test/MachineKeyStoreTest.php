<?php

declare(strict_types=1);

namespace McpServerTests;

use InvalidArgumentException;
use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Plugin\McpServer\Auth\MachineKeyStore;
use PHPUnit\Framework\TestCase;
use Pimple\Container;

require_once __DIR__ . '/KanboardFixture.php';

final class MachineKeyStoreTest extends TestCase
{
    private const START = 1_800_000_000;
    private const DAY = 86400;

    private Container $container;
    private MachineKeyStore $store;
    private int $now = self::START;
    private int $owner;
    private int $codex;
    private int $claude;

    protected function setUp(): void
    {
        $this->container = KanboardFixture::container();
        (new SchemaHandler($this->container))->loadSchema('McpServer');
        $this->owner = KanboardFixture::agent($this->container, 'owner', 'unused-1');
        $this->codex = KanboardFixture::agent($this->container, 'fixture.codex', 'unused-2');
        $this->claude = KanboardFixture::agent($this->container, 'fixture.claude', 'unused-3');
        $this->store = new MachineKeyStore($this->container['db'], fn (): int => $this->now);
    }

    protected function tearDown(): void
    {
        KanboardFixture::release($this->container ?? null);
    }

    public function testASetupCodeBecomesAKeyThatIsActiveOnlyOnceFinished(): void
    {
        $made = $this->store->create($this->owner, 'Laptop', 'write', 90, [$this->codex, $this->claude]);
        self::assertMatchesRegularExpression('/\A(?:[2-9A-HJKMNP-Z]{5}-){3}[2-9A-HJKMNP-Z]{5}\z/', $made['code']);
        self::assertSame(self::START + 600, $made['setup_expires_at']);

        $secret = bin2hex(random_bytes(32));
        $connected = $this->store->connect(strtolower(str_replace('-', ' ', $made['code'])), hash('sha256', $secret), '203.0.113.7');
        self::assertSame([
            'id' => $made['id'], 'name' => 'Laptop', 'scope' => 'write', 'expires_at' => self::START + 90 * self::DAY,
            'finished' => false, 'agents' => ['fixture.claude', 'fixture.codex'],
        ], $this->store->describe($connected));
        $key = 'kbkey_' . $made['id'] . '_' . $secret;
        self::assertSame('unfinished', $this->store->verify($key)['state']);

        self::assertTrue($this->store->finish($key));
        $row = $this->store->verify($key);
        self::assertSame('active', $row['state']);
        self::assertTrue($this->store->covers($made['id'], $this->codex));
        self::assertFalse($this->store->covers($made['id'], $this->owner));

        $stored = json_encode($this->container['db']->table(MachineKeyStore::TABLE)->findAll());
        self::assertStringNotContainsString($secret, $stored);
        self::assertStringNotContainsString(str_replace('-', '', $made['code']), $stored);
    }

    public function testACodeWorksOnceForOneSecretAndOnlyInTime(): void
    {
        $made = $this->store->create($this->owner, 'Laptop', 'read', 30, [$this->codex]);
        $hash = hash('sha256', 'first');
        self::assertNull($this->store->connect(str_repeat('A', 20), $hash, null));
        self::assertNull($this->store->connect('', $hash, null));
        self::assertNull($this->store->connect($made['code'], 'not a hash', null));

        $this->now += 599;
        $claimed = $this->store->connect($made['code'], $hash, '203.0.113.7');
        self::assertSame($made['id'], $claimed['id']);
        self::assertNull($this->store->connect($made['code'], hash('sha256', 'second'), '203.0.113.8'));
        // The reply was lost, and the machine asks again later.
        $this->now += 3600;
        self::assertSame($claimed, $this->store->connect($made['code'], $hash, '203.0.113.9'));

        $late = $this->store->create($this->owner, 'Desktop', 'read', 30, [$this->codex]);
        $this->now += 600;
        self::assertNull($this->store->connect($late['code'], $hash, null));
    }

    public function testVerifyRefusesUnknownIdsAndSecretsAndNamesTheStateOfGenuineKeys(): void
    {
        [$id, $key] = $this->connected('Laptop', 30);
        self::assertNull($this->store->verify('kbkey_' . ($id + 1) . '_' . substr($key, -64)));
        self::assertNull($this->store->verify('kbkey_' . $id . '_' . str_repeat('0', 64)));
        self::assertNull($this->store->verify('kbmcp_' . $id . '_' . substr($key, -64)));
        $waiting = $this->store->create($this->owner, 'Waiting', 'read', 30, [$this->codex]);
        self::assertNull($this->store->verify('kbkey_' . $waiting['id'] . '_' . str_repeat('0', 64)));

        $this->now += 30 * self::DAY;
        self::assertSame('expired', $this->store->verify($key)['state']);
        self::assertFalse($this->store->finish($key));
        self::assertTrue($this->store->revoke($id, $this->owner));
        self::assertSame('revoked', $this->store->verify($key)['state']);
        self::assertFalse($this->store->revoke($id, $this->owner));
    }

    public function testARenewalTakesOverOnlyWhenFinishedAndLeavesTheOldKeyOneDay(): void
    {
        [$id, $old] = $this->connected('Laptop', 90);
        $this->now += 10 * self::DAY;
        [$newId, $new] = $this->connected('Laptop', 90, $id, finish: false);
        self::assertSame('active', $this->store->verify($old)['state']);
        self::assertSame(self::START + 90 * self::DAY, $this->store->verify($old)['expires_at']);

        self::assertTrue($this->store->finish($old));
        self::assertSame('unfinished', $this->store->verify($new)['state']);

        self::assertTrue($this->store->finish($new));
        $stops = $this->now + self::DAY;
        self::assertSame($stops, $this->store->verify($old)['expires_at']);
        $this->now += 3600;
        self::assertTrue($this->store->finish($new));
        self::assertSame($stops, $this->store->verify($old)['expires_at']);

        // The old key is already replaced, so a second renewal belongs to the new one.
        $this->refused('replaced', fn () => $this->store->create($this->owner, 'Laptop', 'write', 90, [$this->codex], $id));
        $this->now = $stops;
        self::assertSame('expired', $this->store->verify($old)['state']);
        self::assertSame('active', $this->store->verify($new)['state']);
        self::assertSame([$newId], array_column($this->store->machines($this->owner), 'id'));
    }

    public function testARenewalNeverExtendsTheOldKey(): void
    {
        [$id, $old] = $this->connected('Laptop', 30);
        $this->now += 30 * self::DAY - 60;
        $this->connected('Laptop', 90, $id);
        self::assertSame(self::START + 30 * self::DAY, $this->store->verify($old)['expires_at']);
    }

    public function testStartingAnotherRenewalCancelsTheUnfinishedOne(): void
    {
        [$id, $old] = $this->connected('Laptop', 90);
        $lost = $this->store->create($this->owner, 'Laptop', 'write', 90, [$this->codex], $id);
        [$secondId, $second] = $this->connected('Laptop', 90, $id, finish: false);
        self::assertNull($this->store->connect($lost['code'], hash('sha256', 'late'), null));

        // Asking for a new code on the unfinished renewal itself renews the same machine.
        [, $third] = $this->connected('Laptop', 90, $secondId);
        self::assertSame('revoked', $this->store->verify($second)['state']);
        self::assertSame('active', $this->store->verify($third)['state']);
        self::assertSame($this->now + self::DAY, $this->store->verify($old)['expires_at']);
    }

    public function testOnlyTheOwnersOwnKeysCanBeReplaced(): void
    {
        [$id] = $this->connected('Laptop', 90);
        $this->refused('replaced', fn () => $this->store->create($this->claude, 'Laptop', 'write', 90, [$this->codex], $id));
    }

    public function testRevokingAMachineStopsEveryKeyItMayHold(): void
    {
        [$id, $old] = $this->connected('Laptop', 90);
        [$newId, $new] = $this->connected('Laptop', 90, $id);
        [, $pending] = $this->connected('Laptop', 90, $newId, finish: false);
        [, $other] = $this->connected('Desktop', 90);

        self::assertFalse($this->store->revoke($newId, $this->claude));
        self::assertTrue($this->store->revoke($newId, null));
        foreach ([$old, $new, $pending] as $key) {
            self::assertSame('revoked', $this->store->verify($key)['state']);
        }
        self::assertSame('active', $this->store->verify($other)['state']);
    }

    /** A page opened before one or more renewals still names the machine by a key it has replaced since. */
    public function testRevokingAndEditingByAReplacedKeyReachTheWholeMachine(): void
    {
        [$first, $oldest] = $this->connected('Laptop', 90);
        [$second, $old] = $this->connected('Laptop', 90, $first);
        [$third, $present] = $this->connected('Laptop', 90, $second);
        [$fourth, $pending] = $this->connected('Laptop', 90, $third, finish: false);
        $this->now += 2 * self::DAY; // The first two have run out by now.

        self::assertTrue($this->store->update($first, $this->owner, 'Bench', [$this->claude]));
        foreach ([$first, $second, $third, $fourth] as $key) {
            self::assertSame([$this->claude => 'fixture.claude'], $this->store->agents($key), "key $key");
        }
        self::assertSame('Bench', $this->store->machines($this->owner)[0]['name']);

        self::assertTrue($this->store->revoke($second, $this->owner));
        foreach ([$oldest, $old, $present, $pending] as $key) {
            self::assertSame('revoked', $this->store->verify($key)['state']);
        }
        self::assertSame([], $this->store->machines($this->owner));
    }

    public function testCancellingARenewalLeavesTheMachineWorking(): void
    {
        [$id, $old] = $this->connected('Laptop', 90);
        [$pendingId, $pending] = $this->connected('Laptop', 90, $id, finish: false);
        self::assertTrue($this->store->revoke($pendingId, $this->owner));
        self::assertSame('revoked', $this->store->verify($pending)['state']);
        self::assertFalse($this->store->finish($pending));
        self::assertSame('active', $this->store->verify($old)['state']);
        self::assertNull($this->store->machines($this->owner)[0]['renewal']);
    }

    public function testEditingChangesTheNameAndAgentsOfEveryKeyTheMachineMayHold(): void
    {
        [$id, ] = $this->connected('Laptop', 90);
        [$newId, ] = $this->connected('Laptop', 90, $id);
        self::assertFalse($this->store->update($newId, $this->claude, 'Stolen', [$this->codex]));
        self::assertTrue($this->store->update($newId, $this->owner, ' Work laptop ', [$this->claude]));
        foreach ([$id, $newId] as $key) {
            self::assertFalse($this->store->covers($key, $this->codex));
            self::assertTrue($this->store->covers($key, $this->claude));
        }
        self::assertSame('Work laptop', $this->store->machines($this->owner)[0]['name']);
        $this->refused('at least one agent', fn () => $this->store->update($newId, $this->owner, 'Work laptop', []));
    }

    public function testMachinesListsOneRowPerMachineWithItsRenewalAndPreviousKey(): void
    {
        [$id] = $this->connected('Laptop', 90);
        [$newId] = $this->connected('Laptop', 90, $id);
        $renewal = $this->store->create($this->owner, 'Laptop', 'write', 90, [$this->codex], $newId);
        $desktop = $this->store->create($this->owner, 'Desktop', 'read', 30, [$this->codex, $this->claude]);
        $this->store->create($this->claude, 'Elsewhere', 'read', 30, [$this->codex]);

        [$first, $second] = $this->store->machines($this->owner);
        self::assertSame([$desktop['id'], 'waiting', null, null], [$first['id'], $first['state'], $first['renewal'], $first['previous']]);
        self::assertSame([$this->claude => 'fixture.claude', $this->codex => 'fixture.codex'], $first['agents']);
        self::assertSame([$newId, 'active'], [$second['id'], $second['state']]);
        self::assertSame([$renewal['id'], 'waiting'], [$second['renewal']['id'], $second['renewal']['state']]);
        self::assertSame([$id, 'active'], [$second['previous']['id'], $second['previous']['state']]);
        self::assertStringNotContainsString('hash', json_encode([$first, $second]));

        self::assertSame(['Elsewhere', 'Desktop', 'Laptop'], array_column($this->store->machines(null), 'name'));
        self::assertSame('owner', $this->store->machines(null)[1]['owner']);
        $this->now += 600;
        self::assertSame('lapsed', $this->store->machines($this->owner)[0]['state']);
    }

    public function testExpiringNamesMachinesFromTwoWeeksBeforeUntilTheyAreRenewed(): void
    {
        [$id] = $this->connected('Laptop', 30);
        $this->connected('Desktop', 90);
        $this->store->create($this->owner, 'Never connected', 'read', 1, [$this->codex]);
        $this->now += 16 * self::DAY - 1;
        self::assertSame([], $this->store->expiring($this->owner));
        ++$this->now;
        self::assertSame(['Laptop'], array_column($this->store->expiring($this->owner), 'name'));
        self::assertSame([], $this->store->expiring($this->claude));
        $this->now += 20 * self::DAY;
        self::assertSame(['Laptop'], array_column($this->store->expiring($this->owner), 'name'));
        $this->connected('Laptop', 90, $id);
        self::assertSame([], $this->store->expiring($this->owner));
    }

    public function testAnOwnerHasALimitedNumberOfMachines(): void
    {
        for ($i = 0; $i < MachineKeyStore::MAX_PER_OWNER; ++$i) {
            $last = $this->store->create($this->owner, "Machine $i", 'read', 30, [$this->codex]);
        }
        $this->refused('limit', fn () => $this->store->create($this->owner, 'One more', 'read', 30, [$this->codex]));
        $this->store->create($this->owner, 'New code', 'read', 30, [$this->codex], $last['id']);
        $this->store->create($this->claude, 'Someone else', 'read', 30, [$this->codex]);
    }

    public function testLastUseNeverMovesBackwards(): void
    {
        [$id] = $this->connected('Laptop', 30);
        $this->store->touch($id);
        $this->now -= 5;
        $this->store->touch($id);
        self::assertSame(self::START, $this->store->machines($this->owner)[0]['last_used_at']);
    }

    /** @return array{int, string} the key's id and the key */
    private function connected(string $name, int $days, ?int $replaces = null, bool $finish = true): array
    {
        $made = $this->store->create($this->owner, $name, 'write', $days, [$this->codex], $replaces);
        $secret = bin2hex(random_bytes(32));
        self::assertNotNull($this->store->connect($made['code'], hash('sha256', $secret), '203.0.113.7'));
        $key = 'kbkey_' . $made['id'] . '_' . $secret;
        if ($finish) {
            self::assertTrue($this->store->finish($key));
        }
        return [$made['id'], $key];
    }

    private function refused(string $reason, \Closure $call): void
    {
        try {
            $call();
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString($reason, $error->getMessage());
            return;
        }
        self::fail("Expected a refusal about: $reason");
    }
}
