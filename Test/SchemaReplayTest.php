<?php

require_once 'tests/units/Base.php';

use KanboardTests\units\Base;
use const Kanboard\Plugin\McpServer\Schema\VERSION;

final class SchemaReplayTest extends Base
{
    public function testRerunningEveryVersionOnAMigratedSchemaIsANoOp(): void
    {
        require_once __DIR__.'/../Schema/'.ucfirst(DB_DRIVER).'.php';
        $db = $this->container['db'];
        $pdo = $db->getConnection();
        $migrate = static function () use ($pdo): void {
            for ($version = 1; $version <= VERSION; $version++) {
                ('Kanboard\Plugin\McpServer\Schema\version_'.$version)($pdo);
            }
        };
        $migrate();
        $this->container['configModel']->save(['mcpserver_audit_last_pruned_at' => '123']);

        // A second first request can start at version zero before the first one commits.
        $migrate();

        $this->assertSame('123', $db->table('settings')->eq('option', 'mcpserver_audit_last_pruned_at')->findOneColumn('value'));
    }

    public function testMachineKeysSurviveAReplayAndFollowTheirOwnerAndAgents(): void
    {
        require_once __DIR__.'/../Schema/'.ucfirst(DB_DRIVER).'.php';
        $db = $this->container['db'];
        $migrate = static function () use ($db): void {
            for ($version = 1; $version <= VERSION; $version++) {
                ('Kanboard\Plugin\McpServer\Schema\version_'.$version)($db->getConnection());
            }
        };
        $migrate();
        $owner = (int) $this->container['userModel']->create(['username' => 'owner', 'password' => 'fixture-pass']);
        $agent = (int) $this->container['userModel']->create(['username' => 'agent', 'password' => 'fixture-pass']);
        $this->assertTrue($db->table('mcpserver_machine_keys')->insert([
            'owner_user_id' => $owner, 'name' => 'Laptop', 'scope' => 'write', 'created_at' => 1, 'expires_at' => 2,
        ]));
        $this->assertTrue($db->table('mcpserver_machine_key_agents')->insert(['key_id' => 1, 'agent_user_id' => $agent]));
        $this->assertTrue($db->table('mcpserver_audit')->insert(['outcome' => 'ok', 'ms' => 1, 'created_at' => 1, 'machine_key_id' => 1]));
        // What McpServer 0.8.0 writes after a rollback.
        $this->assertTrue($db->table('mcpserver_audit')->insert(['outcome' => 'ok', 'ms' => 1, 'created_at' => 1]));

        $migrate();

        $this->assertSame('Laptop', $db->table('mcpserver_machine_keys')->eq('id', 1)->findOneColumn('name'));
        $this->assertSame(2, $db->table('mcpserver_audit')->count());

        $this->container['userModel']->remove($agent);
        $this->assertSame(0, $db->table('mcpserver_machine_key_agents')->count());
        $this->container['userModel']->remove($owner);
        $this->assertSame(0, $db->table('mcpserver_machine_keys')->count());
    }
}
