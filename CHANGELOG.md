# Changelog

## 0.9.0 — 2026-12-27

**Install McpServer 0.9.0 first, then Agents 0.13.0.** Machine keys need both. MCP tokens keep working with any mix of versions.

- One key per computer. Under **Profile → Machines** you name a computer, tick the agents that work on it and get a setup code. The code works once, for 10 minutes. The agents share the key there, and each still signs in, comments and appears in the audit list under its own name.
- `client/kb-key.mjs` connects the computer and then serves its agents to any MCP client over stdin and stdout. The computer makes the key itself and keeps it in one private file, so the key never appears in Kanboard, a chat or a client's settings. It needs Node 20 or later and nothing else.
- `kb-key rotate` renews a key without restarting open sessions. The old key works for one more day. A renewal that stops half way changes nothing and can be continued.
- You see a notice on your dashboard from 14 days before a key runs out.
- Unticking an agent, disabling it, giving it administrator rights or withdrawing its owner's permission stops the key for that agent on its next call. A machine key can never act as a person or reach the administrator addresses.
- A genuine key that is refused, for example because it ran out, no longer counts as a failed sign-in, so one forgotten computer cannot lock out the others on its address. Wrong secrets and wrong codes count as before.
- `whoami` shows `credential.type`, `token` or `machine`. The audit list and **Settings → MCP Server** show machines, and administrators can revoke them there.
- Wide tables on the settings page scroll on a phone without Harbor.

## 0.8.0 — 2026-12-26

- Plugin tools can take an object as an argument, either with fixed properties or as a map from names to values, and `minItems` on an array. Footfall 1.2.0 and Lookout 1.0.0 use these, and 0.7.1 hid all of their tools because of it.
- An argument schema that McpServer does not support now hides only its own tool. Before, it hid every tool of the plugin. Any other broken rule still refuses the whole manifest.
- The log and **Settings → MCP Server** name each plugin tool that did not load and say why. `whoami` lists the ones its caller would otherwise see. A plugin's own error text stays in the log.
- A refused object argument names the key and lists the names that are allowed.
- For plugin authors, `Providers::check()` tells a plugin's own tests what this server would refuse.
- A local, read-only profile for Bosun inside Kanboard. Every call checks that the project assignment is still current. It adds no route and no token.

## 0.7.1 — 2026-12-19

- Every built-in tool now says in plain words what it does, names each of its actions and points to the tool to use instead. Clients that search tools by name and description can find actions such as closing a task, writing a tag or starting a timer.
- Descriptions state the defaults and limits that surprised callers. For example `subtask_read` `time_spent` counts only a running timer, `board_write` `column_update` resets the task limit you leave out, and closing a task marks its subtasks done.
- The `artifact` description no longer offers `file_path`, which the server has always refused.
- No tool, action, argument, permission or result changed. The core tool list stays under 20 KB.

## 0.7.0 — 2026-12-19

### For plugin authors

- Read-only tokens can call a provider tool that sets `readOnlyHint` and `readTokens` and has only local handlers. Other provider tools stay hidden from them.
- A provider can offer destructive actions in a tool of their own. It names a required argument in `confirm`, and the caller must repeat that argument's value. The tool is always published as destructive.
- Argument schemas accept `enum`, `maximum`, `maxLength` and arrays of scalars with `maxItems`. All of them are checked before the handler runs.
- A local handler's `InvalidArgumentException` reaches the caller with code -32602 and `AccessDeniedException` as "Access denied". Anything else stays "tool failed" and is now logged by class and place.
- `isMcpToolEnabled(string $tool)` hides single tools for the current credential.
- `title` gives a tool a name in plain words for clients that search by words.
- `mcpServerAfterResponse` runs long work after the reply is sent.
- A tool whose published input schema is over 5,000 bytes is logged with its name. Some clients drop argument descriptions above that size.
- A manifest that names one of Vault's agent procedures is refused.
- Manifests written for 0.6.1 load unchanged. McpServer 0.6.1 refuses a manifest that uses the new fields, so recommend McpServer 0.7.0 when you use them.

### Fixed

- `wip` no longer returns the transcript file and socket paths of agent sessions.
- Tools use the caller's timezone. Before, they used the application's timezone, so a day could start at the wrong hour.
- The token page works for administrators on Postgres with an Agents release older than 0.10.0.
- Replaying an upgrade keeps the audit pruning timestamp and skips existing tables and indexes.

## 0.6.1 — 2026-12-18

- Allow a provider to opt out of discovery and registration for a given credential.
- Report the current named credential ID and scope in `whoami` so clients using the same account can verify independent credentials.

## 0.6.0 — 2026-12-17

