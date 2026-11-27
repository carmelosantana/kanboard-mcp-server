<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class VendorTest extends TestCase
{
    private const VENDOR_DIR = __DIR__ . '/../vendor-mcp-server';

    public function testVendoredFilesMatchChecksums(): void
    {
        $manifest = self::VENDOR_DIR . '/CHECKSUMS';
        self::assertFileExists($manifest);
        $lines = file($manifest, FILE_IGNORE_NEW_LINES);
        self::assertMatchesRegularExpression('/^# php-agents commit: [0-9a-f]{40,64}$/D', array_shift($lines));
        self::assertNotEmpty($lines);

        $recordedPaths = [];
        foreach ($lines as $line) {
            self::assertMatchesRegularExpression('/^([0-9a-f]{64})  (autoload\.php|src\/.+)$/D', $line);
            [$checksum, $path] = explode('  ', $line, 2);
            self::assertFileExists(self::VENDOR_DIR . '/' . $path);
            self::assertSame($checksum, hash_file('sha256', self::VENDOR_DIR . '/' . $path), $path);
            $recordedPaths[] = $path;
        }

        $actualPaths = ['autoload.php'];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::VENDOR_DIR . '/src', FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $actualPaths[] = substr($file->getPathname(), strlen(self::VENDOR_DIR) + 1);
        }
        self::assertEqualsCanonicalizing($actualPaths, $recordedPaths);
    }

    public function testAutoloadsHttpAdapterFromVendoredSource(): void
    {
        require_once self::VENDOR_DIR . '/autoload.php';

        $adapter = CarmeloSantana\PHPAgents\Mcp\Server\HttpAdapter::class;
        self::assertTrue(class_exists($adapter));
        self::assertSame(realpath(self::VENDOR_DIR . '/src/HttpAdapter.php'), (new ReflectionClass($adapter))->getFileName());
    }
}
