<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Plugin\McpServer\Auth\MachineAgents;
use Kanboard\Plugin\McpServer\Auth\MachineKeyStore;
use Kanboard\Plugin\McpServer\Mcp\KanboardAuthenticator;
use Kanboard\Plugin\McpServer\Ops\ApiReply;
use Kanboard\Plugin\McpServer\Ops\Audit;
use Kanboard\Plugin\McpServer\Ops\ClientIp;
use Kanboard\Plugin\McpServer\Ops\Limits;

/** What a machine calls to connect, renew and look up its own key. No browser session is involved. */
final class MachineApiController extends BaseController
{
    use ApiReply;

    private const MAX_BODY = 4096;

    /** Trades a setup code and the hash of the machine's own secret for the key's id. */
    public function connect(): void
    {
        $this->handle('connect', function (MachineKeyStore $store, Limits $limits, ?string $ip, string $body): array {
            $claim = json_decode($body);
            $code = $claim->code ?? null;
            $hash = $claim->secret_hash ?? null;
            if (!is_string($code) || !is_string($hash) || preg_match('/\A[0-9a-f]{64}\z/', $hash) !== 1) {
                $limits->claimUnauthenticated($ip, false, null);
                return [400, 'Send a setup code and a secret hash.', null, 'invalid'];
            }
            if (!(new MachineAgents($this->container))->available()) {
                return [503, 'Machine keys need Agents ' . MachineAgents::VERSION . '.', null, 'denied'];
            }
            return $this->proven($limits, $ip, 'machine-setup', 'This setup code is wrong, used or expired.',
                static fn (): ?array => $store->connect($code, $hash, $ip));
        });
    }

    /** What the key's machine may know about it. */
    public function status(): void
    {
        $this->withKey('status', static fn (MachineKeyStore $store, string $key): bool => true);
    }

    /** The machine has stored the key and every agent answered, so a key it replaces can retire. */
    public function finish(): void
    {
        $this->withKey('finish', static fn (MachineKeyStore $store, string $key): bool => $store->finish($key));
    }

    private function withKey(string $action, callable $run): void
    {
        $this->handle($action, function (MachineKeyStore $store, Limits $limits, ?string $ip) use ($run): array {
            preg_match('/\ABearer[ \t]+(\S+)\z/i', trim($this->request->getHeader('Authorization'), " \t"), $matches);
            $key = $matches[1] ?? '';
            $result = $this->proven($limits, $ip, 'machine', 'Invalid credentials.', static fn (): ?array => $store->verify($key));
            $row = $result[1];
            if (!is_array($row)) {
                return $result;
            }
            $limits->claimMachineKey($row['id']);
            $agents = new MachineAgents($this->container);
            $refusal = $agents->refusal($row);
            if ($refusal === null && !$run($store, $key)) {
                // Revoked or expired since it was read.
                $refusal = $agents->refusal($store->verify($key) ?? ['state' => 'revoked'] + $row);
            }
            return $refusal === null
                ? [200, $store->verify($key) ?? $row, $row['id'], 'ok']
                : [$refusal->status, $refusal->message, $row['id'], 'denied'];
        });
    }

    /**
     * Runs $prove as a sign-in attempt from this address: null from it is a failed one.
     *
     * @return array{int, array|string, ?int, string} status, row or error, key id and audit outcome
     */
    private function proven(Limits $limits, ?string $ip, string $name, string $error, callable $prove): array
    {
        $reservation = $limits->reserveAuth($ip, null);
        if ($reservation === null) {
            return [429, 'Too many requests.', null, 'rate_limited'];
        }
        $row = $prove();
        if ($row === null) {
            $limits->failAuth($reservation);
            $limits->claimUnauthenticated($ip, false, null);
            KanboardAuthenticator::logFailure($this->request, $name);
            return [401, $error, null, 'unauthenticated'];
        }
        $limits->releaseAuth($reservation);
        return [200, $row, $row['id'], 'ok'];
    }

    private function handle(string $action, callable $run): void
    {
        $started = hrtime(true);
        $headers = ['Content-Type' => 'application/json'];
        if ($this->request->getMethod() !== 'POST') {
            $this->respond(405, $headers + ['Allow' => 'POST'], '{"error":"POST required."}');
            return;
        }
        $body = $this->boundedBody(self::MAX_BODY);
        if ($body === null) {
            $this->respond(413, $headers, '{"error":"Request body too large."}');
            return;
        }
        $ip = ClientIp::fromRequest($this->request);
        $limits = new Limits($this->db, $this->configModel);
        $store = new MachineKeyStore($this->db);
        [$status, $result, $keyId, $outcome] = $run($store, $limits, $ip, $body);
        if (($retryAfter = $limits->retryAfter()) > 0) {
            [$status, $result, $outcome] = [429, 'Too many requests.', 'rate_limited'];
            $headers['Retry-After'] = (string) $retryAfter;
        }
        if ($status === 401) {
            $headers['WWW-Authenticate'] = 'Bearer realm="kanboard-mcp", error="invalid_token"';
        }
        (new Audit($this->db, $this->logger))->record(
            null, 'machine/' . $action, $outcome, (hrtime(true) - $started) / 1_000_000, $ip, $limits->wouldRefuse(), $keyId,
        );
        $this->respond($status, $headers, json_encode(
            is_array($result) ? $store->describe($result) : ['error' => $result],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        ));
    }
}
