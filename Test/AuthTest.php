<?php

declare(strict_types=1);

namespace McpServerTests;

use McpServerVendor\PHPAgents\Mcp\Server\CallContext;
use McpServerVendor\PHPAgents\Mcp\Server\Server;
use McpServerVendor\PHPAgents\Mcp\Server\Tool;
use McpServerVendor\PHPAgents\Mcp\Server\ToolError;
use McpServerVendor\PHPAgents\Mcp\Server\ToolRegistry;
use JsonRPC\Exception\ResponseException;
use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\McpServer\Auth\TokenStore;
use Kanboard\Plugin\McpServer\Mcp\KanboardAuthenticator;
use Kanboard\Plugin\McpServer\Mcp\ProcedureCaller;
use PHPUnit\Framework\TestCase;
use Pimple\Container;

require_once __DIR__ . '/KanboardFixture.php';
require_once __DIR__ . '/../vendor-mcp-server/autoload.php';

final class AuthTest extends TestCase
{
    private Container $container;
    private string $token;
    private int $userId;
    private TokenStore $store;

    protected function setUp(): void
    {
        $this->container = KanboardFixture::container();
        (new SchemaHandler($this->container))->loadSchema('McpServer');
        $this->store = new TokenStore($this->container['db']);
        $this->token = bin2hex(random_bytes(16));
        $this->userId = KanboardFixture::agent($this->container, 'agent', $this->token);
    }

    protected function tearDown(): void
    {
        KanboardFixture::release($this->container ?? null);
    }

    public function testPersonalTokenInitializesTheCallerSession(): void
    {
        $user = $this->authenticate();
        self::assertSame('agent', $user['username'] ?? null);
        self::assertTrue($this->container['userSession']->isLogged());
        self::assertSame($this->userId, $this->container['userSession']->getId());
        self::assertSame(Role::APP_USER, $this->container['userSession']->getRole());
    }

    public function testMcpTokenInitializesTheCallerSessionWithItsScope(): void
    {
        $issued = $this->store->issue($this->userId, 'laptop', 'read', null);
        $identity = (new KanboardAuthenticator($this->container))->authenticate('agent', $issued['token']);

        self::assertSame('read', $identity['mcp_token_scope'] ?? null);
        self::assertFalse($identity['mcp_token_legacy']);
        self::assertArrayNotHasKey('api_access_token', $identity);
        self::assertTrue($this->container['userSession']->isLogged());
        self::assertSame($this->userId, $this->container['userSession']->getId());
    }

    public function testCoreTokenStillWorksAndIsTaggedLegacy(): void
    {
        $identity = $this->authenticate();

        self::assertSame('write', $identity['mcp_token_scope'] ?? null);
        self::assertTrue($identity['mcp_token_legacy']);
    }

    public function testTokenOfAnotherUserIsRefused(): void
    {
        $bobId = KanboardFixture::agent($this->container, 'bob', 'bob-core-token');
        $issued = $this->store->issue($bobId, 'laptop', 'read', null);
        $log = tempnam(sys_get_temp_dir(), 'mcp-auth-log');
        $previous = ini_set('error_log', $log);
        try {
            self::assertNull((new KanboardAuthenticator($this->container))->authenticate('agent', $issued['token']));
            $lines = file($log, FILE_IGNORE_NEW_LINES);
        } finally {
            ini_set('error_log', (string) $previous);
            unlink($log);
        }

        self::assertFalse($this->container['userSession']->isLogged());
        self::assertCount(1, $lines);
        self::assertStringContainsString('Kanboard: user agent authentication failure with IP address:', $lines[0]);
    }

    public function testExpiredOrRevokedTokenIsRefused(): void
    {
        $authenticator = new KanboardAuthenticator($this->container);
        $expiring = $this->store->issue($this->userId, 'expiring', 'read', time() + 3600);
        $revoked = $this->store->issue($this->userId, 'revoked', 'write', null);
        self::assertNotNull($authenticator->authenticate('agent', $expiring['token']));
        self::assertNotNull($authenticator->authenticate('agent', $revoked['token']));

        self::assertTrue($this->container['db']->table(TokenStore::TABLE)->eq('id', $expiring['id'])->update([
            'expires_at' => time() - 1,
        ]));
        self::assertTrue($this->store->revoke($revoked['id'], $this->userId));

        $_SESSION = [];
        self::assertNull($authenticator->authenticate('agent', $expiring['token']));
        self::assertNull($authenticator->authenticate('agent', $revoked['token']));
        self::assertFalse($this->container['userSession']->isLogged());
    }

