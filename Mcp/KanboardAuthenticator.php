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
            return null;
        }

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
}
