#!/usr/bin/env php
<?php

declare(strict_types=1);

// Usage: mcp-stdio.php <config.json>   config: {"url": "https://host/mcp", "username": "..."}
function fail(string $message): never
{
    fwrite(STDERR, "mcp-stdio: $message\n");
    exit(2);
}

$path = $argv[1] ?? (getenv('KANBOARD_MCP_CONFIG') ?: '');
$config = $path === '' ? null : json_decode((string) @file_get_contents($path), true);
$url = $config['url'] ?? null;
$username = $config['username'] ?? null;
$endpoint = is_string($url) ? parse_url($url) : false;
$scheme = strtolower($endpoint['scheme'] ?? '');
$host = strtolower($endpoint['host'] ?? '');
if (!in_array($scheme, ['http', 'https'], true) || $host === ''
    || !is_string($username) || !preg_match('/\A[A-Za-z0-9_.@+-]+\z/', $username)) {
    fail('need a config file with an HTTP(S) url and a username (letters, digits, or _.@+-)');
}
if ($scheme === 'http' && !in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)) {
    fail('HTTPS is required for non-loopback endpoints');
}
if (strcasecmp($username, 'jsonrpc') === 0) {
    fail('a personal username is required');
}

$tokenVar = 'KANBOARD_TOKEN_' . strtoupper(preg_replace('/[^A-Za-z0-9]/', '_', $username));
$token = trim((string) getenv($tokenVar));
if ($token === '') {
    $home = getenv('HOME');
    if (!$home) {
        fail("HOME is required to load the token file, or set $tokenVar");
    }
    $tokenFile = $home . '/.config/kanboard/' . $username . '.token';
    $file = is_file($tokenFile) ? @fopen($tokenFile, 'rb') : false;
    if ($file === false) {
        fail("cannot read $tokenFile, or set $tokenVar");
    }
    $stat = fstat($file);
    if ($stat === false || ($stat['mode'] & 0177777) !== 0100600) {
        fail("$tokenFile must be a regular file with mode 600");
    }
    $token = trim((string) stream_get_contents($file));
    fclose($file);
}
if (!preg_match('/\Akbmcp_[1-9][0-9]{0,9}_[0-9a-f]{64}\z/', $token)) {
    fail("expected a named MCP token for $username");
}

// The server refuses bodies over 8 MiB (Ops\BodyLimit::HARD_MAX); the shim never buffers more than that per line.
const MAX_LINE = 8 * 1024 * 1024;
$protocol = null;
while (($line = fgets(STDIN, MAX_LINE + 2)) !== false) {
    if (strlen($line) > MAX_LINE && !str_ends_with($line, "\n")) {
        // Too long: drop the rest of the line in small reads, then answer once.
        while (($rest = fgets(STDIN, 65536)) !== false && !str_ends_with($rest, "\n")) {
        }
        fwrite(STDOUT, json_encode([
            'jsonrpc' => '2.0',
            'id' => null,
            'error' => ['code' => -32600, 'message' => 'Request too large'],
        ], JSON_THROW_ON_ERROR) . "\n");
        continue;
    }
    $line = trim($line);
    if ($line === '') {
        continue;
    }

    $message = json_decode($line);
    if (is_array($message)) {
        fwrite(STDOUT, json_encode([
            'jsonrpc' => '2.0',
            'id' => null,
            'error' => ['code' => -32600, 'message' => 'Batch requests are unsupported'],
        ], JSON_THROW_ON_ERROR) . "\n");
        continue;
    }
    $headers = [
        'Authorization: Bearer ' . $username . ':' . $token,
        'Content-Type: application/json',
        'Accept: application/json, text/event-stream',
    ];
    if ($protocol !== null) {
        $headers[] = 'MCP-Protocol-Version: ' . $protocol;
    }
    $context = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => $headers,
        'content' => $line,
        'ignore_errors' => true,
        'follow_location' => 0,
        'timeout' => 30,
    ]]);
    $http_response_header = [];
    $body = @file_get_contents($url, false, $context);
    $status = preg_match('/^HTTP\/\S+ (\d{3})\b/', $http_response_header[0] ?? '', $match) ? (int) $match[1] : 0;

    if (!is_object($message) || !property_exists($message, 'id')) {
        continue;
    }
    $response = $status === 200 && $body !== false ? json_decode($body) : null;
    if (!is_object($response)) {
        $response = [
            'jsonrpc' => '2.0',
            'id' => $message->id,
            'error' => ['code' => -32000, 'message' => "Invalid response from Kanboard MCP endpoint (HTTP $status)"],
        ];
    }
    $version = $response->result->protocolVersion ?? null;
    if (($message->method ?? '') === 'initialize' && is_string($version) && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $version)) {
        $protocol = $version;
    }
    fwrite(STDOUT, json_encode($response, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . "\n");
}
