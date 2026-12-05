import { execFileSync } from 'node:child_process';
import {
  existsSync,
  mkdirSync,
  mkdtempSync,
  readFileSync,
  rmSync,
  statSync,
  writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import type { RuntimeLaunch } from '@bakers-build/conductor/contract';
import {
  createRunClone,
  isDispatchBlocked,
  type RunClone,
} from '@bakers-build/core';
import { afterEach, beforeEach, expect, it } from 'vitest';
import { type MicrosandboxDeps, microsandboxRuntime } from '../src/backend.js';

let root: string;
let ws: string;
let clone: RunClone;
const git = (cwd: string, ...args: string[]) =>
  execFileSync('git', args, { cwd, stdio: 'pipe' }).toString().trim();
beforeEach(() => {
  root = mkdtempSync(join(tmpdir(), 'bb-msb-'));
  const main = join(root, 'main');
  ws = join(root, 'tree');
  mkdirSync(main);
  mkdirSync(join(root, 'cli'));
  mkdirSync(join(root, 'docs-ro'));
  mkdirSync(join(root, 'operator'));
  git(main, 'init', '-q');
  git(
    main,
    '-c',
    'user.name=test',
    '-c',
    'user.email=test@test',
    'commit',
    '-q',
    '--allow-empty',
    '-m',
    'base',
  );
  git(main, 'branch', 'run');
  clone = createRunClone({
    parent: main,
    workspace: ws,
    gitDir: join(root, 'storage/run.git'),
    branch: 'run',
  });
});
afterEach(() => rmSync(root, { recursive: true, force: true }));

type Call = { file: string; args: string[]; env?: Record<string, string> };
/** A host where msb and docker answer from fixed state; records every call. */
function host(
  state: {
    msbImages?: string;
    dockerImage?: boolean;
    ls?: string | Error;
  } = {},
) {
  const calls: Call[] = [];
  const warnings: string[] = [];
  const exec: MicrosandboxDeps['exec'] = async (file, args, opts) => {
    calls.push({ file, args, ...(opts?.env ? { env: opts.env } : {}) });
    const cmd = `${file} ${args.join(' ')}`;
    if (cmd === 'msb image ls') return { stdout: state.msbImages ?? '' };
    if (cmd.startsWith('docker image inspect') && !state.dockerImage)
      throw new Error('No such image');
    if (cmd === 'msb ls') {
      if (state.ls instanceof Error) throw state.ls;
      return { stdout: state.ls ?? '' };
    }
    return { stdout: '' };
  };
  const deps: MicrosandboxDeps = {
    exec,
    env: { HOME: join(root, 'operator'), PATH: '/usr/bin:/bin' },
    cachePath: join(root, 'cache'),
    cliRoot: join(root, 'cli'),
    msbHome: '/srv/msb',
    version: '0.0.1-abc',
    dockerImageDir: '/pkg/runtime-docker/image',
    imageDir: '/pkg/runtime-microsandbox/image',
    imageHash: 'img123',
    uid: 1234,
    gid: 5678,
    logger: {
      info: () => {},
      warn: (_ctx: unknown, msg: string) => warnings.push(msg),
      error: () => {},
      debug: () => {},
    } as unknown as MicrosandboxDeps['logger'],
  };
  return { calls, warnings, deps };
}

const run = { uuid: 'test-run', id: 1 };
const claudeApi = {
  target: 'https://api.anthropic.com',
  baseUrlEnv: 'ANTHROPIC_BASE_URL',
  keyEnv: 'ANTHROPIC_API_KEY',
  credentialHint: 'set ANTHROPIC_API_KEY',
  auth: { ANTHROPIC_API_KEY: { set: { 'x-api-key': '{value}' } } },
};
const planOf = (uuid = 'test-run') =>
  JSON.parse(readFileSync(join(root, 'cache', `${uuid}.launch.json`), 'utf8'));

async function launch(
  h: ReturnType<typeof host>,
  over: Partial<RuntimeLaunch> = {},
  options = { readPaths: [join(root, 'docs-ro')] },
) {
  const runtime = microsandboxRuntime(options, h.deps);
  const context = await runtime.prepareRun!(run, {});
  const result = await runtime.wrap({
    command: 'claude --print hi',
    env: { BAKERS_RUN_TOKEN: 'run-token', PATH: '/host/path' },
    workspacePath: ws,
    gitDir: clone.gitDir,
    run,
    harness: 'claude',
    installCommand: 'npm i -g claude',
    ...context,
    ...over,
  });
  return { runtime, context, result };
}

it('prepares a private 0700 home and rejects unsafe run names', async () => {
  const runtime = microsandboxRuntime({}, host().deps);
  const { homePath } = await runtime.prepareRun!(run, {});
  expect(homePath).toBe(join(root, 'cache/test-run'));
  expect(statSync(homePath).mode & 0o777).toBe(0o700);
  await expect(
    runtime.prepareRun!({ uuid: '../escape', id: 1 }, {}),
  ).rejects.toThrow(/uuid/);
});

it('starts one named VM with the run clone mounted and the agent as the host user', async () => {
  const h = host({ msbImages: 'bakers-runtime-msb 0.0.1-abc-x' });
  const { context, result } = await launch(h);
  const { argv, guestScript } = planOf();
  const pairs = (flag: string) =>
    argv.flatMap((a: string, i: number) => (argv[i - 1] === flag ? [a] : []));
  // Named per conductor, so one conductor never reaps another's VMs in a shared MSB_HOME.
  expect(argv.slice(0, 2)).toEqual(['run', '--name']);
  expect(argv[2]).toMatch(/^bb-run-[0-9a-f]{8}-test-run$/);
  expect(pairs('-v')).toEqual(
    expect.arrayContaining([
      `${ws}:${ws}`,
      `${clone.gitDir}:${ws}/.git`,
      `${join(root, 'cli')}:${join(root, 'cli')}:ro`,
      `${join(root, 'docs-ro')}:${join(root, 'docs-ro')}:ro`,
      `${context.homePath}:${context.homePath}`,
    ]),
  );
  // The worktree is mounted before the Git directory laid over its `.git`.
  expect(pairs('-v').indexOf(`${ws}:${ws}`)).toBeLessThan(
    pairs('-v').indexOf(`${clone.gitDir}:${ws}/.git`),
  );
  expect(pairs('-w')).toEqual([ws]);
  expect(guestScript).toContain('setpriv --reuid=1234 --regid=5678');
  // The agent can never regain root, so guest-side read-only mounts stay read-only.
  expect(guestScript).toContain(
    '--no-new-privs --inh-caps=-all --bounding-set=-all',
  );
  expect(guestScript).toContain('claude --print hi');
  expect(result.command).toContain('launch.mjs');
  expect(result.env.MSB_HOME).toBe('/srv/msb');
  // msb is found on the conductor's PATH, not the guest's.
  expect(planOf().hostPath).toBe('/usr/bin:/bin');
});

it('never shares the host network; the tool server is reached over vsock only', async () => {
  const h = host({ msbImages: '0.0.1-abc-x' });
  const runtime = microsandboxRuntime({}, h.deps);
  expect(runtime.toolsUrl!('http://127.0.0.1:47436/mcp?x=1')).toBe(
    'http://127.0.0.1:47436/mcp?x=1',
  );
  const context = await runtime.prepareRun!(run, {});
  await runtime.wrap({
    command: 'true',
    env: {},
    workspacePath: ws,
    run,
    harness: 'claude',
    installCommand: 'i',
    ...context,
  });
  const plan = planOf();
  const net = plan.argv.flatMap((a: string, i: number) =>
    plan.argv[i - 1] === '--net' ? [a] : [],
  );
  expect(net).toEqual(['public']);
  expect(plan.argv).not.toContain('host');
  expect(plan.argv).toContain(`${context.homePath}.tools.sock:47436`);
  expect(plan.tools).toEqual({
    socket: `${context.homePath}.tools.sock`,
    port: 47436,
  });
  expect(plan.guestScript).toContain('VSOCK-CONNECT:2:47436');
});

it('keeps the model credential out of the VM: msb gets a secret placeholder', async () => {
  const h = host({ msbImages: '0.0.1-abc-x' });
  const { result } = await launch(h, {
    modelApi: claudeApi,
    secrets: { ANTHROPIC_API_KEY: 'sk-test-secret' },
    env: { ANTHROPIC_API_KEY: 'sk-test-secret', BAKERS_RUN_TOKEN: 't' },
  });
  const plan = planOf();
  expect(plan.argv).toContain('ANTHROPIC_API_KEY@api.anthropic.com');
  expect(plan.guestKeys).not.toContain('ANTHROPIC_API_KEY');
  expect(plan.guestKeys).toContain('BAKERS_RUN_TOKEN');
  expect(plan.clientKeys).toContain('ANTHROPIC_API_KEY');
  expect(JSON.stringify(plan)).not.toContain('sk-test-secret');
  expect(result.command).not.toContain('sk-test-secret');
  // The msb client on the host reads the value; the guest never gets it.
  expect(result.env.ANTHROPIC_API_KEY).toBe('sk-test-secret');
});

it('refuses an agent whose model credential is missing', async () => {
  const refusal = await launch(host({ msbImages: '0.0.1-abc-x' }), {
    modelApi: claudeApi,
  }).catch((e) => e);
  expect(refusal.message).toMatch(/set ANTHROPIC_API_KEY/);
  // Held, not retried: env files are read at start, so only a restart heals it.
  expect(isDispatchBlocked(refusal)).toBe(true);
  expect(await refusal.recheck()).toBe(false);
});

it('loads the runtime-docker image into msb once, without any registry pull', async () => {
  const h = host();
  const runtime = microsandboxRuntime({}, h.deps);
  for (const uuid of ['run-a', 'run-b']) {
    const r = { uuid, id: 1 };
    const context = await runtime.prepareRun!(r, {});
    await runtime.wrap({
      command: 'true',
      env: {},
      workspacePath: ws,
      run: r,
      harness: 'claude',
      installCommand: 'npm i -g claude',
      ...context,
    });
  }
  const cmds = h.calls.map((c) => `${c.file} ${c.args.join(' ')}`);
  const builds = cmds.filter((c) => c.startsWith('docker build'));
  expect(builds).toHaveLength(2);
  expect(builds[0]).toContain('/pkg/runtime-docker/image');
  expect(builds[0]).toMatch(/-t bakers-runtime:0\.0\.1-abc-\w{12} /);
  expect(builds[1]).toContain('/pkg/runtime-microsandbox/image');
  expect(cmds.filter((c) => c.startsWith('docker save'))).toHaveLength(1);
  expect(cmds.filter((c) => c.startsWith('msb load -i'))).toHaveLength(1);
  expect(cmds.some((c) => /\bpull\b/.test(c))).toBe(false);
  expect(
    h.calls
      .filter((c) => c.file === 'msb')
      .every((c) => c.env?.MSB_HOME === '/srv/msb'),
  ).toBe(true);
  expect(planOf('run-a').image).toBe(planOf('run-b').image);
});

it('skips every docker step when msb already holds the image', async () => {
  const h = host();
  const runtime = microsandboxRuntime({}, h.deps);
  const context = await runtime.prepareRun!(run, {});
  // First learn the tag, then present it as loaded.
  h.calls.length = 0;
  const probe = microsandboxRuntime({}, { ...h.deps });
  await probe.wrap({
    command: 'true',
    env: {},
    workspacePath: ws,
    run,
    harness: 'claude',
    installCommand: 'i',
    ...context,
  });
  const tag = planOf().image as string;
  const loaded = host({ msbImages: `${tag.replace(':', '   ')}\n` });
  const again = microsandboxRuntime({}, loaded.deps);
  await again.wrap({
    command: 'true',
    env: {},
    workspacePath: ws,
    run,
    harness: 'claude',
    installCommand: 'i',
    ...context,
  });
  expect(loaded.calls.some((c) => c.file === 'docker')).toBe(false);
});

it('mounts parents before children, so a read-only ancestor never hides the worktree', async () => {
  const h = host({ msbImages: '0.0.1-abc-x' });
  // An operator home outside the granted ancestor, so the grant itself is not broad.
  h.deps.env = { ...h.deps.env, HOME: '/nonexistent-operator-home' };
  await launch(h, {}, { readPaths: [root] });
  const v = planOf().argv.flatMap((a: string, i: number, all: string[]) =>
    all[i - 1] === '-v' ? [a] : [],
  );
  expect(v.indexOf(`${root}:${root}:ro`)).toBeLessThan(
    v.indexOf(`${ws}:${ws}`),
  );
  expect(v.indexOf(`${ws}:${ws}`)).toBeLessThan(
    v.indexOf(`${clone.gitDir}:${ws}/.git`),
  );
});

it('rejects unsafe launches before writing a plan', async () => {
  const h = host({ msbImages: '0.0.1-abc-x' });
  const runtime = microsandboxRuntime({}, h.deps);
  const base = {
    command: 'true',
    env: {},
    workspacePath: ws,
    run,
    harness: 'claude',
    installCommand: 'i',
  };
  await expect(runtime.wrap(base)).rejects.toThrow(/home was not prepared/);
  const context = await runtime.prepareRun!(run, {});
  await expect(
    runtime.wrap({
      ...base,
      ...context,
      workspacePath: h.deps.env.HOME as string,
    }),
  ).rejects.toThrow(/broad/);
  mkdirSync(join(ws, 'inner.git'));
  await expect(
    runtime.wrap({ ...base, ...context, gitDir: join(ws, 'inner.git') }),
  ).rejects.toThrow(/outside the workspace/);
  await expect(
    runtime.wrap({ ...base, ...context, readPaths: ['/'] }),
  ).rejects.toThrow(/broad/);
  await expect(
    runtime.wrap({
      ...base,
      ...context,
      readPaths: [h.deps.env.HOME as string],
    }),
  ).rejects.toThrow(/broad/);
  await expect(
    runtime.wrap({
      ...base,
      ...context,
      gitDir: clone.gitDir,
      writePaths: [clone.gitDir],
    }),
  ).rejects.toThrow(/protected write path/);
  await expect(
    runtime.wrap({
      ...base,
      ...context,
      bindPaths: [
        { source: join(root, 'cli'), target: join(root, 'elsewhere') },
      ],
    }),
  ).rejects.toThrow(/outside the run home/);
  expect(existsSync(join(root, 'cache/test-run.launch.json'))).toBe(false);
});

it("cleanup removes its own VM and home and reaps only its own ended runs' VMs", async () => {
  const ls = { value: '' };
  const h = host({ msbImages: '0.0.1-abc-x' });
  const exec = h.deps.exec;
  h.deps.exec = async (file, args, opts) =>
    file === 'msb' && args.join(' ') === 'ls'
      ? { stdout: ls.value }
      : exec(file, args, opts);
  const { runtime, context } = await launch(h);
  const own = planOf().argv[2] as string;
  const prefix = own.slice(0, -'test-run'.length);
  ls.value = `NAME STATUS\n${own} running\n${prefix}stale stopped\n${prefix}live running\nbb-run-0badf00d-foreign running\nother-vm running\n`;
  mkdirSync(join(root, 'cache/stale'));
  mkdirSync(join(root, 'cache/live'));
  // A live launcher: this test process's own pid.
  writeFileSync(join(root, 'cache/live.launch.json.pid'), String(process.pid));
  await runtime.cleanup(run);
  const removed = h.calls
    .filter((c) => c.file === 'msb' && c.args[0] === 'rm')
    .map((c) => c.args.at(-1));
  expect(removed.sort()).toEqual([`${prefix}stale`, own]);
  expect(existsSync(context.homePath)).toBe(false);
  expect(existsSync(join(root, 'cache/test-run.launch.json'))).toBe(false);
  // Another run's files are left to that run's own cleanup.
  expect(existsSync(join(root, 'cache/stale'))).toBe(true);
  expect(existsSync(join(root, 'cache/live'))).toBe(true);
});

it('cleanup keeps the home and warns when msb fails', async () => {
  const h = host({ msbImages: '0.0.1-abc-x', ls: new Error('msb crashed') });
  const { runtime, context } = await launch(h);
  await runtime.cleanup(run);
  expect(existsSync(context.homePath)).toBe(true);
  expect(h.warnings.join('\n')).toMatch(/cleanup failed/);
});
