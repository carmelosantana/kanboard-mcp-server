<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Controller;

use McpServerVendor\PHPAgents\Mcp\Server\Authenticator;
use McpServerVendor\PHPAgents\Mcp\Server\HttpAdapter;
use McpServerVendor\PHPAgents\Mcp\Server\Server;
use McpServerVendor\PHPAgents\Mcp\Server\ToolRegistry;
use Closure;
use Kanboard\Controller\BaseController;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\McpServer\Mcp\KanboardAuthenticator;
use Kanboard\Plugin\McpServer\Ops\Audit;
use Kanboard\Plugin\McpServer\Ops\BodyLimit;
use Kanboard\Plugin\McpServer\Ops\ClientIp;
use Kanboard\Plugin\McpServer\Ops\Limits;
use Kanboard\Plugin\McpServer\Plugin;
use Kanboard\Plugin\McpServer\Mcp\ProcedureCaller;
use Kanboard\Plugin\McpServer\Tools\GoProfile;

final class McpController extends BaseController
{
    public function full(): void
    {
        $this->handleProfile('full');
    }

    public function core(): void
    {
        $this->handleProfile('core');
    }

    public function admin(): void
    {
        $this->handleProfile('admin');
    }

    public function go(): void
    {
        $this->handleProfile('full', go: true);
    }

    public function goAdmin(): void
    {
        $this->handleProfile('admin', go: true);
    }

    public function health(): void
    {
        $this->handleProfile('full', health: true);
    }

    public function unknownPath(): void
    {
        // Kanboard otherwise sends unmatched paths to the dashboard.
        $this->respond(404, ['Content-Type' => 'text/plain; charset=utf-8'], 'Not found.');
    }

    private function handleProfile(string $profile, bool $health = false, bool $go = false): void
    {
        try {
            [$status, $headers, $body] = $this->dispatchProfile($profile, $health, $go);
        } finally {
            $this->removeSessionCookie();
        }
        $this->respond($status, $headers, $body);
    }

    private function dispatchProfile(string $profile, bool $health, bool $go): array
    {
        $registry = new ToolRegistry();
        $limits = new Limits($this->db, $this->configModel);
        $ip = ClientIp::fromRequest($this->request);
        // Health uses the transport's token parser and a fixed ping body.
        if ($health) {
            $body = '{"jsonrpc":"2.0","id":1,"method":"ping"}';
        } else {
            $body = $this->boundedBody();
            if ($body === null) {
                return [413, ['Content-Type' => 'text/plain; charset=utf-8'], 'Request body too large.'];
            }
        }
        $authorization = $this->request->getHeader('Authorization');
        $hasAuthorization = trim($authorization) !== '';
        $anonymousHealth = $health && !$hasAuthorization;
        $userId = null;
        $attemptedUser = null;
        $reservation = null;
        $denied = false;
        $isAdmin = false;
        $legacy = false;
        $event = [];
        $authorize = function (array $user) use ($registry, $profile, $limits, $body, $health, $go, &$denied, &$userId, &$isAdmin, &$legacy): bool {
            $userId = (int) $user['id'];
            $isAdmin = $user['role'] === Role::APP_ADMIN;
            $legacy = (bool) ($user['mcp_token_legacy'] ?? false);
            $limits->claimUser($userId);
            if ($profile === 'admin' && !$isAdmin) {
                $denied = true;
                return false;
            }
            if ($limits->retryAfter() > 0) {
                return false;
            }
            $scope = $user['mcp_token_scope'] ?? 'read';
            $this->container['mcpServerTokenScope'] = $scope;
            if (!$health) {
                $limits->checkBody(strlen($body));
                $register = $this->container['mcpServerRegisterTools'];
                $source = new ToolRegistry();
                $register($source, $profile);
                $tools = $source->forProfile($profile);
                if ($go) {
                    $tools = GoProfile::adapt($tools, $profile, new ProcedureCaller($this->container));
                }
                foreach ($tools->list() as $tool) {
                    if ($scope === 'write' || ($tool->annotations['readOnlyHint'] ?? false) === true) {
                        $registry->add($tool);
                    }
                }
            }
            return true;
        };
        $adapter = $this->adapter(
            $registry,
            $profile,
            $authorize,
            $health ? PHP_INT_MAX : $limits->maxBodyBytes(),
            static function (array $requestEvent) use (&$event): void {
                $event = $requestEvent;
            },
            $ip,
            static function (string $username) use ($limits, $ip, &$attemptedUser, &$reservation): bool {
                $attemptedUser = $username;
                $reservation = $limits->reserveAuth($ip, $username);
                return $reservation !== null && $limits->retryAfter() === 0;
            },
            static function (bool $valid) use ($limits, &$reservation): void {
                if ($reservation !== null) {
                    $valid ? $limits->releaseAuth($reservation) : $limits->failAuth($reservation);
                    $reservation = null;
                }
            },
        );

        $headers = ['Authorization' => $authorization];
        if (!$health) {
            foreach (['Mcp-Protocol-Version', 'Mcp-Method', 'Mcp-Name'] as $name) {
                $value = $this->request->getHeader($name);
                if ($value !== '') {
                    $headers[$name] = $value;
                }
            }
        }

        $reply = $adapter->handle($health ? 'POST' : $this->request->getMethod(), $headers, $body);
        $outcome = $event['outcome'];
        if ($denied) {
            $outcome = 'denied';
            $reply = [403, ['Content-Type' => 'text/plain; charset=utf-8'], 'App admin required.'];
        } elseif (!$anonymousHealth && $outcome === 'unauthenticated' && $userId === null && $limits->retryAfter() === 0) {
            // An attempt that named a user was charged before its token was checked.
            $limits->claimUnauthenticated($ip, $hasAuthorization && $attemptedUser === null, $attemptedUser);
        }

        if (($retryAfter = $limits->retryAfter()) > 0) {
            $outcome = 'rate_limited';
            $reply = [429, [
                'Content-Type' => 'text/plain; charset=utf-8',
                'Retry-After' => (string) $retryAfter,
            ], 'Too many requests.'];
        } elseif ($health) {
            $status = ['status' => 'ok', 'version' => Plugin::VERSION];
            if ($isAdmin) {
                $counters = $this->container['mcpServerHealthCounters'] ?? static fn (): array => [];
                $status['counters'] = $counters();
            }
            $reply = [200, ['Content-Type' => 'application/json'], json_encode($status, JSON_THROW_ON_ERROR)];
            if ($anonymousHealth) {
                return $reply;
            }
        }

        if ($legacy) {
            $reply[1]['Deprecation'] = 'true';
            $reply[1]['X-McpServer-Notice'] = 'Kanboard API tokens stop working with McpServer 0.5.0. Create an MCP token on your profile page.';
        }

        // The adapter may return an arbitrary client-supplied name. Persist
        // only names from the plugin's own registry.
        $tool = $event['tool'] === null ? null : $registry->find($event['tool'])?->name;
        (new Audit($this->db, $this->logger))->record($userId, $tool, $outcome, $event['ms'], $ip, $limits->wouldRefuse());
        return $reply;
    }

