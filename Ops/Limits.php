<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Ops;

use Kanboard\Model\ConfigModel;
use PDO;
use PicoDb\Database;
use Throwable;

final class Limits
{
    public const MODE = 'mcpserver_limits_mode';
    public const USER = 'mcpserver_limit_user_per_min';
    public const UNAUTH_IP = 'mcpserver_limit_unauth_ip_per_min';
    public const FAILED_IP = 'mcpserver_limit_failed_auth_ip_per_15min';
    public const FAILED_IP_USER = 'mcpserver_limit_failed_auth_ip_user_per_15min';
    public const MAX_BODY = 'mcpserver_max_body_bytes';
    public const MAX_FILE = 'mcpserver_max_file_bytes';

    public const DEFAULTS = [
        self::MODE => 'observe',
        self::USER => 120,
        self::UNAUTH_IP => 60,
        // Failed-auth limits always refuse, whatever the mode, and sit below Kanboard's BRUTEFORCE_LOCKDOWN (6).
        self::FAILED_IP => 5,
        self::FAILED_IP_USER => 3,
        self::MAX_BODY => 1_048_576,
        self::MAX_FILE => 1_048_576,
    ];

    private const SAMPLE_PREFIXES = [
        self::USER => 'user:',
        self::UNAUTH_IP => 'unauth-ip:',
        self::FAILED_IP => 'failed-ip:',
        self::FAILED_IP_USER => 'failed-ip-user:',
        self::MAX_BODY => Metrics::BODY_SIZE_PREFIX,
        self::MAX_FILE => Metrics::FILE_SIZE_PREFIX,
    ];

    /** Token attempts being verified at once per bucket: generous for parallel agents, a bound on a burst. */
    public const IN_FLIGHT_IP_USER = 8;
    public const IN_FLIGHT_IP = 16;
    private const IN_FLIGHT = [self::FAILED_IP_USER => self::IN_FLIGHT_IP_USER, self::FAILED_IP => self::IN_FLIGHT_IP];
    /** Seconds before a reservation whose request never finished stops holding a slot. */
    public const RESERVATION_TTL = 30;

    private readonly array $settings;
    private array $violations = [];
    private int $retryAfter = 0;
    /** Failed-auth refusals: enforced in observe mode too, since bearer failures no longer lock accounts. */
    private int $authRetryAfter = 0;

    public function __construct(private readonly Database $db, ConfigModel $config)
    {
        $this->settings = self::settings($config);
    }

    public static function settings(ConfigModel $config): array
    {
        $settings = [];
        foreach (self::DEFAULTS as $key => $default) {
            $saved = $config->get($key, $default);
            $settings[$key] = self::validValue($key, $saved) ?? $default;
        }
        return $settings;
    }

