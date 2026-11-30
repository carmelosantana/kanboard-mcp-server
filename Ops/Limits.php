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
                while ([$bucket, $hits] = $sizes->fetch(PDO::FETCH_NUM)) {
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
     * Charges one authentication attempt to the IP and IP+username buckets before the token is checked, so a
     * parallel burst cannot all be verified against stale counts. Each charge increments and reads back under one
     * write lock. Returns false when either bucket is over its limit: refuse without checking the token.
     * A verified token gives its charge back with refundFailedAuth().
     */
    public function reserveFailedAuth(?string $ip, string $username): bool
    {
        foreach ($this->failedAuthBuckets($ip ?? '', $username) as $setting => $identity) {
            $this->charge($setting, 900, $identity);
        }
        if ($this->authRetryAfter > 0) {
            // A refused attempt tests no token, so it gives its charge back: the budget counts real guesses.
            $this->refundFailedAuth($ip, $username);
            return false;
        }
        return true;
    }

    public function refundFailedAuth(?string $ip, string $username): void
    {
        $pdo = $this->db->getConnection();
        $now = time();
        $expires = $pdo->prepare('SELECT expires_at FROM mcpserver_limit_windows WHERE bucket = ?');
        $refund = $pdo->prepare('UPDATE mcpserver_limit_windows SET hits = hits - 1 WHERE bucket = ? AND hits > 0 AND expires_at > ?');
        $pdo->beginTransaction();
        try {
            foreach ($this->failedAuthBuckets($ip ?? '', $username) as $setting => $identity) {
                $bucket = self::bucket($setting, $identity);
                $expires->execute([$bucket]);
                $until = $expires->fetchColumn();
                $expires->closeCursor();
                if ($until === false) {
                    continue;
                }
                $refund->execute([$bucket, $now]);
                $refund->execute([self::sample($setting, $bucket, (int) $until), $now]);
            }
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
            $buckets[self::FAILED_IP_USER] = $ip . "\0" . $this->usernameKey($username);
        }
        return $buckets;
    }

    /**
     * One key per account however the name is spelled: the stored name when the database matches it (MySQL's
     * collation matches case and accent variants), then NFKC and case folding. Unknown names fold the same way,
     * so the bucket never depends on whether the user exists, and neither does any response.
     */
    private function usernameKey(string $username): string
    {
        $stored = $this->db->table('users')->eq('username', $username)->findOneColumn('username');
        $name = is_string($stored) && $stored !== '' ? $stored : $username;
        if (!mb_check_encoding($name, 'UTF-8')) {
            return $name;
        }
        if (class_exists(\Normalizer::class)) {
            $name = \Normalizer::normalize($name, \Normalizer::FORM_KC) ?: $name;
            $name = mb_convert_case($name, MB_CASE_FOLD, 'UTF-8');
            return \Normalizer::normalize($name, \Normalizer::FORM_KC) ?: $name;
        }
        return mb_strtolower($name, 'UTF-8');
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
        $bucket = self::bucket($setting, $identity);
        $pdo = $this->db->getConnection();
        $pdo->prepare('DELETE FROM mcpserver_limit_windows WHERE expires_at <= ?')->execute([$now]);

        // Keep the increment and read under the same write lock. Release it before
        // dispatching a tool, which may open a transaction of its own.
        $pdo->beginTransaction();
        try {
            $increment = Metrics::limitBucketIncrement($pdo);
            $increment->execute([$bucket, $now + $window, $now, $now]);
            $query = $pdo->prepare('SELECT hits, expires_at FROM mcpserver_limit_windows WHERE bucket = ?');
            $query->execute([$bucket]);
            [$hits, $expires] = $query->fetch(PDO::FETCH_NUM);
            $query->closeCursor();

            // Preserve each charged window as one sample. The prefix separates
            // observations from enforcement buckets, and the identity stays hashed.
            $sample = self::sample($setting, $bucket, (int) $expires);
            $increment->execute([$sample, $expires + Metrics::LIMIT_SAMPLE_RETENTION, $now, $now]);
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }

        if ($hits > $this->settings[$setting]) {
            if ($setting === self::FAILED_IP || $setting === self::FAILED_IP_USER) {
                $this->authRetryAfter = max($this->authRetryAfter, $expires - $now);
            } else {
                $this->violate(self::reason($setting), $expires - $now);
            }
        }
    }

    private function violate(string $reason, int $retryAfter): void
    {
        $this->violations[$reason] = true;
        $this->retryAfter = max($this->retryAfter, $retryAfter);
    }
}
