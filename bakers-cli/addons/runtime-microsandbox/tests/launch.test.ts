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
import { afterEach, beforeEach, expect, it } from 'vitest';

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
const plan = JSON.parse(fs.readFileSync(process.env.PLAN, 'utf8'));
const out = { argv: process.argv.slice(2), env: process.env, envFile: fs.readFileSync(plan.envFile, 'utf8'), envFileMode: fs.statSync(plan.envFile).mode & 0o777 };
http.get({ socketPath: plan.tools.socket, path: '/mcp' }, (res) => {
  let body = '';
  res.on('data', (c) => (body += c));
  res.on('end', () => {
    out.tools = body;
    fs.writeFileSync(process.env.OUT, JSON.stringify(out));
    process.exit(7);
  });
});
`,
  );
  chmodSync(join(root, 'bin/msb'), 0o755);
});
afterEach(() => {
  server.close();
  rmSync(root, { recursive: true, force: true });
});

it('hands the guest its env in a private file, msb only its own keys, and relays the tool port', async () => {
  const planPath = join(root, 'home.launch.json');
  const out = join(root, 'out.json');
  writeFileSync(
    planPath,
    JSON.stringify({
      argv: ['run', '--name', 'bb-run-x'],
      hostPath: join(root, 'bin'),
      envFile: join(root, 'home/.bb-run.env'),
      guestKeys: ['BAKERS_RUN_TOKEN', 'ODD'],
      clientKeys: ['MSB_HOME', 'ANTHROPIC_API_KEY', 'PLAN', 'OUT'],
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
      MSB_HOME: '/srv/msb',
      UNRELATED_SECRET: 'nope',
      PLAN: planPath,
      OUT: out,
    },
    stdio: 'pipe',
  });
  const code = await new Promise((done) => child.on('exit', done));
  expect(code).toBe(7);
  const seen = JSON.parse(readFileSync(out, 'utf8'));
  expect(seen.argv).toEqual(['run', '--name', 'bb-run-x']);
  expect(seen.tools).toBe('tools-ok');
  // msb itself: its keys, the terminal, the host PATH; never the guest's run env.
  expect(seen.env.ANTHROPIC_API_KEY).toBe('sk-test-secret');
  expect(seen.env.MSB_HOME).toBe('/srv/msb');
  expect(seen.env.TERM).toBe('xterm-256color');
  expect(seen.env.PATH).toBe(join(root, 'bin'));
  expect(seen.env.BAKERS_RUN_TOKEN).toBeUndefined();
  expect(seen.env.UNRELATED_SECRET).toBeUndefined();
  // The guest's file: run keys and terminal, quoted for sh; no credential.
  expect(seen.envFileMode).toBe(0o600);
  expect(seen.envFile).toContain("BAKERS_RUN_TOKEN='run-token'");
  expect(seen.envFile).toContain(`ODD='it'\\''s $HOME'`);
  expect(seen.envFile).toContain("TERM='xterm-256color'");
  expect(seen.envFile).not.toContain('sk-test-secret');
  expect(seen.envFile).not.toContain('UNRELATED_SECRET');
  // Nothing is left behind once msb exits.
  expect(existsSync(join(root, 'home/.bb-run.env'))).toBe(false);
  expect(existsSync(join(root, 'home.tools.sock'))).toBe(false);
  expect(existsSync(`${planPath}.pid`)).toBe(false);
});
