<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Ops;

use PDO;
use PicoDb\Database;

final readonly class Metrics
{
    private const SAMPLE_SIZE = 1000;

    public function __construct(private Database $db)
    {
    }

    public function snapshot(): array
    {
        $snapshot = [];
        foreach (['user' => 'user_id', 'ip' => 'ip', 'tool' => 'tool', 'outcome' => 'outcome'] as $dimension => $column) {
            $snapshot[$dimension] = $this->counts($column);
        }

        $wouldRefuse = [];
        foreach ($this->counts('would_refuse') as $reasons => $count) {
            if ($reasons === '') {
                continue;
            }
            foreach (explode(',', $reasons) as $reason) {
                $wouldRefuse[$reason] = ($wouldRefuse[$reason] ?? 0) + $count;
            }
        }
        ksort($wouldRefuse);

        $samples = array_map('floatval', array_column(
            $this->db->table(Audit::TABLE)->select('ms')->desc('id')->limit(self::SAMPLE_SIZE)->findAll(),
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

    private function counts(string $column): array
    {
        $table = Audit::TABLE;
        $statement = $this->db->getConnection()->query(
            "SELECT $column, COUNT(*) FROM $table GROUP BY $column ORDER BY $column",
        );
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
