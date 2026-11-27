<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Ops;

use PicoDb\Database;
use RuntimeException;

final readonly class Audit
{
    public const TABLE = 'mcpserver_audit';

    public function __construct(private Database $db)
    {
    }

    /** @param list<string> $wouldRefuse */
    public function record(?int $userId, ?string $tool, string $outcome, float $ms, ?string $ip, array $wouldRefuse = []): void
    {
        if (!$this->db->table(self::TABLE)->insert([
            'user_id' => $userId,
            'tool' => $tool,
            'outcome' => $outcome,
            'ms' => $ms,
            'ip' => $ip,
            'created_at' => time(),
            'would_refuse' => implode(',', $wouldRefuse),
        ])) {
            throw new RuntimeException('Unable to write the MCP audit event.');
        }
    }

    public function tail(): array
    {
        return $this->db->table(self::TABLE)->desc('id')->limit(50)->findAll();
    }
}
