<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Ops;

use PicoDb\Database;
use PDO;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

final readonly class Audit
{
    public const TABLE = 'mcpserver_audit';
    private const LAST_PRUNED = 'mcpserver_audit_last_pruned_at';
    private const RETENTION_SECONDS = 30 * 86400;
    private const PRUNE_INTERVAL_SECONDS = 3600;

    public function __construct(private Database $db, private LoggerInterface $logger)
    {
    }

    /** @param list<string> $wouldRefuse */
    public function record(?int $userId, ?string $tool, string $outcome, float $ms, ?string $ip, array $wouldRefuse = [], ?int $machineKeyId = null): void
    {
        $now = time();
        try {
            $statement = $this->db->getConnection()->prepare(
                'INSERT INTO ' . self::TABLE . ' (user_id, tool, outcome, ms, ip, created_at, would_refuse, machine_key_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            );
            if (!$statement->execute([$userId, $tool, $outcome, $ms, $ip, $now, implode(',', $wouldRefuse), $machineKeyId])) {
                throw new RuntimeException();
            }
        } catch (Throwable) {
            $this->logFailure('Unable to write the MCP audit event.');
            return;
        }

        try {
            $this->prune($now);
        } catch (Throwable) {
            $this->logFailure('Unable to prune the MCP audit log.');
        }
    }

    private function prune(int $now): void
    {
        $pdo = $this->db->getConnection();
        $option = $this->db->escapeIdentifier('option');
        $value = $this->db->escapeIdentifier('value');
        $query = $pdo->prepare("SELECT $value FROM settings WHERE $option = ?");
        $query->execute([self::LAST_PRUNED]);
        $lastPruned = $query->fetchColumn();
        $query->closeCursor();
        if ($lastPruned !== false && (int) $lastPruned > $now - self::PRUNE_INTERVAL_SECONDS) {
            return;
        }

        // Claim the hour and prune in one transaction so concurrent writers prune only once.
        $pdo->beginTransaction();
        try {
            if ($lastPruned === false) {
                $insert = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
                    ? "INSERT IGNORE INTO settings ($option, $value) VALUES (?, ?)"
                    : "INSERT INTO settings ($option, $value) VALUES (?, ?) ON CONFLICT ($option) DO NOTHING";
                $claim = $pdo->prepare($insert);
                $claim->execute([self::LAST_PRUNED, (string) $now]);
            } else {
                $claim = $pdo->prepare("UPDATE settings SET $value = ? WHERE $option = ? AND $value = ?");
                $claim->execute([(string) $now, self::LAST_PRUNED, $lastPruned]);
            }
            if ($claim->rowCount() === 1) {
                $pdo->prepare('DELETE FROM ' . self::TABLE . ' WHERE created_at < ?')->execute([$now - self::RETENTION_SECONDS]);
            }
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
    }

    private function logFailure(string $message): void
    {
        try {
            $this->logger->error($message);
        } catch (Throwable) {
            // A broken logger must also leave the response intact.
        }
    }

    public function tail(): array
    {
        return $this->db->table(self::TABLE)->desc('id')->limit(50)->findAll();
    }
}
