<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Controller;

use InvalidArgumentException;
use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\McpServer\Auth\TokenStore;

final class TokenController extends BaseController
{
    private const EXPIRY_DAYS = ['', '7', '30', '90', '365'];

    public function index(): void
    {
        $this->renderIndex();
    }

    public function create(): void
    {
        $values = $this->postValues();
        $form = [];
        foreach (['name', 'scope', 'expiry'] as $key) {
            $value = $values[$key] ?? '';
            $form[$key] = is_string($value) ? $value : null;
        }

        $days = $form['expiry'];
        if (!in_array($days, self::EXPIRY_DAYS, true)) {
            $this->renderIndex($form, e('Choose one of the listed expiry options.'));
            return;
        }

        $uid = $this->userSession->getId();
        $scope = $form['scope'] ?? '';
        $expiresAt = $days === '' ? null : time() + (int) $days * 86400;
        try {
            $issued = (new TokenStore($this->db))->issue($uid, $form['name'] ?? '', $scope, $expiresAt);
        } catch (InvalidArgumentException $error) {
            $this->renderIndex($form, $error->getMessage());
            return;
        }

        $this->logger->info("McpServer: user $uid created token {$issued['id']} ($scope)");
        $this->response->withHeader('Cache-Control', 'no-store');
        $this->response->html($this->helper->layout->user('McpServer:tokens/created', [
            'user' => $this->userSession->getAll(),
            'token' => $issued['token'],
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

    private function renderIndex(array $form = [], ?string $error = null): void
    {
        $tokens = (new TokenStore($this->db))->forUser($this->userSession->getId());
        $this->response->html($this->helper->layout->user('McpServer:tokens/index', [
            'user' => $this->userSession->getAll(),
            'tokens' => $tokens,
            'form' => $form,
            'error' => $error,
            'expiryDays' => self::EXPIRY_DAYS,
        ]), $error === null ? 200 : 422);
    }
}
