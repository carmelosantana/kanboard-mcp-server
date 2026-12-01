<?php

declare(strict_types=1);

namespace McpServerTests;

use Kanboard\Plugin\McpServer\Ops\BodyLimit;
use PHPUnit\Framework\TestCase;

final class BodyLimitTest extends TestCase
{
    public function testReadsABodyWithinTheCap(): void
    {
        self::assertSame('abcd', BodyLimit::read($this->stream('abcd'), 4));
    }

    public function testRefusesABodyOverTheCapWithoutReadingItAll(): void
    {
        $stream = $this->stream(str_repeat('x', 100));
        self::assertNull(BodyLimit::read($stream, 10));
        self::assertSame(11, ftell($stream));
    }

    public function testDeclaredLengthOverTheCapIsTooLarge(): void
    {
        self::assertTrue(BodyLimit::declaredTooLarge('11', 10));
        self::assertTrue(BodyLimit::declaredTooLarge('99999999999999999999999', 10));
        self::assertFalse(BodyLimit::declaredTooLarge('10', 10));
        self::assertFalse(BodyLimit::declaredTooLarge('', 10));
        self::assertFalse(BodyLimit::declaredTooLarge('abc', 10));
    }

    public function testTheHardCapIsEightMebibytes(): void
    {
        self::assertSame(8 * 1024 * 1024, BodyLimit::HARD_MAX);
    }

    /** @return resource */
    private function stream(string $data)
    {
        $stream = fopen('php://memory', 'w+b');
        fwrite($stream, $data);
        rewind($stream);
        return $stream;
    }
}
