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

        $adapter = McpServerVendor\PHPAgents\Mcp\Server\HttpAdapter::class;
        self::assertTrue(class_exists($adapter));
        self::assertSame(realpath(self::VENDOR_DIR . '/src/HttpAdapter.php'), (new ReflectionClass($adapter))->getFileName());
    }

    /**
     * AiConnector ships php-agents under its public namespace and its Composer loader prepends itself, so under
     * that namespace its copy served /mcp instead of this one. The bundled copy lives in a namespace of its own,
     * and nothing in the plugin names the public one.
     */
    public function testBundledCoreAndThePluginNeverNameThePublicNamespace(): void
    {
        $root = dirname(self::VENDOR_DIR);
        $files = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            static fn (SplFileInfo $file): bool => !in_array($file->getFilename(), ['.git', '.worktrees', 'node_modules'], true),
        ));
        $checked = 0;
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php' || $file->getPathname() === __FILE__) {
                continue;
            }
            $checked++;
            $path = substr($file->getPathname(), strlen($root) + 1);
            self::assertStringNotContainsString('CarmeloSantana\\PHPAgents', file_get_contents($file->getPathname()), $path);
            if (str_starts_with($path, 'vendor-mcp-server/src/')) {
                self::assertStringContainsString("\nnamespace McpServerVendor\\PHPAgents\\Mcp\\Server;\n", file_get_contents($file->getPathname()), $path);
            }
        }
        self::assertGreaterThan(30, $checked);
    }

    public function testAnotherPluginsCopyUnderThePublicNamespaceDoesNotReplaceTheBundledCore(): void
    {
        // Another plugin's loader, registered first, answers for the public class names.
        $decoy = static function (string $class): void {
            if ($class === 'CarmeloSantana\\PHPAgents\\Mcp\\Server\\Server') {
                eval('namespace CarmeloSantana\\PHPAgents\\Mcp\\Server; final class Server { public const DECOY = true; }');
            }
        };
        spl_autoload_register($decoy, true, true);
        try {
            require_once self::VENDOR_DIR . '/autoload.php';
            self::assertTrue(class_exists('CarmeloSantana\\PHPAgents\\Mcp\\Server\\Server'));

            $controller = (new ReflectionClass(Kanboard\Plugin\McpServer\Controller\McpController::class))->getFileName();
            preg_match('/^use (\S+\\\\Server);$/m', file_get_contents($controller), $match);
            self::assertSame('McpServerVendor\\PHPAgents\\Mcp\\Server\\Server', $match[1] ?? null);
            self::assertSame(
                realpath(self::VENDOR_DIR . '/src/Server.php'),
                (new ReflectionClass($match[1]))->getFileName(),
            );
        } finally {
            spl_autoload_unregister($decoy);
        }
    }
}
