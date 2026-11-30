# McpServer

Model Context Protocol server for Kanboard. This development skeleton registers the
bundled protocol core. Routes and tools are added in later tasks.

Requires Kanboard 1.2.49 or later and PHP 8.4 or later.

## Failed-token limits and client IP

A token attempt is charged to its IP and IP+username buckets before the token is checked
(3 per IP+username, 5 per IP, per 15 minutes; refused with 429 in either limits mode). A
valid token gives its charge back. Bad tokens never touch Kanboard's account lock.

The client IP is `REMOTE_ADDR`. Behind a reverse proxy, list the proxies' CIDRs in
`TRUSTED_PROXY_CIDRS` (a `config.php` constant or environment variable, comma-separated,
default empty): when `REMOTE_ADDR` is one of them, `X-Forwarded-For` is read right to left
and the first untrusted hop is used. Kanboard's `TRUSTED_PROXY_HEADERS` is not used for this,
since it trusts a client-supplied left-most address.

## Refresh the vendored core

Run from the kanboard-plugins checkout with a clean php-agents checkout:

```sh
./McpServer/scripts/sync-mcp-server.sh /path/to/php-agents
./testing/run-plugin-tests.sh McpServer
```

The sync copies the committed `src/Mcp/Server/` tree and regenerates the
autoload file and SHA-256 manifest. The manifest records the source commit.
Commit the regenerated files together.
