// Started by machines.sh. Alice connects two machines with kb-key, renews, edits and revokes; everything a key must not
// do is tried over HTTP; and no key or code may show up in a log, an audit row or a process's arguments.
import assert from 'node:assert/strict';
import {execFileSync, spawn} from 'node:child_process';
import {existsSync, mkdirSync, readFileSync, statSync} from 'node:fs';
import {createRequire} from 'node:module';
import {join} from 'node:path';
import {createInterface} from 'node:readline';
import {fileURLToPath} from 'node:url';

const {chromium} = createRequire(import.meta.url)(process.env.PLAYWRIGHT || 'playwright');
const origin = 'http://127.0.0.1:' + Number(process.env.MCP_TEST_PORT);
const container = process.env.MCP_TEST_CONTAINER;
const client = fileURLToPath(new URL('../../client/kb-key.mjs', import.meta.url));
const pass = text => console.log('PASS ' + text);
const secrets = new Set(), codes = new Set();

/** Runs PHP inside Kanboard and returns what it echoes as JSON. */
const php = code => JSON.parse(execFileSync('docker', ['exec', '-i', '-u', 'nginx', container, 'php'],
    {input: `<?php require '/var/www/app/app/common.php'; $db = $container['db']; echo json_encode((function () use ($container, $db) { ${code} })());`}).toString() || 'null');
const log = () => execFileSync('docker', ['logs', container], {stdio: ['ignore', 'pipe', 'pipe'], maxBuffer: 1 << 28}).toString()
    + execFileSync('sh', ['-c', `docker logs ${container} 2>&1 >/dev/null`], {maxBuffer: 1 << 28}).toString();
const failures = () => (log().match(/authentication failure/g) ?? []).length;

// ── kb-key ──────────────────────────────────────────────────────────────────────────────────────────────────────────
const home = name => join(process.env.MCP_TEST_WORK, name);
const start = (machine, args) => {
    mkdirSync(home(machine), {recursive: true});
    return spawn(process.execPath, [client, ...args], {env: {HOME: home(machine), PATH: process.env.PATH}, stdio: ['pipe', 'pipe', 'pipe']});
};
/** Runs one command to its end. `code` is typed at the prompt. */
function kbKey(machine, args, code = '') {
    const child = start(machine, args);
    let out = '', err = '';
    child.stdout.on('data', chunk => { out += chunk; });
    child.stderr.on('data', chunk => { err += chunk; });
    child.stdin.on('error', () => {});
    child.stdin.end(code + '\n');
    return new Promise(done => child.on('close', exit => done({exit, out, err})));
}
function key(machine) {
    const file = join(home(machine), '.config/kanboard/machine.json');
    assert.equal(statSync(file).mode & 0o777, 0o600);
    const text = JSON.parse(readFileSync(file, 'utf8')).key;
    secrets.add(text.split('_')[2]);
    return text;
}
/** An open MCP session through kb-key, as an MCP client holds it. */
function session(machine, agent) {
    const child = start(machine, ['mcp', agent]), waiting = new Map();
    let id = 0;
    createInterface({input: child.stdout}).on('line', line => {
        const answer = JSON.parse(line);
        waiting.get(answer.id)?.(answer);
        waiting.delete(answer.id);
    });
    const send = (method, params = {}) => new Promise(done => {
        waiting.set(++id, done);
        child.stdin.write(JSON.stringify({jsonrpc: '2.0', id, method, params}) + '\n');
    });
    const call = async (name, args = {}) => read(await send('tools/call', {name, arguments: args}));
    return {child, send, call, close: () => child.stdin.end()};
}
function read({result, error}) {
    if (error) return {error: error.message};
    const text = result.content[0].text;
    return result.isError ? {error: text} : {value: JSON.parse(text)};
}
/** One call straight over HTTP, as `agent` with a machine key. */
async function direct(agent, secret, name = 'whoami', args = {}, path = '/mcp') {
    const res = await fetch(origin + path, {
        method: 'POST', redirect: 'manual', headers: {'Content-Type': 'application/json', Authorization: `Bearer ${agent}:${secret}`},
        body: JSON.stringify({jsonrpc: '2.0', id: 1, method: 'tools/call', params: {name, arguments: args}}),
    });
    const text = await res.text();
    return {status: res.status, text, ...(res.status === 200 ? read(JSON.parse(text)) : {})};
}

