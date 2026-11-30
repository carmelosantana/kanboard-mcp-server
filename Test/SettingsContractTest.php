<?php

declare(strict_types=1);

namespace McpServerTests;

use Dom\HTMLDocument;
use Kanboard\Core\Controller\Runner;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Core\Session\FlashMessage;
use Kanboard\Core\Session\SessionManager;
use Kanboard\Plugin\McpServer\Ops\Audit;
use Kanboard\Plugin\McpServer\Ops\Limits;
use Kanboard\Plugin\McpServer\Ops\Metrics;
use Kanboard\Plugin\McpServer\Plugin;
use PHPUnit\Framework\TestCase;
use Pimple\Container;

require_once __DIR__ . '/KanboardFixture.php';

final class SettingsContractTest extends TestCase
{
    private Container $container;

    protected function setUp(): void
    {
        $this->container = KanboardFixture::container();
        $this->container['route']->enable();
        (new Plugin($this->container))->initialize();
    }

    protected function tearDown(): void
    {
        KanboardFixture::release($this->container ?? null);
    }

    public function testShowRendersTheSettingsContract(): void
    {
        $this->container['sessionManager'] = new class($this->container) extends SessionManager {
            public function open() {}
        };
        $this->container['flash'] = new FlashMessage($this->container);
        (new SchemaHandler($this->container))->loadSchema('McpServer');
        $this->container['userSession']->initialize($this->container['userModel']->getById(1));
        $values = [Limits::MODE => 'enforce', Limits::USER => 123] + Limits::DEFAULTS;
        $this->container['configModel']->save($values);

        $db = $this->container['db'];
        (new Metrics($db))->recordBodySize(21);
        (new Audit($db, $this->container['logger']))->record(1, 'get_me', 'success', 3.5, '192.0.2.1', [Limits::USER]);

        $this->route('SettingsController', 'show', 'McpServer');
        $response = new class($this->container) extends Response {
            public string $body = '';

            public function withBody($body)
            {
                $this->body = $body;
                return $this;
            }

            public function send() {}
        };
        $this->container['response'] = $response;
        (new Runner($this->container))->execute();

        $this->assertSettingsContract($response->body, 'split', '#config-section .sidebar-content');
        $document = HTMLDocument::createFromString($response->body, LIBXML_NOERROR);
        $page = $document->querySelector('[data-slot="settings-page"]');
        $form = $page->querySelector('form[data-settings-form]');
        $widths = [Limits::MODE => 'sm', Limits::MAX_BODY => 'sm', Limits::MAX_FILE => 'sm'];
        $units = [
            Limits::USER => 'per minute',
            Limits::UNAUTH_IP => 'per minute',
            Limits::FAILED_IP => 'per 15 minutes',
            Limits::FAILED_IP_USER => 'per 15 minutes',
            Limits::MAX_BODY => 'bytes',
            Limits::MAX_FILE => 'bytes',
        ];
        $this->assertCount(count($values), $form->querySelectorAll('[data-slot="setting"]'));
        foreach ($values as $key => $value) {
            $field = $form->querySelector('[name="' . $key . '"]');
            $this->assertNotNull($field);
            $row = $field->closest('[data-slot="setting"]');
            $this->assertSame($widths[$key] ?? 'xs', $row->getAttribute('data-width'));
            $this->assertNotNull($row->querySelector('label[for="' . $field->id . '"]'));
            if ($key === Limits::MODE) {
                $this->assertSame($value, $field->querySelector('option[selected]')?->getAttribute('value'));
                continue;
            }
            $this->assertSame((string) $value, $field->getAttribute('value'));
            $this->assertStringContainsString('1 to 2147483647.', $row->querySelector('[data-part="desc"]')->textContent);
            $this->assertSame($units[$key], trim($field->closest('[data-part="with-unit"]')->textContent));
        }

        $this->assertSame('All changes saved', trim($form->querySelector('[data-part="state"]')->textContent));
        $this->assertSame('Discard', trim($form->querySelector('[data-action="discard"]')->textContent));
        $ownActions = '[data-slot="settings-page"] > [data-own-actions]';
        $this->assertCount(6, $document->querySelectorAll($ownActions . ' [data-slot="fact-list"]'));
        $this->assertStringContainsString('get_me', $document->querySelector($ownActions . ' table')->textContent);
        // The audit table scrolls inside Harbor's .table-wrap instead of widening the page on phones.
        $this->assertNotNull($document->querySelector($ownActions . ' .table-wrap > table'));
        $confirm = $document->querySelector($ownActions . '[data-tone="danger"]:last-child a.js-modal-confirm');
        $this->assertNotNull($confirm);
        $this->assertStringContainsString('action=confirmApply', $confirm->getAttribute('href'));
        $this->assertSame('Apply recommendations', trim($confirm->textContent));
        $this->assertSame('MCP Server', trim($document->querySelector('#config-section .sidebar a[href*="plugin=McpServer"]')->textContent));
    }

