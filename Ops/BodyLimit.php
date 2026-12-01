<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Ops;

/**
 * A hard ceiling on the request body, applied before authentication in every limits mode, so an
 * unauthenticated caller cannot make PHP hold an arbitrarily large body in memory. The configured
 * body limit still applies after authentication when limits are enforced.
 */
final class BodyLimit
{
    public const HARD_MAX = 8 * 1024 * 1024;

    /**
     * Read at most $max bytes; null when the stream holds more.
     *
     * @param resource $stream
     */
    public static function read($stream, int $max): ?string
    {
        $data = stream_get_contents($stream, $max + 1);
        if ($data === false) {
            return '';
        }
        return strlen($data) > $max ? null : $data;
    }

    public static function declaredTooLarge(string $contentLength, int $max): bool
    {
        if ($contentLength === '' || !ctype_digit($contentLength)) {
            return false;
        }
        $digits = ltrim($contentLength, '0');
        return strlen($digits) > strlen((string) $max) || (int) $digits > $max;
    }
}