    public function testInactiveOrLockedOwnerIsRefused(): void
    {
        $authenticator = new KanboardAuthenticator($this->container);
        $issued = $this->store->issue($this->userId, 'laptop', 'read', null);
        $owner = $this->container['db']->table('users')->eq('id', $this->userId);

        self::assertTrue($owner->update(['is_active' => 0]));
        self::assertNull($authenticator->authenticate('agent', $issued['token']));
        self::assertFalse($this->container['userSession']->isLogged());

        self::assertTrue($owner->update(['is_active' => 1]));
        self::assertTrue($this->container['userLockingModel']->lock('agent', 30));
        self::assertNull($authenticator->authenticate('agent', $issued['token']));
        self::assertFalse($this->container['userSession']->isLogged());
    }

    public function testKbmcpShapedTokenNeverFallsBackToTheCoreToken(): void
    {
        $token = 'kbmcp_1_' . str_repeat('a', 64);
        self::assertTrue($this->container['db']->table('users')->eq('id', $this->userId)->update([
            'api_access_token' => $token,
        ]));

        self::assertNull((new KanboardAuthenticator($this->container))->authenticate('agent', $token));
        self::assertFalse($this->container['userSession']->isLogged());
    }

    public function testWrongTokenIsRefused(): void
    {
        $user = (new KanboardAuthenticator($this->container))->authenticate('agent', bin2hex(random_bytes(16)));
        self::assertNull($user);
        self::assertFalse($this->container['userSession']->isLogged());
    }

    public function testAFailureLogLineCannotBeForgedThroughTheUsername(): void
    {
        // Mutation: log the decoded username as is, so \n starts a second fail2ban line.
        $log = tempnam(sys_get_temp_dir(), 'mcp-auth-log');
        $previous = ini_set('error_log', $log);
        try {
            $forged = "agent\nKanboard: user admin authentication failure with IP address: 198.51.100.7\r\x7f";
            self::assertNull((new KanboardAuthenticator($this->container))->authenticate($forged, 'bad'));
            $lines = file($log, FILE_IGNORE_NEW_LINES);
        } finally {
            ini_set('error_log', (string) $previous);
            unlink($log);
        }
        self::assertCount(1, $lines);
        self::assertStringContainsString('Kanboard: user agentKanboard: user admin', $lines[0]);
        self::assertDoesNotMatchRegularExpression('/[\x00-\x1f\x7f]/', $lines[0]);
    }

    public function testJsonrpcIsRefusedEvenWithAValidPersonalToken(): void
    {
        // Give the reserved name valid credentials so removing its explicit guard fails this test.
        KanboardFixture::agent($this->container, 'jsonrpc', $this->token);
        $this->container['configModel']->save(['api_token' => $this->token]);
        $user = (new KanboardAuthenticator($this->container))->authenticate('jsonrpc', $this->token);
        self::assertNull($user);
        self::assertFalse($this->container['userSession']->isLogged());
    }

    public function testLockedUserIsRefused(): void
    {
        self::assertTrue($this->container['userLockingModel']->lock('agent'));
        self::assertNull($this->authenticate());
        self::assertFalse($this->container['userSession']->isLogged());
    }

    public function testLockedUserStillRunsTheTokenLookup(): void
    {
        // Locked, unknown and wrong-token callers do the same database work. Mutation: check isLocked first.
        self::assertTrue($this->container['userLockingModel']->lock('agent'));
        $queries = $this->queriesDuring(fn () => self::assertNull($this->authenticate()));
        self::assertNotEmpty(array_filter($queries, static fn (string $sql) => str_contains($sql, 'api_access_token')));
    }

    public function testUnknownUserStillRunsTheTokenLookup(): void
    {
        $issued = $this->store->issue($this->userId, 'laptop', 'read', null);
        $authenticator = new KanboardAuthenticator($this->container);

        $queries = $this->queriesDuring(fn () => self::assertNull($authenticator->authenticate('unknown', $issued['token'])));

        self::assertMatchesRegularExpression('/\bSELECT\b[^\n]*\b' . TokenStore::TABLE . '\b/i', implode("\n", $queries));
        self::assertFalse($this->container['userSession']->isLogged());
    }

