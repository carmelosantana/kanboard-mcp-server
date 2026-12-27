#!/usr/bin/env node
// kb-key: one Kanboard key for this machine, kept in one file here. No dependencies; Node 20 or later.
// Part of https://github.com/carmelosantana/kanboard-mcp-server (MIT).
import { createHash, randomBytes } from 'node:crypto';
import { once } from 'node:events';
import { constants, mkdirSync, openSync, closeSync, fchmodSync, fstatSync, fsyncSync, readFileSync, renameSync, rmSync, writeFileSync } from 'node:fs';
import { homedir } from 'node:os';
import path from 'node:path';
import { createInterface } from 'node:readline';

const USAGE = `Usage:
  kb-key connect <https://your.kanboard>   connect this machine with a setup code
  kb-key rotate                            renew this machine's key, or continue a renewal that stopped
  kb-key status                            show what this machine's key may do
  kb-key mcp <agent-username>              run as an MCP server on stdin and stdout`;

const DIR = path.join(homedir(), '.config', 'kanboard');
// The address and the key share one file: a reader always gets a pair that belongs together.
const FILES = { machine: 'machine.json', pending: 'machine.pending.json', lock: 'machine.lock' };
const KEY = /^kbkey_[1-9][0-9]{0,9}_[0-9a-f]{64}$/;
const CODE = /^[23456789ABCDEFGHJKMNPQRSTUVWXYZ]{20}$/;
const USERNAME = /^[A-Za-z0-9_.@+-]+$/;
const TIMEOUT = 30_000;
const MAX_LINE = 8 * 1024 * 1024; // The server refuses larger bodies.
const MAX_REPLY = 16 * 1024 * 1024;
const MAX_ROW = 64 * 1024;
const MAX_RUNNING = 8; // As many as the server checks at once for one agent and address.

/** An error with a message for the person at the terminal. */
class Stop extends Error {
  constructor(message, { exit = 1, status = null } = {}) {
    super(message);
    this.exit = exit;
    this.status = status;
  }
}

/** Text that may come from a board, with everything a terminal would act on or hide written out. */
const visible = (text) => text.replace(/[\p{C}\p{Zl}\p{Zp}]/gu, (character) => `\\u{${character.codePointAt(0).toString(16)}}`);
/** The same for our own messages, which have line breaks. Nothing is printed any other way. */
const printable = (text) => text.split('\n').map(visible).join('\n');
const say = (text) => process.stderr.write(`${printable(text)}\n`);
const print = (text) => process.stdout.write(`${printable(text)}\n`);

// ── Files ───────────────────────────────────────────────────────────────────────────────────────────────────────────

/** A private file's text, or null when there is none. The checks and the read use the same open file. */
function load(name) {
  const file = path.join(DIR, name);
  let handle;
  try {
    handle = openSync(file, constants.O_RDONLY | constants.O_NOFOLLOW | constants.O_NONBLOCK);
  } catch (error) {
    if (error.code === 'ENOENT') return null;
    if (error.code !== 'EACCES' && error.code !== 'ELOOP') throw new Stop(`Cannot read ${file} (${error.code}).`, { exit: 2 });
    throw new Stop(`${file} must be a plain file of yours with mode 600.`, { exit: 2 });
  }
  try {
    const stat = fstatSync(handle);
    if (!stat.isFile() || (stat.mode & 0o7777) !== 0o600 || stat.uid !== process.getuid()) {
      throw new Stop(`${file} must be a plain file of yours with mode 600.`, { exit: 2 });
    }
    return readFileSync(handle, 'utf8').trim();
  } finally {
    closeSync(handle);
  }
}

/** Writes a new private file and renames it into place, so no reader ever sees half of it. */
function save(name, text) {
  const file = path.join(DIR, name);
  const fresh = `${file}.${process.pid}.new`;
  rmSync(fresh, { force: true });
  try {
    writeNew(fresh, text);
    renameSync(fresh, file);
  } catch (error) {
    rmSync(fresh, { force: true });
    throw new Stop(`Cannot write ${file} (${error.code}). What was there before is still in place.`, { exit: 2 });
  }
}

