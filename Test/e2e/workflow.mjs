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
const counts = {'':48, '/core':22, '/admin':52, '/go-admin':182, '/go':155};
const listed = {};
for (const path of Object.keys(counts)) {
    const admin = path.endsWith('admin');
    const {tools, resultType, cacheScope, ttlMs} = await rpc(admin ? 'admin' : 'agent', path, 'tools/list', {},
        {'MCP-Protocol-Version':version, 'Mcp-Method':'tools/list'});
    assert.equal(resultType, 'complete');
    if (path === '') assert.deepEqual(tools, legacy.tools);
    assert.equal(cacheScope, 'private');
    assert.equal(ttlMs, 0);
    listed[path] = tools.length;
    assert.equal(tools.some(t => t.name === 'packet_forms'), path === '' || path === '/admin');
    assert.equal(tools.some(t => t.name === 'packet_admin'), path === '/admin');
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
assert.deepEqual(listed, counts);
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

// The trusted client holds fixture credentials. These functions exercise the grouped workflow.
async function grouped(as, name, args = {}, denied = false) {
    const result = await rpc(as, as === 'admin' ? '/admin' : '', 'tools/call', {name, arguments:args});
    if (denied) {
        assert.equal(result.isError, true, name);
        return;
    }
    assert.ok(!result.isError, name + ' ' + result.content[0].text.slice(0, 120));
    return JSON.parse(result.content[0].text);
}

const project_id = 1;
const intake = {project_id, name:'Packet preview'};
const draft = await grouped('admin','packet_admin',{
    ...intake, action:'create_draft', origin:'https://fixture.example',
    fields:'email|Email|email|required\nmessage|Message|textarea|required'
});
assert.equal(draft.enabled, false);
assert.deepEqual(await grouped('admin','packet_details',{project_id,action:'inspect',form_id:draft.public_id}), draft);
await grouped('agent','packet_details',{project_id,action:'inspect',form_id:draft.public_id},true);
await grouped('agent2','packet_forms',{project_id:2,action:'list'},true);
assert.deepEqual(await grouped('agent','packet_forms',{project_id,action:'list'}),[{name:intake.name,enabled:false}]);
const preview = body => grouped('agent','packet_forms',{...intake,action:'validate',body});
const submission = 'email=test%40example.org&message=Website+fixture';
assert.equal((await preview('email=bad')).errors.email,'invalid');
assert.equal((await preview(submission)).valid,true);
const received = async () => (await grouped('agent','task_read',{project_id,action:'list'})).filter(t => t.title === intake.name);
assert.equal((await received()).length,0);

const {chromium} = (await import('node:module')).createRequire(import.meta.url)(process.env.PLAYWRIGHT || 'playwright');
const browser = await chromium.launch();
try {
    const page = await browser.newPage();
    page.setDefaultTimeout(8000);
    await page.goto(origin);
    await page.locator('[name=username]').fill('admin');
    await page.locator('[name=password]').fill('admin');
    await page.getByRole('button',{name:'Sign in'}).click();
    await page.goto(origin + '/?controller=ConfigController&action=index');
    await page.getByRole('link',{name:'Packet',exact:true}).click();
    await page.getByRole('link',{name:intake.name,exact:true}).click();
    const url = new URL(await page.locator('#packet-action').inputValue(),origin);
    assert.equal(url.origin,origin);
    const post = async body => (await fetch(url,{method:'POST',redirect:'error',body,
        headers:{Origin:draft.origin,Accept:'application/json','Content-Type':'application/x-www-form-urlencoded'}})).status;
    assert.equal(await post(submission),404);
    await page.locator('#packet-enabled').check();
    await page.getByRole('button',{name:'Save form'}).click();
    assert.equal(await post('email=bad'),422);
    assert.equal(await post(submission),202);
    const tasks = await received();
    assert.equal(tasks.length,1);
    assert.equal(Number(tasks[0].column_id),draft.column_id);
    assert.match(tasks[0].description,/Website fixture/);
    console.log('PASS Packet discovery, permissions, draft, validation, UI enable, 404/422/202 and one routed task');
} finally {
    await browser.close();
}

const boardName = 'Harness board';
const board = Number(await grouped('admin','project_write',{action:'create',name:boardName,identifier:'HARNESS'}));
assert.ok(board > 0);
const columns = await grouped('admin','get_columns',{project_id:String(board)});
const ready = Number(columns.find(c => c.title === 'Ready').id);
const ideas = Number(await grouped('admin','board_write',{action:'column_create',project_id:board,title:'Ideas'}));
await grouped('admin','board_write',{action:'columns_reorder',project_id:board,column_id:ideas,position:1});
await grouped('admin','tag_write',{action:'create',project_id:board,tag:'blocked'});
const uid = Number((await grouped('agent','whoami')).user.id);
await grouped('admin','project_write',{action:'member_add',project_id:board,user_id:uid,role:'project-manager'});
const seed = async () => {
    for (const status_id of [1,0]) {
        for (const task of await grouped('agent','task_read',{action:'list',project_id:board,status_id})) {
            const metadata = await grouped('agent','metadata_read',{action:'task',task_id:Number(task.id)});
            if (metadata.seed_source === 'fixture') return Number(task.id);
        }
    }
    const task_id = Number(await grouped('agent','create_task',{project_name:boardName,title:'Plan',column_id:ready,owner_id:uid}));
    await grouped('agent','metadata_write',{action:'task',task_id,values:{seed_source:'fixture'}});
    await grouped('agent','create_subtask',{task_id,title:'Task 1: Check form',user_id:uid});
    return task_id;
};
const seeded = await seed();
assert.equal(await seed(),seeded);
await grouped('agent','close_task',{task_id:seeded});
assert.equal(await seed(),seeded);
assert.equal((await grouped('agent','get_all_subtasks',{task_id:seeded})).subtasks.length,1);
console.log('PASS grouped board setup, plan metadata and open/closed reseeding');
