# McpServer

Model Context Protocol server for Kanboard. This development skeleton registers the
bundled protocol core. Routes and tools are added in later tasks.

Requires Kanboard 1.2.49 or later and PHP 8.4 or later.

## Tokens

Open **MCP tokens** on your Kanboard profile page to create a named token.
Copy the full `kbmcp_<id>_<secret>` token when you create it. McpServer shows
it only once and stores only a SHA-256 hash of the secret.

- **Read-only** (`read`) allows McpServer's own read tools and blocks write tools. Tools that other plugins add (provider tools) and AgentChat's write and inbox tools need a read-write token.
- **Read-write** (`write`) allows both, subject to your Kanboard permissions.

Choose an expiry of 7, 30, 90, or 365 days, or select **Never**. You can revoke
your own tokens from your profile. Administrators can revoke any user's token
from the **MCP Server** settings page.

Personal Kanboard API tokens still authenticate MCP requests in McpServer 0.4.0
and are deprecated for MCP use. McpServer 0.5.0 will remove support for them.

The stdio shim (`shim/mcp-stdio.php`) and token installer
(`scripts/install-token.sh`) accept either token type in 0.4.0. The shim reads
the token from the environment or a mode 600 token file. Run
`scripts/install-token.sh <username>` and supply the token on standard input
to create the file.

## Tool counts

McpServer's own tools, with AgentChat 0.5.0 or later installed:

| Route | Tools |
|---|---|
| `/mcp` | 45 |
| `/mcp/core` | 22 |
| `/mcp/admin` | 47 |

Other plugins add provider tools on top, for read-write tokens. Deploy 1.0.1 adds
`deploy_read` and `deploy_write`, so `/mcp` lists 47 tools when Deploy is installed
and `/mcp/core` still lists 22. A check that counts `tools/list` has to add the
provider tools of the plugins installed on that Kanboard. Without AgentChat the four
chat tools are absent (two on `/mcp/core`).

## Claiming a task

`task_write` `assign` and `update_task` with an `owner_id` change the assignee only
while the task is unassigned or assigned to the caller. If another user holds it,
the call returns an error that names the holder, for example
`Conflict: task 12 is assigned to alice (user 5).`, and nothing is written. When two
agents claim the same task at once, one gets `true` and the other gets the conflict.
To reassign a task someone else holds, call `task_write` `assign` with `force: true`.

## Failed-token limits and client IP

A token attempt reserves a slot in its IP and IP+username buckets before the token is
checked. It is refused with 429, in either limits mode, once committed failures reach the
limit (3 per IP+username, 5 per IP, per 15 minutes) or once 8 attempts per IP+username (16
per IP) are already being verified. A bad token commits a failure; a valid one just ends its
reservation, so parallel valid calls never refuse each other. A reservation whose request
died lapses after 30 seconds. Bad tokens never touch Kanboard's account lock.

The per-IP limit counts failures for every username from that address, and an address
over the limit is refused before its token is read. On a machine where several agents
share one address, five bad attempts within 15 minutes (a client sending a bare token
without `username:`, or an old token) therefore lock out every agent there until the
window passes. Valid calls never count: 260 reads from four users, 16 at a time, drew no
429. If agents share an address, fix the misconfigured client first; raise
`mcpserver_limit_failed_auth_ip_per_15min` on the MCP Server settings page only if that
keeps happening.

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

The copy is renamed from `CarmeloSantana\PHPAgents\Mcp\Server` to the private
namespace `McpServerVendor\PHPAgents\Mcp\Server`, and the plugin only uses that
name. Another plugin that ships php-agents (AiConnector does) therefore cannot
replace the code that serves `/mcp`, whatever order the plugins load in. The
checksums in the manifest are those of the renamed files.
