<?php

declare(strict_types=1);

namespace McpServerTests;

use CarmeloSantana\PHPAgents\Mcp\Server\ToolRegistry;
use CarmeloSantana\PHPAgents\Mcp\Server\ToolError;
use Dom\HTMLDocument;
use Kanboard\Core\Controller\Runner;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Log\Logger;
use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Core\Security\Role;
use Kanboard\Core\Session\FlashMessage;
use Kanboard\Core\Session\SessionManager;
use Kanboard\Plugin\McpServer\Controller\McpController;
use Kanboard\Plugin\McpServer\Mcp\ProcedureCaller;
use Kanboard\Plugin\McpServer\Ops\Audit;
use Kanboard\Plugin\McpServer\Ops\Limits;
use Kanboard\Plugin\McpServer\Ops\Metrics;
use Kanboard\Plugin\McpServer\Plugin;
use PHPUnit\Framework\TestCase;
use Pimple\Container;

require_once __DIR__ . '/KanboardFixture.php';

final class OpsTest extends TestCase
{
    private const IP_A = '192.0.2.10';
    private const IP_B = '192.0.2.11';

    private Container $container;
    private string $memberHeader;
    private string $adminHeader;
    private int $memberId;
    private int $adminId;

    protected function setUp(): void
    {
        $this->container = KanboardFixture::container();
        $this->container['route']->enable();
        $this->container['sessionManager'] = new class($this->container) extends SessionManager {
            public function open() {}
        };
        $this->container['flash'] = new FlashMessage($this->container);
        (new Plugin($this->container))->initialize();
        (new SchemaHandler($this->container))->loadSchema('McpServer');

        $suffix = bin2hex(random_bytes(6));
        [$this->memberId, $this->memberHeader] = $this->personalAuthorization('alice-' . $suffix, Role::APP_USER);
        [$this->adminId, $this->adminHeader] = $this->personalAuthorization('admin-' . $suffix, Role::APP_ADMIN);
    }

    protected function tearDown(): void
    {
        KanboardFixture::release($this->container ?? null);
    }

    public function testEachCallAuditsOnlyMetadataAndHealthShowsTheCountersToAdmins(): void
    {
        $sentinel = 'mcp-argument-' . bin2hex(random_bytes(16));
        $payload = [
            'name' => 'get_task',
            'arguments' => ['task_id' => $sentinel],
        ];
        self::assertSame(200, $this->rpc($this->memberHeader, params: $payload)->status);
        $response = $this->rpc($this->memberHeader, params: ['name' => 'get_me', 'arguments' => ['sentinel' => $sentinel]]);
        self::assertFalse(json_decode($response->body, true)['result']['isError']);

        $rows = $this->container['db']->table('mcpserver_audit')->asc('id')->findAll();
        self::assertCount(2, $rows);
        self::assertSame(['invalid', 'ok'], array_column($rows, 'outcome'));
        self::assertSame(['get_task', 'get_me'], array_column($rows, 'tool'));
        foreach ($rows as $row) {
            self::assertSame($this->memberId, (int) $row['user_id']);
            self::assertSame(self::IP_A, $row['ip']);
            self::assertGreaterThanOrEqual(0, (float) $row['ms']);
            self::assertGreaterThan(0, (int) $row['created_at']);
        }

        $pdo = $this->container['db']->getConnection();
        $tables = match ($pdo->getAttribute(\PDO::ATTR_DRIVER_NAME)) {
            'sqlite' => "SELECT name FROM sqlite_master WHERE type = 'table'",
            'mysql' => 'SHOW TABLES',
            'pgsql' => "SELECT tablename FROM pg_tables WHERE schemaname = current_schema()",
        };
        foreach ($pdo->query($tables)->fetchAll(\PDO::FETCH_COLUMN) as $table) {
            self::assertMatchesRegularExpression('/^[a-z_][a-z0-9_]*$/i', $table);
            $dump = serialize($pdo->query("SELECT * FROM $table")->fetchAll());
            self::assertFalse(str_contains($dump, $sentinel), "Argument was stored in $table");
        }

        $health = json_decode($this->rpc($this->adminHeader, action: 'health')->body, true);
        self::assertSame(2, $health['counters']['user'][$this->memberId]);
        self::assertSame(2, $health['counters']['ip'][self::IP_A]);
        self::assertSame(['get_me' => 1, 'get_task' => 1], $health['counters']['tool']);
        self::assertSame(['invalid' => 1, 'ok' => 1], $health['counters']['outcome']);
        self::assertArrayNotHasKey('counters', json_decode($this->rpc($this->memberHeader, action: 'health')->body, true));
        $rows = $this->container['db']->table(Audit::TABLE)->asc('id')->findAll();
        self::assertSame(['invalid', 'ok', 'ok', 'ok'], array_column($rows, 'outcome'));
        self::assertSame([$this->adminId, $this->memberId], array_map('intval', array_column(array_slice($rows, 2), 'user_id')));
        self::assertSame([null, null], array_column(array_slice($rows, 2), 'tool'));
    }

