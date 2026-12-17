// Only for a disposable, loopback Kanboard fixture with the initial administrator.
import assert from 'node:assert/strict';
import {createRequire} from 'node:module';
import {execFileSync} from 'node:child_process';
import {mkdtempSync, rmSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {fileURLToPath} from 'node:url';

const {chromium} = createRequire(import.meta.url)(process.env.PLAYWRIGHT || 'playwright');
const origin = 'http://127.0.0.1:' + Number(process.env.MCP_TEST_PORT || 8197);
const home = mkdtempSync(join(tmpdir(), 'mcp-setup-'));
const root = process.env.MCP_TEST_ROOT || fileURLToPath(new URL('../../', import.meta.url));
const browser = await chromium.launch();
const errors = [];
const page = await browser.newPage();
// Exercise the buttons without writing a fixture secret to the workstation clipboard.
await page.addInitScript(() => {
    let text = '';
    Object.defineProperty(navigator, 'clipboard', {value: {
        writeText: async value => { text = value; }, readText: async () => text
    }});
});
page.setDefaultTimeout(6000);
page.on('pageerror', err => errors.push(err.message));
page.on('response', response => {
    if (response.status() >= 400 && response.url().includes('McpServer')) errors.push(response.status());
});
async function matrix(screen) {
    for (const [width, height] of [[1280, 800], [375, 812]]) {
        await page.setViewportSize({width, height});
        for (const colorScheme of ['light', 'dark']) {
            await page.emulateMedia({colorScheme});
            const name = screen + '-' + width + '-' + colorScheme;
            if (process.env.SHOTS) {
                const png = await page.screenshot({fullPage: true, mask: [page.locator('#mcp-token')]});
                execFileSync('convert', ['png:-', '-strip', '-quality', '78', join(process.env.SHOTS, name + '.webp')], {input: png});
            }
            assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), name + ' overflows');
        }
    }
    await page.setViewportSize({width: 1280, height: 800});
}
try {
    await page.goto(origin);
    await page.locator('[name=username]').fill('admin');
    await page.locator('[name=password]').fill('admin');
    await page.getByRole('button', {name: 'Sign in'}).click();
    await page.goto(origin + '/?controller=ConfigController&action=index');
    await page.getByRole('link', {name: 'MCP Server', exact: true}).click();
    const health = await page.getByText('Check server health').getAttribute('href');
    assert.equal((await (await page.request.get(new URL(health, origin).href)).json()).status, 'ok');
    await page.getByText('Connect a client').click();
    await page.locator('[name=scope]').waitFor();
    assert.equal(await page.locator('[name=scope]').inputValue(), 'read');
    assert.equal(await page.locator('[name=expiry]').inputValue(), '30');
    await matrix('access');
    const label = 'Setup ' + Date.now();
    await page.locator('[name=name]').fill(label);
    const created = page.waitForResponse(r => r.request().method() === 'POST');
    await page.getByRole('button', {name: 'Create token'}).click();
    assert.equal((await created).headers()['cache-control'], 'no-store');
    await page.locator('[data-mcp-copy=bearer]').waitFor();
    await matrix('connect');
    const endpoint = await page.locator('#mcp-url').inputValue();
    assert.equal(new URL(endpoint).origin, origin);
    const token = await page.locator('#mcp-token').inputValue();
    assert.ok(token.startsWith('kbmcp_'));
    for (const [button, value] of Object.entries({url:endpoint, token, bearer:'admin:' + token})) {
        await page.locator('[data-mcp-copy=' + button + ']').click();
        await page.waitForFunction(expected => navigator.clipboard.readText().then(text => text === expected), value);
    }
    await page.evaluate(() => navigator.clipboard.writeText(''));
    const request = {jsonrpc:'2.0', id:1, method:'tools/call', params:{name:'whoami', arguments:{}}};
    const rpc = data => page.request.post(endpoint, {headers:{Authorization:'Bearer admin:' + token}, data});
    const who = await rpc(request);
    assert.equal(who.status(), 200);
    assert.equal(JSON.parse((await who.json()).result.content[0].text).user.username, 'admin');
    const list = await (await rpc({...request, method:'tools/list', params:{}})).json();
    assert.ok(!list.result.tools.some(t => ['create_task', 'packet_forms', 'packet_admin'].includes(t.name)));
    const env = {PATH:process.env.PATH, HOME:home};
    const output = execFileSync('bash', ['scripts/install-token.sh', 'admin', endpoint], {input:token, cwd:root, env});
    assert.ok(!output.includes(token));
    const reply = execFileSync('php', ['shim/mcp-stdio.php', join(home, '.config/kanboard/admin.json')], {
        input:JSON.stringify(request) + '\n', cwd:root, env, encoding:'utf8'
    });
    assert.equal(JSON.parse(JSON.parse(reply).result.content[0].text).user.username, 'admin');
    await page.getByText('Back to MCP tokens').click();
    const row = page.getByRole('row').filter({hasText:label});
    assert.notEqual((await row.locator('td').nth(5).innerText()).trim(), 'Never');
    assert.ok(!(await page.content()).includes(token));
    await row.getByText('Revoke').click();
    await row.waitFor({state:'detached'});
    assert.equal((await rpc(request)).status(), 401);
    await page.locator('[name=agent_id]').selectOption({label:'parity.claude'});
    await page.locator('[name=name]').fill('Agent UI check');
    await page.getByRole('button', {name:'Create token'}).click();
    const agentToken = await page.locator('#mcp-token').inputValue();
    assert.equal(await page.locator('#mcp-token').getAttribute('data-username'), 'parity.claude');
    const agentWho = await page.request.post(endpoint, {
        headers:{Authorization:'Bearer parity.claude:' + agentToken}, data:request
    });
    assert.equal(JSON.parse((await agentWho.json()).result.content[0].text).user.username, 'parity.claude');
    console.log('PASS admin issued a named token for a roster agent and verified whoami');
    assert.deepEqual(errors, []);
    console.log('PASS settings, health, create, 2 screens × 4 layouts, read scope, HTTP + stdio whoami, Last used, revoke → 401');
} finally {
    await browser.close();
    rmSync(home, {recursive:true, force:true});
}
