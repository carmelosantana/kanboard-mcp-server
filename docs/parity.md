# Parity with the Go server

`bash McpServer/scripts/parity.sh` compares the plugin with the Go `kanboard-mcp` server on a throwaway
Kanboard (set `KB_IMAGE` to select a local image, default v1.2.49) on loopback port 8195, torn down on exit.

- **Scope:** 157 tools on the compact routes. Set `PARITY_GO=1` to send the original names and arguments to `/mcp/go` and `/mcp/go-admin`, including 18 more tools. Deletions require confirmation on both profiles. Chat is tested separately.
- **Fixture:** `scripts/parity-seed.php` seeds it. The ids are listed under `fixture` in `scripts/parity-cases.json`.
- **Same user on both sides:** the Go server runs in `user_token` mode with the caller's personal token. The plugin is called over HTTP with the same token: `/mcp` for the agents, `/mcp/admin` for the admin.
- **Fresh copy for every call:** before each call the seeded data dir is restored, so write and destructive cases never see each other's effects.
- **Write cases** also dump the database after each side's call and compare it row by row.
- **Normalising:** both results go through the plugin's scrub rules. Unix times, date strings and random upload paths are masked. Ids are compared as they are, because both sides start from the same restored database.
- **Error replies:** when both sides fail, the case matches. The error text may differ (see below).

## Linux results, 2026-12-16

On Kanboard 1.2.58 with Go checkout `f5eb01a`, the compact routes matched 157/157
tools across 189 cases. The Go routes matched 175/175 across 207 cases. Each count
includes 14 recorded differences. The comparison treats two errors as equivalent,
including LDAP creation without a configured directory. It compares the ID in the
Go test-task reply and all database changes. The plugin uses normal task permissions.
This is workflow coverage, not byte-for-byte equality.

Regenerate the catalog from a reviewed Go checkout with
`bash scripts/capture-go.sh > Tools/go-tools.json` (Node 22.18+, Go and jq).
The catalog carries schemas and the mapping maintained in `scripts/go-catalog.ts`.
It ships with the runtime, even when release packaging excludes documentation.

## Intended differences

