#!/usr/bin/env bash
# One key per machine, end to end: the real kb-key, the Machines page in a browser and /mcp on a throwaway Kanboard.
# Usage: PLAYWRIGHT=<node_modules/playwright> bash Test/e2e/machines.sh /path/to/Agents-0.13-or-later
# Optional: HARBOR=<Harbor checkout>, SHOTS=<folder>, KB_IMAGE, MCP_TEST_PORT, DOCKER_SUBNET.
set -euo pipefail
cd "$(dirname "$0")/../.."
agents=$(cd "${1:?Pass an Agents checkout}" && pwd)
export MCP_TEST_PORT=${MCP_TEST_PORT:-18227}
export MCP_TEST_CONTAINER=kb-mcp-machines-$$
name=$MCP_TEST_CONTAINER
MCP_TEST_WORK=$(mktemp -d)
export MCP_TEST_WORK
cleanup() {
    docker rm -fv "$name" >/dev/null 2>&1 || true
    docker network rm "$name" >/dev/null 2>&1 || true
    rm -rf "$MCP_TEST_WORK"
}
trap cleanup EXIT
cat >"$MCP_TEST_WORK/entry.sh" <<'SH'
chown -R nginx:nginx /var/www/app/data
mkdir -p /etc/nginx/ssl
openssl req -x509 -nodes -newkey rsa:2048 -keyout /etc/nginx/ssl/kanboard.key -out /etc/nginx/ssl/kanboard.crt -subj /CN=test 2>/dev/null
exec /usr/bin/s6-svscan /etc/services.d
SH
chmod -R a+rX "$MCP_TEST_WORK"
harbor=()
if [[ -n "${HARBOR:-}" ]]; then harbor=(-v "$(cd "$HARBOR" && pwd):/var/www/app/plugins/Harbor:ro"); fi

docker network create ${DOCKER_SUBNET:+--subnet "$DOCKER_SUBNET"} "$name" >/dev/null
docker run --pull=never -d --name "$name" --network "$name" -p "127.0.0.1:$MCP_TEST_PORT:80" \
    --tmpfs /var/www/app/data:mode=0777 --tmpfs /var/www/app/plugins:mode=0777 -e LOG_DRIVER=stderr \
    -v "$PWD:/var/www/app/plugins/McpServer:ro" -v "$agents:/var/www/app/plugins/Agents:ro" "${harbor[@]}" \
    -v "$MCP_TEST_WORK/entry.sh:/tmp/entry.sh:ro" \
    --entrypoint /bin/sh "${KB_IMAGE:-kanboard/kanboard:latest}" /tmp/entry.sh >/dev/null
for i in {1..45}; do
    if curl -fs "http://127.0.0.1:$MCP_TEST_PORT/mcp/health"; then echo; break; fi
    if [[ $i == 45 ]]; then docker logs "$name" | tail -20 >&2; exit 1; fi
    sleep 1
done
node Test/e2e/machines.mjs
