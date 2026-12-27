<?php

declare(strict_types=1);

namespace McpServerTests;

use Dom\Element;
use Dom\HTMLDocument;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Core\Session\FlashMessage;
use Kanboard\Core\Session\SessionManager;
use Kanboard\Plugin\McpServer\Auth\MachineKeyStore;
use Kanboard\Plugin\McpServer\Plugin;
use PHPUnit\Framework\TestCase;
use Pimple\Container;

require_once __DIR__ . '/KanboardFixture.php';
require_once __DIR__ . '/MachineFixture.php';
require_once __DIR__ . '/PageRequests.php';

final class MachineControllerTest extends TestCase
{
    use PageRequests;

    private Container $container;
    private MachineFixture $agents;
    private MachineKeyStore $store;
    private int $owner;
    private int $codex;
    private int $claude;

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
        $this->agents = new MachineFixture($this->container);
        $this->store = $this->agents->store;
        $this->owner = KanboardFixture::agent($this->container, 'owner', 'unused-1');
        $this->codex = KanboardFixture::agent($this->container, 'fixture.codex', 'unused-2');
        $this->claude = KanboardFixture::agent($this->container, 'fixture.claude', 'unused-3');
        $this->agents->allowed[$this->owner] = [$this->claude => 'fixture.claude', $this->codex => 'fixture.codex'];
        $this->login($this->owner);
    }

    protected function tearDown(): void
    {
        KanboardFixture::release($this->container ?? null);
    }

    public function testTheFirstMachineFormOffersOnlyAllowedAgentsAndTicksNone(): void
    {
        $response = $this->act('index');
        self::assertSame('no-store', $response->headers['Cache-Control'] ?? null);
        $page = $this->html($response);
        $form = $page->querySelector('form[action*="action=create"]');
        self::assertSame(['fixture.claude', 'fixture.codex'], array_map(
            static fn (Element $box): string => trim($box->parentElement->textContent),
            iterator_to_array($form->querySelectorAll('input[name="agents[]"]')),
        ));
        self::assertNull($form->querySelector('input[name="agents[]"][checked]'));
        self::assertSame('90', $form->querySelector('select[name="expiry"] option[selected]')->getAttribute('value'));
        self::assertSame('write', $form->querySelector('select[name="scope"] option[selected]')->getAttribute('value'));
    }

    public function testCreateShowsTheCodeOnceAndTheCommandButNoKey(): void
    {
        $this->container['configModel']->save(['application_url' => 'https://board.example.test/']);
        $this->container['memoryCache']->flush();
        $response = $this->create(['name' => '<Laptop>', 'agents' => [(string) $this->codex], 'scope' => 'read', 'expiry' => '30']);
        self::assertSame([200, 'no-store'], [$response->statusCode, $response->headers['Cache-Control'] ?? null]);
        $code = $this->code($response);
        self::assertSame(1, substr_count($response->body, $code));
        self::assertStringContainsString('&lt;Laptop&gt;', $response->body);
        self::assertSame('node kb-key.mjs connect https://board.example.test', $this->html($response)->getElementById('mcp-command')->textContent);
        [$machine] = $this->store->machines($this->owner);
        self::assertSame(['<Laptop>', 'read', 'waiting', ['fixture.codex']], [$machine['name'], $machine['scope'], $machine['state'], array_values($machine['agents'])]);
        self::assertEqualsWithDelta(time() + 30 * 86400, $machine['expires_at'], 5);
        self::assertStringNotContainsString($code, $this->act('index')->body);
        self::assertNotNull($this->store->connect($code, hash('sha256', 'secret'), '203.0.113.7'));
    }

    public function testMistakesStayOnTheFieldWithWhatWasTyped(): void
    {
        $response = $this->create(['name' => '', 'scope' => 'read']);
        self::assertSame(422, $response->statusCode);
        $page = $this->html($response);
        foreach (['name' => 'Enter a name of up to 64 characters.', 'agents' => 'Tick at least one agent.'] as $field => $message) {
            self::assertSame($message, trim($page->querySelector("form[action*=\"action=create\"] [data-error=\"$field\"]")->textContent));
        }
        self::assertSame('read', $page->querySelector('form[action*="action=create"] select[name="scope"] option[selected]')->getAttribute('value'));
        $typed = $this->html($this->create(['name' => 'Desktop']));
        self::assertSame('Desktop', $typed->querySelector('form[action*="action=create"] input[name="name"]')->getAttribute('value'));
        self::assertSame([], $this->store->machines($this->owner));
    }

    public function testCreateRefusesForeignAgentsForgedValuesAndReplays(): void
    {
        foreach ([['agents' => [(string) $this->owner]], ['agents' => [['x']]], ['agents' => 'x'], ['scope' => 'admin'], ['expiry' => '']] as $forged) {
            self::assertSame(403, $this->create($forged + $this->input())->statusCode, json_encode($forged));
        }
        $values = $this->withCsrf($this->input() + ['nonce' => $this->nonce()]);
        self::assertSame(200, $this->act('create', $values)->statusCode);
        self::assertStringContainsString('action=index', $this->act('create', $values)->headers['Location'] ?? '');
        self::assertCount(1, $this->store->machines($this->owner));
    }

    public function testRenewKeepsNameAndAgentsAndShowsTheRotateCommand(): void
    {
        [$id] = $this->agents->key($this->owner, [$this->codex, $this->claude]);
        unset($this->agents->allowed[$this->owner][$this->claude]);
        $response = $this->create(['machine_id' => (string) $id, 'scope' => 'write', 'expiry' => '90']);
        self::assertSame(200, $response->statusCode);
        self::assertStringContainsString('node kb-key.mjs rotate', $response->body);
        [$machine] = $this->store->machines($this->owner);
        self::assertSame([$id, 'active', 'waiting', ['fixture.codex']],
            [$machine['id'], $machine['state'], $machine['renewal']['state'], array_values($machine['renewal']['agents'])]);

        [$other] = $this->agents->key($this->claude, [$this->codex]);
        self::assertSame(403, $this->create(['machine_id' => (string) $other, 'scope' => 'write', 'expiry' => '90'])->statusCode);
    }

    public function testEditSavesOrExplainsInPlace(): void
    {
        [$id] = $this->agents->key($this->owner, [$this->codex]);
        $response = $this->act('update', $this->withCsrf(['machine_id' => (string) $id, 'name' => 'Desk', 'agents' => [(string) $this->claude]]));
        self::assertStringContainsString('action=index', $response->headers['Location'] ?? '');
        self::assertSame(['Desk', ['fixture.claude']], [$this->store->machines($this->owner)[0]['name'], array_values($this->store->machines($this->owner)[0]['agents'])]);

        $response = $this->act('update', $this->withCsrf(['machine_id' => (string) $id, 'name' => 'Renamed']));
        self::assertSame(422, $response->statusCode);
        $open = $this->html($response)->querySelector('#machine-' . $id . ' details[open]');
        self::assertSame('Renamed', $open->querySelector('input[name="name"]')->getAttribute('value'));
        self::assertNotNull($open->querySelector('[data-error="agents"]'));
        self::assertSame('Desk', $this->store->machines($this->owner)[0]['name']);

        self::assertSame(403, $this->act('update', $this->withCsrf(['machine_id' => (string) $id, 'name' => 'x', 'agents' => ['1']]))->statusCode);
        [$other] = $this->agents->key($this->claude, [$this->codex]);
        self::assertSame(403, $this->act('update', $this->withCsrf(['machine_id' => (string) $other, 'name' => 'x', 'agents' => [(string) $this->codex]]))->statusCode);
    }

    public function testRevokeCancelAndAdministratorRevoke(): void
    {
        [$id, $key] = $this->agents->key($this->owner, [$this->codex]);
        $renewal = $this->store->create($this->owner, 'Laptop', 'write', 90, [$this->codex], $id);
        $this->act('revoke', $this->withCsrf(['machine_id' => (string) $renewal['id']]));
        self::assertSame('active', $this->store->verify($key)['state']);
        $this->act('revoke', $this->withCsrf(['machine_id' => (string) $id]));
        self::assertSame('revoked', $this->store->verify($key)['state']);

        [$foreign, $foreignKey] = $this->agents->key($this->claude, [$this->codex]);
        $this->act('revoke', $this->withCsrf(['machine_id' => (string) $foreign, 'back' => 'settings']));
        self::assertArrayHasKey('failure', session_get('flash'));
        self::assertSame('active', $this->store->verify($foreignKey)['state']);
        $this->login(1);
        $response = $this->act('revoke', $this->withCsrf(['machine_id' => (string) $foreign, 'back' => 'settings']));
        self::assertStringContainsString('controller=SettingsController', $response->headers['Location'] ?? '');
        self::assertSame('revoked', $this->store->verify($foreignKey)['state']);
    }

    public function testChangesNeedPostAndCsrf(): void
    {
        [$id, $key] = $this->agents->key($this->owner, [$this->codex]);
        $values = ['machine_id' => (string) $id, 'name' => 'x', 'agents' => [(string) $this->codex]];
        foreach (['create', 'update', 'revoke'] as $action) {
            self::assertSame(403, $this->act($action, $values)->statusCode, $action);
            self::assertSame(403, $this->act($action, $this->withCsrf($values), 'GET')->statusCode, $action);
        }
        self::assertSame('active', $this->store->verify($key)['state']);
        self::assertSame('Laptop', $this->store->machines($this->owner)[0]['name']);
    }

    public function testThePageFollowsTheMachineWhileItConnects(): void
    {
        $made = $this->store->create($this->owner, 'Laptop', 'write', 90, [$this->codex]);
        $progress = fn (): array => json_decode($this->act('progress', query: ['id' => $made['id']])->body, true);
        self::assertSame('waiting', $progress()['state']);
        $secret = bin2hex(random_bytes(32));
        $this->store->connect($made['code'], hash('sha256', $secret), '203.0.113.7');
        self::assertSame('unfinished', $progress()['state']);
        self::assertStringContainsString('203.0.113.7', $progress()['message']);
        $this->store->finish('kbkey_' . $made['id'] . '_' . $secret);
        self::assertSame('active', $progress()['state']);
        $this->login($this->claude);
        self::assertSame(404, $this->act('progress', query: ['id' => $made['id']])->statusCode);
    }

    public function testThePageSaysWhatIsMissing(): void
    {
        $this->agents->allowed = [];
        foreach (['0.13.0' => 'You have no agents to connect yet', '0.12.0' => 'Machines need Agents 0.13.0 or later.'] as $version => $message) {
            $this->agents->version = $version;
            $response = $this->act('index');
            self::assertStringContainsString($message, $response->body);
            self::assertNull($this->html($response)->querySelector('form.mcp-form'));
        }
    }

    public function testTheListShowsStatesAndTheAddressThatConnected(): void
    {
        [$id] = $this->agents->key($this->owner, [$this->codex]);
        $this->container['db']->table(MachineKeyStore::TABLE)->eq('id', $id)->update(['expires_at' => time() + 6 * 86400 + 60]);
        $this->agents->key($this->owner, [$this->codex], finish: false);
        $this->store->create($this->owner, 'New one', 'write', 90, [$this->codex]);
        $page = $this->html($this->act('index'));
        self::assertSame(['Waiting for the machine', 'Not finished', 'Runs out in 6 days'], array_map(
            static fn (Element $pill): string => trim($pill->textContent),
            iterator_to_array($page->querySelectorAll('.mcp-machine [data-slot="pill"]')),
        ));
        self::assertStringContainsString('203.0.113.7', $page->querySelector('#machine-' . $id)->textContent);
    }

    public function testTheOwnerIsToldOnTheDashboardBeforeAMachineStops(): void
    {
        [$id] = $this->agents->key($this->owner, [$this->codex]);
        $this->container['request'] = new Request($this->container, ['PHP_SELF' => '/index.php']);
        $notice = fn (): string => trim($this->container['helper']->hook->render('template:dashboard:show:before-filter-box', ['user' => ['id' => $this->owner]]));
        self::assertSame('', $notice());
        $this->container['db']->table(MachineKeyStore::TABLE)->eq('id', $id)->update(['expires_at' => time() + 3 * 86400 + 60]);
        self::assertStringContainsString('Laptop', $notice());
        self::assertStringContainsString('controller=MachineController', $notice());
        self::assertStringContainsString('3 days', $notice());
        $this->login($this->claude);
        self::assertSame('', $notice());
    }

    public function testOwnProfileLinksToMachinesAndSettingsListsEveryMachine(): void
    {
        $this->container['request'] = new Request($this->container, ['PHP_SELF' => '/index.php']);
        $sidebar = fn (int $id): string => $this->container['helper']->hook->render('template:user:sidebar:actions', ['user' => ['id' => $id]]);
        self::assertStringContainsString('controller=MachineController', $sidebar($this->owner));
        self::assertStringNotContainsString('controller=MachineController', $sidebar($this->codex));

        [$id] = $this->agents->key($this->owner, [$this->codex]);
        $this->container['db']->table('mcpserver_audit')->insert(['outcome' => 'ok', 'ms' => 1, 'created_at' => time(), 'machine_key_id' => $id]);
        $this->login(1);
        $page = $this->html($this->page('SettingsController', 'show'));
        $row = $page->querySelector('#mcpserver-machines tbody tr');
        self::assertStringContainsString('owner', $row->textContent);
        self::assertStringContainsString('Laptop', $row->textContent);
        self::assertSame((string) $id, $row->querySelector('input[name="machine_id"]')->getAttribute('value'));
        self::assertStringContainsString("Laptop (#$id)", $page->querySelector('#mcpserver-audit tbody tr')->textContent);
    }

    private function login(int $id): void
    {
        $this->container['userSession']->initialize($this->container['userModel']->getById($id));
    }

    private function act(string $action, array $post = [], ?string $method = null, array $query = []): Response
    {
        return $this->page('MachineController', $action, $post, $method, $query);
    }

    private function input(): array
    {
        return ['name' => 'Laptop', 'agents' => [(string) $this->codex], 'scope' => 'write', 'expiry' => '90'];
    }

    private function create(array $values): Response
    {
        return $this->act('create', $this->withCsrf($values + ['scope' => 'write', 'expiry' => '90', 'nonce' => $this->nonce()]));
    }

    private function nonce(): string
    {
        return $this->html($this->act('index'))->querySelector('input[name="nonce"]')?->getAttribute('value') ?? '';
    }

    private function withCsrf(array $values): array
    {
        return $values + ['csrf_token' => $this->container['token']->getCSRFToken()];
    }

    private function html(Response $response): HTMLDocument
    {
        return HTMLDocument::createFromString($response->body, LIBXML_NOERROR);
    }

    private function code(Response $response): string
    {
        $code = trim($this->html($response)->querySelector('.mcp-code')?->textContent ?? '');
        self::assertMatchesRegularExpression('/\A(?:[2-9A-HJKMNP-Z]{5}-){3}[2-9A-HJKMNP-Z]{5}\z/', $code);
        return $code;
    }
}