/** Creates a private file that must not exist yet. It is complete and on the disk afterwards, or gone. */
function writeNew(file, text) {
  const handle = openSync(file, 'wx', 0o600);
  try {
    fchmodSync(handle, 0o600);
    writeFileSync(handle, `${text}\n`); // Unlike writeSync, this goes on until everything is written.
    fsyncSync(handle);
  } catch (error) {
    rmSync(file, { force: true });
    throw error;
  } finally {
    closeSync(handle);
  }
}

const forget = (name) => rmSync(path.join(DIR, name), { force: true });

function parse(name) {
  const text = load(name);
  try {
    return text === null ? null : JSON.parse(text);
  } catch (error) {
    if (error instanceof Stop) throw error;
    throw new Stop(`${path.join(DIR, name)} is damaged. Move it away and try again.`, { exit: 2 });
  }
}

/** Where this machine is connected and its key, or null. Read afresh each time so that a renewal needs no restart. */
function saved() {
  const machine = parse(FILES.machine);
  if (machine === null) return null;
  if (typeof machine.url !== 'string' || !KEY.test(machine.key)) {
    throw new Stop(`${path.join(DIR, FILES.machine)} does not hold a machine key.`, { exit: 2 });
  }
  return { url: address(machine.url), key: machine.key };
}

function machine() {
  const found = saved();
  if (found === null) throw new Stop('This machine is not connected. Run kb-key connect with the address of your Kanboard.');
  return found;
}

/** Only one run at a time may set this machine up. A lock whose process is gone does not count. */
function lock() {
  const file = path.join(DIR, FILES.lock);
  for (let attempt = 1; ; ++attempt) {
    try {
      mkdirSync(DIR, { recursive: true, mode: 0o700 });
      writeNew(file, String(process.pid));
      process.on('exit', () => rmSync(file, { force: true }));
      return;
    } catch (error) {
      if (error.code !== 'EEXIST') throw new Stop(`Cannot write ${file} (${error.code}).`, { exit: 2 });
    }
    const holder = load(FILES.lock); // Empty while its owner is still writing it, null when it is gone again.
    if (attempt === 3 || holder === '' || isRunning(Number(holder))) {
      throw new Stop(`Another kb-key is already setting up this machine. If that is not so, delete ${file}.`);
    }
    if (holder !== null) rmSync(file, { force: true });
  }
}

function isRunning(pid) {
  if (!Number.isInteger(pid) || pid < 1) return false;
  try {
    return process.kill(pid, 0);
  } catch (error) {
    return error.code === 'EPERM';
  }
}

/** The board's address without /mcp. Only HTTPS, so the key is never readable on the way, or this machine itself. */
function address(text) {
  let url = null;
  try {
    url = new URL(text);
  } catch { /* refused below */ }
  const local = url?.protocol === 'http:' && ['localhost', '127.0.0.1', '[::1]'].includes(url.hostname);
  if (!url || (url.protocol !== 'https:' && !local) || url.username || url.password) {
    throw new Stop('Give the address of your Kanboard, starting with https://', { exit: 2 });
  }
  return url.origin + url.pathname.replace(/\/+$/, '').replace(/\/mcp$/, '');
}

// ── Network ─────────────────────────────────────────────────────────────────────────────────────────────────────────

