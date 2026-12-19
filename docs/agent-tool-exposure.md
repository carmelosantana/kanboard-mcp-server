# How agents discover Kanboard plugin tools

2026-12-17 · [McpServer 0.5.0](../plugin.json) at `bbde159` · Source review and offline checks
Updated 2026-12-18 for the provider contract in 0.7.0.

**Keep grouped `/mcp` as the default.** Give each independently approved operation
its own searchable name. Group related actions when they share permissions and
side effects. Put the plugin, object and verbs early in the description so a
[searching host][claude] can find them before loading the schema.

## What the server exposes

[MCP 2026-07-28][mcp] separates capability discovery from `tools/list` and
`tools/call`. The list can vary by authorization but cannot change as a side
effect of a search. The [protocol schema][schema] defines no `tools/search`.
Leave ranking and deferred loading to the host. Treat annotations as hints and
authorize again at execution.

- [Registration](../Tools/Providers.php) reads enabled plugins' root
  `mcp-tools.json` with a `docs/` fallback. It validates the whole manifest,
  rejects collisions and unconfirmed destructive declarations, and binds each action to a
  procedure or an explicit `getMcpHandlers()` closure. [FoldSpec](../Tools/FoldSpec.php)
  requires only `action` in the shared schema, plus `confirm` on a destructive tool. [Folded](../Tools/Folded.php)
  checks action-specific requirements, the confirmation and `maxItems`, and forwards only declared parameters.
  The bundled [validator](../vendor-mcp-server/src/SchemaValidator.php) enforces the other argument limits.
