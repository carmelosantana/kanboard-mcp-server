<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Schema;

use PDO;

const VERSION = 4;

function version_1(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS mcpserver_audit (
        id " . AUDIT_ID . " PRIMARY KEY,
        user_id INTEGER,
        tool VARCHAR(128),
        outcome VARCHAR(24) NOT NULL,
        ms " . LATENCY_TYPE . " NOT NULL,
        ip VARCHAR(45),
        created_at BIGINT NOT NULL,
        would_refuse VARCHAR(160) NOT NULL DEFAULT ''
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS mcpserver_limit_windows (
        bucket CHAR(64) PRIMARY KEY,
        expires_at BIGINT NOT NULL,
        hits BIGINT NOT NULL
    )");
    $pdo->exec('CREATE INDEX IF NOT EXISTS mcpserver_limit_expires_idx ON mcpserver_limit_windows (expires_at)');
}

function version_2(PDO $pdo): void
{
    $pdo->exec('CREATE INDEX IF NOT EXISTS mcpserver_audit_created_at_idx ON mcpserver_audit (created_at)');
    $pdo->prepare('INSERT INTO settings ("option", "value") VALUES (?, ?) ON CONFLICT ("option") DO NOTHING')
        ->execute(['mcpserver_audit_last_pruned_at', '0']);
}

/** In-flight token attempts: one row per reservation, so a crashed request's slot expires on its own. */
function version_3(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS mcpserver_auth_reservations (
        id CHAR(32) PRIMARY KEY,
        bucket CHAR(64) NOT NULL,
        expires_at BIGINT NOT NULL
    )");
    $pdo->exec('CREATE INDEX IF NOT EXISTS mcpserver_auth_reservations_bucket_idx ON mcpserver_auth_reservations (bucket, expires_at)');
}

function version_4(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS mcpserver_tokens (
        id " . TOKEN_ID . ",
        user_id INTEGER NOT NULL,
        name VARCHAR(64) NOT NULL,
        token_hash CHAR(64) NOT NULL,
        scope VARCHAR(5) NOT NULL,
        created_at BIGINT NOT NULL,
        expires_at BIGINT NULL,
        last_used_at BIGINT NULL,
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    )");
    $pdo->exec('CREATE INDEX IF NOT EXISTS mcpserver_tokens_user_idx ON mcpserver_tokens (user_id)');
    // One pending create-form nonce per user, consumed by a conditional DELETE.
    $pdo->exec("CREATE TABLE IF NOT EXISTS mcpserver_token_nonces (
        user_id INTEGER PRIMARY KEY,
        nonce_hash CHAR(64) NOT NULL,
        expires_at BIGINT NOT NULL,
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    )");
}
