<?php

// Parity driver, run by parity.sh. Zero dependencies: PHP 8.2 with the curl extension.
//
// For each case in parity-cases.json it restores the seeded data dir, calls the Go server over stdio with the
// old tool name, then restores again and calls the plugin over HTTP with the new tool and action from
// Tools/go-tools.json, as the same user. Write cases also dump the database after each call. Both results are
// scrubbed and normalised (ids kept, timestamps and random file paths masked) and compared. A tool matches
// when every case matches, or differs only where the case records an intended difference.

declare(strict_types=1);

$opt = getopt('', ['cases:', 'map:', 'tokens:', 'go:', 'url:', 'container:', 'home:', 'verbose'], $rest);
$only = array_slice($argv, $rest);
$verbose = isset($opt['verbose']) || getenv('PARITY_VERBOSE') === '1';
$spec = json_decode(file_get_contents($opt['cases']), true, flags: JSON_THROW_ON_ERROR);
$map = array_column(json_decode(file_get_contents($opt['map']), true, flags: JSON_THROW_ON_ERROR), null, 'old');
$users = json_decode(file_get_contents($opt['tokens']), true, flags: JSON_THROW_ON_ERROR)['users'];
$container = $opt['container'];

// Compact routes fold 157 Go names. The optional Go routes add 18 more. Chat has its own fixture.
$chat = ['reserve_paths', 'release_paths', 'claim_project', 'list_leases', 'read_room', 'send_message', 'read_inbox'];
$compat = getenv('PARITY_GO') === '1';
$extra = array_column(array_filter($spec['cases'], static fn ($case) => $case['compat'] ?? false), 'tool');
$scope = array_values(array_diff(array_keys($map), $chat, $compat ? [] : $extra));
sort($scope);

final class GoClient
{
    private $proc;
    private array $pipes = [];
    private int $id = 10;

    public function __construct(string $binary, string $home, string $url, array $user)
    {
        @mkdir("$home/profiles", 0700);
        $env = [
            'PATH' => getenv('PATH'), 'HOME' => $home,
            'KANBOARD_API_ENDPOINT' => "$url/jsonrpc.php",
            'KANBOARD_AUTH_METHOD' => 'user_token',
            'KANBOARD_USERNAME' => $user['username'],
            'KANBOARD_API_KEY' => $user['token'],
            'KANBOARD_CHAT_URL' => 'http://127.0.0.1:9',
            'KANBOARD_AGENT_PROFILE_DIR' => "$home/profiles",
        ];
        $this->proc = proc_open([$binary], [['pipe', 'r'], ['pipe', 'w'], ['file', "$home/go-stderr.log", 'a']], $this->pipes, $home, $env);
        $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
            'protocolVersion' => '2024-11-05', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'parity', 'version' => '1'],
        ]]);
        $this->read(1);
        $this->send(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']);
    }

    public function call(string $tool, array $args): array
    {
        $id = ++$this->id;
        $this->send(['jsonrpc' => '2.0', 'id' => $id, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => (object) $args]]);
        return $this->read($id);
    }

    private function send(array $message): void
    {
        fwrite($this->pipes[0], json_encode($message, JSON_THROW_ON_ERROR) . "\n");
        fflush($this->pipes[0]);
    }

    private function read(int $id): array
    {
        stream_set_timeout($this->pipes[1], 60);
        while (($line = fgets($this->pipes[1])) !== false) {
            $message = json_decode($line, true);
            if (is_array($message) && ($message['id'] ?? null) === $id) {
                return $message;
            }
        }
        throw new RuntimeException('Go server closed or timed out');
    }

    public function __destruct()
    {
        @fclose($this->pipes[0]);
        @proc_terminate($this->proc);
    }
}

