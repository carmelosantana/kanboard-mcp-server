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
use Kanboard\Plugin\McpServer\Ops\FailureLog;
use Kanboard\Plugin\McpServer\Ops\Limits;
use Kanboard\Plugin\McpServer\Plugin;
use Kanboard\Plugin\McpServer\Mcp\ProcedureCaller;
use Kanboard\Plugin\McpServer\Tools\GoProfile;
use LogicException;
use Throwable;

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
        $queue = [];
        $succeeded = false;
        // Providers queue long work here from a tool handler, and return the caller a run ID.
        $this->container['mcpServerAfterResponse'] = $this->container->protect(static function (Closure $work) use (&$queue): void {
            if ($queue === null) {
                throw new LogicException('After-response work can only be queued while an MCP request is handled.');
            }
            $queue[] = $work;
        });
        try {
            [$status, $headers, $body] = $this->dispatchProfile($profile, $health, $go, $succeeded);
        } finally {
            unset($this->container['mcpServerAfterResponse']);
            $work = $queue;
            $queue = null;
            $this->removeSessionCookie();
        }
        $this->respond($status, $headers, $body);
        if ($succeeded && $work !== []) {
            $this->runAfterResponse($work);
        }
    }

    /**
     * Runs in normal execution, not in a shutdown function: PHP skips the remaining cleanup when one of those
     * runs out of memory. Without PHP-FPM the client may wait until the work ends.
     *
     * @param list<Closure> $queue
     */
    private function runAfterResponse(array $queue): void
    {
        ignore_user_abort(true);
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } else {
            if (ob_get_level() > 0) {
                ob_flush();
            }
            flush();
        }
        // Output would otherwise follow the reply.
        $level = ob_get_level();
        ob_start(static fn (): string => '');
        foreach ($queue as $work) {
            try {
                $work();
            } catch (Throwable $error) {
                FailureLog::write($this->logger, 'after-response work', $error);
            }
        }
        // Work that failed may have left its own buffers open.
        while (ob_get_level() > $level) {
            ob_end_clean();
        }
    }

    /** @param bool $succeeded set to true only when a tool ran and its call did not fail */
    private function dispatchProfile(string $profile, bool $health, bool $go, bool &$succeeded): array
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
        $event = [];
        $authenticator = new KanboardAuthenticator($this->container, $profile, !$health && self::isWhoami($body));
        $machineKeyId = null;
        $authorize = function (array $user) use ($registry, $profile, $limits, $body, $health, $go, &$denied, &$userId, &$isAdmin, &$machineKeyId): bool {
            $userId = (int) $user['id'];
            $machine = $user['mcp_machine_key'] ?? null;
            $machineKeyId = $machine['id'] ?? null;
            $isAdmin = $user['role'] === Role::APP_ADMIN;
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
            // Machine keys and tokens are numbered separately, so a machine key never sets the token's id.
            $this->container['mcpServerTokenId'] = $user['mcp_token_id'] ?? null;
            $this->container['mcpServerMachineKey'] = $machine;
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
                    if ($machine !== null && !$machine['finished'] && $tool->name !== 'whoami') {
                        continue;
                    }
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
            $authenticator,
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
        if ($authenticator->refusal !== null) {
            $refusal = $authenticator->refusal;
            $machineKeyId = $refusal->keyId;
            $limits->claimMachineKey($machineKeyId);
            $outcome = 'denied';
            $reply = [
                $refusal->status,
                ['Content-Type' => 'text/plain; charset=utf-8'] + ($refusal->status === 401 ? $reply[1] : []),
                $refusal->message,
            ];
        } elseif ($denied) {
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
        } elseif ($health && ($anonymousHealth || $userId !== null)) {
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

        // The adapter may return an arbitrary client-supplied name. Persist
        // only names from the plugin's own registry.
        $tool = $event['tool'] === null ? null : $registry->find($event['tool'])?->name;
        (new Audit($this->db, $this->logger))->record($userId, $tool, $outcome, $event['ms'], $ip, $limits->wouldRefuse(), $machineKeyId);
        $succeeded = $tool !== null && $outcome === 'ok';
        return $reply;
    }

    private function adapter(
        ToolRegistry $registry,
        string $profile,
        KanboardAuthenticator $kanboard,
        Closure $authorize,
        int $maxBodyBytes,
        Closure $onRequest,
        ?string $ip,
        Closure $mayAuthenticate,
        Closure $verified,
    ): HttpAdapter {
        $authenticator = new class($kanboard, $authorize, $mayAuthenticate, $verified) implements Authenticator {
            public function __construct(
                private KanboardAuthenticator $authenticator,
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
                    // A bad token commits a failure; a genuine one, refused or not, only ends its reservation.
                    ($this->verified)(isset($identity) || $this->authenticator->refusal !== null);
                }
                return $identity !== null && ($this->authorize)($identity) ? $identity : null;
            }
        };

        return new HttpAdapter(new Server($registry, version: Plugin::VERSION), $authenticator, $profile, $maxBodyBytes, $onRequest, $ip);
    }

    private static function isWhoami(string $body): bool
    {
        $message = json_decode($body);
        return $message instanceof \stdClass && ($message->method ?? null) === 'tools/call'
            && ($message->params ?? null) instanceof \stdClass && ($message->params->name ?? null) === 'whoami';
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
