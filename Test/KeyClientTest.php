<?php

declare(strict_types=1);

namespace McpServerTests;

use PHPUnit\Framework\TestCase;

/** Runs the client's own tests with the PHPUnit suite, so that CI covers them. */
final class KeyClientTest extends TestCase
{
    public function testTheMachineKeyClientPassesItsTests(): void
    {
        exec('command -v node', $node, $missing);
        if ($missing !== 0) {
            self::markTestSkipped('Needs Node.');
        }
        exec('node --test --test-timeout=60000 ' . escapeshellarg(__DIR__ . '/kb-key.test.mjs') . ' 2>&1', $output, $status);
        self::assertSame(0, $status, implode("\n", $output));
    }
}
