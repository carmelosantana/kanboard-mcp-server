<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Schema;

const AUDIT_ID = 'INTEGER';
const TOKEN_ID = 'INTEGER PRIMARY KEY AUTOINCREMENT';
const LATENCY_TYPE = 'REAL';

require_once __DIR__ . '/Shared.php';
