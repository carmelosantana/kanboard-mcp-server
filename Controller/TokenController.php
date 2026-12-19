<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Controller;

use Exception;
use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\McpServer\Auth\TokenStore;

final class TokenController extends BaseController
{
    private const EXPIRY_DAYS = ['7', '30', '90', '365', ''];

    public function index(): void
    {
        $this->renderIndex();
    }

    public function create(): void
    {
        $values = $this->postValues();
        $nonce = $values['nonce'] ?? null;
        if (!is_string($nonce) || !(new TokenStore($this->db))->consumeNonce($this->userSession->getId(), $nonce)) {
            $this->flash->failure(t('This form was already submitted. Create the token again.'));
            $this->response->redirect($this->helper->url->to('TokenController', 'index', ['plugin' => 'McpServer']));
            return;
        }

        $form = [];
        foreach (['name', 'scope', 'expiry'] as $key) {
            $value = $values[$key] ?? '';
            $form[$key] = is_string($value) ? $value : null;
        }

        $actor = $this->userSession->getId();
        $uid = $actor;
        $username = $this->userSession->getUsername();
        if (($values['agent_id'] ?? '') !== '') {
            $agents = $this->agents();
            $id = $values['agent_id'];
            if (!is_string($id) || !isset($agents[$id])) {
                throw new AccessForbiddenException();
            }
            $form['agent_id'] = $id;
            $uid = (int) $id;
            $username = $agents[$id];
        }

        $days = $form['expiry'];
        if (!in_array($days, self::EXPIRY_DAYS, true)) {
            $this->renderIndex($form, t('Choose one of the listed expiry options.'));
            return;
        }

        $scope = $form['scope'] ?? '';
        $expiresAt = $days === '' ? null : time() + (int) $days * 86400;
        try {
            $issued = (new TokenStore($this->db))->issue($uid, $form['name'] ?? '', $scope, $expiresAt);
        } catch (Exception $error) {
            $message = match ($error->getMessage()) {
                'Token name must be valid UTF-8 without NUL bytes.',
                'Token name must be between 1 and 64 bytes.' => t('Enter a name of 1 to 64 bytes.'),
                'The user has reached the 25-token limit.' => t(
                    'You have reached the limit of %d MCP tokens. Revoke one first.',
                    TokenStore::MAX_PER_USER,
                ),
                default => t('Unable to create the MCP token.'),
            };
            $this->renderIndex($form, $message);
            return;
        }

        $this->logger->info("McpServer: user $actor created token {$issued['id']} ($scope) for user $uid");
        $this->response->withHeader('Cache-Control', 'no-store');
        $this->response->html($this->helper->layout->user('McpServer:tokens/created', [
            'user' => $this->userSession->getAll(),
            'token' => $issued['token'],
            'username' => $username,
            'name' => $form['name'],
            'scope' => $scope,
            'expiresAt' => $expiresAt,
        ]));
    }

    public function revoke(): void
    {
        $values = $this->postValues();
        $id = filter_var($values['token_id'] ?? null, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 2147483647],
        ]);
        $uid = $this->userSession->getId();
        $isAdmin = $this->userSession->isAdmin();

        if ($id !== false && (new TokenStore($this->db))->revoke($id, $isAdmin ? null : $uid)) {
            $this->logger->info("McpServer: user $uid revoked token $id");
            $this->flash->success(t('MCP token revoked.'));
        } else {
            $this->flash->failure(t('MCP token not found.'));
        }

        $backToSettings = $isAdmin && ($values['back'] ?? '') === 'settings';
        $this->response->redirect($this->helper->url->to(
            $backToSettings ? 'SettingsController' : 'TokenController',
            $backToSettings ? 'show' : 'index',
            ['plugin' => 'McpServer'],
        ));
    }

    private function postValues(): array
    {
        if (!$this->request->isPost() || ($values = $this->request->getValues()) === []) {
            throw new AccessForbiddenException();
        }
        return $values;
    }

    private function agents(): array
    {
        $plugin = isset($this->container['pluginLoader']) ? ($this->pluginLoader->getPlugins()['Agents'] ?? null) : null;
        if (!$plugin) {
            return [];
        }
        if (is_callable([$plugin, 'getMcpTokenAccounts'])) {
            return $plugin->getMcpTokenAccounts();
        }
        // Older Agents releases have no owner grants.
        if (!$this->userSession->isAdmin()) {
            return [];
        }
        // Bound, because is_active is a boolean on Postgres, which refuses to compare it with a literal 1.
        $active = $this->db->getConnection()->prepare(
            'SELECT u.id, u.username FROM users u JOIN agents a ON a.agent_user_id = u.id WHERE u.is_active = ? ORDER BY u.username'
        );
        $active->execute(['1']);
        return $active->fetchAll(\PDO::FETCH_KEY_PAIR);
    }

    private function renderIndex(array $form = [], ?string $error = null): void
    {
        $store = new TokenStore($this->db);
        $tokens = $store->forUser($this->userSession->getId());
        $nonce = $store->issueNonce($this->userSession->getId());
        $this->response->withHeader('Cache-Control', 'no-store');
        $this->response->html($this->helper->layout->user('McpServer:tokens/index', [
            'user' => $this->userSession->getAll(),
            'tokens' => $tokens,
            'agents' => $this->agents(),
            'form' => $form + ['scope' => 'read', 'expiry' => '30'],
            'nonce' => $nonce,
            'error' => $error,
            'expiryDays' => self::EXPIRY_DAYS,
        ]), $error === null ? 200 : 422);
    }
}