- Avoid a MariaDB deadlock between expiring authentication reservations and releasing them during concurrent MCP requests.
- Show approved agents in the profile account selector with Agents 0.10.0. Recheck agent eligibility when creating each token. Older Agents releases retain administrator-only issuance.

## 0.5.0 — 2026-12-17

- Require named MCP credentials on every authenticated route. Replace Kanboard personal API tokens before upgrading. Administrators can create credentials for active Agents roster accounts.
- Register plugin-provided tools from packaged manifests and explicit local handlers. Packet 1.1 supplies form previews and admin drafts.
- Replace `create_board` and `seed_plan` with client workflows using grouped operations. Update the Kanboard skills with this release.
- Share the argument lists of 43 simple reads across grouped and Go endpoints.

- Retire traffic-based limit suggestions and their sampling writes. Keep saved limits, manual controls and audit metrics.
- Allow clients to defer every tool. Report complete, private tool lists with zero cache lifetime for MCP 2026-07-28 and keep legacy lists unchanged.
- Retire the standalone overseer comparison and keep project chat optional.
- Use a portable chmod invocation for the macOS token installer.
- Ship the tool catalog with the plugin, including when the release omits documentation.
- Add optional Go tool names at `/mcp/go` and `/mcp/go-admin`. Existing routes keep their compact tool sets.
- Guide users from health check to token creation, HTTP or stdio configuration, and identity verification.
- Apply the Agents plugin's access sync and project ownership rules to in-process requests.
- Refuse unsupported private delivery and task suppression in project chat.

## 0.4.3 — 2026-12-15

- Support both older and current Kanboard logger signatures in the test suite.

## 0.4.2 — 2026-12-13

### Fixed

- Two agents claiming the same task at once no longer both get `true`. `task_write` `assign` and `update_task` with an `owner_id` now change the assignee in one step, and only while the task is unassigned or assigned to the caller. The caller who loses gets a `Conflict` error that names the holder (Kanboard #7472).

- `/mcp` is now always served by McpServer's own bundled MCP core. With AiConnector installed, AiConnector's copy of the same library was loaded in its place, so the checksummed copy in this plugin was not the code that ran. The bundled copy now has a private namespace (Kanboard #7946).

- `server/discover` answers in the MCP 2026-07-28 shape (`resultType`, `ttlMs`, `cacheScope`, server name and version under `_meta`), and an unsupported `MCP-Protocol-Version` gets HTTP 400 with JSON-RPC error `-32022` listing the supported versions. Clients that start with `initialize` see no change (Kanboard #7946).

### Changed

- The bundled MCP core moves from php-agents 2cd9ea8 to fec19db. That includes the tool-result size cap and reply-encoding fix from php-agents 0.24.2, which installs with AiConnector were already running.
- Assigning a task that another user holds now needs `force: true` on `task_write` `assign`. `update_task` cannot take a held task.

## 0.4.1 — 2026-12-11

- Removed a PHP 8.5 warning in the request limits.
- Clearer limit hints, and the token-created page uses a settings row.

## 0.4.0 — 2026-12-01

### Added

- Create named MCP tokens from your Kanboard profile with read-only or read-write access and optional expiry. The token secret is shown once when you create it. Read-only tokens reach McpServer's own read tools; provider tools from other plugins need a read-write token.
- See when each of your tokens was last used and revoke tokens from your profile. Administrators can list and revoke any user's MCP tokens in the MCP Server settings.

### Security

- Store MCP token secrets as SHA-256 hashes and verify them with a constant-time comparison (Kanboard #7747).

### Deprecated

- Core Kanboard API tokens still work for MCP in 0.4.0. Support ends in McpServer 0.5.0. Create an MCP token from your profile before upgrading.

## 0.3.0 — 2026-12-01

- Chat tools for AgentChat project rooms: read the inbox and room, send messages, and acknowledge deliveries, with re-ring times (`next_ring_at_iso`). They appear only when AgentChat's schema is present.
- Lease tools: reserve, list and release path leases per project, with project access checks. A conflict held in another project returns no detail.
- Bearer tokens: repeated bad tokens lock the token, attempts are charged atomically and keyed on the real client IP, and bearer failures no longer lock Kanboard accounts.
- Request bodies over 8 MiB are refused with 413 before authentication, in observe and enforce mode alike, and the body is read only up to that cap. The stdio shim refuses a line over 8 MiB with a JSON-RPC error instead of buffering it.
- Recommends AgentChat 0.5.0, the first release with the schema the chat and lease tools need.
- Moved to its own repository, carmelosantana/kanboard-mcp-server.
- The recent audit events table scrolls inside its section on phones instead of widening the page.

## 0.2.0 — 2026-11-30

- Migrate the MCP Server admin page to the Harbor settings kit with inline limit validation.
- Calculate limit recommendations in the controller and require confirmation before applying them (Kanboard #7647).
