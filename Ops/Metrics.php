<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Ops;

use PDO;
use PDOException;
use PDOStatement;
use PicoDb\Database;

final readonly class Metrics
{
    public const BODY_SIZE_PREFIX = 'body:';
    public const FILE_SIZE_PREFIX = 'file:';
    public const LIMIT_SAMPLE_RETENTION = 86400;

    private const SAMPLE_SIZE = 1000;
    private const WINDOW_SECONDS = 86400;

    public function __construct(private Database $db)
    {
    }

    public function recordBodySize(int $bytes): void
    {
        if ($bytes > 0) {
            $this->recordSize(self::BODY_SIZE_PREFIX, $bytes);
        }
    }

    public function recordFileDownloadSize(int $bytes): void
    {
        try {
            $this->recordSize(self::FILE_SIZE_PREFIX, $bytes);
        } catch (PDOException) {
            // Metrics storage failures must leave successful downloads intact.
        }
    }

    private function recordSize(string $prefix, int $bytes): void
    {
        // Count sizes by their power-of-two upper bound within each hour.
        $upperBound = $bytes === 0 ? 0 : 1;
        while ($upperBound < $bytes) {
            $upperBound *= 2;
        }

        $now = time();
        $hour = intdiv($now, 3600);
        $bucket = sprintf('%s%.0f:%d', $prefix, $upperBound, $hour);
        $expires = ($hour + 1) * 3600 + self::LIMIT_SAMPLE_RETENTION;
        self::limitBucketIncrement($this->db->getConnection())->execute([$bucket, $expires, $now, $now]);
    }

    public static function limitBucketIncrement(PDO $pdo): PDOStatement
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

    public function snapshot(): array
    {
        $snapshot = [];
        $since = time() - self::WINDOW_SECONDS;
        foreach (['user' => 'user_id', 'ip' => 'ip', 'tool' => 'tool', 'outcome' => 'outcome'] as $dimension => $column) {
            $snapshot[$dimension] = $this->counts($column, $since);
        }

        $wouldRefuse = [];
        foreach ($this->counts('would_refuse', $since) as $reasons => $count) {
            if ($reasons === '') {
                continue;
            }
            foreach (explode(',', $reasons) as $reason) {
                $wouldRefuse[$reason] = ($wouldRefuse[$reason] ?? 0) + $count;
            }
        }
        ksort($wouldRefuse);

        $samples = array_map('floatval', array_column(
            $this->db->table(Audit::TABLE)->select('ms')->gte('created_at', $since)->desc('id')->limit(self::SAMPLE_SIZE)->findAll(),
            'ms',
        ));
        sort($samples, SORT_NUMERIC);
        return $snapshot + [
            'latency_ms' => [
                'p50' => self::percentile($samples, 0.50),
                'p95' => self::percentile($samples, 0.95),
            ],
            'would_refuse' => $wouldRefuse,
        ];
    }

    private function counts(string $column, int $since): array
    {
        $table = Audit::TABLE;
        $statement = $this->db->getConnection()->prepare(
            "SELECT $column, COUNT(*) FROM $table WHERE created_at >= ? GROUP BY $column ORDER BY $column",
        );
        $statement->execute([$since]);
        $counts = [];
        foreach ($statement->fetchAll(PDO::FETCH_NUM) as [$key, $count]) {
            $counts[$key ?? 'none'] = (int) $count;
        }
        return $counts;
    }

    private static function percentile(array $sorted, float $fraction): ?float
    {
        return $sorted === [] ? null : $sorted[(int) ceil(count($sorted) * $fraction) - 1];
    }
}
