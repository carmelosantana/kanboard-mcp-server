<?php

declare(strict_types=1);

namespace McpServerTests;

use DOMDocument;
use DOMXPath;
use Kanboard\Core\Controller\Runner;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Core\Session\FlashMessage;
use Kanboard\Core\Session\SessionManager;
use Kanboard\Plugin\McpServer\Ops\Limits;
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
            Limits::MAX_BODY => 70,
        ], $limits->recommendations());
    }

    public function testAdminCanApplyRecommendationsWithoutChangingModeOrUnsampledLimits(): void
    {
        $limits = new Limits($this->container['db'], $this->container['configModel']);
        for ($request = 0; $request < 17; ++$request) {
            $limits->claimUser(1);
        }
        $this->container['userSession']->initialize($this->container['userModel']->getById(1));

        $html = $this->settingsRequest('show')->body;
        self::assertStringContainsString('Recommended value 60', $html);
        $document = new DOMDocument();
        $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
        $xpath = new DOMXPath($document);
        $fields = $xpath->query('//form[.//button[normalize-space()="Apply recommendations"]]//input[@name]');
        $values = [];
        foreach ($fields as $field) {
            $values[$field->getAttribute('name')] = $field->getAttribute('value');
        }
        self::assertSame('60', $values[Limits::USER] ?? null);
        self::assertSame('observe', $values[Limits::MODE] ?? null);

        $response = $this->settingsRequest('save', $values);
        self::assertArrayHasKey('x-ajax-redirect', $response->headers);
        self::assertSame('60', $this->container['configModel']->getOption(Limits::USER));
        self::assertSame('observe', $this->container['configModel']->getOption(Limits::MODE));
        self::assertSame((string) Limits::DEFAULTS[Limits::MAX_FILE], $this->container['configModel']->getOption(Limits::MAX_FILE));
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
