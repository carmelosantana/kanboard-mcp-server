<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Mcp;

use CarmeloSantana\PHPAgents\Mcp\Server\Authenticator;
use Kanboard\Auth\ApiAccessTokenAuth;
use Kanboard\Plugin\McpServer\Ops\ClientIp;
use Pimple\Container;

final class KanboardAuthenticator implements Authenticator
{
    public function __construct(private readonly Container $container)
    {
    }

    public function authenticate(string $user, string $token): ?array
    {
        // Credentials that are not UTF-8 match no account and must not reach the database (Postgres rejects them).
        if (!mb_check_encoding($user, 'UTF-8') || !mb_check_encoding($token, 'UTF-8')) {
            $this->logFailure($user);
            return null;
        }
        if (strcasecmp($user, 'jsonrpc') === 0 || $this->container['userLockingModel']->isLocked($user)) {
            return null;
        }

        // Kanboard's personal token provider only authenticates in API scope.
        session_set('scope', 'API');
        $provider = new ApiAccessTokenAuth($this->container);
        $provider->setUsername($user);
        $provider->setPassword($token);
        if (!$provider->authenticate()) {
            $this->logFailure($user);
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
