<?php

declare(strict_types=1);

namespace McpServerTests;

use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Plugin\AgentChat\Plugin as AgentChat;
use Kanboard\Plugin\McpServer\Tools\Chat;
use Kanboard\Plugin\McpServer\Tools\GoProfile;

require_once __DIR__ . '/ControllerTest.php';

final class GoProfileTest extends McpRequestTestCase
{
    public function testVocabularyFollowsInstalledPluginsAndRole(): void
    {
        if (class_exists(AgentChat::class)) {
            (new SchemaHandler($this->container))->loadSchema('AgentChat');
        }
        $expected = array_keys(GoProfile::catalog());
        self::assertCount(182, $expected);
        if (!Chat::available($this->container)) {
            $expected = array_diff($expected, ['send_message', 'read_inbox', 'read_room', 'claim_project', 'reserve_paths', 'release_paths', 'list_leases']);
        }
        self::assertEqualsCanonicalizing($expected, $this->names('/mcp/go-admin', $this->adminHeader));
        self::assertSame(403, $this->request('/mcp/go-admin', $this->memberHeader)[0]);
        $member = $this->names('/mcp/go', $this->memberHeader);
        self::assertContains('get_me', $member);
        self::assertContains('get_projects', $member);
        self::assertContains('create_test_task', $member);
        foreach (['get_users', 'remove_user', 'remove_group', 'get_all_projects', 'create_ldap_user', 'remove_all_task_files'] as $name) {
            self::assertNotContains($name, $member);
        }
    }

    public function testReadScopeAndDeleteConfirmationSurviveTranslation(): void
    {
        $read = $this->mcpTokenAuthorization('route-admin', 'read');
        $names = $this->names('/mcp/go-admin', $read);
        self::assertContains('get_timezone', $names);
        self::assertContains('get_users', $names);
        foreach (['update_user', 'remove_user', 'delete_task', 'create_test_task', 'remove_all_project_files'] as $name) {
            self::assertNotContains($name, $names);
        }
        $uid = (int) $this->container['userModel']->getByUsername('route-member')['id'];
        foreach ([[], ['confirm_id' => $uid + 1]] as $extra) {
            [, , $body] = $this->request('/mcp/go-admin', $this->adminHeader, 'tools/call', [
                'name' => 'remove_user', 'arguments' => ['user_id' => $uid] + $extra,
            ]);
            $reply = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
            self::assertTrue(isset($reply['error']) || ($reply['result']['isError'] ?? false));
            self::assertNotEmpty($this->container['userModel']->getById($uid));
        }
    }

    private function names(string $path, string $header): array
    {
        [$status, , $body] = $this->request($path, $header);
        self::assertSame(200, $status);
        return array_column(json_decode($body, true, flags: JSON_THROW_ON_ERROR)['result']['tools'], 'name');
    }
}
