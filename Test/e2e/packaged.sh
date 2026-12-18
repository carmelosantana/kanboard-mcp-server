#!/usr/bin/env bash
# Usage: KB_IMAGE=<local Kanboard Alpine image> bash Test/e2e/packaged.sh /path/to/McpServer-X.Y.Z.zip /path/to/Packet-X.Y.Z.zip
# SQLite and its WAL stay inside the Docker VM, including on macOS.
set -euo pipefail
cd "$(dirname "$0")/../.."
plugins=${PLUGINS:-$(dirname "$PWD")}
export MCP_TEST_PORT=${MCP_TEST_PORT:-8197}
work=$(mktemp -d)
container=''
db=''
cleanup() {
    if [[ -n "$container" ]]; then docker rm -fv "$container" >/dev/null; fi
    if [[ -n "$db" ]]; then docker rm -fv "$db" >/dev/null; fi
    rm -rf "$work"
}
trap cleanup EXIT
unzip -q "${1:?Pass the absolute ZIP path}" -d "$work"
test -f "$work/McpServer/Tools/go-tools.json"
unzip -q "${2:?Pass the absolute Packet ZIP path}" -d "$work"
test -f "$work/Packet/mcp-tools.json"
mounts=(-v "$work/McpServer:/var/www/app/plugins/McpServer:ro" -v "$work/Packet:/var/www/app/plugins/Packet:ro")
for name in AgentChat Agents Broadside TimeReport; do
    test -f "$plugins/$name/Plugin.php"
    mounts+=(-v "$plugins/$name:/var/www/app/plugins/$name:ro")
done
network=(--network bridge -p "127.0.0.1:$MCP_TEST_PORT:80")
if [[ -n "${MARIA_IMAGE:-}" ]]; then
    # Share loopback with PHP so the fixture database never listens on the bridge.
    db=$(docker run --pull=never -d "${network[@]}" --tmpfs /var/lib/mysql \
        -e MARIADB_RANDOM_ROOT_PASSWORD=1 -e MARIADB_DATABASE=kanboard \
        -e MARIADB_USER=fixture -e MARIADB_PASSWORD=throwaway \
        "$MARIA_IMAGE" --bind-address=127.0.0.1)
    for i in {1..60}; do
        if docker exec "$db" healthcheck.sh --connect --innodb_initialized >/dev/null 2>&1; then break; fi
        if [[ $i == 60 ]]; then echo 'MariaDB startup failed' >&2; exit 1; fi
        sleep 1
    done
    network=(--network "container:$db" -e DATABASE_URL=mysql://fixture:throwaway@127.0.0.1/kanboard)
fi
container=$(docker run --pull=never -d "${network[@]}" \
    --tmpfs /var/www/app/data:mode=0777 --tmpfs /var/www/app/plugins:mode=0777 \
    -e PARITY_THROWAWAY=1 "${mounts[@]}" --entrypoint /bin/bash \
    -v "$plugins/testing/entrypoint-dev.sh:/tmp/test-entry.sh:ro" "${KB_IMAGE:?Set KB_IMAGE to a local Kanboard image}" \
    -ec 'sed -i -e "s/^pm = .*/pm = static/" -e "s/^pm.max_children = .*/pm.max_children = 4/" /etc/php*/php-fpm.conf
         exec /bin/bash /tmp/test-entry.sh')
for i in {1..45}; do
    if curl -fs "http://127.0.0.1:$MCP_TEST_PORT/mcp/health" | grep -q '"status":"ok"'; then break; fi
    if [[ "$i" == 45 ]]; then
        echo 'No MCP health response. Check ZIP contents, permissions and plugin requirements.' >&2
        exit 1
    fi
    sleep 1
done
curl -fsS "http://127.0.0.1:$MCP_TEST_PORT/mcp/health"
echo
docker exec "$container" sh -c 'ps | grep "[p]hp-fpm: pool"'
umask 077
docker exec -u nginx "$container" php /var/www/app/plugins/McpServer/scripts/parity-seed.php >"$work/users.json"
docker exec -e MCP_TEST_PORT="$MCP_TEST_PORT" -u nginx "$container" php -r '
    require "/var/www/app/app/common.php";
    $db=$container["db"]->getConnection();
    $container["configModel"]->save(["application_url"=>"http://127.0.0.1:".getenv("MCP_TEST_PORT")."/"]);
    $container["db"]->table("users")->eq("id", 1)->update(["theme"=>"auto"]);
    echo json_encode($db->query("SELECT * FROM plugin_schema_versions")->fetchAll(PDO::FETCH_KEY_PAIR)), PHP_EOL;'
MCP_TEST_ROOT="$work/McpServer" node Test/e2e/setup.mjs
node Test/e2e/workflow.mjs "$work/users.json"
if [[ -n "$db" ]]; then
    docker exec "$db" mariadb-check --user=fixture --password=throwaway kanboard --silent
    docker exec "$db" mariadb --user=fixture --password=throwaway kanboard -N -e \
        'SELECT COUNT(*) FROM mcpserver_auth_reservations' | grep -qx 0
    echo 'PASS MariaDB integrity and no outstanding authentication reservations'
    exit 0
fi
docker exec -u nginx "$container" php -r '$db=new PDO("sqlite:/var/www/app/data/db.sqlite");
    $ok=$db->query("PRAGMA integrity_check")->fetchColumn();
    echo "integrity=", $ok, " journal=", $db->query("PRAGMA journal_mode")->fetchColumn(), PHP_EOL;
    exit($ok === "ok" ? 0 : 1);'
