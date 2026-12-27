<?php

namespace Kanboard\Plugin\McpServer;

use McpServerVendor\PHPAgents\Mcp\Server\ToolRegistry;
use Kanboard\Core\Plugin\Base;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\McpServer\Auth\MachineKeyStore;
use Kanboard\Plugin\McpServer\Mcp\BosunProfile;
use Kanboard\Plugin\McpServer\Mcp\ProcedureCaller;
use Kanboard\Plugin\McpServer\Ops\Metrics;
use Kanboard\Plugin\McpServer\Tools\Chat;
use Kanboard\Plugin\McpServer\Tools\Composite;
use Kanboard\Plugin\McpServer\Tools\Delete;
use Kanboard\Plugin\McpServer\Tools\Folded;
use Kanboard\Plugin\McpServer\Tools\Hot;
use Kanboard\Plugin\McpServer\Tools\Providers;

class Plugin extends Base
{
    public const VERSION = '0.9.0';

    public function initialize()
    {
        require_once __DIR__ . '/vendor-mcp-server/autoload.php';

        $routes = [
            '/mcp' => 'full',
            '/mcp/core' => 'core',
            '/mcp/admin' => 'admin',
            '/mcp/go' => 'go',
            '/mcp/go-admin' => 'goAdmin',
            '/mcp/health' => 'health',
            '/mcp/:unmatched' => 'unknownPath',
        ];
        $this->applicationAccessMap->add('McpController', array_values($routes), Role::APP_PUBLIC);
        foreach ($routes as $path => $action) {
            $this->route->addRoute($path, 'McpController', $action, 'McpServer');
        }
        foreach (['connect', 'finish', 'status'] as $action) {
            $this->route->addRoute('/mcp/machine/' . $action, 'MachineApiController', $action, 'McpServer');
        }
        $this->applicationAccessMap->add('MachineApiController', ['connect', 'finish', 'status'], Role::APP_PUBLIC);
        $this->applicationAccessMap->add('SettingsController', ['show', 'save'], Role::APP_ADMIN);
        $this->applicationAccessMap->add('TokenController', ['index', 'create', 'revoke'], Role::APP_USER);
        $this->applicationAccessMap->add('MachineController', ['index', 'create', 'update', 'revoke', 'progress'], Role::APP_USER);
        // Tells owners on their own dashboard before a machine's key runs out.
        $this->hook->on('template:dashboard:show:before-filter-box', [
            'template' => 'McpServer:dashboard/machines',
            'callable' => fn (array $user = []): array => ['expiring' => (int) ($user['id'] ?? 0) === (int) $this->userSession->getId()
                ? (new MachineKeyStore($this->db))->expiring((int) $user['id']) : []],
        ]);
        $this->hook->on('template:config:sidebar', ['template' => 'McpServer:config/sidebar']);
        $this->hook->on('template:user:sidebar:actions', ['template' => 'McpServer:user/sidebar']);
        $this->hook->on('kit:modules', static fn (string $controller, ?string $plugin): array =>
            $controller === 'SettingsController' && $plugin === 'McpServer' ? ['settings'] : []
        );
        // The MCP request body is read from here, bounded (Ops\BodyLimit); tests swap in a memory stream.
        if (!isset($this->container['mcpServerInput'])) {
            $this->container['mcpServerInput'] = $this->container->protect(static fn () => fopen('php://input', 'rb'));
        }
        $this->container['mcpServerHealthCounters'] = $this->container->protect(
            fn (): array => (new Metrics($this->db))->snapshot(),
        );

        // Bootstrap opens the browser session before authentication middleware runs.
        $this->on('app.bootstrap', static function ($container): void {
            $router = $container['router'];
            if ($router->getPlugin() === 'McpServer' && in_array($router->getController(), ['McpController', 'MachineApiController'], true)) {
                if (session_status() === PHP_SESSION_ACTIVE) {
                    session_abort();
                }
                $_SESSION = [];
            }
        });

        $this->container['mcpBosun'] = static fn ($container) => new BosunProfile($container);

        $this->container['mcpServerRegisterTools'] = $this->container->protect(
            function (ToolRegistry $registry, string $profile): void {
                $caller = new ProcedureCaller($this->container);
                Hot::register($registry, $caller);
                // Registered only while AgentChat is loaded.
                Chat::register($registry, $this->container);
                // Reserve built-in names across all profiles. The server filters visibility on dispatch.
                Folded::registerReads($registry, $caller, $this->container);
                Folded::registerWrites($registry, $caller, $this->container);
                Delete::register($registry, $caller, $this->container, $profile);
                Folded::registerAdmin($registry, $caller, $this->container);

                Composite\Promote::register($registry, $caller, $this->container);
                Composite\Wip::register($registry, $caller, $this->container);
                Composite\Whoami::register($registry, $caller, $this->container);
                Providers::register($registry, $caller, $this->container);
            },
        );
    }

    public function getPluginName()
    {
        return 'McpServer';
    }

    public function getPluginDescription()
    {
        return 'Model Context Protocol server for Kanboard.';
    }

    public function getPluginVersion()
    {
        return self::VERSION;
    }

    public function getPluginAuthor()
    {
        return 'Carmelo Santana';
    }

    public function getPluginLicense()
    {
        return 'MIT';
    }

    public function getPluginHomepage()
    {
        return 'https://github.com/carmelosantana/kanboard-mcp-server';
    }

    public function getCompatibleVersion()
    {
        return '>=1.2.49';
    }
}
