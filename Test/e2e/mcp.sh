#!/usr/bin/env bash
# The provider contract over real MCP: this checkout, the fixture provider and Packet on a throwaway Kanboard.
# Usage: bash Test/e2e/mcp.sh /path/to/Packet-1.2-or-later   (KB_IMAGE, MCP_TEST_PORT and DOCKER_SUBNET are optional)
set -euo pipefail
cd "$(dirname "$0")/../.."
packet=$(cd "${1:?Pass a Packet checkout}" && pwd)
export MCP_TEST_PORT=${MCP_TEST_PORT:-18217}
name=kb-mcp-contract-$$
work=$(mktemp -d)
cleanup() {
    docker rm -fv "$name" >/dev/null 2>&1 || true
    docker network rm "$name" >/dev/null 2>&1 || true
    rm -rf "$work"
}
trap cleanup EXIT

# The same provider with one broken rule: a read token may not reach a procedure.
mkdir "$work/McpLiveRefused"
sed 's/McpLive/McpLiveRefused/g' Test/fixtures/live-provider/Plugin.php >"$work/McpLiveRefused/Plugin.php"
sed -e 's/mcplive_/mcprefused_/g' -e '0,/"handler": "echo"/s//"procedure": "getMe"/' \
    Test/fixtures/live-provider/mcp-tools.json >"$work/McpLiveRefused/mcp-tools.json"
cat >"$work/entry.sh" <<'SH'
chown -R nginx:nginx /var/www/app/data
mkdir -p /etc/nginx/ssl
openssl req -x509 -nodes -newkey rsa:2048 -keyout /etc/nginx/ssl/kanboard.key -out /etc/nginx/ssl/kanboard.crt -subj /CN=test 2>/dev/null
exec /usr/bin/s6-svscan /etc/services.d
SH
chmod -R a+rX "$work"

docker network create ${DOCKER_SUBNET:+--subnet "$DOCKER_SUBNET"} "$name" >/dev/null
docker run --pull=never -d --name "$name" --network "$name" -p "127.0.0.1:$MCP_TEST_PORT:80" \
    --tmpfs /var/www/app/data:mode=0777 --tmpfs /var/www/app/plugins:mode=0777 -e LOG_DRIVER=stderr \
    -v "$PWD:/var/www/app/plugins/McpServer:ro" -v "$packet:/var/www/app/plugins/Packet:ro" \
    -v "$PWD/Test/fixtures/live-provider:/var/www/app/plugins/McpLive:ro" \
    -v "$work/McpLiveRefused:/var/www/app/plugins/McpLiveRefused:ro" -v "$work/entry.sh:/tmp/entry.sh:ro" \
    --entrypoint /bin/sh "${KB_IMAGE:-kanboard/kanboard:latest}" /tmp/entry.sh >/dev/null
for i in {1..45}; do
    if curl -fs "http://127.0.0.1:$MCP_TEST_PORT/mcp/health"; then echo; break; fi
    if [[ $i == 45 ]]; then docker logs "$name" | tail -20 >&2; exit 1; fi
    sleep 1
done

umask 077
docker exec -i -u nginx "$name" php >"$work/tokens.json" <<'PHP'
<?php
require '/var/www/app/app/common.php';
$tokens = new Kanboard\Plugin\McpServer\Auth\TokenStore($container['db']);
$member = $container['userModel']->create(['username' => 'member', 'password' => bin2hex(random_bytes(8)), 'timezone' => 'Asia/Tokyo']);
$outsider = $container['userModel']->create(['username' => 'outsider', 'password' => bin2hex(random_bytes(8))]);
$project = $container['projectModel']->create(['name' => 'Live'], 1, true);
$container['projectUserRoleModel']->addUser($project, $member, 'project-member');
$issue = static fn (string $username, int $id, string $scope): string => $username . ':' . $tokens->issue($id, 'live', $scope, null)['token'];
echo json_encode(['project' => $project, 'admin' => $issue('admin', 1, 'write'), 'member' => $issue('member', $member, 'write'),
    'reader' => $issue('member', $member, 'read'), 'outsider' => $issue('outsider', $outsider, 'write')]);
PHP
node Test/e2e/mcp.mjs "$work/tokens.json"

docker logs "$name" >"$work/log" 2>&1
grep -q 'refused provider McpLiveRefused: readTokens needs' "$work/log"
grep -q 'McpLive mcplive_reports fail failed with RuntimeException' "$work/log"
grep -q 'after-response work failed with RuntimeException' "$work/log"
if grep -q 'private detail' "$work/log"; then echo 'A handler message reached the log' >&2; exit 1; fi
echo 'PASS refusal, handler crash and after-response failure are logged without their messages'
