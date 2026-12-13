<?php

declare(strict_types=1);

namespace McpServerTests;

use McpServerVendor\PHPAgents\Mcp\Server\CallContext;
use McpServerVendor\PHPAgents\Mcp\Server\Server;
use McpServerVendor\PHPAgents\Mcp\Server\ToolRegistry;
use Dom\HTMLDocument;
use Kanboard\Core\Controller\Runner;
use Kanboard\Core\Template;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Core\ObjectStorage\ObjectStorageInterface;
use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Core\Security\Role;
use Kanboard\Core\Session\FlashMessage;
use Kanboard\Core\Session\SessionManager;
use Kanboard\Plugin\McpServer\Ops\Limits;
use Kanboard\Plugin\McpServer\Ops\Metrics;
use Kanboard\Plugin\McpServer\Plugin;
use PHPUnit\Framework\TestCase;
use Pimple\Container;

require_once __DIR__ . '/KanboardFixture.php';

final class LimitsRecommendTest extends TestCase
{
    private Container $container;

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
    }

    protected function tearDown(): void
    {
        KanboardFixture::release($this->container ?? null);
    }

    public function testRecommendationUsesNearestRankP99AndIgnoresZeroTraffic(): void
    {
        $counts = [...array_fill(0, 98, 1), 17, 90];
        self::assertSame(60, Limits::recommend(array_count_values($counts)));
        self::assertSame(60, Limits::recommend(array_count_values([...$counts, 0, 0])));
        self::assertSame(30, Limits::recommend([10 => 1]));
        self::assertNull(Limits::recommend([0 => 2]));
    }

    public function testRecommendationsUseObservedTrafficInEachLimitsUnits(): void
    {
        $limits = new Limits($this->container['db'], $this->container['configModel']);
        self::assertSame([], $limits->recommendations());

        for ($request = 0; $request < 17; ++$request) {
            $limits->claimUser(1);
            $limits->checkBody(21);
        }
        for ($request = 0; $request < 11; ++$request) {
            $limits->claimUnauthenticated('192.0.2.1', $request < 8, $request < 4 ? 'Agent' : 'other');
        }
        $limits->claimUnauthenticated('192.0.2.1', true, null);
        $limits->claimUnauthenticated('192.0.2.2', true, 'agent');

        self::assertSame([
            Limits::USER => 60,
            Limits::UNAUTH_IP => 40,
            Limits::FAILED_IP => 30,
            Limits::FAILED_IP_USER => 20,
            Limits::MAX_BODY => 100,
        ], $limits->recommendations());
    }

    public function testFileSizesInTheSamePowerOfTwoBandShareOneRow(): void
    {
        $db = $this->container['db'];
        $metrics = new Metrics($db);
        $metrics->recordFileDownloadSize(9);
        $metrics->recordFileDownloadSize(10);
        $metrics->recordFileDownloadSize(16);

        $rows = $db->getConnection()->query("SELECT bucket, hits FROM mcpserver_limit_windows WHERE bucket LIKE 'file:%'")->fetchAll();
        self::assertCount(1, $rows);
        self::assertStringStartsWith('file:16:', $rows[0]['bucket']);
        self::assertSame(3, (int) $rows[0]['hits']);

        $limits = new Limits($db, $this->container['configModel']);
        self::assertSame([Limits::MAX_FILE => 50], $limits->recommendations());
    }

    public function testShowPassesRecommendationsAndTheTemplateQueriesNothing(): void
    {
        $template = new class($this->container['helper']) extends Template {
            public array $settingsArgs = [];

            public function render($name, array $args = [])
            {
                if ($name === 'McpServer:settings') {
                    $this->settingsArgs = $args;
                }
                return parent::render($name, $args);
            }
        };
        $this->container['template'] = $template;
        $this->container['userSession']->initialize($this->container['userModel']->getById(1));
        (new Metrics($this->container['db']))->recordBodySize(21);

        $source = file_get_contents(__DIR__ . '/../Template/settings.php');
        self::assertDoesNotMatchRegularExpression('/new\s+Limits\s*\(|->\s*db\b|mcpServerSidebar/', $source);
        $html = $this->settingsRequest('show')->body;
        self::assertSame([Limits::MAX_BODY => 100], $template->settingsArgs['recommendations']);
        self::assertStringContainsString('Recommended value 100', $html);
        self::assertStringContainsString('No recommendation available', $html);
    }

    public function testAdminCanApplyRecommendationsWithoutChangingModeOrUnsampledLimits(): void
    {
        $config = $this->container['configModel'];
        self::assertTrue($config->save([Limits::MODE => 'enforce', Limits::MAX_FILE => '5678']));
        $metrics = new Metrics($this->container['db']);
        $metrics->recordBodySize(21);
        $this->container['userSession']->initialize($this->container['userModel']->getById(1));

        $html = $this->settingsRequest('show')->body;
        self::assertStringContainsString('Recommended value 100', $html);
        $document = HTMLDocument::createFromString($this->settingsRequest('confirmApply')->body, LIBXML_NOERROR);
        $form = $document->querySelector('form[method="post"][action*="action=applyRecommendations"]');
        self::assertNotNull($form);
        self::assertSame('1', $form->querySelector('input[type="hidden"][name="confirmed"]')?->getAttribute('value'));
        self::assertStringContainsString('100', $form->textContent);
        $csrf = $form->querySelector('input[type="hidden"][name="csrf_token"]')?->getAttribute('value');
        self::assertNotEmpty($csrf);

        $metrics->recordBodySize(37);
        $response = $this->settingsRequest('applyRecommendations', [
            'confirmed' => '1',
            'csrf_token' => $csrf,
            Limits::MAX_BODY => '100',
            Limits::MAX_FILE => '1',
            Limits::MODE => 'observe',
        ]);
        self::assertArrayHasKey('x-ajax-redirect', $response->headers);
        self::assertSame('200', $config->getOption(Limits::MAX_BODY));
        self::assertSame('enforce', $config->getOption(Limits::MODE));
        self::assertSame('5678', $config->getOption(Limits::MAX_FILE));
        self::assertFalse($config->exists(Limits::USER));
    }

    public function testFileDownloadRecommendsCapFromReturnedBytes(): void
    {
        $storage = $this->createStub(ObjectStorageInterface::class);
        $contents = "file\0contents!";
        $storage->method('get')->willReturn($contents);
        $this->container['objectStorage'] = $storage;
        $user = $this->container['userModel']->getById(1);
        $this->container['userSession']->initialize($user);
        $projectId = (int) $this->container['projectModel']->create(['name' => 'Download metrics']);
        $this->container['projectUserRoleModel']->addUser($projectId, (int) $user['id'], Role::PROJECT_MANAGER);
        $fileId = (int) $this->container['projectFileModel']->uploadContent($projectId, 'attachment.txt', 'x', false);

        $registry = new ToolRegistry();
        ($this->container['mcpServerRegisterTools'])($registry, 'full');
        $server = new Server($registry);
        $context = new CallContext($user, 'full');
        $request = [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => [
                'name' => 'file_read',
                'arguments' => ['action' => 'project_download', 'project_id' => $projectId, 'file_id' => $fileId],
            ],
        ];

        $config = $this->container['configModel'];
        $limits = new Limits($this->container['db'], $config);
        $config->save([Limits::MAX_FILE => 13]);
        $this->container['memoryCache']->flush();
        $refusal = $server->dispatch($request, $context)['result'];
        self::assertTrue($refusal['isError']);
        self::assertSame(['size' => 14, 'limit' => 13], $refusal['structuredContent']['data']);
        self::assertSame([], $limits->recommendations());

        $config->save([Limits::MAX_FILE => 14]);
        $this->container['memoryCache']->flush();
        $result = $server->dispatch($request, $context)['result'];
        self::assertFalse($result['isError'], $result['content'][0]['text']);
        $download = json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($contents, base64_decode($download['base64'], true));
        self::assertSame([Limits::MAX_FILE => 50], $limits->recommendations());
        self::assertStringContainsString('Recommended value 50', $this->settingsRequest('show')->body);
    }

    private function settingsRequest(string $action, array $values = []): Response
    {
        $query = ['plugin' => 'McpServer', 'controller' => 'SettingsController', 'action' => $action];
        $this->container['request'] = new Request($this->container, [
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
            'REQUEST_METHOD' => $values === [] ? 'GET' : 'POST',
            'REQUEST_URI' => '/?' . http_build_query($query),
            'PHP_SELF' => '/index.php',
        ], $query, $values);
        $response = new class($this->container) extends Response {
            public array $headers = [];
            public string $body = '';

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
        (new Runner($this->container))->execute();
        return $response;
    }
}