function plugin_call(string $url, string $profile, array $user, string $tool, array $args): array
{
    $path = $profile === 'admin' ? '/mcp/admin' : '/mcp';
    if (getenv('PARITY_GO') === '1') {
        $path = $profile === 'admin' ? '/mcp/go-admin' : '/mcp/go';
    }
    $ch = curl_init($url . $path);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $user['username'] . ':' . $user['token']],
        CURLOPT_POSTFIELDS => json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => (object) $args]], JSON_THROW_ON_ERROR),
    ]);
    $body = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $message = is_string($body) ? json_decode($body, true) : null;
    if (!is_array($message)) {
        return ['error' => ['message' => "HTTP $status: " . trim((string) $body)]];
    }
    return $message;
}

/** Reduces a JSON-RPC reply to ['ok' => bool, 'value' => mixed] with text results decoded. */
function outcome(array $message): array
{
    if (isset($message['error'])) {
        return ['ok' => false, 'value' => (string) ($message['error']['message'] ?? 'error')];
    }
    $result = $message['result'] ?? [];
    $text = implode("\n", array_column($result['content'] ?? [], 'text'));
    if (($result['isError'] ?? false) === true) {
        return ['ok' => false, 'value' => $text];
    }
    $decoded = json_decode($text, true);
    return ['ok' => true, 'value' => json_last_error() === JSON_ERROR_NONE ? $decoded : $text];
}

/** The plugin's Scrub rules, applied to both sides so a scrubbed field is not a difference. */
function scrub(mixed $value): mixed
{
    if (!is_array($value)) {
        return $value;
    }
    unset($value['api_access_token'], $value['password'], $value['twofactor_secret']);
    if (array_key_exists('username', $value) || array_key_exists('is_public', $value)) {
        unset($value['token']);
    }
    return array_map('scrub', $value);
}

/** Masks timestamps and per-upload random values, folds integral floats, and sorts object keys. */
function normalise(mixed $value, array $ignore, ?string $key = null): mixed
{
    if ($key !== null && in_array($key, $ignore, true)) {
        return '<ignored>';
    }
    if (is_array($value)) {
        $out = [];
        foreach ($value as $k => $v) {
            $out[$k] = normalise($v, $ignore, is_string($k) ? $k : $key);
        }
        if (!array_is_list($out)) {
            ksort($out);
        }
        return $out;
    }
    if (is_float($value) && floor($value) === $value && abs($value) < PHP_INT_MAX) {
        $value = (int) $value;
    }
    // A Unix time from this decade, wherever it sits (a date column, or a metadata value such as moved_at).
    if ((is_int($value) || (is_string($value) && ctype_digit($value))) && (int) $value > 1_500_000_000 && (int) $value < 4_000_000_000) {
        return '<ts>';
    }
    if ($key !== null && preg_match('/^(date|last|time)_|_(date|at|time|login)$|^date$|^timestamp$/', $key)) {
        if ((is_int($value) || (is_string($value) && ctype_digit($value))) && (int) $value > 1_000_000_000) {
            return '<ts>';
        }
    }
    if (is_string($value) && strlen($value) > 1 && ($value[0] === '{' || $value[0] === '[') && is_array($json = json_decode($value, true))) {
        // JSON stored in a column, such as activity event data.
        return normalise($json, $ignore);
    }
    if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}/', $value)) {
        return '<ts>';
    }
    return $value;
}

function docker(string $container, string $script): string
{
    exec('docker exec ' . escapeshellarg($container) . ' sh -c ' . escapeshellarg($script), $output, $code);
    if ($code !== 0) {
        throw new RuntimeException('docker exec failed');
    }
    return implode("\n", $output);
}

function restore(string $container): void
{
    docker($container, 'find /var/www/app/data -mindepth 1 -delete && cp -a /tmp/seed/. /var/www/app/data/');
}