async function post(url, headers, body, limit = MAX_REPLY) {
  let response, text;
  try {
    response = await fetch(url, {
      method: 'POST', body, redirect: 'manual', signal: AbortSignal.timeout(TIMEOUT),
      headers: { 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream', ...headers },
    });
    text = await read(response, limit);
  } catch (error) {
    if (error instanceof Stop) throw error;
    if (error.name === 'TimeoutError') throw new Stop(`No answer from ${new URL(url).origin} within ${TIMEOUT / 1000} seconds.`);
    throw new Stop(`Cannot reach ${new URL(url).origin} (${error.cause?.code ?? error.name}).`);
  }
  if (response.status >= 300 && response.status < 400) {
    throw new Stop(`${new URL(url).origin} answered with a redirect, which kb-key does not follow. Use the final address, and check that McpServer is 0.9.0 or later.`);
  }
  return { status: response.status, headers: response.headers, text };
}

/** The reply's text. One that grows past the limit is dropped there, so no reply can fill the memory. */
async function read(response, limit) {
  const parts = [];
  let size = 0;
  for await (const chunk of response.body ?? []) {
    size += chunk.length;
    if (size > limit) throw new Stop(`${new URL(response.url).origin} answered with more than ${limit / 1024 / 1024 >= 1 ? `${limit / 1024 / 1024} MiB` : `${limit / 1024} KiB`}.`);
    parts.push(chunk);
  }
  return Buffer.concat(parts).toString('utf8');
}

/** The server's own one-line reason, or null when the reply came from something else, such as a proxy's error page. */
function reason({ status, headers, text }) {
  if (![401, 403, 413, 429, 503].includes(status)) return null;
  const type = headers.get('content-type') ?? '';
  try {
    const line = (type.startsWith('application/json') ? JSON.parse(text).error : /^text\/html/.test(type) ? '' : text).trim();
    return line && line.length <= 200 && !/[\p{C}\p{Zl}\p{Zp}<>]/u.test(line) ? line : null;
  } catch {
    return null;
  }
}

/** Calls one of the machine addresses and returns what the board says about the key. */
async function ask(url, action, { key, body } = {}) {
  const reply = await post(`${url}/mcp/machine/${action}`, key ? { Authorization: `Bearer ${key}` } : {}, body ? JSON.stringify(body) : '', MAX_ROW);
  if (reply.status !== 200) {
    const why = reason(reply) ?? (reply.status === 404 || reply.status === 200
      ? 'It has no machine keys. Update McpServer to 0.9.0.' : `Unexpected answer (HTTP ${reply.status}).`);
    throw new Stop(`${url}: ${why}`, { status: reply.status });
  }
  try {
    const row = JSON.parse(reply.text);
    if (Number.isInteger(row.id) && row.id > 0 && typeof row.name === 'string' && Array.isArray(row.agents)
      && row.agents.every((agent) => typeof agent === 'string') && row.expires_at > 0 && row.expires_at < 1e11) {
      return { ...row, name: visible(row.name), agents: row.agents.map(visible) };
    }
  } catch { /* refused below */ }
  throw new Stop(`${url} has no machine keys. Update McpServer to 0.9.0.`);
}

/** Null when the board no longer accepts the key. */
async function lookUp(url, key) {
  try {
    return await ask(url, 'status', { key });
  } catch (error) {
    if (error.status === 401) return null;
    throw error;
  }
}

// ── Commands ────────────────────────────────────────────────────────────────────────────────────────────────────────

async function connect(text) {
  const url = address(text);
  lock();
  const old = saved();
  if (old && await lookUp(old.url, old.key)) {
    throw new Stop(`This machine is already connected to ${old.url}. To renew its key run kb-key rotate. To start over, revoke it in Kanboard first.`);
  }
  await setUp(url);
}

async function rotate() {
  lock();
  const { url } = machine();
  await setUp(url);
}

/** Steps 2 to 4 of connecting a machine. Each one is safe to repeat, so a run that stopped can be started again. */
async function setUp(url) {
  let pending = parse(FILES.pending);
  if (pending && (pending.url !== url || !/^[0-9a-f]{64}$/.test(pending.secret))) pending = null;
  let row = null;
  if (pending?.id) {
    row = await lookUp(url, `kbkey_${pending.id}_${pending.secret}`);
    if (row) say(`Continuing with the unfinished key for ${row.name}.`);
    else pending = null; // Cancelled, revoked or expired: a new code needs a new secret.
  }
  if (!row) {
    const code = (await prompt('Setup code from Kanboard (Profile, Machines): ')).replace(/[\s-]/g, '').toUpperCase();
    if (!CODE.test(code)) throw new Stop('That is not a setup code. It has four groups of five letters and digits, like ABCDE-23456-FGHJK-78932.');
    pending ??= { url, secret: randomBytes(32).toString('hex') };
    save(FILES.pending, JSON.stringify(pending));
    row = await ask(url, 'connect', { body: { code, secret_hash: createHash('sha256').update(pending.secret).digest('hex') } });
    pending.id = row.id;
    save(FILES.pending, JSON.stringify(pending));
  }
  const key = `kbkey_${row.id}_${pending.secret}`;
  if (row.agents.length === 0) throw new Stop(`${row.name} has no agents. Tick at least one in Kanboard, then run this command again.`);
  for (const agent of row.agents) {
    await checkAgent(url, key, row.id, agent);
    say(`${agent} signed in.`);
  }
  // The old key gets its last day only after this, so stopping anywhere before it changes nothing.
  row = await ask(url, 'finish', { key });
  save(FILES.machine, JSON.stringify({ url, key }));
  forget(FILES.pending);
  print(`\nThis machine is connected.\n${describe(url, row)}`);
}

async function checkAgent(url, key, id, agent) {
  const stop = (why) => new Stop(`${agent} could not sign in: ${why}\nNothing on this machine changed. Fix this in Kanboard, then run the same command again.`);
  const reply = await post(`${url}/mcp`, { Authorization: `Bearer ${agent}:${key}` },
    JSON.stringify({ jsonrpc: '2.0', id: 1, method: 'tools/call', params: { name: 'whoami', arguments: {} } }));
  if (reply.status !== 200) throw stop(reason(reply) ?? `unexpected answer (HTTP ${reply.status}).`);
  try {
    const who = JSON.parse(JSON.parse(reply.text).result.content[0].text);
    if (who.user.username === agent && who.credential.type === 'machine' && who.credential.id === id) return;
  } catch { /* refused below */ }
  throw stop('whoami did not name this agent and this key.');
}

async function status() {
  const { url, key } = machine();
  print(describe(url, await ask(url, 'status', { key })));
  if (load(FILES.pending) !== null) print('A renewal is not finished. Run kb-key rotate to continue it.');
}

function describe(url, row) {
  const days = Math.floor((row.expires_at * 1000 - Date.now()) / 86_400_000);
  return [
    `Machine:  ${row.name} (key ${row.id}, ${row.scope === 'write' ? 'read-write' : 'read-only'})`,
    `Kanboard: ${url}`,
    `Agents:   ${row.agents.join(', ')}`,
    `Expires:  ${new Date(row.expires_at * 1000).toISOString().slice(0, 10)} (${days === 1 ? '1 day' : `${days} days`} left)`,
  ].join('\n');
}

async function prompt(question) {
  process.stderr.write(question);
  const input = createInterface({ input: process.stdin, terminal: false });
  for await (const line of input) {
    input.close();
    process.stdin.destroy();
    return line.trim();
  }
  throw new Stop('No setup code was entered.');
}

// ── MCP over stdin and stdout ───────────────────────────────────────────────────────────────────────────────────────

async function mcp(username) {
  if (!USERNAME.test(username) || username.toLowerCase() === 'jsonrpc') {
    throw new Stop(`kb-key mcp needs the username of one agent.\n${USAGE}`, { exit: 2 });
  }
  machine(); // A missing or unsafe key stops the server here, where the client shows it.
  const session = { username, protocol: null };
  const running = new Set();
  for await (const line of lines(process.stdin)) {
    const answered = forward(session, line).then(async (answer) => {
      if (answer && !process.stdout.write(`${JSON.stringify(answer)}\n`)) await once(process.stdout, 'drain');
    }).finally(() => running.delete(answered));
    running.add(answered);
    // The next line waits in the pipe, not here, until a call is done and its answer is taken.
    if (running.size === MAX_RUNNING) await Promise.race(running);
  }
  await Promise.all(running);
}

/** Lines from a stream, or null for one that is too long, which is dropped without holding it in memory. */
async function* lines(stream) {
  let parts = [], size = 0;
  for await (const chunk of stream) {
    let from = 0;
    for (let end; (end = chunk.indexOf(10, from)) !== -1; from = end + 1) {
      size += end - from;
      yield size > MAX_LINE ? null : Buffer.concat([...parts, chunk.subarray(from, end)]).toString('utf8');
      [parts, size] = [[], 0];
    }
    size += chunk.length - from;
    if (size > MAX_LINE) parts = [];
    else parts.push(chunk.subarray(from));
  }
  if (size > 0) yield size > MAX_LINE ? null : Buffer.concat(parts).toString('utf8');
}

const failure = (id, code, message) => ({ jsonrpc: '2.0', id, error: { code, message } });

/** Sends one message and returns the answer for the client, or null when it expects none. */
async function forward(session, line) {
  if (line === null) return failure(null, -32600, 'Request too large');
  if (line.trim() === '') return null;
  let message;
  try {
    message = JSON.parse(line);
  } catch {
    return failure(null, -32700, 'Parse error');
  }
  if (Array.isArray(message)) return failure(null, -32600, 'Batch requests are unsupported');
  const wantsAnswer = message !== null && typeof message === 'object' && 'id' in message;
  let answer;
  try {
    const reply = await send(session, line);
    answer = reply.status === 200 ? object(reply.text) : null;
    if (!answer) answer = failure(message?.id, -32000, reason(reply) ?? `Invalid response from Kanboard MCP endpoint (HTTP ${reply.status})`);
  } catch (error) {
    answer = failure(message?.id, -32000, error instanceof Stop ? error.message : 'The request to Kanboard failed.');
  }
  if (!wantsAnswer) return null;
  const version = answer.result?.protocolVersion;
  if (message.method === 'initialize' && /^\d{4}-\d{2}-\d{2}$/.test(version)) session.protocol = version;
  return answer;
}

/** Tries again when the board is busy for a moment: it refuses before running anything, so nothing happens twice. */
async function send(session, line) {
  for (let attempt = 1; ; ++attempt) {
    const { url, key } = machine();
    const headers = { Authorization: `Bearer ${session.username}:${key}` };
    if (session.protocol) headers['MCP-Protocol-Version'] = session.protocol;
    const reply = await post(`${url}/mcp`, headers, line);
    const wait = Number(reply.headers.get('retry-after'));
    if (reply.status !== 429 || !(wait > 0 && wait <= 2) || attempt === 5) return reply;
    await new Promise((resolve) => setTimeout(resolve, wait * 1000 * (0.5 + Math.random())));
  }
}

function object(text) {
  try {
    const value = JSON.parse(text);
    return value !== null && typeof value === 'object' && !Array.isArray(value) ? value : null;
  } catch {
    return null;
  }
}

// ── Start ───────────────────────────────────────────────────────────────────────────────────────────────────────────

const COMMANDS = { connect: [connect, 1], rotate: [rotate, 0], status: [status, 0], mcp: [mcp, 1] };
const [name, ...args] = process.argv.slice(2);
try {
  const [command, count] = Object.hasOwn(COMMANDS, name ?? '') ? COMMANDS[name] : [];
  if (!command || args.length !== count) throw new Stop(USAGE, { exit: 2 });
  await command(...args);
} catch (error) {
  if (!(error instanceof Stop)) throw error;
  say(error.message.startsWith('Usage') ? error.message : `kb-key: ${error.message}`);
  process.exitCode = error.exit;
}
