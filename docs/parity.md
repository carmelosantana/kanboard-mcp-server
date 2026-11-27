# Parity with the Go server

`bash McpServer/scripts/parity.sh` compares the plugin with the Go `kanboard-mcp` server on a throwaway
Kanboard v1.2.49 (127.0.0.1:8195, torn down on exit).

- **Scope:** the 157 mapped Go tools in `Test/fixtures/old-to-new.json`, less the seven chat tools, which the chat plan adds.
- **Fixture:** `scripts/parity-seed.php` seeds it. The ids are listed under `fixture` in `scripts/parity-cases.json`.
- **Same user on both sides:** the Go server runs in `user_token` mode with the caller's personal token. The plugin is called over HTTP with the same token: `/mcp` for the agents, `/mcp/admin` for the admin.
- **Fresh copy for every call:** before each call the seeded data dir is restored, so write and destructive cases never see each other's effects.
- **Write cases** also dump the database after each side's call and compare it row by row.
- **Normalising:** both results go through the plugin's scrub rules. Unix times, date strings and random upload paths are masked. Ids are compared as they are, because both sides start from the same restored database.
- **Error replies:** when both sides fail, the case matches. The error text may differ (see below).

## Result

`157/157 tools match (189 cases, 16 with recorded intended differences)`. The plugin suite passed afterwards: 120 tests, 1770 assertions.

The run found no plugin bugs. Each difference below is recorded on its case in `parity-cases.json` (`intended`) and counts as a match.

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

## Go-side quirks the cases work around

These are not plugin differences. The cases send what the Go handler actually reads:

- `get_ext_link_provider_deps`: the schema advertises `provider`, but the handler reads `provider_name`.
- `get_categories`, `create_column`, `create_category`: the schema advertises a numeric `project_id`, but the handler requires a string.
- `assign_user_to_project`, `get_columns`: `project_id` is a string. The plugin's hot `get_columns` keeps the Go schema.
