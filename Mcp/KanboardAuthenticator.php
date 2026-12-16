<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Mcp;

use McpServerVendor\PHPAgents\Mcp\Server\Authenticator;
use Kanboard\Auth\ApiAccessTokenAuth;
use Kanboard\Model\UserModel;
use Kanboard\Plugin\Agents\Model\AgentAccess;
use Kanboard\Plugin\McpServer\Auth\TokenStore;
use Kanboard\Plugin\McpServer\Ops\ClientIp;
use Kanboard\Plugin\McpServer\Ops\Limits;
use Pimple\Container;

final class KanboardAuthenticator implements Authenticator
{
    public function __construct(private readonly Container $container)
    {
    }

    public function authenticate(string $user, #[\SensitiveParameter] string $token): ?array
    {
        // Credentials the database cannot take (not UTF-8, or NUL) match no account and never reach it.
        if (!Limits::usable($user) || !Limits::usable($token)) {
            $this->logFailure($user);
            return null;
        }
        if (strcasecmp($user, 'jsonrpc') === 0) {
            return null;
        }

        // Kanboard's personal token provider requires API scope.
        // Check credentials before the account lock so locked, unknown and wrong-token callers
        // all run the credential lookup.
        session_set('scope', 'API');
        $isMcpToken = TokenStore::looksLike($token);
        $identity = null;
        $scope = 'write';
        if ($isMcpToken) {
            $db = $this->container['db'];
            $identity = $db->table(UserModel::TABLE)->eq('username', $user)->eq('is_active', 1)->findOne();
            $verified = (new TokenStore($db))->verify((int) ($identity['id'] ?? 0), $token);
            if (empty($identity) || $verified === null) {
                $this->logFailure($user);
                return null;
            }
            $scope = $verified['scope'];
        } else {
            $provider = new ApiAccessTokenAuth($this->container);
            $provider->setUsername($user);
            $provider->setPassword($token);
            if (!$provider->authenticate()) {
                $this->logFailure($user);
                return null;
            }
        }
        if ($this->container['userLockingModel']->isLocked($user)) {
            return null;
        }

        $identity ??= $this->container['userCacheDecorator']->getByUsername($user);
        if (empty($identity)) {
            return null;
        }

        $session = $this->container['userSession'];
        $session->initialize($identity);
        if (isset($this->container['pluginLoader']) && array_key_exists('Agents', $this->container['pluginLoader']->getPlugins())
            && class_exists(AgentAccess::class)) {
            (new AgentAccess($this->container))->syncAfterSignIn();
        }
        $identity = $session->getAll();
        unset($identity['api_access_token']);
        $identity['mcp_token_scope'] = $scope;
        $identity['mcp_token_legacy'] = !$isMcpToken;
        return $identity;
    }

    /**
     * Logs the failure for fail2ban, as the login form does. It never touches Kanboard's account lock or
     * IP captcha: strangers could otherwise lock anyone out of the web login. Ops\Limits stops brute force.
     */
    private function logFailure(string $user): void
    {
        $ipAddress = ClientIp::fromRequest($this->container['request']) ?? 'Unknown';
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
