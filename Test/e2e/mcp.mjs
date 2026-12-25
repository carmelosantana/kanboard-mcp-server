// The provider contract, called over HTTP. Started by mcp.sh with a file of tokens for a throwaway Kanboard.
import {readFileSync} from 'node:fs';
import {setTimeout as wait} from 'node:timers/promises';
import assert from 'node:assert/strict';

const tokens = JSON.parse(readFileSync(process.argv[2], 'utf8'));
const project_id = tokens.project;
const origin = 'http://127.0.0.1:' + Number(process.env.MCP_TEST_PORT);
let calls = 0;

async function rpc(as, method, params = {}, path = '') {
    ++calls;
    const res = await fetch(origin + '/mcp' + path, {
        method: 'POST', redirect: 'error', signal: AbortSignal.timeout(20000),
        headers: {'Content-Type': 'application/json', Authorization: 'Bearer ' + tokens[as]},
        body: JSON.stringify({jsonrpc: '2.0', id: 1, method, params})
    });
    assert.equal(res.status, 200, method + ' HTTP ' + res.status);
    return res.json();
}
async function list(as, path = '') {
    const {result} = await rpc(as, 'tools/list', {}, path);
    return Object.fromEntries(result.tools.map(tool => [tool.name, tool]));
}
async function call(as, name, args, path = '') {
    const {result, error} = await rpc(as, 'tools/call', {name, arguments: args}, path);
    if (error) return {error: error.message, code: error.code};
    const text = result.content[0].text;
    return result.isError ? {error: text, code: result.structuredContent?.code} : {value: JSON.parse(text)};
}
// Packet's other tools change with its releases, so only packet_forms is expected by name.
const provided = tools => Object.keys(tools).filter(name => /^(mcplive|mcprefused)_|^packet_forms$/.test(name));

// What each credential sees.
const member = await list('member');
assert.deepEqual(provided(member).sort(), ['mcplive_private', 'mcplive_removal', 'mcplive_reports', 'mcplive_runs', 'packet_forms']);
assert.deepEqual(provided(await list('reader')).sort(), ['mcplive_reports', 'packet_forms']);
assert.deepEqual(provided(await list('admin', '/admin')).sort(), ['packet_forms']);
assert.deepEqual(member.mcplive_reports.annotations, {destructiveHint: false, readOnlyHint: true, title: 'Live reports'});
assert.equal(member.mcplive_removal.annotations.destructiveHint, true);
assert.equal(member.mcplive_removal.annotations.readOnlyHint, false);
assert.deepEqual(member.mcplive_removal.inputSchema.required, ['action', 'confirm']);
assert.equal(member.mcplive_reports.inputSchema.properties.tags.maxItems, 2);
console.log('PASS tool lists: write 5, read-only 2, no fixture tool on the admin route, hidden and refused tools absent');

// Why a tool is missing.
const refusedTools = (await call('member', 'whoami', {})).value.refused_tools;
assert.deepEqual(refusedTools.map(({plugin, tool}) => [plugin, tool]).sort(), [['McpLive', 'mcplive_unsupported'], ['McpLiveRefused', null]]);
assert.equal(refusedTools.find(({tool}) => tool).reason, 'argument name: pattern is not supported on string');
console.log('PASS whoami names the refused tool and the refused plugin, and the other tools of McpLive still load');

// The read-only token.
assert.deepEqual(await call('reader', 'mcplive_reports', {action: 'list', kind: 'bug'}), {value: {kind: 'bug'}});
for (const [name, args] of [['mcplive_private', {action: 'list'}], ['mcplive_runs', {action: 'start'}],
    ['mcplive_removal', {action: 'delete', item_id: 7, confirm: '7'}]]) {
    assert.deepEqual(await call('reader', name, args), {error: 'unknown tool', code: undefined}, name);
}
console.log('PASS read-only token: the opted-in read works, 3 other tools are unknown');

// Argument limits.
const refused = [{kind: 'other'}, {days: 0}, {days: 91}, {days: '9'}, {name: 'longer'}, {tags: 'a'}, {tags: [1]}, {tags: ['a', 'b', 'c']}, {tags: []},
    {filters: {contry: 'DE'}}, {filters: {country: 'toolong'}}, {filters: {country: 1}}, {filters: ['DE']}, {limits: {}}, {limits: {total: -1}}, {limits: {total: 1, other: 1}}];
