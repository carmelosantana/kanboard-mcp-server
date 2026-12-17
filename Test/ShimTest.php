<?php

declare(strict_types=1);

namespace McpServerTests;

use PHPUnit\Framework\TestCase;

final class ShimTest extends TestCase
{
    private const USERNAME = 'fixture.codex';
    private const TOKEN_VAR = 'KANBOARD_TOKEN_FIXTURE_CODEX';
    private const MCP_TOKEN = 'kbmcp_42_0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';
    private const VERSION = '2025-11-25';

    private string $home;
    private string $tokenFile;
    private string $token;
    private $server = null;

    protected function setUp(): void
    {
        $this->home = sys_get_temp_dir() . '/mcp-shim-' . bin2hex(random_bytes(8));
        $dir = $this->home . '/.config/kanboard';
        mkdir($dir, 0700, true);
        $this->tokenFile = $dir . '/' . self::USERNAME . '.token';
        $this->token = 'kbmcp_42_' . bin2hex(random_bytes(32));
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->home, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($entries as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->home);
    }

    public function testReadsEnvironmentTokenBeforeCheckingTheTokenFile(): void
    {
        $this->startEndpoint();
        file_put_contents($this->tokenFile, 'unused');
        chmod($this->tokenFile, 0644);

        [$status, $stdout, $stderr] = $this->runShim($this->rpc('ping', 1), $this->token);
        self::assertSame(0, $status, $stderr);
        self::assertTrue($this->response($stdout)['result']['authorized']);
    }

    public function testReadsPrivateTokenFile(): void
    {
        $this->startEndpoint();
        file_put_contents($this->tokenFile, $this->token . "\n");
        chmod($this->tokenFile, 0600);

        [$status, $stdout, $stderr] = $this->runShim($this->rpc('ping', 1));
        self::assertSame(0, $status, $stderr);
        self::assertTrue($this->response($stdout)['result']['authorized']);
    }

    public function testForwardsAnMcpTokenAsUsernameColonToken(): void
    {
        $this->token = self::MCP_TOKEN;
        $this->startEndpoint();

        [$status, $stdout, $stderr] = $this->runShim($this->rpc('ping', 1), self::MCP_TOKEN);

        self::assertSame(0, $status, $stderr);
        self::assertTrue($this->response($stdout)['result']['authorized']);
    }

    public function testRefusesTokenFileWithUnsafeModeWithoutExposingItsContents(): void
    {
        $this->startEndpoint();
        file_put_contents($this->tokenFile, $this->token);
        chmod($this->tokenFile, 0640);

        [$status, $stdout, $stderr] = $this->runShim($this->rpc('ping', 1));
        self::assertNotSame(0, $status);
        self::assertSame('', $stdout);
        self::assertTrue(str_contains($stderr, $this->tokenFile));
        self::assertTrue(str_contains($stderr, '600'));
        self::assertFalse(str_contains($stderr, $this->token));
        self::assertFileDoesNotExist($this->home . '/methods');
    }

    public function testForwardsNegotiatedProtocolVersionOnSubsequentRequests(): void
    {
        $this->startEndpoint();
        [$status, $stdout, $stderr] = $this->runShim(
            $this->rpc('initialize', 1, ['protocolVersion' => '2025-06-18']) . $this->rpc('ping', 2),
            $this->token,
        );

        self::assertSame(0, $status, $stderr);
        [$initialize, $ping] = explode("\n", trim($stdout));
        self::assertSame(self::VERSION, $this->response($initialize)['result']['protocolVersion']);
        self::assertSame(self::VERSION, $this->response($ping)['result']['protocolHeader']);
    }

    public function testForwardsNotificationWithoutWritingAnythingToStdout(): void
    {
        $this->startEndpoint();
        [$status, $stdout, $stderr] = $this->runShim($this->rpc('notifications/initialized'), $this->token);

        self::assertSame(0, $status, $stderr);
        self::assertSame('', $stdout);
        self::assertSame("notifications/initialized\n", file_get_contents($this->home . '/methods'));
    }

