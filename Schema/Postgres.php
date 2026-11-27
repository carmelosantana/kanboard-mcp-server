<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Schema;

use PDO;

const VERSION = 1;

function version_1(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE mcpserver_audit (
        id BIGSERIAL PRIMARY KEY,
        user_id INTEGER,
        tool VARCHAR(128),
        outcome VARCHAR(24) NOT NULL,
        ms DOUBLE PRECISION NOT NULL,
        ip VARCHAR(45),
        created_at BIGINT NOT NULL,
        would_refuse VARCHAR(160) NOT NULL DEFAULT ''
    )");
    $pdo->exec("CREATE TABLE mcpserver_limit_windows (
        bucket CHAR(64) PRIMARY KEY,
        expires_at BIGINT NOT NULL,
        hits BIGINT NOT NULL
    )");
    $pdo->exec('CREATE INDEX mcpserver_limit_expires_idx ON mcpserver_limit_windows (expires_at)');
}
