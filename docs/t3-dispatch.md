# Dispatch Kanboard work through T3 Code

Use the active T3 thread in the plugin's project as the dispatcher. Keep the ticket,
ownership and evidence in Kanboard. Let T3 run the selected coding harness. Defer
a Kanboard queue, server workers and per-harness launch scripts.

## From a ticket to a result

1. **Claim once.** In the parent, check [`whoami`][identity], then read the
   [task and comments][tools] for existing work. With write access, call
   [`task_write`][assign] with `action: "assign"`, the Kanboard `task_id` and
   your `user_id`. Stop on [conflict][claim]. A claim by the same user can
   succeed again, so check for a running attempt before dispatching.
2. **Choose the route.** Do ordinary work in the current thread. When delegation
   is authorized, use a native child when available for foreground work on
   the same provider with inherited settings. Use [`delegate_task`][routing] for background work,
   another provider, explicit settings, a separate checkout or a named request
   for that tool. Only launch a new top-level thread when requested.
3. **Select the harness.** Before the first T3 delegation in a thread, call
   [`orchestrator_capabilities`][capabilities]. Check `canRunChildTask`,
   `canRunCrossProviderChildTask` and `constraints`. Use the requested
   [`target.providerInstanceId`, `target.model` and `target.options`][target].
   Option names vary by provider. If the selection is unavailable, [report it][routing].
   Never relaunch pending work through a standalone CLI.
4. **Send a self-contained brief.** Include the ticket number, repository,
   permitted changes, acceptance criteria and test command. Leave credentials out.
   [`shared`][input] uses the parent checkout. For an independent change in a Git
   project, `isolation: "worktree"` starts at the parent commit without local edits.
   Reuse [`clientRequestId`][retry] only to retry the same request.
5. **Follow the attempt.** Record T3's [`taskId` and child link, if present][result]
   in a [ticket comment][tools]. Follow `next` without polling. A wait timeout leaves
   the child running. Surface questions and approvals. To stop it, use
   [`task_cancel`][routing] with the T3 `taskId`. Have the parent post the outcome,
   changed files, test command and output or blocker via [`create_comment`][tools].

## How T3 calls the harness

