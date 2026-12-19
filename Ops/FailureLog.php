<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Ops;

use Psr\Log\LoggerInterface;
use Throwable;

/** Logs a plugin's failure by class and place. Messages can quote arguments or secrets, so they are left out. */
final class FailureLog
{
    private const FRAMES = 5;

    public static function write(LoggerInterface $logger, string $what, Throwable $error): void
    {
        $places = [$error->getFile() . ':' . $error->getLine()];
        foreach ($error->getTrace() as $frame) {
            if (isset($frame['file'], $frame['line'])) {
                $places[] = $frame['file'] . ':' . $frame['line'];
            }
        }
        try {
            $logger->error("McpServer: $what failed with " . get_class($error) . ' at '
                . implode(' < ', array_slice($places, 0, self::FRAMES)));
        } catch (Throwable) {
            // A broken logger must leave the response intact.
        }
    }
}
