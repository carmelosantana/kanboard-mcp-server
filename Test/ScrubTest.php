<?php

declare(strict_types=1);

namespace McpServerTests;

use Kanboard\Plugin\McpServer\Mcp\Scrub;
use PHPUnit\Framework\TestCase;

final class ScrubTest extends TestCase
{
    private const CREDENTIALS = [
        'api_access_token' => 'fake-api-token',
        'password' => 'fake-password-hash',
        'twofactor_secret' => 'fake-twofactor-secret',
    ];

    public function testLeavesUnrelatedTokenFields(): void
    {
        $task = ['id' => 1, 'title' => 'a task', 'token' => 'keep-me'];
        self::assertSame($task, Scrub::secrets($task));
    }

    public function testLeavesTaskTitleMatchingACredentialKey(): void
    {
        $task = ['id' => 1, 'title' => 'password'];
        self::assertSame($task, Scrub::secrets($task));
    }

    public function testStripsCredentialFieldsFromUnrelatedRows(): void
    {
        $row = ['id' => 1];
        self::assertSame($row, Scrub::secrets($row + self::CREDENTIALS));
    }

    public function testStripsNestedUserAndProjectCredentials(): void
    {
        $user = ['id' => 10, 'username' => 'agent'];
        $project = ['id' => 94, 'name' => 'Alpha', 'is_public' => 1];
        $userWithSecrets = $user + ['token' => 'fake-user-token'] + self::CREDENTIALS;
        $projectWithSecrets = $project + ['token' => 'fake-project-token'] + self::CREDENTIALS;

        $payload = [
            'dashboard' => [
                'projects' => [$projectWithSecrets],
                'tasks' => [],
                'owner' => $userWithSecrets,
            ],
            'members' => [$userWithSecrets],
            'project' => $projectWithSecrets,
        ];

        self::assertSame([
            'dashboard' => ['projects' => [$project], 'tasks' => [], 'owner' => $user],
            'members' => [$user],
            'project' => $project,
        ], Scrub::secrets($payload));
    }

    public function testProjectTokenOptIn(): void
    {
        $project = ['is_public' => 1, 'token' => 'fake-project-token'];
        $user = ['username' => 'agent'];
        $payload = [$project + self::CREDENTIALS, $user + ['token' => 'fake-user-token'] + self::CREDENTIALS];

        self::assertSame([$project, $user], Scrub::secrets($payload, true, false));
    }

    public function testUserTokenOptIn(): void
    {
        $user = ['username' => 'agent', 'token' => 'fake-user-token'];
        $project = ['is_public' => 1];
        $payload = [$user + self::CREDENTIALS, $project + ['token' => 'fake-project-token'] + self::CREDENTIALS];

        self::assertSame([$user, $project], Scrub::secrets($payload, false, true));
    }
}
