// Run only on a fresh local instance seeded by scripts/parity-seed.php, with AgentChat.
import {readFileSync} from 'node:fs';
import assert from 'node:assert/strict';
const {users} = JSON.parse(readFileSync(process.argv[2], 'utf8'));
assert.equal(users.agent.username, 'parity.claude');
const origin = 'http://127.0.0.1:' + Number(process.env.MCP_TEST_PORT || 8197);
async function rpc(as, path, method, params = {}, headers = {}, status = 200) {
    const {username, token} = users[as];
    const res = await fetch(origin + '/mcp' + path, {
        method: 'POST', redirect: 'error', signal: AbortSignal.timeout(20000),
        headers: {'Content-Type':'application/json', Authorization:'Bearer ' + username + ':' + token, ...headers},
        body: JSON.stringify({jsonrpc:'2.0', id:1, method, params})
    });
    assert.equal(res.status, status, method + ' ' + path + ' HTTP ' + res.status);
    if (status === 403) return;
    const msg = await res.json();
    if (status === 400) return msg.error;
    assert.ok(msg.result, params.name + ' ' + msg.error?.message);
    return msg.result;
}
async function call(as, name, args = {}, expectedError = null) {
    const result = await rpc(as, '/go', 'tools/call', {name, arguments:args});
    const value = result.content[0].text;
    if (expectedError) {
        assert.ok(result.isError, name);
        assert.match(value, expectedError);
        return;
    }
    assert.ok(!result.isError, name + ': ' + value);
    return JSON.parse(value);
}
const discover = await rpc('agent', '', 'server/discover');
assert.equal(discover.cacheScope, 'private');
assert.equal(discover.ttlMs, 300000);
assert.equal((await rpc('agent', '', 'ping', {}, {'MCP-Protocol-Version':'1900-01-01'}, 400)).code, -32022);
assert.equal((await rpc('agent', '', 'initialize', {protocolVersion:'2025-06-18'})).protocolVersion, '2025-06-18');
const version = '2026-07-28';
const legacy = await rpc('agent', '', 'tools/list', {}, {'MCP-Protocol-Version':'2025-11-25'});
assert.deepEqual(Object.keys(legacy), ['tools']);
for (const [path, expected] of [['',45], ['/core',22], ['/admin',47], ['/go-admin',182], ['/go',155]]) {
    const admin = path.endsWith('admin');
    const {tools, resultType, cacheScope, ttlMs} = await rpc(admin ? 'admin' : 'agent', path, 'tools/list', {},
        {'MCP-Protocol-Version':version, 'Mcp-Method':'tools/list'});
    assert.equal(resultType, 'complete');
    if (path === '') assert.deepEqual(tools, legacy.tools);
    assert.equal(cacheScope, 'private');
    assert.equal(ttlMs, 0);
    assert.equal(tools.length, expected, path);
    assert.ok(tools.every(tool => !tool._meta?.['anthropic/alwaysLoad']));
    if (path === '/go') {
        // Simulate a host selecting just one definition and returning a bounded result.
        const reads = tools.filter(t => t.annotations?.readOnlyHint && t.name.endsWith('_subtasks'));
        assert.deepEqual(reads.map(t => t.name), ['get_all_subtasks']);
        assert.deepEqual(reads[0].inputSchema.required, ['task_id']);
        const {subtasks} = await call('agent', reads[0].name, {task_id:1});
        assert.equal(subtasks.length, 2);
        console.log('PASS catalog lookup and call, 1 selected schema, 2 subtasks');
    }
    if (admin) await rpc('agent', path, 'tools/list', {}, {}, 403);
    console.log('/mcp' + path, tools.length, 'tools,', Buffer.byteLength(JSON.stringify(tools)), 'catalog bytes');
}
for (const as of ['agent','agent2']) {
    await call(as, 'claim_project', {project_id:1, session:as});
}
await call('agent', 'claim_project', {project_id:1, session:'another'}, /held|parent|slot|session/i);
await call('agent2', 'claim_project', {project_id:2, session:'agent2'}, /access|project/i);
const room = 'project:1';
const message = {room, body:'Setup check', sender_session:'agent'};
await call('agent', 'send_message', {...message, target_session:'private'}, /session delivery/);
await call('agent', 'send_message', {...message, task:false}, /session delivery/);
const first = await call('agent', 'send_message', message);
await call('agent', 'send_message', {room, body:'No session'}, /sender_session/);
const last = await call('agent', 'send_message', {...message, to:['parity.codex']});
assert.ok(last.rang.includes('parity.codex'));
await call('agent2', 'send_message', {...message, room:'project:2'}, /access/i);
assert.ok((await call('agent2','read_inbox',{session:'agent2',ack:false})).messages.length > 0);
assert.equal((await call('agent2','read_inbox',{ack:false})).messages.length, 0);
assert.ok((await call('agent2','read_room',{room})).messages.length >= 2);
assert.equal((await call('agent2','read_room',{room,limit:1,before:last.id})).messages[0].id, first.id);
assert.equal((await call('agent2','read_room',{room,id:first.id})).body, message.body);
await call('agent2','read_room',{room:'project:2'},/access/i);
const path = {project_id:1, repo:'fixture', paths:['src/example.js']};
const {lease} = await call('agent','reserve_paths',path);
assert.ok((await call('agent','reserve_paths',path)).existing);
await call('agent2','reserve_paths',path,/leased/);
await call('agent','reserve_paths',{...path,ttl_s:0},/ttl_s/);
assert.ok((await call('agent2','list_leases')).leases.some(l => l.id === lease.id));
await call('agent2','release_paths',{id:lease.id},/held/);
await call('agent','release_paths',{id:lease.id});
console.log('PASS discovery, protocol, admin restriction and all 7 AgentChat names');
for (let i=0; i<20; ++i) {
    const task_id = await call('agent','create_task',{project_name:'Parity Alpha',title:'Claim ' + i});
    const results = await Promise.all(['agent','agent2'].map((as, j) => rpc(as, '/go', 'tools/call', {
        name:'assign_task', arguments:{task_id,user_id:j+3}
    })));
    assert.equal(results.filter(r => !r.isError && r.content[0].text === 'true').length, 1);
    assert.equal(results.filter(r => r.isError && r.content[0].text.startsWith('Conflict:')).length, 1);
    const user_id = results[0].isError ? 3 : 4;
    assert.equal(await call(user_id === 3 ? 'agent' : 'agent2', 'assign_task', {task_id,user_id,force:true}), true);
}
for (let i=0; i<25; ++i) {
    await Promise.all(Array.from({length:4}, async () => assert.equal(Number((await call('agent','get_task',{task_id:1})).id), 1)));
}
console.log('PASS 20 claim races with one winner each, 20 forced reassignments, 100 reads');
