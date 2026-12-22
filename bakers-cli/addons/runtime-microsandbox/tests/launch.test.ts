import { spawn } from 'node:child_process';
import {
  chmodSync,
  existsSync,
  mkdirSync,
  mkdtempSync,
  readFileSync,
  rmSync,
  writeFileSync,
} from 'node:fs';
import {
  createServer,
  type IncomingMessage,
  request,
  type Server,
  type ServerResponse,
} from 'node:http';
import { connect } from 'node:net';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';

const launcher = fileURLToPath(new URL('../launch.mjs', import.meta.url));
let root: string;
let server: Server;
let port: number;
/** The launcher `running` started, a process group of its own with its msb. */
let group: number | undefined;
/** What the tool server answers; a test replaces it. */
let answer: (req: IncomingMessage, res: ServerResponse) => void;
beforeEach(async () => {
  root = mkdtempSync(join(tmpdir(), 'bb-msb-launch-'));
  mkdirSync(join(root, 'bin'));
  mkdirSync(join(root, 'home'));
  answer = (_req, res) => res.end('tools-ok');
  server = createServer((req, res) => answer(req, res));
  await new Promise<void>((done) => server.listen(0, '127.0.0.1', done));
  port = (server.address() as { port: number }).port;
  // A stand-in msb: records what it got and calls the tool socket like the guest relay would.
  writeFileSync(
    join(root, 'bin/msb'),
    `#!${process.execPath}
const fs = require('node:fs');
const http = require('node:http');
const [verb, file, socketPath] = process.argv.slice(2);
if (verb === 'put') {
  fs.writeFileSync(file, fs.readFileSync(0));
  process.exit(0);
}
const out = { env: process.env, envFile: fs.readFileSync(file, 'utf8') };
if (process.argv[6]) fs.writeFileSync(process.argv[6], '');
const ask = () => http.get({ socketPath: socketPath, path: '/mcp' }, (res) => {
  let body = '';
  res.on('data', (c) => (body += c));
  res.on('end', () => {
    out.tools = body;
    fs.writeFileSync(process.argv[5], JSON.stringify(out));
    process.exit(7);
  });
});
process.argv[6] ? setTimeout(ask, 700) : ask();
`,
  );
  chmodSync(join(root, 'bin/msb'), 0o755);
});
afterEach(() => {
  // A failed test leaves them running.
  try {
    if (group) process.kill(-group, 'SIGKILL');
  } catch {
    // Already ended.
  }
  group = undefined;
  server.closeAllConnections();
  server.close();
  rmSync(root, { recursive: true, force: true });
});

it('hands the guest its env over stdin, msb only its own keys, and relays the tool port', async () => {
  const planPath = join(root, 'home.launch.json');
  const out = join(root, 'out.json');
  writeFileSync(
    planPath,
    JSON.stringify({
      putEnv: ['put', join(root, 'guest.env')],
      argv: [
        'run',
        join(root, 'guest.env'),
        join(root, 'home.tools.sock'),
        out,
      ],
      msbHome: '/srv/msb',
      hostPath: join(root, 'bin'),
      guestKeys: ['BAKERS_RUN_TOKEN', 'ODD'],
      tools: { socket: join(root, 'home.tools.sock'), port },
    }),
  );
  const child = spawn(process.execPath, [launcher, planPath], {
    env: {
      PATH: '/guest/only',
      TERM: 'xterm-256color',
      BAKERS_RUN_TOKEN: 'run-token',
      ODD: "it's $HOME",
      ANTHROPIC_API_KEY: 'sk-test-secret',
      UNRELATED_SECRET: 'nope',
    },
    stdio: 'pipe',
  });
  const code = await new Promise((done) => child.on('exit', done));
  expect(code).toBe(7);
  const seen = JSON.parse(readFileSync(out, 'utf8'));
  expect(seen.tools).toBe('tools-ok');
  // msb itself: its state directory, the terminal, the host PATH; never the guest's run env.
  expect(seen.env.ANTHROPIC_API_KEY).toBeUndefined();
  expect(seen.env.MSB_HOME).toBe('/srv/msb');
  expect(seen.env.TERM).toBe('xterm-256color');
  expect(seen.env.PATH).toBe(join(root, 'bin'));
  expect(seen.env.BAKERS_RUN_TOKEN).toBeUndefined();
  expect(seen.env.UNRELATED_SECRET).toBeUndefined();
  // The guest's file: run keys and terminal, quoted for sh; no credential.
  expect(seen.envFile).toContain("BAKERS_RUN_TOKEN='run-token'");
  expect(seen.envFile).toContain(`ODD='it'\\''s $HOME'`);
  expect(seen.envFile).toContain("TERM='xterm-256color'");
  expect(seen.envFile).not.toContain('sk-test-secret');
  expect(seen.envFile).not.toContain('UNRELATED_SECRET');
  // Nothing is left behind once msb exits.
  expect(existsSync(join(root, 'home.tools.sock'))).toBe(false);
  expect(existsSync(planPath)).toBe(false);
});

