<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Auth;

use Closure;
use InvalidArgumentException;
use PDO;
use PicoDb\Database;
use RuntimeException;
use SensitiveParameter;
use Throwable;

final class TokenStore
{
    public const PREFIX = 'kbmcp_';
    public const TABLE = 'mcpserver_tokens';
    public const MAX_PER_USER = 25;
    public const ADMIN_LIST_LIMIT = 200;
    public const NAME_MAX = 64;
    public const SCOPES = ['read', 'write'];
    public const NONCE_TABLE = 'mcpserver_token_nonces';
    public const NONCE_TTL = 3600;

    private const MAX_ID = 2147483647;
    private const METADATA_COLUMNS = ['id', 'user_id', 'name', 'scope', 'created_at', 'expires_at', 'last_used_at'];

    private readonly Closure $clock;

    public function __construct(private readonly Database $db, ?Closure $clock = null)
    {
        $this->clock = $clock ?? time(...);
    }

    /** @return array{int, string}|null */
    public static function parse(#[SensitiveParameter] string $token): ?array
    {
        if (!preg_match('/\Akbmcp_([1-9][0-9]{0,9})_([0-9a-f]{64})\z/', $token, $matches) || $matches[1] > self::MAX_ID) {
            return null;
        }
        return [(int) $matches[1], $matches[2]];
    }

    /** The trimmed name of a token or a machine. */
    public static function validName(string $name): string
    {
        if (!mb_check_encoding($name, 'UTF-8') || str_contains($name, "\0")) {
            throw new InvalidArgumentException('Token name must be valid UTF-8 without NUL bytes.');
        }
        $name = mb_trim($name, null, 'UTF-8');
        if ($name === '' || strlen($name) > self::NAME_MAX) {
            throw new InvalidArgumentException('Token name must be between 1 and 64 bytes.');
        }
        return $name;
    }

    /** @return array{id: int, token: string} */
    public function issue(int $userId, string $name, string $scope, ?int $expiresAt): array
    {
        $name = self::validName($name);
        if (!in_array($scope, self::SCOPES, true)) {
            throw new InvalidArgumentException('Invalid token scope.');
        }
        $now = ($this->clock)();
        if ($expiresAt !== null && $expiresAt <= $now) {
            throw new InvalidArgumentException('Token expiry must be in the future.');
        }

        $pdo = $this->db->getConnection();
        $pdo->beginTransaction();
        try {
            self::lockUser($pdo, $userId);
            if ($this->db->table(self::TABLE)->eq('user_id', $userId)->count() >= self::MAX_PER_USER) {
                throw new InvalidArgumentException('The user has reached the 25-token limit.');
            }

            $secret = bin2hex(random_bytes(32));
            // Bind the hash directly so it stays outside PicoDb's parameter log.
            $insert = $pdo->prepare(
                'INSERT INTO ' . self::TABLE . ' (user_id, name, token_hash, scope, created_at, expires_at)
                 VALUES (?, ?, ?, ?, ?, ?)',
            );
            $insert->execute([$userId, $name, hash('sha256', $secret), $scope, $now, $expiresAt]);
            $id = $this->db->getLastId();
            if ($id < 1 || $id > self::MAX_ID) {
                throw new RuntimeException('The token ID is outside the supported range.');
            }
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }

        return ['id' => $id, 'token' => self::PREFIX . $id . '_' . $secret];
    }

    /** @return array{id: int, scope: string}|null */
    public function verify(int $userId, #[SensitiveParameter] string $token): ?array
    {
        $parsed = self::parse($token);
        if ($parsed === null) {
            return null;
        }
        [$id, $secret] = $parsed;
        $row = $this->db->table(self::TABLE)->columns('user_id', 'token_hash', 'scope', 'expires_at')->eq('id', $id)->findOne();
        $hash = hash('sha256', $secret);
        $matches = hash_equals($row['token_hash'] ?? str_repeat('0', 64), $hash);
        $now = ($this->clock)();
        if (!$matches || $row === null || (int) $row['user_id'] !== $userId
            || ($row['expires_at'] !== null && $row['expires_at'] <= $now)) {
            return null;
        }

        // Guard against a deleted ID being reused and overlapping requests moving last use backwards.
        $update = $this->db->getConnection()->prepare(
            'UPDATE ' . self::TABLE . ' SET last_used_at = ? WHERE id = ? AND token_hash = ?
             AND (last_used_at IS NULL OR last_used_at < ?)',
        );
        $update->execute([$now, $id, $hash, $now]);

        return ['id' => $id, 'scope' => $row['scope']];
    }

    public function forUser(int $userId): array
    {
        return $this->db->table(self::TABLE)
            ->columns(...self::METADATA_COLUMNS)
            ->eq('user_id', $userId)
            ->desc('id')
            ->findAll();
    }

    public function all(int $limit = self::ADMIN_LIST_LIMIT): array
    {
        return $this->db->table(self::TABLE)
            ->columns(...[...self::METADATA_COLUMNS, 'users.username'])
            ->join('users', 'id', 'user_id')
            ->desc(self::TABLE . '.id')
            ->limit($limit)
            ->findAll();
    }

    public function count(): int
    {
        return $this->db->table(self::TABLE)->count();
    }

    public function revoke(int $id, ?int $ownerId): bool
    {
        $query = $this->db->table(self::TABLE)->eq('id', $id);
        if ($ownerId !== null) {
            $query->eq('user_id', $ownerId);
        }
        return $query->remove();
    }

    /** A fresh create-form nonce for the user; it replaces the user's previous one. */
    public function issueNonce(int $userId): string
    {
        $nonce = bin2hex(random_bytes(16));
        $pdo = $this->db->getConnection();
        $pdo->beginTransaction();
        try {
            // Two page loads at once would otherwise both delete, then collide on the user_id key.
            self::lockUser($pdo, $userId);
            $pdo->prepare('DELETE FROM ' . self::NONCE_TABLE . ' WHERE user_id = ?')->execute([$userId]);
            $pdo->prepare('INSERT INTO ' . self::NONCE_TABLE . ' (user_id, nonce_hash, expires_at) VALUES (?, ?, ?)')
                ->execute([$userId, hash('sha256', $nonce), ($this->clock)() + self::NONCE_TTL]);
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
        return $nonce;
    }

    /** Consumes the nonce atomically: of two concurrent requests with the same nonce, only one deletes the row. */
    public function consumeNonce(int $userId, #[SensitiveParameter] string $nonce): bool
    {
        if (preg_match('/\A[0-9a-f]{32}\z/', $nonce) !== 1) {
            return false;
        }
        $delete = $this->db->getConnection()->prepare(
            'DELETE FROM ' . self::NONCE_TABLE . ' WHERE user_id = ? AND nonce_hash = ? AND expires_at > ?',
        );
        $delete->execute([$userId, hash('sha256', $nonce), ($this->clock)()]);
        return $delete->rowCount() === 1;
    }

    /** Serializes a user's token, machine key and nonce writes: SQLite's writer lock, or the owner's row lock elsewhere. */
    public static function lockUser(PDO $pdo, int $userId): void
    {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $pdo->exec('UPDATE ' . self::TABLE . ' SET last_used_at = last_used_at WHERE 0');
            return;
        }
        $lock = $pdo->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE');
        $lock->execute([$userId]);
        $lock->closeCursor();
    }
}
