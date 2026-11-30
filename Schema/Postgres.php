<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Schema;

use PDO;

const VERSION = 3;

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

function version_2(PDO $pdo): void
{
    $pdo->exec('CREATE INDEX mcpserver_audit_created_at_idx ON mcpserver_audit (created_at)');
    $pdo->prepare('INSERT INTO settings ("option", "value") VALUES (?, ?)')
        ->execute(['mcpserver_audit_last_pruned_at', '0']);
}

/** In-flight token attempts: one row per reservation, so a crashed request's slot expires on its own. */
function version_3(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE mcpserver_auth_reservations (
        id CHAR(32) PRIMARY KEY,
        bucket CHAR(64) NOT NULL,
        expires_at BIGINT NOT NULL
    )");
    $pdo->exec('CREATE INDEX mcpserver_auth_reservations_bucket_idx ON mcpserver_auth_reservations (bucket, expires_at)');
}