it("leaves a newer launcher's socket alone when an older one ends", async () => {
  const socket = join(root, 'vm.sock');
  const launch = (id: string, ...more: string[]) => {
    const plan = join(root, `${id}.launch`);
    const out = join(root, `${id}.json`);
    writeFileSync(
      plan,
      JSON.stringify({
        putEnv: ['put', join(root, `${id}.env`)],
        argv: ['run', join(root, `${id}.env`), socket, out, ...more],
        hostPath: join(root, 'bin'),
        msbHome: '/srv/msb',
        guestKeys: [],
        tools: { socket, port },
      }),
    );
    const child = spawn(process.execPath, [launcher, plan], { stdio: 'pipe' });
    const ended = new Promise((done) => child.on('exit', done));
    return { child, ended, out };
  };
  const started = join(root, 'started');
  const old = launch('old', started);
  await vi.waitFor(() => expect(existsSync(started)).toBe(true));
  const newStarted = join(root, 'new-started');
  const next = launch('next', newStarted);
  await vi.waitFor(() => expect(existsSync(newStarted)).toBe(true));
  old.child.kill('SIGTERM');
  await old.ended;
  await next.ended;
  expect(JSON.parse(readFileSync(next.out, 'utf8')).tools).toBe('tools-ok');
  expect(existsSync(socket)).toBe(false);
});

const TOKEN = 'real-run-token';
/** A launcher whose msb stays up until the test ends it, and calls through its socket. */
const running = async (tools = true) => {
  const socket = join(root, 'vm.sock');
  const envFile = join(root, 'guest.env');
  const planPath = join(root, 'run.launch');
  const seen = join(root, 'seen.json');
  writeFileSync(
    join(root, 'bin/msb'),
    `#!${process.execPath}
const fs = require('node:fs');
if (process.argv[2] === 'put') {
  fs.writeFileSync(process.argv[3], fs.readFileSync(0));
  process.exit(0);
}
fs.writeFileSync(process.argv[3], JSON.stringify({ argv: process.argv, env: process.env }));
setInterval(() => {}, 1000);
`,
  );
  const plan = JSON.stringify({
    putEnv: ['put', envFile],
    argv: ['run', seen],
    hostPath: join(root, 'bin'),
    msbHome: '/srv/msb',
    guestKeys: ['BAKERS_CONDUCTOR_TOKEN'],
    ...(tools ? { tools: { socket, port } } : {}),
  });
  writeFileSync(planPath, plan);
  const child = spawn(process.execPath, [launcher, planPath], {
    env: { BAKERS_CONDUCTOR_TOKEN: TOKEN },
    stdio: 'pipe',
    detached: true,
  });
  group = child.pid;
  const ended = new Promise((done) => child.on('exit', done));
  await vi.waitFor(() => JSON.parse(readFileSync(seen, 'utf8')));
  return {
    plan,
    guestEnv: readFileSync(envFile, 'utf8'),
    msb: readFileSync(seen, 'utf8'),
    socket,
    call: (headers: Record<string, string> = {}, body = '') => {
      const req = request({
        socketPath: socket,
        path: '/mcp?run=1',
        method: 'POST',
        headers,
      });
      const res = new Promise<IncomingMessage>((done, failed) =>
        req.on('response', done).on('error', failed),
      );
      req.end(body);
      return { req, res };
    },
    stop: async () => {
      child.kill('SIGTERM');
      await ended;
    },
  };
};
const textOf = async (res: IncomingMessage) => {
  let text = '';
  for await (const chunk of res) text += chunk;
  return text;
};

