<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Schema;

const AUDIT_ID = 'BIGSERIAL';
const TOKEN_ID = 'SERIAL PRIMARY KEY';
const LATENCY_TYPE = 'DOUBLE PRECISION';

require_once __DIR__ . '/Shared.php';
