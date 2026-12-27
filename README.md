# McpServer

Connect T3 Code or another MCP client directly to Kanboard over Streamable HTTP.
The plugin uses your Kanboard account and project permissions. No separate Go process,
Node chat server, supervisor or background worker is required.

**Upgrading to 0.5** — Switch every client to a named MCP token. Kanboard personal
API tokens no longer authenticate to McpServer. The public health check still
works without credentials. Update client workflows that called `create_board`
or `seed_plan` to use the grouped project, board, task and metadata operations.

## Connect a computer and its agents

One key serves every agent you tick on one computer. It needs [Agents](https://github.com/carmelosantana/kanboard-agents)
0.13.0 or later, installed after McpServer 0.9.0. Use an MCP token instead for your own account or for a client that
cannot start a local command.

1. Open **Profile → Machines**. Name the computer, tick its agents and choose **Create setup code**.
2. On that computer, with Node 20 or later, run the command shown there and type the code when it asks:

   ```sh
   node kb-key.mjs connect https://board.example.com
   ```

   It makes the key, checks that each agent can sign in, and saves the key in `~/.config/kanboard/machine.json`
   (mode 600). Nothing is saved if a check fails, and the same command continues where it stopped.
3. In each agent's MCP client, add a stdio server with the absolute paths of Node and `kb-key.mjs`. Name one agent:

   ```json
   {"command": "/usr/bin/node", "args": ["/home/alice/kb-key.mjs", "mcp", "alice.codex"]}
   ```

4. Ask the client to call `whoami` and check the username.

| Command | What it does |
|---|---|
| `kb-key status` | Shows the agents, access and expiry of this computer's key |
| `kb-key rotate` | Renews the key with a code from **Machines → Renew**. Open sessions carry on, and the old key works for one more day |

Every program of your user on that computer can act as every ticked agent, so tick only the agents that work there.
Revoke a lost computer under **Profile → Machines**. Other computers keep working.

`kb-key` accepts only HTTPS or the computer itself, follows no redirect and refuses a key file that others can read.
To go back to McpServer 0.8.0, switch the clients to MCP tokens first: 0.8.0 counts each call with a machine key as a
failed sign-in, and five of those lock out the address for 15 minutes.

## Connect your first client

1. Install **McpServer** through ModMenu or [unpack the release ZIP](https://docs.kanboard.org/v1/admin/plugins/)
   so `plugins/McpServer/Plugin.php` exists. Use Kanboard 1.2.49+ with PHP 8.4+.
2. An administrator can open **Settings → MCP Server → Check server health**.
   Look for `"status":"ok"` and the expected version. The health check only confirms the server responds.
3. Go to **Profile → MCP tokens**. Name the device and start with **Read-only** for **30 days**.
   For task edits, most plugin tools or the chat inbox choose **Read-write**. Save the token before leaving.
4. In your client's MCP server settings, add a Streamable HTTP server named `kanboard`.
   Copy the server URL and use **Copy username and token** for the bearer token field.
   If the client asks for a header, use `Authorization: Bearer alice:<token>`, replacing alice and the token.
   Use HTTPS except on loopback. Keep the credential in your client's private secret storage.
5. Ask the client to call `whoami`. Check the username, roles and version, then check **Last used**
   on your tokens page. Revoke a lost or unused token there.

If URL rewriting is off, the page supplies the query-string endpoint automatically.
For a manual check, use `/?controller=McpController&action=health&plugin=McpServer`.
Use `action=full` for the default client, `go` for existing Go workflows or `goAdmin` for administrators.

### Agent accounts

With Agents 0.10.0 or later, **Profile → MCP tokens → Account** lists your own
account and the active agents you can manage. Select the agent before creating
the token. A label alone never changes its identity. If an existing agent is
missing, ask an administrator to enable owner token management for that agent
under **My Agents → MCP tokens**. Rotate and revoke there. Older Agents versions
support agent issuance from an administrator’s profile only.

Use one token per device. Call `whoami` in each client and compare
`credential.id` with the numeric part of its prefix in **My Agents → MCP tokens**.
For example, ID 42 matches `kbmcp_42_…`. Two clients with the same ID on this
board share a credential. The returned scope is `read` or `write`. Never share
the full token. Rotate one client at a time and confirm both before revoking.

### Stdio clients

From a local copy of the plugin, run the command displayed under **Other connection options**.
The following example uses URL rewriting.

```sh
bash scripts/install-token.sh alice https://board.example.com/mcp
```

Paste just the token at the hidden prompt. This replaces the local token and endpoint
files for that username under `~/.config/kanboard/` (mode 600). It prints client configuration
for Claude Code and Codex. The shim requires PHP with curl. An existing `KANBOARD_TOKEN_ALICE`
environment variable takes precedence over the file. Omit the URL to keep the existing JSON config.

### Choose one endpoint

| Route | Use | Write-token tools with AgentChat |
|---|---|---:|
| `/mcp` | Default for new clients | 43 |
| `/mcp/core` | Smaller working set | 22 |
| `/mcp/admin` | Grouped tools with user and group management | 45 |
| `/mcp/go` | Existing Go tool names | 155 |
| `/mcp/go-admin` | All Go names, app administrators only | 182 |

Read-only tokens advertise fewer tools. Provider plugins extend the grouped routes.
AgentChat 0.5+ adds seven Go names, four grouped tools and two core tools.
Agents supplies roster functions, Broadside supplies artifacts and TimeReport supplies progress and XP.
Some tools require those plugins to execute even if listed.

### Local Bosun profile

The Bosun overdue pilot uses `$container['mcpBosun']` inside Kanboard. Its
dedicated MCP registry has no HTTP route, token, session or plugin providers.
Both `listTools($assignmentId, $generation)` and
`call($assignmentId, $generation, $tool, $args)` ask Bosun to authorize the
current assignment generation on every request. Missing or revoked grants,
unknown tools and invalid arguments raise `ToolError`.

| Tool | Required arguments | Result |
|---|---|---|
| `whoami` | None | `owner_id`, `agent_id`, `project_id`, `kind` (`bosun`) and `scope` (`read`) |
| `search_tasks` | Integer `after` ≥ 0 and integer `limit` from 1 to 100 | `tasks` holds open tasks with IDs greater than `after`, in ascending ID order |
| `get_task` | Positive integer `task_id` | Current task, including closed status, or `[]` if missing or outside the project |

Start with `after = 0` and pass the last ID returned as the next cursor. Both
queries use the project from the grant and select only `id`, `project_id`,
`title`, `date_due` and `is_active`. Extra arguments, including a project
override, are rejected.

### Add a plugin tool

Place `mcp-tools.json` next to your plugin’s `Plugin.php` so release packaging
includes it. Existing `docs/mcp-tools.json` files are a fallback. McpServer
loads one manifest per enabled plugin. An argument schema it does not support
hides that one tool. Any other broken rule drops the whole manifest. Kanboard's
log and **Settings → MCP Server** say which and why. `whoami` lists under
`refused_tools` the ones its caller would otherwise see.
A client may need to refresh its tools after installation.

```json
{
  "plugin": "Example", "version": "1.0.0", "errors": {},
  "tools": [{
    "name": "example_forms", "title": "Example forms", "description": "List project forms.",
    "profiles": ["full", "admin"], "annotations": {"readOnlyHint": true}, "readTokens": true,
    "argumentSchemas": {
      "project_id": {"type": "integer", "minimum": 1},
      "state": {"type": "string", "enum": ["draft", "open"]},
      "tags": {"type": "array", "items": {"type": "string", "maxLength": 40}, "maxItems": 10}
    },
    "actions": [{"name": "list", "handler": "listForms",
      "params": {"required": ["project_id"], "optional": ["state", "tags"]}, "errors": []}]
  }, {
    "name": "example_removal", "title": "Example form removal", "description": "Delete one form and its entries.",
    "annotations": {"destructiveHint": true}, "confirm": "form_id",
    "argumentSchemas": {"form_id": {"type": "integer", "minimum": 1}},
    "actions": [{"name": "delete", "handler": "deleteForm",
      "params": {"required": ["form_id"], "optional": []}, "errors": []}]
  }]
}
```

Return `['listForms' => $forms->listForms(...), 'deleteForm' => $forms->deleteForm(...)]`
from the plugin’s public `getMcpHandlers(): array`. Each closure receives an array
holding only the declared arguments. Enforce project membership and any extra
permissions in the handler using Kanboard’s authenticated session. Return only
fields the caller may see. Use `procedure` instead of `handler` to call an
existing Kanboard procedure. A local handler never needs the user's API password.

| To do this | Declare | What McpServer does |
|---|---|---|
| Serve read-only tokens | `"readTokens": true`, `readOnlyHint: true` and only `handler` actions | Offers the tool to read-only tokens. Without it they never see the tool. The handler must write nothing, including caches and audit rows. |
| Delete or do something irreversible | A tool of its own with `destructiveHint: true` and `"confirm": "<argument>"`. Every action must require that argument. | Adds a required `confirm` string and refuses the call with -32602 unless it equals the argument's value as text. Action and handler names such as `delete` are allowed only here. Such a tool is never read-only. |
| Limit arguments | `enum`, `minimum`, `maximum`, `maxLength`, or `type: array` with scalar `items`, `minItems` and `maxItems` | Publishes the limits and checks them before the handler runs. Types are string, integer, number, boolean, array and object. |
| Take an object with fixed properties | `"type": "object"`, `properties` with a scalar schema each, and `required` if needed | Refuses any other property. `additionalProperties` is published as `false`. |
| Take a map from names to values | `"type": "object"` and `additionalProperties` with one scalar schema. `propertyNames` with an `enum`, and `maxProperties`, narrow it. | Checks every name and value. A wrong name is answered with the names that are allowed. The handler gets a PHP array, empty for `{}`. |
| Help clients that search by words | `"title"`, one line of at most 64 characters | Publishes it as `annotations.title`. |

Keep the published input schema under 5,000 bytes, including the "Used by" text
McpServer adds to each argument. Above that some clients drop every argument
description. McpServer logs a warning and still registers the tool. Core's delete
procedures stay with the built-in `delete` tool, and Vault's agent procedures
cannot be used in a manifest.

**Check it in your tests.** Decode your manifest to objects and pass your handlers.
An empty list means that this version of McpServer loads every tool. List McpServer
in `recommends`, and the shared CI installs its released version for your tests.

```php
if (class_exists(\Kanboard\Plugin\McpServer\Tools\Providers::class)) {
    $manifest = json_decode(file_get_contents(__DIR__.'/../mcp-tools.json'));
    $handlers = (new Plugin($this->container))->getMcpHandlers();
    $this->assertSame([], \Kanboard\Plugin\McpServer\Tools\Providers::check($manifest, $handlers, $this->container));
}
```

**Errors.** A handler may throw `InvalidArgumentException`, whose message reaches
the caller with code -32602, or `JsonRPC\Exception\AccessDeniedException`, which
the caller sees as "Access denied". Any other exception reaches the caller as
"tool failed". The log names its class and place, without the message or arguments.

**Hiding tools.** `isMcpProviderEnabled(): bool` hides the whole plugin and
`isMcpToolEnabled(string $tool): bool` hides one tool for this request. Only `true`
registers. If either throws, the whole plugin is hidden and the error is logged.
Check permissions again in each handler. The request container holds the
authenticated `mcpServerTokenId` and `mcpServerTokenScope`.

**Long work.** A tool handler can queue work that runs after the reply is sent:

```php
if (isset($this->container['mcpServerAfterResponse'])) {
    $this->container['mcpServerAfterResponse'](fn () => $runs->execute($runId));
}
return ['run_id' => $runId];
```

The work runs as the caller, in normal execution and not in a shutdown function.
It does not run if the call fails. A failure is logged and never reaches the
client, so record the outcome yourself and offer a status action. PHP's time and
memory limits still apply. The client gets its reply first only under PHP-FPM,
as in the official Kanboard image.

**Dates.** McpServer sets the caller's Kanboard timezone after sign-in.

Packet 1.1 adds `packet_forms` to the grouped full and admin routes, and
`packet_admin` to the grouped admin route. For a first check, call
`packet_forms` with `{"action":"list","project_id":12}` using a project you
belong to. The Go vocabulary stays fixed.

### Tool discovery

Register a single route. For a client with native tool search, let the client defer
individual definitions. McpServer leaves every tool eligible for search. Clients
that load the entire list can use `/mcp/core`. A smaller route limits what can be
called, even with search. A client needing all individual board operations can use
the Go route with native search. Admin operations still require a separate admin role.

The harness controls search for external MCP servers in T3. For
[programmatic calls](docs/tool-discovery.md#credentials-for-programmatic-calls),
keep the named MCP token in the client and expose only approved operations to
isolated code. A direct Kanboard API token is unnecessary.

### Move a Go client

Keep its existing configuration for rollback. Add the HTTP connection under a temporary
name, call `get_me` and `get_projects`, then try one test task on a disposable board.
Switch one client at a time. Disable its old registration only after those checks pass.
To roll back, restore the old registration and revoke the new token. Avoid running both dispatchers.

The compatibility routes preserve tool names with [documented behavior differences](docs/parity.md).
Repeat the target ID in `confirm_id` for deletions. Account deletion, LDAP creation and bulk attachment
removal require the admin route. `create_test_task` uses normal permissions.
Use `get_me` on the Go routes in place of the compact routes' `whoami`.

Use [T3 for agent dispatch](docs/t3-dispatch.md) and Kanboard for ownership and results.
The standalone overseer and its wake hooks are retired. Remove its inbox, doorbell and
stop hooks from your client configuration. T3 handles session coordination. AgentChat
is optional for project rooms and leases. Leases require a project ID and repository.

### Troubleshooting

| Symptom | Check |
|---|---|
| 401 | Check the username prefix, token expiry and whether the proxy forwards Authorization. |
| 403 | Use a non-admin route for a regular account. Check membership for project operations. |
| 404 or HTML response | Copy the URL shown by Kanboard, including its subdirectory and query string. |
| 405 | Use POST for MCP calls. Use the health URL in a browser. |
| 429 | Stop automatic retries, fix the client, then wait for Retry-After. |
| `Machine keys need Agents 0.13.0` | Update the Agents plugin. |
| `This key cannot act as that account` | Tick the agent under **Profile → Machines**. If it is not listed, check in **My Agents** that it is active and that you may manage its tokens. |
| Missing tools | Check the selected endpoint, token scope and installed plugins. `whoami` lists plugin tools that did not load under `refused_tools`. Refresh the client. |

For an API-only agent, an administrator opens **Profile → MCP tokens** on
their own profile and selects the active roster account under **Account**.
Check the displayed username before saving. Use **Settings → MCP Server**
to check last use or revoke an agent token.
McpServer stores only a SHA-256 hash of each secret. Administrators can revoke tokens from **Settings → MCP Server**.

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
window passes. A genuine machine key never counts here, even when it is refused. Valid calls
never count either: 260 reads from four users, 16 at a time, drew no 429. If agents share an address, fix the misconfigured client first; raise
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