    public function testRefusesNonLoopbackHttpWithoutExposingTheToken(): void
    {
        $this->writeConfig('http://localhost@kanboard.invalid/mcp/core');

        [$status, $stdout, $stderr] = $this->runShim('', $this->token);

        self::assertSame(2, $status);
        self::assertSame('', $stdout);
        self::assertFalse(str_contains($stderr, $this->token));
        self::assertStringContainsString('HTTPS', $stderr);
    }

    public function testRefusesAnOversizedLineWithoutForwardingItAndKeepsReadingRequests(): void
    {
        $this->startEndpoint();
        $huge = '{"jsonrpc":"2.0","id":1,"method":"ping","params":{"pad":"' . str_repeat('x', 8 * 1024 * 1024) . '"}}';

        [$status, $stdout, $stderr] = $this->runShim($huge . "\n" . $this->rpc('ping', 2), $this->token);

        self::assertSame(0, $status, $stderr);
        $responses = explode("\n", trim($stdout));
        self::assertCount(2, $responses);
        $error = $this->response($responses[0]);
        self::assertNull($error['id']);
        self::assertSame(-32600, $error['error']['code']);
        self::assertSame(2, $this->response($responses[1])['id']);
        self::assertSame("ping\n", file_get_contents($this->home . '/methods'));
    }

    public function testRejectsBatchWithOneErrorAndKeepsReadingRequests(): void
    {
        $this->startEndpoint();
        $batch = '[' . trim($this->rpc('batched-ping', 1)) . ',' . trim($this->rpc('batched-notification')) . ']';

        [$status, $stdout, $stderr] = $this->runShim($batch . "\n" . $this->rpc('ping', 2), $this->token);

        self::assertSame(0, $status, $stderr);
        $responses = explode("\n", trim($stdout));
        self::assertCount(2, $responses);
        $error = $this->response($responses[0]);
        self::assertSame('2.0', $error['jsonrpc']);
        self::assertArrayHasKey('id', $error);
        self::assertNull($error['id']);
        self::assertSame(-32600, $error['error']['code']);
        self::assertSame(2, $this->response($responses[1])['id']);
        self::assertSame("ping\n", file_get_contents($this->home . '/methods'));
    }

    public function testInstallerReplacesTokenWithPrivateFileAndPrintsCredentialReferences(): void
    {
        file_put_contents($this->tokenFile, 'old token');
        chmod($this->tokenFile, 0644);

        [$status, $stdout, $stderr] = $this->runProcess(
            [__DIR__ . '/../scripts/install-token.sh', self::USERNAME],
            $this->token,
        );

        self::assertSame(0, $status, $stderr);
        clearstatcache(true, $this->tokenFile);
        self::assertSame(0600, fileperms($this->tokenFile) & 07777);
        self::assertTrue(trim(file_get_contents($this->tokenFile)) === $this->token);
        self::assertFalse(str_contains($stdout . $stderr, $this->token));
        self::assertTrue(str_contains($stdout, '"mcpServers"'));
        self::assertTrue(str_contains($stdout, '[mcp_servers.'));
        self::assertSame(3, substr_count($stdout, self::TOKEN_VAR));
    }

    public function testInstallerAndShimRejectPersonalTokensWithoutChangingSavedCredentials(): void
    {
        $old = bin2hex(random_bytes(32));
        file_put_contents($this->tokenFile, $this->token);
        chmod($this->tokenFile, 0600);
        [$status, $out, $err] = $this->runProcess([__DIR__ . '/../scripts/install-token.sh', self::USERNAME], $old);
        self::assertSame(2, $status);
        self::assertStringNotContainsString($old, $out . $err);
        self::assertSame($this->token, file_get_contents($this->tokenFile));
        $this->startEndpoint();
        [$status, $out, $err] = $this->runShim($this->rpc('ping', 1), $old);
        self::assertNotSame(0, $status);
        self::assertStringNotContainsString($old, $out . $err);
        self::assertFileDoesNotExist($this->home . '/methods');
    }

    public function testInstallerAcceptsAnMcpToken(): void
    {
        [$status, , $stderr] = $this->runProcess(
            [__DIR__ . '/../scripts/install-token.sh', self::USERNAME],
            self::MCP_TOKEN . "\n",
        );

        self::assertSame(0, $status, $stderr);
        self::assertFileExists($this->tokenFile);
        self::assertSame(0600, fileperms($this->tokenFile) & 07777);
        self::assertSame(self::MCP_TOKEN . "\n", file_get_contents($this->tokenFile));
    }

