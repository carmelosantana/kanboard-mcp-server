<?php

declare(strict_types=1);

namespace McpServerTests;

use Kanboard\Core\Controller\Runner;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Core\Security\Role;
use Kanboard\Core\Session\SessionHandler;
use Kanboard\Core\Session\SessionManager;
use Kanboard\Plugin\McpServer\Auth\TokenStore;
use Kanboard\Plugin\McpServer\Plugin;
use PHPUnit\Framework\TestCase;
use Pimple\Container;

require_once __DIR__ . '/KanboardFixture.php';

abstract class McpRequestTestCase extends TestCase
{
    protected Container $container;
    protected string $memberHeader;
    protected string $adminHeader;

    protected function setUp(): void
    {
        $this->container = KanboardFixture::container();
        $this->container['route']->enable();
        $this->container['sessionManager'] = new class($this->container) extends SessionManager {
            public function open() {}
        };
        (new Plugin($this->container))->initialize();
        (new SchemaHandler($this->container))->loadSchema('McpServer');
        $this->memberHeader = $this->fixtureAuthorization('route-member', Role::APP_USER);
        $this->adminHeader = $this->fixtureAuthorization('route-admin', Role::APP_ADMIN);
    }

    protected function tearDown(): void
    {
        KanboardFixture::release($this->container ?? null);
    }

    protected function request(
        string $path,
        ?string $authorization = null,
        string $rpc = 'tools/list',
        array $params = [],
        array $cookies = [],
        array $server = [],
        ?string $body = null,
    ): array {
        $server += [
            'REQUEST_URI' => $path,
            'REQUEST_METHOD' => $path === '/mcp/health' ? 'GET' : 'POST',
            'SERVER_PROTOCOL' => 'HTTP/1.1',
            'PHP_SELF' => '/index.php',
        ];
        if ($authorization !== null) {
            $server['HTTP_AUTHORIZATION'] = $authorization;
        }

        $this->container['request'] = new class($this->container, $server, cookies: $cookies) extends Request {
            public function getBody(): string
            {
                throw new \LogicException('The MCP endpoint reads its body through mcpServerInput, bounded.');
            }
        };
        $body ??= json_encode([
            'jsonrpc' => '2.0', 'id' => 1, 'method' => $rpc, 'params' => (object) $params,
        ], JSON_THROW_ON_ERROR);
        $this->container['mcpServerInput'] = $this->container->protect(static function () use ($body) {
            $stream = fopen('php://memory', 'w+b');
            fwrite($stream, $body);
            rewind($stream);
            return $stream;
        });

        $response = new class($this->container) extends Response {
            public int $status = 200;
            public array $headers = [];
            public string $body = '';
            public function withStatusCode($statusCode)
            {
                $this->status = $statusCode;
                return $this;
            }
            public function withHeader($header, $value)
            {
                $this->headers[strtolower($header)] = $value;
                return $this;
            }
            public function withBody($body)
            {
                $this->body = $body;
                return $this;
            }
            public function send() {}
        };
        $this->container['response'] = $response;

        $this->container['router']->dispatch();
        self::assertSame('McpServer', $this->container['router']->getPlugin(), $path);
        self::assertTrue($this->container['applicationAuthorization']->isAllowed(
            $this->container['router']->getController(),
            $this->container['router']->getAction(),
            Role::APP_PUBLIC,
        ));
        (new Runner($this->container))->execute();
        self::assertArrayNotHasKey('set-cookie', $response->headers);
        return [$response->status, $response->headers, $response->body];
    }

    protected function mcpTokenAuthorization(string $username, string $scope): string
    {
        $id = (int) $this->container['userModel']->getByUsername($username)['id'];
        $issued = (new TokenStore($this->container['db']))->issue($id, 'Scope fixture', $scope, null);
        return 'Bearer ' . $username . ':' . $issued['token'];
    }

    private function fixtureAuthorization(string $username, string $role): string
    {
        $token = bin2hex(random_bytes(32));
        $id = KanboardFixture::agent($this->container, $username, $token);
        $token = KanboardFixture::mcpToken($this->container, $id);
        $this->container['db']->table('users')->eq('id', $id)->update(['role' => $role]);
        return 'Bearer ' . $username . ':' . $token;
    }
}

