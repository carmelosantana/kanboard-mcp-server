// The machine key client against a stub board. Run: node --test Test/kb-key.test.mjs
import assert from 'node:assert/strict';
import { spawn, spawnSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { once } from 'node:events';
import { chmod, mkdir, mkdtemp, readFile, readdir, rm, stat, symlink, writeFile } from 'node:fs/promises';
import http from 'node:http';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { after, afterEach, beforeEach, test } from 'node:test';
import { fileURLToPath } from 'node:url';

const CLIENT = fileURLToPath(new URL('../client/kb-key.mjs', import.meta.url));
const CODE = 'ABCDE-FGHJK-MNPQR-STUVW';
const VERSION = '2025-11-25';
const sha256 = (text) => createHash('sha256').update(text).digest('hex');

let home, dir, board;
const boards = [];

/** A board that knows one setup code per key, like McpServer. `hook` can answer a request first. */
async function startBoard() {
  const state = { keys: [], codes: new Map(), calls: [], hook: null, agents: ['fixture.claude', 'fixture.codex'] };
  const server = http.createServer(async (request, response) => {
    let body = '';
    for await (const chunk of request) body += chunk;
    const message = body ? JSON.parse(body) : {};
    const bearer = (request.headers.authorization ?? '').replace(/^Bearer /, '');
    const call = { path: request.url, message, bearer, headers: request.headers };
    state.calls.push(call);
    const reply = (status, content, headers = {}) => {
      response.writeHead(status, headers);
      response.end(typeof content === 'string' ? content : JSON.stringify(content));
    };
    if (state.hook && (await state.hook(call, reply, response)) !== false) return;
    const find = (key) => state.keys.find((row) => key === `kbkey_${row.id}_${row.secret ?? ''}` || key.startsWith(`kbkey_${row.id}_`) && sha256(key.split('_')[2]) === row.hash);
    const describe = (row) => ({ id: row.id, name: 'Laptop', scope: 'write', expires_at: 1900000000, finished: row.finished, agents: state.agents });
    if (request.url === '/mcp/machine/connect') {
      const row = state.keys.find((key) => key.code === message.code && (!key.hash || key.hash === message.secret_hash));
      if (!row) return reply(401, { error: 'This setup code is wrong, used or expired.' });
      row.hash = message.secret_hash;
      return reply(200, describe(row));
    }
    if (request.url.startsWith('/mcp/machine/')) {
      const row = find(bearer);
      if (!row) return reply(401, { error: 'Invalid credentials.' });
      if (row.revoked) return reply(401, { error: 'This machine key was revoked.' });
      if (request.url.endsWith('finish')) row.finished = true;
      return reply(200, describe(row));
    }
    const [username, key] = [bearer.split(':')[0], bearer.split(':')[1] ?? ''];
    const row = find(key);
    if (!row) return reply(401, 'Invalid credentials.');
    if (row.revoked) return reply(401, 'This machine key was revoked.');
    if (!state.agents.includes(username)) return reply(403, 'This key cannot act as that account.');
    if (!('id' in message)) return reply(202, '');
    const whoami = { user: { username }, credential: { type: 'machine', id: row.id } };
    reply(200, {
      jsonrpc: '2.0', id: message.id,
      result: message.method === 'initialize' ? { protocolVersion: VERSION }
        : message.params?.name === 'whoami' ? { content: [{ type: 'text', text: JSON.stringify(whoami) }] }
          : { key: row.id, username, protocol: request.headers['mcp-protocol-version'] ?? null },
    });
  });
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
  state.url = `http://127.0.0.1:${server.address().port}`;
  state.issue = (code = CODE) => {
    const row = { id: state.keys.length + 1, code: code.replaceAll('-', ''), finished: false };
    state.keys.push(row);
    return row;
  };
  boards.push(server);
  return state;
}

beforeEach(async () => {
  home = await mkdtemp(path.join(tmpdir(), 'kb-key-'));
  dir = path.join(home, '.config/kanboard');
  board = await startBoard();
});
afterEach(() => rm(home, { recursive: true, force: true }));
after(() => boards.forEach((server) => { server.closeAllConnections(); server.close(); }));

function start(...args) {
  const child = spawn(process.execPath, [CLIENT, ...args], { env: { HOME: home, PATH: process.env.PATH } });
  const output = { stdout: '', stderr: '' };
  child.stdout.on('data', (chunk) => { output.stdout += chunk; });
  child.stderr.on('data', (chunk) => { output.stderr += chunk; });
  child.done = new Promise((resolve) => child.on('close', (status) => resolve({ status, ...output })));
  child.output = output;
  return child;
}

async function run(args, input = '') {
  const child = start(...args);
  child.stdin.on('error', () => {});
  child.stdin.end(input);
  const result = await child.done;
  const all = result.stdout + result.stderr;
  assert.doesNotMatch(all, /[0-9a-f]{64}/, 'no output may hold a key');
  return { ...result, all };
}

const file = (name) => path.join(dir, name);
const read = (name) => readFile(file(name), 'utf8');
const savedKey = async () => JSON.parse(await read('machine.json')).key;
const exists = (name) => stat(file(name)).then(() => true, () => false);
const rpc = (method, id, params = {}) => JSON.stringify({ jsonrpc: '2.0', ...(id === undefined ? {} : { id }), method, params }) + '\n';
const replies = (stdout) => stdout.trim().split('\n').filter(Boolean).map((line) => JSON.parse(line));

async function connected() {
  board.issue();
  const result = await run(['connect', board.url], `${CODE}\n`);
  assert.equal(result.status, 0, result.all);
  return savedKey();
}

test('connect makes the key here, checks every agent, finishes, and only then puts the key in place', async () => {
  board.issue();
  const seen = [];
  board.hook = async (call) => {
    seen.push([call.path, call.message.params?.name ?? null, await exists('machine.json')]);
    return false;
  };
  const result = await run(['connect', `${board.url}/mcp/`], `${CODE.toLowerCase().replaceAll('-', ' ')}\n`);
  assert.equal(result.status, 0, result.all);
  assert.deepEqual(seen, [
    ['/mcp/machine/connect', null, false], ['/mcp', 'whoami', false], ['/mcp', 'whoami', false], ['/mcp/machine/finish', null, false],
  ]);
  const key = await savedKey();
  assert.match(key, /^kbkey_1_[0-9a-f]{64}$/);
  assert.equal(board.calls[0].message.secret_hash, sha256(key.split('_')[2]));
  assert.ok(!JSON.stringify(board.calls[0]).includes(key.split('_')[2]), 'the secret itself is never sent with the code');
  // The address and the key are one file, so no reader can pair one board's key with another board's address.
  assert.deepEqual(JSON.parse(await read('machine.json')), { url: board.url, key });
  assert.equal((await stat(file('machine.json'))).mode & 0o777, 0o600);
  assert.deepEqual(await readdir(dir), ['machine.json']);
  assert.match(result.stdout, /Laptop/);
  assert.match(result.stdout, /fixture\.claude, fixture\.codex/);
});

test('connect refuses to replace a key that still works, and replaces one that stopped', async () => {
  const key = await connected();
  const refused = await run(['connect', board.url], `${CODE}\n`);
  assert.equal(refused.status, 1);
  assert.match(refused.stderr, /already connected.*rotate/s);
  assert.equal(await savedKey(), key);
  board.keys[0].revoked = true;
  board.issue();
  board.keys[0].code = '';
  const again = await run(['connect', board.url], `${CODE}\n`);
  assert.equal(again.status, 0, again.all);
  assert.match(await savedKey(), /^kbkey_2_/);
});

test('a mistyped code is caught here, a refused one names the reason, and nothing is put in place', async () => {
  const typo = await run(['connect', board.url], 'ABCDE-FGHJK\n');
  assert.equal(typo.status, 1);
  assert.match(typo.stderr, /four groups of five/);
  assert.equal(board.calls.length, 0);
  const wrong = await run(['connect', board.url], `${CODE}\n`);
  assert.equal(wrong.status, 1);
  assert.match(wrong.stderr, /wrong, used or expired/);
  assert.equal((await run(['connect', board.url], '')).status, 1);
  assert.equal(await exists('machine.json'), false);
});

test('rotate continues from every point where it can stop', async () => {
  const old = await connected();
  board.keys[0].code = '';
  board.issue();
  // The reply to the code is lost: the same secret goes out again with the same code.
  board.hook = (call, reply, response) => {
    if (call.path !== '/mcp/machine/connect') return false;
    board.keys[1].hash = call.message.secret_hash;
    response.destroy();
  };
  assert.equal((await run(['rotate'], `${CODE}\n`)).status, 1);
  // One agent fails: it is named, and the old key stays.
  board.hook = (call, reply) => (call.bearer.startsWith('fixture.codex:') ? reply(403, 'This key cannot act as that account.') : false);
  const failed = await run(['rotate'], `${CODE}\n`);
  assert.equal(failed.status, 1, failed.all);
  assert.match(failed.stderr, /fixture\.codex.*cannot act as that account/s);
  assert.equal(await savedKey(), old);
  assert.equal(board.keys[1].finished, false);
  // finish works but its reply is lost.
  board.hook = (call, reply, response) => {
    if (call.path !== '/mcp/machine/finish') return false;
    board.keys[1].finished = true;
    response.destroy();
  };
  assert.equal((await run(['rotate'])).status, 1);
  assert.equal(await savedKey(), old);
  // No code is needed to go on from here.
  board.hook = null;
  const done = await run(['rotate']);
  assert.equal(done.status, 0, done.all);
  assert.match(await savedKey(), /^kbkey_2_/);
  assert.equal(await exists('machine.pending.json'), false);
});

test('rotate starts over when the owner cancelled the unfinished key', async () => {
  await connected();
  board.keys[0].code = '';
  board.issue();
  board.hook = (call, reply) => (call.path === '/mcp' ? reply(503, 'Machine keys need Agents 0.13.0.') : false);
  assert.equal((await run(['rotate'], `${CODE}\n`)).status, 1);
  board.hook = null;
  Object.assign(board.keys[1], { revoked: true, code: '' });
  board.issue();
  const result = await run(['rotate'], `${CODE}\n`);
  assert.equal(result.status, 0, result.all);
  assert.match(await savedKey(), /^kbkey_3_/);
  assert.notEqual(board.keys[2].hash, board.keys[1].hash);
});

test('status describes the key without showing it', async () => {
  const none = await run(['status']);
  assert.equal(none.status, 1);
  assert.match(none.stderr, /not connected/);
  await connected();
  const result = await run(['status']);
  assert.equal(result.status, 0, result.all);
  for (const part of ['Laptop', 'read-write', 'fixture.claude, fixture.codex', '2030-03-17', board.url]) assert.ok(result.stdout.includes(part), part);
  board.keys[0].revoked = true;
  const revoked = await run(['status']);
  assert.equal(revoked.status, 1);
  assert.match(revoked.stderr, /revoked/);
});

test('a key file that others could read or that is not a plain file is refused', async () => {
  await connected();
  board.calls.length = 0;
  for (const mode of [0o640, 0o604, 0o400]) {
    await chmod(file('machine.json'), mode);
    for (const args of [['mcp', 'fixture.codex'], ['status'], ['rotate']]) {
      const result = await run(args, rpc('ping', 1));
      assert.notEqual(result.status, 0);
      assert.equal(result.stdout, '');
      assert.match(result.stderr, /machine\.json.*600/s);
    }
  }
  await rm(file('machine.json'));
  await writeFile(path.join(home, 'elsewhere'), JSON.stringify({ url: board.url, key: `kbkey_1_${'0'.repeat(64)}` }), { mode: 0o600 });
  await symlink(path.join(home, 'elsewhere'), file('machine.json'));
  assert.notEqual((await run(['mcp', 'fixture.codex'], rpc('ping', 1))).status, 0);
  assert.equal(board.calls.length, 0);
});

test('the key never goes out over plain HTTP or to where a redirect points', async () => {
  for (const url of ['http://board.example.test', 'http://localhost@board.example.test', 'ftp://localhost', 'nonsense']) {
    const result = await run(['connect', url], `${CODE}\n`);
    assert.equal(result.status, 2, url);
    assert.match(result.stderr, /https/i);
  }
  const elsewhere = await startBoard();
  await connected();
  board.hook = (call, reply) => reply(307, '', { Location: `${elsewhere.url}${call.path}` });
  assert.match((await run(['status'])).stderr, /redirect/);
  const [answer] = replies((await run(['mcp', 'fixture.codex'], rpc('ping', 1))).stdout);
  assert.match(answer.error.message, /redirect/);
  assert.equal(elsewhere.calls.length, 0);
});

test('mcp sends the agent and the key, and the negotiated protocol version from then on', async () => {
  const key = (await connected()).trim();
  const child = start('mcp', 'fixture.codex');
  child.stdin.write(rpc('initialize', 1, { protocolVersion: '2025-06-18' }));
  while (!child.output.stdout.includes('\n')) await new Promise((resolve) => setTimeout(resolve, 5));
  child.stdin.end(rpc('ping', 'two'));
  const { status, stdout, stderr } = await child.done;
  assert.equal(status, 0, stderr);
  const [first, second] = replies(stdout);
  assert.equal(first.result.protocolVersion, VERSION);
  assert.deepEqual(second, { jsonrpc: '2.0', id: 'two', result: { key: 1, username: 'fixture.codex', protocol: VERSION } });
  assert.equal(board.calls.at(-1).bearer, `fixture.codex:${key}`);
});

test('mcp stays silent for notifications and answers bad lines once', async () => {
  await connected();
  board.calls.length = 0;
  const huge = `{"jsonrpc":"2.0","id":1,"method":"ping","params":{"pad":"${'x'.repeat(8 * 1024 * 1024)}"}}\n`;
  const batch = `[${rpc('batched', 1).trim()}]\n`;
  const { status, stdout, stderr } = await run(['mcp', 'fixture.codex'], `${rpc('notifications/initialized')}\n${huge}${batch}${rpc('ping', 2).trim()}`);
  assert.equal(status, 0, stderr);
  const answers = replies(stdout);
  assert.deepEqual(answers.map((answer) => [answer.id, answer.error?.code]), [[null, -32600], [null, -32600], [2, undefined]]);
  assert.deepEqual(board.calls.map((call) => call.message.method).sort(), ['notifications/initialized', 'ping']);
});

test('mcp runs a few overlapping calls at once and answers each with its own id', async () => {
  await connected();
  let open = 0, most = 0;
  board.hook = async () => {
    most = Math.max(most, ++open);
    await new Promise((resolve) => setTimeout(resolve, 100));
    --open;
    return false;
  };
  const { stdout } = await run(['mcp', 'fixture.codex'], Array.from({ length: 20 }, (_, id) => rpc('ping', id)).join(''));
  assert.deepEqual(replies(stdout).map((answer) => answer.id).sort((a, b) => a - b), [...Array(20).keys()]);
  assert.equal(most, 8);
});

test('one setup at a time, and a lock left by a dead run does not matter', async () => {
  board.issue();
  const first = start('connect', board.url);
  while (!first.output.stderr.includes('Setup code')) await new Promise((resolve) => setTimeout(resolve, 5));
  const second = await run(['connect', board.url], `${CODE}\n`);
  assert.equal(second.status, 1);
  assert.match(second.stderr, /already/);
  first.stdin.end(`${CODE}\n`);
  assert.equal((await first.done).status, 0);
  board.keys[0].revoked = true;
  board.keys[0].code = '';
  board.issue();
  const killed = start('connect', board.url);
  while (!killed.output.stderr.includes('Setup code')) await new Promise((resolve) => setTimeout(resolve, 5));
  killed.kill('SIGKILL');
  await killed.done;
  const after = await run(['connect', board.url], `${CODE}\n`);
  assert.equal(after.status, 0, after.all);
  assert.deepEqual(await readdir(dir), ['machine.json']);
});

test('a write that is cut short changes nothing', { skip: spawnSync('prlimit', ['--version']).error && 'Needs prlimit.' }, async () => {
  const key = await connected();
  board.keys[0].code = '';
  board.issue();
  board.calls.length = 0;
  // Room for the lock file, not for the key.
  const child = spawn('prlimit', ['--fsize=100', process.execPath, CLIENT, 'rotate'], { env: { HOME: home, PATH: process.env.PATH } });
  let stderr = '';
  child.stderr.on('data', (chunk) => { stderr += chunk; });
  child.stdin.on('error', () => {});
  child.stdin.end(`${CODE}\n`);
  const [status] = await once(child, 'close');
  assert.equal(status, 2, stderr);
  assert.match(stderr, /^(?:Setup code.*: )?kb-key: Cannot write .*EFBIG/m);
  assert.equal(await savedKey(), key);
  assert.deepEqual(await readdir(dir), ['machine.json']);
  assert.equal(board.calls.length, 0, 'the code is not used up');
  assert.equal((await run(['rotate'], `${CODE}\n`)).status, 0);
  assert.match(await savedKey(), /^kbkey_2_/);
});

test('nothing a board sends reaches the terminal as control characters', async () => {
  const hostile = 'Lap\x1b]52;c;aGk=\x07top\u009b2J\u202e\r\nMachine:  Other';
  board.issue();
  const describe = { id: 1, name: hostile, scope: 'write', expires_at: 1900000000, finished: true, agents: ['fixture.codex'] };
  board.hook = (call, reply) => (call.path.startsWith('/mcp/machine/') ? reply(200, describe) : false);
  board.keys[0].hash = null;
  const plain = (text) => assert.doesNotMatch(text.replaceAll('\n', ''), /[\p{C}\p{Zl}\p{Zp}]/u);
  // The agent's sign-in fails here, which is one more message with the name in it.
  plain((await run(['connect', board.url], `${CODE}\n`)).all);
  board.hook = null;
  board.keys.length = 0;
  await rm(dir, { recursive: true, force: true });
  await connected();
  board.hook = (call, reply) => reply(200, describe);
  const status = await run(['status']);
  assert.equal(status.status, 0, status.all);
  plain(status.all);
  assert.equal(status.stdout.match(/^Machine:/gm).length, 1);
  board.hook = (call, reply) => reply(200, { ...describe, agents: ['fixture\x1b[2Jcodex'] });
  plain((await run(['status'])).all);
  board.hook = (call, reply) => reply(401, { error: 'Bad\u202e key' });
  plain((await run(['status'])).all);
  for (const broken of [{ expires_at: 1e300 }, { expires_at: 'x' }, { name: 7 }, { agents: [7] }, { id: 0 }]) {
    board.hook = (call, reply) => reply(200, { ...describe, ...broken });
    const result = await run(['status']);
    assert.equal(result.status, 1, JSON.stringify(broken));
    assert.match(result.stderr, /^kb-key: /);
  }
});

test('a reply without end is cut off, and slow readers and boards hold up the next calls', async () => {
  await connected();
  let sent = 0;
  const endless = async (call, reply, response) => {
    response.writeHead(200, { 'Content-Type': 'application/json' });
    const chunk = Buffer.alloc(1 << 20, 32);
    while (!response.destroyed && sent < 200) {
      ++sent;
      if (!response.write(chunk)) await Promise.race([once(response, 'drain'), once(response, 'close')]);
    }
    response.end();
  };
  board.hook = endless;
  assert.match(replies((await run(['mcp', 'fixture.codex'], rpc('ping', 1))).stdout)[0].error.message, /more than 16 MiB/);
  assert.ok(sent < 60, `${sent} MiB were read`);
  sent = 0;
  assert.match((await run(['status'])).stderr, /more than/);
  assert.ok(sent < 20, `${sent} MiB were read`);

  // Nobody reads the answers: the client stops asking instead of holding them all.
  board.calls.length = 0;
  board.hook = (call, reply) => reply(200, { jsonrpc: '2.0', id: call.message.id, result: 'x'.repeat(1 << 20) });
  const child = spawn(process.execPath, [CLIENT, 'mcp', 'fixture.codex'], { env: { HOME: home, PATH: process.env.PATH } });
  child.stdin.on('error', () => {});
  child.stdin.write(Array.from({ length: 60 }, (_, id) => rpc('ping', id)).join(''));
  await new Promise((resolve) => setTimeout(resolve, 1500));
  assert.ok(board.calls.length >= 8 && board.calls.length < 20, `${board.calls.length} calls with nobody reading`);
  child.kill();
});

test('mcp waits a moment when the board is briefly busy, and passes on a longer refusal', async () => {
  await connected();
  let refused = 0;
  board.hook = (call, reply) => (refused++ < 2 ? reply(429, 'Too many requests.', { 'Retry-After': '1' }) : false);
  assert.equal(replies((await run(['mcp', 'fixture.codex'], rpc('ping', 1))).stdout)[0].result.key, 1);
  board.hook = (call, reply) => reply(429, 'Too many requests.', { 'Retry-After': '600' });
  assert.match(replies((await run(['mcp', 'fixture.codex'], rpc('ping', 1))).stdout)[0].error.message, /Too many requests/);
});

test('mcp picks up a renewed key without a restart', async () => {
  await connected();
  const child = start('mcp', 'fixture.codex');
  child.stdin.write(rpc('ping', 1));
  while (!child.output.stdout.includes('\n')) await new Promise((resolve) => setTimeout(resolve, 5));
  board.keys[0].code = '';
  board.issue();
  assert.equal((await run(['rotate'], `${CODE}\n`)).status, 0);
  board.keys[0].revoked = true;
  child.stdin.end(rpc('ping', 2));
  assert.deepEqual(replies((await child.done).stdout).map((answer) => answer.result.key), [1, 2]);
});

test('mcp passes on why the board refused and never tries another account', async () => {
  await connected();
  board.calls.length = 0;
  const refusals = [[401, 'This machine key was revoked.'], [403, 'This key cannot act as that account.'], [503, 'Machine keys need Agents 0.13.0.']];
  for (const [status, reason] of refusals) {
    board.hook = (call, reply) => reply(status, reason, { 'Content-Type': 'text/plain; charset=utf-8' });
    const [answer] = replies((await run(['mcp', 'fixture.codex'], rpc('ping', 7))).stdout);
    assert.equal(answer.id, 7);
    assert.ok(answer.error.message.includes(reason), answer.error.message);
  }
  board.hook = (call, reply) => reply(502, '<html>secret proxy page</html>', { 'Content-Type': 'text/html' });
  assert.match(replies((await run(['mcp', 'fixture.codex'], rpc('ping', 7))).stdout)[0].error.message, /HTTP 502/);
  assert.ok(board.calls.every((call) => call.bearer.startsWith('fixture.codex:')));
  assert.equal(board.calls.length, 4);
});

test('usage errors name the commands', async () => {
  for (const args of [[], ['nonsense'], ['mcp'], ['mcp', 'jsonrpc'], ['mcp', 'a:b'], ['connect'], ['rotate', 'extra']]) {
    const result = await run(args);
    assert.equal(result.status, 2, args.join(' '));
    assert.match(result.stderr, /kb-key/);
  }
});
