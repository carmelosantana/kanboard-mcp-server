<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\McpServer\Auth\MachineKeyStore;
use Kanboard\Plugin\McpServer\Auth\TokenStore;
use Kanboard\Plugin\McpServer\Ops\Audit;
use Kanboard\Plugin\McpServer\Ops\FailureLog;
use Kanboard\Plugin\McpServer\Ops\Limits;
use Kanboard\Plugin\McpServer\Ops\Metrics;
use McpServerVendor\PHPAgents\Mcp\Server\ToolRegistry;

final class SettingsController extends BaseController
{
    public function show(): void
    {
        $this->requireAdmin();
        $this->renderSettings(Limits::settings($this->configModel));
    }

    public function save(): void
    {
        $this->requireAdmin();
        if (!$this->request->isPost() || ($values = $this->request->getValues()) === []) {
            throw new AccessForbiddenException();
        }

        $settings = [];
        $formValues = [];
        $errors = [];
        foreach (array_keys(Limits::DEFAULTS) as $key) {
            $submitted = $values[$key] ?? '';
            $formValues[$key] = is_scalar($submitted) ? (string) $submitted : '';
            $value = Limits::validValue($key, $submitted);
            if ($value === null) {
                $errors[$key] = $key === Limits::MODE
                    ? t('Choose Observe or Enforce.')
                    : t('Enter a whole number from 1 to 2147483647.');
            } else {
                $settings[$key] = (string) $value;
            }
        }
        if ($errors !== []) {
            $this->renderSettings($formValues, $errors);
            return;
        }
        if ($this->configModel->save($settings)) {
            $this->flash->success(t('MCP Server settings saved.'));
        } else {
            $this->flash->failure(t('Unable to save the MCP Server settings.'));
        }
        $this->response->redirect($this->helper->url->to('SettingsController', 'show', ['plugin' => 'McpServer']));
    }

    private function renderSettings(array $values, array $errors = []): void
    {
        $tokenStore = new TokenStore($this->db);
        $machines = new MachineKeyStore($this->db);
        $audit = (new Audit($this->db, $this->logger))->tail();
        $this->response->withHeader('Cache-Control', 'no-store');
        $this->response->html($this->helper->layout->config('McpServer:settings', [
            'title' => t('MCP Server'),
            'values' => $values,
            'errors' => $errors,
            'limitFields' => $this->limitFields(),
            'metrics' => (new Metrics($this->db))->snapshot(),
            'audit' => $audit,
            'machines' => $machines->machines(null),
            'machineNames' => $machines->names(array_values(array_unique(array_filter(array_column($audit, 'machine_key_id'))))),
            'tokens' => $tokenStore->all(),
            'tokenTotal' => $tokenStore->count(),
            'refused' => $this->refusedTools(),
        ]), $errors === [] ? 200 : 422);
    }

    /** @return list<array{plugin: string, tool: ?string, reason: string}> Plugin tools the server refuses to load */
    private function refusedTools(): array
    {
        try {
            $this->container['mcpServerRegisterTools'](new ToolRegistry(), 'admin');
        } catch (\Throwable $error) {
            FailureLog::write($this->logger, 'reading plugin tools for the settings page', $error);
            return [];
        }

        return $this->container['mcpServerRefusals'] ?? [];
    }

    /** @return array<string, array{string, string, string}> Labels, units and widths for numeric limits. */
    private function limitFields(): array
    {
        return [
            Limits::USER => [t('Requests per user'), t('per minute'), 'xs'],
            Limits::UNAUTH_IP => [t('Unauthenticated requests per IP'), t('per minute'), 'xs'],
            Limits::FAILED_IP => [t('Failed authentication attempts per IP'), t('per 15 minutes'), 'xs'],
            Limits::FAILED_IP_USER => [t('Failed authentication attempts per IP and username'), t('per 15 minutes'), 'xs'],
            Limits::MAX_BODY => [t('Maximum request body size'), t('bytes'), 'sm'],
            Limits::MAX_FILE => [t('Maximum file download size'), t('bytes'), 'sm'],
        ];
    }

    private function requireAdmin(): void
    {
        if (!$this->userSession->isAdmin()) {
            throw new AccessForbiddenException();
        }
    }
}