    public function testLatencyPercentilesUseTheLastThousandCalls(): void
    {
        $audit = new Audit($this->container['db'], $this->container['logger']);
        for ($i = 0; $i <= 1000; ++$i) {
            $audit->record($this->memberId, 'get_me', 'ok', $i === 0 ? 5000 : $i, self::IP_A);
        }
        $metrics = (new Metrics($this->container['db']))->snapshot();
        self::assertSame(1001, $metrics['outcome']['ok']);
        self::assertEquals(['p50' => 500, 'p95' => 950], $metrics['latency_ms']);
    }

    public function testObserveModeServesTheCallAndRecordsItWouldRefuse(): void
    {
        $this->settings(['mcpserver_limit_user_per_min' => '1']);
        self::assertSame(200, $this->rpc($this->memberHeader)->status);
        self::assertSame(200, $this->rpc($this->memberHeader, self::IP_B, 'core')->status);
        $metrics = (new Metrics($this->container['db']))->snapshot();
        self::assertSame(1, $metrics['would_refuse']['user_per_min']);
        self::assertSame(2, $metrics['outcome']['ok']);
    }

    public function testEnforcedUserLimitStopsDispatchAndReturnsRetryAfter(): void
    {
        $this->settings(['mcpserver_limits_mode' => 'enforce', 'mcpserver_limit_user_per_min' => '1']);
        self::assertSame(200, $this->rpc($this->memberHeader)->status);
        $response = $this->rpc($this->memberHeader, self::IP_B, 'core');
        $this->assertThrottled($response, 60);
        self::assertSame(200, $this->rpc($this->adminHeader)->status);
        self::assertSame(1, (new Metrics($this->container['db']))->snapshot()['outcome']['rate_limited']);
    }

    public function testFailedAuthLimitsUseIpAndIpPlusUsername(): void
    {
        $this->settings([
            'mcpserver_limits_mode' => 'enforce',
            'mcpserver_limit_failed_auth_ip_per_15min' => '11',
            'mcpserver_limit_failed_auth_ip_user_per_15min' => '10',
        ]);
        $wrong = explode(':', $this->memberHeader, 2)[0] . ':incorrect';
        for ($i = 0; $i < 10; ++$i) {
            self::assertSame(401, $this->rpc($wrong)->status);
        }
        $this->assertThrottled($this->rpc($wrong), 900);
        $this->assertThrottled($this->rpc($this->memberHeader), 900);
        self::assertSame(401, $this->rpc($wrong, self::IP_B)->status);
        self::assertSame(200, $this->rpc($this->memberHeader, self::IP_B)->status);
        self::assertSame(401, $this->rpc('Bearer another-user:incorrect')->status);
        $this->assertThrottled($this->rpc('Bearer another-user:incorrect'), 900);
        $this->assertThrottled($this->rpc($this->adminHeader), 900);
    }