for (const args of refused) {
    assert.equal((await call('member', 'mcplive_reports', {action: 'list', ...args})).code, -32602, JSON.stringify(args));
}
const accepted = {kind: 'idea', days: 90, name: 'short', tags: ['a', 'b'], filters: {country: 'DE'}, limits: {total: 0}};
assert.deepEqual((await call('member', 'mcplive_reports', {action: 'list', ...accepted})).value, accepted);
assert.equal((await call('member', 'mcplive_reports', {action: 'list', filters: {contry: 'DE'}})).error,
    'filters.contry is not allowed. Use one of: country, device');
assert.deepEqual((await call('member', 'mcplive_reports', {action: 'list', filters: {}})).value, {filters: []});
console.log('PASS argument limits:', refused.length, 'refused with -32602, 1 accepted');

// The destructive tool.
const wrong = [{}, {confirm: '8'}, {confirm: 7}, {confirm: '07'}, {confirm: ''}];
for (const args of wrong) {
    assert.equal((await call('member', 'mcplive_removal', {action: 'delete', item_id: 7, ...args})).code, -32602, JSON.stringify(args));
}
assert.equal((await call('member', 'mcplive_reports', {action: 'state'})).value.removed, null);
assert.deepEqual((await call('member', 'mcplive_removal', {action: 'delete', item_id: 7, confirm: '7'})).value, {removed: 7});
assert.equal((await call('member', 'mcplive_reports', {action: 'state'})).value.removed, '7');
console.log('PASS destructive tool:', wrong.length, 'unconfirmed calls changed nothing, the confirmed one ran');

// Handler errors and the caller's timezone.
const fail = how => call('member', 'mcplive_reports', {action: 'fail', how});
assert.deepEqual(await fail('invalid'), {error: 'the profile does not exist', code: -32602});
assert.deepEqual(await fail('denied'), {error: 'Access denied', code: undefined});
assert.deepEqual(await fail('crash'), {error: 'tool failed', code: undefined});
assert.equal((await call('member', 'mcplive_reports', {action: 'day'})).value.day, '2026-12-19');
assert.equal((await call('outsider', 'mcplive_reports', {action: 'day'})).value.day, '2026-12-18');
console.log('PASS handler errors, and 23:30 UTC falls on the next day for a caller in Tokyo');

// After-response work: the fixture sleeps 2 s after its first closure throws.
const started = performance.now();
assert.deepEqual((await call('member', 'mcplive_runs', {action: 'start'})).value, {run_id: 1});
const replied = performance.now() - started;
assert.ok(replied < 1500, 'the reply waited for the work: ' + replied);
const state = async () => (await call('member', 'mcplive_reports', {action: 'state'})).value.run;
assert.equal(await state(), null);
let run = null;
for (let i = 0; run === null && i < 20; ++i) {
    await wait(500);
    run = await state();
}
assert.equal(run, 'done by member');
console.log('PASS after-response work: reply in', Math.round(replied), 'ms, finished after', Math.round(performance.now() - started), 'ms as the caller');

// Packet 1.2 or later, a released plugin.
assert.deepEqual((await call('member', 'packet_forms', {action: 'list', project_id})).value, []);
assert.deepEqual(await call('outsider', 'packet_forms', {action: 'list', project_id}), {error: 'Access denied', code: undefined});
assert.deepEqual((await call('member', 'packet_forms', {action: 'validate', project_id, name: 'Contact', body: 'a=b'})).value.valid, false);
const draft = (await call('admin', 'packet_admin', {
    action: 'create_draft', project_id, name: 'Contact', origin: 'https://example.org', fields: 'email|Email|email|required'
}, '/admin')).value;
assert.deepEqual((await call('admin', 'packet_details', {action: 'inspect', project_id, form_id: draft.public_id}, '/admin')).value, draft);
assert.deepEqual((await call('member', 'packet_forms', {action: 'list', project_id})).value, [{name: 'Contact', enabled: false}]);
assert.deepEqual((await call('member', 'packet_forms', {action: 'validate', project_id, name: 'Contact', body: 'email=a%40example.org'})).value,
    {valid: true, errors: []});
console.log('PASS Packet: list, validate, create_draft and inspect work, an outsider is denied');
console.log(calls, 'MCP requests');
