<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Mcp;

use CarmeloSantana\PHPAgents\Mcp\Server\Authenticator;
use Kanboard\Auth\ApiAccessTokenAuth;
use Pimple\Container;

final class KanboardAuthenticator implements Authenticator
{
    public function __construct(private readonly Container $container)
    {
    }

    public function authenticate(string $user, string $token): ?array
    {
        if (strcasecmp($user, 'jsonrpc') === 0 || $this->container['userLockingModel']->isLocked($user)) {
            return null;
        }

        // Kanboard's personal token provider only authenticates in API scope.
        session_set('scope', 'API');
        $provider = new ApiAccessTokenAuth($this->container);
        $provider->setUsername($user);
        $provider->setPassword($token);
        if (!$provider->authenticate()) {
            $this->failed($user);
            return null;
        }
        $this->container['userLockingModel']->resetFailedLogin($user);

        $identity = $this->container['userCacheDecorator']->getByUsername($user);
        if (empty($identity)) {
            return null;
        }

        $session = $this->container['userSession'];
        $session->initialize($identity);
        $identity = $session->getAll();
        unset($identity['api_access_token']);
        return $identity;
    }

    /**
     * What Kanboard's AuthSubscriber::onLoginFailure does for the login form. An unknown username takes
     * the same path as a known one with a bad token, so the response never says which it was.
     */
    private function failed(string $user): void
    {
        $ipAddress = $this->container['request']->getIpAddress();
        $this->container['captchaModel']->incrementFailedLogin($ipAddress);
        // Logged for fail2ban, like the login form. Control characters are stripped so a username cannot forge a line.
        $logged = preg_replace('/[\x00-\x1f\x7f]/', '', $user);
        error_log('Kanboard: user ' . ($logged === '' ? 'Unknown' : $logged) . ' authentication failure with IP address: ' . $ipAddress);
        if ($user === '') {
            return;
        }
        $locking = $this->container['userLockingModel'];
        $locking->incrementFailedLogin($user);
        if ($locking->getFailedLogin($user) > BRUTEFORCE_LOCKDOWN) {
            $locking->lock($user, BRUTEFORCE_LOCKDOWN_DURATION);
        }
    }
}