    public function testHealthSharesTheFailedAuthBudgetAndAudit(): void
    {
        $this->settings([Limits::MODE => 'enforce', Limits::FAILED_IP => '1']);
        self::assertSame(200, $this->rpc('Bearer bogus:incorrect', action: 'health')->status);
        $this->assertThrottled($this->rpc($this->adminHeader), 900);
        $this->assertThrottled($this->rpc($this->adminHeader, action: 'health'), 900);
        $health = $this->rpc($this->adminHeader, self::IP_B, 'health');
        self::assertSame(200, $health->status);
        self::assertArrayHasKey('counters', json_decode($health->body, true));
        $rows = $this->container['db']->table(Audit::TABLE)->asc('id')->findAll();
        self::assertSame(['unauthenticated', 'rate_limited', 'rate_limited', 'ok'], array_column($rows, 'outcome'));
    }

    public function testObserveModeAllowsAuthenticationFromAnIpOverItsFailedAuthLimit(): void
    {
        $this->settings([Limits::FAILED_IP => '1', Limits::FAILED_IP_USER => '1']);
        $wrong = explode(':', $this->memberHeader, 2)[0] . ':incorrect';
        self::assertSame(401, $this->rpc($wrong)->status);
        self::assertSame(200, $this->rpc($this->memberHeader)->status);
        $metrics = (new Metrics($this->container['db']))->snapshot();
        self::assertSame(['failed_auth_ip_per_15min' => 1, 'failed_auth_ip_user_per_15min' => 1], $metrics['would_refuse']);
        self::assertSame(1, $metrics['outcome']['ok']);
    }

    public function testObserveModeDoesNotRecordAnonymousHealthAsAnUnauthenticatedRequest(): void
    {
        $this->settings([Limits::UNAUTH_IP => '1']);
        self::assertSame(401, $this->rpc()->status);
        self::assertSame(200, $this->rpc(action: 'health')->status);
        $metrics = (new Metrics($this->container['db']))->snapshot();
        self::assertSame([], $metrics['would_refuse']);
        self::assertSame(1, $metrics['outcome']['unauthenticated']);
    }

    public function testEnforceModeServesOneHundredAnonymousHealthProbesWithoutChargingTheirIp(): void
    {
        $this->settings([Limits::MODE => 'enforce', Limits::UNAUTH_IP => '1']);
        for ($i = 0; $i < 100; ++$i) {
            self::assertSame(200, $this->rpc(action: 'health')->status);
        }
        self::assertSame(401, $this->rpc()->status);
        $this->assertThrottled($this->rpc(), 60);
        $metrics = (new Metrics($this->container['db']))->snapshot();
        self::assertSame(1, $metrics['outcome']['unauthenticated']);
    }

    public function testAnonymousRequestsHaveTheirOwnIpLimit(): void
    {
        $this->settings([
            'mcpserver_limits_mode' => 'enforce',
            'mcpserver_limit_unauth_ip_per_min' => '2',
            'mcpserver_limit_failed_auth_ip_per_15min' => '1',
        ]);
        self::assertSame(401, $this->rpc()->status);
        self::assertSame(401, $this->rpc()->status);
        $this->assertThrottled($this->rpc(), 60);
        self::assertSame(401, $this->rpc(ip: self::IP_B)->status);
        self::assertSame(401, $this->rpc('Bearer bogus:incorrect', self::IP_B)->status);
        $this->assertThrottled($this->rpc('Bearer bogus:incorrect', self::IP_B), 900);
        self::assertSame(200, $this->rpc($this->memberHeader)->status);
    }

