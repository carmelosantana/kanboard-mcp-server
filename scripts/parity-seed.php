<?php

// Seeds the parity fixture into a throwaway Kanboard. Run inside the container by parity.sh:
//   php plugins/McpServer/scripts/parity-seed.php > tokens.json
// Prints {"users": {"<role>": {"username", "token", "goToken"}}} on stdout. Never run it on a real board.

declare(strict_types=1);

if (PHP_SAPI !== 'cli' || getenv('PARITY_THROWAWAY') !== '1') {
    fwrite(STDERR, "parity-seed.php only runs inside the throwaway parity stack.\n");
    exit(2);
}

require '/var/www/app/app/common.php';

use Kanboard\Core\Security\Role;
use Kanboard\Core\Security\Token;
use Kanboard\Plugin\Agents\Model\AgentProvisioner;

$c = $container;
$ok = static function (mixed $value, string $what): mixed {
    if ($value === false || $value === null || $value === 0) {
        fwrite(STDERR, "seed failed: $what\n");
        exit(1);
    }
    return $value;
};

$c['configModel']->save(['application_timezone' => 'UTC']);

// Users: the default admin, a human owner, and two roster agents with personal tokens.
$adminId = 1;
$adminToken = Token::getToken();
$c['db']->table('users')->eq('id', $adminId)->update(['api_access_token' => $adminToken, 'name' => 'Parity Admin', 'email' => 'admin@parity.test']);
$ownerId = $ok($c['userModel']->create(['username' => 'parity', 'password' => bin2hex(random_bytes(12)), 'name' => 'Parity Owner', 'email' => 'owner@parity.test', 'role' => Role::APP_MANAGER]), 'owner');
$agentA = (new AgentProvisioner($c))->create($ownerId, 'claude');
$agentB = (new AgentProvisioner($c))->create($ownerId, 'codex');
$a = $agentA['agent_user_id'];
$b = $agentB['agent_user_id'];

$groupId = $ok($c['groupModel']->create('Parity Crew', 'crew-ext'), 'group');
$ok($c['groupMemberModel']->addUser($groupId, $b), 'group member');
$group2 = $ok($c['groupModel']->create('Parity Spare'), 'group 2');

// Projects: Alpha (agent A manages it) and Beta (agent A is a member).
$alpha = $ok($c['projectModel']->create(['name' => 'Parity Alpha', 'identifier' => 'PALPHA', 'description' => 'Alpha board', 'email' => 'alpha@parity.test'], $adminId, true), 'alpha');
$beta = $ok($c['projectModel']->create(['name' => 'Parity Beta', 'identifier' => 'PBETA'], $adminId, true), 'beta');
$c['projectUserRoleModel']->addUser($alpha, $a, Role::PROJECT_MANAGER);
$c['projectUserRoleModel']->addUser($alpha, $b, Role::PROJECT_MEMBER);
$c['projectUserRoleModel']->addUser($alpha, $ownerId, Role::PROJECT_MEMBER);
$c['projectUserRoleModel']->addUser($beta, $a, Role::PROJECT_MANAGER);
$c['projectGroupRoleModel']->addGroup($alpha, $group2, Role::PROJECT_VIEWER);

$columns = array_column($c['columnModel']->getAll($alpha), 'id', 'title');
$betaColumns = array_column($c['columnModel']->getAll($beta), 'id', 'title');
$lane = $ok($c['swimlaneModel']->create($alpha, 'Lane Two', 'Second lane'), 'swimlane');
$category = $ok($c['categoryModel']->create(['project_id' => $alpha, 'name' => 'Bug', 'color_id' => 'red']), 'category');
$category2 = $ok($c['categoryModel']->create(['project_id' => $alpha, 'name' => 'Chore']), 'category 2');
$tag = $ok($c['tagModel']->create($alpha, 'urgent', 'red'), 'tag');
$ok($c['tagModel']->create(0, 'global'), 'global tag');
$ok($c['tagModel']->create($alpha, 'later'), 'tag 2');