final class ControllerTest extends McpRequestTestCase
{
    public function testWhoamiDistinguishesClientsWithoutReturningSecrets(): void
    {
        foreach (['read', 'write'] as $scope) {
            $header = $this->mcpTokenAuthorization('route-member', $scope);
            preg_match('/kbmcp_([0-9]+)_/', $header, $match);
            [$status, , $body] = $this->request('/mcp', $header, 'tools/call', ['name' => 'whoami', 'arguments' => (object) []]);
            self::assertSame(200, $status);
            $reply = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
            $who = json_decode($reply['result']['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(['id' => (int) $match[1], 'scope' => $scope, 'type' => 'token'], $who['credential'] ?? null);
            self::assertStringNotContainsString('kbmcp_', $body);
        }
    }

    public function testPersonalApiTokensAreRejectedEvenForHealth(): void
    {
        $token = bin2hex(random_bytes(32));
        KanboardFixture::agent($this->container, 'old-client', $token);
        foreach (['/mcp', '/mcp/health'] as $path) {
            [$status] = $this->request($path, 'Bearer old-client:' . $token);
            self::assertSame(401, $status);
        }
    }

    public function testAdminDeniesMemberBeforeRegisteringTools(): void
    {
        $register = $this->container['mcpServerRegisterTools'];
        $called = false;
        $this->container['mcpServerRegisterTools'] = $this->container->protect(
            static function (...$args) use ($register, &$called): void {
                $called = true;
                $register(...$args);
            },
        );

        [$status] = $this->request('/mcp/admin', $this->memberHeader);
        self::assertSame(403, $status);
        self::assertFalse($called);
        [$status] = $this->request('/mcp/admin', $this->adminHeader);
        self::assertSame(200, $status);
        self::assertTrue($called);
    }

    public function testHealthOnlyLoadsCountersForNamedAppAdminCredentials(): void
    {
        $counters = ['route-member' => 3];
        $reads = 0;
        $this->container['mcpServerHealthCounters'] = $this->container->protect(
            static function () use ($counters, &$reads): array {
                ++$reads;
                return $counters;
            },
        );
        $public = ['status' => 'ok', 'version' => (new Plugin($this->container))->getPluginVersion()];

        self::assertSame(401, $this->request('/mcp/health', 'Bearer jsonrpc:invalid')[0]);
        foreach ([null, $this->memberHeader] as $authorization) {
            [$status, $headers, $body] = $this->request('/mcp/health', $authorization);
            self::assertSame(200, $status);
            self::assertSame('no-store', $headers['cache-control']);
            self::assertSame($public, json_decode($body, true, flags: JSON_THROW_ON_ERROR));
        }
        self::assertSame(0, $reads);

        [$status, , $body] = $this->request('/mcp/health', $this->adminHeader);
        self::assertSame(200, $status);
        self::assertSame($public + ['counters' => $counters], json_decode($body, true, flags: JSON_THROW_ON_ERROR));
        self::assertSame(1, $reads);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testBrowserSessionIsAbortedAndNeverWritten(): void
    {
        $db = $this->container['db'];
        $storedUser = ['id' => 1, 'username' => 'admin', 'role' => Role::APP_ADMIN];
        self::assertTrue($db->table('sessions')->insert([
            'id' => 'test-browser-session',
            'data' => 'user|' . serialize($storedUser),
            'expire_at' => time() + 3600,
        ]));
        $before = $db->table('sessions')->findAll();

        $this->container['sessionManager'] = new class($this->container) extends SessionManager {
            public function open()
            {
                session_set_save_handler(new SessionHandler($this->db), true);
                session_name('KB_SID');
                session_id($this->request->getCookie('KB_SID'));
                session_start();
            }
        };

        try {
            [$status] = $this->request('/mcp/admin', cookies: ['KB_SID' => 'test-browser-session']);
            self::assertSame(401, $status);
            self::assertSame(PHP_SESSION_NONE, session_status());
            self::assertSame([], $_SESSION);

            [$status, , $body] = $this->request('/mcp/health', cookies: ['KB_SID' => 'test-browser-session']);
            self::assertSame(200, $status);
            self::assertArrayNotHasKey('counters', json_decode($body, true, flags: JSON_THROW_ON_ERROR));

            [$status, , $body] = $this->request('/mcp/core', $this->memberHeader, 'tools/call', ['name' => 'get_me']);
            self::assertSame(200, $status);
            self::assertSame('route-member', json_decode(
                json_decode($body, true, flags: JSON_THROW_ON_ERROR)['result']['content'][0]['text'],
                true,
                flags: JSON_THROW_ON_ERROR,
            )['username']);
            self::assertSame(PHP_SESSION_NONE, session_status());
            self::assertSame($before, $db->table('sessions')->findAll());
        } finally {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_abort();
            }
        }
    }
}