- [Named credentials](../Mcp/KanboardAuthenticator.php) supply scope. [Providers](../Tools/Providers.php)
  give a read-only token only the tools that declare `readTokens` with `readOnlyHint` and local handlers.
  A plugin can hide single tools with `isMcpToolEnabled()`. The [controller](../Controller/McpController.php)
  filters by `readOnlyHint` again, filters profiles and requires an app administrator on admin routes.
  [Packet's manifest][packet] puts `packet_forms` on full and admin, and
  `packet_admin` only on admin. Its [handlers][forms] check project membership
  and recheck admin status for draft creation and inspection.
- [Go routes](../Tools/GoProfile.php#L70-L159) project a fixed compatibility
  catalog. Switching to `/mcp/go` will **not** expand Packet into individual
  tools. The [packaged comparison](tool-discovery.md#catalog-cost) measured
  44 grouped versus 155 Go definitions with different coverage. The host determines which listed tools enter the model context. Use `/mcp/core` for a smaller eager set.

## How discovery reaches the model

| System | Behavior and design implication |
| --- | --- |
| WordPress | [Capabilities](https://developer.wordpress.org/reference/functions/current_user_can/) answer whether a user may act on an object. An [ability](https://developer.wordpress.org/apis/abilities-api/) describes a namespaced operation. [Execution](https://developer.wordpress.org/reference/classes/wp_ability/execute/) checks permissions and validates declared output. The [MCP adapter][wp] defaults to opt-in visibility via `meta.public` with an MCP-specific override. Its [default server][wp-default] offers discover, get-info and execute tools. Custom servers can expose abilities directly. Borrow the permission boundary and typed contracts. A universal executor would hide individual operations from name-based controls. |
| T3 Code | Its [own server][t3] supports a small core plus `tool_search`, adding `tool_call` for fixed lists in proxy mode. The [ACP adapter][acp] passes user servers separately. Check the chosen agent's behavior before assuming it defers Kanboard. |
| Claude | [Claude Code][claude] can start with names and server instructions, fetching definitions on demand. Eager fallback exists. The [Claude API][api] lets callers configure deferral. Keep provider descriptions useful in either mode. |
| Codex | Its [search handler][codex] indexes deferred entries, including [MCP tools][mixed]. [Configuration][config] supports allowlists, denylists and approval overrides by tool name. Split inspection from mutation when operators need different rules. |
| Microsoft FreeHand | The [FreeHand coding agent](https://github.com/microsoft/FreeHand) [usage guide][freehand] describes one bash tool. The agent gets server names and commands, lists summaries, inspects one schema and calls through the CLI. It can run commands without prompting. Enforce approvals server-side. |
| Pi coding agent | [Built-in MCP][pi] defaults to `codemode` with `api()` lookup. Alternatives are deferred search, direct declaration and hidden tools. Scripts receive full results including `structuredContent`. Extension permission hooks still apply. |

## What needs to change

**No php-agents upgrade is required for 0.5.0 discovery.** The [vendored core](../vendor-mcp-server/CHECKSUMS) already includes
the [discovery change][fix] merged upstream in [php-agents #77](https://github.com/carmelosantana/php-agents/pull/77).
The [earlier upstream revision][main] returned only `tools`. The [bundled server](../vendor-mcp-server/src/Server.php#L68-L113)
prefers request metadata over the transport version. Its 2026 lists are
complete, private and immediately stale under the [cache rules][cache].
It advertises no list-change notifications. Relist after plugin or scope changes.

**Optional improvements**

- For typed provider results, carry `outputSchema` through [registration](../Tools/Providers.php)
  and [Folded](../Tools/Folded.php). Today successful provider results
  are JSON text. [Tool](../vendor-mcp-server/src/Tool.php) already publishes
  schemas, but [Server](../vendor-mcp-server/src/Server.php#L141-L164) adds
  structured success only for PHP arrays with a schema and skips output
  validation. Use a stable object per tool, validate it and retain the
  [text fallback][mcp]. A declared schema requires conforming structured results.
- Only for standalone PHP hosts, consider retaining [definition metadata and
  output schemas][definition] and refreshing the [toolkit's per-instance list][toolkit]
  by scope and freshness. The [client][client] already follows cursors and the
  [result mapper][mapper] preserves structured content.

**Future ModMenu capability.** Start with admin-only `modmenu_check_upgrade`
for one installed plugin. Keep approval in the UI until a separate
`modmenu_apply_upgrade` can require human approval bound to plugin, source and
versions. Recheck admin access, installed state and [catalog freshness][guard]
at execution. Reuse [ModMenu's update checks][manager] and reject new installs,
arbitrary URLs and changed plans. Its bulk selection path can also install.
Bind approval to a specific archive digest and expire it on a catalog change.
Hand off updates of ModMenu or McpServer itself to a separate administrative
process so the executing request cannot replace its own code mid-call.
A provider tool can now be destructive if it names an argument to [confirm](../Tools/Providers.php).
That confirmation comes from the model, so it does not replace the human approval above.

**Server instructions.** The bundled core sends no `instructions` string and its `Tool` has no
`title` field. 0.7.0 publishes provider titles as `annotations.title`. Instructions need a change in
php-agents first. Codex shows only their first line, so start with the most useful sentence and keep
it under 250 characters.

## Offline evidence

`sha256sum -c CHECKSUMS` in `vendor-mcp-server` returned 10 OK.
Comparing `git show <ref>:src/Mcp/Server/<file>` after reversing the
[namespace rewrite](../scripts/sync-mcp-server.sh) matched 9/9 files on the fix.
Only `CallContext.php`, `HttpAdapter.php` and `Server.php` differed on the earlier upstream revision.
After merge, `git diff --exit-code 659939a 5c2b499 -- src/Mcp/Server` exited 0.
A PHP 8.4 `Server::dispatch()` probe with one tool returned
`complete / private / 0` for 2026 metadata or transport alone, and only
`tools` for legacy metadata over 2026 transport and for no version.
No live host sessions were tested.

[mcp]: https://modelcontextprotocol.io/specification/2026-07-28/server/tools
[schema]: https://github.com/modelcontextprotocol/modelcontextprotocol/blob/2026-07-28/schema/2026-07-28/schema.ts
[cache]: https://github.com/modelcontextprotocol/modelcontextprotocol/blob/2026-07-28/schema/2026-07-28/schema.ts#L1029-L1055
[packet]: https://github.com/carmelosantana/kanboard-packet/blob/3de1c99608f762764429e995ed50b46c4747d49c/mcp-tools.json
[forms]: https://github.com/carmelosantana/kanboard-packet/blob/3de1c99608f762764429e995ed50b46c4747d49c/Model/McpForms.php#L14-L77
[wp]: https://github.com/WordPress/mcp-adapter/blob/trunk/docs/guides/creating-abilities.md
[wp-default]: https://github.com/WordPress/mcp-adapter/blob/trunk/docs/guides/default-server.md
[t3]: https://github.com/pingdotgg/t3code/blob/9167135680b9c853ba0bfe7be07f3ec7da58a935/packages/provider-core/src/server/mcpSession.ts#L8-L21
[acp]: https://github.com/pingdotgg/t3code/blob/9167135680b9c853ba0bfe7be07f3ec7da58a935/packages/provider-acp/src/server/adapter.ts#L1285-L1311
[claude]: https://code.claude.com/docs/en/mcp#scale-with-mcp-tool-search
[api]: https://platform.claude.com/docs/en/agents-and-tools/tool-use/tool-search-tool#mcp-integration
[codex]: https://github.com/openai/codex/blob/74c67dafa8a6a3f988ca04529c18c0dbb0f3d132/codex-rs/core/src/tools/handlers/tool_search.rs#L75-L98
[mixed]: https://github.com/openai/codex/blob/74c67dafa8a6a3f988ca04529c18c0dbb0f3d132/codex-rs/core/src/tools/handlers/tool_search.rs#L532-L606
[config]: https://developers.openai.com/codex/mcp/
[freehand]: https://github.com/microsoft/FreeHand/blob/main/docs/usage.md#MCP-servers
[pi]: https://github.com/earendil-works/pi/blob/main/packages/coding-agent/docs/mcp.md#control-tool-exposure
[main]: https://github.com/carmelosantana/php-agents/blob/7bda79cdfc912a2ab226989ef697d5ca06b70975/src/Mcp/Server/Server.php#L81-L91
[fix]: https://github.com/carmelosantana/php-agents/blob/659939a61ad78e66861a6721d6102f2331c4b51f/docs/adr/0009-mcp-tool-list-version.md
[client]: https://github.com/carmelosantana/php-agents/blob/7bda79cdfc912a2ab226989ef697d5ca06b70975/src/Mcp/McpClient.php#L127-L171
[definition]: https://github.com/carmelosantana/php-agents/blob/7bda79cdfc912a2ab226989ef697d5ca06b70975/src/Mcp/McpToolDefinition.php#L32-L36
[toolkit]: https://github.com/carmelosantana/php-agents/blob/7bda79cdfc912a2ab226989ef697d5ca06b70975/src/Mcp/McpToolkit.php#L36-L47
[mapper]: https://github.com/carmelosantana/php-agents/blob/7bda79cdfc912a2ab226989ef697d5ca06b70975/src/Mcp/Internal/ResultMapper.php#L100-L127
[guard]: https://github.com/carmelosantana/kanboard-modmenu/blob/9fd4117996d22056ea5101d7b6673b2a0ec92fe8/Model/MutationGuard.php#L10-L22
[manager]: https://github.com/carmelosantana/kanboard-modmenu/blob/9fd4117996d22056ea5101d7b6673b2a0ec92fe8/Model/PluginManager.php#L1833-L1960
