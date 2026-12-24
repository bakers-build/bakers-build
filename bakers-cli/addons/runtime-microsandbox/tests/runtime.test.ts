import { execFileSync, spawnSync } from 'node:child_process';
import {
  chmodSync,
  existsSync,
  mkdirSync,
  mkdtempSync,
  readdirSync,
  readFileSync,
  rmSync,
  statSync,
  writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import type {
  BbRuntime,
  RuntimeLaunch,
  RuntimeRun,
} from '@bakers-build/conductor/contract';
import {
  createRunClone,
  isDispatchBlocked,
  loadRunClone,
} from '@bakers-build/core';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import {
  type MicrosandboxDeps,
  type MicrosandboxOptions,
  microsandboxRuntime,
} from '../src/backend.js';

const TOKEN = 'run-token-0123456789';
const OAUTH = 'oauth-secret-0123456789';
const git = (cwd: string, ...args: string[]) =>
  execFileSync('git', args, { cwd, encoding: 'utf8', stdio: 'pipe' }).trim();

let root: string;
let parent: string;
type Call = {
  file: string;
  args: string[];
  env?: Record<string, string>;
  input?: string;
};
let calls: Call[];
/** The VMs of the host's one MSB_HOME, by name. */
let vms: Map<string, 'Running' | 'Stopped' | 'Crashed'>;
let images: string[];
let snapshots: Set<string>;
let warnings: string[];
let infos: Array<Record<string, unknown>>;
/** What the warnings carry beside their text. */
let warned: unknown[];
/** Host command lines `ps` prints. */
let processes: string[];
/** VMs in which a command tool holds the command lock. */
let locked: Set<string>;
/** VMs whose dockerd and tool relay are up; a stop ends them. */
let booted: Set<string>;
let busyPorts: Set<number>;
let nextPort: number;
let staleMount: boolean;
let failOn: ((args: string[]) => boolean) | undefined;

const branchOf = (id: string) => `bakers/${id.toLowerCase()}`;
const workspaceOf = (id: string) =>
  join(parent, '.bakers-worktrees', branchOf(id));
const cloneOf = (id: string) => {
  const clone = loadRunClone(workspaceOf(id));
  if (!clone) throw new Error('no clone');
  return clone;
};
/** Stands in for a workspace path on the VM's own disk. */
const inVm = (path: string) => join(root, 'vm', path);

beforeEach(() => {
  root = mkdtempSync(join(tmpdir(), 'bb-msb-'));
  // Run clones keep their Git directories in the user's cache.
  vi.stubEnv('XDG_CACHE_HOME', join(root, 'xdg'));
  parent = join(root, 'parent');
  mkdirSync(parent);
  for (const dir of ['cli', 'docs-ro', 'operator']) mkdirSync(join(root, dir));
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
  calls = [];
  vms = new Map();
  images = [];
  snapshots = new Set();
  warnings = [];
  infos = [];
  warned = [];
  processes = [];
  locked = new Set();
  booted = new Set();
  busyPorts = new Set();
  nextPort = 41000;
  staleMount = false;
  failOn = undefined;
  for (const id of ['BB-63', 'BB-631']) refresh(id);
});
afterEach(() => {
  vi.unstubAllEnvs();
  rmSync(root, { recursive: true, force: true });
});

/** What the workspace addon does before each run. */
function refresh(id: string) {
  if (!git(parent, 'branch', '--list', branchOf(id)))
    git(parent, 'branch', branchOf(id));
  return createRunClone({
    parent,
    workspace: workspaceOf(id),
    branch: branchOf(id),
  });
}

const exec: MicrosandboxDeps['exec'] = async (file, args, opts) => {
  calls.push({ file, args, ...opts });
  // The host's own Git: its config names the author.
  if (file === 'git') return { stdout: git(root, ...args) };
  if (file === 'ps') return { stdout: processes.join('\n') };
  if (file !== 'msb') return { stdout: '' };
  if (failOn?.(args)) throw new Error(`msb ${args[0]} failed: broken`);
  const verb = args[0] as string;
  if (verb === 'ls')
    return {
      stdout: JSON.stringify(
        [...vms].map(([name, status]) => ({ name, status })),
      ),
    };
  if (verb === 'image')
    return {
      stdout: JSON.stringify(images.map((reference) => ({ reference }))),
    };
  if (verb === 'snapshot') {
    if (args[1] === 'create') snapshots.add(args[2] as string);
    if (args[1] === 'remove') snapshots.delete(args[2] as string);
    return {
      // As msb 0.8.7 lists groups (recorded).
      stdout: JSON.stringify(
        [...snapshots].map((name) => ({ count: 1, head: 'snap_1', name })),
      ),
    };
  }
  if (verb === 'load') images.push(args[args.indexOf('--tag') + 1] as string);
  if (verb === 'create')
    vms.set(args[args.indexOf('-n') + 1] as string, 'Running');
  if (verb === 'start') {
    // Two starters both see it stopped, as with a real boot.
    await new Promise((done) => setTimeout(done, 20));
    vms.set(args[1] as string, 'Running');
  }
  if (verb === 'stop') {
    vms.set(args[1] as string, 'Stopped');
    booted.delete(args[1] as string);
    staleMount = false;
  }
  if (verb === 'rm') {
    vms.delete(args.at(-1) as string);
    rmSync(join(root, 'vm'), { recursive: true, force: true });
  }
  if (verb === 'exec') {
    const at = args.indexOf('--');
    const name = args[at - 1] as string;
    if (vms.get(name) !== 'Running') throw new Error(`${name} not running`);
    const inside = args.slice(at + 1);
    const text = inside.join(' ');
    if (args.includes('-d')) {
      if (text.includes('exec dockerd')) booted.add(name);
      return { stdout: 'job_1' };
    }
    if (text.includes('flock -xn'))
      return { stdout: locked.has(name) ? 'held\n' : '' };
    if (text.includes('docker info') && !booted.has(name))
      throw new Error('no dockerd');
    // Scripts that get a Git directory run for real, on the VM's disk.
    const gitDir = ['BB-63', 'BB-631']
      .map((id) => cloneOf(id).gitDir)
      .find((dir) => inside.includes(dir));
    if (gitDir) {
      if (staleMount) throw new Error('fatal: not a git repository');
      const ws = [workspaceOf('BB-63'), workspaceOf('BB-631')];
      execFileSync(
        inside[0] as string,
        inside.slice(1).map((arg) => (ws.includes(arg) ? inVm(arg) : arg)),
        { stdio: 'pipe' },
      );
    }
  }
  return { stdout: '' };
};

const deps = (over: Partial<MicrosandboxDeps> = {}): MicrosandboxDeps => ({
  exec,
  logger: {
    debug() {},
    info: (ctx: Record<string, unknown>) => infos.push(ctx),
    warn: (ctx: unknown, msg: string) => {
      warned.push(ctx);
      warnings.push(msg);
    },
    error() {},
  } as unknown as MicrosandboxDeps['logger'],
  cachePath: join(root, 'cache'),
  cliRoot: join(root, 'cli'),
  msbHome: join(root, 'msb'),
  version: '0.0.1-abc',
  dockerImageDir: '/pkg/runtime-docker/image',
  imageDir: '/pkg/runtime-microsandbox/image',
  imageHash: 'img123',
  uid: 1234,
  gid: 5678,
  freePort: async () => nextPort++,
  portIsFree: async (port) => !busyPorts.has(port),
  hostPath: '/usr/bin:/bin',
  home: join(root, 'operator'),
  configDir: parent,
  ...over,
});
const runtime = (
  options: MicrosandboxOptions = {},
  over: Partial<MicrosandboxDeps> = {},
) => microsandboxRuntime({ maxSandboxes: 10, ...options }, deps(over));

const modelApi = {
  target: 'https://api.anthropic.com',
  baseUrlEnv: 'ANTHROPIC_BASE_URL',
  keyEnv: 'ANTHROPIC_API_KEY',
  auth: {
    CLAUDE_CODE_OAUTH_TOKEN: { set: { authorization: 'Bearer {value}' } },
  },
  credentialHint: 'set CLAUDE_CODE_OAUTH_TOKEN',
};
const runOf = (uuid: string, id = 'BB-63'): RuntimeRun => ({
  uuid,
  id: 1,
  ticket: { uuid: `t-${id}`, identifier: id, worktreePath: workspaceOf(id) },
});

/** One run's start, as the conductor drives it: prepareRun, toolsUrl, wrap. */
async function start(
  rt: BbRuntime,
  uuid: string,
  id = 'BB-63',
  over: Partial<RuntimeLaunch> = {},
) {
  // What the launch reads.
  for (const path of [join(workspaceOf(id), '.bakers'), join(root, 'docs-ro')])
    mkdirSync(path, { recursive: true });
  const run = runOf(uuid, id);
  const agent = {
    installCommand: 'npm i -g claude',
    modelApi,
    secrets: { CLAUDE_CODE_OAUTH_TOKEN: OAUTH },
  };
  const prepared = await rt.prepareRun?.(run, agent);
  const url = rt.toolsUrl?.('http://127.0.0.1:47436/mcp?x=1');
  const wrapped = await rt.wrap({
    command: 'claude --go',
    env: {
      PATH: '/host/bin',
      HOME: '/home/host',
      BAKERS_CONDUCTOR_TOKEN: TOKEN,
      CLAUDE_CODE_OAUTH_TOKEN: OAUTH,
    },
    workspacePath: workspaceOf(id),
    gitDir: cloneOf(id).gitDir,
    run,
    harness: 'claude',
    ...agent,
    ...(prepared ? { homePath: prepared.homePath } : {}),
    readPaths: [join(workspaceOf(id), '.bakers'), join(root, 'docs-ro')],
    ...over,
  });
  return { run, prepared, url, wrapped };
}

const msb = (verb: string) =>
  calls.filter((c) => c.file === 'msb' && c.args[0] === verb);
const values = (args: string[] | undefined, flag: string) =>
  (args ?? []).flatMap((arg, i) => (args?.[i - 1] === flag ? [arg] : []));
const nameOf = (id = 'BB-63') =>
  [...vms.keys()].find((name) =>
    name.endsWith(`-${id.toLowerCase()}`),
  ) as string;
const planOf = (uuid: string) =>
  JSON.parse(
    readFileSync(join(root, 'cache', `${nameOf()}.${uuid}.launch`), 'utf8'),
  );
const cacheText = () =>
  readdirSync(join(root, 'cache'), { recursive: true, withFileTypes: true })
    .filter((f) => f.isFile())
    .map((f) => readFileSync(join(f.parentPath, f.name), 'utf8'))
    .join('\n');

it('creates one VM per ticket and reuses it for the next run and after a restart', async () => {
  const rt = runtime();
  const { prepared } = await start(rt, 'run-1');
  expect(statSync(prepared?.homePath as string).mode & 0o777).toBe(0o700);
  await rt.cleanup(runOf('run-1'));
  expect(existsSync(prepared?.homePath as string)).toBe(false);
  await start(rt, 'run-2');
  await start(runtime(), 'run-3');
  expect(msb('create')).toHaveLength(1);
  expect(msb('rm')).toHaveLength(0);
  expect([...vms]).toEqual([[nameOf(), 'Running']]);
  expect(nameOf()).toMatch(/^bb-[0-9a-f]{8}-bb-63$/);
});

it('creates it with an ext4 root disk, default sizes and its mounts owned by the run user', async () => {
  const { prepared } = await start(runtime(), 'run-1');
  const args = msb('create')[0]?.args as string[];
  expect(values(args, '-m')).toEqual(['8g']);
  expect(values(args, '-c')).toEqual(['4']);
  expect(values(args, '--root-disk')).toEqual(['flat:30g']);
  expect(values(args, '--pull')).toEqual(['never']);
  const own = 'uid=1234,gid=5678';
  const ticketDir = join(prepared?.homePath as string, '../..');
  const { gitDir } = cloneOf('BB-63');
  // The work tree lives on the VM's disk; a path inside it is no mount.
  expect(values(args, '-v').sort()).toEqual(
    [
      `${ticketDir}:${ticketDir}:${own}`,
      `${gitDir}:${gitDir}:${own}`,
      `${join(root, 'cli')}:${join(root, 'cli')}:ro,${own}`,
      `${join(root, 'docs-ro')}:${join(root, 'docs-ro')}:ro,${own}`,
    ].sort(),
  );
  expect(msb('create')[0]?.env?.MSB_HOME).toBe(join(root, 'msb'));
});

it('passes memory, cpus, rootDisk and image to new VMs', async () => {
  images = ['team/vm:3'];
  await start(
    runtime({ memory: '12g', cpus: 2, rootDisk: '60g', image: 'team/vm:3' }),
    'run-1',
  );
  const args = msb('create')[0]?.args as string[];
  expect(values(args, '-m')).toEqual(['12g']);
  expect(values(args, '-c')).toEqual(['2']);
  expect(values(args, '--root-disk')).toEqual(['flat:60g']);
  expect(args.at(-1)).toBe('team/vm:3');
  expect(calls.some((c) => c.file === 'docker')).toBe(false);
});

it('loads a configured image from the runner Docker as a flat root disk', async () => {
  await start(runtime({ image: 'team/vm:3' }), 'run-1');
  const docker = calls.filter((c) => c.file === 'docker').map((c) => c.args);
  expect(docker.map((a) => a[0])).toEqual(['save']);
  expect(docker[0]?.at(-1)).toBe('team/vm:3');
  // Without it msb calls the image "not cached" for a flat root disk.
  expect(values(msb('load')[0]?.args, '--materialize')).toEqual(['flat']);
});

it('builds its own image once per agent, for the run user, without a registry pull', async () => {
  const rt = runtime();
  await start(rt, 'run-1');
  await start(rt, 'run-2', 'BB-631');
  const builds = calls.filter(
    (c) => c.file === 'docker' && c.args[0] === 'build',
  );
  expect(builds).toHaveLength(1);
  expect(builds[0]?.args).toEqual(
    expect.arrayContaining(['RUN_UID=1234', 'RUN_GID=5678']),
  );
  expect(msb('load')).toHaveLength(1);
});

/** The kit `name` of the project, its startup command `boot-<name>`. */
const projectKit = (name = 'tool', more = '') => {
  const dir = join(root, 'project-kits', name);
  mkdirSync(dir, { recursive: true });
  writeFileSync(
    join(dir, `${name}.yaml`),
    `schemaVersion: "3"
kind: mixin
args: { version: { default: "1", buildArg: TOOL_VERSION } }
provides: ["${name}@1"]
requires: ["docker", "node"]
capabilities:
  - type: com.docker.sandbox/lifecycle@1
    config: { startup: [{ command: [boot-${name}, --now] }, { command: [as-root], user: "0" }] }
${more}`,
  );
  writeFileSync(join(dir, `${name}.dockerfile`), 'FROM scratch\n');
  return dir;
};
const withKits = (
  project: Record<string, Record<string, string>>,
  over: Partial<MicrosandboxDeps> = {},
): Partial<MicrosandboxDeps> => ({
  projectKits: { project, projectKits: join(root, 'project-kits') },
  ...over,
});
const docker = (verb: string) =>
  calls.filter((c) => c.file === 'docker' && c.args[0] === verb);
const startups = () =>
  msb('exec')
    .filter((c) => c.args.some((arg) => /^(boot-|as-root)/.test(arg)))
    .map((c) => [values(c.args, '-u')[0], ...c.args.slice(-2)]);

it('layers the kits onto its image, once per combination and without a registry', async () => {
  const dir = projectKit();
  const rt = runtime({}, withKits({ tool: { version: '2' } }));
  await start(rt, 'run-1');
  const [base, kit, final] = docker('build') as [Call, Call, Call];
  expect(docker('build')).toHaveLength(3);
  const tagOf = (c: Call) => values(c.args, '-t')[0] as string;
  expect(values(kit.args, '--build-arg')).toEqual(['TOOL_VERSION=2']);
  const context = kit.args.at(-1) as string;
  expect(values(kit.args, '-f')).toEqual([join(context, 'tool.dockerfile')]);
  expect(readdirSync(context)).toEqual(readdirSync(dir));
  expect(final.args.at(-1)).toBe('-');
  expect(final.input).toBe(
    `FROM ${tagOf(base)}\nCOPY --from=${tagOf(kit)} / /\n`,
  );
  expect(msb('create')[0]?.args.at(-1)).toBe(tagOf(final));
  expect(values(msb('load')[0]?.args, '--tag')).toEqual([tagOf(final)]);
  expect(docker('pull')).toEqual([]);
  // Loaded: the next VM, also of a new runner, builds and saves nothing.
  calls = [];
  await start(
    runtime({}, withKits({ tool: { version: '2' } })),
    'run-2',
    'BB-631',
  );
  expect(calls.filter((c) => c.file === 'docker')).toEqual([]);
});

it('layers the kit of an addon, and holds its runs when that is broken', async () => {
  projectKit();
  const deps = (folder: string): Partial<MicrosandboxDeps> => ({
    projectKits: {
      project: { tool: { version: '2' } },
      offered: [
        { alias: 'tool', kit: join(root, folder, 'tool'), addon: '@a/kits' },
      ],
    },
  });
  await start(runtime({}, deps('project-kits')), 'run-1');
  const args = docker('build')[1]?.args;
  expect(values(args, '--build-arg')).toEqual(['TOOL_VERSION=2']);
  expect(values(args, '-f')[0]).toMatch(/\/tool\.dockerfile$/);
  const err = await start(runtime({}, deps('gone')), 'run-2').catch(
    (e: unknown) => e,
  );
  expect(isDispatchBlocked(err)).toBe(true);
  expect((err as Error).message).toMatch(
    /kit tool of addon @a\/kits: no folder/,
  );
});

it('names the image by its base, kit files and arguments, not by a README', async () => {
  const dir = projectKit();
  let run = 0;
  const imageOf = async (
    args: Record<string, string> = {},
    over: Partial<MicrosandboxDeps> = {},
    options: MicrosandboxOptions = {},
  ) => {
    vms.clear();
    rmSync(join(root, 'cache'), { recursive: true, force: true });
    await start(
      runtime(options, withKits({ tool: args }, over)),
      `run-${++run}`,
    );
    return msb('create').at(-1)?.args.at(-1) as string;
  };
  const first = await imageOf();
  expect(first).toMatch(/^bakers-runtime-msb:[\w.-]{1,128}$/);
  writeFileSync(join(dir, 'README.md'), 'notes');
  expect(await imageOf()).toBe(first);
  const others = [
    first,
    await imageOf({ version: '2' }),
    await imageOf({}, { imageHash: 'img456' }),
    await imageOf({}, {}, { image: 'team/vm:3' }),
    await imageOf({}, {}, { image: 'team/vm:4' }),
  ];
  writeFileSync(join(dir, 'tool.dockerfile'), 'FROM scratch\nCOPY x /\n');
  others.push(await imageOf());
  expect(new Set(others).size).toBe(6);
});

it('layers kits onto a configured image without building one of its own', async () => {
  projectKit();
  await start(runtime({ image: 'team/vm:3' }, withKits({ tool: {} })), 'run-1');
  expect(docker('build')).toHaveLength(2);
  expect(docker('build')[1]?.input).toMatch(/^FROM team\/vm:3\n/);
});

it('brings DDEV only with its kit', async () => {
  expect(
    readFileSync(new URL('../image/Dockerfile', import.meta.url), 'utf8'),
  ).not.toMatch(/ddev/i);
  await start(runtime({ kits: ['ddev'] }), 'run-1');
  expect(
    docker('build').flatMap((c) => values(c.args, '--build-arg')),
  ).toContainEqual(expect.stringMatching(/^DDEV_VERSION=\d+\.\d+\.\d+$/));
});

it('runs the startup commands at every start, after Docker, as the run user unless told otherwise', async () => {
  projectKit();
  const rt = runtime({}, withKits({ tool: {} }));
  await start(rt, 'run-1');
  const once = [
    ['1234:5678', 'boot-tool', '--now'],
    ['0', 'sh', 'as-root'],
  ];
  expect(startups()).toEqual(once);
  const at = (part: string) =>
    calls.findIndex((c) => c.args.join(' ').includes(part));
  expect(at('docker info')).toBeLessThan(at('boot-tool'));
  await start(rt, 'run-2');
  expect(startups()).toEqual(once);
  vms.set(nameOf(), 'Stopped');
  await start(rt, 'run-3');
  expect(startups()).toEqual([...once, ...once]);
});

it('holds the run when a startup command fails, names the kit and repeats it at the next try', async () => {
  projectKit();
  const rt = runtime({}, withKits({ tool: {} }));
  failOn = (args) => args.includes('boot-tool');
  const err = await start(rt, 'run-1').catch((e: unknown) => e);
  expect(isDispatchBlocked(err)).toBe(true);
  expect((err as Error).message).toMatch(
    /kit tool: its startup command failed in sandbox .*broken/,
  );
  expect(msb('rm')).toHaveLength(0);
  failOn = undefined;
  await start(rt, 'run-2');
  expect(startups()).toHaveLength(3);
  expect(msb('create')).toHaveLength(1);
});

it('refuses a kit only sbx can apply, naming kit and reason', async () => {
  projectKit('net', '  - type: com.docker.sandbox/network@1\n');
  await expect(
    start(runtime({}, withKits({ net: {} })), 'run-1'),
  ).rejects.toThrow(
    /runtime-microsandbox: kit net uses com\.docker\.sandbox\/network@1/,
  );
  await expect(
    start(runtime({ kits: ['docker.io/sbx/playwright'] }), 'run-2'),
  ).rejects.toThrow(
    /runtime-microsandbox: kit docker\.io\/sbx\/playwright .*local directory/,
  );
});

it('runs in a VM only the startup commands of the kits it was made with', async () => {
  projectKit();
  await start(runtime(), 'run-1');
  // The project adds a kit and the runner restarts while the agent works.
  const later = runtime({}, withKits({ tool: {} }));
  await later.envCommand?.(workspaceOf('BB-63'), 'true', [], 'provision_up');
  expect(startups()).toEqual([]);
});

it('loads no image whose kit files changed while it was built', async () => {
  const dir = projectKit();
  const changing: MicrosandboxDeps['exec'] = async (file, args, opts) => {
    if (args[0] === 'build' && args.includes('-f'))
      writeFileSync(join(dir, 'tool.dockerfile'), 'FROM x\n');
    return exec(file, args, opts);
  };
  await expect(
    start(runtime({}, withKits({ tool: {} }, { exec: changing })), 'run-1'),
  ).rejects.toThrow(/kit files changed.*restart the runner/);
  expect(msb('load')).toEqual([]);
});

it('warns about a machine kit argument no kit here takes', async () => {
  await start(
    runtime({
      kits: ['ddev'],
      kitArgs: { versoin: '1.25.5', 'ddev.version': '1.25.5' },
    }),
    'run-1',
  );
  expect(warnings.join('\n')).toMatch(/kitArgs versoin/);
  expect(warnings.join('\n')).not.toMatch(/ddev\.version/);
});

it('holds a VM whose kits or arguments changed, and replaces one from before kits only for a kit its image lacked', async () => {
  projectKit();
  const messageOf = (rt: BbRuntime, uuid: string) =>
    start(rt, uuid).then(
      () => 'started',
      (e: Error) => e.message,
    );
  await start(runtime({}, withKits({ tool: {} })), 'run-1');
  expect(
    await messageOf(runtime({}, withKits({ tool: { version: '2' } })), 'run-2'),
  ).toMatch(/was created with kits .*msb rm/);
  expect(await messageOf(runtime(), 'run-3')).toMatch(/was created with kits/);
  const file = join(root, 'cache', `${nameOf()}.json`);
  const { kits, ...older } = JSON.parse(readFileSync(file, 'utf8'));
  expect(kits).toHaveLength(1);
  writeFileSync(file, JSON.stringify(older));
  expect(await messageOf(runtime({ kits: ['ddev'] }), 'run-4')).toBe('started');
  expect(msb('rm')).toHaveLength(0);
  expect(await messageOf(runtime({}, withKits({ tool: {} })), 'run-5')).toBe(
    'started',
  );
  expect(msb('rm')).toHaveLength(1);
  expect(msb('create')).toHaveLength(2);
});

it('checks the ticket branch out on the VM disk and marks the host copy stale', async () => {
  await start(runtime(), 'run-1');
  const ws = workspaceOf('BB-63');
  expect(readFileSync(join(inVm(ws), 'file'), 'utf8')).toBe('base');
  expect(readFileSync(join(inVm(ws), '.git'), 'utf8')).toBe(
    `gitdir: ${cloneOf('BB-63').gitDir}\n`,
  );
  expect(cloneOf('BB-63').hostWorkspace).toBe(false);
});

it('restarts the VM once when its Git mount is stale, and holds the run when that does not help', async () => {
  const rt = runtime();
  await start(rt, 'run-1');
  staleMount = true;
  await start(rt, 'run-2');
  expect(msb('stop')).toHaveLength(1);
  expect(booted.has(nameOf())).toBe(true);
  failOn = (args) => args.includes(cloneOf('BB-63').gitDir);
  const err = await start(rt, 'run-3').catch((e) => e);
  expect(isDispatchBlocked(err)).toBe(true);
  expect(err.message).toContain(cloneOf('BB-63').gitDir);
});

it('starts a stopped VM with its secrets and brings dockerd and the tool relay up again', async () => {
  const rt = runtime({
    secrets: { TOKEN: { value: 'real-value', hosts: ['git.example.com'] } },
  });
  await start(rt, 'run-1');
  expect(booted.has(nameOf())).toBe(true);
  vms.set(nameOf(), 'Stopped');
  booted.clear();
  await start(rt, 'run-2');
  expect(msb('create')).toHaveLength(1);
  // msb reads a secret's value from the client's env at every start.
  expect(msb('start')[0]?.env).toEqual({
    MSB_HOME: join(root, 'msb'),
    CLAUDE_CODE_OAUTH_TOKEN: OAUTH,
    TOKEN: 'real-value',
  });
  expect(booted.has(nameOf())).toBe(true);
  const jobs = msb('exec').filter((c) => c.args.includes('-d'));
  expect(jobs.map((c) => c.args.at(-1)).join('\n')).toMatch(/VSOCK-CONNECT:2:/);
  // A pid file kept on the VM's disk makes dockerd refuse to start.
  expect(jobs.map((c) => c.args.at(-1)).join('\n')).toMatch(
    /rm -f \/var\/run\/docker\.pid/,
  );
});

it('publishes distinct host ports even when the system offers one twice', async () => {
  const offers = [41000, 41000, 41001, 41001];
  await start(
    runtime({}, { freePort: async () => offers.shift() ?? nextPort++ + 100 }),
    'run-1',
  );
  const ports = values(msb('create')[0]?.args, '-p');
  expect(new Set(ports.map((p) => p.split(':')[1])).size).toBe(ports.length);
});

it('gives a stopped VM another host port when one of its ports was taken', async () => {
  const rt = runtime();
  await start(rt, 'run-1');
  const ports = values(msb('create')[0]?.args, '-p');
  expect(ports.length).toBeGreaterThan(1);
  expect(ports.every((p) => /^127\.0\.0\.1:\d+:\d+$/.test(p))).toBe(true);
  const [, host, guest] = (ports[1] as string).split(':');
  vms.set(nameOf(), 'Stopped');
  busyPorts.add(Number(host));
  await start(rt, 'run-2');
  expect(msb('modify').map((c) => c.args)).toEqual([
    [
      'modify',
      nameOf(),
      '--port-rm',
      `127.0.0.1:${host}`,
      '-p',
      `127.0.0.1:${nextPort - 1}:${guest}`,
    ],
  ]);
});

it('uses a changed model credential for the next run', async () => {
  await start(runtime(), 'run-1');
  const secrets = { CLAUDE_CODE_OAUTH_TOKEN: 'new-oauth' };
  await start(runtime(), 'run-2', 'BB-63', { secrets });
  expect(msb('stop')).toHaveLength(1);
  expect(msb('start')[0]?.env?.CLAUDE_CODE_OAUTH_TOKEN).toBe('new-oauth');
  await start(runtime(), 'run-3', 'BB-63', { secrets });
  expect(msb('stop')).toHaveLength(1);
});

it('never stops a VM for a new credential while a command runs in it', async () => {
  await start(runtime(), 'run-1');
  locked.add(nameOf());
  const held = await start(runtime(), 'run-2', 'BB-63', {
    secrets: { CLAUDE_CODE_OAUTH_TOKEN: 'new-oauth' },
  }).catch((e) => e);
  expect(isDispatchBlocked(held)).toBe(true);
  expect(held.message).toContain('a command still runs');
  expect(msb('stop')).toHaveLength(0);
});

it('names the kit when a startup command fails before a restart for a new credential', async () => {
  projectKit();
  const kits = withKits({ tool: {} });
  await start(runtime({}, kits), 'run-1');
  failOn = (args) => args.includes('boot-tool');
  // A new runner: it has not seen the VM boot.
  const held = await start(runtime({}, kits), 'run-2', 'BB-63', {
    secrets: { CLAUDE_CODE_OAUTH_TOKEN: 'new-oauth' },
  }).catch((e) => e);
  expect(isDispatchBlocked(held)).toBe(true);
  expect(held.message).toMatch(/kit tool: its startup command failed/);
  expect(held.message).not.toContain('a command still runs');
});

it('starts a stopped VM once for two commands at the same time', async () => {
  const rt = runtime();
  await start(rt, 'run-1');
  vms.set(nameOf(), 'Stopped');
  booted.clear();
  const ws = workspaceOf('BB-63');
  const restarted = runtime();
  await Promise.all([
    restarted.envCommand?.(ws, 'true', [], 'provision_up'),
    restarted.envCommand?.(ws, 'true', [], 'link'),
  ]);
  expect(msb('start')).toHaveLength(1);
});

it('goes on when another process started the VM first', async () => {
  const rt = runtime();
  await start(rt, 'run-1');
  const name = nameOf();
  vms.set(name, 'Stopped');
  failOn = (args) => {
    if (args[0] !== 'start') return false;
    vms.set(name, 'Running');
    return true;
  };
  await runtime().envCommand?.(
    workspaceOf('BB-63'),
    'true',
    [],
    'provision_up',
  );
  expect(booted.has(name)).toBe(true);
});

it('writes nothing through the directory the VM can change', async () => {
  const rt = runtime({}, { bakersEntry: '/cli/bin/bakers.js' });
  const { prepared } = await start(rt, 'run-1');
  expect(readdirSync(prepared?.homePath as string)).toEqual([]);
  const put = msb('exec').find((c) => c.args.includes('/cli/bin/bakers.js'));
  expect(values(put?.args, '-u')).toEqual(['1234:5678']);
});

it('builds another snapshot for another root disk or image', async () => {
  const templates = async (options: MicrosandboxOptions, over = {}) => {
    snapshots.clear();
    const rt = runtime(
      { warm: {}, ...options },
      {
        project: 'Site',
        projectRoot: parent,
        provisionUp: 'ddev start',
        ...over,
      },
    );
    await start(rt, 'run-1');
    await vi.waitFor(() => expect(snapshots.size).toBe(1));
    await vi.waitFor(() =>
      expect([...vms.keys()].filter((n) => n.includes('warm'))).toEqual([]),
    );
    await rt.removeTicket?.({
      uuid: 't',
      identifier: 'BB-63',
      worktreePath: workspaceOf('BB-63'),
    });
    refresh('BB-63');
    return [...snapshots][0];
  };
  const names = [
    await templates({}),
    await templates({ rootDisk: '60g' }),
    await templates({}, { imageHash: 'img456' }),
    await templates({ kits: ['node'] }),
    await templates({ kits: ['node'], kitArgs: { version: '24.0.0' } }),
  ];
  expect(new Set(names).size).toBe(5);
});

it('keeps every secret value out of argv, plan, state and command', async () => {
  const rt = runtime({
    secrets: { TOKEN: { value: 'real-value', hosts: ['git.example.com'] } },
  });
  const { wrapped } = await start(rt, 'run-1');
  const text = [
    JSON.stringify(calls.map((c) => c.args)),
    cacheText(),
    wrapped.command,
  ].join('\n');
  expect(text).not.toContain(OAUTH);
  expect(text).not.toContain('real-value');
  expect(text).not.toContain(TOKEN);
  expect(values(msb('create')[0]?.args, '--secret')).toEqual([
    'CLAUDE_CODE_OAUTH_TOKEN@api.anthropic.com',
    'TOKEN@git.example.com',
  ]);
  const plan = planOf('run-1');
  expect(plan.guestKeys).toContain('BAKERS_CONDUCTOR_TOKEN');
  expect(plan.guestKeys).not.toContain('CLAUDE_CODE_OAUTH_TOKEN');
});

it('runs the agent as the run user in the VM, with tools over vsock', async () => {
  const { url, wrapped, prepared } = await start(runtime(), 'run-1');
  const plan = planOf('run-1');
  expect(plan.argv.slice(0, 2)).toEqual(['exec', '-t']);
  expect(values(plan.argv, '-u')).toEqual(['1234:5678']);
  expect(values(plan.argv, '-w')).toEqual([workspaceOf('BB-63')]);
  expect(wrapped.env.HOME).toBe(prepared?.homePath);
  expect(wrapped.env.CLAUDE_CODE_OAUTH_TOKEN).toBeUndefined();
  // What the agent prepares its files with is the placeholder msb fills in.
  expect(prepared?.env).toEqual({
    CLAUDE_CODE_OAUTH_TOKEN: '$MSB_CLAUDE_CODE_OAUTH_TOKEN',
  });
  expect(plan.argv).toContain(nameOf());
  expect(plan.argv.at(-1)).toContain('claude --go');
  expect(plan.argv.at(-1)).toContain('/tmp/.bb-run-run-1.env');
  expect(wrapped.command).toContain('launch.mjs');
  const vsock = values(msb('create')[0]?.args, '--vsock')[0] as string;
  const [socket, port] = vsock.split(':');
  expect(plan.tools.socket).toBe(socket);
  // A socket path has room for 108 bytes; the cache may lie deep inside a checkout.
  expect(socket).toBe(join(root, 'msb/bakers', `${nameOf()}.sock`));
  // The guest's URL never changes, whatever port the runner's tool server has.
  expect(url).toBe(`http://127.0.0.1:${port}/mcp?x=1`);
  // Another runner on this host must not take over this run's tools.
  runtime().toolsUrl?.('http://127.0.0.1:50000/');
  expect(planOf('run-1').tools.port).toBe(47436);
  expect(cacheText()).not.toContain('50000');
});

it("commits as the host's Git user, unless the run's env names another", async () => {
  git(parent, 'config', 'user.name', "Ada O'Neil");
  git(parent, 'config', 'user.email', 'ada@example.com');
  const rt = runtime();
  const { wrapped } = await start(rt, 'run-1');
  const identity = {
    GIT_AUTHOR_NAME: "Ada O'Neil",
    GIT_AUTHOR_EMAIL: 'ada@example.com',
    GIT_COMMITTER_NAME: "Ada O'Neil",
    GIT_COMMITTER_EMAIL: 'ada@example.com',
  };
  expect(wrapped.env).toMatchObject(identity);
  expect(planOf('run-1').guestKeys).toEqual(
    expect.arrayContaining(Object.keys(identity)),
  );
  const own = await start(rt, 'run-2', 'BB-63', {
    env: { GIT_AUTHOR_NAME: 'Bot' },
  });
  expect(own.wrapped.env).toMatchObject({
    ...identity,
    GIT_AUTHOR_NAME: 'Bot',
  });
});

it('starts the run and warns when the host has no Git user', async () => {
  vi.stubEnv('GIT_CONFIG_GLOBAL', '/dev/null');
  vi.stubEnv('GIT_CONFIG_NOSYSTEM', '1');
  const { wrapped } = await start(runtime(), 'run-1');
  expect(Object.keys(wrapped.env).join()).not.toContain('GIT_');
  expect(warnings.join()).toContain('user.name and user.email');
});

it('starts over after a half-made VM', async () => {
  const rt = runtime();
  failOn = (args) => args[0] === 'create';
  const err = await start(rt, 'run-1').catch((e) => e);
  expect(isDispatchBlocked(err)).toBe(true);
  failOn = undefined;
  await start(rt, 'run-2');
  const name = nameOf();
  rmSync(join(root, 'cache', `${name}.json`));
  calls = [];
  await start(rt, 'run-3');
  expect(msb('rm').map((c) => c.args)).toEqual([['rm', '-f', name]]);
  expect(msb('create')).toHaveLength(1);
});

/** Options that no longer fit a VM made with none. */
const changes: Array<[string, () => MicrosandboxOptions, RegExp]> = [
  ['mounts', () => ({ readPaths: [join(root, 'other')] }), /lacks .*other:ro/],
  ['hosts', () => ({ allowHosts: ['new.example.com'] }), /hosts or secrets/],
  [
    'secrets',
    () => ({
      secrets: { TOKEN: { value: 'real-value', hosts: ['git.example.com'] } },
    }),
    /hosts or secrets/,
  ],
  ['first kits', () => ({ kits: ['ddev'] }), /without kits, configured .*ddev/],
];
const replaced = () => infos.filter((ctx) => 'reason' in ctx);
/** A dispatch that must be held. */
const heldBy = async (dispatch: Promise<unknown>) => {
  const err = await dispatch.catch((e: unknown) => e);
  if (!isDispatchBlocked(err)) throw new Error(`not held: ${String(err)}`);
  return err;
};

it.each(
  changes,
)('replaces an unused VM when the %s changed, in the same dispatch', async (_what, options, reason) => {
  await start(runtime(), 'run-1');
  const name = nameOf();
  mkdirSync(join(root, 'other'));
  calls = [];
  infos = [];
  const { wrapped } = await start(runtime(options()), 'run-2');
  expect(wrapped.command).toContain('launch.mjs');
  expect(msb('rm').map((c) => c.args)).toEqual([['rm', '-f', name]]);
  expect(msb('create')).toHaveLength(1);
  expect(replaced()).toEqual([
    { sandbox: name, reason: expect.stringMatching(reason) },
  ]);
  expect(JSON.stringify(infos)).not.toMatch(/real-value|oauth-secret/);
  // The new VM fits: nothing is replaced twice.
  await start(runtime(options()), 'run-3');
  expect(msb('create')).toHaveLength(1);
});

it('keeps a VM when the same hosts and secrets are listed in another order', async () => {
  const listed = (order: (list: string[]) => string[]) =>
    runtime({
      allowHosts: order(['a.example.com', 'b.example.com:8443']),
      network: { allow: order(['c.example.com', 'd.example.com']) },
      secrets: Object.fromEntries(
        order(['ONE', 'TWO']).map((name) => [
          name,
          { value: name, hosts: order(['e.example.com', 'f.example.com']) },
        ]),
      ),
    });
  await start(
    listed((list) => list),
    'run-1',
  );
  await start(
    listed((list) => list.toReversed()),
    'run-2',
  );
  expect(msb('rm')).toHaveLength(0);
  expect(msb('create')).toHaveLength(1);
});

it('replaces a crashed VM that fits, and starts a stopped one with its data', async () => {
  const rt = runtime();
  await start(rt, 'run-1');
  const name = nameOf();
  vms.set(name, 'Stopped');
  await start(rt, 'run-2');
  expect(msb('rm')).toHaveLength(0);
  vms.set(name, 'Crashed');
  await start(rt, 'run-3');
  expect(msb('rm')).toHaveLength(1);
  expect(msb('create')).toHaveLength(2);
  expect(replaced()).toEqual([{ sandbox: name, reason: 'has crashed' }]);
});

it('checks a commit of the replaced VM out in the new one', async () => {
  await start(runtime(), 'run-1');
  const ws = inVm(workspaceOf('BB-63'));
  writeFileSync(join(ws, 'file'), 'from the old VM');
  git(ws, '-c', 'user.name=t', '-c', 'user.email=t@t', 'commit', '-qam', 'c');
  refresh('BB-63');
  await start(runtime({ allowHosts: ['new.example.com'] }), 'run-2');
  expect(msb('rm')).toHaveLength(1);
  expect(readFileSync(join(ws, 'file'), 'utf8')).toBe('from the old VM');
});

it('holds the run when the VM that no longer fits cannot be removed', async () => {
  await start(runtime(), 'run-1');
  const name = nameOf();
  const messages = new Set<string>();
  // The ticket shows a message once, and only up to a size: msb's own words stay out of it.
  for (const error of ['disk busy', 'x'.repeat(10_000)]) {
    failOn = (args) => {
      if (args[0] === 'rm') throw new Error(error);
      return false;
    };
    const err = await heldBy(
      start(runtime({ allowHosts: ['new.example.com'] }), 'run-2'),
    );
    expect(err.needsPerson).toBe(true);
    messages.add(err.message);
    expect(JSON.stringify(warned)).toContain(error);
  }
  expect([...messages]).toEqual([
    expect.stringContaining(`MSB_HOME=${join(root, 'msb')} msb rm -f ${name}`),
  ]);
  expect(msb('create')).toHaveLength(1);
  expect(replaced()).toEqual([]);
  // Its record stays, so the next dispatch replaces it.
  failOn = undefined;
  await start(runtime({ allowHosts: ['new.example.com'] }), 'run-3');
  expect(msb('create')).toHaveLength(2);
});

it('holds a run of another agent on the VM, even a crashed one, and names the command', async () => {
  await start(runtime(), 'run-1');
  for (const status of ['Running', 'Crashed'] as const) {
    vms.set(nameOf(), status);
    const err = await heldBy(
      start(runtime(), 'run-2', 'BB-63', { harness: 'codex' }),
    );
    expect(err.needsPerson).toBe(true);
    expect(err.message).toContain(
      `MSB_HOME=${join(root, 'msb')} msb rm -f ${nameOf()}`,
    );
  }
  expect(msb('rm')).toHaveLength(0);
});

it.each<[string, () => BbRuntime]>([
  [
    'a kit argument changed',
    () => runtime({}, withKits({ tool: { version: '2' } })),
  ],
  ['a kit was dropped', () => runtime()],
  [
    'hosts changed along with a kit',
    () =>
      runtime(
        { allowHosts: ['new.example.com'] },
        withKits({ tool: { version: '2' } }),
      ),
  ],
  [
    'the new kit cannot be built',
    () => {
      failOn = (args) => args[0] === 'build';
      return runtime({}, withKits({ tool: { version: 'none' } }));
    },
  ],
])('keeps an unused VM, even a crashed one, when %s, until it is gone', (_what, later) =>
  withClock(async () => {
    projectKit();
    await start(runtime({}, withKits({ tool: {} })), 'run-1');
    const name = nameOf();
    for (const status of ['Running', 'Stopped', 'Crashed'] as const) {
      vms.set(name, status);
      const err = await heldBy(start(later(), 'run-2'));
      expect(err.needsPerson).toBe(true);
      expect(err.message).toContain('was created with kits');
      expect(err.message).toContain(
        `MSB_HOME=${join(root, 'msb')} msb rm -f ${name}`,
      );
      expect(msb('rm')).toHaveLength(0);
      expect(await err.recheck()).toBe(false);
      vms.delete(name);
      expect(await err.recheck()).toBe(true);
      vms.set(name, status);
    }
    // With the old kits back, the same VM serves the ticket.
    failOn = undefined;
    vms.set(name, 'Stopped');
    await start(runtime({}, withKits({ tool: {} })), 'run-3');
    expect(msb('rm')).toHaveLength(0);
    expect(msb('create')).toHaveLength(1);
  }));

const changed = { allowHosts: ['new.example.com'] };
const failLock = (args: string[]) => args.join(' ').includes('flock -xn');

it.each<[string, () => unknown, () => unknown, RegExp]>([
  [
    'a client works in it',
    () => processes.push(`msb exec -t ${nameOf()} -- sh`),
    () => processes.pop(),
    /is in use/,
  ],
  [
    'a command holds its lock',
    () => locked.add(nameOf()),
    () => locked.clear(),
    /is in use/,
  ],
  [
    'a command was just let in',
    () =>
      runtime().envCommand?.(workspaceOf('BB-63'), 'true', [], 'provision_up'),
    () => vi.setSystemTime(Date.now() + 10_000),
    /is in use/,
  ],
  [
    'the check fails',
    () => {
      failOn = failLock;
    },
    () => {
      failOn = undefined;
    },
    /msb exec failed: broken/,
  ],
])('keeps a VM that no longer fits while %s, and replaces it afterwards', async (_what, use, free, message) => {
  vi.useFakeTimers({ toFake: ['Date'] });
  try {
    await start(runtime(), 'run-1');
    const name = nameOf();
    await use();
    const err = await heldBy(start(runtime(changed), 'run-2'));
    expect(err.message).toMatch(message);
    expect(msb('rm')).toHaveLength(0);
    expect(vms.get(name)).toBe('Running');
    await free();
    await start(runtime(changed), 'run-3');
    expect(msb('rm')).toHaveLength(1);
    expect(msb('create')).toHaveLength(2);
  } finally {
    vi.useRealTimers();
  }
});

it('waits for a command before it replaces a VM made without kits', async () => {
  await start(runtime(), 'run-1');
  locked.add(nameOf());
  const err = await heldBy(start(runtime({ kits: ['ddev'] }), 'run-2'));
  expect(err.message).toMatch(/without kits.*is in use/);
  // It ends by itself: nobody has to act.
  expect(err.needsPerson).toBe(false);
  expect(msb('rm')).toHaveLength(0);
  locked.clear();
  await start(runtime({ kits: ['ddev'] }), 'run-3');
  expect(msb('rm')).toHaveLength(1);
  expect(msb('create')).toHaveLength(2);
});

it('keeps a VM made without kits until the image with the first ones is built', async () => {
  projectKit();
  await start(runtime(), 'run-1');
  const name = nameOf();
  calls = [];
  const noBuild: MicrosandboxDeps['exec'] = async (file, args, opts) => {
    if (file === 'docker' && args[0] === 'build')
      throw new Error('docker build failed: no such version');
    return exec(file, args, opts);
  };
  const err = await heldBy(
    start(runtime({}, withKits({ tool: {} }, { exec: noBuild })), 'run-2'),
  );
  expect(err.message).toContain('docker build failed: no such version');
  expect(msb('rm')).toHaveLength(0);
  expect(vms.get(name)).toBe('Running');
  await start(runtime({}, withKits({ tool: {} })), 'run-3');
  expect(msb('rm')).toHaveLength(1);
  expect(msb('create')).toHaveLength(1);
});

it('does not start a stopped VM to see whether it is in use', async () => {
  await start(runtime(), 'run-1');
  vms.set(nameOf(), 'Stopped');
  await start(runtime(changed), 'run-2');
  expect(msb('start')).toHaveLength(0);
  expect(msb('create')).toHaveLength(2);
});

/** Holds made with a clock that stands still, so only the cause can end them. */
const withClock = async (test: () => Promise<void>) => {
  vi.useFakeTimers({ toFake: ['Date'] });
  try {
    await test();
  } finally {
    vi.useRealTimers();
  }
};

it('ends an in-use hold once the VM is free, or gone', () =>
  withClock(async () => {
    await start(runtime(), 'run-1');
    const name = nameOf();
    locked.add(name);
    const err = await heldBy(start(runtime(changed), 'run-2'));
    expect(await err.recheck()).toBe(false);
    // The conductor keeps a hold whose recheck fails.
    failOn = failLock;
    await expect(err.recheck()).rejects.toThrow('msb exec failed');
    failOn = undefined;
    locked.clear();
    expect(await err.recheck()).toBe(true);
    locked.add(name);
    vms.delete(name);
    expect(await err.recheck()).toBe(true);
  }));

it('keeps the hold, and the runner going, while msb does not answer a recheck', async () => {
  await start(runtime(), 'run-1');
  locked.add(nameOf());
  let answer: (() => void) | undefined;
  let hangs = false;
  const slow: MicrosandboxDeps['exec'] = async (file, args, opts) => {
    if (hangs)
      await new Promise<void>((done) => {
        answer = done;
      });
    return exec(file, args, opts);
  };
  const err = await heldBy(start(runtime(changed, { exec: slow }), 'run-2'));
  locked.clear();
  vi.useFakeTimers({ toFake: ['Date', 'setTimeout', 'clearTimeout'] });
  try {
    hangs = true;
    const first = err.recheck();
    await vi.advanceTimersByTimeAsync(10_000);
    expect(await first).toBe(false);
    // The next cycle neither waits again nor starts another msb.
    calls = [];
    expect(await err.recheck()).toBe(false);
    expect(calls).toEqual([]);
    hangs = false;
    answer?.();
    await vi.advanceTimersByTimeAsync(0);
    expect(await err.recheck()).toBe(true);
  } finally {
    vi.useRealTimers();
  }
});

it.skipIf(spawnSync('flock', ['--version']).error)(
  'reads the command lock from a real lock file',
  async () => {
    await start(runtime(), 'run-1');
    await start(runtime(changed), 'run-2');
    const script = msb('exec')
      .map((c) => c.args.at(-1) as string)
      .find((text) => text.includes('flock -xn')) as string;
    const lock = join(root, 'lock');
    const ask = script.replace(/\/tmp\/\S+/, lock);
    expect(ask).toContain(lock);
    const sh = (...command: string[]) =>
      execFileSync(command[0] as string, command.slice(1), {
        encoding: 'utf8',
      }).trim();
    expect(sh('sh', '-c', ask)).toBe('');
    expect(sh('flock', '-s', '-o', lock, 'sh', '-c', ask)).toBe('held');
  },
);

it('ends the hold for a credential restart once the command has ended', () =>
  withClock(async () => {
    await start(runtime(), 'run-1');
    locked.add(nameOf());
    const err = await heldBy(
      start(runtime(), 'run-2', 'BB-63', {
        secrets: { CLAUDE_CODE_OAUTH_TOKEN: 'new-oauth' },
      }),
    );
    expect(await err.recheck()).toBe(false);
    locked.clear();
    expect(await err.recheck()).toBe(true);
  }));

it.each<[string, () => void, Partial<RuntimeLaunch>, MicrosandboxOptions]>([
  ['it was made for another agent', () => {}, { harness: 'codex' }, {}],
  [
    'it could not be removed',
    () => {
      failOn = (args) => args[0] === 'rm';
    },
    {},
    changed,
  ],
  [
    'it does not start',
    () => {
      vms.set(nameOf(), 'Stopped');
      failOn = (args) => args[0] === 'start';
    },
    {},
    {},
  ],
  [
    'it cannot read the Git directory',
    () => {
      failOn = (args) => args.includes(cloneOf('BB-63').gitDir);
    },
    {},
    {},
  ],
])('ends a hold once the VM is gone when %s, else after 5 minutes', (_what, breakIt, over, options) =>
  withClock(async () => {
    await start(runtime(), 'run-1');
    breakIt();
    const err = await heldBy(start(runtime(options), 'run-2', 'BB-63', over));
    expect(await err.recheck()).toBe(false);
    const status = vms.get(nameOf()) ?? 'Running';
    const name = nameOf();
    vms.delete(name);
    expect(await err.recheck()).toBe(true);
    vms.set(name, status);
    expect(await err.recheck()).toBe(false);
    vi.setSystemTime(Date.now() + 5 * 60_000);
    expect(await err.recheck()).toBe(true);
  }));

it('holds a failed create for the full 5 minutes, also after a replacement', () =>
  withClock(async () => {
    await start(runtime(), 'run-1');
    failOn = (args) => args[0] === 'create';
    const err = await heldBy(start(runtime(changed), 'run-2'));
    expect(vms.size).toBe(0);
    expect(await err.recheck()).toBe(false);
    vi.setSystemTime(Date.now() + 5 * 60_000);
    expect(await err.recheck()).toBe(true);
  }));

it("never touches another runner's VM of the same ticket in one MSB_HOME", async () => {
  const mine = runtime();
  const other = runtime({}, { cachePath: join(root, 'cache2') });
  await start(mine, 'run-1');
  await start(other, 'run-2');
  expect(vms.size).toBe(2);
  await other.removeTicket?.({
    uuid: 't',
    identifier: 'BB-63',
    worktreePath: workspaceOf('BB-63'),
  });
  expect(vms.size).toBe(1);
  await start(mine, 'run-3');
  expect(msb('create')).toHaveLength(2);
});

it('holds a run whose credential or login file cannot reach the VM', async () => {
  const none = await start(runtime(), 'run-1', 'BB-63', {
    secrets: {},
    env: {},
  }).catch((e) => e);
  expect(none.message).toMatch(/set CLAUDE_CODE_OAUTH_TOKEN/);
  expect(isDispatchBlocked(none)).toBe(true);
  // Env files are read at start, so only a restart heals it.
  expect(await none.recheck()).toBe(false);
  const bound = await start(runtime(), 'run-2', 'BB-63', {
    bindPaths: [{ source: join(root, 'cli'), target: '/x/auth.json' }],
  }).catch((e) => e);
  expect(isDispatchBlocked(bound)).toBe(true);
  expect(bound.message).toContain('/x/auth.json');
  expect(vms.size).toBe(0);
});

it('refuses broad and protected paths before any VM starts', async () => {
  const rt = runtime();
  const operator = join(root, 'operator');
  for (const [over, why] of [
    [{ readPaths: ['/'] }, /broad/],
    [{ readPaths: [operator] }, /broad/],
    [{ readPaths: [join(root, 'missing')] }, /not an existing absolute path/],
    [{ writePaths: [join(root, 'cli')] }, /protected write path/],
    [{ writePaths: [cloneOf('BB-63').gitDir] }, /protected write path/],
  ] as const)
    await expect(
      start(rt, 'run-1', 'BB-63', over as Partial<RuntimeLaunch>),
    ).rejects.toThrow(why);
  expect(msb('create')).toHaveLength(0);
});

it('runs a command tool inside the VM, forwarding arguments and env by name', async () => {
  const rt = runtime({
    secrets: { TOKEN: { value: 'real-value', hosts: ['git.example.com'] } },
  });
  const ws = workspaceOf('BB-63');
  await expect(rt.envCommand?.(ws, 'up', [])).rejects.toThrow(
    `runtime-microsandbox: no sandbox for ${ws} yet`,
  );
  await start(rt, 'run-1');
  const command = (await rt.envCommand?.(
    ws,
    'printf "%s|" "$1" "$2" "$ODD" "$TOKEN"; exit 7',
    ['ODD', 'TOKEN'],
    'link',
  )) as string;
  expect(command).not.toContain('real-value');
  // A stand-in msb that runs what follows `--` here, with its argv recorded.
  mkdirSync(join(root, 'bin'));
  writeFileSync(
    join(root, 'bin/msb'),
    `#!/bin/sh\nprintf '%s\\n' "$*" > "${root}/argv"\nwhile [ "$1" != -- ]; do shift; done; shift\nTOKEN='$MSB_TOKEN' exec "$@"\n`,
  );
  chmodSync(join(root, 'bin/msb'), 0o755);
  const odd = `it's "$HOME"\nline two`;
  const ran = spawnSync('sh', ['-c', command, 'sh', 'one arg', 'two'], {
    encoding: 'utf8',
    env: {
      PATH: `${join(root, 'bin')}:${process.env.PATH}`,
      ODD: odd,
      TOKEN: 'host-value',
    },
  });
  expect(ran.stdout).toBe(`one arg|two|${odd}|$MSB_TOKEN|`);
  expect(ran.status).toBe(7);
  const argv = readFileSync(join(root, 'argv'), 'utf8');
  expect(argv).toContain(`-u 1234:5678 -w ${ws} ${nameOf()} --`);
  expect(argv).not.toContain('line two');
  // Nothing of the env stays on disk.
  expect(cacheText()).not.toContain('line two');
});

it('starts a stopped VM for provision_up, but never for a tunnel recheck or a probe', async () => {
  const rt = runtime();
  await start(rt, 'run-1');
  const ws = workspaceOf('BB-63');
  vms.set(nameOf(), 'Stopped');
  booted.clear();
  await expect(rt.envCommand?.(ws, 'true', [], 'ports')).rejects.toThrow(
    /is not running; start its site first/,
  );
  await rt.envCommand?.(ws, 'true', []);
  expect(vms.get(nameOf())).toBe('Stopped');
  await rt.envCommand?.(ws, 'true', [], 'provision_up');
  expect(vms.get(nameOf())).toBe('Running');
  expect(booted.has(nameOf())).toBe(true);
});

it('starts a stopped VM after a runner restart; the next run brings the credential back', async () => {
  await start(runtime(), 'run-1');
  vms.set(nameOf(), 'Stopped');
  booted.clear();
  const rt = runtime();
  await rt.envCommand?.(workspaceOf('BB-63'), 'true', [], 'provision_up');
  // msb refuses to start with an unset secret; the real one is unknown until a run brings it.
  expect(msb('start')[0]?.env?.CLAUDE_CODE_OAUTH_TOKEN).toBe('unset');
  await start(rt, 'run-2');
  expect(msb('start').at(-1)?.env?.CLAUDE_CODE_OAUTH_TOKEN).toBe(OAUTH);
});

it('warns and goes on when the image brings no Docker', async () => {
  const exec2: MicrosandboxDeps['exec'] = async (file, args, opts) => {
    if (args.join(' ').includes('docker info')) throw new Error('not found');
    return exec(file, args, opts);
  };
  await start(runtime({}, { exec: exec2 }), 'run-1');
  expect(warnings.join('\n')).toMatch(/Docker does not answer/);
});

it('starts a new VM from the project snapshot and rebuilds it from a clean one', async () => {
  const warmDeps = {
    project: 'Site',
    projectRoot: parent,
    provisionUp: { test: 'ddev start' },
    warmProfile: 'test',
  };
  // No template yet: the ticket starts cold and one is built behind it.
  await start(runtime({ warm: {} }, warmDeps), 'run-1');
  await vi.waitFor(() =>
    expect(msb('snapshot').at(-1)?.args[1]).toBe('create'),
  );
  await vi.waitFor(() =>
    expect([...vms.keys()].filter((n) => n.includes('warm'))).toEqual([]),
  );
  const [cold, build] = msb('create').map((c) => c.args) as [
    string[],
    string[],
  ];
  expect(cold).not.toContain('--from-snapshot');
  // No agent home, credential value or ticket clone goes into it.
  expect(values(build, '-v')).toHaveLength(1);
  expect(values(build, '-v')[0]).toMatch(/warm-site-/);
  expect(values(build, '--secret')).toEqual([]);
  const snapshot = msb('snapshot').at(-1)?.args[2] as string;
  await start(runtime({ warm: {} }, warmDeps), 'run-2', 'BB-631');
  const warm = msb('create').at(-1)?.args as string[];
  expect(values(warm, '--from-snapshot')).toEqual([snapshot]);
  // The snapshot remembers the build VM's mount, which is gone.
  expect(warm).toContain('--allow-missing-resources');
  expect(warm).not.toContain('--root-disk');
  expect(values(warm, '--secret')).toEqual([
    'CLAUDE_CODE_OAUTH_TOKEN@api.anthropic.com',
  ]);
});
