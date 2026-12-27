<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Mcp;

use McpServerVendor\PHPAgents\Mcp\Server\Authenticator;
use Kanboard\Core\Http\Request;
use Kanboard\Model\UserModel;
use Kanboard\Plugin\Agents\Model\AgentAccess;
use Kanboard\Plugin\McpServer\Auth\MachineAgents;
use Kanboard\Plugin\McpServer\Auth\MachineKeyStore;
use Kanboard\Plugin\McpServer\Auth\MachineRefusal;
use Kanboard\Plugin\McpServer\Auth\TokenStore;
use Kanboard\Plugin\McpServer\Ops\ClientIp;
use Kanboard\Plugin\McpServer\Ops\Limits;
use Pimple\Container;

final class KanboardAuthenticator implements Authenticator
{
    /** Set when authenticate() returned null for a genuine machine key. */
    public private(set) ?MachineRefusal $refusal = null;

    /** @param bool $whoami whether the request only calls whoami, all that a machine may do before it is set up */
    public function __construct(
        private readonly Container $container,
        private readonly string $profile = 'full',
        private readonly bool $whoami = false,
    ) {
    }

    public function authenticate(string $user, #[\SensitiveParameter] string $token): ?array
    {
        $this->refusal = null;
        if (str_starts_with($token, MachineKeyStore::PREFIX)) {
            return $this->machine($user, $token);
        }
        // Credentials the database cannot take (not UTF-8, or NUL) match no account and never reach it.
        if (!Limits::usable($user) || !Limits::usable($token)) {
            self::logFailure($this->container['request'], $user);
            return null;
        }
        if (strcasecmp($user, 'jsonrpc') === 0) {
            return null;
        }

        session_set('scope', 'API');
        $db = $this->container['db'];
        $identity = $db->table(UserModel::TABLE)->eq('username', $user)->eq('is_active', 1)->findOne();
        $verified = (new TokenStore($db))->verify((int) ($identity['id'] ?? 0), $token);
        if (empty($identity) || $verified === null) {
            self::logFailure($this->container['request'], $user);
            return null;
        }
        if ($this->container['userLockingModel']->isLocked($user)) {
            return null;
        }

        $identity = $this->signIn($identity);
        $identity['mcp_token_scope'] = $verified['scope'];
        $identity['mcp_token_id'] = $verified['id'];
        return $identity;
    }

    private function machine(string $user, #[\SensitiveParameter] string $token): ?array
    {
        $store = new MachineKeyStore($this->container['db']);
        $key = $store->verify($token);
        if ($key === null) {
            self::logFailure($this->container['request'], $user);
            return null;
        }
        $agents = new MachineAgents($this->container);
        $account = null;
        $this->refusal = $agents->refusal($key) ?? match (true) {
            $this->profile === 'admin' => new MachineRefusal($key['id'], 403, 'Machine keys cannot use the admin endpoints.'),
            ($account = $agents->account($key, $user)) === null => new MachineRefusal($key['id'], 403, 'This key cannot act as that account.'),
            $key['state'] !== 'active' && !$this->whoami => new MachineRefusal($key['id'], 403, 'Finish connecting this machine.'),
            default => null,
        };
        if ($this->refusal !== null) {
            return null;
        }
        $store->touch($key['id']);
        session_set('scope', 'API');
        $identity = $this->signIn($account);
        $identity['mcp_token_scope'] = $key['scope'];
        $identity['mcp_machine_key'] = $store->describe($key);
        return $identity;
    }

    private function signIn(array $user): array
    {
        $session = $this->container['userSession'];
        $session->initialize($user);
        if (isset($this->container['pluginLoader']) && array_key_exists('Agents', $this->container['pluginLoader']->getPlugins())
            && class_exists(AgentAccess::class)) {
            (new AgentAccess($this->container))->syncAfterSignIn();
        }
        // Kanboard set the timezone while it booted, before this caller was known.
        $this->container['timezoneModel']->setCurrentTimezone();
        $identity = $session->getAll();
        unset($identity['api_access_token']);
        return $identity;
    }

    /**
     * Logs the failure for fail2ban, as the login form does. It never touches Kanboard's account lock or
     * IP captcha: strangers could otherwise lock anyone out of the web login. Ops\Limits stops brute force.
     */
    public static function logFailure(Request $request, string $user): void
    {
        $ipAddress = ClientIp::fromRequest($request) ?? 'Unknown';
        error_log('Kanboard: user ' . self::loggable($user) . ' authentication failure with IP address: ' . $ipAddress);
    }

    /** A username with no control, format or line/paragraph separator characters; invalid UTF-8 as hex. */
    public static function loggable(string $user): string
    {
        if (!mb_check_encoding($user, 'UTF-8')) {
            return 'hex:' . bin2hex($user);
        }
        $user = (string) preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', '', $user);
        return $user === '' ? 'Unknown' : $user;
    }
}