it.each([
  true,
  false,
])('keeps the run token on the host (tool relay: %s)', async (tools) => {
  const run = await running(tools);
  expect(run.guestEnv).toContain("BAKERS_CONDUCTOR_TOKEN='msb-relay'");
  for (const seen of [run.guestEnv, run.msb, run.plan])
    expect(seen).not.toContain(TOKEN);
  await run.stop();
});

it.each([
  ['replaces the placeholder', { authorization: 'Bearer msb-relay' }],
  ['adds a missing header', {}],
])('authorizes the guest with the real token: %s', async (_case, headers) => {
  answer = async (req, res) => {
    const body = await textOf(req);
    res.writeHead(202, { 'x-answer': 'yes' });
    res.end(
      JSON.stringify([
        req.method,
        req.url,
        req.headers.authorization,
        req.headers['x-guest'],
        body,
      ]),
    );
  };
  const run = await running();
  const res = await run.call({ ...headers, 'x-guest': 'kept' }, 'ping').res;
  expect(res.statusCode).toBe(202);
  expect(res.headers['x-answer']).toBe('yes');
  expect(JSON.parse(await textOf(res))).toEqual([
    'POST',
    '/mcp?run=1',
    `Bearer ${TOKEN}`,
    'kept',
    'ping',
  ]);
  await run.stop();
});

it('passes a streamed answer on in pieces', async () => {
  let finish = () => {};
  answer = (_req, res) => {
    res.write('first');
    finish = () => res.end('last');
  };
  const run = await running();
  const res = await run.call().res;
  // The answer is still open here, so a buffering relay would never deliver this.
  const [first] = await new Promise<Buffer[]>((done) =>
    res.once('data', (chunk) => done([chunk])),
  );
  expect(String(first)).toBe('first');
  finish();
  expect(await textOf(res)).toBe('last');
  await run.stop();
});

it('passes the headers of a silent answer on at once', async () => {
  answer = (_req, res) => res.writeHead(202).flushHeaders();
  const run = await running();
  const res = await run.call().res;
  expect(res.statusCode).toBe(202);
  res.on('error', () => {});
  await run.stop();
});

it.each([
  ['before the answer', false],
  ['during the answer', true],
])('ends the tool call when the guest hangs up %s', async (_case, begun) => {
  let arrived = () => {};
  const asked = new Promise<void>((done) => {
    arrived = done;
  });
  const closed = new Promise<void>((done) => {
    answer = (_req, res) => {
      res.on('close', done);
      if (begun) res.write('first');
      arrived();
    };
  });
  const run = await running();
  const { req, res } = run.call();
  const answered = res.then(
    (r) => r.on('error', () => {}),
    () => {},
  );
  await asked;
  if (begun) await answered;
  req.destroy();
  await closed;
  await run.stop();
});

it('ends with msb while a tool call is still open', async () => {
  const asked = new Promise<void>((done) => {
    answer = () => done();
  });
  const run = await running();
  const failed = run.call().res.catch((err: Error) => err);
  await asked;
  await run.stop();
  expect(await failed).toBeInstanceOf(Error);
});

it('survives a request that announces a trailer without a body', async () => {
  const run = await running();
  // By hand: Node's own client refuses to send this.
  const raw = connect(run.socket);
  raw.on('error', () => {});
  raw.write(
    'GET /mcp HTTP/1.1\r\nHost: guest\r\nTrailer: x-sum\r\nConnection: close\r\n\r\n',
  );
  let text = '';
  raw.on('data', (chunk) => {
    text += chunk;
  });
  await new Promise((done) => raw.on('close', done));
  expect(text).toContain('200 OK');
  expect(await textOf(await run.call().res)).toBe('tools-ok');
  await run.stop();
});

it('answers 502 when the tool server is unreachable', async () => {
  const run = await running();
  await new Promise((done) => server.close(done));
  expect((await run.call().res).statusCode).toBe(502);
  await run.stop();
});
