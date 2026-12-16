# Tool discovery for Kanboard

2026-12-16 · Protocol research and packaged Linux measurements.

**Register one endpoint per workflow.** Keep the grouped `/mcp` default. Choose
`/mcp/core` for routine tasks on clients that load everything. Reserve `/mcp/go`
for callers that depend on Go names. Use `/mcp/admin` or `/mcp/go-admin` only for
administrative work. With AgentChat and a write token the [documented counts](../README.md#choose-one-endpoint)
are 45 grouped, 22 core, 155 Go and 47 or 182 on the respective admin routes.
Scope and plugins affect availability. [Go compatibility](parity.md) preserves names with known differences.

## Catalog cost

[Packaged workflow](../Test/e2e/workflow.mjs) on Kanboard 1.2.58 with AgentChat,
Agents, Broadside and TimeReport, using a write token. The measure is UTF-8
bytes of `JSON.stringify(result.tools)`. It excludes transport framing. It measures
the list sent to the client. The client decides what enters the model context.

| Endpoint | Tools | Catalog bytes |
| --- | ---: | ---: |
| `/mcp/core` | 22 | 17,034 |
| `/mcp` | 45 | 39,427 |
| `/mcp/go` | 155 | 66,097 |
| `/mcp/admin` | 47 | 41,943 |
| `/mcp/go-admin` | 182 | 74,842 |

The grouped catalog is 40% smaller than the non-admin Go catalog. Core saves
74% and omits operations. These are different tool sets. For full Go-name
coverage, let a search-capable client index the authorized Go route. On an
eager client, registering the grouped and Go routes together duplicates most
of the work. No harness token count was measured.

## What MCP discovers

- **[Stable 2026-07-28](https://github.com/modelcontextprotocol/modelcontextprotocol/releases/tag/2026-07-28).**
  [`server/discover`](https://modelcontextprotocol.io/specification/2026-07-28/changelog)
  reports versions and capabilities. [`tools/list` and `tools/call`][tools] enumerate
  definitions and invoke a named tool with arguments. Each [definition][schema]
  needs a name and an object-root `inputSchema` (JSON Schema 2020-12 by default).
  `outputSchema` optionally describes `structuredContent`. Annotations are hints.
- **Discovery versus search.** [Listing][list] supports cursor pagination. A client
  can still load every page into context. Neither the stable schema nor the
  [working draft's tools section](https://modelcontextprotocol.io/specification/draft/server/tools)
  defines a portable `tools/search` or per-tool deferral switch. Keep order deterministic.
  [MCP allows][tools] changes over time and by authorization, but forbids changing
  the list per connection or as a side effect of a prior search.
- **Refresh.** In 2026, `listChanged` signals support for
  `notifications/tools/list_changed` on a subscribed `subscriptions/listen` stream.
  The [2025-11-25 notification](https://modelcontextprotocol.io/specification/2025-11-25/server/tools)
  predates that stream. The [vendored server][server] handles legacy `initialize`
  and current discovery, returns one tool list and advertises `listChanged: false`.
  Refresh after a scope or plugin change.
- **Cache policy.** The 2026 [list result][list] requires [`ttlMs` and
  `cacheScope`][cache]. The [bundled server][server] returns `cacheScope: "private"` and
  `ttlMs: 0` alongside `resultType: "complete"` for MCP 2026-07-28. Legacy and
  unversioned clients receive `tools` alone. Keep any search index private to the
  current connection, identity and scope. Refresh before reusing stale results.

## What clients actually do

| Client or API | Supported behavior and limits |
| --- | --- |
| [Claude Code](https://code.claude.com/docs/en/mcp#scale-with-mcp-tool-search) | Search normally loads names and server instructions first, then matching definitions. McpServer rc.3 drops the [alwaysLoad override](https://code.claude.com/docs/en/mcp#mark-a-tool-to-load-upfront-or-stay-deferred) on 18 board tools and two optional chat tools. Model, gateway and settings can force eager loading. It also [refreshes on list changes](https://code.claude.com/docs/en/mcp#dynamic-tool-updates). |
| [Claude API](https://platform.claude.com/docs/en/agents-and-tools/tool-use/tool-search-tool#mcp-integration) | With tool search, set `defer_loading` on the connector's `mcp_toolset` defaults or individual overrides. This is request configuration. |
| [OpenAI Responses API](https://developers.openai.com/api/docs/guides/tools-tool-search) | GPT-5.4 and later support `tool_search` with `defer_loading` on the MCP server entry. The Agents API handles MCP discovery automatically on supported models and providers. |
| [Codex source][codex] | The search handler indexes deferred entries, including [MCP and dynamic tools][mixed]. This establishes implementation support. The active model and build still determine what reaches context. |

**ACP connects the editor to the agent.** In [Agent Client Protocol v1][acp],
the client passes `mcpServers` in `session/new` or supported `session/load`.
The agent connects as the MCP client. Stdio is required. Check
[`mcpCapabilities.http` and `.sse`](https://agentclientprotocol.com/protocol/v1/initialization)
for HTTP and legacy SSE. Prefer HTTP when supported, otherwise use the
[stdio shim](../shim/mcp-stdio.php). Passing configuration differs from relaying
MCP messages through ACP. The latter appears in the [unstable schema][relay].
[ACP v2](https://agentclientprotocol.com/protocol/v2/session-setup) is preview.

**T3 Code.** Upstream [ACP provider docs][t3docs] describe v2 preview negotiation
with v1 fallback. Its [runtime][runtime] selects transport by capability. The
[adapter][adapter] passes user servers separately from `t3-code`. T3's own
[deferred modes][exposure] offer a core plus `tool_search`, with a `tool_call`
proxy for agents that freeze the list. This does not establish automatic deferral
for Kanboard across [T3 providers](t3-dispatch.md). Plan for eager loading.

### T3 rollout plan

On 2026-12-16, `t3 --version` reported v0.1.16. Its [exposure modes][installed]
apply to T3's own tools. The installed adapter bundle builds separate user-server
lists for Codex, Claude Code and ACP. In the active Codex session, filtering
`ALL_TOOLS` by the Kanboard prefix yielded 175 names. Comparing them with
[the catalog](../Tools/go-tools.json) by `old` name left seven AgentChat names
and zero unexpected names. Nine names matched `subtask`. This proves the host
can select definitions on demand in that session. It does not identify the
connected server build or measure initial context use.

1. **Start with one route.** For a Go migration use `/mcp/go`. For new clients
   use `/mcp`. A host can search only the tools that route advertises. Leave
   administrative access out of normal sessions.
2. **Measure per harness.** In a fresh T3 session on a disposable board, record
   provider, model, route, scope, initial tool tokens if exposed and total input
   tokens. Ask for the subtasks of task 1, then a less common operation such as
   listing swimlanes. Check the selected definition, arguments, result and retries.
   Compare cold and repeated runs with identical permissions. Use packaged
   [workflow checks](../Test/e2e/workflow.mjs) as the server control. These checks
   simulate selection locally and cannot measure what a model actually saw.
3. **Pick by outcome.** Prefer individual Go names when lookup works reliably and
   improves total context cost without losing task success. Keep grouped actions
   for eager providers and core for limited tasks. Reconnect after changing the
   token or plugins. Verify a revoked token stops working with an already selected tool.

### Where php-agents fits

The server core pinned in [CHECKSUMS](../vendor-mcp-server/CHECKSUMS) handles
discovery, listing and invocation. The independent php-agents change adds
version-aware list metadata. The PHP client already follows `nextCursor`.
When T3 dispatches to a harness, that harness owns provider tool search. No
second search service is needed in Kanboard.

For a standalone PHP worker, the next client work is to preserve tool `_meta`,
respect TTL and scope, and expose names and descriptions to a local selector or
provider search. Load the selected schema before calling, allow only registered
names and keep an eager fallback. Test refresh, two users with different
permissions and the cost of repeated listing before enabling it by default.

### Simplification order

1. **Consolidate definitions.** Keep one explicit mapping from Go names to
   reviewed handlers and build grouped action schemas from the same argument
   definitions. Start with simple reads in [Folded](../Tools/Folded.php).
   Preserve parameter renames, required fields, admin checks and exceptions
   such as file size checks. Compare both catalogs and run the two
   [parity suites](parity.md) before changing defaults.
2. **Review custom workflows with users.** `seed_plan` and `create_board` account
   for 286 lines outside the Go catalog. Check audit usage before retiring
   them. A host recipe must preserve repeatability, error recovery and write
   approvals. Keep `whoami` for setup and leave `promote` intact while it owns
   recovery from partial writes.
3. **Finish the token migration.** Remove the legacy personal API token path
   after moving clients and parity fixtures to named tokens. Keep Go as the
   comparison baseline while the migration is active.
4. **Set an explicit feature budget.** [Chat](../Tools/Chat.php) accounts for
   361 lines and seven optional Go names. Removing it also removes project
   rooms, inbox and leases. Moving it into AgentChat changes ownership without
   reducing the combined code. Keep it optional pending a usage decision.

Track first-party runtime lines separately from migration scripts, tests,
documentation and bundled code. Even removing both custom workflows and chat
would save at most 647 lines of their implementations. Reaching half of the
original runtime needs a larger scope decision.

## Who runs code and approves changes

- [Anthropic's MCP pattern](https://www.anthropic.com/research/code-execution-with-mcp)
  puts filtering in an agent execution environment. In [Claude API programmatic
  calling](https://platform.claude.com/docs/en/agents-and-tools/tool-use/programmatic-tool-calling),
  Anthropic runs Python and the application handles client tools. MCP connector
  tools are explicitly excluded from programmatic calls.
- [OpenAI Responses](https://developers.openai.com/api/docs/guides/tools-programmatic-tool-calling)
  runs JavaScript in hosted V8. Eligible MCP tools must be available before the
  program runs. `allowed_callers` controls access and `require_approval` can pause a call.
- [Cloudflare's MCP server](https://blog.cloudflare.com/code-mode-mcp/) runs
  `search` and `execute` in server-side Worker isolates. These are application tools.

**Recommendation.** Keep code execution out of Kanboard. Let capable hosts search
the authorized catalog and summarize bounded reads in their sandbox. Keep common
[tools](../Tools/Hot.php) direct, rare [actions](../Tools/FoldSpec.php) grouped
and [Go aliases](../Tools/GoProfile.php) mapped to reviewed handlers. Compare
initial schema tokens, result size and task success on the same workflow before
assuming fewer names save context.

Keep writes direct and show the resolved action, target and arguments for required
approval. [ACP permission requests](https://agentclientprotocol.com/protocol/v1/tool-calls)
are optional. If the host cannot enforce required review, use a read-only token.
Reapply [scope and admin checks](../Controller/McpController.php), [procedure and
user permissions](../Mcp/ProcedureCaller.php) and [output scrubbing](../Mcp/Scrub.php)
on each call. A matching [`confirm_id`](../Tools/Delete.php) checks the target.
It cannot prove human consent.

## Credentials for programmatic calls

Configure a separate named McpServer token per client. Start read-only with a
30-day expiry. The trusted client or [stdio shim](../shim/mcp-stdio.php) sends
`Authorization: Bearer <username>:<MCP token>` over HTTPS. McpServer checks the
identity and calls Kanboard procedures in process. It issues no temporary
credential for generated code. No extra Kanboard JSON-RPC token is needed.

For example, a trusted host selects `get_all_subtasks` and exposes a function
limited to an approved task. The program asks that function for rows, counts
them and returns the count. The host owns the network call and credential.
Keep secrets, client files, unrelated tools and unrestricted network access
outside the execution environment. A shell with the user's home directory
mounted does not provide that isolation. If the host cannot isolate code, use
ordinary MCP calls. Give a future independent worker its own revocable identity
and consider short-lived, narrowly scoped grants when an issuer is available.

[installed]: https://github.com/pingdotgg/t3code/blob/64fe9a63cd58b36bf61ef950796c1a2f7fcfcbff/packages/provider-core/src/server/mcpSession.ts#L8-L26
[tools]: https://modelcontextprotocol.io/specification/2026-07-28/server/tools
[schema]: https://github.com/modelcontextprotocol/modelcontextprotocol/blob/2026-07-28/schema/2026-07-28/schema.ts#L1792-L1900
[list]: https://github.com/modelcontextprotocol/modelcontextprotocol/blob/2026-07-28/schema/2026-07-28/schema.ts#L1659-L1681
[cache]: https://github.com/modelcontextprotocol/modelcontextprotocol/blob/2026-07-28/schema/2026-07-28/schema.ts#L1029-L1055
[server]: ../vendor-mcp-server/src/Server.php#L69-L100
[codex]: https://github.com/openai/codex/blob/74c67dafa8a6a3f988ca04529c18c0dbb0f3d132/codex-rs/core/src/tools/handlers/tool_search.rs#L75-L98
[mixed]: https://github.com/openai/codex/blob/74c67dafa8a6a3f988ca04529c18c0dbb0f3d132/codex-rs/core/src/tools/handlers/tool_search.rs#L516-L606
[acp]: https://agentclientprotocol.com/protocol/v1/session-setup
[relay]: https://github.com/agentclientprotocol/agent-client-protocol/blob/0514d64fa228df0b9def0446829d49046fc2e0f4/schema/v1/schema.unstable.json#L2248-L2308
[t3docs]: https://github.com/pingdotgg/t3code/blob/9167135680b9c853ba0bfe7be07f3ec7da58a935/docs/user/providers-acp.md#L1-L6
[runtime]: https://github.com/pingdotgg/t3code/blob/9167135680b9c853ba0bfe7be07f3ec7da58a935/packages/provider-acp/src/server/AcpSessionRuntime.ts#L2305-L2324
[adapter]: https://github.com/pingdotgg/t3code/blob/9167135680b9c853ba0bfe7be07f3ec7da58a935/packages/provider-acp/src/server/adapter.ts#L1285-L1352
[exposure]: https://github.com/pingdotgg/t3code/blob/9167135680b9c853ba0bfe7be07f3ec7da58a935/packages/provider-core/src/server/mcpSession.ts#L10-L24
