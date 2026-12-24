import { execFileSync, spawnSync } from 'node:child_process';
import {
  existsSync,
  mkdirSync,
  mkdtempSync,
  readFileSync,
  realpathSync,
  rmSync,
  writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import {
  ensureSlot,
  lockWarm,
  sandboxFor,
  sandboxPrefix,
  warmDir,
  warmName,
  writeWarm,
} from '@bakers-build/addon-runtime-vm';
import type {
  BbRuntime,
  RuntimeLaunch,
  RuntimeRun,
} from '@bakers-build/conductor/contract';
import {
  createRunClone,
  isDispatchBlocked,
  loadRunClone,
  runCloneTip,
  transferIsolatedCommit,
} from '@bakers-build/core';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import {
  type SbxDeps,
  STARTUP_FAILURE_SCRIPT,
  STARTUP_LOG,
  sbxRuntime,
} from '../src/backend.js';
import {
  DDEV_PROXY_SCRIPT,
  DDEV_ROUTER_BIND_SCRIPT,
  DDEV_WEB_BIND_SCRIPT,
} from '../src/ddev-proxy.js';
import { archiveOf } from '../src/warm.js';

const TOKEN = 'run-token-0123456789';
const git = (cwd: string, ...args: string[]) =>
  execFileSync('git', args, { cwd, encoding: 'utf8', stdio: 'pipe' }).trim();

let root: string;
let parent: string;
let workspace: string;
let gitDir: string;
/** Stands in for the workspace path on the sandbox's own disk. */
let vm: string;
/** Set while the sandbox's mount of the Git directory is stale: until a stop, or for good. */
let staleMount: 'until-stop' | 'always' | undefined;
let calls: Array<{
  file: string;
  args: string[];
  env?: Record<string, string>;
  input?: string;
}>;
let sandboxes: Set<string>;
/** What `sbx ls --json` reports as a sandbox's mounts. */
let mountsOf: Record<string, string[] | null>;
/** Those `sbx ls` reports as stopped. */
let stoppedNames: Set<string>;
/** The host's command lines, as `ps` prints them. */
let processes: string[];
/** What `sbx template ls` lists. */
let templates: Set<string>;
let failCreate: boolean;
let lsFails: boolean;
let failCleanup: boolean;
let noNode: boolean;
let failSetCustom: boolean;
let failOn: ((args: string[]) => boolean) | undefined;
/** What the sandbox's startup log says of a failed kit command. */
let startupFailure: string;
let warnings: unknown[][];
/** `sbx policy log --json` output; unverified shape (sbx documents no fields). */
let policyLog: string;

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
  ({ gitDir } = refresh());
  // The CLI build and what the launches read and write.
  for (const path of [
    join(root, 'cli'),
    join(root, 'codex-home/sessions'),
    join(workspace, '.bakers'),
  ])
    mkdirSync(path, { recursive: true });
  vm = join(root, 'vm');
  staleMount = undefined;
  calls = [];
  sandboxes = new Set();
  stoppedNames = new Set();
  mountsOf = {};
  processes = [];
  templates = new Set();
  failCreate = false;
  lsFails = false;
  failCleanup = false;
  noNode = false;
  failSetCustom = false;
  failOn = undefined;
  startupFailure = '';
  warnings = [];
  policyLog = '{"allowed":[],"blocked":[]}';
});
afterEach(() => rmSync(root, { recursive: true, force: true }));

/** What the workspace addon does before each run. */
const refresh = (shared = false) =>
  createRunClone({ parent, workspace, branch: 'bakers/bb-7', shared });

const exec: SbxDeps['exec'] = async (file, args, opts) => {
  calls.push({ file, args, ...opts });
  if (file === 'ps') return { stdout: processes.join('\n') };
  if (args[0] === 'ls' && lsFails) throw new Error('sbx ls failed: timeout');
  if (args[0] === 'ls')
    return {
      stdout: args.includes('--json')
        ? JSON.stringify(
            [...sandboxes].map((name) => ({
              name,
              status: stoppedNames.has(name) ? 'stopped' : 'running',
              mounts: name in mountsOf ? mountsOf[name] : [],
            })),
          )
        : [...sandboxes].join('\n'),
    };
  if (args[0] === 'stop') stoppedNames.add(args[1] as string);
  if (args[0] === 'template' && args[1] === 'ls')
    // As sbx 0.51 prints it: a header, the repository with its registry, the tag in its own column.
    return {
      stdout: [
        'REPOSITORY   TAG   IMAGE ID   FLAVOR   CREATED',
        ...[...templates].map(
          (t) => `docker.io/${t}   latest   c319af1377c8   claude   1s`,
        ),
      ].join('\n'),
    };
  if (args[0] === 'version') return { stdout: 'sbx version v0.51.0\n' };
  if (args[0] === 'policy' && args[1] === 'log') return { stdout: policyLog };
  if (failOn?.(args)) throw new Error(`sbx ${args[0]} failed: exit status 1`);
  if (failSetCustom && args[1] === 'set-custom')
    throw new Error('sbx secret failed: experimental feature disabled');
  if (noNode && args.at(-1) === 'command -v node')
    throw new Error('sbx exec failed: exit status 1');
  if (args[0] === 'create' && failCreate)
    throw new Error('sbx create failed: error: unknown agent');
  if (failCleanup && ['mcp', 'secret'].includes(args[0] as string))
    throw new Error(`sbx ${args[0]} failed: needs --force`);
  if (args[0] === 'create')
    sandboxes.add(args[args.indexOf('--name') + 1] as string);
  if (args[0] === 'rm') sandboxes.delete(args.at(-1) as string);
  if (args[0] === 'template' && args[1] === 'save')
    templates.add(args[3] as string);
  if (args[0] === 'stop' && staleMount === 'until-stop') staleMount = undefined;
  if (args[0] === 'exec' && args.at(-1) === STARTUP_FAILURE_SCRIPT)
    return { stdout: startupFailure };
  if (args[0] === 'exec' && args[1] !== '-w') {
    if (!sandboxes.has(args[1] as string))
      throw new Error(`sbx exec failed: no sandbox ${args[1]}`);
    // Scripts that get the Git directory run for real, on the VM's disk.
    if (args.includes(gitDir)) {
      if (staleMount) throw new Error('fatal: not a git repository');
      execFileSync(
        args[2] as string,
        args.slice(3).map((arg) => (arg === workspace ? vm : arg)),
        { stdio: 'pipe' },
      );
    }
  }
  return { stdout: '' };
};

const runtime = (options = {}, extra: Partial<SbxDeps> = {}) =>
  sbxRuntime(
    {
      allowHosts: ['ftp.drupal.org', 'registry.npmjs.org'],
      // Independent of the test host's RAM.
      maxSandboxes: 10,
      ...options,
    },
    {
      exec,
      logger: {
        debug() {},
        info() {},
        warn: (...args: unknown[]) => {
          warnings.push(args);
        },
        error() {},
      },
      cachePath: join(root, 'cache'),
      cliRoot: join(root, 'cli'),
      ...extra,
    },
  );

const ticket = () => ({
  uuid: 't-7',
  identifier: 'BB-7',
  worktreePath: workspace,
});
const closed = (identifier = 'BB-7', worktreePath = workspace) => ({
  uuid: 't-7',
  identifier,
  worktreePath,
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
async function start(
  rt: BbRuntime,
  uuid: string,
  harness = 'claude',
  overrides: Partial<RuntimeLaunch> = {},
) {
  const run = runOf(uuid);
  const { env: extraEnv, ...info } = overrides;
  const prepared = await rt.prepareRun?.(run, { ...agent, modelApi, ...info });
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
      ...extraEnv,
    },
    workspacePath: workspace,
    run,
    harness,
    modelApi,
    secrets: agent.secrets,
    ...(prepared ? { homePath: prepared.homePath } : {}),
    readPaths: [join(workspace, '.bakers')],
    writePaths: [],
    ...info,
  };
  return { prepared, url, wrapped: await rt.wrap(launch) };
}

const sbx = (verb: string) =>
  calls.filter((c) => c.file === 'sbx' && c.args[0] === verb);

const policyAllows = () =>
  sbx('policy')
    .filter((c) => c.args[1] === 'allow')
    .map((c) => c.args);

const TRIM = 'sync; echo 3 > /proc/sys/vm/drop_caches';
const trimArgs = (name: string) => [
  'exec',
  name,
  'sh',
  '-c',
  `sudo -n sh -c '${TRIM}'`,
];
const trims = () =>
  sbx('exec').filter((c) => c.args.at(-1)?.includes('drop_caches'));

it('creates one sandbox per ticket and reuses it for the next run', async () => {
  const rt = runtime();
  const first = await start(rt, 'run-1');
  await start(rt, 'run-2');
  expect(sbx('create')).toHaveLength(1);
  const name = [...sandboxes][0] as string;
  expect(name).toMatch(/-bb-7$/);
  // sbx 0.51: `--static-mcp` takes a value; bare, it swallowed `--name`.
  expect(sbx('create')[0]?.args).toEqual([
    'create',
    '--static-mcp',
    'none',
    '--name',
    name,
    // Defaults when none are configured: one ticket never takes half the host.
    '-m',
    '8g',
    '--cpus',
    '4',
    'claude',
    // The run home lives in the ticket's directory, which the sandbox mounts.
    join(first.prepared?.homePath as string, '../..'),
    // This ticket's Git directory alone, never `run-git` with other tickets' clones.
    gitDir,
    // The launch command runs the host CLI build (claude-trust.mjs).
    `${join(root, 'cli')}:ro`,
  ]);
  // A fresh runtime (a conductor restart) also reuses it.
  await start(runtime(), 'run-3');
  expect(sbx('create')).toHaveLength(1);
});

it('removes the sandbox and its ticket files when the ticket is removed', async () => {
  const rt = runtime();
  const { prepared } = await start(rt, 'run-1');
  const name = [...sandboxes][0] as string;
  await rt.removeTicket?.(closed());
  expect(sbx('rm').map((c) => c.args)).toEqual([['rm', '-f', name]]);
  expect(existsSync(prepared?.homePath as string)).toBe(false);
  await expect(rt.envCommand?.(workspace, 'up', [])).rejects.toThrow(
    `runtime-sbx: no sandbox for ${workspace} yet`,
  );
});

it('removes a sandbox without a state file by its exact name only', async () => {
  const prefix = sandboxPrefix(join(root, 'cache'));
  sandboxes = new Set(
    ['bb-63', 'bb-631', 'bb-6'].map((key) => `${prefix}${key}`),
  );
  await runtime().removeTicket?.(closed('BB-63', ''));
  expect([...sandboxes]).toEqual([`${prefix}bb-631`, `${prefix}bb-6`]);
});

