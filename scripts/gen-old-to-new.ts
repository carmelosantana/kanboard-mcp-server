// Generates Test/fixtures/old-to-new.json from docs/tools.json (the tool vote).
// Zero dependencies; run with node 22+:  node scripts/gen-old-to-new.ts > Test/fixtures/old-to-new.json
//
// Each non-deprecated Go tool maps to {tool, action}: "keep" tools keep their own name (action null);
// "fold" tools map to the grouped tool and action per the plan's registry checklist (tool names and
// action names there are frozen). The vote's own wording wins only where the plan is silent
// (chat_*, get_version). Test-only: this map is never registered as aliases.
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

type Vote = { name: string; final: 'keep' | 'fold' | 'deprecate' };

// old tool -> "tool action"
const FOLD: Record<string, string> = {
  // task
  get_tasks: 'task_read list', get_all_tasks: 'task_read list', get_task_by_reference: 'task_read by_reference',
  get_overdue_tasks: 'task_read overdue', assign_task: 'task_write assign', set_task_due_date: 'task_write set_due',
  open_task: 'task_write open', move_task_to_project: 'task_write transfer', duplicate_task_to_project: 'task_write copy',
  // subtask
  get_subtask: 'subtask_read get', has_subtask_timer: 'subtask_read timer', get_subtask_time_spent: 'subtask_read time_spent',
  set_subtask_start_time: 'subtask_write start_timer', set_subtask_end_time: 'subtask_write stop_timer',
  // comment
  update_comment: 'comment_write update',
  // link
  get_link_by_label: 'link_read by_label', get_link_by_id: 'link_read by_id', get_all_links: 'link_read types',
  get_task_link_by_id: 'link_read task_link', get_external_task_link_types: 'link_read external_types',
  get_ext_link_provider_deps: 'link_read external_deps', get_external_task_link_by_id: 'link_read external_get',
  get_all_external_task_links: 'link_read external_list',
  update_task_link: 'link_write update_task_link', create_link: 'link_write create_type', update_link: 'link_write update_type',
  create_external_task_link: 'link_write external_create', update_external_task_link: 'link_write external_update',
  // tag
  get_all_tags: 'tag_read all', get_tags_by_project: 'tag_read by_project',
  create_tag: 'tag_write create', update_tag: 'tag_write update', set_task_tags: 'tag_write set_task_tags',
  // metadata
  get_task_metadata: 'metadata_read task', get_task_metadata_by_name: 'metadata_read task_by_name',
  get_project_metadata: 'metadata_read project', get_project_metadata_by_name: 'metadata_read project_by_name',
  save_task_metadata: 'metadata_write task', save_project_metadata: 'metadata_write project',
  // file
  get_all_project_files: 'file_read project_list', get_project_file: 'file_read project_get',
  download_project_file: 'file_read project_download', get_all_task_files: 'file_read task_list',
  get_task_file: 'file_read task_get', download_task_file: 'file_read task_download',
  create_project_file: 'file_write project_upload', create_task_file: 'file_write task_upload',
  // project
  get_projects: 'project_read list', get_all_projects: 'project_read list', get_my_projects_list: 'project_read list',
  get_project_by_id: 'project_read by_id', get_project_by_name: 'project_read by_name',
  get_project_by_identifier: 'project_read by_identifier', get_project_activity: 'project_read activity',
  get_my_activity_stream: 'project_read my_activity', get_my_overdue_tasks: 'project_read my_overdue',
  get_project_user_role: 'project_read user_role', get_project_roles: 'project_read roles',
  get_project_progress: 'project_read progress', get_task_progress: 'project_read task_progress',
  get_milestone_progress: 'project_read milestone_progress', get_user_xp: 'project_read xp',
  get_xp_leaderboard: 'project_read xp_leaderboard', get_project_users: 'project_read members',
  get_assignable_users: 'project_read assignable',
  create_project: 'project_write create', create_my_private_project: 'project_write create_private',
  update_project: 'project_write update', enable_project: 'project_write enable', disable_project: 'project_write disable',
  enable_project_public_access: 'project_write public_on', disable_project_public_access: 'project_write public_off',
  add_project_user: 'project_write member_add', assign_user_to_project: 'project_write member_add',
  change_project_user_role: 'project_write member_role', add_project_group: 'project_write group_add',
  change_project_group_role: 'project_write group_role',
  // board
  get_board: 'board_read board', get_column: 'board_read column', get_categories: 'board_read categories',
  get_category: 'board_read category', get_swimlanes: 'board_read swimlanes',
  get_active_swimlanes: 'board_read active_swimlanes', get_swimlane: 'board_read swimlane',
  get_swimlane_by_name: 'board_read swimlane_by_name', get_color_list: 'board_read colors',
  get_actions: 'board_read actions', get_available_actions: 'board_read available_actions',
  get_compatible_action_events: 'board_read compatible_events',
  create_column: 'board_write column_create', update_column: 'board_write column_update',
  reorder_columns: 'board_write columns_reorder', create_category: 'board_write category_create',
  update_category: 'board_write category_update', create_swimlane: 'board_write swimlane_create',
  update_swimlane: 'board_write swimlane_update', change_swimlane_position: 'board_write swimlane_position',
  enable_swimlane: 'board_write swimlane_enable', disable_swimlane: 'board_write swimlane_disable',
  create_action: 'board_write action_create',
  // delete (destructive actions live only here; action = kind)
  delete_task: 'delete task', remove_subtask: 'delete subtask', remove_comment: 'delete comment',
  remove_task_link: 'delete task_link', remove_external_task_link: 'delete external_link', remove_link: 'delete link_type',
  remove_tag: 'delete tag', remove_task_metadata: 'delete task_metadata', remove_project_metadata: 'delete project_metadata',
  remove_task_file: 'delete task_file', remove_project_file: 'delete project_file', delete_column: 'delete column',
  delete_category: 'delete category', remove_swimlane: 'delete swimlane', remove_action: 'delete action',
  remove_project: 'delete project', remove_project_user: 'delete project_member',
  remove_project_group: 'delete project_group', remove_group: 'delete group', remove_group_member: 'delete group_member',
  // user (admin)
  get_users: 'user_read list', get_user: 'user_read get', get_user_by_name: 'user_read by_name', get_agents: 'user_read agents',
  get_all_groups: 'user_read groups', get_group: 'user_read group', get_member_groups: 'user_read member_groups',
  get_group_members: 'user_read group_members', get_application_roles: 'user_read app_roles',
  create_user: 'user_write create', update_user: 'user_write update', enable_user: 'user_write enable',
  disable_user: 'user_write disable', create_agent: 'user_write agent_create', disable_agent: 'user_write agent_disable',
  create_group: 'user_write group_create', update_group: 'user_write group_update',
  add_group_member: 'user_write group_member_add',
  // chat (names from the vote; the chat plan owns the final actions)
  reserve_paths: 'chat_write reserve_paths', release_paths: 'chat_write release_paths',
  claim_project: 'chat_write claim_project', list_leases: 'chat_read list_leases', read_room: 'chat_read room_history',
  // system (vote only; the plan has no system tool)
  get_version: 'system_read version',
};