    public function testAdminDenialAuditsTheMemberAndLeavesFailedAuthBudgetAvailable(): void
    {
        $this->settings([
            'mcpserver_limits_mode' => 'enforce',
            'mcpserver_limit_failed_auth_ip_per_15min' => '1',
            'mcpserver_limit_failed_auth_ip_user_per_15min' => '1',
        ]);
        self::assertSame(403, $this->rpc($this->memberHeader, action: 'admin')->status);
        self::assertSame(403, $this->rpc($this->memberHeader, action: 'admin')->status);
        $wrong = explode(':', $this->memberHeader, 2)[0] . ':incorrect';
        self::assertSame(401, $this->rpc($wrong, action: 'admin')->status);
        $this->assertThrottled($this->rpc($wrong, action: 'admin'), 900);
        $rows = $this->container['db']->table('mcpserver_audit')->asc('id')->findAll();
        self::assertSame(['denied', 'denied', 'unauthenticated', 'rate_limited'], array_column($rows, 'outcome'));
        self::assertSame($this->memberId, (int) $rows[0]['user_id']);
        self::assertSame(2, (new Metrics($this->container['db']))->snapshot()['outcome']['denied']);
    }

    public function testBodyLimitObservesThenEnforces(): void
    {
        $this->settings(['mcpserver_max_body_bytes' => '16']);
        self::assertSame(200, $this->rpc($this->memberHeader)->status);
        self::assertSame(1, (new Metrics($this->container['db']))->snapshot()['would_refuse']['max_body_bytes']);
        $this->settings(['mcpserver_limits_mode' => 'enforce']);
        self::assertSame(413, $this->rpc($this->memberHeader)->status);
    }

    public function testAdminDenialsUseTheAuthenticatedUsersBudgetAcrossIps(): void
    {
        $this->settings([Limits::MODE => 'enforce', Limits::USER => '1', Limits::FAILED_IP => '1']);
        self::assertSame(403, $this->rpc($this->memberHeader, action: 'admin')->status);
        $this->assertThrottled($this->rpc($this->memberHeader, self::IP_B, 'admin'), 60);
        self::assertSame(200, $this->rpc($this->adminHeader, self::IP_B, 'admin')->status);
        $rows = $this->container['db']->table(Audit::TABLE)->asc('id')->findAll();
        self::assertSame(['denied', 'rate_limited', 'ok'], array_column($rows, 'outcome'));
        self::assertSame($this->memberId, (int) $rows[1]['user_id']);
    }

    public function testAuditPrunesExpiredRowsAtMostOnceAnHour(): void
    {
        $db = $this->container['db'];
        $this->insertAuditAt(time() - 31 * 86400, 'expired');
        $this->insertAuditAt(time() - 29 * 86400, 'retained');
        self::assertSame(200, $this->rpc($this->memberHeader)->status);
        self::assertSame(['retained', 'ok'], array_column($db->table(Audit::TABLE)->asc('id')->findAll(), 'outcome'));

        $this->insertAuditAt(time() - 32 * 86400, 'expired');
        self::assertSame(200, $this->rpc($this->memberHeader)->status);
        self::assertSame(1, $db->table(Audit::TABLE)->eq('outcome', 'expired')->count());

        self::assertTrue($db->table('settings')->eq('option', 'mcpserver_audit_last_pruned_at')->update([
            'value' => (string) (time() - 3601),
        ]));
        self::assertSame(200, $this->rpc($this->memberHeader)->status);
        self::assertSame(0, $db->table(Audit::TABLE)->eq('outcome', 'expired')->count());
    }

    public function testAuditRestoresAMissingPruneMarkerAndPrunesExpiredRows(): void
    {
        $db = $this->container['db'];
        $marker = $db->table('settings')->eq('option', 'mcpserver_audit_last_pruned_at');
        self::assertTrue($marker->remove());
        self::assertSame(0, $marker->count());
        $this->insertAuditAt(time() - 31 * 86400, 'expired');

        $before = time();
        self::assertSame(200, $this->rpc($this->memberHeader)->status);
        self::assertSame(1, $marker->count());
        $prunedAt = (int) $marker->findOneColumn('value');
        self::assertGreaterThanOrEqual($before, $prunedAt);
        self::assertLessThanOrEqual(time(), $prunedAt);
        self::assertSame(['ok'], array_column($db->table(Audit::TABLE)->asc('id')->findAll(), 'outcome'));
    }