it('keeps a sandbox of the same name that is recorded for another worktree', async () => {
  const rt = runtime();
  await start(rt, 'run-1');
  await rt.removeTicket?.(closed('BB-7', '/elsewhere/bb-7'));
  await rt.removeTicket?.(closed('BB-7', ''));
  expect(sbx('rm')).toEqual([]);
  expect(sandboxes.size).toBe(1);
});

it('only cleans the files of a sandbox that is already gone', async () => {
  const rt = runtime();
  const { prepared } = await start(rt, 'run-1');
  sandboxes.clear();
  await rt.removeTicket?.(closed());
  expect(sbx('rm')).toEqual([]);
  expect(existsSync(prepared?.homePath as string)).toBe(false);
  expect(sandboxFor(join(root, 'cache'), workspace)).toBeUndefined();
});

it('keeps the record of a sandbox sbx cannot remove and names the operator command', async () => {
  const rt = runtime();
  await start(rt, 'run-1');
  const name = [...sandboxes][0] as string;
  failOn = (args) => args[0] === 'rm';
  const failure = String(
    await rt.removeTicket?.(closed()).catch((err: unknown) => err),
  );
  expect(failure).toContain(name);
  expect(failure).toContain('sbx rm failed: exit status 1');
  expect(failure).toContain(`sbx rm -f ${name}`);
  expect(failure).toContain('sbx daemon restart');
  expect(sandboxFor(join(root, 'cache'), workspace)).toBe(name);
  failOn = undefined;
  await rt.removeTicket?.(closed());
  expect(sandboxes.size).toBe(0);
});

it('keeps a sandbox that holds its commits in a clone of its own and names the command that saves them', async () => {
  const name = `${sandboxPrefix(join(root, 'cache'))}bb-7`;
  sandboxes = new Set([name]);
  mountsOf[name] = ['/projects/shop:/run/sandbox/source:ro'];
  await expect(runtime().removeTicket?.(closed())).rejects.toThrow(
    `sbx exec ${name} true && git -C '/projects/shop' fetch sandbox-${name} 'refs/heads/*:refs/heads/backup/${name}/*' && sbx rm -f ${name}`,
  );
  expect(sandboxes.has(name)).toBe(true);
});

it('keeps a sandbox whose listing does not show its mounts', async () => {
  const name = `${sandboxPrefix(join(root, 'cache'))}bb-7`;
  sandboxes = new Set([name]);
  mountsOf[name] = null;
  await expect(runtime().removeTicket?.(closed())).rejects.toThrow(
    `sbx rm -f ${name}`,
  );
  expect(sandboxes.has(name)).toBe(true);
});

it('sweeps warm-ups nobody holds and lists the idle ticket sandboxes of its own prefix', async () => {
  const cache = join(root, 'cache');
  const prefix = sandboxPrefix(cache);
  const rt = runtime();
  await start(rt, 'run-1');
  const held = `${prefix}warm-shop-0123abcd`;
  const left = `${prefix}warm-shop-4567cdef`;
  for (const name of [
    held,
    left,
    `${prefix}bb-8`,
    `${prefix}bb-9`,
    `${prefix}warm-12`,
    'bb-ffffffff-bb-10',
    'someone-elses',
  ])
    sandboxes.add(name);
  processes = [`sbx exec -it ${prefix}bb-9 sh -c claude`];
  expect(lockWarm(warmDir(cache, 'shop-0123abcd'))).toBe(true);

  expect(await rt.sweepLeftovers?.()).toEqual([
    { identifier: 'bb-7', worktreePath: workspace },
    { identifier: 'bb-8' },
    // A project may have the key WARM.
    { identifier: 'warm-12' },
  ]);
  expect(sbx('rm').map((c) => c.args)).toEqual([['rm', '-f', left]]);
});

it('warns once about a warm-up sandbox it cannot remove, and still lists the others', async () => {
  const prefix = sandboxPrefix(join(root, 'cache'));
  sandboxes = new Set([`${prefix}warm-shop-4567cdef`, `${prefix}bb-8`]);
  failOn = (args) => args[0] === 'rm';
  const rt = runtime();
  await rt.sweepLeftovers?.();
  expect(await rt.sweepLeftovers?.()).toEqual([{ identifier: 'bb-8' }]);
  expect(sbx('rm')).toHaveLength(2);
  expect(warnings).toHaveLength(1);
});

it('sets nothing up inside the sandbox and allows the configured hosts', async () => {
  const rt = runtime();
  await start(rt, 'run-1');
  await start(rt, 'run-2');
  const name = [...sandboxes][0] as string;
  // The image or the project's own provisioning brings the tools: no root exec, no DDEV.
  expect(sbx('exec').map((c) => c.args)).not.toContainEqual(
    expect.arrayContaining(['root']),
  );
  // Only the router and web binds, which let `sbx ports` reach DDEV.
  expect(
    JSON.stringify(
      calls.filter(
        (c) =>
          !c.args.includes(DDEV_ROUTER_BIND_SCRIPT) &&
          !c.args.includes(DDEV_WEB_BIND_SCRIPT),
      ),
    ),
  ).not.toContain('ddev');
  expect(sbx('exec').map((c) => c.args)).toContainEqual([
    'exec',
    name,
    'sh',
    '-c',
    DDEV_WEB_BIND_SCRIPT,
    'sh',
    workspace,
  ]);
  expect(policyAllows()).toEqual([
    ['policy', 'allow', 'network', '--sandbox', name, 'ftp.drupal.org'],
    ['policy', 'allow', 'network', '--sandbox', name, 'registry.npmjs.org'],
  ]);
});

it('passes configured memory and CPUs to sbx create', async () => {
  await start(runtime({ memory: '16g', cpus: 8 }), 'run-1');
  const args = sbx('create')[0]?.args as string[];
  expect(args.slice(args.indexOf('-m'), args.indexOf('claude'))).toEqual([
    '-m',
    '16g',
    '--cpus',
    '8',
  ]);
});

it('creates the sandbox from the configured image', async () => {
  await start(runtime({ image: 'ghcr.io/acme/sbx:1' }), 'run-1');
  const args = sbx('create')[0]?.args as string[];
  expect(args.slice(args.indexOf('-t'), args.indexOf('claude'))).toEqual([
    '-t',
    'ghcr.io/acme/sbx:1',
  ]);
});

it('adds the configured kits after the image, in listed order', async () => {
  await start(
    runtime({
      image: 'ghcr.io/acme/sbx:1',
      kits: ['docker.io/sbx/playwright', '/srv/kits/ddev'],
    }),
    'run-1',
  );
  const args = sbx('create')[0]?.args as string[];
  expect(args.slice(args.indexOf('-t'), args.indexOf('claude'))).toEqual([
    '-t',
    'ghcr.io/acme/sbx:1',
    '--kit',
    'docker.io/sbx/playwright',
    '--kit',
    '/srv/kits/ddev',
  ]);
});

it('passes each kit argument as name=value after the kits', async () => {
  await start(
    runtime({
      kits: ['docker.io/sbx/playwright'],
      kitArgs: { version: '1.61', mode: 'ci' },
    }),
    'run-1',
  );
  const args = sbx('create')[0]?.args as string[];
  expect(args.slice(args.indexOf('--kit'), args.indexOf('claude'))).toEqual([
    '--kit',
    'docker.io/sbx/playwright',
    '--kit-arg',
    'version=1.61',
    '--kit-arg',
    'mode=ci',
  ]);
});

it('holds the ticket for five minutes when the sandbox cannot be created', async () => {
  vi.useFakeTimers({ toFake: ['Date'] });
  try {
    failCreate = true;
    const err = await start(runtime(), 'run-1').catch((e: unknown) => e);
    expect(isDispatchBlocked(err)).toBe(true);
    expect((err as Error).message).toContain('unknown agent');
    if (!isDispatchBlocked(err)) return;
    expect(await err.recheck()).toBe(false);
    vi.setSystemTime(Date.now() + 5 * 60_000);
    expect(await err.recheck()).toBe(true);
  } finally {
    vi.useRealTimers();
  }
});

it('runs command tools inside the ticket sandbox, env forwarded by name', async () => {
  const rt = runtime();
  await start(rt, 'run-1');
  const name = [...sandboxes][0] as string;
  const base = ['BAKERS_WORKTREE_PATH', 'BAKERS_RUNTIME_ISOLATES'];
  // ddev_start, an addon command tool
  expect(await rt.envCommand?.(workspace, 'ddev start', base)).toBe(
    `sbx exec -w '${workspace}' -e BAKERS_WORKTREE_PATH -e BAKERS_RUNTIME_ISOLATES '${name}' sh -c 'ddev start' sh "$@"`,
  );
  // an after_create hook with the run env's DB_URL
  expect(
    await rt.envCommand?.(workspace, 'bash .bakers/after-create.sh', [
      ...base,
      'DB_URL',
    ]),
  ).toBe(
    `sbx exec -w '${workspace}' -e BAKERS_WORKTREE_PATH -e BAKERS_RUNTIME_ISOLATES -e DB_URL '${name}' sh -c 'bash .bakers/after-create.sh' sh "$@"`,
  );
  await expect(rt.envCommand?.(join(root, 'other'), 'up', [])).rejects.toThrow(
    'runtime-sbx: no sandbox for',
  );
});

it('hands sbx exec the command and each argument as separate words', async () => {
  const rt = runtime();
  await start(rt, 'run-1');
  const name = [...sandboxes][0] as string;
  const bin = join(root, 'fake-bin');
  mkdirSync(bin, { recursive: true });
  writeFileSync(join(bin, 'sbx'), '#!/bin/sh\nprintf "<%s>" "$@"\n', {
    mode: 0o755,
  });
  const command = `bash .bakers/provision.sh 'recipe-test' -- "$@"`;
  const wrapped = (await rt.envCommand?.(workspace, command, [
    'BAKERS_WORKTREE_PATH',
  ])) as string;
  const argv = execFileSync('sh', ['-c', wrapped, 'sh', 'a b', "it's"], {
    env: { ...process.env, PATH: `${bin}:${process.env.PATH}` },
    encoding: 'utf8',
  });
  expect(argv).toBe(
    `<exec><-w><${workspace}><-e><BAKERS_WORKTREE_PATH><${name}><sh><-c><${command}><sh><a b><it's>`,
  );
});

