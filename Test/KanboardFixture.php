<?php

declare(strict_types=1);

namespace McpServerTests;

use Kanboard\Core\Security\Role;
use Kanboard\ServiceProvider\DatabaseProvider;
use Pimple\Container;
use ReflectionClass;
use Symfony\Component\EventDispatcher\EventDispatcher;

/** Kanboard's test providers, plus the registered API procedures. */
final class KanboardFixture
{
    public static function container(): Container
    {
        $providersFile = (new ReflectionClass(DatabaseProvider::class))->getFileName();
        require_once dirname($providersFile, 2) . '/constants.php';

        $_SESSION = [];
        $container = new Container();
        foreach ([
            'Cache', 'Helper', 'Authentication', 'Database', 'Class', 'Notification', 'Route', 'Avatar',
            'Filter', 'Formatter', 'Job', 'Queue', 'Logging', 'ExternalTask', 'Group', 'User', 'Api',
        ] as $provider) {
            $class = 'Kanboard\\ServiceProvider\\' . $provider . 'Provider';
            $container->register(new $class());
        }
        $container['dispatcher'] = new EventDispatcher();
        $container->register(new \Kanboard\ServiceProvider\ActionProvider());
        return $container;
    }

    public static function agent(Container $container, string $username, string $token): int
    {
        $id = $container['userModel']->create([
            'username' => $username,
            'password' => bin2hex(random_bytes(16)),
            'role' => Role::APP_USER,
        ]);
        $container['db']->table('users')->eq('id', $id)->update(['api_access_token' => $token]);
        return (int) $id;
    }
}
