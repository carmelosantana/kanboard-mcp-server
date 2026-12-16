<?php

declare(strict_types=1);

namespace McpServerTests;

use InvalidArgumentException;
use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Plugin\McpServer\Auth\TokenStore;
use PHPUnit\Framework\TestCase;
use Pimple\Container;

require_once __DIR__ . '/KanboardFixture.php';

final class TokenStoreTest extends TestCase
{
    private Container $container;
    private TokenStore $store;
    private int $ownerId;
    private int $otherId;
    private int $now = 1800000000;

    protected function setUp(): void
    {
        $this->container = KanboardFixture::container();
        (new SchemaHandler($this->container))->loadSchema('McpServer');
        $this->ownerId = KanboardFixture::agent($this->container, 'token-owner', 'owner-core-token');
        $this->otherId = KanboardFixture::agent($this->container, 'other-user', 'other-core-token');
        $this->store = new TokenStore($this->container['db'], fn (): int => $this->now);
    }

    protected function tearDown(): void
    {
        KanboardFixture::release($this->container ?? null);
    }

    public function testIssuedTokenMatchesTheGrammarAndOnlyItsHashIsStored(): void
    {
        $issued = $this->store->issue($this->ownerId, 'laptop', 'write', null);
        self::assertIsInt($issued['id']);
        self::assertSame(1, preg_match('/\Akbmcp_([1-9][0-9]{0,9})_([0-9a-f]{64})\z/', $issued['token'], $matches));
        self::assertSame((string) $issued['id'], $matches[1]);
        self::assertLessThanOrEqual(2147483647, $issued['id']);
        self::assertTrue(TokenStore::looksLike($issued['token']));
        self::assertTrue(TokenStore::looksLike('kbmcp_invalid'));
        self::assertFalse(TokenStore::looksLike('owner-core-token'));

        $row = $this->container['db']->table('mcpserver_tokens')->eq('id', $issued['id'])->findOne();
        self::assertSame(hash('sha256', $matches[2]), $row['token_hash']);
        foreach ($row as $value) {
            self::assertStringNotContainsString($matches[2], (string) $value);
        }
    }

    public function testVerifyAcceptsTheTokenAndRecordsLastUse(): void
    {
        $issued = $this->store->issue($this->ownerId, 'laptop', 'write', null);
        $row = $this->container['db']->table('mcpserver_tokens')->eq('id', $issued['id']);
        self::assertNull($row->findOne()['last_used_at']);

        $this->now += 60;
        self::assertSame(['id' => $issued['id'], 'scope' => 'write'], $this->store->verify($this->ownerId, $issued['token']));
        self::assertSame($this->now, (int) $row->findOne()['last_used_at']);
    }

    public function testVerifyRefusesWrongSecretUnknownIdOtherUserAndMalformed(): void
    {
        $issued = $this->store->issue($this->ownerId, 'laptop', 'read', null);
        $token = $issued['token'];
        $secret = explode('_', $token)[2];
        $prefix = 'kbmcp_' . $issued['id'] . '_';
        $flipped = ($secret[0] === '0' ? '1' : '0') . substr($secret, 1);
        self::assertNull($this->store->verify($this->ownerId, $prefix . $flipped));
        self::assertNull($this->store->verify($this->ownerId, 'kbmcp_' . ($issued['id'] + 1) . '_' . $secret));
        self::assertNull($this->store->verify($this->otherId, $token));

        $malformed = [
            $prefix . 'A' . substr($secret, 1),
            $prefix . substr($secret, 1),
            'kbmcp_0_' . $secret,
            'kbmcp_2147483648_' . $secret,
            'kbmcp_0' . $issued['id'] . '_' . $secret,
            $token . "\n",
        ];
        foreach ($malformed as $invalid) {
            self::assertNull(TokenStore::parse($invalid));
            self::assertNull($this->store->verify($this->ownerId, $invalid));
        }
        self::assertSame([2147483647, $secret], TokenStore::parse('kbmcp_2147483647_' . $secret));
        self::assertNull($this->store->forUser($this->ownerId)[0]['last_used_at']);
    }

    public function testParseRefusesATokenWithTheWrongPrefix(): void
    {
        $secret = str_repeat('a', 64);
        self::assertNull(TokenStore::parse('kbmcp-1_' . $secret));
        self::assertNull(TokenStore::parse('KBMCP_1_' . $secret));
    }

    public function testExpiredTokenIsRefused(): void
    {
        $issued = $this->store->issue($this->ownerId, 'laptop', 'read', $this->now + 10);
        $this->now += 9;
        self::assertSame(['id' => $issued['id'], 'scope' => 'read'], $this->store->verify($this->ownerId, $issued['token']));
        ++$this->now;
        self::assertNull($this->store->verify($this->ownerId, $issued['token']));
    }