    public static function validValue(string $key, mixed $value): int|string|null
    {
        if ($key === self::MODE) {
            return in_array($value, ['observe', 'enforce'], true) ? $value : null;
        }
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2_147_483_647]]);
        return $number === false ? null : $number;
    }

    /** @param array<int, int> $frequencies Sample value to observation count. */
    public static function recommend(array $frequencies): ?int
    {
        unset($frequencies[0]);
        $count = array_sum($frequencies);
        $rank = $count - intdiv($count, 100); // Nearest-rank p99.
        ksort($frequencies, SORT_NUMERIC);
        foreach ($frequencies as $value => $frequency) {
            $rank -= $frequency;
            if ($rank <= 0) {
                return (int) min(ceil($value * 3 / 10) * 10, 2_147_483_640);
            }
        }
        return null;
    }

    /** @return array<string, int> Recommendations for limits with observations. */
    public function recommendations(): array
    {
        $pdo = $this->db->getConnection();
        $rates = $pdo->prepare(
            'SELECT hits, COUNT(*) FROM mcpserver_limit_windows WHERE expires_at > ? AND bucket LIKE ? GROUP BY hits',
        );
        $sizes = $pdo->prepare(
            'SELECT bucket, hits FROM mcpserver_limit_windows WHERE expires_at > ? AND bucket LIKE ?',
        );
        $now = time();
        $recommendations = [];
        foreach (self::SAMPLE_PREFIXES as $setting => $prefix) {
            $frequencies = [];
            if ($setting === self::MAX_BODY || $setting === self::MAX_FILE) {
                $sizes->execute([$now, $prefix . '%']);
                // fetch() ends with false; destructuring it warns in PHP 8.5.
                while (($row = $sizes->fetch(PDO::FETCH_NUM)) !== false) {
                    [$bucket, $hits] = $row;
                    [, $size] = explode(':', $bucket, 3);
                    $frequencies[$size] = ($frequencies[$size] ?? 0) + (int) $hits;
                }
            } else {
                $rates->execute([$now, $prefix . '%']);
                $frequencies = $rates->fetchAll(PDO::FETCH_KEY_PAIR);
            }
            $recommended = self::recommend($frequencies);
            if ($recommended !== null) {
                $recommendations[$setting] = $recommended;
            }
        }
        return $recommendations;
    }

    public function claimUser(int $userId): void
    {
        $this->charge(self::USER, 60, (string) $userId);
    }

    /** Charges an unauthenticated request; $failed charges the failed-auth buckets for one not reserved already. */
    public function claimUnauthenticated(?string $ip, bool $failed, ?string $username): void
    {
        $ip ??= '';
        $this->charge(self::UNAUTH_IP, 60, $ip);
        if ($failed) {
            foreach ($this->failedAuthBuckets($ip, $username) as $setting => $identity) {
                $this->charge($setting, 900, $identity);
            }
        }
    }

    /**
     * Reserves one token attempt in the IP and IP+username buckets before the token is checked. Under one write
     * lock per bucket (an upsert that also resets a lapsed window), it refuses when committed failures have
     * reached the limit or IN_FLIGHT_* attempts are already being verified, and otherwise records a reservation.
     * A parallel burst therefore cannot all be verified against stale counts, while parallel valid calls are
     * never refused for one another. Returns null when refused (and sets retryAfter()); otherwise a handle for
     * failAuth() (bad token) or releaseAuth() (valid token). A crashed request's reservation lapses after
     * RESERVATION_TTL seconds.
     */
    public function reserveAuth(?string $ip, string $username): ?array
    {
        $now = time();
        $buckets = $this->failedAuthBuckets($ip ?? '', $username);
        $pdo = $this->db->getConnection();
        $retryAfter = 0;
        $handle = ['buckets' => $buckets, 'ids' => []];
        $this->atomic(function () use ($pdo, $buckets, $now, &$retryAfter, &$handle): void {
            $touch = self::bucketTouch($pdo);
            $read = $pdo->prepare('SELECT hits, expires_at FROM mcpserver_limit_windows WHERE bucket = ?');
            $lapse = $pdo->prepare('DELETE FROM mcpserver_auth_reservations WHERE bucket = ? AND expires_at <= ?');
            $count = $pdo->prepare('SELECT COUNT(*) FROM mcpserver_auth_reservations WHERE bucket = ?');
            foreach ($buckets as $setting => $identity) {
                $bucket = self::bucket($setting, $identity);
                $touch->execute([$bucket, $now + 900, $now, $now]);
                $read->execute([$bucket]);
                [$hits, $expires] = $read->fetch(PDO::FETCH_NUM);
                $read->closeCursor();
                if ((int) $hits >= $this->settings[$setting]) {
                    $retryAfter = max($retryAfter, (int) $expires - $now);
                }
                $lapse->execute([$bucket, $now]);
                $count->execute([$bucket]);
                $inFlight = (int) $count->fetchColumn();
                $count->closeCursor();
                if ($inFlight >= self::IN_FLIGHT[$setting]) {
                    $retryAfter = max($retryAfter, 1);
                }
            }
            if ($retryAfter > 0) {
                return;
            }
            $insert = $pdo->prepare('INSERT INTO mcpserver_auth_reservations (id, bucket, expires_at) VALUES (?, ?, ?)');
            foreach ($buckets as $setting => $identity) {
                $id = bin2hex(random_bytes(16));
                $insert->execute([$id, self::bucket($setting, $identity), $now + self::RESERVATION_TTL]);
                $handle['ids'][] = $id;
            }
        });
        if ($retryAfter > 0) {
            $this->authRetryAfter = max($this->authRetryAfter, $retryAfter);
            return null;
        }
        return $handle;
    }

    /** A bad token: commit the failure and end the reservation in one transaction. */
    public function failAuth(array $handle): void
    {
        $pdo = $this->db->getConnection();
        $this->atomic(function () use ($pdo, $handle): void {
            foreach ($handle['buckets'] as $setting => $identity) {
                $this->increment($pdo, $setting, 900, $identity, time());
            }
            $this->endReservations($pdo, $handle['ids']);
        });
    }

    /** A valid token: end the reservation without counting a failure. */
    public function releaseAuth(array $handle): void
    {
        $this->endReservations($this->db->getConnection(), $handle['ids']);
    }

    private function endReservations(PDO $pdo, array $ids): void
    {
        $delete = $pdo->prepare('DELETE FROM mcpserver_auth_reservations WHERE id = ?');
        foreach ($ids as $id) {
            $delete->execute([$id]);
        }
    }

    /** Creates or locks a bucket row without counting, resetting a lapsed window. */
    private static function bucketTouch(PDO $pdo): \PDOStatement
    {
        $sql = 'INSERT INTO mcpserver_limit_windows (bucket, expires_at, hits) VALUES (?, ?, 0) ';
        $sql .= $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? 'ON DUPLICATE KEY UPDATE
                hits = CASE WHEN expires_at <= ? THEN 0 ELSE hits END,
                expires_at = CASE WHEN expires_at <= ? THEN VALUES(expires_at) ELSE expires_at END'
            : 'ON CONFLICT (bucket) DO UPDATE SET
                hits = CASE WHEN mcpserver_limit_windows.expires_at <= ? THEN 0 ELSE mcpserver_limit_windows.hits END,
                expires_at = CASE WHEN mcpserver_limit_windows.expires_at <= ? THEN excluded.expires_at ELSE mcpserver_limit_windows.expires_at END';
        return $pdo->prepare($sql);
    }

    private function atomic(callable $write): void
    {
        $pdo = $this->db->getConnection();
        $pdo->beginTransaction();
        try {
            $write();
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
    }

    private function failedAuthBuckets(string $ip, ?string $username): array
    {
        $buckets = [self::FAILED_IP => $ip];
        if ($username !== null) {
            $buckets[self::FAILED_IP_USER] = $ip . "\0" . self::usernameKey($username);
        }
        return $buckets;
    }

    /**
     * One key per name however it is spelled, derived from the input alone so it never depends on whether an
     * account exists: accents stripped (NFKD minus combining marks, the way an accent-insensitive MySQL collation
     * matches), then NFKC and case folding. Names that are not usable credentials key on their bytes.
     */
    private static function usernameKey(string $username): string
    {
        if (!self::usable($username)) {
            return 'hex:' . bin2hex($username);
        }
        if (!class_exists(\Normalizer::class)) {
            return mb_strtolower($username, 'UTF-8');
        }
        $name = \Normalizer::normalize($username, \Normalizer::FORM_KD) ?: $username;
        $name = (string) preg_replace('/\p{Mn}+/u', '', $name);
        $name = \Normalizer::normalize($name, \Normalizer::FORM_KC) ?: $name;
        $name = mb_convert_case($name, MB_CASE_FOLD, 'UTF-8');
        return \Normalizer::normalize($name, \Normalizer::FORM_KC) ?: $name;
    }

    /** A credential the database can take: UTF-8 without NUL (Postgres rejects either in a text parameter). */
    public static function usable(string $credential): bool
    {
        return mb_check_encoding($credential, 'UTF-8') && !str_contains($credential, "\0");
    }

    private static function sample(string $setting, string $bucket, int $expires): string
    {
        return self::SAMPLE_PREFIXES[$setting] . substr(hash('sha256', $bucket . ':' . $expires), 0, 48);
    }

    private static function reason(string $setting): string
    {
        return substr($setting, strlen('mcpserver_limit_'));
    }

    private static function bucket(string $setting, string $identity): string
    {
        return hash('sha256', $setting . "\0" . $identity);
    }

    public function checkBody(int $bytes): void
    {
        (new Metrics($this->db))->recordBodySize($bytes);
        if ($bytes > $this->settings[self::MAX_BODY]) {
            $this->violations['max_body_bytes'] = true;
        }
    }

    public function maxBodyBytes(): int
    {
        return $this->enforces() ? $this->settings[self::MAX_BODY] : PHP_INT_MAX;
    }

    public function retryAfter(): int
    {
        return max($this->enforces() ? $this->retryAfter : 0, $this->authRetryAfter);
    }

    /** @return list<string> */
    public function wouldRefuse(): array
    {
        return $this->enforces() ? [] : array_keys($this->violations);
    }

    private function enforces(): bool
    {
        return $this->settings[self::MODE] === 'enforce';
    }

    private function charge(string $setting, int $window, string $identity): void
    {
        $now = time();
        $pdo = $this->db->getConnection();
        $pdo->prepare('DELETE FROM mcpserver_limit_windows WHERE expires_at <= ?')->execute([$now]);

        // Keep the increment and read under the same write lock. Release it before
        // dispatching a tool, which may open a transaction of its own.
        [$hits, $expires] = [0, 0];
        $this->atomic(function () use ($pdo, $setting, $window, $identity, $now, &$hits, &$expires): void {
            [$hits, $expires] = $this->increment($pdo, $setting, $window, $identity, $now);
        });

        if ($hits > $this->settings[$setting]) {
            if ($setting === self::FAILED_IP || $setting === self::FAILED_IP_USER) {
                $this->authRetryAfter = max($this->authRetryAfter, $expires - $now);
            } else {
                $this->violate(self::reason($setting), $expires - $now);
            }
        }
    }

    /** Increments a bucket and its sample inside the caller's transaction. @return array{int, int} hits, expires_at */
    private function increment(PDO $pdo, string $setting, int $window, string $identity, int $now): array
    {
        $bucket = self::bucket($setting, $identity);
        $increment = Metrics::limitBucketIncrement($pdo);
        $increment->execute([$bucket, $now + $window, $now, $now]);
        $query = $pdo->prepare('SELECT hits, expires_at FROM mcpserver_limit_windows WHERE bucket = ?');
        $query->execute([$bucket]);
        [$hits, $expires] = $query->fetch(PDO::FETCH_NUM);
        $query->closeCursor();

        // Preserve each charged window as one sample. The prefix separates
        // observations from enforcement buckets, and the identity stays hashed.
        $increment->execute([self::sample($setting, $bucket, (int) $expires), (int) $expires + Metrics::LIMIT_SAMPLE_RETENTION, $now, $now]);
        return [(int) $hits, (int) $expires];
    }

    private function violate(string $reason, int $retryAfter): void
    {
        $this->violations[$reason] = true;
        $this->retryAfter = max($this->retryAfter, $retryAfter);
    }
}
