<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\McpServer\Ops\Audit;
use Kanboard\Plugin\McpServer\Ops\Limits;
use Kanboard\Plugin\McpServer\Ops\Metrics;

final class SettingsController extends BaseController
{
    public function show(): void
    {
        $this->requireAdmin();
        $this->response->withHeader('Cache-Control', 'no-store');
        $this->response->html($this->helper->layout->config('McpServer:settings', [
            'title' => t('MCP Server'),
            'values' => Limits::settings($this->configModel),
            'metrics' => (new Metrics($this->db))->snapshot(),
            'audit' => (new Audit($this->db, $this->logger))->tail(),
        ]));
    }

    public function save(): void
    {
        $this->requireAdmin();
        if (!$this->request->isPost() || ($values = $this->request->getValues()) === []) {
            throw new AccessForbiddenException();
        }

        $settings = [];
        foreach (array_keys(Limits::DEFAULTS) as $key) {
            $value = Limits::validValue($key, $values[$key] ?? null);
            if ($value === null) {
                $this->flash->failure(t('Choose a valid mode and enter positive whole numbers for the limits.'));
                $this->redirectToSettings();
                return;
            }
            $settings[$key] = (string) $value;
        }

        if ($this->configModel->save($settings)) {
            $this->flash->success(t('MCP Server settings saved.'));
        } else {
            $this->flash->failure(t('Unable to save the MCP Server settings.'));
        }
        $this->redirectToSettings();
    }

    private function requireAdmin(): void
    {
        if (!$this->userSession->isAdmin()) {
            throw new AccessForbiddenException();
        }
    }

    private function redirectToSettings(): void
    {
        $this->response->redirect($this->helper->url->to('SettingsController', 'show', ['plugin' => 'McpServer']));
    }
}