/** Runs a wrapped command through a fake `sbx` that logs each call and exits `commandExit`, or `trimExit` for the trim. */
function runWrapped(wrapped: string, commandExit: number, trimExit: number) {
  const bin = join(root, 'fake-bin');
  const log = join(root, 'sbx.log');
  mkdirSync(bin, { recursive: true });
  rmSync(log, { force: true });
  writeFileSync(
    join(bin, 'sbx'),
    `#!/bin/sh\necho "$*" >> '${log}'\ncase "$*" in *drop_caches*) echo trim-noise; exit ${trimExit};; esac\necho provisioned\nexit ${commandExit}\n`,
    { mode: 0o755 },
  );
  const result = spawnSync('sh', ['-c', wrapped, 'sh'], {
    env: { ...process.env, PATH: `${bin}:${process.env.PATH}` },
    encoding: 'utf8',
  });
  return {
    ...result,
    calls: readFileSync(log, 'utf8').trim().split('\n'),
  };
}

it('drops the page cache after provision_up only', async () => {
  const rt = runtime();
  await start(rt, 'run-1');
  const name = [...sandboxes][0] as string;
  const up = runWrapped(
    (await rt.envCommand?.(workspace, 'up', [], 'provision_up')) as string,
    0,
    0,
  );
  expect(up.status).toBe(0);
  expect(up.stdout).toBe('provisioned\n');
  expect(up.calls).toHaveLength(2);
  expect(up.calls[1]).toBe(`exec ${name} sh -c sudo -n sh -c '${TRIM}'`);
  for (const key of ['provision_exec.phpunit', undefined])
    expect(
      runWrapped(
        (await rt.envCommand?.(workspace, 'up', [], key)) as string,
        0,
        0,
      ).calls,
    ).toHaveLength(1);
});

it("keeps provision_up's exit code and output when the trim fails", async () => {
  const rt = runtime();
  await start(rt, 'run-1');
  const name = [...sandboxes][0] as string;
  const up = runWrapped(
    (await rt.envCommand?.(workspace, 'up', [], 'provision_up')) as string,
    3,
    1,
  );
  expect(up.status).toBe(3);
  expect(up.stdout).toBe('provisioned\n');
  expect(up.stderr).toBe(`runtime-sbx: page cache trim failed in ${name}\n`);
});

/** A commit the agent makes in its work tree inside the sandbox. */
function commitInside(path: string) {
  writeFileSync(join(vm, path), 'inside');
  git(vm, 'add', '.');
  git(
    vm,
    '-c',
    'user.name=t',
    '-c',
    'user.email=t@t',
    'commit',
    '-qm',
    `inside ${path}`,
  );
  return git(vm, 'rev-parse', 'HEAD');
}

it.each([
  'stopped',
  'removed',
])("starts the next run at the previous run's commit after the sandbox was %s in between", async (how) => {
  const rt = runtime();
  await start(rt, 'run-1');
  const tip = commitInside('work');
  writeFileSync(join(vm, 'file'), 'uncommitted');
  if (how === 'removed') {
    sandboxes.clear();
    rmSync(vm, { recursive: true });
  }

  refresh();
  await start(rt, 'run-2');

  expect(git(parent, 'rev-parse', 'bakers/bb-7')).toBe(tip);
  expect(git(vm, 'rev-parse', 'HEAD')).toBe(tip);
  expect(git(vm, 'branch', '--show-current')).toBe('bakers/bb-7');
  expect(git(vm, 'status', '--porcelain')).toBe('');
  expect(readFileSync(join(vm, 'work'), 'utf8')).toBe('inside');
  expect(sbx('create')).toHaveLength(how === 'removed' ? 2 : 1);
  expect(sbx('stop')).toHaveLength(0);

  const next = commitInside('more');
  expect(transferIsolatedCommit(loadRunClone(workspace)!)).toBe(next);
});

it("reads the run's commits on the host without sbx, also after the sandbox restarted or stopped", async () => {
  await start(runtime(), 'run-1');
  const tip = commitInside('work');
  sandboxes.clear();
  calls = [];
  const record = loadRunClone(workspace)!;
  expect(runCloneTip(record)).toBe(tip);
  expect(transferIsolatedCommit(record)).toBe(tip);
  expect(calls).toEqual([]);
  // The files are on the VM's disk: host tools must not read the workspace as the run's.
  expect(record.hostWorkspace).toBe(false);
});

it('mounts the parent objects read-only for a shared clone', async () => {
  refresh(true);
  const sharedObjects = join(parent, '.git/objects');
  await start(runtime(), 'run-1', 'claude', { sharedObjects });
  const args = sbx('create')[0]?.args as string[];
  expect(args).toContain(`${sharedObjects}:ro`);
  expect(args).not.toContain(join(gitDir, '..'));
});

it('keeps ignored files in the sandbox and drops untracked ones for the next run', async () => {
  const rt = runtime();
  await start(rt, 'run-1');
  writeFileSync(join(vm, '.gitignore'), 'node_modules\n');
  commitInside('work');
  mkdirSync(join(vm, 'node_modules'));
  writeFileSync(join(vm, 'node_modules/dep'), 'x');
  writeFileSync(join(vm, 'scratch'), 'x');
  refresh();
  await start(rt, 'run-2');
  expect(existsSync(join(vm, 'node_modules/dep'))).toBe(true);
  expect(existsSync(join(vm, 'scratch'))).toBe(false);
});

it.each([
  'claude',
  'codex',
])('holds a ticket whose sandbox keeps the commits in its own clone, for a %s run, and names the commands that save them', async (harness) => {
  await start(runtime(), 'run-1');
  const name = [...sandboxes][0] as string;
  const file = join(root, 'cache', `${name}.json`);
  const { mounts, ...state } = JSON.parse(readFileSync(file, 'utf8'));
  // As made with `sbx create --clone`: the Git directory is no mount.
  writeFileSync(
    file,
    JSON.stringify({
      ...state,
      mounts: mounts.filter((m: string) => m !== gitDir),
    }),
  );
  calls = [];

  const err = await start(
    runtime({ kits: ['/srv/kits/ddev'] }),
    'run-2',
    harness,
    harness === 'codex' ? codex() : {},
  ).catch((e: unknown) => e);

  expect(isDispatchBlocked(err)).toBe(true);
  expect((err as Error).message).toContain(
    `sbx exec ${name} true && git --git-dir '${join(parent, '.git')}' fetch --update-head-ok sandbox-${name} 'bakers/bb-7:bakers/bb-7' && sbx rm ${name}`,
  );
  // Nothing that could change the sandbox: the slot claim and the sandbox check only list.
  expect(calls.map((c) => [c.file, ...c.args])).toEqual([
    ['sbx', 'ls', '--json'],
    ['ps', '-Awwo', 'args='],
    ['sbx', 'ls'],
  ]);
});

it('restarts a sandbox once when its mount of the Git directory is stale', async () => {
  const rt = runtime();
  await start(rt, 'run-1');
  const name = [...sandboxes][0] as string;
  staleMount = 'until-stop';
  refresh();
  await start(rt, 'run-2');
  expect(sbx('stop').map((c) => c.args)).toEqual([['stop', name]]);
  expect(git(vm, 'status', '--porcelain')).toBe('');
});

it('holds the ticket when the Git directory stays unreadable after the restart', async () => {
  const rt = runtime();
  await start(rt, 'run-1');
  const name = [...sandboxes][0] as string;
  staleMount = 'always';
  const err = await start(rt, 'run-2').catch((e: unknown) => e);
  expect(isDispatchBlocked(err)).toBe(true);
  expect((err as Error).message).toContain(
    `sandbox ${name} cannot read the run's Git directory ${gitDir}`,
  );
  expect(sbx('stop')).toHaveLength(1);
});

it('registers the tool server per run through the gateway and keeps the run token out', async () => {
  const rt = runtime();
  const { url, wrapped } = await start(rt, 'run-1');
  expect(url).toBe('http://mcp-gateway.docker.internal/mcp');
  const server = sbx('mcp')[0]?.args[2] as string;
  const name = [...sandboxes][0] as string;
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
    ['mcp', 'load', server, '--sandbox', name],
  ]);
  expect(sbx('secret').filter((c) => c.args[2]?.startsWith('mcp:'))).toEqual([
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

  await start(rt, 'run-2');
  const cleanup = (s: string) => [
    ['mcp', 'unload', s, '--sandbox', name],
    ['mcp', 'rm', '--force', s],
    ['secret', 'rm', '--force', `mcp:${s}:token`],
  ];
  calls = [];
  // As the conductor calls it: the run's uuid and id, no ticket.
  await rt.cleanup({ uuid: 'run-1', id: 1 });
  // The running gateway keeps a removed server loaded, so it is unloaded first.
  expect(calls.map((c) => c.args)).toEqual([
    ...cleanup(server),
    ['ls', '--json'],
    trimArgs(name),
  ]);
  expect(warnings).toHaveLength(0);

  // A failing call is logged, and the rest still runs.
  calls = [];
  failCleanup = true;
  await rt.cleanup({ uuid: 'run-2', id: 2 });
  expect(calls.map((c) => c.args)).toEqual([
    ...cleanup(server.replace('run-1', 'run-2')),
    ['ls', '--json'],
    trimArgs(name),
  ]);
  expect(warnings).toHaveLength(3);
  expect(JSON.stringify(warnings[0])).toContain('needs --force');
});

it('unloads nothing for a run whose tool server was never loaded', async () => {
  const rt = runtime();
  // No conductor token: the dispatch never reached `mcp load`.
  await start(rt, 'run-1', 'claude', { env: { BAKERS_CONDUCTOR_TOKEN: '' } });
  expect(sbx('mcp')).toHaveLength(0);
  calls = [];
  await rt.cleanup({ uuid: 'run-1', id: 1 });
  expect(sbx('mcp').map((c) => c.args[1])).toEqual(['rm']);
  expect(warnings).toHaveLength(0);
});

it('drops the page cache in the ticket sandbox when a run ends', async () => {
  const rt = runtime();
  const { prepared } = await start(rt, 'run-1');
  const name = [...sandboxes][0] as string;
  expect(trims()).toHaveLength(0);
  await rt.cleanup({ uuid: 'run-1', id: 1 });
  expect(trims().map((c) => c.args)).toEqual([trimArgs(name)]);
  expect(existsSync(prepared?.homePath as string)).toBe(false);
  // A run that never reached this sandbox trims nothing.
  calls = [];
  await rt.cleanup({ uuid: 'run-9', id: 9 });
  expect(trims()).toHaveLength(0);
});