    public function testMetricsIgnoreAuditRowsOlderThanOneDay(): void
    {
        $this->insertAuditAt(time() - 86460, 'expired');
        $this->insertAuditAt(time() - 86340, 'recent', 2);
        $metrics = (new Metrics($this->container['db']))->snapshot();
        self::assertSame(['recent' => 1], $metrics['outcome']);
        self::assertSame([self::IP_A => 1], $metrics['ip']);
        self::assertSame(['get_me' => 1], $metrics['tool']);
        self::assertSame([$this->memberId => 1], $metrics['user']);
        self::assertSame(['recent' => 1], $metrics['would_refuse']);
        self::assertSame(['p50' => 2.0, 'p95' => 2.0], $metrics['latency_ms']);
    }

    public function testAuditInsertFailureLogsOnlyASafeMessageAndServesTheCall(): void
    {
        $logger = new class extends Logger {
            public array $events = [];
            public function log($level, $message, array $context = [])
            {
                $this->events[] = [$level, $message, $context];
            }
        };
        $this->container['logger'] = $logger;
        $this->container['db']->getConnection()->exec('DROP TABLE mcpserver_audit');
        $response = $this->rpc($this->memberHeader, params: ['name' => 'get_me', 'arguments' => ['sentinel' => 'private-argument']]);
        self::assertSame(200, $response->status);
        self::assertFalse(json_decode($response->body, true)['result']['isError']);
        self::assertContains(['error', 'Unable to write the MCP audit event.', []], $logger->events);
        $logged = serialize($logger->events);
        self::assertStringNotContainsString('private-argument', $logged);
        self::assertStringNotContainsString(explode(':', $this->memberHeader, 2)[1], $logged);
    }

    /** @dataProvider outOfRangeIds */
    public function testGuardIdsDeniesOutOfRangeIds(array $params): void
    {
        ProcedureCaller::guardIds(['task_id' => 999999, 'column_ids' => [['2147483647', 2]], 'title' => '2147483648']);
        $this->expectException(ToolError::class);
        $this->expectExceptionMessageMatches('/\AAccess denied\z/');
        ProcedureCaller::guardIds($params);
    }

    public static function outOfRangeIds(): array
    {
        return [
            'top-level ID' => [['task_id' => 2147483648]],
            'numeric string ID' => [['task_id' => '-2147483649']],
            'nested ID list' => [['column_ids' => [[1, '2147483648']]]],
        ];
    }

    public function testGuardIdsLeavesFreeformMetadataAlone(): void
    {
        ProcedureCaller::guardIds(['task_id' => 1, 'values' => ['external_id' => '2147483648']]);
        $this->addToAssertionCount(1);
    }

    private function insertAuditAt(int $createdAt, string $outcome, float $ms = 99): void
    {
        self::assertTrue($this->container['db']->table(Audit::TABLE)->insert([
            'user_id' => $this->memberId, 'tool' => 'get_me', 'outcome' => $outcome,
            'ms' => $ms, 'ip' => self::IP_A, 'created_at' => $createdAt, 'would_refuse' => $outcome,
        ]));
    }

