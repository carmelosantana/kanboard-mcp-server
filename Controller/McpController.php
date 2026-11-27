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
            $adapter->handle('POST', ['Authorization' => $authorization], '{"jsonrpc":"2.0","id":1,"method":"ping"}');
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
        $registry = new ToolRegistry();
        $denied = false;
        $adapter = $this->adapter($registry, $profile, function (array $user) use ($registry, $profile, &$denied): bool {
            if ($profile === 'admin' && $user['role'] !== Role::APP_ADMIN) {
                $denied = true;
                return false;
            }

            ($this->container['mcpServerRegisterTools'])($registry, $profile);
            return true;
        });

        $headers = ['Authorization' => $this->request->getHeader('Authorization')];
        foreach (['Mcp-Protocol-Version', 'Mcp-Method', 'Mcp-Name'] as $name) {
            $value = $this->request->getHeader($name);
            if ($value !== '') {
                $headers[$name] = $value;
            }
        }

        [$status, $out, $body] = $adapter->handle($this->request->getMethod(), $headers, $this->request->getBody());
        if ($denied) {
            $this->respond(403, ['Content-Type' => 'text/plain; charset=utf-8'], 'App admin required.');
            return;
        }

        $this->respond($status, $out, $body);
    }

    private function adapter(ToolRegistry $registry, string $profile, Closure $authorize): HttpAdapter
    {
        $authenticator = new class(new KanboardAuthenticator($this->container), $authorize) implements Authenticator {
            public function __construct(private Authenticator $authenticator, private Closure $authorize) {}

            public function authenticate(string $user, string $token): ?array
            {
                $identity = $this->authenticator->authenticate($user, $token);
                return $identity !== null && ($this->authorize)($identity) ? $identity : null;
            }
        };

        return new HttpAdapter(new Server($registry, version: Plugin::VERSION), $authenticator, $profile);
    }

    private function respond(int $status, array $headers, string $body): void
    {
        if (!headers_sent()) {
            header_remove('Set-Cookie');
        }
        $this->response->withStatusCode($status);
        foreach (['Cache-Control' => 'no-store'] + $headers as $name => $value) {
            $this->response->withHeader($name, $value);
        }
        $this->response->withBody($body)->send();
    }
}