    public function testCredentialsWithNulOrInvalidUtf8NeverReachTheDatabase(): void
    {
        // Postgres rejects NUL and invalid UTF-8 in text parameters. Mutation: check only mb_check_encoding.
        foreach ([["agent\0x", $this->token], ['agent', "tok\0en"], ["agent\xff", $this->token], ['agent', "\xff"]] as [$user, $token]) {
            $queries = $this->queriesDuring(fn () => self::assertNull((new KanboardAuthenticator($this->container))->authenticate($user, $token)));
            self::assertSame([], array_values(array_filter($queries, static fn (string $sql) => str_contains($sql, 'users'))), bin2hex($user . ':' . $token));
        }
    }

    /** @return list<string> the SQL run while $run ran */
    private function queriesDuring(callable $run): array
    {
        $db = $this->container['db'];
        $db->getStatementHandler()->withLogging();
        $before = count($db->getLogMessages());
        $log = tempnam(sys_get_temp_dir(), 'mcp-auth-log');
        $previous = ini_set('error_log', $log);
        try {
            $run();
            return array_map('strval', array_slice($db->getLogMessages(), $before));
        } finally {
            ini_set('error_log', (string) $previous);
            unlink($log);
        }
    }

    public function testAnonymousCallerCannotReadTaskFromPrivateProject(): void
    {
        $projectId = $this->container['projectModel']->create(['name' => 'Private project']);
        $taskId = $this->container['taskCreationModel']->create(['project_id' => $projectId, 'title' => 'Private task']);
        $params = ['task_id' => $taskId];

        // Establish that Kanboard would reveal this task if the caller reached the procedure.
        $handler = $this->container['api']->getProcedureHandler();
        self::assertSame('Private task', $handler->executeProcedure('getTask', $params)['title']);

        $this->expectException(ToolError::class);
        $this->expectExceptionMessageMatches('/^not authenticated$/');
        (new ProcedureCaller($this->container))->call('getTask', $params);
    }

    public function testNonMemberIsDeniedByKanboardPermissions(): void
    {
        $projectId = $this->container['projectModel']->create(['name' => 'Private project']);
        $params = ['project_id' => $projectId];
        $this->authenticate();
        $caller = new ProcedureCaller($this->container);

        $this->expectException(ToolError::class);
        $this->expectExceptionMessageMatches('/^Access denied/');
        $caller->call('getProjectById', $params);
    }

    public function testFalseProcedureResultBecomesAnErrorNamingTheProcedure(): void
    {
        $this->authenticate();

        $this->expectException(ToolError::class);
        $this->expectExceptionMessage('getProjectByName');
        (new ProcedureCaller($this->container))->call('getProjectByName', ['name' => 'Missing project']);
    }

    public function testProcedureErrorRetainsMessageCodeAndData(): void
    {
        $this->authenticate();
        $caller = $this->overflowCaller();

        try {
            $caller->call('testOverflow', []);
            self::fail('Expected ToolError');
        } catch (ToolError $error) {
            self::assertSame('context_overflow', $error->getMessage());
            self::assertSame(-32001, $error->errorCode);
            self::assertSame(['needed' => 150, 'budget' => 100], $error->data);
            self::assertInstanceOf(ResponseException::class, $error->getPrevious());
        }
    }

    public function testProcedureErrorAppearsAsStructuredMcpToolError(): void
    {
        $user = $this->authenticate();
        $caller = $this->overflowCaller();
        $registry = new ToolRegistry();
        $registry->add(new Tool(
            'test_overflow',
            'Report a context overflow',
            ['type' => 'object'],
            static fn (array $args) => $caller->call('testOverflow', $args),
            profiles: ['core'],
        ));
        $response = (new Server($registry))->dispatch([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => 'test_overflow'],
        ], new CallContext($user, 'core'));

        self::assertTrue($response['result']['isError']);
        self::assertSame('context_overflow', $response['result']['content'][0]['text']);
        self::assertSame([
            'code' => -32001,
            'message' => 'context_overflow',
            'data' => ['needed' => 150, 'budget' => 100],
        ], $response['result']['structuredContent'] ?? null);
    }

    private function authenticate(): ?array
    {
        return (new KanboardAuthenticator($this->container))->authenticate('agent', $this->token);
    }

    private function overflowCaller(): ProcedureCaller
    {
        $this->container['api']->getProcedureHandler()->withCallback('testOverflow', static function (): never {
            throw new ResponseException('context_overflow', -32001, null, ['needed' => 150, 'budget' => 100]);
        });
        return new ProcedureCaller($this->container);
    }
}