In T3 Code 0.1.16, local delegation [checks the active parent and project][parent]
and dispatches [`delegated_task.request`][dispatch]. The session manager
[opens the selected instance's adapter][session]. Its runtime accepts
[`startTurn` and streams events][runtime].

| Harness | T3 adapter |
| --- | --- |
| Codex | Starts the [Codex app-server][codex] and sends [`turn/start`][turn]. |
| Claude Code | Calls [`query()`][query] from the [Claude Agent SDK][claude] with a process launcher. |
| OpenCode | Uses a [managed or external server][opencode]. The v2 client calls [`session.prompt()`][prompt]. |
| Pi | Starts [`pi --mode rpc`][pi] and sends [`prompt` records][record]. |
| Grok Build (formerly [Cursor][cursor]) | Uses the [bundled Cursor SDK][grok]. |
| Muse Code | The [Muse SDK launches `serve`][muse]. |
| [Antigravity][agy], [Kiro][kiro], [fx][fx], [registry and local ACP agents][acp] | Use the Agent Client Protocol (ACP). |

## Outside T3

For a future external integration, an [authorized MCP client][outside] can use
`t3_thread_launch` with a T3 project ID, then `t3_thread_wait` and `t3_thread_read`.
`delegate_task` is available only inside T3. A [host script][cli] can instead use
`t3 thread start` with `--provider`, `--model`, `--option`, `--wait` and `--json`.
Neither entry point is needed for an active parent thread.

[identity]: https://github.com/carmelosantana/kanboard-mcp-server/blob/b5376c8fe096a237fb3cd869854180a664afb509/Tools/Composite/Whoami.php#L20-L40
[tools]: https://github.com/carmelosantana/kanboard-mcp-server/blob/b5376c8fe096a237fb3cd869854180a664afb509/Tools/Hot.php#L18-L37
[assign]: https://github.com/carmelosantana/kanboard-mcp-server/blob/b5376c8fe096a237fb3cd869854180a664afb509/Tools/Folded.php#L218-L228
[claim]: https://github.com/carmelosantana/kanboard-mcp-server/blob/b5376c8fe096a237fb3cd869854180a664afb509/README.md#L46-L53
[routing]: https://github.com/pingdotgg/t3code/blob/64fe9a63cd58b36bf61ef950796c1a2f7fcfcbff/packages/provider-core/src/server/orchestrationInstructions.ts#L14-L27
[capabilities]: https://github.com/pingdotgg/t3code/blob/64fe9a63cd58b36bf61ef950796c1a2f7fcfcbff/packages/contracts/src/orchestratorMcp.ts#L721-L757
[target]: https://github.com/pingdotgg/t3code/blob/64fe9a63cd58b36bf61ef950796c1a2f7fcfcbff/packages/contracts/src/orchestratorMcp.ts#L119-L149
[input]: https://github.com/pingdotgg/t3code/blob/64fe9a63cd58b36bf61ef950796c1a2f7fcfcbff/packages/contracts/src/orchestratorMcp.ts#L192-L223
[retry]: https://github.com/pingdotgg/t3code/blob/64fe9a63cd58b36bf61ef950796c1a2f7fcfcbff/packages/contracts/src/orchestratorMcp.ts#L58-L66
[result]: https://github.com/pingdotgg/t3code/blob/64fe9a63cd58b36bf61ef950796c1a2f7fcfcbff/packages/contracts/src/orchestratorMcp.ts#L258-L323
[parent]: https://github.com/pingdotgg/t3code/blob/64fe9a63cd58b36bf61ef950796c1a2f7fcfcbff/apps/server/src/mcp/OrchestratorMcpService.ts#L3214-L3236
[dispatch]: https://github.com/pingdotgg/t3code/blob/64fe9a63cd58b36bf61ef950796c1a2f7fcfcbff/apps/server/src/mcp/OrchestratorMcpService.ts#L3337-L3359
[session]: https://github.com/pingdotgg/t3code/blob/64fe9a63cd58b36bf61ef950796c1a2f7fcfcbff/apps/server/src/orchestration-v2/ProviderSessionManager.ts#L3551-L3597
[runtime]: https://github.com/pingdotgg/t3code/blob/64fe9a63cd58b36bf61ef950796c1a2f7fcfcbff/packages/provider-core/src/server/ProviderAdapter.ts#L807-L883
[codex]: https://github.com/pingdotgg/t3code/blob/64fe9a63cd58b36bf61ef950796c1a2f7fcfcbff/apps/server/src/orchestration-v2/Adapters/CodexAdapterV2.ts#L2242-L2266
[turn]: https://github.com/pingdotgg/t3code/blob/64fe9a63cd58b36bf61ef950796c1a2f7fcfcbff/apps/server/src/orchestration-v2/Adapters/CodexAdapterV2.ts#L8951-L8955
[claude]: https://github.com/pingdotgg/t3code/blob/64fe9a63cd58b36bf61ef950796c1a2f7fcfcbff/apps/server/src/orchestration-v2/Adapters/ClaudeAdapterV2.ts#L67-L83
[query]: https://github.com/pingdotgg/t3code/blob/64fe9a63cd58b36bf61ef950796c1a2f7fcfcbff/apps/server/src/orchestration-v2/Adapters/ClaudeAdapterV2.ts#L2107-L2116
[opencode]: https://github.com/pingdotgg/t3code/blob/64fe9a63cd58b36bf61ef950796c1a2f7fcfcbff/docs/user/providers-opencode.md#L12-L16
[prompt]: https://github.com/pingdotgg/t3code/blob/64fe9a63cd58b36bf61ef950796c1a2f7fcfcbff/packages/provider-opencode/src/server/v2/adapter.ts#L5241-L5254
[pi]: https://github.com/pingdotgg/t3code/blob/64fe9a63cd58b36bf61ef950796c1a2f7fcfcbff/packages/provider-pi/src/settings.ts#L24-L29
[record]: https://github.com/pingdotgg/t3code/blob/64fe9a63cd58b36bf61ef950796c1a2f7fcfcbff/packages/provider-pi/src/server/adapter.ts#L4129-L4139
[cursor]: https://github.com/pingdotgg/t3code/blob/64fe9a63cd58b36bf61ef950796c1a2f7fcfcbff/docs/user/cursor.md#L1-L3
[grok]: https://github.com/pingdotgg/t3code/blob/64fe9a63cd58b36bf61ef950796c1a2f7fcfcbff/docs/user/providers-grok.md#L1-L3
[muse]: https://github.com/pingdotgg/t3code/blob/64fe9a63cd58b36bf61ef950796c1a2f7fcfcbff/packages/provider-muse/src/server/sdk.ts#L148-L184
[agy]: https://github.com/pingdotgg/t3code/blob/64fe9a63cd58b36bf61ef950796c1a2f7fcfcbff/docs/user/providers-antigravity.md#L1-L3
[kiro]: https://github.com/pingdotgg/t3code/blob/64fe9a63cd58b36bf61ef950796c1a2f7fcfcbff/packages/provider-kiro/src/server/acpSupport.ts#L29-L29
[fx]: https://github.com/pingdotgg/t3code/blob/64fe9a63cd58b36bf61ef950796c1a2f7fcfcbff/packages/provider-fx/src/server/acpSupport.ts#L359-L370
[acp]: https://github.com/pingdotgg/t3code/blob/64fe9a63cd58b36bf61ef950796c1a2f7fcfcbff/docs/user/providers-acp.md#L1-L10
[outside]: https://github.com/pingdotgg/t3code/blob/64fe9a63cd58b36bf61ef950796c1a2f7fcfcbff/docs/user/outside-agents.md#L27-L41
[cli]: https://github.com/pingdotgg/t3code/blob/64fe9a63cd58b36bf61ef950796c1a2f7fcfcbff/docs/user/outside-agents.md#L43-L58
