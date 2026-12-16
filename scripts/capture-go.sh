#!/usr/bin/env bash
# Capture the Go kanboard-mcp tool surface for parity checks.
# Run with Node 22.18+ and redirect stdout to Tools/go-tools.json.
#   GO_SRC   Go server source (default ~/MCP/kanboard-mcp; read-only, never modified)
#   GO_BIN   go binary (default ~/.local/go/bin/go, else go on PATH)
#
# The server is built into a temp dir and asked for tools/list over stdio, pointed at a dummy
# local URL. Listing needs no tokens and no network. Nothing real is read or contacted.
#
set -euo pipefail

GO_SRC=${GO_SRC:-$HOME/MCP/kanboard-mcp}
GO_BIN=${GO_BIN:-$HOME/.local/go/bin/go}
[ -x "$GO_BIN" ] || GO_BIN=$(command -v go)

tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT

# 1. Build (output into the temp dir; module cache and source stay untouched).
(cd "$GO_SRC" && "$GO_BIN" build -o "$tmp/kb" .) >&2

# 2. tools/list over stdio.
printf '%s\n' \
  '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2024-11-05","capabilities":{},"clientInfo":{"name":"capture-go","version":"1"}}}' \
  '{"jsonrpc":"2.0","method":"notifications/initialized"}' \
  '{"jsonrpc":"2.0","id":2,"method":"tools/list"}' |
  env -i PATH="$PATH" HOME="$tmp" KANBOARD_API_ENDPOINT=http://127.0.0.1:9/jsonrpc.php \
    KANBOARD_API_KEY=dummy KANBOARD_CHAT_URL=http://127.0.0.1:9 timeout 30 "$tmp/kb" 2>/dev/null |
  jq -c 'select(.id==2).result.tools' >"$tmp/tools.json"

grep -vE '^\s*(#|$)' "$GO_SRC/bin/kanboard-admin-tools.txt" | awk '{print $1}' >"$tmp/admin.txt"
node "$(dirname "$0")/go-catalog.ts" "$tmp/admin.txt" <"$tmp/tools.json"