$yesterday = strtotime('-1 day 12:00');
$t1 = $ok($c['taskCreationModel']->create([
    'project_id' => $alpha, 'title' => 'Alpha one', 'description' => 'First task', 'owner_id' => $a,
    'column_id' => $columns['Ready'], 'category_id' => $category, 'reference' => 'REF-1',
    'date_due' => $yesterday, 'color_id' => 'blue', 'tags' => ['urgent'], 'priority' => 2,
]), 'task 1');
$t2 = $ok($c['taskCreationModel']->create(['project_id' => $alpha, 'title' => 'Alpha two', 'column_id' => $columns['Work in progress'], 'swimlane_id' => $lane]), 'task 2');
$t3 = $ok($c['taskCreationModel']->create(['project_id' => $alpha, 'title' => 'Alpha closed', 'owner_id' => $b]), 'task 3');
$c['taskStatusModel']->close($t3);
$t4 = $ok($c['taskCreationModel']->create(['project_id' => $beta, 'title' => 'Beta one', 'owner_id' => $a, 'date_due' => $yesterday, 'column_id' => $betaColumns['Backlog']]), 'task 4');
$ok($c['taskCreationModel']->create(['project_id' => $alpha, 'title' => 'Alpha spare']), 'task 5');

$s1 = $ok($c['subtaskModel']->create(['task_id' => $t1, 'title' => 'Write the test', 'user_id' => $a, 'time_estimated' => 2]), 'subtask 1');
$ok($c['subtaskModel']->create(['task_id' => $t1, 'title' => 'Make it pass']), 'subtask 2');
$ok($c['subtaskModel']->create(['task_id' => $t2, 'title' => 'Spare step']), 'subtask 3');

$relates = $c['linkModel']->getByLabel('relates to')['id'];
$ok($c['taskLinkModel']->create($t1, $t2, $relates), 'task link');
$ok($c['taskExternalLinkModel']->create([
    'task_id' => $t1, 'url' => 'https://example.com/spec', 'title' => 'Spec', 'link_type' => 'weblink',
    'dependency' => 'related', 'creator_id' => $a,
]), 'external link');

$_SESSION = [];
$ok($c['commentModel']->create(['task_id' => $t1, 'user_id' => $a, 'comment' => "First comment\nsecond line"]), 'comment 1');
$ok($c['commentModel']->create(['task_id' => $t1, 'user_id' => $adminId, 'comment' => 'Admin reply']), 'comment 2');
$ok($c['commentModel']->create(['task_id' => $t2, 'user_id' => $a, 'comment' => 'On task two']), 'comment 3');

$c['taskMetadataModel']->save($t1, ['stage' => 'build', 'owner' => 'agent']);
$c['projectMetadataModel']->save($alpha, ['board' => 'alpha', 'tier' => 'gold']);

$ok($c['projectFileModel']->uploadContent($alpha, 'readme.txt', base64_encode("Parity readme\n")), 'project file');
$ok($c['taskFileModel']->uploadContent($t1, 'note.txt', base64_encode("Task note\n")), 'task file');

$ok($c['actionModel']->create([
    'project_id' => $alpha, 'event_name' => 'task.move.column', 'action_name' => '\Kanboard\Action\TaskAssignCurrentUser',
    'params' => ['column_id' => $columns['Work in progress']],
]), 'action');

// Added last so earlier ids stay put: an empty swimlane, a milestone link (task 2 targets task 1), a Broadside artifact with a comment by agent A.
$ok($c['swimlaneModel']->create($alpha, 'Lane Spare'), 'empty swimlane');
$ok($c['taskLinkModel']->create($t2, $t1, $c['linkModel']->getByLabel('targets milestone')['id']), 'milestone link');
$c['userSession']->initialize($c['userModel']->getById($a));
$broadside = new Kanboard\Plugin\Broadside\Api\BroadsideProcedure($c);
$artifact = $broadside->artifactPublish($alpha, 'Parity notes', "# Notes\n\nSeeded.", 'markdown');
$ok($broadside->artifactCommentCreate($artifact['artifact_id'] ?? $artifact['id'] ?? 0, 'Seeded comment'), 'artifact comment');
$_SESSION = [];

$store = new \Kanboard\Plugin\McpServer\Auth\TokenStore($c['db']);
$mcp = static fn (int $id): string => $store->issue($id, 'Fixture', 'write', time() + 3600)['token'];
echo json_encode(['users' => [
    'admin' => ['username' => 'admin', 'token' => $mcp($adminId), 'goToken' => $adminToken],
    'agent' => ['username' => $agentA['username'], 'token' => $mcp($a), 'goToken' => $agentA['token']],
    'agent2' => ['username' => $agentB['username'], 'token' => $mcp($b), 'goToken' => $agentB['token']],
]], JSON_THROW_ON_ERROR), "\n";
