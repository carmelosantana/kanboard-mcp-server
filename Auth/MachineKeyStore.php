<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Auth;

use Closure;
use InvalidArgumentException;
use PDO;
use PicoDb\Database;
use Random\Randomizer;
use SensitiveParameter;
use Throwable;

/**
 * One key per machine, covering the agents ticked for it. The owner gets a one-time setup code. The machine makes
 * the secret and sends its hash with that code, so the key itself never reaches Kanboard before its first use.
 */
final class MachineKeyStore
{
    public const PREFIX = 'kbkey_';
    public const TABLE = 'mcpserver_machine_keys';
    public const AGENT_TABLE = 'mcpserver_machine_key_agents';
    /** Letters and digits that cannot be mistaken for one another. */
    public const CODE_ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';
    public const CODE_LENGTH = 20;
    public const SETUP_TTL = 600;
    /** Seconds the old key keeps working once its renewal is finished. */
    public const OVERLAP = 86400;
    public const MAX_PER_OWNER = 25;
    /** Seconds before expiry from which the owner is told. */
    public const NOTICE = 14 * 86400;

    private const LIST_LIMIT = 500;
    private const MAX_ID = 2147483647;

    private readonly Closure $clock;

    public function __construct(private readonly Database $db, ?Closure $clock = null)
    {
        $this->clock = $clock ?? time(...);
    }

