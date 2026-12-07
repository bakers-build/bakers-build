import { execFileSync } from 'node:child_process';
import {
  existsSync,
  mkdirSync,
  mkdtempSync,
  rmSync,
  writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import type {
  BbRuntime,
  RuntimeLaunch,
  RuntimeRun,
} from '@bakers-build/conductor/contract';
import { createRunClone, loadRunClone } from '@bakers-build/core';
import { afterEach, beforeEach, expect, it } from 'vitest';
import { type SbxDeps, sbxRuntime } from '../src/backend.js';

const TOKEN = 'run-token-0123456789';
const git = (cwd: string, ...args: string[]) =>
  execFileSync('git', args, { cwd, encoding: 'utf8', stdio: 'pipe' }).trim();

let root: string;
let parent: string;
let workspace: string;
let daemon: string;
let calls: Array<{
  file: string;
  args: string[];
  env?: Record<string, string>;
  input?: string;
}>;
let sandboxes: Set<string>;

beforeEach(() => {
  root = mkdtempSync(join(tmpdir(), 'bb-runtime-sbx-'));
  parent = join(root, 'parent');
  mkdirSync(parent);
  git(parent, 'init', '-q', '-b', 'main');
  writeFileSync(join(parent, 'file'), 'base');
  git(parent, 'add', '.');
  git(
    parent,
    '-c',
    'user.name=t',
    '-c',
    'user.email=t@t',
    'commit',
    '-qm',
    'base',
  );
  git(parent, 'branch', 'bakers/bb-7');
  workspace = join(parent, '.bakers-worktrees/bakers/bb-7');
  createRunClone({ parent, workspace, branch: 'bakers/bb-7' });
  // Stands in for the sandbox's Git daemon that `sbx create --clone` registers.
  daemon = join(root, 'daemon.git');
  git(root, 'clone', '-q', '--bare', parent, daemon);
  calls = [];
  sandboxes = new Set();
});
afterEach(() => rmSync(root, { recursive: true, force: true }));

const exec: SbxDeps['exec'] = async (file, args, opts) => {
  calls.push({ file, args, ...opts });
  if (file === 'git') return { stdout: `${daemon}\n` };
  if (args[0] === 'ls') return { stdout: [...sandboxes].join('\n') };
  if (args[0] === 'create')
    sandboxes.add(args[args.indexOf('--name') + 1] as string);
  if (args[0] === 'rm') sandboxes.delete(args.at(-1) as string);
  return { stdout: '' };
};

const runtime = (options = {}) =>
  sbxRuntime(
    { allowHosts: ['ftp.drupal.org', 'registry.npmjs.org'], ...options },
    {
      exec,
      logger: { debug() {}, info() {}, warn() {}, error() {} },
      cachePath: join(root, 'cache'),
      bootstrap: '#!/bin/sh\necho install ddev\n',
    },
  );

const ticket = () => ({
  uuid: 't-7',
  identifier: 'BB-7',
  worktreePath: workspace,
});
const runOf = (uuid: string): RuntimeRun => ({ uuid, id: 1, ticket: ticket() });
const agent = { secrets: { CLAUDE_CODE_OAUTH_TOKEN: 'oauth-secret' } };
const modelApi = {
  target: 'https://api.anthropic.com',
  baseUrlEnv: 'ANTHROPIC_BASE_URL',
  keyEnv: 'ANTHROPIC_API_KEY',
  auth: {
    CLAUDE_CODE_OAUTH_TOKEN: { set: { authorization: 'Bearer {value}' } },
  },
  credentialHint: 'set CLAUDE_CODE_OAUTH_TOKEN',
};

/** One run's start, as the conductor drives it: prepareRun, toolsUrl, wrap. */
async function start(rt: BbRuntime, uuid: string, harness = 'claude') {
  const run = runOf(uuid);
  const prepared = await rt.prepareRun?.(run, { ...agent, modelApi });
  const url = rt.toolsUrl?.('http://127.0.0.1:4711/');
  const launch: RuntimeLaunch = {
    command: 'claude --go',
    env: {
      PATH: '/host/bin',
      HOME: '/home/host',
      BAKERS_WORKTREE_PATH: workspace,
      BAKERS_CONDUCTOR_URL: url as string,
      BAKERS_CONDUCTOR_TOKEN: TOKEN,
      ...prepared?.env,
    },
    workspacePath: workspace,
    run,
    harness,
    modelApi,
    secrets: agent.secrets,
    ...(prepared ? { homePath: prepared.homePath } : {}),
    readPaths: [join(workspace, '.bakers')],
    writePaths: [],
  };
  return { prepared, url, wrapped: await rt.wrap(launch) };
}

const sbx = (verb: string) =>
  calls.filter((c) => c.file === 'sbx' && c.args[0] === verb);

it('creates one sandbox per ticket and reuses it for the next run', async () => {
  const rt = runtime();
  const first = await start(rt, 'run-1');
  await start(rt, 'run-2');
  expect(sbx('create')).toHaveLength(1);
  expect(sbx('create')[0]?.args).toEqual(
    expect.arrayContaining([
      '--clone',
      '--name',
      expect.stringMatching(/-bb-7$/),
      'claude',
      parent,
    ]),
  );
  // The claude kit, cloning the parent checkout.
  expect(sbx('create')[0]?.args.slice(-3, -1)).toEqual(['claude', parent]);
  // The run home lives in the ticket's directory, which the sandbox mounts.
  expect(sbx('create')[0]?.args.at(-1)).toBe(
    join(first.prepared?.homePath as string, '../..'),
  );
  // A fresh runtime (a conductor restart) also reuses it.
  await start(runtime(), 'run-3');
  expect(sbx('create')).toHaveLength(1);
});

it('removes the sandbox and its ticket files when the ticket is removed', async () => {
  const rt = runtime();
  const { prepared } = await start(rt, 'run-1');
  const name = [...sandboxes][0] as string;
  await rt.removeTicket?.({ uuid: 't-7', worktreePath: workspace });
  expect(sbx('rm').map((c) => c.args)).toEqual([['rm', '-f', name]]);
  expect(existsSync(prepared?.homePath as string)).toBe(false);
  expect(rt.hostCommand?.(workspace, 'up')).toBeUndefined();
});

it('bootstraps a new sandbox once, as root, and allows the configured hosts', async () => {
  const rt = runtime();
  await start(rt, 'run-1');
  await start(rt, 'run-2');
  const name = [...sandboxes][0] as string;
  const bootstraps = calls.filter((c) => c.input?.includes('install ddev'));
  expect(bootstraps).toHaveLength(1);
  expect(bootstraps[0]?.args).toEqual([
    'exec',
    '-i',
    '-u',
    'root',
    name,
    'sh',
    '-s',
  ]);
  expect(sbx('policy').map((c) => c.args)).toEqual([
    ['policy', 'allow', 'network', '--sandbox', name, 'ftp.drupal.org'],
    ['policy', 'allow', 'network', '--sandbox', name, 'registry.npmjs.org'],
  ]);
});

it('runs provisioning commands inside the ticket sandbox, arguments forwarded', async () => {
  const rt = runtime();
  await start(rt, 'run-1');
  const name = [...sandboxes][0] as string;
  expect(
    rt.hostCommand?.(workspace, "bash .bakers/provision.sh 'recipe-test'"),
  ).toBe(
    `sbx exec -w '${workspace}' -e BAKERS_WORKTREE_PATH -e BAKERS_RUNTIME_ISOLATES '${name}' sh -c 'bash .bakers/provision.sh '\\''recipe-test'\\''' sh "$@"`,
  );
  expect(rt.hostCommand?.(join(root, 'other'), 'up')).toBeUndefined();
});

it('hands the run clone the sandbox remote and the ticket branch to the sandbox', async () => {
  await start(runtime(), 'run-1');
  const record = loadRunClone(workspace);
  expect(record?.sandboxRemote).toBe(daemon);
  expect(git(daemon, 'rev-parse', 'refs/bakers/sync/head')).toBe(
    record?.expected,
  );
});

it('registers the tool server per run through the gateway and keeps the run token out', async () => {
  const rt = runtime();
  const { url, wrapped } = await start(rt, 'run-1');
  expect(url).toBe('http://mcp-gateway.docker.internal/mcp');
  const server = sbx('mcp')[0]?.args[2] as string;
  expect(sbx('mcp').map((c) => c.args)).toEqual([
    [
      'mcp',
      'add',
      server,
      '--url',
      'http://127.0.0.1:4711/',
      '--skip-ssrf-check',
      '--skip-auth',
      '--header',
      'Authorization: Bearer ${token}',
    ],
    ['mcp', 'load'],
  ]);
  expect(sbx('secret')).toEqual([
    {
      file: 'sbx',
      args: ['secret', 'set', `mcp:${server}:token`],
      input: TOKEN,
    },
  ]);
  expect(wrapped.command).not.toContain(TOKEN);
  expect(Object.values(wrapped.env)).not.toContain(TOKEN);
  expect(JSON.stringify(calls.filter((c) => c.input !== TOKEN))).not.toContain(
    TOKEN,
  );

  calls = [];
  await rt.cleanup({ uuid: 'run-1', id: 1 });
  expect(calls.map((c) => c.args)).toEqual([
    ['mcp', 'rm', server],
    ['secret', 'rm', `mcp:${server}:token`],
  ]);
});

it('passes the model credential by name into the agent exec only', async () => {
  const { wrapped } = await start(runtime(), 'run-1');
  const name = [...sandboxes][0] as string;
  expect(wrapped.command).toMatch(
    new RegExp(
      `^sbx exec -it -w '${workspace}' -e 'HOME=[^']+' (-e [A-Z_]+ )+'${name}' sh -c 'claude --go'$`,
    ),
  );
  expect(wrapped.command).toContain('-e CLAUDE_CODE_OAUTH_TOKEN ');
  expect(wrapped.command).not.toContain('oauth-secret');
  expect(wrapped.env.CLAUDE_CODE_OAUTH_TOKEN).toBe('oauth-secret');
  // Host-only values stay out; the sandbox keeps its own PATH and HOME is the run home.
  expect(wrapped.command).not.toContain('-e PATH ');
  expect(wrapped.env).not.toHaveProperty('HOME');
  expect(wrapped.command).toMatch(/ -e 'HOME=[^']*\/runs\/run-1' /);
  // The create of the sandbox never sees the credential.
  expect(JSON.stringify(sbx('create'))).not.toContain('oauth-secret');
});

it('refuses an agent other than claude, naming the runtime', async () => {
  await expect(start(runtime(), 'run-1', 'codex')).rejects.toThrow(
    'runtime-sbx: only the claude agent runs in an sbx sandbox',
  );
});
