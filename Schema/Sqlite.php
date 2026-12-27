<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Schema;

const AUDIT_ID = 'INTEGER';
const TOKEN_ID = 'INTEGER PRIMARY KEY AUTOINCREMENT';
const LATENCY_TYPE = 'REAL';

require_once __DIR__ . '/Shared.php';

function has_column(\PDO $pdo, string $table, string $column): bool
{
    return in_array($column, array_column($pdo->query("PRAGMA table_info($table)")->fetchAll(\PDO::FETCH_ASSOC), 'name'), true);
}
