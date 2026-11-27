#!/usr/bin/env bash
# Capture the Go kanboard-mcp tool surface for parity checks.
# Prints a JSON array [{name, description, inputSchema, procedure, go_handler, admin}] on stdout.
#
#   GO_SRC   Go server source (default ~/MCP/kanboard-mcp; read-only, never modified)
#   GO_BIN   go binary (default ~/.local/go/bin/go, else go on PATH)
#
# The server is built into a temp dir and asked for tools/list over stdio, pointed at a dummy
# local URL. Listing needs no tokens and no network. Nothing real is read or contacted.
#
# procedure is the single literal JSON-RPC procedure the handler calls (callKanboardAPI,
# callPluginAPI, pluginResult, callKanboardAPIWithConfig); null when it calls none or several
# (chat tools go over HTTP; artifact picks its procedure from artifactMethods at run time).
# admin is true for tools in bin/kanboard-admin-tools.txt (the admin binary/lane allowlist).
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

# 3. tool -> handler function name.
{
  awk '
    match($0, /mcp\.NewTool\("[^"]+"/) { name = substr($0, RSTART + 13, RLENGTH - 14) }
    /s\.AddTool\(tool, / && match($0, /[A-Za-z]+Handler\)/) { print name "\t" substr($0, RSTART, RLENGTH - 1) }
  ' "$GO_SRC/main.go"
  # chat.go: "tool": cc.fooHandler pairs
  grep -o '"[a-z_]*": cc\.[A-Za-z]*Handler' "$GO_SRC/chat.go" |
    sed -E 's/^"([a-z_]+)": cc\.([A-Za-z]+)$/\1\t\2/'
  # artifact.go: s.AddTool(artifactTool(), kc.artifactHandler)
  grep -o 's\.AddTool(artifactTool(), kc\.[A-Za-z]*' "$GO_SRC/artifact.go" |
    sed -E 's/.*kc\.([A-Za-z]+)/artifact\t\1/'
} >"$tmp/handlers.tsv"

# 4. handler -> literal procedures, from every non-test .go file. A handler's procedures are the
# literals in its own body plus those in the exported helpers it calls (kc.GetTimezone(), ...).
for f in "$GO_SRC"/*.go; do
  case $f in *_test.go) continue ;; esac
  awk '
    /^func / {
      cur = ""
      if (match($0, /^func \([a-z]+ \*?[A-Za-z]+\) [A-Za-z]+\(/)) {
        cur = substr($0, RSTART, RLENGTH); sub(/^func \([^)]*\) /, "", cur); sub(/\($/, "", cur)
      }
    }
    cur != "" {
      line = $0
      while (match(line, /(callKanboardAPI|callPluginAPI|pluginResult|callKanboardAPIWithConfig)\([^,"]*(\(\))?, "[A-Za-z0-9_]+"/)) {
        s = substr(line, RSTART, RLENGTH); sub(/^[^"]*"/, "", s); sub(/"$/, "", s)
        print "P\t" cur "\t" s; line = substr(line, RSTART + RLENGTH)
      }
      line = $0
      while (match(line, /kc\.[A-Z][A-Za-z0-9]*\(/)) {
        print "C\t" cur "\t" substr(line, RSTART + 3, RLENGTH - 4); line = substr(line, RSTART + RLENGTH)
      }
    }
    /^}/ { cur = "" }
  ' "$f"
done | sort -u >"$tmp/calls.tsv"
awk -F'\t' '
  $1 == "P" { own[$2] = own[$2] "\n" $3 }
  $1 == "C" { callee[$2] = callee[$2] " " $3 }
  END {
    for (h in callee) { n = split(callee[h], cs, " "); for (i = 1; i <= n; i++) own[h] = own[h] own[cs[i]] }
    for (h in own) { n = split(own[h], ps, "\n"); for (i = 1; i <= n; i++) if (ps[i] != "") print h "\t" ps[i] }
  }' "$tmp/calls.tsv" | sort -u >"$tmp/procs.tsv"

# 5. admin allowlist.
grep -vE '^\s*(#|$)' "$GO_SRC/bin/kanboard-admin-tools.txt" | awk '{print $1}' >"$tmp/admin.txt"

jq -n \
  --slurpfile tools "$tmp/tools.json" \
  --rawfile handlers "$tmp/handlers.tsv" \
  --rawfile procs "$tmp/procs.tsv" \
  --rawfile admin "$tmp/admin.txt" '
  def rows($s): $s | split("\n") | map(select(length > 0) | split("\t"));
  (rows($handlers) | map({(.[0]): .[1]}) | add) as $h
  | (rows($procs) | group_by(.[0]) | map({(.[0][0]): map(.[1])}) | add) as $p
  | ($admin | split("\n") | map(select(length > 0))) as $a
  | $tools[0] | map(. as $t | {
      name: $t.name,
      description: $t.description,
      inputSchema: $t.inputSchema,
      procedure: (($p[$h[$t.name]] // []) as $ps | if ($ps | length) == 1 then $ps[0] else null end),
      go_handler: $h[$t.name],
      admin: ($a | index($t.name) != null)
    })'
