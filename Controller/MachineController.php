<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Controller;

use InvalidArgumentException;
use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\McpServer\Auth\MachineAgents;
use Kanboard\Plugin\McpServer\Auth\MachineKeyStore;
use Kanboard\Plugin\McpServer\Auth\TokenStore;

/** Profile → Machines: an owner connects, renews, edits and revokes the machines their agents work on. */
final class MachineController extends BaseController
{
    private const EXPIRY_DAYS = ['30', '90', '365'];

    public function index(): void
    {
        $this->show();
    }

    /** Makes a setup code, for a new machine or for the renewal of `machine_id`. */
    public function create(): void
    {
        $values = $this->postValues();
        $owner = $this->userSession->getId();
        $allowed = $this->allowed();
        $renews = isset($values['machine_id']) ? $this->machine($values['machine_id']) : null;
        $scope = $values['scope'] ?? null;
        $days = $values['expiry'] ?? null;
        if ($allowed === [] || !in_array($scope, TokenStore::SCOPES, true) || !in_array($days, self::EXPIRY_DAYS, true)) {
            throw new AccessForbiddenException();
        }
        if ($renews === null) {
            [$name, $agents, $errors] = $this->nameAndAgents($values, $allowed);
        } else {
            [$name, $agents] = [$renews['name'], array_keys(array_intersect_key($renews['agents'], $allowed))];
            $errors = $agents === [] ? ['agents' => t('None of its agents can be used now. Edit the machine first.')] : [];
        }
        $form = [
            'for' => $renews === null ? 'new' : 'renew', 'id' => $renews['id'] ?? null,
            'values' => ['name' => $name, 'agents' => $agents, 'scope' => $scope, 'expiry' => $days],
        ];
        if ($errors !== []) {
            $this->show($form + ['errors' => $errors]);
            return;
        }
        $nonce = $values['nonce'] ?? null;
        if (!is_string($nonce) || !(new TokenStore($this->db))->consumeNonce($owner, $nonce)) {
            $this->flash->failure(t('This form was already submitted. Check the machine below before you try again.'));
            $this->back();
            return;
        }
        try {
            $made = $this->store()->create($owner, $name, $scope, (int) $days, $agents, $renews['id'] ?? null);
        } catch (InvalidArgumentException $error) {
            $this->flash->failure(str_contains($error->getMessage(), 'limit')
                ? t('You have reached the limit of %d machines. Revoke one first.', MachineKeyStore::MAX_PER_OWNER)
                : t('This machine was changed in the meantime. Check it below.'));
            $this->back();
            return;
        }
        $this->logger->info("McpServer: user $owner created a setup code for machine key {$made['id']} ($scope)");
        $rotates = $renews !== null && $renews['finished_at'] !== null;
        $this->show(setup: $made + ['name' => $name, 'command' => 'node kb-key.mjs '
            . ($rotates ? 'rotate' : 'connect ' . $this->boardUrl())]);
    }

    public function update(): void
    {
        $values = $this->postValues();
        $machine = $this->machine($values['machine_id'] ?? null);
        [$name, $agents, $errors] = $this->nameAndAgents($values, $this->allowed());
        if ($errors !== []) {
            $this->show(['for' => 'edit', 'id' => $machine['id'], 'values' => ['name' => $name, 'agents' => $agents], 'errors' => $errors]);
            return;
        }
        if ($this->store()->update($machine['id'], $this->userSession->getId(), $name, $agents)) {
            $this->logger->info("McpServer: user {$this->userSession->getId()} changed machine key {$machine['id']}");
            $this->flash->success(t('Saved. The change applies from the next call.'));
        } else {
            $this->flash->failure(t('This machine was changed in the meantime. Check it below.'));
        }
        $this->back();
    }

    /** Stops a machine, or cancels a key that was never finished. */
    public function revoke(): void
    {
        $values = $this->postValues();
        $uid = $this->userSession->getId();
        $isAdmin = $this->userSession->isAdmin();
        $id = self::id($values['machine_id'] ?? null);
        if ($id !== null && $this->store()->revoke($id, $isAdmin ? null : $uid)) {
            $this->logger->info("McpServer: user $uid revoked machine key $id");
            $this->flash->success(t('Done. That key no longer works.'));
        } else {
            $this->flash->failure(t('Machine not found.'));
        }
        $this->back($isAdmin && ($values['back'] ?? '') === 'settings' ? 'SettingsController' : 'MachineController');
    }

