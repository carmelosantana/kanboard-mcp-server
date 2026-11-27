<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Ops;

use Kanboard\Model\ConfigModel;
use PDO;
use PDOStatement;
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
        self::FAILED_IP => 30,
        self::FAILED_IP_USER => 10,
        self::MAX_BODY => 1_048_576,
        self::MAX_FILE => 1_048_576,
    ];

    private const SAMPLE_RETENTION = 86400;
    private const SAMPLE_PREFIXES = [
        self::USER => 'user:',
        self::UNAUTH_IP => 'unauth-ip:',
        self::FAILED_IP => 'failed-ip:',
        self::FAILED_IP_USER => 'failed-ip-user:',
        self::MAX_BODY => 'body:',
    ];

    private readonly array $settings;
    private array $violations = [];
    private int $retryAfter = 0;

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
        $bodySizes = $pdo->prepare(
            'SELECT bucket, hits FROM mcpserver_limit_windows WHERE expires_at > ? AND bucket LIKE ?',
        );
        $now = time();
        $recommendations = [];
        foreach (self::SAMPLE_PREFIXES as $setting => $prefix) {
            $frequencies = [];
            if ($setting === self::MAX_BODY) {
                $bodySizes->execute([$now, $prefix . '%']);
                while ([$bucket, $hits] = $bodySizes->fetch(PDO::FETCH_NUM)) {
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

    public function claimUnauthenticated(?string $ip, bool $failed, ?string $username): void
    {
        $ip ??= '';
        $this->charge(self::UNAUTH_IP, 60, $ip);
        if ($failed) {
            foreach (self::failedAuthBuckets($ip, $username) as $setting => $identity) {
                $this->charge($setting, 900, $identity);
            }
        }
    }

    public function checkFailedAuth(?string $ip, string $username): void
    {
        $now = time();
        $query = $this->db->getConnection()->prepare(
            'SELECT expires_at FROM mcpserver_limit_windows WHERE bucket = ? AND expires_at > ? AND hits >= ?',
        );
        foreach (self::failedAuthBuckets($ip ?? '', $username) as $setting => $identity) {
            $query->execute([self::bucket($setting, $identity), $now, $this->settings[$setting]]);
            $expires = $query->fetchColumn();
            $query->closeCursor();
            if ($expires !== false) {
                $this->violate(self::reason($setting), (int) $expires - $now);
            }
        }
    }

    private static function failedAuthBuckets(string $ip, ?string $username): array
    {
        $buckets = [self::FAILED_IP => $ip];
        if ($username !== null) {
            $buckets[self::FAILED_IP_USER] = $ip . "\0" . strtolower($username);
        }
        return $buckets;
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
        if ($bytes > 0) {
            // Count sizes by hour to retain a histogram without a row per request.
            $now = time();
            $hour = intdiv($now, 3600);
            $bucket = self::SAMPLE_PREFIXES[self::MAX_BODY] . $bytes . ':' . $hour;
            $expires = ($hour + 1) * 3600 + self::SAMPLE_RETENTION;
            $this->bucketIncrement($this->db->getConnection())->execute([$bucket, $expires, $now, $now]);
        }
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
        return $this->enforces() ? $this->retryAfter : 0;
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
        $bucket = self::bucket($setting, $identity);
        $pdo = $this->db->getConnection();
        $pdo->prepare('DELETE FROM mcpserver_limit_windows WHERE expires_at <= ?')->execute([$now]);

        // Keep the increment and read under the same write lock. Release it before
        // dispatching a tool, which may open a transaction of its own.
        $pdo->beginTransaction();
        try {
            $increment = $this->bucketIncrement($pdo);
            $increment->execute([$bucket, $now + $window, $now, $now]);
            $query = $pdo->prepare('SELECT hits, expires_at FROM mcpserver_limit_windows WHERE bucket = ?');
            $query->execute([$bucket]);
            [$hits, $expires] = $query->fetch(PDO::FETCH_NUM);
            $query->closeCursor();

            // Preserve each charged window as one sample. The prefix separates
            // observations from enforcement buckets, and the identity stays hashed.
            $sample = self::SAMPLE_PREFIXES[$setting] . substr(hash('sha256', $bucket . ':' . $expires), 0, 48);
            $increment->execute([$sample, $expires + self::SAMPLE_RETENTION, $now, $now]);
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }

        if ($hits > $this->settings[$setting]) {
            $this->violate(self::reason($setting), $expires - $now);
        }
    }

    private function bucketIncrement(PDO $pdo): PDOStatement
    {
        $sql = 'INSERT INTO mcpserver_limit_windows (bucket, expires_at, hits) VALUES (?, ?, 1) ';
        $sql .= $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? 'ON DUPLICATE KEY UPDATE
                hits = CASE WHEN expires_at <= ? THEN 1 ELSE hits + 1 END,
                expires_at = CASE WHEN expires_at <= ? THEN VALUES(expires_at) ELSE expires_at END'
            : 'ON CONFLICT (bucket) DO UPDATE SET
                hits = CASE WHEN mcpserver_limit_windows.expires_at <= ? THEN 1 ELSE mcpserver_limit_windows.hits + 1 END,
                expires_at = CASE WHEN mcpserver_limit_windows.expires_at <= ? THEN excluded.expires_at ELSE mcpserver_limit_windows.expires_at END';
        return $pdo->prepare($sql);
    }

    private function violate(string $reason, int $retryAfter): void
    {
        $this->violations[$reason] = true;
        $this->retryAfter = max($this->retryAfter, $retryAfter);
    }
}
