#!/usr/bin/env bash
# Parity check: the plugin's MCP tools against the Go kanboard-mcp server, on a throwaway Kanboard.
#
#   bash McpServer/scripts/parity.sh [tool ...]     # no args: every case in parity-cases.json
#
# Starts Kanboard v1.2.49 on 127.0.0.1:8195 with McpServer, Agents, Broadside and TimeReport (the XP and
# progress procedures) mounted read-only, seeds a fixture with personal tokens (kept in the git-ignored,
# mode-600 Test/.tokens, never printed), builds the Go server into a temp dir, and runs parity.php. Both
# sides act as the same user: the Go server in user_token mode with that user's personal token, the plugin
# over HTTP with the same token. The stack is torn down on exit.
#
#   GO_SRC    Go server source (default ~/MCP/kanboard-mcp; read-only)
#   GO_BIN    go binary (default ~/.local/go/bin/go)
#   PLUGINS   checkout holding Agents, Broadside and TimeReport (default: the main kanboard-plugins checkout)
#   PARITY_KEEP=1  leave the stack running (for debugging; tear down with the printed command)
set -euo pipefail

here=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
plugin=$(cd "$here/.." && pwd)
GO_SRC=${GO_SRC:-$HOME/MCP/kanboard-mcp}
GO_BIN=${GO_BIN:-$HOME/.local/go/bin/go}
[ -x "$GO_BIN" ] || GO_BIN=$(command -v go)
PLUGINS=${PLUGINS:-$(git -C "$plugin" worktree list --porcelain | awk '/^worktree /{print $2; exit}')}
PORT=8195
NAME=kb-parity-mcpserver
TOKENS="$plugin/Test/.tokens"

for dir in Agents Broadside TimeReport; do
    [ -f "$PLUGINS/$dir/Plugin.php" ] || { echo "missing $PLUGINS/$dir" >&2; exit 2; }
done
git -C "$plugin" check-ignore -q "$TOKENS" || { echo "$TOKENS is not git-ignored" >&2; exit 2; }

tmp=$(mktemp -d)
compose="$tmp/docker-compose.yml"
down() {
    if [ "${PARITY_KEEP:-0}" = 1 ]; then
        echo "stack kept: docker compose -f $compose down -v && rm -rf $tmp" >&2
        return
    fi
    docker compose -f "$compose" down -v --remove-orphans >/dev/null 2>&1 || true
    rm -rf "$tmp" "$TOKENS"
}
trap down EXIT

cat >"$compose" <<YAML
name: $NAME
services:
  kanboard:
    image: kanboard/kanboard:v1.2.49
    container_name: $NAME
    network_mode: bridge
    ports: ["127.0.0.1:$PORT:80"]
    entrypoint: ["/bin/bash", "/usr/local/bin/entrypoint-dev.sh"]
    environment: [PARITY_THROWAWAY=1]
    tmpfs: ["/var/www/app/plugins:mode=0777", "/var/www/app/data:mode=0777"]
    volumes:
      - $PLUGINS/testing/entrypoint-dev.sh:/usr/local/bin/entrypoint-dev.sh:ro
      - $plugin:/var/www/app/plugins/McpServer:ro
      - $PLUGINS/Agents:/var/www/app/plugins/Agents:ro
      - $PLUGINS/Broadside:/var/www/app/plugins/Broadside:ro
      - $PLUGINS/TimeReport:/var/www/app/plugins/TimeReport:ro
YAML

echo "building the Go server" >&2
(cd "$GO_SRC" && "$GO_BIN" build -o "$tmp/kanboard-mcp" .)

echo "starting Kanboard on 127.0.0.1:$PORT" >&2
docker compose -f "$compose" up -d >/dev/null
for _ in $(seq 60); do
    curl -fsS -o /dev/null "http://127.0.0.1:$PORT/login" 2>/dev/null && break
    sleep 1
done
curl -fsS -o /dev/null "http://127.0.0.1:$PORT/login"

echo "seeding the fixture" >&2
(
    umask 077
    docker exec -u nginx "$NAME" php /var/www/app/plugins/McpServer/scripts/parity-seed.php >"$TOKENS.new"
    chmod 600 "$TOKENS.new"
    mv "$TOKENS.new" "$TOKENS"
)
# Snapshot the seeded data dir. Every write case restores it first.
docker exec "$NAME" sh -c 'rm -rf /tmp/seed && cp -a /var/www/app/data /tmp/seed'

php "$here/parity.php" \
    --cases "$here/parity-cases.json" \
    --map "$plugin/Test/fixtures/old-to-new.json" \
    --go-tools "$plugin/docs/go-tools.json" \
    --tokens "$TOKENS" \
    --go "$tmp/kanboard-mcp" \
    --url "http://127.0.0.1:$PORT" \
    --container "$NAME" \
    --home "$tmp" \
    "$@"
