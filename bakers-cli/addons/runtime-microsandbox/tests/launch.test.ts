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
import { createServer, type Server } from 'node:http';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';

const launcher = fileURLToPath(new URL('../launch.mjs', import.meta.url));
let root: string;
let server: Server;
let port: number;
beforeEach(async () => {
  root = mkdtempSync(join(tmpdir(), 'bb-msb-launch-'));
  mkdirSync(join(root, 'bin'));
  mkdirSync(join(root, 'home'));
  server = createServer((_req, res) => res.end('tools-ok'));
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