// ── Kanboard ────────────────────────────────────────────────────────────────────────────────────────────────────────
const seed = php(`
    $container['configModel']->save(['application_url' => '${origin}/']);
    $users = $container['userModel'];
    $alice = $users->create(['username' => 'alice', 'password' => 'alice-test', 'name' => 'Alice']);
    $bob = $users->create(['username' => 'bob', 'password' => 'bob-test', 'name' => 'Bob']);
    $agents = new Kanboard\\Plugin\\Agents\\Model\\AgentProvisioner($container);
    foreach ([[$alice, 'codex'], [$alice, 'claude'], [$alice, 'spare'], [1, 'codex']] as [$owner, $kind]) $agents->create($owner, $kind, '', false);
    $db->table('users')->update(['theme' => 'auto']); // Follows the browser, so the dark pictures are dark.
    $project = $container['projectModel']->create(['name' => 'Live'], $alice, true);
    $ids = [];
    foreach ($db->table('users')->columns('id', 'username')->findAll() as $user) {
        $ids[$user['username']] = (int) $user['id'];
        if (str_starts_with($user['username'], 'alice.')) $container['projectUserRoleModel']->addUser($project, $user['id'], 'project-member');
    }
    return ['ids' => $ids, 'task' => $container['taskCreationModel']->create(['title' => 'Ship it', 'project_id' => $project])];`);
const [codex, claude, spare] = ['alice.codex', 'alice.claude', 'alice.spare'];
for (const name of [codex, claude, spare, 'admin.codex']) assert.ok(seed.ids[name], name);
const set = (user, values) => php(`return $db->table('users')->eq('username', '${user}')->update(${values});`);

const browser = await chromium.launch();
const errors = [];
async function signIn(username, password) {
    const context = await browser.newContext({viewport: {width: 1280, height: 800}, reducedMotion: 'reduce'});
    const page = await context.newPage();
    page.setDefaultTimeout(8000);
    page.on('pageerror', error => errors.push(error.message));
    // The two forms this script fills in wrong answer 422.
    page.on('console', message => message.type() === 'error' && !message.text().includes('status of 422') && errors.push(message.text()));
    await page.goto(origin);
    await page.locator('[name=username]').fill(username);
    await page.locator('[name=password]').fill(password);
    await page.getByRole('button', {name: 'Sign in'}).click();
    await page.waitForURL(url => !url.href.includes('login'));
    return page;
}
/** Text under WCAG AA and controls without a name, inside the plugin's part of the page. */
const audit = () => {
    const cv = document.createElement('canvas').getContext('2d', {willReadFrequently: true}), found = new Set();
    const rgba = c => { cv.clearRect(0, 0, 1, 1); cv.fillStyle = c; cv.fillRect(0, 0, 1, 1); const d = cv.getImageData(0, 0, 1, 1).data; return [d[0], d[1], d[2], d[3] / 255]; };
    const over = (a, b) => [0, 1, 2].map(i => a[i] * a[3] + b[i] * (1 - a[3])).concat(1);
    const lum = c => { const f = c.slice(0, 3).map(v => (v /= 255) <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4); return 0.2126 * f[0] + 0.7152 * f[1] + 0.0722 * f[2]; };
    const root = document.querySelector('.mcp-lead')?.parentElement;
    if (!root) return [];
    const walk = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
    while (walk.nextNode()) {
        const text = walk.currentNode.textContent.trim(), el = walk.currentNode.parentElement;
        if (!text || !el.checkVisibility() || el.closest('script,style,[disabled],.btn')) continue;
        const chain = [];
        for (let n = el; n; n = n.parentElement) chain.push(rgba(getComputedStyle(n).backgroundColor));
        const back = chain.reduceRight((b, c) => over(c, b), [255, 255, 255, 1]);
        const [a, b] = [lum(over(rgba(getComputedStyle(el).color), back)), lum(back)];
        const ratio = (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
        if (ratio < 4.49) found.add(`contrast ${ratio.toFixed(2)}: ${text.slice(0, 40)}`);
    }
    for (const el of root.querySelectorAll('button,a[href],input:not([type=hidden]),select,summary')) {
        if (el.checkVisibility() && !(el.getAttribute('aria-label') || el.labels?.[0]?.textContent.trim() || el.textContent.trim())) found.add('no name: ' + el.outerHTML.slice(0, 80));
    }
    return [...found];
};
const problems = [];
async function matrix(page, name) {
    for (const [width, height] of [[1280, 800], [375, 812]]) {
        await page.setViewportSize({width, height});
        for (const colorScheme of ['light', 'dark']) {
            await page.emulateMedia({colorScheme, reducedMotion: 'reduce'});
            const shot = `${name}-${width}-${colorScheme}`;
            // Harbor switches in a script and fades its cards, so wait for the page's ground and then for the fades.
            await page.waitForFunction(dark => {
                const colour = [document.body, document.documentElement].map(el => getComputedStyle(el).backgroundColor).find(c => !/, 0\)$/.test(c)) ?? 'rgb(255, 255, 255)';
                return dark === (colour.match(/\d+/g).slice(0, 3).reduce((sum, part) => sum + Number(part), 0) < 384);
            }, colorScheme === 'dark').catch(() => problems.push(`${shot}: not ${colorScheme}`));
            await page.evaluate(() => Promise.all(document.getAnimations().map(animation => animation.finished.catch(() => {}))));
            const wide = await page.evaluate(() => document.documentElement.scrollWidth);
            if (wide > width + 1) problems.push(`${shot}: ${wide} px wide`);
            for (const problem of await page.evaluate(audit)) problems.push(`${shot}: ${problem}`);
            if (process.env.SHOTS) await page.screenshot({path: join(process.env.SHOTS, shot + '.png'), fullPage: true});
        }
    }
    await page.emulateMedia({colorScheme: 'light', reducedMotion: 'reduce'});
    await page.setViewportSize({width: 1280, height: 800});
}
const machines = origin + '/?controller=MachineController&action=index&plugin=McpServer';
const code = async page => {
    const text = (await page.locator('#mcp-code').textContent()).trim();
    codes.add(text);
    codes.add(text.replaceAll('-', ''));
    return text;
};
const card = (page, name) => page.locator('.mcp-machine').filter({has: page.getByRole('heading', {name, exact: true})});
async function connectForm(page, name, agents, scope = 'write') {
    await page.goto(machines);
    if (await page.locator('.mcp-new > summary').count()) await page.locator('.mcp-new > summary').click();
    const form = page.locator('form[action*=create]').filter({has: page.locator('#new-name')});
    await form.getByLabel('Name').fill(name);
    for (const agent of agents) await form.getByLabel(agent).check();
    await form.getByLabel('Access').selectOption(scope);
    await form.getByRole('button', {name: 'Create setup code'}).click();
}