const here = dirname(fileURLToPath(import.meta.url));
const votes: Vote[] = JSON.parse(readFileSync(join(here, '..', 'docs', 'tools.json'), 'utf8'));
const out: { tool: string; action: string | null; old: string }[] = [];
const problems: string[] = [];
const seen = new Set<string>();
const names = new Set(votes.map((v) => v.name));

for (const v of votes) {
  if (v.final === 'deprecate') {
    if (v.name in FOLD) problems.push(`deprecated tool has a mapping: ${v.name}`);
    continue;
  }
  let tool: string, action: string | null;
  if (v.final === 'keep') [tool, action] = [v.name, null];
  else if (FOLD[v.name]) [tool, action] = FOLD[v.name].split(' ') as [string, string];
  else { problems.push(`no replacement for ${v.name}`); continue; }
  const key = `${tool}/${action}`;
  if (action !== null && seen.has(key)) problems.push(`two old tools map to ${key} (ok only for deliberate merges): ${v.name}`);
  seen.add(key);
  out.push({ old: v.name, tool, action });
}
for (const k of Object.keys(FOLD)) if (!names.has(k)) problems.push(`mapping for unknown tool ${k}`);
if (problems.length) console.error(problems.join('\n'));
process.stdout.write(JSON.stringify(out, null, 2) + '\n');
