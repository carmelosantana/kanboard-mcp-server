<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Controller;

use CarmeloSantana\PHPAgents\Mcp\Server\Authenticator;
use CarmeloSantana\PHPAgents\Mcp\Server\HttpAdapter;
use CarmeloSantana\PHPAgents\Mcp\Server\Server;
use CarmeloSantana\PHPAgents\Mcp\Server\ToolRegistry;
use Closure;
use Kanboard\Controller\BaseController;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\McpServer\Mcp\KanboardAuthenticator;
use Kanboard\Plugin\McpServer\Ops\Audit;
use Kanboard\Plugin\McpServer\Ops\Limits;
use Kanboard\Plugin\McpServer\Plugin;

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

    public function health(): void
    {
        $body = ['status' => 'ok', 'version' => Plugin::VERSION];
        $authorization = $this->request->getHeader('Authorization');
        if ($authorization !== '') {
            $adapter = $this->adapter(new ToolRegistry(), 'full', function (array $user) use (&$body): bool {
                if ($user['role'] === Role::APP_ADMIN) {
                    $counters = $this->container['mcpServerHealthCounters'] ?? static fn (): array => [];
                    $body['counters'] = $counters();
                }
                return true;
            });
            // Reuse the transport's personal-token parser without dispatching any client input.
            try {
                $adapter->handle('POST', ['Authorization' => $authorization], '{"jsonrpc":"2.0","id":1,"method":"ping"}');
            } finally {
                $this->removeSessionCookie();
            }
        }
        $this->respond(200, ['Content-Type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
    }

    public function unknownPath(): void
    {
        // Kanboard otherwise sends unmatched paths to the dashboard.
        $this->respond(404, ['Content-Type' => 'text/plain; charset=utf-8'], 'Not found.');
    }

    private function handleProfile(string $profile): void
    {
        try {
            [$status, $headers, $body] = $this->dispatchProfile($profile);
        } finally {
            $this->removeSessionCookie();
        }
        $this->respond($status, $headers, $body);
    }

    private function dispatchProfile(string $profile): array
    {
        $registry = new ToolRegistry();
        $limits = new Limits($this->db, $this->configModel);
        $ip = filter_var($this->request->getIpAddress(), FILTER_VALIDATE_IP);
        $ip = $ip === false ? null : inet_ntop(inet_pton($ip));
        $body = $this->request->getBody();
        $authorization = $this->request->getHeader('Authorization');
        $userId = null;
        $attemptedUser = null;
        $denied = false;
        $event = [];
        $authorize = function (array $user) use ($registry, $profile, $limits, $body, &$denied, &$userId): bool {
            $userId = (int) $user['id'];
            if ($profile === 'admin' && $user['role'] !== Role::APP_ADMIN) {
                $denied = true;
                return false;
            }

            $limits->claimUser($userId);
            $limits->checkBody(strlen($body));
            if ($limits->retryAfter() > 0) {
                return false;
            }
            ($this->container['mcpServerRegisterTools'])($registry, $profile);
            return true;
        };
        $adapter = $this->adapter(
            $registry,
            $profile,
            $authorize,
            $limits->maxBodyBytes(),
            static function (array $requestEvent) use (&$event): void {
                $event = $requestEvent;
            },
            $ip,
            static function (string $username) use (&$attemptedUser): void {
                $attemptedUser = $username;
            },
        );

        $headers = ['Authorization' => $authorization];
        foreach (['Mcp-Protocol-Version', 'Mcp-Method', 'Mcp-Name'] as $name) {
            $value = $this->request->getHeader($name);
            if ($value !== '') {
                $headers[$name] = $value;
            }
        }

        $reply = $adapter->handle($this->request->getMethod(), $headers, $body);
        $outcome = $event['outcome'];
        if ($denied) {
            $outcome = 'denied';
            $reply = [403, ['Content-Type' => 'text/plain; charset=utf-8'], 'App admin required.'];
        } elseif ($outcome === 'unauthenticated' && $userId === null) {
            $limits->claimUnauthenticated($ip, trim($authorization) !== '', $attemptedUser);
        }

        if (($retryAfter = $limits->retryAfter()) > 0) {
            $outcome = 'rate_limited';
            $reply = [429, [
                'Content-Type' => 'text/plain; charset=utf-8',
                'Retry-After' => (string) $retryAfter,
            ], 'Too many requests.'];
        }

        // The adapter may return an arbitrary client-supplied name. Persist
        // only names from the plugin's own registry.
        $tool = $event['tool'] === null ? null : $registry->find($event['tool'])?->name;
        (new Audit($this->db))->record($userId, $tool, $outcome, $event['ms'], $ip, $limits->wouldRefuse());
        return $reply;
    }

    private function adapter(
        ToolRegistry $registry,
        string $profile,
        Closure $authorize,
        int $maxBodyBytes = 1_048_576,
        ?Closure $onRequest = null,
        ?string $ip = null,
        ?Closure $onAuthAttempt = null,
    ): HttpAdapter {
        $authenticator = new class(new KanboardAuthenticator($this->container), $authorize, $onAuthAttempt) implements Authenticator {
            public function __construct(
                private Authenticator $authenticator,
                private Closure $authorize,
                private ?Closure $onAuthAttempt,
            ) {}

            public function authenticate(string $user, string $token): ?array
            {
                if ($this->onAuthAttempt !== null) {
                    ($this->onAuthAttempt)($user);
                }
                $identity = $this->authenticator->authenticate($user, $token);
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
