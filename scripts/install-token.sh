#!/usr/bin/env bash
set -euo pipefail
export LC_ALL=C

username=${1:-}
token_suffix="$(printf '%s' "$username" | tr '[:lower:]' '[:upper:]' | tr -c 'A-Z0-9' '_')"
if [[ $# -lt 1 || $# -gt 2 || ! "$username" =~ ^[A-Za-z0-9_.@+-]+$ || "$token_suffix" == JSONRPC ]]; then
    printf 'Usage: %s <username> [endpoint-url] (letters, digits, or _.@+-), with token on stdin\n' "${0##*/}" >&2
    exit 2
fi

token_dir="${HOME:?HOME is required}/.config/kanboard"
token_var="KANBOARD_TOKEN_$token_suffix"
shim="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../shim" && pwd)/mcp-stdio.php"

config="$token_dir/$username.json"
if [[ $# == 2 ]]; then
    payload="$(php -r '
        $url = parse_url($argv[1]);
        $local = in_array(strtolower($url["host"] ?? ""), ["localhost", "127.0.0.1", "[::1]"], true);
        if (empty($url["host"]) || isset($url["user"]) || isset($url["fragment"]) ||
            !filter_var($argv[1], FILTER_VALIDATE_URL) ||
            !in_array($url["scheme"], $local ? ["http", "https"] : ["https"], true)) {
            fwrite(STDERR, "Use an HTTPS endpoint (HTTP is allowed on localhost).\n");
            exit(2);
        }
        echo json_encode(["url" => $argv[1], "username" => $argv[2]], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    ' -- "$2" "$username")"
fi
[[ ! -t 0 ]] || printf 'Paste the MCP token for %s (input hidden): ' "$username" >&2
unset token
token=''
IFS= read -rs token || true
if [[ -t 0 ]]; then
    printf '\n' >&2
fi
if [[ ! "$token" =~ ^kbmcp_[1-9][0-9]{0,9}_[0-9a-f]{64}$ ]]; then
    printf 'Paste only the named MCP token from Profile > MCP tokens.\n' >&2
    exit 2
fi

umask 077
mkdir -p -- "$token_dir"
temp_file="$(mktemp "$token_dir/.token.XXXXXXXX")"
trap 'rm -f -- "$temp_file"' EXIT
printf '%s\n' "$token" > "$temp_file"
unset token
chmod 600 "$temp_file"
# Rename atomically without following a destination symlink to a directory.
# shellcheck disable=SC2016
php -r 'exit(rename($argv[1], $argv[2]) ? 0 : 1);' -- "$temp_file" "$token_dir/$username.token"

if [[ $# == 2 ]]; then
    temp_file="$(mktemp "$token_dir/.config.XXXXXXXX")"
    printf '%s\n' "$payload" > "$temp_file"
    php -r 'exit(rename($argv[1], $argv[2]) ? 0 : 1);' -- "$temp_file" "$config"
    printf 'Saved the endpoint and username in %s.\n' "$config"
else
    printf 'Save a JSON config with url and username at %s.\n' "$config"
fi
printf '\nClaude Code (.mcp.json)\n'
# The shim trims the whitespace default and falls back to the token file.
# shellcheck disable=SC2016
php -r '
    [$shim, $config, $var] = array_slice($argv, 1);
    $entry = ["command" => "php", "args" => [$shim, $config]];
    $expansion = "\${" . $var . ":- }";
    echo json_encode(
        ["mcpServers" => ["kanboard" => $entry + ["env" => [$var => $expansion]]]],
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
    ), "\n";
    echo "\nCodex (config.toml)\n[mcp_servers.kanboard]\ncommand = \"php\"\n";
    echo "args = ", json_encode($entry["args"], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
    echo "env_vars = [\"", $var, "\"]\n";
' -- "$shim" "$config" "$token_var"