    /** @return array{int, string}|null */
    public static function parse(#[SensitiveParameter] string $key): ?array
    {
        if (!preg_match('/\Akbkey_([1-9][0-9]{0,9})_([0-9a-f]{64})\z/', $key, $matches) || $matches[1] > self::MAX_ID) {
            return null;
        }
        return [(int) $matches[1], $matches[2]];
    }

    /**
     * @param list<int> $agentIds agents the caller has checked the owner may use
     * @param ?int $replacesId the machine's present key: the new one takes over when finish() succeeds
     * @return array{id: int, code: string, setup_expires_at: int}
     */
    public function create(int $ownerId, string $name, string $scope, int $days, array $agentIds, ?int $replacesId = null): array
    {
        $name = TokenStore::validName($name);
        if (!in_array($scope, TokenStore::SCOPES, true) || $days < 1) {
            throw new InvalidArgumentException('Invalid machine key.');
        }
        $agentIds = self::agentIds($agentIds);
        $now = ($this->clock)();
        $code = (new Randomizer())->getBytesFromString(self::CODE_ALPHABET, self::CODE_LENGTH);

        return $this->atomic(function (PDO $pdo) use ($ownerId, $name, $scope, $days, $agentIds, $replacesId, $now, $code): array {
            TokenStore::lockUser($pdo, $ownerId);
            if ($replacesId !== null) {
                $replacesId = $this->clearForRenewal($pdo, $ownerId, $replacesId, $now);
            } elseif (count($this->machines($ownerId)) >= self::MAX_PER_OWNER) {
                throw new InvalidArgumentException('The owner has reached the 25-machine limit.');
            }
            // Hashes are bound directly so they stay outside PicoDb's parameter log.
            $pdo->prepare(
                'INSERT INTO ' . self::TABLE . ' (owner_user_id, name, scope, created_at, expires_at, setup_code_hash, setup_expires_at, replaces_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            )->execute([$ownerId, $name, $scope, $now, $now + $days * 86400, hash('sha256', $code), $now + self::SETUP_TTL, $replacesId]);
            $id = (int) $this->db->getLastId();
            $this->tick($pdo, $id, $agentIds);
            return ['id' => $id, 'code' => implode('-', str_split($code, 5)), 'setup_expires_at' => $now + self::SETUP_TTL];
        });
    }

    /** Claims a setup code for a machine that made its own secret. Null for a wrong, used, expired or cancelled code. */
    public function connect(#[SensitiveParameter] string $code, string $secretHash, ?string $ip): ?array
    {
        $code = strtoupper(str_replace([' ', '-'], '', $code));
        if (strlen($code) !== self::CODE_LENGTH || strspn($code, self::CODE_ALPHABET) !== self::CODE_LENGTH
            || preg_match('/\A[0-9a-f]{64}\z/', $secretHash) !== 1) {
            return null;
        }
        $now = ($this->clock)();
        $codeHash = hash('sha256', $code);
        $pdo = $this->db->getConnection();
        // One conditional update, so of two machines with the same code only one wins.
        $claim = $pdo->prepare(
            'UPDATE ' . self::TABLE . ' SET secret_hash = ?, connected_at = ?, connected_ip = ?
             WHERE setup_code_hash = ? AND secret_hash IS NULL AND setup_expires_at > ? AND revoked_at IS NULL',
        );
        $claim->execute([$secretHash, $now, $ip, $codeHash, $now]);

        $read = $pdo->prepare('SELECT * FROM ' . self::TABLE . ' WHERE setup_code_hash = ? AND secret_hash = ? AND revoked_at IS NULL');
        $read->execute([$codeHash, $secretHash]);
        $row = $read->fetch(PDO::FETCH_ASSOC);
        $read->closeCursor();
        return $row === false ? null : $this->visible($row);
    }

    /** The row of a genuine key with its state, or null for an unknown id or a wrong secret. */
    public function verify(#[SensitiveParameter] string $key): ?array
    {
        $parsed = self::parse($key);
        if ($parsed === null) {
            return null;
        }
        [$id, $secret] = $parsed;
        $row = $this->db->table(self::TABLE)->eq('id', $id)->findOne();
        $matches = hash_equals($row['secret_hash'] ?? str_repeat('0', 64), hash('sha256', $secret));
        return $matches && $row !== null ? $this->visible($row) : null;
    }

    /**
     * Marks the machine as set up. From then on a key it replaces has one more day, or less if it expires sooner.
     * Repeating it changes nothing. False unless the key is finished and working.
     */
    public function finish(#[SensitiveParameter] string $key): bool
    {
        $row = $this->verify($key);
        if ($row === null) {
            return false;
        }
        return $this->atomic(function (PDO $pdo) use ($key, $row): bool {
            TokenStore::lockUser($pdo, $row['owner_user_id']);
            $row = $this->verify($key);
            if (($row['state'] ?? null) !== 'unfinished') {
                return ($row['state'] ?? null) === 'active';
            }
            $now = ($this->clock)();
            $pdo->prepare('UPDATE ' . self::TABLE . ' SET finished_at = ?, setup_code_hash = NULL, setup_expires_at = NULL WHERE id = ?')
                ->execute([$now, $row['id']]);
            if ($row['replaces_id'] !== null) {
                $pdo->prepare('UPDATE ' . self::TABLE . ' SET expires_at = ? WHERE id = ? AND expires_at > ?')
                    ->execute([$now + self::OVERLAP, $row['replaces_id'], $now + self::OVERLAP]);
            }
            return true;
        });
    }

    /** Stops a machine at once, whichever of its keys is named: that covers replaced keys and a renewal under way. An unfinished key is only cancelled. */
    public function revoke(int $id, ?int $ownerId): bool
    {
        return $this->onMachine($id, $ownerId, function (PDO $pdo, array $ids): void {
            $revoke = $pdo->prepare('UPDATE ' . self::TABLE . ' SET revoked_at = ? WHERE id = ? AND revoked_at IS NULL');
            foreach ($ids as $key) {
                $revoke->execute([($this->clock)(), $key]);
            }
        });
    }

    /** Renames a machine and replaces its agents, on every key it may hold. @param list<int> $agentIds checked by the caller */
    public function update(int $id, int $ownerId, string $name, array $agentIds): bool
    {
        $name = TokenStore::validName($name);
        $agentIds = self::agentIds($agentIds);
        return $this->onMachine($id, $ownerId, function (PDO $pdo, array $ids) use ($name, $agentIds): void {
            $rename = $pdo->prepare('UPDATE ' . self::TABLE . ' SET name = ? WHERE id = ?');
            $untick = $pdo->prepare('DELETE FROM ' . self::AGENT_TABLE . ' WHERE key_id = ?');
            foreach ($ids as $key) {
                $rename->execute([$name, $key]);
                $untick->execute([$key]);
                $this->tick($pdo, $key, $agentIds);
            }
        });
    }

    /** Overlapping requests never move the last use backwards. */
    public function touch(int $id): void
    {
        $now = ($this->clock)();
        $this->db->getConnection()
            ->prepare('UPDATE ' . self::TABLE . ' SET last_used_at = ? WHERE id = ? AND (last_used_at IS NULL OR last_used_at < ?)')
            ->execute([$now, $id, $now]);
    }

    /**
     * One row per machine, newest first: its key, `agents`, the `renewal` under way and the `previous` key while
     * that still works. Revoked keys and keys that ran out after a renewal are left out.
     *
     * @param ?int $ownerId null for every owner
     */
    public function machines(?int $ownerId): array
    {
        $rows = $this->db->getConnection()->prepare(
            'SELECT k.*, u.username AS owner FROM ' . self::TABLE . ' k JOIN users u ON u.id = k.owner_user_id
             WHERE k.revoked_at IS NULL' . ($ownerId === null ? '' : ' AND k.owner_user_id = ?') . '
             AND (k.expires_at > ? OR NOT EXISTS (
                 SELECT 1 FROM ' . self::TABLE . ' s WHERE s.replaces_id = k.id AND s.finished_at IS NOT NULL))
             ORDER BY k.id DESC LIMIT ' . self::LIST_LIMIT,
        );
        $rows->execute([...($ownerId === null ? [] : [$ownerId]), ($this->clock)()]);
        $keys = [];
        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $row = $this->visible($row);
            $keys[$row['id']] = $row + ['agents' => [], 'renewal' => null, 'previous' => null];
        }
        if ($keys === []) {
            return [];
        }
        foreach ($this->db->table(self::AGENT_TABLE)->columns('key_id', 'users.id', 'users.username')
            ->join('users', 'id', 'agent_user_id')->in('key_id', array_keys($keys))->asc('users.username')->findAll() as $agent) {
            $keys[(int) $agent['key_id']]['agents'][(int) $agent['id']] = $agent['username'];
        }
        $part = [];
        foreach ($keys as $id => $key) {
            $replaced = $key['replaces_id'];
            if ($replaced === null || !isset($keys[$replaced])) {
                continue;
            }
            if ($key['finished_at'] === null) {
                $keys[$replaced]['renewal'] = $key;
                $part[$id] = true;
            } else {
                $keys[$id]['previous'] = $keys[$replaced];
                $part[$replaced] = true;
            }
        }
        return array_values(array_diff_key($keys, $part));
    }

    /** One of the owner's keys, whatever its state. */
    public function find(int $id, int $ownerId): ?array
    {
        $row = $this->db->table(self::TABLE)->eq('id', $id)->eq('owner_user_id', $ownerId)->findOne();
        return $row === null ? null : $this->visible($row);
    }

    /** Names for the audit log, revoked keys included. @param list<int> $ids @return array<int, string> */
    public function names(array $ids): array
    {
        return $ids === [] ? [] : array_column($this->db->table(self::TABLE)->columns('id', 'name')->in('id', $ids)->findAll(), 'name', 'id');
    }

    /** The owner's connected machines that stop within NOTICE, or have stopped, and were not renewed. */
    public function expiring(int $ownerId): array
    {
        $until = ($this->clock)() + self::NOTICE;
        return array_values(array_filter(
            $this->machines($ownerId),
            static fn (array $key): bool => $key['finished_at'] !== null && $key['expires_at'] <= $until,
        ));
    }

    public function covers(int $id, int $agentId): bool
    {
        return $this->db->table(self::AGENT_TABLE)->eq('key_id', $id)->eq('agent_user_id', $agentId)->exists();
    }

    /** @return array<int, string> usernames of the ticked agents by user id */
    public function agents(int $id): array
    {
        return array_column(
            $this->db->table(self::AGENT_TABLE)->columns('users.id', 'users.username')
                ->join('users', 'id', 'agent_user_id')->eq('key_id', $id)->asc('users.username')->findAll(),
            'username',
            'id',
        );
    }

    /** What a machine may learn about its own key. */
    public function describe(array $row): array
    {
        return [
            'id' => $row['id'],
            'name' => $row['name'],
            'scope' => $row['scope'],
            'expires_at' => $row['expires_at'],
            'finished' => $row['finished_at'] !== null,
            'agents' => array_values($this->agents($row['id'])),
        ];
    }

    /** Cancels what is unfinished for the machine and returns the key a new one replaces, if any was ever finished. */
    private function clearForRenewal(PDO $pdo, int $ownerId, int $id, int $now): ?int
    {
        $row = $this->db->table(self::TABLE)->eq('id', $id)->eq('owner_user_id', $ownerId)->isNull('revoked_at')->findOne();
        $replaces = $row !== null && $row['finished_at'] === null ? $row['replaces_id'] : $id;
        if ($row === null || ($replaces !== null
            && $this->db->table(self::TABLE)->eq('replaces_id', $replaces)->notNull('finished_at')->exists())) {
            throw new InvalidArgumentException('This machine key was replaced or revoked.');
        }
        $pdo->prepare('UPDATE ' . self::TABLE . ' SET revoked_at = ? WHERE (id = ? OR replaces_id = ?) AND finished_at IS NULL AND revoked_at IS NULL')
            ->execute([$now, $id, $replaces]);
        return $replaces === null ? null : (int) $replaces;
    }

    /** Runs $change under the owner's lock on every key the machine may hold. False when there is no such working entry. */
    private function onMachine(int $id, ?int $ownerId, Closure $change): bool
    {
        $owner = $this->db->table(self::TABLE)->eq('id', $id)->findOneColumn('owner_user_id');
        if (!$owner || ($ownerId !== null && (int) $owner !== $ownerId)) {
            return false;
        }
        return $this->atomic(function (PDO $pdo) use ($id, $owner, $change): bool {
            TokenStore::lockUser($pdo, (int) $owner);
            $row = $this->db->table(self::TABLE)->eq('id', $id)->isNull('revoked_at')->findOne();
            if ($row === null) {
                return false;
            }
            $ids = [$id];
            if ($row['finished_at'] !== null) {
                // The caller may name a key that was replaced since its page was opened. Start from the present one.
                while ($next = $this->db->table(self::TABLE)->eq('replaces_id', $id)->notNull('finished_at')->findOneColumn('id')) {
                    $id = $next;
                }
                $ids = $this->db->table(self::TABLE)->eq('replaces_id', $id)->isNull('finished_at')->findAllByColumn('id');
                for ($key = $id; $key; $key = $this->db->table(self::TABLE)->eq('id', $key)->findOneColumn('replaces_id')) {
                    $ids[] = $key;
                }
            }
            $change($pdo, array_map(intval(...), $ids));
            return true;
        });
    }

    private function state(array $row): string
    {
        $now = ($this->clock)();
        return match (true) {
            $row['revoked_at'] !== null => 'revoked',
            $row['expires_at'] <= $now => 'expired',
            $row['finished_at'] !== null => 'active',
            $row['secret_hash'] !== null => 'unfinished',
            $row['setup_expires_at'] <= $now => 'lapsed',
            default => 'waiting',
        };
    }

    /** A row with numbers as integers and its state, without the hashes. */
    private function visible(array $row): array
    {
        foreach (['id', 'owner_user_id', 'created_at', 'expires_at', 'setup_expires_at', 'connected_at', 'finished_at',
            'last_used_at', 'revoked_at', 'replaces_id'] as $column) {
            $row[$column] = $row[$column] === null ? null : (int) $row[$column];
        }
        $row['state'] = $this->state($row);
        unset($row['secret_hash'], $row['setup_code_hash']);
        return $row;
    }

    /** @return non-empty-list<int> */
    private static function agentIds(array $ids): array
    {
        $ids = array_values(array_unique(array_map(intval(...), $ids)));
        if ($ids === []) {
            throw new InvalidArgumentException('Choose at least one agent.');
        }
        return $ids;
    }

    private function tick(PDO $pdo, int $id, array $agentIds): void
    {
        $insert = $pdo->prepare('INSERT INTO ' . self::AGENT_TABLE . ' (key_id, agent_user_id) VALUES (?, ?)');
        foreach ($agentIds as $agentId) {
            $insert->execute([$id, $agentId]);
        }
    }

    private function atomic(Closure $write): mixed
    {
        $pdo = $this->db->getConnection();
        $pdo->beginTransaction();
        try {
            $result = $write($pdo);
            $pdo->commit();
            return $result;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
    }
}
