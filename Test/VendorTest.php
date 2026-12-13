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

    public function testSyncRenamesClassNamesInsideStringsAndRefusesOtherPhpAgentsClasses(): void
    {
        $work = sys_get_temp_dir() . '/mcp-sync-' . bin2hex(random_bytes(6));
        $run = static function (string $cwd, string $command): int {
            exec('cd ' . escapeshellarg($cwd) . ' && ' . $command . ' >/dev/null 2>&1', $output, $status);
            return $status;
        };
        if ($run(sys_get_temp_dir(), 'git --version && bash --version') !== 0) {
            self::markTestSkipped('The sync script needs git and bash.');
        }
        $git = 'git -c user.name=t -c user.email=t@example.invalid -c commit.gpgsign=false';
        try {
            mkdir("$work/source/src/Mcp/Server", 0700, true);
            mkdir("$work/plugin/scripts", 0700, true);
            copy(self::VENDOR_DIR . '/../scripts/sync-mcp-server.sh', "$work/plugin/scripts/sync-mcp-server.sh");
            file_put_contents("$work/source/src/Mcp/Server/Map.php", "<?php\nnamespace CarmeloSantana\\PHPAgents\\Mcp\\Server;\n"
                . "const MAP = ['CarmeloSantana\\\\PHPAgents\\\\Mcp\\\\Server\\\\Tool', \\CarmeloSantana\\PHPAgents\\Mcp\\Server\\Tool::class];\n");
            self::assertSame(0, $run("$work/source", "git init -q && git add . && $git commit -q -m one"));
            self::assertSame(0, $run($work, 'bash plugin/scripts/sync-mcp-server.sh source'));
            $synced = file_get_contents("$work/plugin/vendor-mcp-server/src/Map.php");
            self::assertStringNotContainsString('CarmeloSantana', $synced);
            self::assertStringContainsString("'McpServerVendor\\\\PHPAgents\\\\Mcp\\\\Server\\\\Tool'", $synced);
            self::assertStringContainsString('\\McpServerVendor\\PHPAgents\\Mcp\\Server\\Tool::class', $synced);

            // A class from elsewhere in php-agents would still load from another plugin's copy.
            file_put_contents("$work/source/src/Mcp/Server/Leak.php", "<?php\nnamespace CarmeloSantana\\PHPAgents\\Mcp\\Server;\n"
                . "const LEAK = 'CarmeloSantana\\\\PHPAgents\\\\Tool\\\\Thing';\n");
            self::assertSame(0, $run("$work/source", "git add . && $git commit -q -m two"));
            self::assertNotSame(0, $run($work, 'bash plugin/scripts/sync-mcp-server.sh source'));
            self::assertFileDoesNotExist("$work/plugin/vendor-mcp-server/src/Leak.php");
        } finally {
            exec('rm -rf -- ' . escapeshellarg($work));
        }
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