| Go tool (case) | Plugin behaviour | Go behaviour |
| --- | --- | --- |
| every denied call | Bare `Access denied` | Kanboard's `HTTP 403 Forbidden` with a troubleshooting paragraph, or Go's own RBAC text naming the user and roles |
| `get_task` (out-of-range id), and any `*_id` outside 32-bit INTEGER | Denied before Kanboard runs, the same as a missing record | Passed through. On SQLite it ends in a 403. On MySQL or Postgres it would raise an SQL error |
| `create_agent` | `user_write agent_create` throws away the issued token and returns how to make a personal token | Returns the token and writes a local agent profile file |
| `get_version` | Folded into `whoami` as `kanboard_version`. Compared on that field, which matches | A bare version string |
| `get_projects` (agent) | `project_read list` returns the projects the caller can see | Calls `getAllProjects`, which Kanboard refuses below app-manager |
| `get_overdue_tasks` (agent) | `task_read overdue` gathers overdue tasks from the caller's projects. The admin endpoint calls `getOverdueTasks` | Calls `getOverdueTasks`, which Kanboard refuses to non-admins |
| `has_subtask_timer`, `get_subtask_time_spent` (no `user_id`) | `user_id` defaults to the caller | Sends no `user_id`, and Kanboard answers Invalid params |
| `set_subtask_start_time`, `set_subtask_end_time` (no `user_id`) | The timer always belongs to the caller | Sends no `user_id`, and Kanboard answers Invalid params. With `user_id` it matches |
| `move_task_to_project`, `duplicate_task_to_project` (source the caller cannot write) | Denied: `transfer` and `copy` also authorize the source project | Kanboard checks only the destination, so a member of Alpha could pull or copy a task out of Beta, a project they cannot see |
| `get_external_task_link_by_id` (wrong task) | Refused when the link is not on the supplied `task_id` | Returns another task's link |
| `update_task_link` (wrong task) | `Access denied` when the link is not on the supplied `task_id` | Rewrites a link of Alpha by naming a task in Beta |
| `remove_project_file` (wrong project) | `Access denied` when the file is not in the supplied `project_id` | Deletes a file of Alpha by naming Beta |
| `create_comment` | JSON `{id, cite}` | The text `<id>\ncite: #<task> c<id>`. The database effect is the same |
| `create_tag` (string color) | Takes Kanboard's string color ids such as `green` | Reads `color_id` as a number, so the color is dropped |
| `update_swimlane` (no name) | Keeps the current name | Sends an empty name, and Kanboard refuses the update (`false`) |
| `remove_swimlane` (swimlane holds a task) | A procedure answering `false` becomes a tool error (`removeSwimlane returned false`) | Returns the text `false` as a success |
| `download_project_file`, `download_task_file` | File metadata plus `base64`, capped at `mcpserver_max_file_bytes`. Compared on `base64`, which matches | The bare base64 string |
| any row with credentials | The scrub removes `password`, `api_access_token`, `twofactor_secret`, and user and project `token`s | Returned as Kanboard sends them. The run scrubs both sides, so these never count as differences |
| `artifact` action `remove` | Moved to `delete` with `kind: artifact` and `confirm_id`, so every destructive action lives in `delete` (branch review). No parity case removes an artifact | `artifact` with `action: remove` |
| `create_task` with `creator_id` | `creator_id` is not accepted; the caller is always the creator | Any assignable user could be named as creator |
| `release_paths` (another agent's lease) | Only the holder or an app admin can release a lease | A person (`CHAT_HUMANS`) releases anyone's lease |
| `reserve_paths` | `repo` is required: the server cannot see the client's checkout, so a global lease names a repo such as `global` | Go derives `repo` from its own working directory, or sends none with `global: true` |
| `reserve_paths` (`ttl_s` <= 0) | `LeaseModel` throws, a tool error | Node also refuses (400). Only the error text differs |
| `reserve_paths` (`project_id`) | Required: each lease belongs to a project, reserving needs post rights there, at most 3600 s and 20 live leases per holder; an overlap in another project answers only `held in another project` | Go and Node leases are global, up to 14400 s, with no holder limit |
| `list_leases` (`chat_read leases`) | Only leases in projects the caller can view; optional `project_id` filter | Go and Node list every live lease |
| `release_paths` | The holder (while it can view the lease's project) or an app admin | Only the holder |
| leases | Ended leases are kept (released or expired rows stay in `agentchat_leases`) | Node deletes leases that ended over 7 days ago on each reserve |
| chat timestamps | ISO 8601 UTC with milliseconds, formatted in the tool layer from AgentChat's Unix seconds | ISO 8601 UTC with milliseconds. The same shape |
| `send_message` | Project rooms only (`room: "project:<id>"`); names in `to` are @mentioned in the body, since AgentChat rings @mentions; an agent must pass `sender_session` holding its parent slot. Answers `{id, room, rang}` | Also DMs and the team room, `to` is stored beside the body; also answers `held`, `tasks`, `throttled`, `duplicate`. `target_session` and `task: false` have no plugin equivalent |
| `read_room` | `chat_read room` | The same previews, `next_before` and `id` lookup |
| `release_paths`, `claim_project` | JSON results (`{released: id}`, `{project_id, primary, parent}`) | The text `done` (HTTP 204), or Node's `{project: {...}}` |

## Packaged setup and chat

From the plugin checkout, run the following with an existing local Kanboard Alpine image,
Docker, Node, Playwright, PHP with curl, unzip and the sibling plugins Agents, AgentChat,
Broadside and TimeReport. Set `PLUGINS` to a different suite root if needed.
The script mounts the unpacked release, creates a fresh SQLite database in container
memory, starts four PHP workers, checks the schema, runs the browser and HTTP tests,
then checks database integrity and removes the container. Set `SHOTS` to an existing
directory for masked WebP screenshots with ImageMagick.

```sh
KB_IMAGE=kb-polish-kanboard:1.2.58 bash Test/e2e/packaged.sh /absolute/path/to/release.zip
```

The seven chat names run through AgentChat with two fixture agents. The test covers
parent claims, project access, mentions, inbox delivery, room paging, unsupported
session delivery and lease conflicts. The 21 historical Node comparison cases remain
excluded from the Go parity totals. The legacy overseer and its wake hooks are separate.
Never run these fixtures on a live board or mount a host SQLite directory into this stack.

## Go-side quirks the cases work around

These are not plugin differences. The cases send what the Go handler actually reads:

- `get_ext_link_provider_deps`: the schema advertises `provider`, but the handler reads `provider_name`.
- `get_categories`, `create_column`, `create_category`: the schema advertises a numeric `project_id`, but the handler requires a string.
- `assign_user_to_project`, `get_columns`: `project_id` is a string. The plugin's hot `get_columns` keeps the Go schema.