    public function testKitModulesRequestSettingsOnlyForTheSettingsController(): void
    {
        foreach (['show', 'save', 'confirmApply', 'applyRecommendations'] as $action) {
            $this->assertSame(['settings'], $this->modules('SettingsController', $action, 'McpServer'));
        }
        $this->assertSame([], $this->modules('McpController', 'full', 'McpServer'));
        $this->assertSame([], $this->modules('DashboardController', 'show', null));
        $this->assertSame([], $this->modules('SettingsController', 'show', 'OtherPlugin'));
    }

    public function testHarborIsRecommendedForTheSettingsKit(): void
    {
        $manifest = json_decode(file_get_contents(__DIR__ . '/../plugin.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertContains([
            'plugin' => 'Harbor',
            'min_version' => '2.3.0',
            'reason' => "settings page follows the suite's design system",
        ], $manifest['recommends'] ?? []);
        $this->assertNotContains('Harbor', array_column($manifest['requires'] ?? [], 'plugin'));
    }

    private function modules(string $controller, string $action, ?string $plugin): array
    {
        $this->route($controller, $action, $plugin);
        $modules = [];
        return $this->container['hook']->merge('kit:modules', $modules, [$controller, $plugin]);
    }

    private function route(string $controller, string $action, ?string $plugin): void
    {
        $query = ['controller' => $controller, 'action' => $action, 'plugin' => $plugin];
        $this->container['request'] = new Request($this->container, [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/?' . http_build_query($query),
            'PHP_SELF' => '/index.php',
        ], $query);
        $this->container['router']->dispatch();
    }

    private function assertSettingsContract(string $html, string $layout, string $contentSelector): void
    {
        $document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $content = $document->querySelector($contentSelector);
        $this->assertNotNull($content);
        $pages = $content->querySelectorAll('[data-slot="settings-page"]');
        $this->assertCount(1, $pages);
        $page = $pages->item(0);
        $this->assertContains($layout, ['split', 'indexed']);
        $this->assertSame($layout, $page->getAttribute('data-layout'));

        $forms = $content->querySelectorAll('form[data-settings-form]');
        $this->assertCount(1, $forms);
        $form = $forms->item(0);
        $this->assertTrue($page->contains($form));
        $bars = $content->querySelectorAll('[data-slot="save-bar"]');
        $this->assertCount(1, $bars);
        $bar = $bars->item(0);
        $this->assertTrue($form->contains($bar));
        $this->assertTrue($bar->classList->contains('form-actions'));
        $submit = $bar->querySelector('button[type="submit"]');
        $this->assertNotNull($submit);
        $this->assertSame('Save', trim($submit->textContent));

        $settings = $page->querySelectorAll('[data-slot="setting"]');
        $this->assertGreaterThan(0, $settings->length);
        foreach ($settings as $setting) {
            $description = $setting->querySelector('[data-part="desc"].form-help');
            $this->assertNotNull($description);
            $this->assertNotSame('', trim($description->textContent));
            $width = $setting->getAttribute('data-width');
            $widthOptional = in_array($setting->getAttribute('data-kind'), ['toggle', 'action', 'readonly'], true);
            if (!$widthOptional || $setting->hasAttribute('data-width')) {
                $this->assertContains($width, ['xs', 'sm', 'md', 'lg', 'full']);
            }
        }

        foreach ($content->querySelectorAll('label[for]') as $label) {
            $id = $label->getAttribute('for');
            $this->assertNotNull($document->getElementById($id), 'Missing control for label targeting ' . $id);
        }
        $this->assertCount(0, $content->querySelectorAll('[style]'));
    }
}
