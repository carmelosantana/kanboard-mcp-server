<?php

declare(strict_types=1);

namespace McpServerTests;

use PHPUnit\Framework\TestCase;

final class ManifestTest extends TestCase
{
    private const ROOT = __DIR__.'/..';

    public function testHomepageNamesTheOwnRepository(): void
    {
        self::assertSame('https://github.com/carmelosantana/kanboard-mcp-server', $this->manifest()['homepage']);
    }

    public function testVersionMatchesTheRelease(): void
    {
        self::assertSame('0.4.4-rc.4', $this->manifest()['version']);
        self::assertSame('0.4.4-rc.4', \Kanboard\Plugin\McpServer\Plugin::VERSION);
    }

    public function testTestWorkflowCallsTheSharedPluginCi(): void
    {
        $path = self::ROOT.'/.github/workflows/test.yml';
        self::assertFileExists($path);
        self::assertStringContainsString(
            'carmelosantana/kanboard-plugin-ci/.github/workflows/plugin-test.yml@',
            (string) file_get_contents($path)
        );
    }

    public function testReleaseWorkflowExists(): void
    {
        self::assertFileExists(self::ROOT.'/.github/workflows/release.yml');
    }

    private function manifest(): array
    {
        return json_decode((string) file_get_contents(self::ROOT.'/plugin.json'), true, 512, JSON_THROW_ON_ERROR);
    }
}