    public function testInstallerConfiguresTheEndpointAndRejectsRemotePlaintextBeforeReplacingFiles(): void
    {
        $install = [__DIR__ . '/../scripts/install-token.sh', self::USERNAME];
        $url = 'https://board.example.test/sub/mcp';
        [$status, $output] = $this->runProcess([...$install, $url], $this->token);
        self::assertSame(0, $status);
        self::assertStringNotContainsString($this->token, $output);
        $path = substr($this->tokenFile, 0, -6) . '.json';
        self::assertSame(['url' => $url, 'username' => self::USERNAME], json_decode(file_get_contents($path), true));
        self::assertSame(0600, fileperms($path) & 0777);
        self::assertSame(2, $this->runProcess([...$install, 'http://board.example.test/mcp'], 'different')[0]);
        self::assertSame($this->token, trim(file_get_contents($this->tokenFile)));
    }

    private function startEndpoint(): void
    {
        file_put_contents($this->home . '/endpoint.php', '<?php $expected = ' .
            var_export(hash('sha256', 'Bearer ' . self::USERNAME . ':' . $this->token), true) .
            '; $version = ' . var_export(self::VERSION, true) . ';' . <<<'STUB'

        $message = json_decode(file_get_contents('php://input'), true, flags: JSON_THROW_ON_ERROR);
        file_put_contents(__DIR__ . '/methods', $message['method'] . "\n", FILE_APPEND);
        if (!array_key_exists('id', $message)) {
            http_response_code(202);
            echo 'Accepted';
            return;
        }
        header('Content-Type: application/json');
        echo json_encode([
            'jsonrpc' => '2.0',
            'id' => $message['id'],
            'result' => $message['method'] === 'initialize' ? ['protocolVersion' => $version] : [
                'authorized' => hash('sha256', $_SERVER['HTTP_AUTHORIZATION'] ?? '') === $expected,
                'protocolHeader' => $_SERVER['HTTP_MCP_PROTOCOL_VERSION'] ?? null,
            ],
        ]);
        STUB);

        $listener = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($listener);
        $address = stream_socket_get_name($listener, false);
        fclose($listener);
        $log = $this->home . '/server.log';
        $this->server = proc_open(
            [PHP_BINARY, '-S', $address, $this->home . '/endpoint.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $pipes,
        );
        self::assertIsResource($this->server);
        for ($i = 0; $i < 100; ++$i) {
            $socket = @stream_socket_client('tcp://' . $address, $errno, $error, 0.05);
            if ($socket !== false) {
                fclose($socket);
                $this->writeConfig('http://' . $address . '/mcp/core');
                return;
            }
            if (!proc_get_status($this->server)['running']) {
                break;
            }
            usleep(20000);
        }
        self::fail('PHP stub did not start: ' . file_get_contents($log));
    }

    private function writeConfig(string $url): void
    {
        file_put_contents($this->home . '/config.json', json_encode([
            'url' => $url,
            'username' => self::USERNAME,
        ], JSON_THROW_ON_ERROR));
    }

    private function rpc(string $method, ?int $id = null, array $params = []): string
    {
        $message = ['jsonrpc' => '2.0', 'method' => $method, 'params' => (object) $params];
        if ($id !== null) {
            $message['id'] = $id;
        }
        return json_encode($message, JSON_THROW_ON_ERROR) . "\n";
    }

    private function response(string $stdout): array
    {
        return json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
    }

    private function runShim(string $input, ?string $token = null): array
    {
        return $this->runProcess(
            [PHP_BINARY, __DIR__ . '/../shim/mcp-stdio.php', $this->home . '/config.json'],
            $input,
            $token === null ? [] : [self::TOKEN_VAR => $token],
        );
    }

    private function runProcess(array $command, string $input, array $env = []): array
    {
        $process = proc_open(
            $command,
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes,
            env_vars: $env + ['HOME' => $this->home, 'PATH' => getenv('PATH')],
        );
        self::assertIsResource($process);
        fwrite($pipes[0], $input);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        return [proc_close($process), $stdout, $stderr];
    }
}
