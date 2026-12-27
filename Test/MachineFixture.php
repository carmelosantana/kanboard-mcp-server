<?php

declare(strict_types=1);

namespace McpServerTests;

use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Plugin\Agents\Model\AgentTable;
use Kanboard\Plugin\McpServer\Auth\MachineKeyStore;
use Pimple\Container;

/** A stand-in for the Agents plugin and machine keys made the way a machine makes them. */
final class MachineFixture
{
    /** @var array<int, array<int, string>> the agents each owner may use: username by user id */
    public array $allowed = [];
    public string $version = '0.13.0';
    public MachineKeyStore $store;

    public function __construct(private readonly Container $container)
    {
        // With the real Agents classes on disk, signing in as an agent reads their tables.
        if (class_exists(AgentTable::class)) {
            (new SchemaHandler($container))->loadSchema('Agents');
        }
        $this->store = new MachineKeyStore($container['db']);
        $container['pluginLoader'] = new class($this) {
            public function __construct(private object $agents) {}
            public function getPlugins(): array { return $this->agents->version === '' ? [] : ['Agents' => $this->agents]; }
        };
    }

    public function getPluginVersion(): string
    {
        return $this->version;
    }

    public function getMachineKeyAccounts(int $ownerId, ?int $agentId = null): array
    {
        $allowed = $this->allowed[$ownerId] ?? [];
        return $agentId === null ? $allowed : array_intersect_key($allowed, [$agentId => true]);
    }

    /** @return array{int, string} the key's id and the key */
    public function key(int $ownerId, array $agentIds, string $scope = 'write', bool $finish = true, ?int $replaces = null): array
    {
        $made = $this->store->create($ownerId, 'Laptop', $scope, 90, $agentIds, $replaces);
        $secret = bin2hex(random_bytes(32));
        $this->store->connect($made['code'], hash('sha256', $secret), '203.0.113.7');
        $key = MachineKeyStore::PREFIX . $made['id'] . '_' . $secret;
        if ($finish) {
            $this->store->finish($key);
        }
        return [$made['id'], $key];
    }

    /** The lines written to PHP's error log, which fail2ban reads, while $run ran. */
    public static function errorLog(callable $run): string
    {
        $log = tempnam(sys_get_temp_dir(), 'mcp-machine-log');
        $previous = ini_set('error_log', $log);
        try {
            $run();
            return (string) file_get_contents($log);
        } finally {
            ini_set('error_log', (string) $previous);
            unlink($log);
        }
    }
}