it('only warns when the trim fails at run end', async () => {
  const rt = runtime();
  const { prepared } = await start(rt, 'run-1');
  const name = [...sandboxes][0] as string;
  failOn = (args) => args.at(-1)?.includes('drop_caches') ?? false;
  await expect(rt.cleanup({ uuid: 'run-1', id: 1 })).resolves.toBeUndefined();
  expect(sbx('mcp').map((c) => c.args[1])).toContain('rm');
  expect(existsSync(prepared?.homePath as string)).toBe(false);
  expect(warnings).toHaveLength(1);
  expect(JSON.stringify(warnings[0])).toContain(
    `page cache trim failed in ${name}`,
  );
});

it('trims no stopped sandbox at run end: that would start it outside maxSandboxes', async () => {
  const rt = runtime();
  await start(rt, 'run-1');
  stoppedNames.add([...sandboxes][0] as string);
  calls = [];
  await rt.cleanup({ uuid: 'run-1', id: 1 });
  expect(sbx('exec')).toEqual([]);
  expect(warnings).toEqual([]);
});

it('trims nothing when trimPageCache is false', async () => {
  const rt = runtime({ trimPageCache: false });
  await start(rt, 'run-1');
  await rt.cleanup({ uuid: 'run-1', id: 1 });
  expect(trims()).toHaveLength(0);
  expect(
    await rt.envCommand?.(workspace, 'up', [], 'provision_up'),
  ).not.toContain('drop_caches');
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

/** A codex launch: no modelApi; addon-codex's prepareRun puts its API key into the run env. */
const codex = (
  env: Record<string, string> = { CODEX_API_KEY: 'sk-codex' },
): Partial<RuntimeLaunch> => ({
  modelApi: undefined,
  secrets: {},
  env,
  // addon-codex's transcripts directory: a mount a claude sandbox never had.
  writePaths: [join(root, 'codex-home', 'sessions')],
  proxyServices: { CODEX_API_KEY: 'codex-svc' },
});

it('creates the sandbox with the codex workload for a codex run', async () => {
  await start(runtime(), 'run-1', 'codex', codex());
  const args = sbx('create')[0]?.args ?? [];
  expect(args[args.indexOf(gitDir) - 2]).toBe('codex');
  expect(args).not.toContain('claude');
});

it('passes the codex API key by name into the agent exec only', async () => {
  const { wrapped } = await start(runtime(), 'run-1', 'codex', codex());
  expect(wrapped.command).toContain('-e CODEX_API_KEY ');
  expect(wrapped.command).not.toContain('sk-codex');
  // The sbx proxy sets the real key; the sandbox holds a dummy.
  expect(wrapped.env.CODEX_API_KEY).toBe('sk-bakers-sbx-proxy');
});

it('holds a run whose login must be bound from the host, never releasing it', async () => {
  // A ChatGPT login alone: addon-codex binds the host's auth.json instead of a key.
  const err = await start(runtime(), 'run-1', 'codex', {
    ...codex({}),
    bindPaths: [{ source: '/host/.codex/auth.json', target: '/run/auth.json' }],
  }).catch((e: unknown) => e);
  expect(isDispatchBlocked(err)).toBe(true);
  expect((err as Error).message).toMatch(
    /\/run\/auth\.json bound from the host/,
  );
  expect(sbx('create')).toHaveLength(0);
});

it('refuses a write path the shared mount rules protect, before it makes a sandbox', async () => {
  await expect(
    start(runtime(), 'run-1', 'claude', { writePaths: [gitDir] }),
  ).rejects.toMatchObject({ name: 'ProtectedPath' });
  expect(sbx('create')).toHaveLength(0);
  expect(existsSync(join(root, 'cache/slots.json'))).toBe(false);
});

it('holds a ticket whose sandbox runs another workload, naming sbx rm', async () => {
  const rt = runtime();
  await start(rt, 'run-1');
  const name = [...sandboxes][0] as string;
  const err = await start(rt, 'run-2', 'codex', codex()).catch(
    (e: unknown) => e,
  );
  expect(isDispatchBlocked(err)).toBe(true);
  expect((err as Error).message).toContain(
    `runs the claude workload, this run needs codex; remove it with \`sbx rm ${name}\``,
  );
  expect(sbx('create')).toHaveLength(1);
  expect(sbx('rm')).toHaveLength(0);
  // The sandbox stays usable for its own agent.
  await start(rt, 'run-3');
  expect(sbx('create')).toHaveLength(1);
});

it('recreates the sandbox with the new workload once it was removed after a hold', async () => {
  const rt = runtime();
  await start(rt, 'run-1');
  const name = [...sandboxes][0] as string;
  await start(rt, 'run-2', 'codex', codex()).catch(() => {});
  // The operator follows the hold's advice by hand.
  sandboxes.delete(name);
  await start(rt, 'run-3', 'codex', codex());
  expect(sbx('create')).toHaveLength(2);
  expect(sbx('create').at(-1)?.args).toContain('codex');
});

it('adopts the running agent as the workload of a recorded sandbox without one', async () => {
  await start(runtime(), 'run-1', 'codex', codex());
  const name = [...sandboxes][0] as string;
  const file = join(root, 'cache', `${name}.json`);
  const { workload, ...legacy } = JSON.parse(readFileSync(file, 'utf8'));
  expect(workload).toBe('codex');
  writeFileSync(file, JSON.stringify(legacy));
  await start(runtime(), 'run-2', 'codex', codex());
  expect(sbx('create')).toHaveLength(1);
  expect(JSON.parse(readFileSync(file, 'utf8')).workload).toBe('codex');
});

it('reuses a sandbox created with the configured kits', async () => {
  const kits = ['/srv/kits/ddev', '/srv/kits/node'];
  await start(runtime({ kits }), 'run-1');
  await start(runtime({ kits }), 'run-2');
  expect(sbx('create')).toHaveLength(1);
});

it('refuses a sandbox whose kits differ from the configured ones, naming sbx rm', async () => {
  await start(runtime({ kits: ['/srv/kits/ddev'] }), 'run-1');
  const name = [...sandboxes][0] as string;
  const err = await start(
    runtime({ kits: ['/srv/kits/ddev', '/srv/kits/node'] }),
    'run-2',
  ).catch((e: unknown) => e);
  expect(isDispatchBlocked(err)).toBe(true);
  expect(err).toMatchObject({ needsPerson: true });
  expect((err as Error).message).toContain(`remove it with \`sbx rm ${name}\``);
  expect(sbx('create')).toHaveLength(1);
  expect(sbx('rm')).toHaveLength(0);
});

it('refuses a recorded sandbox without kits once kits are configured', async () => {
  await start(runtime(), 'run-1');
  const name = [...sandboxes][0] as string;
  const file = join(root, 'cache', `${name}.json`);
  const { kits: _, ...legacy } = JSON.parse(readFileSync(file, 'utf8'));
  writeFileSync(file, JSON.stringify(legacy));
  const err = await start(runtime({ kits: ['/srv/kits/node'] }), 'run-2').catch(
    (e: unknown) => e,
  );
  expect(isDispatchBlocked(err)).toBe(true);
  expect((err as Error).message).toMatch(/kits .*sbx rm/);
});

it('refuses a sandbox whose local kit changed under the same path, as after a CLI update', async () => {
  const kit = join(root, 'kits', 'ddev');
  mkdirSync(kit, { recursive: true });
  writeFileSync(join(kit, 'ddev.yaml'), 'v1');
  await start(runtime({ kits: [kit] }), 'run-1');
  // sbx gets the directory itself.
  expect(sbx('create')[0]?.args).toContain(kit);
  writeFileSync(join(kit, 'ddev.yaml'), 'v2');
  const err = await start(runtime({ kits: [kit] }), 'run-2').catch(
    (e: unknown) => e,
  );
  expect(isDispatchBlocked(err)).toBe(true);
  expect((err as Error).message).toMatch(/kits .*sbx rm/);
});

it('reuses a sandbox recorded with a local kit before kits carried their hash', async () => {
  const kit = join(root, 'kits', 'ddev');
  mkdirSync(kit, { recursive: true });
  writeFileSync(join(kit, 'ddev.yaml'), 'v1');
  await start(runtime({ kits: [kit] }), 'run-1');
  const name = [...sandboxes][0] as string;
  const file = join(root, 'cache', `${name}.json`);
  writeFileSync(
    file,
    JSON.stringify({ ...JSON.parse(readFileSync(file, 'utf8')), kits: [kit] }),
  );
  await start(runtime({ kits: [kit] }), 'run-2');
  expect(sbx('create')).toHaveLength(1);
});

/** A project with a kit of its own that takes a version and runs `startup` at each boot. */
const withProjectKit = (version?: string): Partial<SbxDeps> => {
  const dir = join(root, 'project-kits', 'tool');
  mkdirSync(dir, { recursive: true });
  writeFileSync(
    join(dir, 'tool.yaml'),
    `schemaVersion: "3"
kind: mixin
args: { version: { default: "1", buildArg: V } }
provides: ["tool@1"]
requires: ["docker"]
capabilities:
  - type: com.docker.sandbox/lifecycle@1
    config: { startup: [{ command: "true" }] }
`,
  );
  writeFileSync(join(dir, 'tool.dockerfile'), 'FROM scratch\n');
  return {
    projectKits: {
      project: { tool: version ? { version } : {} },
      projectKits: join(root, 'project-kits'),
    },
  };
};

it('adds the kits of the project after those of the machine, their arguments by kit', async () => {
  await start(
    runtime(
      { kits: ['docker.io/sbx/node'], kitArgs: { mode: 'ci' } },
      withProjectKit('2'),
    ),
    'run-1',
  );
  const args = sbx('create')[0]?.args as string[];
  expect(args.slice(args.indexOf('--kit'), args.indexOf('claude'))).toEqual([
    '--kit',
    'docker.io/sbx/node',
    '--kit',
    expect.stringMatching(/\/cache\/kits\/[0-9a-f]{8}\/tool$/),
    '--kit-arg',
    'mode=ci',
    '--kit-arg',
    'tool.version=2',
  ]);
});

it('gives a sandbox the kit of an addon, and holds its runs when that is broken', async () => {
  withProjectKit();
  const deps = (folder: string) => ({
    projectKits: {
      project: { tool: { version: '2' } },
      offered: [
        { alias: 'tool', kit: join(root, folder, 'tool'), addon: '@a/kits' },
      ],
    },
  });
  await start(runtime({}, deps('project-kits')), 'run-1');
  const args = sbx('create')[0]?.args as string[];
  const ref = args[args.indexOf('--kit') + 1] as string;
  expect(realpathSync(ref)).toBe(realpathSync(join(root, 'project-kits/tool')));
  expect(args).toContain('tool.version=2');
  const err = await start(runtime({}, deps('gone')), 'run-2').catch(
    (e: unknown) => e,
  );
  expect(isDispatchBlocked(err)).toBe(true);
  expect((err as Error).message).toMatch(
    /kit tool of addon @a\/kits: no folder/,
  );
});

it('refuses a sandbox whose kit arguments changed, and reuses one recorded without them', async () => {
  await start(runtime({}, withProjectKit('1')), 'run-1');
  const name = [...sandboxes][0] as string;
  const err = await start(runtime({}, withProjectKit('2')), 'run-2').catch(
    (e: unknown) => e,
  );
  expect(isDispatchBlocked(err)).toBe(true);
  expect((err as Error).message).toMatch(
    /kit arguments \["tool\.version=1"\], configured \["tool\.version=2"\].*sbx rm/,
  );
  const file = join(root, 'cache', `${name}.json`);
  const { kitArgs, ...older } = JSON.parse(readFileSync(file, 'utf8'));
  expect(kitArgs).toEqual(['tool.version=1']);
  writeFileSync(file, JSON.stringify(older));
  await start(runtime({}, withProjectKit('2')), 'run-3');
  expect(sbx('create')).toHaveLength(1);
});

it('reuses a sandbox when the default of a kit argument is written out', async () => {
  // Beside a kit whose arguments only sbx knows.
  const o = { kits: ['docker.io/sbx/node'], kitArgs: { mode: 'ci' } };
  await start(runtime(o, withProjectKit()), 'run-1');
  await start(runtime(o, withProjectKit('1')), 'run-2');
  expect(sbx('create')).toHaveLength(1);
  const err = await start(
    runtime({ ...o, kitArgs: { mode: 'dev' } }, withProjectKit()),
    'run-3',
  ).catch((e: unknown) => e);
  expect((err as Error).message).toMatch(/"mode=ci".*"mode=dev"/);
});

it('keeps the runtime alive with a broken kit config: runs are held, closed tickets still go', async () => {
  await start(runtime(), 'run-1');
  const name = [...sandboxes][0] as string;
  const rt = runtime({ kits: ['nope'] });
  const err = await start(rt, 'run-2').catch((e: unknown) => e);
  expect(isDispatchBlocked(err)).toBe(true);
  expect((err as Error).message).toMatch(/runtime-sbx: no kit nope; bundled/);
  await expect(rt.envCommand?.(workspace, 'up', [], 'ddev')).rejects.toThrow(
    /no kit nope/,
  );
  expect(JSON.stringify(warnings)).toMatch(/no kit nope/);
  await rt.removeTicket?.(closed());
  expect(sandboxes.has(name)).toBe(false);
});

it('makes no sandbox from kit files that changed since it recorded them', async () => {
  const over = withProjectKit();
  const rt = runtime({}, over);
  writeFileSync(join(root, 'project-kits/tool/tool.dockerfile'), 'FROM x\n');
  await expect(start(rt, 'run-1')).rejects.toThrow(
    /kit files changed.*restart the runner/,
  );
  expect(sbx('create')).toHaveLength(0);
});

it('checks the startup commands again after a restart for a stale mount', async () => {
  const rt = runtime({}, withProjectKit());
  await start(rt, 'run-1');
  staleMount = 'until-stop';
  const checks = () =>
    calls.filter((c) => c.args.at(-1) === STARTUP_FAILURE_SCRIPT).length;
  const before = checks();
  await start(rt, 'run-2');
  expect(checks()).toBe(before + 2);
});

it('stops a run and a command when a startup command of a kit failed, naming the kit', async () => {
  startupFailure =
    'fail /etc/durable-startup.d/002-startup-tool/000-cmd.sh exit=1: no such site\n';
  const rt = runtime({}, withProjectKit());
  const err = await start(rt, 'run-1').catch((e: unknown) => e);
  expect(isDispatchBlocked(err)).toBe(true);
  const failed = /kit tool: its startup command failed.*no such site/s;
  expect((err as Error).message).toMatch(failed);
  // The next try boots it again, which runs the command again.
  expect(sbx('stop')).toHaveLength(1);
  await expect(rt.envCommand?.(workspace, 'up', [], 'ddev')).rejects.toThrow(
    failed,
  );
  // A command never stops the sandbox: an agent may work in it.
  expect(sbx('stop')).toHaveLength(1);
  startupFailure = '';
  await start(rt, 'run-2');
  expect(sbx('create')).toHaveLength(1);
});

it("starts despite a failure in sbx's own claude kit, but not one of a configured kit before it", async () => {
  const claude =
    'fail /etc/durable-startup.d/001-startup-claude/000-cmd.sh exit=1: offline\n';
  startupFailure = claude;
  const rt = runtime({}, withProjectKit());
  await start(rt, 'run-1');
  expect(sbx('stop')).toHaveLength(0);
  startupFailure = `fail /etc/durable-startup.d/000-startup-tool/000-cmd.sh exit=1: no such site\n${claude}`;
  await expect(start(rt, 'run-2')).rejects.toThrow(
    /kit tool: its startup command failed.*no such site/s,
  );
});

it('reads every failure of the last boot from the startup log', () => {
  const log = join(root, 'startup.log');
  const read = (text: string) => {
    writeFileSync(log, text);
    return execFileSync(
      'sh',
      ['-c', STARTUP_FAILURE_SCRIPT.replaceAll(STARTUP_LOG, log)],
      { encoding: 'utf8' },
    );
  };
  const boot = (end: string) =>
    `=== dispatcher run 2026-12-22T20:59:01Z ===\n> /etc/x/000-cmd.sh\n# tool: x\nnope\n${end}\n`;
  const failed =
    'fail /etc/durable-startup.d/002-startup-tool/000-cmd.sh exit=1';
  expect(read(boot(failed))).toBe(`${failed}: nope\n`);
  const other = failed.replace('tool', 'claude');
  expect(read(`${boot(failed)}why\n${other}\n`)).toBe(
    `${failed}: nope\n${other}: why\n`,
  );
  // An earlier boot's failure is over.
  expect(read(boot(failed) + boot('ok /etc/x/000-cmd.sh')).trim()).toBe('');
  rmSync(log);
  expect(
    execFileSync('sh', [
      '-c',
      STARTUP_FAILURE_SCRIPT.replaceAll(STARTUP_LOG, log),
    ]).toString(),
  ).toBe('');
});

/** addon-claude's launch: claude-trust.mjs through the sandbox's `node`. */
const nodeLaunch: Partial<RuntimeLaunch> = {
  command: "node '/cli/claude-trust.mjs' && claude --go",
  launchRequires: ['node'],
};

it('holds a run whose launch needs node when the sandbox has none, naming a Node kit and sbx rm', async () => {
  noNode = true;
  const rt = runtime();
  const err = await start(rt, 'run-1', 'claude', nodeLaunch).catch(
    (e: unknown) => e,
  );
  const name = [...sandboxes][0] as string;
  expect(isDispatchBlocked(err)).toBe(true);
  expect((err as Error).message).toBe(
    `runtime-sbx: sandbox ${name} has no node, which the agent launch needs; add a Node kit to kits and remove it with \`sbx rm ${name}\``,
  );
  expect(sbx('mcp')).toHaveLength(0);
});

it('probes the sandbox for node once and wraps the launch when it has it', async () => {
  const rt = runtime();
  await start(rt, 'run-1', 'claude', nodeLaunch);
  await start(rt, 'run-2', 'claude', nodeLaunch);
  const probes = sbx('exec').filter((c) => c.args.at(-1) === 'command -v node');
  expect(probes.map((c) => c.args)).toEqual([
    ['exec', [...sandboxes][0], 'sh', '-c', 'command -v node'],
  ]);
});

it('does not probe for node when the launch does not run it', async () => {
  noNode = true;
  await start(runtime(), 'run-1');
  expect(
    sbx('exec').filter((c) => c.args.at(-1) === 'command -v node'),
  ).toHaveLength(0);
});

it('does not probe for node when the agent does not declare it', async () => {
  noNode = true;
  await start(runtime(), 'run-1', 'claude', {
    ...nodeLaunch,
    launchRequires: undefined,
  });
  expect(
    sbx('exec').filter((c) => c.args.at(-1) === 'command -v node'),
  ).toHaveLength(0);
});

it('does not probe a codex sandbox for node when the prompt names node', async () => {
  noNode = true;
  await start(runtime(), 'run-1', 'codex', {
    ...codex(),
    command: "codex exec 'fix node access'",
  });
  expect(
    sbx('exec').filter((c) => c.args.at(-1) === 'command -v node'),
  ).toHaveLength(0);
});

const SECRET = 'glpat-real-registry-token';
const secrets = {
  TOKEN: { value: SECRET, hosts: ['git.key-tec.de'] },
};
const record = () => join(root, 'cache', 'custom-secrets.json');
/** No secret value in any argv, warning or the ownership record; stdin alone carries it. */
const expectNoValue = () => {
  expect(JSON.stringify(calls.map(({ input: _, ...c }) => c))).not.toContain(
    SECRET,
  );
  expect(JSON.stringify(warnings)).not.toContain(SECRET);
  if (existsSync(record()))
    expect(readFileSync(record(), 'utf8')).not.toContain(SECRET);
};

it('syncs each configured secret with its value on stdin only', async () => {
  await start(runtime({ secrets }), 'run-1');
  const set = sbx('secret').filter((c) => c.args[1] === 'set-custom');
  expect(set.map((c) => c.args)).toEqual([
    [
      'secret',
      'set-custom',
      '--no-input',
      '--placeholder',
      'bakers-sbx-TOKEN',
      '--env',
      'TOKEN',
      '--host',
      'git.key-tec.de',
      '--value-stdin',
    ],
  ]);
  expect(set[0]?.input).toBe(SECRET);
  expect(JSON.parse(readFileSync(record(), 'utf8'))).toEqual(['TOKEN']);
  expectNoValue();
});

it('removes recorded secrets that are no longer configured', async () => {
  mkdirSync(join(root, 'cache'), { recursive: true });
  writeFileSync(record(), JSON.stringify(['OLD', 'TOKEN']));
  await start(runtime({ secrets }), 'run-1');
  const rm = sbx('secret').filter((c) => c.args[1] === 'rm');
  expect(rm.map((c) => c.args)).toContainEqual([
    'secret',
    'rm',
    '--placeholder',
    'bakers-sbx-OLD',
    '--force',
  ]);
  expect(JSON.parse(readFileSync(record(), 'utf8'))).toEqual(['TOKEN']);
});

it('leaves secrets it did not create alone', async () => {
  await start(runtime(), 'run-1');
  expect(
    sbx('secret').filter(
      (c) => c.args[1] === 'set-custom' || c.args.includes('--placeholder'),
    ),
  ).toEqual([]);
});

it('holds dispatch when set-custom fails, naming the command and sbx version', async () => {
  vi.useFakeTimers({ toFake: ['Date'] });
  try {
    failSetCustom = true;
    const rt = runtime({ secrets });
    const err = await start(rt, 'run-1').catch((e: unknown) => e);
    expect(isDispatchBlocked(err)).toBe(true);
    const message = (err as Error).message;
    expect(message).toContain('sbx secret set-custom');
    expect(message).toContain('experimental feature disabled');
    expect(message).toContain('sbx version v0.51.0');
    expect(message).not.toContain(SECRET);
    expect(sbx('create')).toHaveLength(0);
    if (!isDispatchBlocked(err)) return;
    expect(await err.recheck()).toBe(false);
    vi.setSystemTime(Date.now() + 5 * 60_000);
    expect(await err.recheck()).toBe(true);
    // The next claim syncs again instead of repeating the old failure.
    failSetCustom = false;
    await start(rt, 'run-2');
    expect(sbx('create')).toHaveLength(1);
    expectNoValue();
  } finally {
    vi.useRealTimers();
  }
});

it('allows each secret host without allowHosts listing it', async () => {
  await start(runtime({ secrets }), 'run-1');
  const name = [...sandboxes][0] as string;
  expect(policyAllows()).toEqual([
    ['policy', 'allow', 'network', '--sandbox', name, 'ftp.drupal.org'],
    ['policy', 'allow', 'network', '--sandbox', name, 'registry.npmjs.org'],
    ['policy', 'allow', 'network', '--sandbox', name, 'git.key-tec.de'],
  ]);
});

it('allows secret hosts in a sandbox created before they were configured', async () => {
  await start(runtime(), 'run-1');
  const name = [...sandboxes][0] as string;
  calls = [];
  await start(runtime({ secrets }), 'run-2');
  expect(sbx('create')).toHaveLength(0);
  expect(policyAllows()).toEqual([
    ['policy', 'allow', 'network', '--sandbox', name, 'git.key-tec.de'],
  ]);
});

it('hands the agent each secret as its placeholder, never the value', async () => {
  // A real value handed out from an env file must not win over the placeholder.
  const { wrapped } = await start(runtime({ secrets }), 'run-1', 'claude', {
    env: { TOKEN: SECRET },
  });
  expect(wrapped.env.TOKEN).toBe('bakers-sbx-TOKEN');
  expect(wrapped.command).toContain('-e TOKEN ');
  expect(wrapped.command).not.toContain(SECRET);
  expect(JSON.stringify(wrapped.env)).not.toContain(SECRET);
  expectNoValue();
});

it('runs command tools with each secret as its placeholder', async () => {
  const rt = runtime({ secrets });
  await start(rt, 'run-1');
  const name = [...sandboxes][0] as string;
  const wrapped = (await rt.envCommand?.(workspace, 'printenv TOKEN', [
    'BAKERS_WORKTREE_PATH',
  ])) as string;
  expect(wrapped).toBe(
    `TOKEN='bakers-sbx-TOKEN' sbx exec -w '${workspace}' -e BAKERS_WORKTREE_PATH -e TOKEN '${name}' sh -c 'printenv TOKEN' sh "$@"`,
  );
  // The host's own value of the name never crosses.
  const bin = join(root, 'fake-bin');
  mkdirSync(bin, { recursive: true });
  writeFileSync(join(bin, 'sbx'), '#!/bin/sh\nprintf "%s" "$TOKEN"\n', {
    mode: 0o755,
  });
  const seen = execFileSync('sh', ['-c', wrapped], {
    env: { ...process.env, PATH: `${bin}:${process.env.PATH}`, TOKEN: SECRET },
    encoding: 'utf8',
  });
  expect(seen).toBe('bakers-sbx-TOKEN');
});

it('configures DDEV in the sandbox only when secrets are set', async () => {
  const isDdev = (c: { args: string[] }) =>
    c.args[0] === 'exec' &&
    !c.args.includes(DDEV_ROUTER_BIND_SCRIPT) &&
    !c.args.includes(DDEV_WEB_BIND_SCRIPT) &&
    c.args.join(' ').includes('global_config.yaml');
  await start(runtime(), 'run-1');
  expect(calls.filter(isDdev)).toHaveLength(0);
  rmSync(join(root, 'cache'), { recursive: true, force: true });
  sandboxes.clear();
  await start(runtime({ secrets }), 'run-2');
  const name = [...sandboxes][0] as string;
  const ddev = calls.filter(isDdev);
  expect(ddev).toHaveLength(1);
  expect(ddev[0]?.args.slice(0, 3)).toEqual(['exec', name, 'sh']);
  expect(ddev[0]?.args.slice(-2)).toEqual(['sh', 'TOKEN=bakers-sbx-TOKEN']);
  expectNoValue();
});

// A made-up provider: the addon must work from the harness's declaration alone.
const apiKey = 'model-key-real-0123456789-abcdefghij';
const proxied: Partial<RuntimeLaunch> = {
  secrets: { MODEL_KEY: apiKey, MODEL_TOKEN: 'token-real' },
  modelApi: {
    ...modelApi,
    auth: {
      MODEL_TOKEN: { set: { authorization: 'Bearer {value}' } },
      MODEL_KEY: { set: { 'x-api-key': '{value}' } },
    },
  },
  proxyServices: { MODEL_KEY: 'model-svc' },
};

it('hands a proxied key to sbx as its service secret and the agent a dummy', async () => {
  const { prepared, wrapped } = await start(runtime(), 'run-1', 'claude', {
    ...proxied,
    secrets: { MODEL_KEY: apiKey },
  });
  const name = [...sandboxes][0] as string;
  // The harness prepares (and approves) the dummy, not the real key.
  expect(prepared?.env?.MODEL_KEY).toBe('sk-bakers-sbx-proxy');
  const set = sbx('secret').filter(
    (c) => c.args[1] === 'set' && !c.args[2]?.startsWith('mcp:'),
  );
  expect(set.map((c) => [c.args, c.input])).toEqual([
    [['secret', 'set', '--force', '--sandbox', name, 'model-svc'], apiKey],
  ]);
  expect(wrapped.env.MODEL_KEY).toBe('sk-bakers-sbx-proxy');
  expect(wrapped.command).toContain('-e MODEL_KEY ');
  expect(
    JSON.stringify([
      prepared,
      wrapped,
      calls.map(({ input: _, ...c }) => c),
      warnings,
    ]),
  ).not.toContain(apiKey);
});

it("keeps the model API's other credentials out of the sandbox once one goes through the proxy", async () => {
  const { prepared, wrapped } = await start(
    runtime(),
    'run-1',
    'claude',
    proxied,
  );
  expect(prepared?.env).not.toHaveProperty('MODEL_TOKEN');
  expect(wrapped.env.MODEL_KEY).toBe('sk-bakers-sbx-proxy');
  expect(wrapped.env).not.toHaveProperty('MODEL_TOKEN');
  expect(wrapped.command).not.toContain('-e MODEL_TOKEN ');
});

it('keeps an unproxied credential in the exec env and removes a stale service secret', async () => {
  const { wrapped } = await start(runtime(), 'run-1', 'claude', {
    ...proxied,
    secrets: { MODEL_TOKEN: 'token-real' },
  });
  const name = [...sandboxes][0] as string;
  expect(wrapped.env.MODEL_TOKEN).toBe('token-real');
  expect(
    sbx('secret')
      .filter((c) => !c.args[2]?.startsWith('mcp:'))
      .map((c) => c.args),
  ).toEqual([['secret', 'rm', '--force', '--sandbox', name, 'model-svc']]);
});

it('proxies a key the harness puts into the run env itself', async () => {
  await start(runtime(), 'run-1', 'codex', codex());
  const name = [...sandboxes][0] as string;
  const set = sbx('secret').filter((c) => c.args[1] === 'set');
  expect(set.map((c) => [c.args, c.input])).toContainEqual([
    ['secret', 'set', '--force', '--sandbox', name, 'codex-svc'],
    'sk-codex',
  ]);
});

it('holds the ticket when the DDEV proxy setup fails in the sandbox', async () => {
  failOn = (args) => args[0] === 'exec' && args.includes(DDEV_PROXY_SCRIPT);
  const err = await start(runtime({ secrets }), 'run-1').catch(
    (e: unknown) => e,
  );
  expect(isDispatchBlocked(err)).toBe(true);
  expect((err as Error).message).toContain('DDEV');
  expectNoValue();
});

it('holds the ticket when sbx refuses the model service secret', async () => {
  failOn = (args) => args[0] === 'secret' && args.at(-1) === 'model-svc';
  const err = await start(runtime(), 'run-1', 'claude', proxied).catch(
    (e: unknown) => e,
  );
  expect(isDispatchBlocked(err)).toBe(true);
  expect((err as Error).message).toContain('model-svc');
  expect((err as Error).message).not.toContain(apiKey);
});

it('warns, naming the sandbox, when a stale service secret cannot be removed', async () => {
  failOn = (args) => args[1] === 'rm' && args.at(-1) === 'model-svc';
  const { wrapped } = await start(runtime(), 'run-1', 'claude', {
    ...proxied,
    secrets: { MODEL_TOKEN: 'token-real' },
  });
  const name = [...sandboxes][0] as string;
  expect(wrapped.env.MODEL_TOKEN).toBe('token-real');
  expect(JSON.stringify(warnings)).toContain(name);
  expect(JSON.stringify(warnings)).toContain('model-svc');
});

it('binds the DDEV router to all sandbox interfaces on each start; a failure only warns', async () => {
  const rt = runtime();
  await start(rt, 'run-1');
  const binds = () =>
    sbx('exec').filter((c) => c.args.includes(DDEV_ROUTER_BIND_SCRIPT));
  expect(binds()).toHaveLength(1);
  expect(binds()[0]?.args.slice(0, 2)).toEqual(['exec', [...sandboxes][0]]);
  failOn = (args) => args.includes(DDEV_ROUTER_BIND_SCRIPT);
  await start(rt, 'run-2');
  expect(warnings.flat().join(' ')).toContain('router');
});

it('allows network.allow beside allowHosts, on a new and a reused sandbox', async () => {
  await start(runtime({ network: { allow: ['getcomposer.org'] } }), 'run-1');
  const name = [...sandboxes][0] as string;
  expect(policyAllows()).toEqual([
    ['policy', 'allow', 'network', '--sandbox', name, 'ftp.drupal.org'],
    ['policy', 'allow', 'network', '--sandbox', name, 'registry.npmjs.org'],
    ['policy', 'allow', 'network', '--sandbox', name, 'getcomposer.org'],
  ]);
  calls = [];
  await start(runtime({ network: { allow: ['packagist.org'] } }), 'run-2');
  expect(policyAllows()).toEqual([
    ['policy', 'allow', 'network', '--sandbox', name, 'packagist.org'],
  ]);
});

it('reports hosts blocked since the run started, outside network.ignore', async () => {
  // Cumulative per sandbox: what was blocked before this run is its baseline.
  policyLog = JSON.stringify({
    allowed: [{ host: 'api.anthropic.com:443', count: 9 }],
    blocked: [{ host: 'old.example:443', count: 2 }],
  });
  const rt = runtime({ network: { ignore: ['one.one.one.one'] } });
  await start(rt, 'run-1');
  const name = [...sandboxes][0] as string;
  expect(sbx('policy').map((c) => c.args)).toContainEqual([
    'policy',
    'log',
    name,
    '--type',
    'network',
    '--json',
  ]);
  expect(await rt.blockedHosts?.(runOf('run-1'))).toEqual([]);
  policyLog = JSON.stringify({
    allowed: [{ host: 'api.anthropic.com:443', count: 12 }],
    blocked: [
      { host: 'old.example:443', count: 2 },
      { host: 'one.one.one.one:443', count: 1 },
      { host: 'getcomposer.org:443', count: 1 },
    ],
  });
  expect(await rt.blockedHosts?.(runOf('run-1'))).toEqual(['getcomposer.org']);
  policyLog = JSON.stringify([
    { domain: 'old.example', decision: 'blocked', requests: 3 },
    { domain: 'api.anthropic.com', decision: 'allowed', requests: 20 },
  ]);
  expect(await rt.blockedHosts?.(runOf('run-1'))).toEqual(['old.example']);
  // A run this runtime did not start has no baseline: nothing to report.
  expect(await rt.blockedHosts?.(runOf('run-9'))).toEqual([]);
});

const DAY = 86_400_000;
const PROVISION = {
  'recipe-test': 'bash .bakers/provision.sh recipe-test',
  deps: 'bash .bakers/provision.sh deps',
};
const PROJECT = 'Bakers Build';
/** A runtime of a project with a `recipe-test` warm profile. */
const warmRuntime = (options = {}) =>
  runtime(
    { warm: {}, ...options },
    {
      project: PROJECT,
      provisionUp: PROVISION,
      projectRoot: parent,
      warmProfile: 'recipe-test',
    },
  );
interface Variant {
  image?: string;
  kits?: string[];
  kitArgs?: Record<string, string>;
}
const warmNameOf = (o: Variant = {}) =>
  warmName(
    PROJECT,
    o.image,
    [
      ...(o.kits ?? []),
      ...Object.entries(o.kitArgs ?? {}).map(([k, v]) => `${k}=${v}`),
    ],
    parent,
    'recipe-test',
  );
/** A template sbx lists and the host recorded, `ageDays` old, with an image archive. */
const seedTemplate = (ageDays = 1, o: Variant = {}) => {
  const cache = join(root, 'cache');
  const name = warmNameOf(o);
  mkdirSync(warmDir(cache, name), { recursive: true });
  writeFileSync(archiveOf(cache, name), 'images');
  writeWarm(cache, name, {
    template: `bakers-warm/${name}`,
    created: Date.now() - ageDays * DAY,
  });
  templates.add(`bakers-warm/${name}`);
  return name;
};
const ticketCreates = () =>
  sbx('create').filter((c) => String(c.args[4]).endsWith('-bb-7'));
const warmCreates = () =>
  sbx('create').filter((c) => String(c.args[4]).includes('-warm-'));
/** The background warm-up removes its sandbox twice: leftover first, then at its end. */
const warmUpDone = () =>
  vi.waitFor(() =>
    expect(
      sbx('rm').filter((c) => String(c.args.at(-1)).includes('-warm-')),
    ).toHaveLength(2),
  );
const coldArgs = () => [
  'create',
  '--static-mcp',
  'none',
  '--name',
  [...sandboxes].find((n) => n.endsWith('-bb-7')),
  '-m',
  '8g',
  '--cpus',
  '4',
  'claude',
  join(
    root,
    'cache',
    [...sandboxes].find((n) => n.endsWith('-bb-7')) as string,
  ),
  gitDir,
  `${join(root, 'cli')}:ro`,
];

it("creates exactly today's sandbox when warm is not configured", async () => {
  await start(
    runtime(
      {},
      { project: PROJECT, provisionUp: PROVISION, projectRoot: parent },
    ),
    'run-1',
  );
  expect(sbx('template')).toEqual([]);
  expect(ticketCreates()[0]?.args).toEqual(coldArgs());
});

it('creates cold and starts one background warm-up when the project has no template', async () => {
  const { wrapped } = await start(warmRuntime(), 'run-1');
  // The run starts before the warm-up ends.
  expect(wrapped.command).toContain('sbx exec');
  expect(ticketCreates()[0]?.args).toEqual(coldArgs());
  await warmUpDone();
  expect(warmCreates()).toHaveLength(1);
  expect(templates.has(`bakers-warm/${warmNameOf()}`)).toBe(true);
  expect(
    calls.find((c) => c.args[0] === 'exec' && c.args[1] === '-w')?.args.at(-1),
  ).toBe(PROVISION['recipe-test']);
});

it('creates a ticket sandbox from the fresh project template', async () => {
  const o = {
    image: 'ghcr.io/acme/sbx:1',
    kits: ['docker.io/sbx/node', '/srv/kits/ddev'],
    kitArgs: { channel: 'stable' },
    memory: '16g',
    cpus: 8,
  };
  const name = seedTemplate(1, o);
  await start(warmRuntime(o), 'run-1');
  const ticket = [...sandboxes].find((n) => n.endsWith('-bb-7')) as string;
  const dir = warmDir(join(root, 'cache'), name);
  expect(ticketCreates()[0]?.args).toEqual([
    'create',
    '--static-mcp',
    'none',
    '--name',
    ticket,
    '-m',
    '16g',
    '--cpus',
    '8',
    '--pull',
    'never',
    '-t',
    `bakers-warm/${name}`,
    '--kit',
    'docker.io/sbx/node',
    '--kit',
    '/srv/kits/ddev',
    '--kit-arg',
    'channel=stable',
    'claude',
    join(root, 'cache', ticket),
    gitDir,
    `${join(root, 'cli')}:ro`,
    `${dir}:ro`,
  ]);
  // The warm directory is no ticket mount: existing sandboxes keep passing the mount check.
  const state = JSON.parse(
    readFileSync(join(root, 'cache', `${ticket}.json`), 'utf8'),
  );
  expect(state.mounts).not.toContain(`${dir}:ro`);
  const load = sbx('exec').findIndex((c) =>
    c.args.includes(archiveOf(join(root, 'cache'), name)),
  );
  expect(load).toBeGreaterThan(-1);
  expect(sbx('exec')[load]?.args.join(' ')).toMatch(/docker load .*-i "\$1"/);
  expect(sbx('exec')[load + 1]?.args).toEqual(trimArgs(ticket));
  // Fresh: no rebuild.
  expect(warmCreates()).toEqual([]);
});

it('loads the image archive but drops no page cache with trimPageCache false', async () => {
  seedTemplate();
  await start(warmRuntime({ trimPageCache: false }), 'run-1');
  expect(ticketCreates()[0]?.args).toContain('--pull');
  expect(trims()).toEqual([]);
});

it('uses a template older than maxAgeDays and rebuilds it in the background', async () => {
  const name = seedTemplate(3);
  await start(warmRuntime({ warm: { maxAgeDays: 2 } }), 'run-1');
  expect(ticketCreates()[0]?.args).toContain(`bakers-warm/${name}`);
  await warmUpDone();
  expect(warmCreates()).toHaveLength(1);
});

it('creates cold and rebuilds when the template was removed with sbx template rm', async () => {
  seedTemplate();
  templates.clear();
  await start(warmRuntime(), 'run-1');
  expect(ticketCreates()[0]?.args).toEqual(coldArgs());
  await warmUpDone();
  expect(warmCreates()).toHaveLength(1);
});

it("falls back to today's create when the warm create fails", async () => {
  const name = seedTemplate();
  failOn = (args) => args[0] === 'create' && args.includes('--pull');
  const { wrapped } = await start(warmRuntime(), 'run-1');
  expect(wrapped.command).toContain('sbx exec');
  const ticket = [...sandboxes].find((n) => n.endsWith('-bb-7')) as string;
  const creates = ticketCreates();
  expect(creates).toHaveLength(2);
  expect(creates[1]?.args).toEqual(coldArgs());
  expect(sbx('rm').map((c) => c.args)).toContainEqual(['rm', '-f', ticket]);
  expect(String(warnings[0]?.[1])).toMatch(/warm create .* failed/);
  failOn = undefined;
  // The broken template is dropped and rebuilt.
  await warmUpDone();
  const record = JSON.parse(
    readFileSync(join(root, 'cache', `warm-${name}.json`), 'utf8'),
  );
  expect(record.created).toBeGreaterThan(Date.now() - DAY / 2);
});

it('only warns when the image archive cannot be loaded', async () => {
  seedTemplate();
  failOn = (args) => args.join(' ').includes('docker load');
  const { wrapped } = await start(warmRuntime(), 'run-1');
  expect(wrapped.command).toContain('sbx exec');
  expect(String(warnings[0]?.[1])).toMatch(/image archive/);
});

it('names another template when image or kits differ', async () => {
  seedTemplate();
  await start(warmRuntime({ kits: ['docker.io/sbx/node'] }), 'run-1');
  expect(ticketCreates()[0]?.args).not.toContain('--pull');
  await warmUpDone();
  expect(
    templates.has(
      `bakers-warm/${warmNameOf({ kits: ['docker.io/sbx/node'] })}`,
    ),
  ).toBe(true);
});

it('names another template when a kit argument differs', async () => {
  const kits = ['docker.io/sbx/node'];
  seedTemplate(1, { kits, kitArgs: { version: '1' } });
  await start(warmRuntime({ kits, kitArgs: { version: '2' } }), 'run-1');
  expect(ticketCreates()[0]?.args).not.toContain('--pull');
  await warmUpDone();
});

it('names the same template when the default of a kit argument is written out', async () => {
  const deps = {
    project: PROJECT,
    provisionUp: PROVISION,
    projectRoot: parent,
    warmProfile: 'recipe-test',
  };
  await start(runtime({ warm: {} }, { ...deps, ...withProjectKit() }), 'run-1');
  await warmUpDone();
  const [template] = templates;
  expect(template).toMatch(/^bakers-warm\//);
  // Another ticket's first run, now with the default as an explicit value.
  sandboxes.clear();
  calls.length = 0;
  await start(
    runtime({ warm: {} }, { ...deps, ...withProjectKit('1') }),
    'run-2',
  );
  const args = ticketCreates()[0]?.args as string[];
  expect(args[args.indexOf('-t') + 1]).toBe(template);
});

it('creates a codex ticket sandbox cold while a template exists', async () => {
  seedTemplate(30);
  await start(warmRuntime(), 'run-1', 'codex', codex());
  expect(ticketCreates()[0]?.args).not.toContain('--pull');
  expect(sbx('template')).toEqual([]);
  expect(warmCreates()).toEqual([]);
});

/** Two new sandboxes of a project that names `warmProfile`. */
const startTwice = async (warmProfile?: string) => {
  const rt = runtime(
    { warm: {} },
    {
      project: PROJECT,
      provisionUp: PROVISION,
      projectRoot: parent,
      warmProfile,
    },
  );
  await start(rt, 'run-1');
  await rt.removeTicket?.(closed());
  await start(rt, 'run-2');
  expect(sbx('template')).toEqual([]);
  expect(warmCreates()).toEqual([]);
  return warnings.filter((w) => String(w[1]).includes('warm'));
};

it('starts cold without a warning in a project that names no warm profile', async () => {
  expect(await startTwice()).toEqual([]);
});

it('warns once and never warms when provision_up lacks the project’s warm profile', async () => {
  const [warning, ...more] = await startTwice('gone');
  expect(String(warning?.[1])).toContain('gone');
  expect(more).toEqual([]);
});

it('warns on a failed warm-up and retries no sooner than an hour later', async () => {
  vi.useFakeTimers({ toFake: ['Date'] });
  try {
    failOn = (args) => args[0] === 'clone';
    const rt = warmRuntime();
    await start(rt, 'run-1');
    await warmUpDone();
    expect(String(warnings[0]?.[1])).toMatch(/warm-up .* failed/);
    await rt.removeTicket?.(closed());
    await start(rt, 'run-2');
    expect(calls.filter((c) => c.args[0] === 'clone')).toHaveLength(1);
    vi.setSystemTime(Date.now() + 61 * 60_000);
    await rt.removeTicket?.(closed());
    await start(rt, 'run-3');
    await vi.waitFor(() =>
      expect(calls.filter((c) => c.args[0] === 'clone')).toHaveLength(2),
    );
  } finally {
    vi.useRealTimers();
  }
});

it('creates cold without another rebuild within an hour of a failed warm create', async () => {
  seedTemplate();
  failOn = (args) => args[0] === 'create' && args.includes('--pull');
  const rt = warmRuntime();
  await start(rt, 'run-1');
  await warmUpDone();
  await rt.removeTicket?.(closed());
  await start(rt, 'run-2');
  // One failed warm create and one rebuild, not one per ticket.
  expect(ticketCreates().filter((c) => c.args.includes('--pull'))).toHaveLength(
    1,
  );
  expect(warmCreates()).toHaveLength(1);
});

/** Another conductor's sandbox holding a slot, busy with `pid`. */
const otherSandbox = async (pid: number) => {
  sandboxes.add('bb-other-bb-1');
  await ensureSlot(join(root, 'cache'), 'bb-other-bb-1', 1, {
    running: async () => new Map([...sandboxes].map((n) => [n, false])),
    stop: async () => {},
    pid,
    now: () => 0,
  });
};

it('holds a run while maxSandboxes sandboxes run busy on the host', async () => {
  await otherSandbox(process.pid);
  const err = await start(runtime({ maxSandboxes: 1 }), 'run-1').catch(
    (e: unknown) => e,
  );
  expect(isDispatchBlocked(err)).toBe(true);
  expect(String((err as Error).message)).toContain(
    'runtime-sbx: 1 of 1 sandboxes run on this host (maxSandboxes); held',
  );
  expect(sbx('create')).toEqual([]);
});

it('stops the idle sandbox of another ticket to make room', async () => {
  // A pid no process has: its runner is gone.
  await otherSandbox(2 ** 22 + 1);
  await start(runtime({ maxSandboxes: 1 }), 'run-1');
  expect(sbx('stop').map((c) => c.args)).toEqual([['stop', 'bb-other-bb-1']]);
  expect(sbx('create')).toHaveLength(1);
});

it('keeps the sandbox running after its run, idle for the next claim', async () => {
  const rt = runtime({ maxSandboxes: 1 });
  await start(rt, 'run-1');
  await rt.cleanup?.(runOf('run-1'));
  expect(sbx('stop')).toEqual([]);
  expect(sbx('rm')).toEqual([]);
  const own = [...sandboxes][0] as string;
  await expect(
    ensureSlot(join(root, 'cache'), 'bb-other-bb-1', 1, {
      running: async () => new Map([...sandboxes].map((n) => [n, false])),
      stop: async () => {},
      pid: process.pid,
      now: () => Date.now(),
    }),
  ).resolves.toEqual({ evicted: [own] });
});

it('frees the slot of a run whose sandbox could not be set up', async () => {
  failCreate = true;
  const err = await start(runtime({ maxSandboxes: 1 }), 'run-1').catch(
    (e: unknown) => e,
  );
  expect(isDispatchBlocked(err)).toBe(true);
  await expect(
    ensureSlot(join(root, 'cache'), 'bb-other-bb-1', 1, {
      running: async () => new Map([...sandboxes].map((n) => [n, false])),
      stop: async () => {},
      pid: process.pid,
      now: () => Date.now(),
    }),
  ).resolves.toBe('added');
});

/** The ticket's sandbox after its run, stopped while another ticket's works. */
const stoppedOwn = async (rt: BbRuntime) => {
  await start(rt, 'run-1');
  await rt.cleanup?.(runOf('run-1'));
  const own = [...sandboxes][0] as string;
  stoppedNames.add(own);
  sandboxes.add('bb-other-bb-1');
  calls = [];
  return own;
};

it('makes room before a command restarts a stopped sandbox', async () => {
  const rt = runtime({ maxSandboxes: 1 });
  const own = await stoppedOwn(rt);
  expect(await rt.envCommand?.(workspace, 'uli', [], 'link.login')).toContain(
    own,
  );
  expect(sbx('stop').map((c) => c.args)).toEqual([['stop', 'bb-other-bb-1']]);
});

it('refuses a command that would restart a stopped sandbox beyond the limit', async () => {
  const rt = runtime({ maxSandboxes: 1 });
  await stoppedOwn(rt);
  // Its runner is gone; the agent is not.
  processes = ['sbx exec -it -w /w -e HOME=/h bb-other-bb-1 sh -c claude'];
  await expect(
    rt.envCommand?.(workspace, 'uli', [], 'link.login'),
  ).rejects.toThrow('1 of 1 sandboxes run on this host (maxSandboxes)');
  expect(sbx('stop')).toEqual([]);
});

it('counts a sandbox that is still booting for a command, which sbx ls calls stopped', async () => {
  sandboxes.add('bb-other-bb-1');
  stoppedNames.add('bb-other-bb-1');
  processes = ['sbx exec -w /w bb-other-bb-1 sh -c ddev'];
  const err = await start(runtime({ maxSandboxes: 1 }), 'run-1').catch(
    (e: unknown) => e,
  );
  expect(isDispatchBlocked(err)).toBe(true);
  expect(sbx('create')).toEqual([]);
});

it('claims nothing for a probe', async () => {
  const rt = runtime({ maxSandboxes: 1 });
  await stoppedOwn(rt);
  await rt.envCommand?.(workspace, 'true', []);
  expect(calls).toEqual([]);
});

it('starts no stopped sandbox for a ports command and stops no other for it', async () => {
  const rt = runtime({ maxSandboxes: 1 });
  const own = await stoppedOwn(rt);
  await expect(rt.envCommand?.(workspace, 'true', [], 'ports')).rejects.toThrow(
    `sandbox ${own} is not running`,
  );
  expect(sbx('stop')).toEqual([]);
});

/** What a run of another ticket gets at limit 1 while no process works in any sandbox. */
const rivalClaim = () =>
  ensureSlot(join(root, 'cache'), 'bb-rival', 1, {
    running: async () => new Map([...sandboxes].map((n) => [n, false])),
    stop: async () => {},
    pid: process.pid,
    now: () => Date.now(),
  });

it('lets no claim stop the sandbox a ports command is about to run in', async () => {
  const rt = runtime({ maxSandboxes: 1 });
  await start(rt, 'run-1');
  await rt.cleanup?.(runOf('run-1'));
  const own = [...sandboxes][0] as string;
  const used = () =>
    JSON.parse(readFileSync(join(root, 'cache', 'slots.json'), 'utf8')).find(
      (s: { sandbox: string }) => s.sandbox === own,
    ).used;
  const before = used();
  expect(await rt.envCommand?.(workspace, 'true', [], 'ports')).toContain(own);
  expect(await rivalClaim()).toBe('full');
  // A recheck of every tunnel is no use of its sandbox.
  expect(used()).toBe(before);
});

it('reports a ports command as blocked, not refused, when sbx ls fails', async () => {
  const rt = runtime();
  await start(rt, 'run-1');
  lsFails = true;
  const err = await Promise.resolve(
    rt.envCommand?.(workspace, 'true', [], 'ports'),
  ).catch((e: unknown) => e);
  expect(isDispatchBlocked(err)).toBe(true);
  expect(String((err as Error).message)).toContain('sbx ls failed');
});

it('lets no claim stop a sandbox between the check and the trim after a restart', async () => {
  const name = await (async () => {
    await start(runtime({ maxSandboxes: 1 }), 'run-1');
    return [...sandboxes][0] as string;
  })();
  // The runner that held the run is gone.
  writeFileSync(
    join(root, 'cache', 'slots.json'),
    JSON.stringify([{ sandbox: name, busyPid: 2 ** 22 + 1, used: 1 }]),
  );
  let rival: unknown;
  const rt = runtime(
    { maxSandboxes: 1 },
    {
      exec: async (file, args, opts) => {
        if (args.at(-1)?.includes('drop_caches')) rival = await rivalClaim();
        return exec(file, args, opts);
      },
    },
  );
  await rt.cleanup({ uuid: 'run-1', id: 1 });
  expect(rival).toBe('full');
  expect(await rivalClaim()).toEqual({ evicted: [name] });
});