    /** @dataProvider invalidIssueValues */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidIssueValues')]
    public function testIssueValidatesNameScopeAndExpiry(string $name, string $scope, ?int $expiryOffset): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->store->issue($this->ownerId, $name, $scope, $expiryOffset === null ? null : $this->now + $expiryOffset);
    }

    public static function invalidIssueValues(): array
    {
        return [
            'empty name' => ['', 'read', null],
            'whitespace name' => [" \t\n", 'read', null],
            'Unicode whitespace name' => ["\u{00A0}", 'read', null],
            '65-byte name' => [str_repeat('é', 32) . 'a', 'read', null],
            'invalid UTF-8 name' => ["\xff", 'read', null],
            'NUL in name' => ["lap\0top", 'read', null],
            'invalid scope' => ['laptop', 'admin', null],
            'past expiry' => ['laptop', 'read', -1],
            'expiry at current time' => ['laptop', 'read', 0],
        ];
    }

    public function testIssueKeepsA64CharacterNameTrimmed(): void
    {
        $name = str_repeat('a', 64);
        $this->store->issue($this->ownerId, " \t" . $name . "\n ", 'read', null);
        self::assertSame($name, $this->store->forUser($this->ownerId)[0]['name']);
    }

    public function testIssueRefusesPastThePerUserCap(): void
    {
        for ($i = 1; $i <= 25; ++$i) {
            $this->store->issue($this->ownerId, 'token ' . $i, 'read', null);
        }
        self::assertCount(25, $this->store->forUser($this->ownerId));
        $this->store->issue($this->otherId, 'laptop', 'read', null);
        self::assertCount(1, $this->store->forUser($this->otherId));
        $this->expectException(InvalidArgumentException::class);
        $this->store->issue($this->ownerId, 'one more', 'read', null);
    }

    public function testListsOmitTheHashAndRevokeHonoursOwnership(): void
    {
        $ownerToken = $this->store->issue($this->ownerId, 'laptop', 'write', null);
        $otherToken = $this->store->issue($this->otherId, 'server', 'read', null);
        $ownerRows = $this->store->forUser($this->ownerId);
        self::assertCount(1, $ownerRows);
        self::assertSame($ownerToken['id'], (int) $ownerRows[0]['id']);
        self::assertArrayNotHasKey('token_hash', $ownerRows[0]);

        $rows = $this->store->all();
        self::assertCount(2, $rows);
        foreach ($rows as $row) {
            self::assertArrayNotHasKey('token_hash', $row);
        }
        self::assertEquals(
            [$ownerToken['id'] => 'token-owner', $otherToken['id'] => 'other-user'],
            array_column($rows, 'username', 'id'),
        );

        self::assertFalse($this->store->revoke($ownerToken['id'], $this->otherId));
        self::assertCount(1, $this->store->forUser($this->ownerId));
        self::assertTrue($this->store->revoke($ownerToken['id'], $this->ownerId));
        self::assertNull($this->store->verify($this->ownerId, $ownerToken['token']));
        self::assertTrue($this->store->revoke($otherToken['id'], null));
        self::assertSame([], $this->store->all());
        self::assertFalse($this->store->revoke($otherToken['id'], null));
    }

    public function testAllReturnsTheNewestRowsUpToTheLimit(): void
    {
        $this->store->issue($this->ownerId, 'Oldest', 'read', null);
        $second = $this->store->issue($this->otherId, 'Second', 'write', null);
        $newest = $this->store->issue($this->ownerId, 'Newest', 'read', null);

        self::assertSame(
            [$newest['id'], $second['id']],
            array_map('intval', array_column($this->store->all(2), 'id')),
        );
        self::assertSame(3, $this->store->count());
    }

    public function testDeletingTheUserDeletesItsTokens(): void
    {
        $this->store->issue($this->ownerId, 'laptop', 'write', null);
        self::assertTrue($this->container['userModel']->remove($this->ownerId));
        self::assertSame([], $this->store->forUser($this->ownerId));
    }

    public function testNonceIsSingleUseBoundToItsUserAndExpires(): void
    {
        $nonce = $this->store->issueNonce($this->ownerId);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $nonce);
        self::assertFalse($this->store->consumeNonce($this->otherId, $nonce));
        self::assertTrue($this->store->consumeNonce($this->ownerId, $nonce));
        self::assertFalse($this->store->consumeNonce($this->ownerId, $nonce));

        $first = $this->store->issueNonce($this->ownerId);
        $second = $this->store->issueNonce($this->ownerId);
        self::assertFalse($this->store->consumeNonce($this->ownerId, $first));
        self::assertTrue($this->store->consumeNonce($this->ownerId, $second));

        $stale = $this->store->issueNonce($this->ownerId);
        $this->now += TokenStore::NONCE_TTL;
        self::assertFalse($this->store->consumeNonce($this->ownerId, $stale));
        self::assertFalse($this->store->consumeNonce($this->ownerId, ''));
    }

    public function testDeletedTokenIdsAreNeverReused(): void
    {
        $first = $this->store->issue($this->ownerId, 'one', 'read', null);
        self::assertTrue($this->store->revoke($first['id'], null));
        $second = $this->store->issue($this->ownerId, 'two', 'read', null);
        self::assertGreaterThan($first['id'], $second['id']);
    }
}
