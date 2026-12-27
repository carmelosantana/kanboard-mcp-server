<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Auth;

use Kanboard\Model\UserModel;
use Kanboard\Plugin\McpServer\Ops\Limits;
use Pimple\Container;

/** Asks the Agents plugin which accounts a machine key may act as. Without its answer no machine key is accepted. */
final readonly class MachineAgents
{
    public const VERSION = '0.13.0';

    public function __construct(private Container $container)
    {
    }

    public function available(): bool
    {
        return $this->plugin() !== null;
    }

    /** @return array<int, string> usernames by user id */
    public function accounts(int $ownerId, ?int $agentId = null): array
    {
        return $this->plugin()?->getMachineKeyAccounts($ownerId, $agentId) ?? [];
    }

    /** Why this genuine key is not accepted for anything, or null. */
    public function refusal(array $key): ?MachineRefusal
    {
        return match (true) {
            $key['state'] === 'revoked' => new MachineRefusal($key['id'], 401, 'This machine key was revoked.'),
            $key['state'] === 'expired' => new MachineRefusal($key['id'], 401, 'This machine key has expired. Renew it in Kanboard.'),
            !$this->available() => new MachineRefusal($key['id'], 503, 'Machine keys need Agents ' . self::VERSION . '.'),
            default => null,
        };
    }

    /** The active user a genuine key may act as under this name, or null. */
    public function account(array $key, string $username): ?array
    {
        if (!Limits::usable($username)) {
            return null;
        }
        $user = $this->container['db']->table(UserModel::TABLE)->eq('username', $username)->eq('is_active', 1)->findOne();
        if ($user === null) {
            return null;
        }
        $id = (int) $user['id'];
        $allowed = (new MachineKeyStore($this->container['db']))->covers($key['id'], $id)
            && isset($this->accounts($key['owner_user_id'], $id)[$id])
            && !$this->container['userLockingModel']->isLocked($username);
        return $allowed ? $user : null;
    }

    private function plugin(): ?object
    {
        $agents = isset($this->container['pluginLoader']) ? ($this->container['pluginLoader']->getPlugins()['Agents'] ?? null) : null;
        return is_object($agents) && is_callable([$agents, 'getMachineKeyAccounts'])
            && version_compare($agents->getPluginVersion(), self::VERSION, '>=') ? $agents : null;
    }
}
