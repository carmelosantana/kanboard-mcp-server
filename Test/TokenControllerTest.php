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
use Kanboard\Plugin\McpServer\Plugin;
use PHPUnit\Framework\TestCase;
use Pimple\Container;

require_once __DIR__ . '/KanboardFixture.php';

final class TokenControllerTest extends TestCase
{
    private Container $container;
    private TokenStore $store;
    private int $member;
    private int $otherUser;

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

        $this->member = KanboardFixture::agent($this->container, 'member', 'member-core-token');
        $this->otherUser = KanboardFixture::agent($this->container, 'other', 'other-core-token');
        $this->login($this->member);
        $this->store = new TokenStore($this->container['db']);
    }

    protected function tearDown(): void
    {
        KanboardFixture::release($this->container ?? null);
    }

    public function testIndexListsOwnTokensAndExplainsNamedTokens(): void
    {
        $own = $this->store->issue($this->member, '<Work client>', 'read', null);
        $other = $this->store->issue($this->otherUser, 'Other client', 'write', null);
        $response = $this->runAction('index', query: ['user_id' => $this->otherUser]);

        $this->assertSame(200, $response->statusCode);
        $this->assertSame('no-store', $response->headers['Cache-Control'] ?? null);
        $page = HTMLDocument::createFromString($response->body, LIBXML_NOERROR);
        $this->assertSame('read', $page->querySelector('select[name="scope"] option[selected]')?->getAttribute('value'));
        $this->assertSame('30', $page->querySelector('select[name="expiry"] option[selected]')?->getAttribute('value'));
        $this->assertStringContainsString('&lt;Work client&gt;', $response->body);
        $this->assertStringContainsString('kbmcp_' . $own['id'] . '_…', $response->body);
        $this->assertStringNotContainsString('Other client', $response->body);
        $this->assertStringNotContainsString('kbmcp_' . $other['id'] . '_…', $response->body);
        $this->assertStringContainsString('Only named MCP tokens work here', $response->body);
    }

    public function testCreateShowsTheSecretOnceWithNoStore(): void
    {
        $before = time();
        $response = $this->runAction('create', $this->createFormValues([
            'name' => 'Desktop client',
            'scope' => 'read',
            'expiry' => '7',
            'user_id' => (string) $this->otherUser,
        ]));

        $this->assertSame(200, $response->statusCode);
        $this->assertSame('no-store', $response->headers['Cache-Control'] ?? null);
        $token = $this->shownToken($response->body);
        $this->assertSame(1, substr_count($response->body, $token));
        $this->assertStringContainsString('member:&lt;token&gt;', $response->body);
        $this->assertStringContainsString('whoami', $response->body);
        $this->assertStringContainsString('value="/mcp"', $response->body);
        [$row] = $this->store->forUser($this->member);
        $this->assertSame(['id' => (int) $row['id'], 'scope' => 'read'], $this->store->verify($this->member, $token));
        $this->assertSame('Desktop client', $row['name']);
        $this->assertGreaterThanOrEqual($before + 7 * 86400, (int) $row['expires_at']);
        $this->assertLessThanOrEqual(time() + 7 * 86400, (int) $row['expires_at']);
        $this->assertSame([], $this->store->forUser($this->otherUser));
    }

    public function testOnlyAdminsCanIssueForActiveRosterAgents(): void
    {
        $this->container['db']->execute('CREATE TABLE agents (agent_user_id INTEGER)');
        $this->container['db']->table('agents')->insert(['agent_user_id' => $this->otherUser]);
        $this->container['pluginLoader'] = new class {
            public function getPlugins(): array { return ['Agents' => true]; }
        };
        $input = ['agent_id' => (string) $this->otherUser];
        $this->assertSame(403, $this->runAction('create', $this->createFormValues($input))->statusCode);
        $this->login(1);
        $this->assertSame(403, $this->runAction('create', $this->createFormValues(['agent_id' => (string) $this->member]))->statusCode);
        $this->assertStringContainsString('name="agent_id"', $this->runAction('index')->body);
        $created = $this->runAction('create', $this->createFormValues($input));
        $this->assertStringContainsString('other:&lt;token&gt;', $created->body);
        $this->assertNotNull($this->store->verify($this->otherUser, $this->shownToken($created->body)));
        $this->assertSame([], $this->store->forUser(1));
        $this->container['userModel']->disable($this->otherUser);
        $this->assertSame(403, $this->runAction('create', $this->createFormValues($input))->statusCode);
    }

    public function testOwnerCanOnlyIssueForAccountsStillApprovedByAgents(): void
    {
        $plugin = new class {
            public array $accounts = [];
            public function getMcpTokenAccounts(): array { return $this->accounts; }
        };
        $plugin->accounts = [$this->otherUser => 'other'];
        $this->container['pluginLoader'] = new class($plugin) {
            public function __construct(private object $agents) {}
            public function getPlugins(): array { return ['Agents' => $this->agents]; }
        };
        $page = $this->runAction('index')->body;
        self::assertStringContainsString('name="agent_id"', $page);
        self::assertStringContainsString('My Agents', $page);
        $input = ['agent_id' => (string) $this->otherUser];
        $created = $this->runAction('create', $this->createFormValues($input));
        self::assertSame(200, $created->statusCode);
        self::assertNotNull($this->store->verify($this->otherUser, $this->shownToken($created->body)));
        $pending = $this->createFormValues($input);
        $plugin->accounts = [];
        self::assertSame(403, $this->runAction('create', $pending)->statusCode);
        self::assertCount(1, $this->store->forUser($this->otherUser));
    }

    public function testSecretIsShownOnceAndNeverListed(): void
    {
        $created = $this->runAction('create', $this->createFormValues());
        $token = $this->shownToken($created->body);
        [$id, $secret] = TokenStore::parse($token);

        $list = $this->runAction('index');
        $this->assertStringContainsString('kbmcp_' . $id . '_…', $list->body);
        $this->assertStringNotContainsString($secret, $list->body);
        $this->assertStringNotContainsString(hash('sha256', $secret), $list->body);
    }

    public function testCreateRejectsInvalidInputWith422(): void
    {
        $values = $this->createFormValues();
        foreach ([['name' => ''], ['scope' => 'admin'], ['expiry' => '12'], ['name' => ['nested']]] as $invalid) {
            $response = $this->runAction('create', $invalid + $values);

            $this->assertSame(422, $response->statusCode, key($invalid));
            $this->assertSame('no-store', $response->headers['Cache-Control'] ?? null);
            if (array_key_exists('name', $invalid)) {
                $this->assertStringContainsString('Enter a name of 1 to 64 bytes.', $response->body);
            }
            $document = HTMLDocument::createFromString($response->body, LIBXML_NOERROR);
            $this->assertNotNull($document->querySelector('form[action*="action=create"] input[name="name"]'));
            $this->assertSame([], $this->store->forUser($this->member));
            $nonce = $this->formNonce($response->body);
            $this->assertNotSame($values['nonce'], $nonce);
            $values['nonce'] = $nonce;
        }
    }

    public function testResubmittingTheCreateFormIssuesNoSecondToken(): void
    {
        $nonce = $this->store->issueNonce($this->member);
        $values = $this->withCsrf(['nonce' => $nonce] + $this->validInput());

        $created = $this->runAction('create', $values);
        $token = $this->shownToken($created->body);
        // A concurrent request still holds the old session; only the database decides.
        session_set('mcpserver_token_nonce', $nonce);
        $resubmitted = $this->runAction('create', $values);

        $this->assertCount(1, $this->store->forUser($this->member));
        $this->assertNotNull($this->store->verify($this->member, $token));
        $this->assertRejectedCreate($resubmitted);
    }

    public function testANonceIssuedToAnotherUserIsRefused(): void
    {
        $nonce = $this->store->issueNonce($this->otherUser);
        $response = $this->runAction('create', $this->withCsrf(['nonce' => $nonce] + $this->validInput()));

        $this->assertSame([], $this->store->forUser($this->member));
        $this->assertRejectedCreate($response);
    }

    public function testCreateWithoutTheNonceIssuesNothing(): void
    {
        $this->store->issueNonce($this->member);
        $response = $this->runAction('create', $this->withCsrf($this->validInput()));

        $this->assertSame([], $this->store->forUser($this->member));
        $this->assertRejectedCreate($response);
    }

    public function testCreateAtThePerUserLimitReturns422(): void
    {
        for ($i = 0; $i < TokenStore::MAX_PER_USER; $i++) {
            $this->store->issue($this->member, 'Client ' . $i, 'read', null);
        }
        $nonce = $this->store->issueNonce($this->member);
        $response = $this->runAction('create', $this->withCsrf(['nonce' => $nonce] + $this->validInput()));

        $this->assertSame(422, $response->statusCode);
        $this->assertStringContainsString(
            sprintf('You have reached the limit of %d MCP tokens. Revoke one first.', TokenStore::MAX_PER_USER),
            $response->body,
        );
        $this->assertCount(TokenStore::MAX_PER_USER, $this->store->forUser($this->member));
    }

    public function testIndexShowsUnknownScopeAsReadOnly(): void
    {
        $issued = $this->store->issue($this->member, 'Client', 'read', null);
        $this->container['db']->table(TokenStore::TABLE)->eq('id', $issued['id'])->update(['scope' => 'other']);

        $response = $this->runAction('index');
        $document = HTMLDocument::createFromString($response->body, LIBXML_NOERROR);
        $this->assertSame('Read-only', $document->querySelector('tbody tr td:nth-child(3)')?->textContent);
    }

    public function testMemberCannotRevokeAnotherUsersToken(): void
    {
        $other = $this->store->issue($this->otherUser, 'Other client', 'write', null);
        $response = $this->runAction('revoke', $this->withCsrf([
            'token_id' => (string) $other['id'],
            'back' => 'settings',
        ]));

        $this->assertStringContainsString('controller=TokenController', $response->headers['Location'] ?? '');
        $this->assertArrayHasKey('failure', session_get('flash'));
        $this->assertNotNull($this->store->verify($this->otherUser, $other['token']));
    }

    public function testMemberCanRevokeOwnTokenAndAdminCanRevokeAnyToken(): void
    {
        $own = $this->store->issue($this->member, 'Member client', 'read', null);
        $response = $this->runAction('revoke', $this->withCsrf(['token_id' => (string) $own['id']]));
        $this->assertStringContainsString('controller=TokenController', $response->headers['Location'] ?? '');
        $this->assertArrayHasKey('success', session_get('flash'));
        $this->assertSame([], $this->store->forUser($this->member));

        $other = $this->store->issue($this->otherUser, 'Other client', 'write', null);
        $this->login(1);
        $response = $this->runAction('revoke', $this->withCsrf([
            'token_id' => (string) $other['id'],
            'back' => 'settings',
        ]));
        $this->assertStringContainsString('controller=SettingsController', $response->headers['Location'] ?? '');
        $this->assertSame([], $this->store->forUser($this->otherUser));
    }

    public function testCreateAndRevokeRequireCsrf(): void
    {
        $own = $this->store->issue($this->member, 'Member client', 'read', null);
        $values = $this->createFormValues();
        unset($values['csrf_token']);
        $created = $this->runAction('create', $values);
        $revoked = $this->runAction('revoke', ['token_id' => (string) $own['id']]);

        $this->assertSame(403, $created->statusCode);
        $this->assertSame(403, $revoked->statusCode);
        $this->assertSame([$own['id']], array_map('intval', array_column($this->store->forUser($this->member), 'id')));
    }

    public function testCreateAndRevokeRequirePost(): void
    {
        $own = $this->store->issue($this->member, 'Member client', 'read', null);
        $created = $this->runAction('create', $this->createFormValues(), 'GET');
        $revoked = $this->runAction('revoke', $this->withCsrf(['token_id' => (string) $own['id']]), 'GET');

        $this->assertSame(403, $created->statusCode);
        $this->assertSame(403, $revoked->statusCode);
        $this->assertSame([$own['id']], array_map('intval', array_column($this->store->forUser($this->member), 'id')));
    }

    public function testSidebarLinkOnlyOnOwnProfile(): void
    {
        $this->container['request'] = new Request($this->container, ['PHP_SELF' => '/index.php']);
        $hook = 'template:user:sidebar:actions';
        $own = $this->container['helper']->hook->render($hook, ['user' => ['id' => $this->member]]);
        $other = $this->container['helper']->hook->render($hook, ['user' => ['id' => $this->otherUser]]);

        $this->assertStringContainsString('controller=TokenController', $own);
        $this->assertStringContainsString('MCP tokens', $own);
        $this->assertSame('', trim($other));
    }

    private function login(int $id): void
    {
        $this->container['userSession']->initialize($this->container['userModel']->getById($id));
    }

    private function validInput(): array
    {
        return ['name' => 'Desktop client', 'scope' => 'write', 'expiry' => ''];
    }

    private function withCsrf(array $values): array
    {
        return $values + ['csrf_token' => $this->container['token']->getCSRFToken()];
    }

    private function createFormValues(array $values = []): array
    {
        $response = $this->runAction('index');
        return $this->withCsrf($values + $this->validInput() + ['nonce' => $this->formNonce($response->body)]);
    }

    private function formNonce(string $html): string
    {
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $nonce = $document->querySelector('form[action*="action=create"] input[type="hidden"][name="nonce"]')?->getAttribute('value');
        $this->assertNotNull($nonce);
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $nonce);
        return $nonce;
    }

    private function assertRejectedCreate(Response $response): void
    {
        $this->assertStringContainsString('controller=TokenController', $response->headers['Location'] ?? '');
        $this->assertStringContainsString('action=index', $response->headers['Location'] ?? '');
        $this->assertSame('This form was already submitted. Create the token again.', session_get('flash')['failure'] ?? null);
    }

    private function shownToken(string $html): string
    {
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $token = $document->querySelector('input[readonly][value^="kbmcp_"]')?->getAttribute('value');
        $this->assertNotNull($token);
        $this->assertNotNull(TokenStore::parse($token));
        return $token;
    }

    private function runAction(string $action, array $post = [], ?string $method = null, array $query = []): Response
    {
        $query = ['controller' => 'TokenController', 'action' => $action, 'plugin' => 'McpServer'] + $query;
        $response = new class($this->container) extends Response {
            public int $statusCode = 200;
            public array $headers = [];
            public string $body = '';

            public function withStatusCode($statusCode)
            {
                $this->statusCode = $statusCode;
                return parent::withStatusCode($statusCode);
            }

            public function withHeader($header, $value)
            {
                $this->headers[$header] = $value;
                return parent::withHeader($header, $value);
            }

            public function withBody($body)
            {
                $this->body = $body;
                return parent::withBody($body);
            }

            public function send() {}
        };
        $this->container['response'] = $response;

        $previousPost = $_POST;
        $_POST = $post;
        try {
            $this->container['request'] = new Request($this->container, [
                'REQUEST_METHOD' => $method ?? ($post === [] ? 'GET' : 'POST'),
                'REQUEST_URI' => '/?' . http_build_query($query),
                'PHP_SELF' => '/index.php',
            ], $query, $post);
            $this->container['router']->dispatch();
            (new Runner($this->container))->execute();
        } finally {
            $_POST = $previousPost;
        }

        return $response;
    }
}