    private function adapter(
        ToolRegistry $registry,
        string $profile,
        Closure $authorize,
        int $maxBodyBytes,
        Closure $onRequest,
        ?string $ip,
        Closure $mayAuthenticate,
        Closure $verified,
    ): HttpAdapter {
        $authenticator = new class(new KanboardAuthenticator($this->container), $authorize, $mayAuthenticate, $verified) implements Authenticator {
            public function __construct(
                private Authenticator $authenticator,
                private Closure $authorize,
                private Closure $mayAuthenticate,
                private Closure $verified,
            ) {}

            public function authenticate(string $user, #[\SensitiveParameter] string $token): ?array
            {
                if (!($this->mayAuthenticate)($user)) {
                    return null;
                }
                try {
                    $identity = $this->authenticator->authenticate($user, $token);
                } finally {
                    // A bad token commits a failure; a valid one only ends its reservation.
                    ($this->verified)(isset($identity));
                }
                return $identity !== null && ($this->authorize)($identity) ? $identity : null;
            }
        };

        return new HttpAdapter(new Server($registry, version: Plugin::VERSION), $authenticator, $profile, $maxBodyBytes, $onRequest, $ip);
    }

    private function removeSessionCookie(): void
    {
        if (!headers_sent()) {
            header_remove('Set-Cookie');
        }
    }

    /** The body, read up to BodyLimit::HARD_MAX before any authentication; null when larger. */
    private function boundedBody(): ?string
    {
        if (BodyLimit::declaredTooLarge((string) $this->request->getServerVariable('CONTENT_LENGTH'), BodyLimit::HARD_MAX)) {
            return null;
        }
        $stream = ($this->container['mcpServerInput'])();
        try {
            return BodyLimit::read($stream, BodyLimit::HARD_MAX);
        } finally {
            fclose($stream);
        }
    }

    private function respond(int $status, array $headers, string $body): void
    {
        $this->removeSessionCookie();
        $this->response->withStatusCode($status);
        foreach (['Cache-Control' => 'no-store'] + $headers as $name => $value) {
            $this->response->withHeader($name, $value);
        }
        $this->response->withBody($body)->send();
    }
}