/** Dumps every table, minus the plugin's own ops tables and volatile columns, as normalised rows. */
function dump(string $container, array $ignore): array
{
    $php = <<<'PHP'
        $db = new PDO('sqlite:/var/www/app/data/db.sqlite');
        $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $out = [];
        foreach ($db->query("SELECT name FROM sqlite_master WHERE type='table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN) as $t) {
            if (str_starts_with($t, 'mcpserver_') || in_array($t, ['sessions', 'remember_me', 'last_logins', 'password_reset'], true)) continue;
            $rows = $db->query('SELECT * FROM "' . $t . '"')->fetchAll();
            if ($t === 'settings') $rows = array_values(array_filter($rows, fn ($r) => !str_starts_with($r['option'], 'mcpserver_')));
            $out[$t] = $rows;
        }
        echo json_encode($out);
        PHP;
    $tables = json_decode(docker($container, 'php -r ' . escapeshellarg($php)), true, flags: JSON_THROW_ON_ERROR);
    $ignore = array_merge($ignore, ['path', 'etag', 'api_access_token', 'password', 'token', 'last_login', 'avg_lead_time', 'avg_cycle_time', 'nb_failed_login', 'lock_expiration_date']);
    foreach ($tables as $name => $rows) {
        // transitions.time_spent is "now - date_moved": wall-clock, so it drifts by a second between the two runs.
        $rows = normalise($rows, $name === 'transitions' ? array_merge($ignore, ['time_spent']) : $ignore);
        usort($rows, static fn ($a, $b) => strcmp(json_encode($a), json_encode($b)));
        $tables[$name] = $rows;
    }
    return $tables;
}

/** Row-level differences between two dumps, as short strings. */
function dump_diff(array $go, array $plugin): array
{
    $diffs = [];
    foreach (array_unique(array_merge(array_keys($go), array_keys($plugin))) as $table) {
        $a = array_map('json_encode', $go[$table] ?? []);
        $b = array_map('json_encode', $plugin[$table] ?? []);
        foreach (array_diff($a, $b) as $row) {
            $diffs[] = "$table go-only: $row";
        }
        foreach (array_diff($b, $a) as $row) {
            $diffs[] = "$table plugin-only: $row";
        }
    }
    return $diffs;
}

function short(mixed $value): string
{
    $text = is_string($value) ? $value : json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return mb_strlen($text) > 400 ? mb_substr($text, 0, 400) . '…' : $text;
}

// The chat cases need the Go server talking to a throwaway Node chat server, and AgentChat on the plugin side,
// both seeded as chat_fixture says. parity.sh does not start that stack yet (docs/parity.md), so they are skipped.
$isChat = static fn (array $c): bool => in_array($c['tool'], $chat, true);
$chatCases = array_filter($spec['cases'], $isChat);
$cases = array_values(array_filter($spec['cases'], static fn (array $c): bool => !$isChat($c) && ($compat || empty($c['compat']))));
if ($chatCases !== []) {
    printf("skipped %d chat cases (no Node chat server on the parity stack)\n", count($chatCases));
}
$covered = array_unique(array_column($cases, 'tool'));
$missing = array_diff($scope, $covered);
$unknown = array_diff($covered, $scope);
if ($unknown !== []) {
    fwrite(STDERR, 'cases for tools outside the parity scope: ' . implode(', ', $unknown) . "\n");
    exit(2);
}
if ($only !== []) {
    if (array_diff($only, $scope) !== []) {
        throw new InvalidArgumentException('Requested tool outside parity scope');
    }
    $cases = array_values(array_filter($cases, static fn ($c) => in_array($c['tool'], $only, true)));
    $scope = array_values(array_intersect($scope, $only));
    $missing = array_diff($scope, $covered);
}

$goClients = [];
$verdicts = [];
$intendedUsed = [];
foreach ($cases as $n => $case) {
    $old = $case['tool'];
    $as = $case['as'] ?? ($map[$old]['admin'] ? 'admin' : 'agent');
    $user = $users[$as];
    $target = $map[$old];
    $profile = $case['profile'] ?? ($as === 'admin' ? 'admin' : 'full');
    $goArgs = $case['go'] ?? [];
    $pluginArgs = ($case['plugin'] ?? $goArgs);
    if ($target['action'] !== null && !array_key_exists('action', $pluginArgs) && $target['tool'] !== 'delete') {
        $pluginArgs = ['action' => $target['action']] + $pluginArgs;
    }
    if ($target['tool'] === 'delete' && !isset($pluginArgs['kind'])) {
        $pluginArgs = ['kind' => $target['action']] + $pluginArgs;
    }
    if ($compat) {
        $pluginArgs = $goArgs + array_intersect_key($pluginArgs, ['confirm_id' => true]);
        $target['tool'] = $old;
    }
    $write = ($case['kind'] ?? 'read') === 'write';
    $ignore = $case['ignore'] ?? [];

    $goClients[$as] ??= new GoClient($opt['go'], $opt['home'], $opt['url'], $user);
    restore($container);
    // The Go server's create_agent writes a profile file per agent; start each case without them.
    foreach (glob($opt['home'] . '/profiles/{,.}*', GLOB_BRACE) as $file) {
        is_file($file) && unlink($file);
    }
    $go = outcome($goClients[$as]->call($old, $goArgs));
    // Go prefixes the new ID with debug text. Compare the ID and database effects.
    if ($old === 'create_test_task' && $go['ok'] && preg_match('/\n([0-9]+)$/', $go['value'], $match)) {
        $go['value'] = (int) $match[1];
    }
    $goDump = $write ? dump($container, $ignore) : [];
    restore($container);
    $plugin = outcome(plugin_call($opt['url'], $profile, $user, $target['tool'], $pluginArgs));
    $pluginDump = $write ? dump($container, $ignore) : [];

    foreach (['go', 'plugin'] as $side) {
        if (${$side}['ok']) {
            ${$side}['value'] = normalise(scrub(${$side}['value']), $ignore);
        }
    }
    if (isset($case['plugin_unwrap']) && $plugin['ok'] && is_array($plugin['value']) && array_key_exists($case['plugin_unwrap'], $plugin['value'])) {
        $plugin['value'] = $plugin['value'][$case['plugin_unwrap']];
    }

    $problems = [];
    if ($go['ok'] !== $plugin['ok']) {
        $problems[] = 'outcome: go ' . ($go['ok'] ? 'ok' : 'error') . ', plugin ' . ($plugin['ok'] ? 'ok' : 'error');
    } elseif ($go['ok'] && $go['value'] !== $plugin['value']) {
        $problems[] = 'result differs';
    }
    $rows = $write ? dump_diff($goDump, $pluginDump) : [];
    if ($rows !== []) {
        $problems[] = 'database differs (' . count($rows) . ' rows)';
    }
    $errorText = !$go['ok'] && !$plugin['ok'] && $go['value'] !== $plugin['value'];

    $status = $problems === [] ? 'match' : (isset($case['intended']) ? 'intended' : 'MISMATCH');
    if ($status === 'intended') {
        $intendedUsed[$old][] = $case['intended'];
    }
    if ($status === 'match' && isset($case['intended'])) {
        $status = 'match (stale intended note)';
    }
    $label = $case['name'] ?? ($write ? 'write' : 'read');
    $verdicts[$old][] = $status;

    if ($status !== 'match' || $verbose || $errorText) {
        printf("%-30s %-24s %s%s\n", $old, $label, $status, $errorText ? ' (both errors)' : '');
    }
    if ($status === 'MISMATCH' || $verbose) {
        printf("    go:     %s\n    plugin: %s\n", short($go['value']), short($plugin['value']));
        foreach (array_slice($rows, 0, 6) as $row) {
            printf("    db: %s\n", short($row));
        }
    } elseif ($errorText) {
        printf("    go:     %s\n    plugin: %s\n", short($go['value']), short($plugin['value']));
    }
}

$matched = 0;
foreach ($scope as $tool) {
    $states = $verdicts[$tool] ?? [];
    if ($states !== [] && !in_array('MISMATCH', $states, true)) {
        $matched++;
    }
}
if ($missing !== []) {
    echo 'no cases: ' . implode(', ', $missing) . "\n";
}
printf("%d/%d tools match (%d cases, %d with recorded intended differences)\n", $matched, count($scope), count($cases), array_sum(array_map('count', $intendedUsed)));
exit($matched === count($scope) ? 0 : 1);
