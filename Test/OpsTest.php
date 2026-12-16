<?php

declare(strict_types=1);

namespace McpServerTests;

use McpServerVendor\PHPAgents\Mcp\Server\ToolRegistry;
use McpServerVendor\PHPAgents\Mcp\Server\ToolError;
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
use Kanboard\Plugin\McpServer\Ops\BodyLimit;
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

    public function testBadTokensNeverTouchTheUsersWebLoginState(): void
    {
        // Mutation: count, lock or captcha-charge a bearer failure; any of them lets strangers lock a user out.
        $username = $this->memberUsername();
        $captcha = $this->container['configModel']->getOption('captcha_data', '{}');
        for ($i = 0; $i < 20; ++$i) {
            // One failure per IP, so every attempt reaches the authenticator.
            self::assertSame(401, $this->rpc('Bearer ' . $username . ':incorrect', '198.51.100.' . ($i + 1))->status);
        }
        self::assertSame(0, (int) $this->container['userLockingModel']->getFailedLogin($username));
        self::assertFalse($this->container['userLockingModel']->isLocked($username));
        self::assertSame($captcha, $this->container['configModel']->getOption('captcha_data', '{}'));
        self::assertSame(200, $this->rpc($this->memberHeader)->status);
    }

    public function testBruteForceFromOneIpIsBlockedBeforeTheRightTokenEvenInObserveMode(): void
    {
        // Mutations: let observe mode only record failed-auth limits, or raise the defaults to the lockout.
        self::assertLessThan(BRUTEFORCE_LOCKDOWN, Limits::DEFAULTS[Limits::FAILED_IP_USER]);
        self::assertLessThan(BRUTEFORCE_LOCKDOWN, Limits::DEFAULTS[Limits::FAILED_IP]);
        $username = $this->memberUsername();
        $statuses = [];
        for ($i = 0; $i < Limits::DEFAULTS[Limits::FAILED_IP_USER] + 1; ++$i) {
            $statuses[] = $this->rpc('Bearer ' . $username . ':guess-' . $i)->status;
        }
        self::assertSame(429, end($statuses), 'the last guess is refused');
        self::assertCount(Limits::DEFAULTS[Limits::FAILED_IP_USER], array_filter($statuses, static fn (int $s) => $s === 401));

        $response = $this->rpc($this->memberHeader, params: ['name' => 'get_me', 'arguments' => (object) []]);
        $this->assertThrottled($response, 900);
        self::assertStringNotContainsString($username, $response->body);
        $last = $this->container['db']->table(Audit::TABLE)->desc('id')->findOne();
        self::assertSame(['rate_limited', null], [$last['outcome'], $last['tool']], 'no tool ran');

        // Per IP and IP+username, never per username alone: the user still works from elsewhere.
        self::assertSame(200, $this->rpc($this->memberHeader, self::IP_B)->status);
    }

    public function testRotatingForwardedForDoesNotEscapeTheLimits(): void
    {
        // Mutation: key the limits on Kanboard's getIpAddress, which trusts the left-most X-Forwarded-For.
        $username = $this->memberUsername();
        for ($i = 0; $i < Limits::DEFAULTS[Limits::FAILED_IP_USER]; ++$i) {
            self::assertSame(401, $this->rpc('Bearer ' . $username . ':guess-' . $i, forwardedFor: '198.51.100.' . ($i + 1))->status);
        }
        $this->assertThrottled($this->rpc($this->memberHeader, forwardedFor: '198.51.100.99'), 900);
    }

    public function testIpv4MappedAndPlainAddressesShareABucket(): void
    {
        $username = $this->memberUsername();
        foreach (['::ffff:' . self::IP_A, self::IP_A, '::ffff:' . self::IP_A] as $i => $ip) {
            self::assertSame(401, $this->rpc('Bearer ' . $username . ':guess-' . $i, $ip)->status);
        }
        $this->assertThrottled($this->rpc($this->memberHeader, self::IP_A), 900);
    }

    public function testParallelValidCallsAreNeverRefused(): void
    {
        // Six attempts reserved at once, none verified yet: a seventh valid call still gets through.
        // Mutation: count in-flight attempts as failures, which refused the fourth parallel valid call.
        $held = [];
        for ($i = 0; $i < 6; ++$i) {
            $held[] = $this->limits()->reserveAuth(self::IP_A, $this->memberUsername());
        }
        self::assertNotContains(null, $held);
        self::assertSame(200, $this->rpc($this->memberHeader)->status);
        foreach ($held as $reservation) {
            $this->limits()->releaseAuth($reservation);
        }
        for ($i = 0; $i < 6; ++$i) {
            self::assertSame(200, $this->rpc($this->memberHeader)->status);
        }
    }

    public function testABurstOfBadTokensIsCappedThenRefused(): void
    {
        // Twenty attempts reserved at once, before any verifies: at most limit + in-flight cap reach
        // verification, and once they commit as failures the next attempt is refused.
        // Mutation: check committed failures only, so the whole burst is verified.
        $admitted = [];
        for ($i = 0; $i < 20; ++$i) {
            $reservation = $this->limits()->reserveAuth(self::IP_A, $this->memberUsername());
            if ($reservation !== null) {
                $admitted[] = $reservation;
            }
        }
        self::assertLessThanOrEqual(Limits::DEFAULTS[Limits::FAILED_IP_USER] + Limits::IN_FLIGHT_IP_USER, count($admitted));
        self::assertGreaterThanOrEqual(Limits::DEFAULTS[Limits::FAILED_IP_USER], count($admitted));
        foreach ($admitted as $reservation) {
            $this->limits()->failAuth($reservation);
        }
        $this->assertThrottled($this->rpc($this->memberHeader), 900);
    }

    public function testCrashedReservationsExpire(): void
    {
        // A request that dies between reserve and release must not hold its slot forever.
        for ($i = 0; $i < Limits::IN_FLIGHT_IP_USER; ++$i) {
            self::assertNotNull($this->limits()->reserveAuth(self::IP_A, $this->memberUsername()));
        }
        self::assertNull($this->limits()->reserveAuth(self::IP_A, $this->memberUsername()), 'in-flight cap reached');
        $this->container['db']->table('mcpserver_auth_reservations')->update(['expires_at' => time() - 1]);
        self::assertSame(200, $this->rpc($this->memberHeader)->status);
    }

    private function limits(): Limits
    {
        return new Limits($this->container['db'], $this->container['configModel']);
    }

    public function testSuccessfulRequestsDoNotUseTheFailedAuthBudget(): void
    {
        for ($i = 0; $i < 10; ++$i) {
            self::assertSame(200, $this->rpc($this->memberHeader)->status);
        }
        for ($i = 0; $i < Limits::DEFAULTS[Limits::FAILED_IP_USER]; ++$i) {
            self::assertSame(401, $this->rpc('Bearer ' . $this->memberUsername() . ':guess-' . $i)->status);
        }
    }

    public function testUnicodeVariantsOfAUsernameShareOneBucket(): void
    {
        // Case, composed/decomposed and compatibility forms of a real and of an unknown username.
        // Mutation: key on strtolower bytes, so each variant gets three fresh guesses.
        $suffix = bin2hex(random_bytes(3));
        $real = "jos\u{e9}-$suffix";
        $token = bin2hex(random_bytes(16));
        KanboardFixture::agent($this->container, $real, $token);
        $series = [
            [self::IP_A, ["JOS\u{c9}-$suffix", "jose\u{301}-$suffix", "\u{ff4a}os\u{e9}-$suffix"], "Basic " . base64_encode("$real:$token")],
            [self::IP_B, ["GH\u{d6}ST-$suffix", "gho\u{308}st-$suffix", "\u{ff47}h\u{f6}st-$suffix"], "Basic " . base64_encode("gh\u{f6}st-$suffix:x")],
        ];
        $answers = [];
        foreach ($series as [$ip, $variants, $last]) {
            $statuses = [];
            foreach ($variants as $variant) {
                $statuses[] = $this->rpc('Basic ' . base64_encode("$variant:wrong"), $ip)->status;
            }
            $statuses[] = $this->rpc($last, $ip)->status;
            $answers[] = $statuses;
        }
        self::assertSame([[401, 401, 401, 429], [401, 401, 401, 429]], $answers, 'same answers whether the user exists or not');
    }

    public function testUsernamesAndTokensThatAreNotUtf8AreUnknownUsers(): void
    {
        // Postgres rejects invalid UTF-8 in a query parameter, so such a name must never reach the database: it
        // answers exactly like any unknown user (401 until the limit, then 429) and a bad-UTF-8 token is a bad token.
        $series = [
            [self::IP_A, "agent\xff\xfe"],
            [self::IP_B, 'ghost-' . bin2hex(random_bytes(4))],
        ];
        $answers = [];
        foreach ($series as [$ip, $username]) {
            $statuses = [];
            for ($i = 0; $i <= Limits::DEFAULTS[Limits::FAILED_IP_USER]; ++$i) {
                $response = $this->rpc('Basic ' . base64_encode("$username:wrong-$i"), $ip);
                unset($response->headers['retry-after']);
                $statuses[] = [$response->status, $response->headers, $response->body];
            }
            $answers[] = $statuses;
        }
        self::assertSame(401, $answers[0][0][0]);
        self::assertSame(429, $answers[0][Limits::DEFAULTS[Limits::FAILED_IP_USER]][0]);
        self::assertSame($answers[1], $answers[0]);

        $badToken = $this->rpc('Basic ' . base64_encode($this->memberUsername() . ":\xff\xfe"), '192.0.2.50');
        self::assertSame(401, $badToken->status);
        self::assertSame(200, $this->rpc($this->memberHeader, '192.0.2.50')->status);
    }

    public function testAccentVariantsShareABucketWhetherOrNotTheUserExists(): void
    {
        // A MySQL accent-insensitive collation matches "jose" to an account "josé". The key strips accents for
        // every name and never looks at users, so the answers cannot tell whether the account exists.
        // Mutation: substitute the stored username when the lookup finds one.
        self::assertTrue((new \ReflectionMethod(Limits::class, 'usernameKey'))->isStatic(), 'the key cannot query users');
        $suffix = bin2hex(random_bytes(3));
        $token = bin2hex(random_bytes(16));
        KanboardFixture::agent($this->container, "jos\u{e9}-$suffix", $token);
        $answers = [];
        foreach ([[self::IP_A, "jose-$suffix", "jos\u{e9}-$suffix:$token"], [self::IP_B, "ghost-$suffix", "gh\u{f6}st-$suffix:x"]] as [$ip, $plain, $last]) {
            $statuses = [];
            for ($i = 0; $i < Limits::DEFAULTS[Limits::FAILED_IP_USER]; ++$i) {
                $statuses[] = $this->rpc('Basic ' . base64_encode("$plain:wrong"), $ip)->status;
            }
            $statuses[] = $this->rpc('Basic ' . base64_encode($last), $ip)->status;
            $answers[] = $statuses;
        }
        self::assertSame([[401, 401, 401, 429], [401, 401, 401, 429]], $answers);
    }

    public function testUnknownUserLooksExactlyLikeABadToken(): void
    {
        // Mutation: answer differently, or skip the failed-auth charge, for a username that does not exist.
        $settings = [Limits::FAILED_IP_USER => '1', Limits::FAILED_IP => '9'];
        $this->settings($settings);
        $known = [$this->rpc('Bearer ' . $this->memberUsername() . ':incorrect'), $this->rpc('Bearer ' . $this->memberUsername() . ':incorrect')];
        $ghost = 'ghost-' . bin2hex(random_bytes(4));
        $unknown = [$this->rpc('Bearer ' . $ghost . ':incorrect', self::IP_B), $this->rpc('Bearer ' . $ghost . ':incorrect', self::IP_B)];
        foreach ([0, 1] as $i) {
            unset($known[$i]->headers['retry-after'], $unknown[$i]->headers['retry-after']);
            self::assertSame([$known[$i]->status, $known[$i]->headers, $known[$i]->body], [$unknown[$i]->status, $unknown[$i]->headers, $unknown[$i]->body]);
        }
        self::assertSame([401, 429], [$unknown[0]->status, $unknown[1]->status]);
    }

    public function testFailureLogLinesCarryNoUnicodeLineBreaksOrBidiControls(): void
    {
        // Mutation: strip only ASCII controls, or log invalid UTF-8 raw.
        $lines = $this->errorLog(function (): void {
            foreach (["\u{2028}", "\u{2029}", "\u{0085}", "\u{202E}"] as $i => $control) {
                // Basic, so the decoded username may carry spaces and any UTF-8, as the gate's exploit did.
                $this->rpc('Basic ' . base64_encode("agent{$control}Kanboard user admin failed from 198.51.100.7:bad"), '203.0.113.' . ($i + 1));
            }
            $this->rpc('Basic ' . base64_encode("agent\xff\xfe:bad"), '203.0.113.9');
        });
        self::assertCount(5, $lines, implode("\n", $lines));
        foreach (array_slice($lines, 0, 4) as $line) {
            self::assertStringContainsString('Kanboard: user agentKanboard user admin failed from 198.51.100.7 authentication failure', $line);
            self::assertDoesNotMatchRegularExpression('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', $line);
        }
        self::assertTrue(mb_check_encoding($lines[4], 'UTF-8'));
        self::assertStringContainsString('Kanboard: user hex:6167656e74fffe authentication failure', $lines[4]);
    }

    /** @return list<string> the error_log lines written while $run ran */
    private function errorLog(callable $run): array
    {
        $log = tempnam(sys_get_temp_dir(), 'mcp-auth-log');
        $previous = ini_set('error_log', $log);
        try {
            $run();
            return preg_replace('/^\[[^\]]*\] /', '', file($log, FILE_IGNORE_NEW_LINES));
        } finally {
            ini_set('error_log', (string) $previous);
            unlink($log);
        }
    }

    private function memberUsername(): string
    {
        return substr(explode(':', $this->memberHeader, 2)[0], strlen('Bearer '));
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

    public function testObserveModeStillEnforcesFailedAuthLimits(): void
    {
        // Observe mode records the other limits; the brute-force guard always refuses.
        $this->settings([Limits::FAILED_IP => '1', Limits::FAILED_IP_USER => '1']);
        $wrong = explode(':', $this->memberHeader, 2)[0] . ':incorrect';
        self::assertSame(401, $this->rpc($wrong)->status);
        $this->assertThrottled($this->rpc($this->memberHeader), 900);
        $metrics = (new Metrics($this->container['db']))->snapshot();
        self::assertSame([], $metrics['would_refuse']);
        self::assertSame(1, $metrics['outcome']['rate_limited']);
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

    public function testOversizedBodyIsRefusedBeforeAuthenticationInObserveMode(): void
    {
        $opened = false;
        $this->container['mcpServerInput'] = $this->container->protect(static function () use (&$opened) {
            $opened = true;
            return fopen('php://memory', 'w+b');
        });
        $response = $this->rpcWithoutInput(['CONTENT_LENGTH' => (string) (BodyLimit::HARD_MAX + 1)]);
        self::assertSame(413, $response->status);
        self::assertFalse($opened, 'a declared oversized body is refused without reading it');
    }

    public function testUndeclaredOversizedBodyStopsAtTheHardCap(): void
    {
        $this->input(str_repeat(' ', BodyLimit::HARD_MAX + 1));
        $response = $this->rpcWithoutInput([]);
        self::assertSame(413, $response->status);
    }

    private function rpcWithoutInput(array $server): Response
    {
        $_SESSION = [];
        $this->container['request'] = new class($this->container, $server + [
            'REQUEST_METHOD' => 'POST',
            'REMOTE_ADDR' => self::IP_A,
        ]) extends Request {
            public function getBody(): string
            {
                throw new \LogicException('unbounded read');
            }
        };
        $response = $this->prepareResponse();
        (new McpController($this->container))->full();
        return $response;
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
        if ((new \ReflectionMethod(Logger::class, 'log'))->hasReturnType()) {
            $logger = new class extends Logger {
                public array $events = [];
                public function log($level, \Stringable|string $message, array $context = []): void
                {
                    $this->events[] = [$level, $message, $context];
                }
            };
        } else {
            $logger = new class extends Logger {
                public array $events = [];
                public function log($level, $message, array $context = [])
                {
                    $this->events[] = [$level, $message, $context];
                }
            };
        }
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
    #[\PHPUnit\Framework\Attributes\DataProvider('outOfRangeIds')]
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

    private function rpc(?string $authorization = null, string $ip = self::IP_A, string $action = 'full', array $params = [], string $forwardedFor = '', array $server = []): Response
    {
        $_SESSION = [];
        $this->container['request'] = new class($this->container, $server + [
            'REQUEST_METHOD' => $action === 'health' ? 'GET' : 'POST',
            'HTTP_AUTHORIZATION' => $authorization ?? '',
            'REMOTE_ADDR' => $ip,
            'HTTP_X_FORWARDED_FOR' => $forwardedFor,
        ]) extends Request {
            public function getBody(): string
            {
                throw new \LogicException('The MCP endpoint reads its body through mcpServerInput, bounded.');
            }
        };
        $this->input(json_encode([
            'jsonrpc' => '2.0', 'id' => 1, 'method' => $params === [] ? 'ping' : 'tools/call', 'params' => (object) $params,
        ], JSON_THROW_ON_ERROR));
        $response = $this->prepareResponse();
        (new McpController($this->container))->$action();
        return $response;
    }

    private function input(string $body): void
    {
        $this->container['mcpServerInput'] = $this->container->protect(static function () use ($body) {
            $stream = fopen('php://memory', 'w+b');
            fwrite($stream, $body);
            rewind($stream);
            return $stream;
        });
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