    /** Asked by the page that shows a setup code, until the machine is ready. */
    public function progress(): void
    {
        $key = $this->store()->find($this->request->getIntegerParam('id'), $this->userSession->getId());
        if ($key === null) {
            $this->response->json(['state' => 'gone', 'message' => ''], 404);
            return;
        }
        $this->response->json(['state' => $key['state'], 'message' => match ($key['state']) {
            'waiting' => t('Waiting for the machine…'),
            'unfinished' => t('Connected from %s. Checking its agents…', $key['connected_ip'] ?? '?'),
            'active' => t('%s is ready. It connected from %s.', $key['name'], $key['connected_ip'] ?? '?'),
            'lapsed' => t('The code ran out before a machine used it. Create a new one below.'),
            default => t('This key no longer works.'),
        }]);
    }

    /**
     * @param ?array $form a form to show again: for (new, edit, renew), id, values and errors
     * @param ?array $setup a new setup code with its id, name and command
     */
    private function show(?array $form = null, ?array $setup = null): void
    {
        $uid = $this->userSession->getId();
        $agents = new MachineAgents($this->container);
        $this->response->withHeader('Cache-Control', 'no-store');
        $this->response->html($this->helper->layout->user('McpServer:machines/index', [
            'user' => $this->userSession->getAll(),
            'machines' => $this->store()->machines($uid),
            'available' => $agents->available(),
            'agents' => $agents->accounts($uid),
            'expiryDays' => self::EXPIRY_DAYS,
            'nonce' => (new TokenStore($this->db))->issueNonce($uid),
            'form' => $form,
            'setup' => $setup,
        ]), ($form['errors'] ?? []) === [] ? 200 : 422);
    }

    /** @return array{string, list<int>, array<string, string>} the name, the agents and an error per field */
    private function nameAndAgents(array $values, array $allowed): array
    {
        $errors = [];
        $name = is_string($values['name'] ?? null) ? $values['name'] : '';
        try {
            $name = TokenStore::validName($name);
        } catch (InvalidArgumentException) {
            $errors['name'] = t('Enter a name of up to %d characters.', TokenStore::NAME_MAX);
        }
        $ticked = $values['agents'] ?? [];
        if (!is_array($ticked)) {
            throw new AccessForbiddenException();
        }
        $agents = [];
        foreach ($ticked as $value) {
            $id = self::id($value);
            if ($id === null || !isset($allowed[$id])) {
                throw new AccessForbiddenException();
            }
            $agents[] = $id;
        }
        if ($agents === []) {
            $errors['agents'] = t('Tick at least one agent.');
        }
        return [$name, $agents, $errors];
    }

    /** One of the owner's machines, by the id of its present key. */
    private function machine(mixed $value): array
    {
        $id = self::id($value);
        foreach ($this->store()->machines($this->userSession->getId()) as $machine) {
            if ($machine['id'] === $id) {
                return $machine;
            }
        }
        throw new AccessForbiddenException();
    }

    private function allowed(): array
    {
        return (new MachineAgents($this->container))->accounts($this->userSession->getId());
    }

    /** The address to type on the machine: the configured one, else the one this browser uses. */
    private function boardUrl(): string
    {
        $url = (string) $this->configModel->get('application_url');
        if ($url === '') {
            $url = ($this->request->isHTTPS() ? 'https://' : 'http://') . $this->request->getServerVariable('HTTP_HOST') . $this->helper->url->dir();
        }
        return rtrim($url, '/');
    }

    private function store(): MachineKeyStore
    {
        return new MachineKeyStore($this->db);
    }

    private static function id(mixed $value): ?int
    {
        return is_string($value) && preg_match('/\A[1-9][0-9]{0,9}\z/', $value) === 1 && (int) $value <= 2147483647 ? (int) $value : null;
    }

    private function postValues(): array
    {
        if (!$this->request->isPost() || ($values = $this->request->getValues()) === []) {
            throw new AccessForbiddenException();
        }
        return $values;
    }

    private function back(string $controller = 'MachineController'): void
    {
        $this->response->redirect($this->helper->url->to(
            $controller, $controller === 'MachineController' ? 'index' : 'show', ['plugin' => 'McpServer'],
        ));
    }
}
