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
        self::FAILED_IP => 30,
        self::FAILED_IP_USER => 10,
        self::MAX_BODY => 1_048_576,
        self::MAX_FILE => 1_048_576,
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
        $sql = 'INSERT INTO mcpserver_limit_windows (bucket, expires_at, hits) VALUES (?, ?, 1) ';
        $sql .= $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? 'ON DUPLICATE KEY UPDATE
                hits = CASE WHEN expires_at <= ? THEN 1 ELSE hits + 1 END,
                expires_at = CASE WHEN expires_at <= ? THEN VALUES(expires_at) ELSE expires_at END'
            : 'ON CONFLICT (bucket) DO UPDATE SET
                hits = CASE WHEN mcpserver_limit_windows.expires_at <= ? THEN 1 ELSE mcpserver_limit_windows.hits + 1 END,
                expires_at = CASE WHEN mcpserver_limit_windows.expires_at <= ? THEN excluded.expires_at ELSE mcpserver_limit_windows.expires_at END';

        $pdo->beginTransaction();
        try {
            $pdo->prepare($sql)->execute([$bucket, $now + $window, $now, $now]);
            $query = $pdo->prepare('SELECT hits, expires_at FROM mcpserver_limit_windows WHERE bucket = ?');
            $query->execute([$bucket]);
            [$hits, $expires] = $query->fetch(PDO::FETCH_NUM);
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

    private function violate(string $reason, int $retryAfter): void
    {
        $this->violations[$reason] = true;
        $this->retryAfter = max($this->retryAfter, $retryAfter);
    }
}
