#!/usr/bin/env bash
set -euo pipefail
export LC_ALL=C

username=${1:-}
token_suffix="$(printf '%s' "$username" | tr '[:lower:]' '[:upper:]' | tr -c 'A-Z0-9' '_')"
if [[ $# != 1 || ! "$username" =~ ^[A-Za-z0-9_.@+-]+$ || "$token_suffix" == JSONRPC ]]; then
    printf 'Usage: %s <personal-username> (letters, digits, or _.@+-), with token on stdin\n' "${0##*/}" >&2
    exit 2
fi

token_dir="${HOME:?HOME is required}/.config/kanboard"
token_var="KANBOARD_TOKEN_$token_suffix"
shim="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../shim" && pwd)/mcp-stdio.php"

unset token
token=''
IFS= read -rs token || true
if [[ -t 0 ]]; then
    printf '\n' >&2
fi
if [[ -z "$token" || "$token" =~ [[:space:][:cntrl:]] ]]; then
    printf 'Provide a personal token on stdin.\n' >&2
    exit 2
fi

umask 077
mkdir -p -- "$token_dir"
temp_file="$(mktemp "$token_dir/.token.XXXXXXXX")"
trap 'rm -f -- "$temp_file"' EXIT
printf '%s\n' "$token" > "$temp_file"
unset token
chmod 600 -- "$temp_file"
# Rename atomically without following a destination symlink to a directory.
# shellcheck disable=SC2016
php -r 'exit(rename($argv[1], $argv[2]) ? 0 : 1);' -- "$temp_file" "$token_dir/$username.token"

config="$token_dir/$username.json"
printf 'Save a JSON config with url and username at %s.\n\nClaude Code (.mcp.json)\n' "$config"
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
