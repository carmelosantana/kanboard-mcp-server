<?php

declare(strict_types=1);

namespace McpServerTests;

use Kanboard\Core\Security\Role;
use Kanboard\ServiceProvider\DatabaseProvider;
use PDO;
use Pimple\Container;
use ReflectionClass;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * Kanboard's test providers, plus the registered API procedures, on an empty database: SQLite gets a fresh
 * :memory: one per connection; MariaDB and Postgres are dropped and recreated per test, as Kanboard's own
 * tests/units/Base does. Pair every container() with release() in tearDown.
 */
final class KanboardFixture
{
    public static function container(): Container
    {
        $providersFile = (new ReflectionClass(DatabaseProvider::class))->getFileName();
        require_once dirname($providersFile, 2) . '/constants.php';

        $_SESSION = [];
        self::resetDatabase();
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

    /**
     * Closes the test's connection. PHPUnit keeps every test object (and so its container) alive until the run
     * ends, and Postgres refuses the next test's DROP DATABASE while any session is still connected.
     */
    public static function release(?Container $container): void
    {
        $_SESSION = [];
        if ($container !== null && $container->offsetExists('db')) {
            $container['db']->closeConnection();
        }
        gc_collect_cycles();
    }

    private static function resetDatabase(): void
    {
        if (DB_DRIVER === 'mysql') {
            $pdo = new PDO('mysql:host=' . DB_HOSTNAME, DB_USERNAME, DB_PASSWORD);
            $pdo->exec('DROP DATABASE IF EXISTS ' . DB_NAME);
            $pdo->exec('CREATE DATABASE ' . DB_NAME);
        } elseif (DB_DRIVER === 'postgres') {
            $pdo = new PDO('pgsql:host=' . DB_HOSTNAME, DB_USERNAME, DB_PASSWORD);
            $pdo->exec('DROP DATABASE IF EXISTS ' . DB_NAME);
            $pdo->exec('CREATE DATABASE ' . DB_NAME . ' WITH OWNER ' . DB_USERNAME);
        }
    }

    public static function mcpToken(Container $container, int $userId): string
    {
        (new \Kanboard\Core\Plugin\SchemaHandler($container))->loadSchema('McpServer');
        return (new \Kanboard\Plugin\McpServer\Auth\TokenStore($container['db']))->issue($userId, 'Fixture', 'write', null)['token'];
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

    /** A logger that keeps its messages, for both of Kanboard's log() signatures. */
    public static function recordingLogger(): \Kanboard\Core\Log\Logger
    {
        if ((new \ReflectionMethod(\Kanboard\Core\Log\Logger::class, 'log'))->hasReturnType()) {
            return new class extends \Kanboard\Core\Log\Logger {
                public array $messages = [];

                public function log($level, \Stringable|string $message, array $context = []): void
                {
                    $this->messages[] = $message;
                }
            };
        }
        return new class extends \Kanboard\Core\Log\Logger {
            public array $messages = [];

            public function log($level, $message, array $context = [])
            {
                $this->messages[] = $message;
            }
        };
    }
}