try {
    // ── Connect ─────────────────────────────────────────────────────────────────────────────────────────────────────
    const alice = await signIn('alice', 'alice-test');
    await alice.goto(origin + '/?controller=UserViewController&action=show&user_id=' + seed.ids.alice);
    await alice.getByRole('link', {name: 'Machines', exact: true}).first().click();
    await alice.locator('.mcp-lead').waitFor();
    await matrix(alice, 'first');
    await connectForm(alice, '', []);
    await alice.locator('[data-error=name]').waitFor();
    assert.equal(await alice.evaluate(() => document.activeElement.id), 'new-name');
    await matrix(alice, 'error');
    await alice.locator('#new-name').fill('Studio');
    await alice.getByRole('button', {name: 'Create setup code'}).click();
    await alice.locator('[data-error=agents]').waitFor();
    assert.equal(await alice.locator('#new-name').inputValue(), 'Studio', 'what was typed stays');
    await connectForm(alice, 'Studio', [codex, claude]);
    await alice.locator('#mcp-code').waitFor();
    assert.equal(await alice.evaluate(() => document.activeElement.id), 'mcp-setup-title');
    assert.match(await alice.locator('#mcp-command').textContent(), new RegExp(`kb-key(\\.mjs)? connect ${origin}`));
    assert.equal((await alice.request.get(origin + '/plugins/McpServer/client/kb-key.mjs')).status(), 200);
    await matrix(alice, 'code');
    const first = await kbKey('studio', ['connect', origin], (await code(alice)).toLowerCase());
    assert.equal(first.exit, 0, first.err);
    assert.match(first.out, /This machine is connected\.\nMachine: {2}Studio \(key \d+, read-write\)/);
    const studio = key('studio');
    assert.ok(!(first.out + first.err).includes(studio));
    assert.ok(!existsSync(join(home('studio'), '.config/kanboard/machine.pending.json')));
    await alice.locator('#mcp-progress[data-state=active]').waitFor();
    await card(alice, 'Studio').getByText('Connected', {exact: true}).first().waitFor();
    await matrix(alice, 'connected');
    pass('one setup code connects a machine, and the open page follows along');

    const again = await kbKey('other', ['connect', origin], [...codes][0]);
    assert.equal(again.exit, 1);
    assert.match(again.err, /code/i);
    const twice = await kbKey('studio', ['connect', origin]);
    assert.match(twice.err, /already connected/);
    assert.match((await kbKey('studio', ['status'])).out, /Agents: {3}alice\.claude, alice\.codex/);
    pass('a used code gives nothing, and connecting twice is refused');

    // ── Work as each agent ──────────────────────────────────────────────────────────────────────────────────────────
    const open = {[codex]: session('studio', codex), [claude]: session('studio', claude)};
    const id = Number(studio.split('_')[1]);
    for (const [agent, mcp] of Object.entries(open)) {
        const hello = await mcp.send('initialize', {protocolVersion: '2025-06-18', capabilities: {}, clientInfo: {name: 'e2e', version: '1'}});
        assert.equal(hello.result.serverInfo.name.length > 0, true);
        const who = (await mcp.call('whoami')).value;
        assert.deepEqual([who.user.username, who.credential.type, who.credential.id], [agent, 'machine', id]);
        assert.ok((await mcp.call('create_comment', {task_id: seed.task, content: 'From ' + agent})).value.id);
        const args = readFileSync(`/proc/${mcp.child.pid}/cmdline`, 'utf8') + readFileSync(`/proc/${mcp.child.pid}/environ`, 'utf8');
        assert.ok(!args.includes(studio.split('_')[2]), 'the key is in the process arguments or environment');
    }
    const authors = php(`return $db->table('comments')->join('users', 'id', 'user_id')->columns('users.username', 'comment')->findAll();`);
    assert.deepEqual(authors.map(row => [row.username, row.comment]).sort(), [[claude, 'From ' + claude], [codex, 'From ' + codex]]);
    pass('one key works as both agents and each comment has the right author');
    assert.equal(php(`return $db->table('plugin_schema_versions')->eq('plugin', 'mcpserver')->update(['version' => 4]);`), true);
    assert.equal((await fetch(origin + '/mcp/health')).status, 200);
    assert.equal(php(`return $db->table('plugin_schema_versions')->eq('plugin', 'mcpserver')->findOneColumn('version');`), 5);
    assert.ok((await direct(codex, studio)).value);
    pass('running the database update again changes nothing: ' + php(`return $db->getDriver()->getDatabaseVersion();`));
    const many = await Promise.all(Array.from({length: 20}, () => open[codex].call('whoami')));
    assert.deepEqual([...new Set(many.map(reply => reply.value?.user.username ?? reply.error))], [codex]);
    pass('20 overlapping calls in one session all answer');

    // ── What a key may not do ───────────────────────────────────────────────────────────────────────────────────────
    const quiet = failures();
    const refused = async (agent, what, secret = studio) => {
        for (let i = 0; i < 10; ++i) {
            const reply = await direct(agent, secret);
            assert.ok(reply.status === 401 || reply.status === 403, `${what}: HTTP ${reply.status}`);
        }
        assert.equal((await direct(claude, studio)).value.user.username, claude, `${what} locked the address out`);
    };
    await refused(spare, 'an agent that is not ticked');
    await refused('alice', 'the owner');
    await refused('admin', 'an administrator');
    await refused('admin.codex', 'an agent of someone else');
    await refused('nobody', 'an unknown name');
    set(codex, `['is_active' => 0]`);
    await refused(codex, 'a disabled agent');
    set(codex, `['is_active' => 1, 'role' => 'app-admin']`);
    await refused(codex, 'an agent promoted to administrator');
    set(codex, `['role' => 'app-user']`);
    assert.equal((await direct(codex, studio)).value.user.username, codex);
    for (const path of ['/mcp/admin', '/mcp/go-admin']) {
        const reply = await direct(codex, studio, 'whoami', {}, path);
        assert.ok(reply.status === 403 || reply.error, `${path}: HTTP ${reply.status} ${reply.text.slice(0, 200)}`);
    }
    set('alice', `['is_active' => 0]`);
    assert.equal((await direct(codex, studio)).status, 403);
    set('alice', `['is_active' => 1]`);
    php(`return $db->table('agents')->eq('agent_user_id', ${seed.ids[codex]})->update(['owner_user_id' => ${seed.ids.bob}]);`);
    assert.equal((await direct(codex, studio)).status, 403);
    php(`return $db->table('agents')->eq('agent_user_id', ${seed.ids[codex]})->update(['owner_user_id' => ${seed.ids.alice}]);`);
    assert.equal(failures(), quiet, 'a genuine key wrote a failed sign-in to the log');
    pass('71 refused calls with a genuine key: no lockout and no failed sign-in in the log');

    // ── A read-only machine ─────────────────────────────────────────────────────────────────────────────────────────
    await connectForm(alice, 'Laptop', [claude], 'read');
    const shared = await code(alice);
    const both = await Promise.all([kbKey('laptop', ['connect', origin], shared), kbKey('thief', ['connect', origin], shared)]);
    assert.deepEqual(both.map(run => run.exit).sort(), [0, 1], both.map(run => run.err).join('\n'));
    const laptopHome = both[0].exit === 0 ? 'laptop' : 'thief';
    const laptop = key(laptopHome);
    assert.ok(!existsSync(join(home(laptopHome === 'laptop' ? 'thief' : 'laptop'), '.config/kanboard/machine.json')));
    assert.ok((await direct(claude, laptop)).value);
    assert.ok((await direct(claude, laptop, 'create_comment', {task_id: seed.task, content: 'No'})).error);
    assert.equal((await direct(codex, laptop)).status, 403);
    pass('two machines using one code at once give one key, and a read-only key cannot write');

    // ── Renew while a session is open ───────────────────────────────────────────────────────────────────────────────
    const renew = async () => {
        await alice.goto(machines);
        await card(alice, 'Studio').locator('summary', {hasText: 'Renew'}).click();
        await card(alice, 'Studio').getByRole('button', {name: 'Create setup code'}).click();
        await alice.locator('#mcp-code').waitFor();
        return code(alice);
    };
    await alice.goto(machines);
    await card(alice, 'Studio').locator('summary', {hasText: 'Edit'}).click();
    await matrix(alice, 'edit');
    const renewal = await renew();
    await matrix(alice, 'renewal');
    set(codex, `['is_active' => 0]`);
    const stopped = await kbKey('studio', ['rotate'], renewal);
    set(codex, `['is_active' => 1]`);
    assert.equal(stopped.exit, 1);
    assert.match(stopped.err, /alice\.codex could not sign in: .*\nNothing on this machine changed/);
    assert.equal(key('studio'), studio);
    assert.ok((await open[codex].call('whoami')).value, 'the present key still works');
    assert.match((await kbKey('studio', ['status'])).out, /renewal is not finished/);
    const unfinished = JSON.parse(readFileSync(join(home('studio'), '.config/kanboard/machine.pending.json'), 'utf8'));
    secrets.add(unfinished.secret);
    const early = await direct(codex, `kbkey_${unfinished.id}_${unfinished.secret}`, 'get_task', {task_id: seed.task});
    assert.ok(early.status === 403 || early.error, 'an unfinished key may only call whoami');
    await alice.goto(machines);
    await matrix(alice, 'unfinished');
    const onwards = await kbKey('studio', ['rotate']);
    assert.equal(onwards.exit, 0, onwards.err);
    assert.match(onwards.err, /Continuing with the unfinished key/);
    pass('a renewal that stopped keeps the present key and continues without a new code');
    const latest = key('studio');
    assert.notEqual(latest, studio);
    assert.equal((await open[codex].call('whoami')).value.credential.id, Number(latest.split('_')[1]));
    assert.equal((await direct(codex, studio)).value.user.username, codex, 'the old key works for one more day');
    await alice.goto(machines);
    await matrix(alice, 'renewed');
    php(`return $db->table('mcpserver_machine_keys')->eq('id', ${id})->update(['expires_at' => time() - 1]);`);
    const old = await direct(codex, studio);
    assert.deepEqual([old.status, /expired/.test(old.text)], [401, true]);
    pass('a renewal reaches an open session without a restart, and the old key stops after its last day');

    // ── Edit, notice and revoke ─────────────────────────────────────────────────────────────────────────────────────
    await alice.goto(machines);
    await card(alice, 'Studio').locator('summary', {hasText: 'Edit'}).click();
    await card(alice, 'Studio').getByLabel(claude).uncheck();
    await card(alice, 'Studio').getByRole('button', {name: 'Save'}).click();
    await alice.waitForLoadState();
    assert.match((await open[claude].call('whoami')).error, /not allowed|may not|cannot/i);
    assert.ok((await open[codex].call('whoami')).value);
    pass('taking an agent off a machine stops it on its next call');
    php(`return $db->table('mcpserver_machine_keys')->eq('id', ${latest.split('_')[1]})->update(['expires_at' => time() + 5 * 86400 + 60]);`);
    await alice.goto(origin + '/?controller=DashboardController&action=show');
    await alice.getByText('The key of Studio runs out in 5 days.').waitFor();
    await matrix(alice, 'dashboard');
    await alice.getByRole('link', {name: 'Renew it in Machines'}).click();
    await card(alice, 'Studio').getByText('Runs out in 5 days').waitFor();
    await alice.goto(origin + '/?controller=AgentController&action=index&plugin=Agents');
    await matrix(alice, 'my-agents');
    await alice.locator('p').getByRole('link', {name: 'Machines', exact: true}).click();
    await alice.locator('.mcp-lead').waitFor();

    const admin = await signIn('admin', 'admin');
    await admin.goto(origin + '/?controller=SettingsController&action=show&plugin=McpServer');
    await admin.getByText('Studio').first().waitFor();
    await matrix(admin, 'settings');
    const bob = await signIn('bob', 'bob-test');
    await bob.goto(machines);
    await bob.getByText('You have no agents to connect yet').waitFor();
    assert.equal(await bob.getByText('Studio').count(), 0);
    await matrix(bob, 'empty');

    await alice.goto(machines);
    await card(alice, 'Studio').locator('summary', {hasText: 'Revoke'}).click();
    await matrix(alice, 'revoke');
    await card(alice, 'Studio').getByRole('button', {name: 'Revoke Studio'}).click();
    await alice.waitForLoadState();
    assert.equal(await card(alice, 'Studio').count(), 0);
    assert.match((await open[codex].call('whoami')).error, /revoked/);
    assert.ok((await direct(claude, laptop)).value, 'the other machine still works');
    pass('revoking one machine stops it at once and leaves the other alone');
    Object.values(open).forEach(mcp => mcp.close());

    // ── Without scripts ─────────────────────────────────────────────────────────────────────────────────────────────
    const plain = await browser.newContext({javaScriptEnabled: false, storageState: await alice.context().storageState()});
    const bare = await plain.newPage();
    await connectForm(bare, 'Bench', [codex]);
    await code(bare);
    await card(bare, 'Bench').locator('summary', {hasText: 'Remove'}).click();
    await card(bare, 'Bench').getByRole('button', {name: 'Remove Bench'}).click();
    await bare.waitForLoadState();
    assert.equal(await card(bare, 'Bench').count(), 0);
    pass('creating and removing a machine work without JavaScript');

    // ── Traces ──────────────────────────────────────────────────────────────────────────────────────────────────────
    const traces = log() + JSON.stringify(php(`
        $dump = [];
        foreach (['mcpserver_machine_keys', 'mcpserver_machine_key_agents', 'mcpserver_audit', 'last_logins', 'settings'] as $table) $dump[$table] = $db->table($table)->findAll();
        return $dump;`)) + await alice.content();
    for (const secret of [...secrets, ...codes]) assert.ok(!traces.includes(secret), 'a key or code was written down');
    assert.equal(secrets.size, 3);
    pass(`${secrets.size} keys and ${codes.size / 2} codes appear in no log, audit row, stored key or page`);

    // ── Guessing still locks out ────────────────────────────────────────────────────────────────────────────────────
    const wrong = laptop.replace(/.$/, last => last === '0' ? '1' : '0'), before = failures();
    const guesses = [];
    for (let i = 0; i < 6; ++i) guesses.push((await direct(claude, wrong)).status);
    assert.deepEqual([guesses[0], guesses.at(-1)], [401, 429], guesses.join());
    assert.ok(failures() > before);
    pass('wrong secrets are logged and locked out: ' + guesses.join(', '));
    assert.deepEqual(errors, []);
    assert.deepEqual(problems, []);
    pass('every page fits 1280 and 375 px, light and dark, with readable text and named controls');
} finally {
    await browser.close();
}
