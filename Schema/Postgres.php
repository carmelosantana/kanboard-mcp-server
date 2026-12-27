<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Schema;

const AUDIT_ID = 'BIGSERIAL';
const TOKEN_ID = 'SERIAL PRIMARY KEY';
const LATENCY_TYPE = 'DOUBLE PRECISION';

require_once __DIR__ . '/Shared.php';

function has_column(\PDO $pdo, string $table, string $column): bool
{
    $st = $pdo->prepare('SELECT 1 FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ? AND column_name = ?');
    $st->execute([$table, $column]);

    return $st->fetchColumn() !== false;
}
