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
use Kanboard\Plugin\McpServer\Auth\TokenStore;
use Kanboard\Plugin\McpServer\Ops\Audit;
use Kanboard\Plugin\McpServer\Ops\Limits;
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
        $this->container['sessionManager'] = new class($this->container) extends SessionManager {
            public function open() {}
        };
        $this->container['flash'] = new FlashMessage($this->container);
        (new SchemaHandler($this->container))->loadSchema('McpServer');
        $this->container['userSession']->initialize($this->container['userModel']->getById(1));
    }

    protected function tearDown(): void
    {
        KanboardFixture::release($this->container ?? null);
    }

    public function testShowRendersTheSettingsContract(): void
    {
        $values = [Limits::MODE => 'enforce', Limits::USER => 123] + Limits::DEFAULTS;
        $this->container['configModel']->save($values);

        $db = $this->container['db'];
        (new Audit($db, $this->container['logger']))->record(1, 'get_me', 'success', 3.5, '192.0.2.1', [Limits::USER]);

        $response = $this->runAction('SettingsController', 'show');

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
            $this->assertStringContainsString('Default value is ' . Limits::DEFAULTS[$key] . '.', $row->textContent);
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
        $this->assertStringNotContainsString('Apply recommendations', $response->body);
        $this->assertDoesNotMatchRegularExpression('/new\s+Limits\s*\(|->\s*db\b|mcpServerSidebar/', file_get_contents(__DIR__ . '/../Template/settings.php'));
        $this->assertSame('MCP Server', trim($document->querySelector('#config-section .sidebar a[href*="plugin=McpServer"]')->textContent));
    }

    public function testSettingsListsRefusedPluginToolsOnlyWhenThereAreSome(): void
    {
        $page = fn () => HTMLDocument::createFromString($this->runAction('SettingsController', 'show')->body, LIBXML_NOERROR);
        $this->assertNull($page()->querySelector('#mcpserver-refused'));

        $refused = [['plugin' => 'Example', 'tool' => 'example_forms', 'reason' => 'argument <b>state</b>: broken'], ['plugin' => 'Other', 'tool' => null, 'reason' => 'invalid tool profiles']];
        $this->container['mcpServerRegisterTools'] = $this->container->protect(function () use ($refused): void {
            $this->container['mcpServerRefusals'] = $refused;
        });
        $section = $page()->querySelector('#mcpserver-refused[data-slot="settings-section"]');
        $this->assertNotNull($section);
        $rows = array_map(
            static fn ($row): array => array_map(static fn ($cell): string => trim($cell->textContent), iterator_to_array($row->querySelectorAll('td'))),
            iterator_to_array($section->querySelectorAll('.table-wrap > table tbody tr')),
        );
        $this->assertSame([['Example', 'example_forms', 'argument <b>state</b>: broken'], ['Other', 'All of its tools', 'invalid tool profiles']], $rows);
    }

    public function testSettingsStillOpenWhenThePluginToolsCannotBeRead(): void
    {
        $this->container['mcpServerRegisterTools'] = $this->container->protect(static fn () => throw new \RuntimeException('broken plugin'));
        $document = HTMLDocument::createFromString($this->runAction('SettingsController', 'show')->body, LIBXML_NOERROR);
        $this->assertNotNull($document->querySelector('[data-settings-form]'));
        $this->assertNull($document->querySelector('#mcpserver-refused'));
    }

    public function testSettingsListsEveryTokenWithRevoke(): void
    {
        $member = KanboardFixture::agent($this->container, 'team-member', 'member-core-token');
        $created = 1800000000;
        $used = $created + 3600;
        $expires = $created + 86400;
        $store = new TokenStore($this->container['db'], static fn () => $created);
        $adminToken = $store->issue(1, 'Admin client', 'write', null);
        $memberToken = $store->issue($member, '<Member client>', 'read', $expires);
        (new TokenStore($this->container['db'], static fn () => $used))->verify($member, $memberToken['token']);

        $document = HTMLDocument::createFromString($this->runAction('SettingsController', 'show')->body, LIBXML_NOERROR);
        $section = $document->querySelector('#mcpserver-tokens[data-slot="settings-section"]');
        $this->assertNotNull($section);
        $this->assertNull($section->closest('form'));
        $this->assertStringContainsString('Only named MCP tokens work here', $section->textContent);
        $this->assertStringNotContainsString('Showing the newest', $section->textContent);
        $rows = $section->querySelectorAll('tbody tr');
        $this->assertCount(2, $rows);
        $dt = $this->container['helper']->dt;
        $expected = [
            $adminToken['id'] => ['admin', 'Admin client', 'Read-write', $dt->datetime($created), 'Never', 'Never'],
            $memberToken['id'] => ['team-member', '<Member client>', 'Read-only', $dt->datetime($created), $dt->datetime($used), $dt->datetime($expires)],
        ];
        foreach ($rows as $row) {
            $form = $row->querySelector('form[method="post"]');
            $this->assertNotNull($form);
            $this->assertSame(
                $this->container['helper']->url->to('TokenController', 'revoke', ['plugin' => 'McpServer']),
                $form->getAttribute('action'),
            );
            $this->assertSame('settings', $form->querySelector('input[type="hidden"][name="back"]')?->getAttribute('value'));
            $csrf = $form->querySelector('input[type="hidden"][name="csrf_token"]')?->getAttribute('value');
            $this->assertTrue($this->container['token']->validateCSRFToken($csrf));
            $id = $form->querySelector('input[type="hidden"][name="token_id"]')?->getAttribute('value');
            $this->assertArrayHasKey($id, $expected);
            foreach ($expected[$id] as $index => $value) {
                $this->assertSame($value, trim($row->querySelectorAll('td')->item($index)->textContent));
            }
            $this->assertSame('Revoke', trim($form->querySelector('button[type="submit"]')->textContent));
            unset($expected[$id]);
        }
    }

    public function testSettingsSaysWhenTheTokenListIsTruncated(): void
    {
        $store = new TokenStore($this->container['db']);
        $oldest = $store->issue(1, 'Oldest token', 'read', null);
        for ($user = 1; $user <= 8; ++$user) {
            $ownerId = KanboardFixture::agent($this->container, 'token-owner-' . $user, 'core-token-' . $user);
            for ($token = 1; $token <= 25; ++$token) {
                $store->issue($ownerId, 'Client ' . $token, 'read', null);
            }
        }

        $document = HTMLDocument::createFromString($this->runAction('SettingsController', 'show')->body, LIBXML_NOERROR);
        $section = $document->querySelector('#mcpserver-tokens');
        $this->assertStringContainsString('Showing the newest 200 of 201 MCP tokens.', $section->textContent);
        $this->assertCount(200, $section->querySelectorAll('tbody tr'));
        $this->assertNull($section->querySelector('input[name="token_id"][value="' . $oldest['id'] . '"]'));
    }

    public function testAdminListNeverShowsHashes(): void
    {
        $store = new TokenStore($this->container['db']);
        $issued = $store->issue(1, 'Private client', 'read', null);
        [, $secret] = TokenStore::parse($issued['token']);
        $hash = $this->container['db']->table(TokenStore::TABLE)->eq('id', $issued['id'])->findOne()['token_hash'];

        $html = $this->runAction('SettingsController', 'show')->body;

        $this->assertStringContainsString('Private client', $html);
        $this->assertStringNotContainsString($hash, $html);
        $this->assertStringNotContainsString($secret, $html);
    }

    public function testAdminCanRevokeAnyToken(): void
    {
        $member = KanboardFixture::agent($this->container, 'team-member', 'member-core-token');
        $store = new TokenStore($this->container['db']);
        $issued = $store->issue($member, 'Member client', 'read', null);

        $response = $this->runAction('TokenController', 'revoke', [
            'token_id' => (string) $issued['id'],
            'back' => 'settings',
            'csrf_token' => $this->container['token']->getCSRFToken(),
        ]);

        $this->assertSame([], $store->forUser($member));
        $this->assertSame(
            $this->container['helper']->url->to('SettingsController', 'show', ['plugin' => 'McpServer']),
            $response->location,
        );
    }

    public function testKitModulesRequestSettingsOnlyForTheSettingsController(): void
    {
        foreach (['show', 'save'] as $action) {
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

    private function runAction(string $controller, string $action, array $post = []): Response
    {
        $response = new class($this->container) extends Response {
            public string $body = '';
            public string $location = '';

            public function withBody($body)
            {
                $this->body = $body;
                return parent::withBody($body);
            }

            public function withHeader($header, $value)
            {
                if ($header === 'Location') {
                    $this->location = $value;
                }
                return parent::withHeader($header, $value);
            }

            public function send() {}
        };
        $this->container['response'] = $response;
        $previousPost = $_POST;
        $_POST = $post;
        try {
            $this->route($controller, $action, 'McpServer', $post);
            (new Runner($this->container))->execute();
        } finally {
            $_POST = $previousPost;
        }
        return $response;
    }

    private function route(string $controller, string $action, ?string $plugin, array $post = []): void
    {
        $query = ['controller' => $controller, 'action' => $action, 'plugin' => $plugin];
        $this->container['request'] = new Request($this->container, [
            'REQUEST_METHOD' => $post === [] ? 'GET' : 'POST',
            'REQUEST_URI' => '/?' . http_build_query($query),
            'PHP_SELF' => '/index.php',
        ], $query, $post);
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