    public function testOpsStayOutOfTheToolSurface(): void
    {
        $register = $this->container['mcpServerRegisterTools'];
        $deny = '/\b(?:(?:get|save|set|update|remove)(?:Config|Settings)\w*|configModel|mcpserver_\w+)\b/i';
        foreach (['full', 'core', 'admin'] as $profile) {
            $registry = new ToolRegistry();
            $register($registry, $profile);
            foreach ($registry->forProfile($profile)->list() as $tool) {
                self::assertDoesNotMatchRegularExpression($deny, $tool->name);
            }
        }

        // Scan the registrations and their delegated handlers, including private helpers
        // and composite procedures that are only called in certain branches.
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__ . '/../Tools'));
        foreach ($files as $file) {
            if ($file->getExtension() === 'php') {
                $source = file_get_contents($file->getPathname());
                if ($file->getFilename() === 'Folded.php') {
                    $source = str_replace(
                        '$container[\'configModel\']->get(\'mcpserver_max_file_bytes\', self::DEFAULT_MAX_FILE_BYTES)',
                        '',
                        $source,
                    );
                }
                self::assertDoesNotMatchRegularExpression($deny, $source, $file->getFilename());
            }
        }
    }

    public function testSettingsRejectsNonAdminReadsAndWrites(): void
    {
        $user = $this->container['userModel']->getById($this->memberId);
        $this->container['userSession']->initialize($user);
        self::assertSame(403, $this->settingsRequest('show')->status);
        self::assertSame(403, $this->settingsRequest('save', ['mcpserver_limits_mode' => 'enforce'])->status);
        self::assertSame(403, $this->settingsRequest('confirmApply')->status);
        self::assertSame(403, $this->settingsRequest('applyRecommendations', [
            'confirmed' => '1',
            'csrf_token' => $this->container['token']->getCSRFToken(),
        ])->status);
        self::assertSame('observe', $this->container['configModel']->get('mcpserver_limits_mode', 'observe'));
    }

    public function testAdminCanViewOpsAndSaveOnlyLimitSettingsWithCsrf(): void
    {
        self::assertSame(200, $this->rpc($this->memberHeader, params: ['name' => 'get_me'])->status);
        $this->container['userSession']->initialize($this->container['userModel']->getById($this->adminId));
        $page = $this->settingsRequest('show');
        self::assertSame(200, $page->status);
        self::assertStringContainsString('Requests that would have been refused', $page->body);
        self::assertStringContainsString('name="mcpserver_limits_mode"', $page->body);
        self::assertStringContainsString('Recent audit events', $page->body);
        self::assertStringContainsString('get_me', $page->body);

        $values = ['mcpserver_limits_mode' => 'enforce', 'mcpserver_limit_user_per_min' => '17'] + Limits::DEFAULTS;
        self::assertSame(403, $this->settingsRequest('save', $values)->status);
        $values['csrf_token'] = $this->container['token']->getCSRFToken();
        $values['mcpserver_unexpected'] = 'should be ignored';
        $saved = $this->settingsRequest('save', $values);
        self::assertSame(200, $saved->status);
        self::assertArrayHasKey('x-ajax-redirect', $saved->headers);
        self::assertSame('enforce', $this->container['configModel']->getOption('mcpserver_limits_mode'));
        self::assertSame('17', $this->container['configModel']->getOption('mcpserver_limit_user_per_min'));
        self::assertFalse($this->container['configModel']->exists('mcpserver_unexpected'));
    }

    public function testInvalidLimitSaveShowsInlineErrorsAndLeavesSettingsUntouched(): void
    {
        $this->container['userSession']->initialize($this->container['userModel']->getById($this->adminId));
        $values = [
            Limits::USER => '0',
            Limits::MAX_BODY => '2147483648',
            Limits::MAX_FILE => '1234',
            'csrf_token' => $this->container['token']->getCSRFToken(),
        ] + Limits::DEFAULTS;
        $response = $this->settingsRequest('save', $values);

        self::assertSame(422, $response->status);
        $document = HTMLDocument::createFromString($response->body, LIBXML_NOERROR);
        self::assertSame('2 fields need fixing', trim($document->querySelector('[data-part="state"]')->textContent));
        foreach ([Limits::USER, Limits::MAX_BODY] as $key) {
            $field = $document->querySelector('[name="' . $key . '"][aria-invalid="true"]');
            self::assertNotNull($field);
            self::assertSame($values[$key], $field->getAttribute('value'));
            $error = $field->closest('[data-slot="setting"]')->querySelector('[data-part="error"]:not([hidden])');
            self::assertNotNull($error);
            self::assertNotEmpty(trim($error->textContent));
            self::assertContains($error->id, explode(' ', $field->getAttribute('aria-describedby')));
        }
        self::assertSame('1234', $document->querySelector('[name="' . Limits::MAX_FILE . '"]')->getAttribute('value'));
        self::assertFalse($this->container['configModel']->exists(Limits::MAX_FILE));
    }

    public function testApplyRecommendationsRefusesWithoutConfirmation(): void
    {
        $this->container['userSession']->initialize($this->container['userModel']->getById($this->adminId));
        $this->settings([Limits::MAX_BODY => '1234']);
        (new Metrics($this->container['db']))->recordBodySize(21);
        $csrf = $this->container['token']->getCSRFToken();

        self::assertSame(403, $this->settingsRequest('applyRecommendations')->status);
        self::assertSame(403, $this->settingsRequest('applyRecommendations', ['csrf_token' => $csrf])->status);
        self::assertSame(403, $this->settingsRequest('applyRecommendations', [
            'csrf_token' => $csrf,
            'confirmed' => '0',
        ])->status);
        self::assertSame(403, $this->settingsRequest('applyRecommendations', ['confirmed' => '1'])->status);
        self::assertSame('1234', $this->container['configModel']->getOption(Limits::MAX_BODY));
    }

    private function settingsRequest(string $action, array $values = []): Response
    {
        $response = $this->prepareResponse();
        $query = ['plugin' => 'McpServer', 'controller' => 'SettingsController', 'action' => $action];
        $this->container['request'] = new Request($this->container, [
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
            'REQUEST_METHOD' => $values === [] ? 'GET' : 'POST',
            'REQUEST_URI' => '/?' . http_build_query($query),
            'PHP_SELF' => '/index.php',
        ], $query, $values);
        $this->container['router']->dispatch();
        (new Runner($this->container))->execute();
        return $response;
    }

    private function personalAuthorization(string $username, string $role): array
    {
        $token = bin2hex(random_bytes(32));
        $id = KanboardFixture::agent($this->container, $username, $token);
        $this->container['db']->table('users')->eq('id', $id)->update(['role' => $role]);
        return [$id, 'Bearer ' . $username . ':' . $token];
    }

    private function settings(array $values): void
    {
        self::assertTrue($this->container['configModel']->save($values));
        $this->container['memoryCache']->flush();
    }

    private function rpc(?string $authorization = null, string $ip = self::IP_A, string $action = 'full', array $params = []): Response
    {
        $_SESSION = [];
        $this->container['request'] = new class($this->container, [
            'REQUEST_METHOD' => $action === 'health' ? 'GET' : 'POST',
            'HTTP_AUTHORIZATION' => $authorization ?? '',
            'REMOTE_ADDR' => $ip,
        ]) extends Request {
            public string $body;

            public function getBody(): string
            {
                return $this->body;
            }
        };
        $this->container['request']->body = json_encode([
            'jsonrpc' => '2.0', 'id' => 1, 'method' => $params === [] ? 'ping' : 'tools/call', 'params' => (object) $params,
        ], JSON_THROW_ON_ERROR);
        $response = $this->prepareResponse();
        (new McpController($this->container))->$action();
        return $response;
    }

    private function prepareResponse(): Response
    {
        return $this->container['response'] = new class($this->container) extends Response {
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
    }

    private function assertThrottled(Response $response, int $window): void
    {
        self::assertSame(429, $response->status);
        self::assertGreaterThanOrEqual(1, (int) ($response->headers['retry-after'] ?? 0));
        self::assertLessThanOrEqual($window, (int) $response->headers['retry-after']);
    }
}
