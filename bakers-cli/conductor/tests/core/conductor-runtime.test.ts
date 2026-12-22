import { execFileSync } from 'node:child_process';
import {
  existsSync,
  mkdirSync,
  mkdtempSync,
  readdirSync,
  readFileSync,
  rmSync,
  symlinkSync,
  writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import {
  FakeBbRemote,
  type FakeSeedRun,
  type FakeSeedTicket,
  fakeExecutor,
  fakeRemote,
  fakeWorkspace,
} from '@bakers-build/addon-fake';
import type {
  BbAgent,
  BbExecutor,
  BbRuntime,
  BbWorkspace,
  ConductorFileConfig,
  EnsuredWorkspace,
  EnvCommand,
  HookName,
  HookResult,
  RuntimeLaunch,
  RuntimeLeftover,
  RuntimePlugin,
  RuntimeRun,
  SpawnRunInput,
  WorktreeTeardown,
} from '@bakers-build/conductor/contract';
import { emptyAgentFootprint } from '@bakers-build/conductor/contract';
import {
  type ConductorLogger,
  createRunClone,
  type EnvFiles,
  envsDir,
  loadRunClone,
  runCloneGitDir,
  saveRunClone,
  secretsFilePath,
} from '@bakers-build/core';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { DEFAULT_AGENT_PROMPT } from '../../src/config.js';
import { loadTools } from '../../src/plugins/tools.js';
import { TestConductor } from '../test-conductor.js';

const BRANCH = 'bakers/bb-1-one';
let CHECKOUT: string;
let parent: string;
let worktree: string;
let cacheHome: string | undefined;
const git = (cwd: string, ...args: string[]) =>
  execFileSync('git', args, { cwd, encoding: 'utf8', stdio: 'pipe' }).trim();
const ident = ['-c', 'user.name=test', '-c', 'user.email=test@test'];
beforeEach(() => {
  CHECKOUT = mkdtempSync(join(tmpdir(), 'bakers-runtime-checkout-'));
  parent = join(CHECKOUT, 'parent');
  worktree = join(CHECKOUT, 'worktree');
  for (const dir of ['.bakers', '.ddev'])
    mkdirSync(join(parent, dir), { recursive: true });
  git(parent, 'init', '-q', '-b', 'main');
  writeFileSync(join(parent, '.bakers/keep'), '');
  writeFileSync(join(parent, '.ddev/keep'), '');
  git(parent, 'add', '.');
  git(parent, ...ident, 'commit', '-qm', 'base');
  git(parent, 'branch', BRANCH);
  // Run clones live in the conductor's cache: keep the operator's out of it.
  cacheHome = process.env.XDG_CACHE_HOME;
  process.env.XDG_CACHE_HOME = join(CHECKOUT, 'cache');
});
afterEach(() => {
  if (cacheHome === undefined) delete process.env.XDG_CACHE_HOME;
  else process.env.XDG_CACHE_HOME = cacheHome;
  rmSync(CHECKOUT, { recursive: true, force: true });
});

/** A run clone under an isolating runtime, a plain directory otherwise. */
class Workspace implements BbWorkspace {
  constructor(
    private readonly instructions: string | null = 'workflow',
    private readonly clones = true,
  ) {}
  async ensure(): Promise<EnsuredWorkspace> {
    const base = { path: worktree, instructions: this.instructions };
    if (!this.clones) {
      mkdirSync(join(worktree, '.bakers'), { recursive: true });
      return { ...base, created: false };
    }
    const clone = createRunClone({
      parent,
      workspace: worktree,
      branch: BRANCH,
    });
    return { ...base, created: false, clone };
  }
}

class Executor implements BbExecutor {
  readonly id = 'recording';
  readonly started: SpawnRunInput[] = [];
  outcome: WorktreeTeardown | Error = 'unverified';
  readonly hookEnv: Partial<Record<HookName, Record<string, string>>> = {};
  constructor(private readonly order: string[]) {}
  capabilities() {
    return { persistent: false };
  }
  async runHook(
    name: HookName,
    _cwd?: string,
    _ctx?: unknown,
    env?: Record<string, string>,
  ): Promise<HookResult> {
    if (env) this.hookEnv[name] = env;
    if (name === 'after_run') this.order.push('after_run');
    return { hook: name, ran: true, ok: true };
  }
  async startRun(input: SpawnRunInput) {
    this.order.push('startRun');
    this.started.push(input);
    return { sessionRef: input.ticket.branchName };
  }
  async stopRun(): Promise<void> {}
  async cleanupRun(): Promise<void> {
    this.order.push('cleanupRun');
  }
  async removeWorktree(): Promise<WorktreeTeardown> {
    if (this.outcome instanceof Error) throw this.outcome;
    return this.outcome;
  }
}

interface Recorded {
  wraps: RuntimeLaunch[];
  cleanups: RuntimeRun[];
}

function recordingRuntime(
  order: string[],
  rec: Recorded,
  over: Partial<BbRuntime> = {},
): RuntimePlugin {
  return {
    kind: 'runtime',
    id: 'recording',
    isolates: true,
    requiredModules: [],
    createRuntime: async () => ({
      id: 'recording',
      wrap: async (launch) => {
        order.push('wrap');
        rec.wraps.push(launch);
        return { command: 'WRAPPED', env: { ...launch.env, WRAPPED: '1' } };
      },
      cleanup: async (run) => {
        order.push('cleanup');
        rec.cleanups.push(run);
      },
      ...over,
    }),
  };
}

const agent = (
  seen: { tools?: string; prompt?: string },
  extension: Record<string, unknown> = {},
): BbAgent => ({
  id: 'claude',
  prepareRun: () => ({ env: {}, readPaths: [], writePaths: [] }),
  ...extension,
  launchCommand: (prompt, _run, _ws, tools) => {
    seen.prompt = prompt;
    if (tools) seen.tools = tools.url;
    return 'claude --go';
  },
  getRunLog: async () => '',
  parseFootprint: () => emptyAgentFootprint(),
});

function setup(
  runtimeOf?: RuntimePlugin | ((order: string[]) => RuntimePlugin),
  withTools = false,
  extension: Record<string, unknown> = {},
  instructions: string | null = 'workflow',
  clones = true,
  secrets: Record<string, string> = {},
  layers: EnvFiles = {},
) {
  const order: string[] = [];
  const runtime =
    typeof runtimeOf === 'function' ? runtimeOf(order) : runtimeOf;
  const remote = new FakeBbRemote({
    tickets: {
      't-1': {
        identifier: 'BB-1',
        title: 'One',
        state: 'working',
        branchName: BRANCH,
      },
    },
  });
  remote.queue.push({
    runUuid: 'r-uuid',
    runId: 7,
    ticketUuid: 't-1',
    stateAtStart: 'working',
    handler: 'code',
  });
  const executor = new Executor(order);
  const logs: Array<{ obj: Record<string, unknown>; msg?: string }> = [];
  const mk = (obj: object, msg?: string) =>
    logs.push({ obj: obj as Record<string, unknown>, msg });
  const log: ConductorLogger = { debug: mk, info: mk, warn: mk, error: mk };
  const config = {
    site: { base_url: 'http://web', jsonapi_prefix: '/jsonapi' },
    remote: fakeRemote(),
    executor: fakeExecutor(),
    workspace: fakeWorkspace(),
    label: 'test',
    conductor_id: 'bakers-test-conductor',
    project: 'bakers',
    states: ['working'],
    prompt: DEFAULT_AGENT_PROMPT,
    host_key: 'test-host',
    poll_interval_ms: 5000,
    lease_seconds: 300,
    config_path: `${CHECKOUT}/conductor.config.js`,
    marketplaces: [],
    ...(runtime ? { runtime } : {}),
  } as unknown as ConductorFileConfig;
  const seen: { tools?: string; prompt?: string } = {};
  const selectedAgent = agent(seen, extension);
  const conductor = new TestConductor(
    config,
    remote,
    executor,
    new Workspace(instructions, clones && (runtime?.isolates ?? false)),
    [
      {
        id: 'claude',
        alias: 'opus',
        permissions: 'sandbox',
        agent: selectedAgent,
      },
    ],
    log,
    CHECKOUT,
    undefined,
    undefined,
    undefined,
    { [secretsFilePath()]: secrets, ...layers },
  );
  const run = async (inspect?: () => Promise<void>, endpointFile?: string) => {
    if (withTools) {
      (config as { tools?: unknown }).tools = await loadTools([]);
      await conductor.startTools(endpointFile);
    }
    try {
      await conductor.start();
      await conductor.tick();
      await inspect?.();
    } finally {
      await conductor.stopTools();
    }
  };
  return {
    order,
    remote,
    executor,
    logs,
    seen,
    run,
    selectedAgent,
    config,
    conductor,
  };
}

describe('runtime slot — launch wrapping', () => {
  it('tells only a run in a clone how its commits travel and what is read-only', async () => {
    const runtime = recordingRuntime([], { wraps: [], cleanups: [] });
    const isolated = setup(runtime, false, {}, 'workflow');
    isolated.config.prompt = 'Project instructions.';
    isolated.config.locked = { recording: ['.ddev'] };
    await isolated.run();
    expect(isolated.seen.prompt).toContain('Project instructions.');
    expect(isolated.seen.prompt).toContain('fresh clone of the ticket branch');
    expect(isolated.seen.prompt).toContain('Commit before you end');
    expect(isolated.seen.prompt).toContain(
      'forge_push transfers and pushes your commits',
    );
    expect(isolated.seen.prompt).toContain('Read-only here: .bakers, .ddev.');
    expect(isolated.seen.prompt).toContain(
      'forge_update_branch merges the target into your branch; follow its sync',
    );
    expect(isolated.seen.prompt).toContain(
      'conflict, resolve it in the run; if Git cannot write a read-only path, stop and report it',
    );
    expect(isolated.seen.prompt).not.toContain('a maintainer merges');
    expect(isolated.seen.prompt).not.toContain('runtime_transfer_commit');

    const { hostRuntime } = await import('../../src/plugins/runtime.js');
    const host = setup(hostRuntime, false, {}, 'workflow');
    host.config.prompt = 'Project instructions.';
    await host.run();
    expect(host.seen.prompt).toBe(
      'Project instructions.\n\nNot isolated: install nothing and touch no file outside the worktree.',
    );

    // No WORKFLOW.md and the default prompt: no agent starts with an empty prompt.
    const missing = setup(runtime, false, {}, null);
    await missing.run();
    expect(missing.executor.started).toHaveLength(0);
  });

  it("appends the run's runtime text after the instructions, and none when the runtime has none", async () => {
    const own = setup(
      {
        ...recordingRuntime([], { wraps: [], cleanups: [] }),
        prompt: 'Sandbox: install freely.',
      },
      false,
      {},
      'workflow',
    );
    own.config.prompt = 'Project instructions.';
    await own.run();
    expect(own.seen.prompt).toMatch(
      /^Project instructions\.\n\nSandbox: install freely\.\n\nRuntime context: /,
    );

    const { hostRuntime } = await import('../../src/plugins/runtime.js');
    const silenced = setup(
      { ...hostRuntime, prompt: '' },
      false,
      {},
      'workflow',
    );
    silenced.config.prompt = 'Project instructions.';
    await silenced.run();
    expect(silenced.seen.prompt).toBe('Project instructions.');
  });

  it("tells the next run in a clone about the previous run's stashed changes, and only then", async () => {
    const runtime = recordingRuntime([], { wraps: [], cleanups: [] });
    const first = setup(runtime, false, {}, 'workflow');
    first.config.prompt = 'Project instructions.';
    await first.run();
    expect(first.seen.prompt).toContain(
      'untracked files stay, other uncommitted changes come back as a stash',
    );
    expect(first.seen.prompt).not.toContain('stash@{0}');
    writeFileSync(join(worktree, '.ddev/keep'), 'edited');

    const next = setup(runtime, false, {}, 'workflow');
    next.config.prompt = 'Project instructions.';
    await next.run();

    expect(next.seen.prompt).toContain(
      "stash@{0} holds the previous run's uncommitted changes (1 file): review with git stash show -p, then apply or drop it.",
    );
    expect(next.logs).toContainEqual(
      expect.objectContaining({
        msg: 'run clone: uncommitted work of the previous run kept',
      }),
    );
  });

  it('wraps the launch before startRun', async () => {
    const rec: Recorded = { wraps: [], cleanups: [] };
    const s = setup(recordingRuntime([], rec), true);
    await s.run();
    expect(rec.wraps).toHaveLength(1);
    const launch = rec.wraps[0] as RuntimeLaunch;
    expect(launch.command).toBe('claude --go');
    expect(launch.workspacePath).toBe(worktree);
    expect(launch.gitDir).toBe(runCloneGitDir(worktree));
    expect(launch).not.toHaveProperty('sharedObjects');
    expect(readdirSync(join(worktree, '.git')).sort()).toEqual([
      'HEAD',
      'config',
      'objects',
      'refs',
    ]);
    expect(launch.run).toEqual({
      uuid: 'r-uuid',
      id: 7,
      ticket: { uuid: 't-1', identifier: 'BB-1', worktreePath: worktree },
    });
    expect(launch.harness).toBe('claude');
    expect(launch.env.BAKERS_CONDUCTOR_TOKEN).toMatch(/.+/);
    const started = s.executor.started[0] as SpawnRunInput;
    expect(started.command).toBe('WRAPPED');
    expect(started.env.WRAPPED).toBe('1');
    const line = s.logs.find((l) => l.msg === 'dispatched run');
    expect(line?.obj.runtime).toBe('recording');
    expect(JSON.stringify(line?.obj)).not.toContain(
      launch.env.BAKERS_CONDUCTOR_TOKEN as string,
    );
  });

  it('prepares a neutral private home before building the launch', async () => {
    const rec: Recorded = { wraps: [], cleanups: [] };
    const s = setup(
      recordingRuntime([], rec, {
        prepareRun: async () => ({
          homePath: '/private/run',
          env: { MODEL_KEY: 'placeholder' },
        }),
      }),
      true,
      {
        installCommand: 'install-generic',
        prepareRun: (context: { homePath: string; workspacePath: string }) => {
          expect(context).toMatchObject({
            homePath: '/private/run',
            workspacePath: worktree,
          });
          return {
            env: { AGENT_HOME: context.homePath },
            readPaths: ['/shared/plugins'],
            writePaths: ['/shared/transcripts'],
            bindPaths: [
              { source: '/host/login', target: '/private/run/login' },
            ],
          };
        },
      },
    );
    await s.run();
    expect(rec.wraps[0]).toMatchObject({
      homePath: '/private/run',
      readPaths: ['/shared/plugins', join(worktree, '.bakers')],
      writePaths: ['/shared/transcripts'],
      bindPaths: [{ source: '/host/login', target: '/private/run/login' }],
      env: {
        AGENT_HOME: '/private/run',
        MODEL_KEY: 'placeholder',
        BAKERS_CONDUCTOR_TOKEN: expect.any(String),
      },
      installCommand: 'install-generic',
    });
    expect(rec.wraps[0]).not.toHaveProperty('agent');
  });

  it("hands the agent's proxy services and launch requirements to the runtime", async () => {
    const rec: Recorded = { wraps: [], cleanups: [] };
    const declared = {
      proxyServices: { MODEL_KEY: 'model-svc' },
      launchRequires: ['node'],
    };
    let prepared: unknown;
    const s = setup(
      recordingRuntime([], rec, {
        prepareRun: async (_run, agent) => {
          prepared = agent;
          return { homePath: '/private/run' };
        },
      }),
      true,
      {
        ...declared,
        prepareRun: () => ({ env: {}, readPaths: [], writePaths: [] }),
      },
    );
    await s.run();
    expect(prepared).toMatchObject(declared);
    expect(rec.wraps[0]).toMatchObject(declared);
  });

  it("mounts a host runtime's run .bakers and its own locked paths, and records no protection", async () => {
    const rec: Recorded = { wraps: [], cleanups: [] };
    const s = setup(recordingRuntime([], rec));
    s.config.locked = { recording: ['.ddev'] };
    await s.run();
    const record = loadRunClone(worktree);
    expect(record).not.toHaveProperty('protectedPaths');
    expect(record).not.toHaveProperty('unprotected');
    expect(rec.wraps[0]?.readPaths).toEqual([
      join(worktree, '.bakers'),
      join(worktree, '.ddev'),
    ]);
    expect(s.seen.prompt).toContain('Read-only here: .bakers, .ddev.');
  });

  it("mounts only its own runtime's locked paths in a run whose runtime runs commands in its environment", async () => {
    const rec: Recorded = { wraps: [], cleanups: [] };
    const s = setup({ ...recordingRuntime([], rec), environment: 'run' });
    // `docker` is another runtime of the project; its (missing) path would fail the dispatch.
    s.config.locked = { recording: ['.ddev'], docker: ['host-script'] };
    await s.run();
    expect(rec.wraps[0]?.readPaths).toEqual([join(worktree, '.ddev')]);
    expect(s.seen.prompt).toContain('Read-only here: .ddev.');
  });

  it('locks nothing in such a run without a locked list', async () => {
    const rec: Recorded = { wraps: [], cleanups: [] };
    const s = setup({ ...recordingRuntime([], rec), environment: 'run' });
    await s.run();
    expect(rec.wraps[0]?.readPaths ?? []).toEqual([]);
    expect(s.seen.prompt).toContain('fresh clone of the ticket branch');
    expect(s.seen.prompt).not.toContain('Read-only here');
  });

  it.each([
    'missing',
    'escaping',
  ])('fails dispatch for a %s protected path', async (kind) => {
    const rec: Recorded = { wraps: [], cleanups: [] };
    if (kind === 'escaping') {
      symlinkSync(CHECKOUT, join(parent, 'host-script'));
      git(parent, 'add', 'host-script');
      git(parent, ...ident, 'commit', '-qm', 'link');
      git(parent, 'branch', '-f', BRANCH);
    }
    const s = setup(recordingRuntime([], rec));
    s.config.locked = { recording: ['host-script'] };
    await s.run();
    expect(rec.wraps).toHaveLength(0);
    expect(s.executor.started).toHaveLength(0);
    expect(s.logs.some((line) => line.msg === 'dispatch failed')).toBe(true);
  });

  it('fails dispatch when the mandatory .bakers directory is missing', async () => {
    git(parent, 'rm', '-rq', '.bakers');
    git(parent, ...ident, 'commit', '-qm', 'no bakers');
    git(parent, 'branch', '-f', BRANCH);
    const rec: Recorded = { wraps: [], cleanups: [] };
    const s = setup(recordingRuntime([], rec));
    await s.run();
    expect(rec.wraps).toHaveLength(0);
    expect(s.executor.started).toHaveLength(0);
  });

  it('fails dispatch when an isolating runtime gets a workspace without a run clone', async () => {
    const rec: Recorded = { wraps: [], cleanups: [] };
    const s = setup(recordingRuntime([], rec), false, {}, 'workflow', false);
    await s.run();
    expect(rec.wraps).toHaveLength(0);
    expect(s.executor.started).toHaveLength(0);
    expect(
      s.logs.some((line) =>
        JSON.stringify(line.obj).includes('provides no run clone'),
      ),
    ).toBe(true);
  });

  it('fails an isolated dispatch of an agent without prepareRun, naming both', async () => {
    const rec: Recorded = { wraps: [], cleanups: [] };
    let prepared = false;
    const s = setup(
      recordingRuntime([], rec, {
        prepareRun: async () => {
          prepared = true;
          return { homePath: '/private/run' };
        },
      }),
      false,
      { prepareRun: undefined },
    );
    await s.run();
    expect(prepared).toBe(false);
    expect(rec.wraps).toHaveLength(0);
    expect(s.executor.started).toHaveLength(0);
    expect(
      s.logs.some((line) =>
        JSON.stringify(line.obj).includes(
          'agent opus: the runtime isolates runs, but the agent has no prepareRun',
        ),
      ),
    ).toBe(true);
    expect(s.remote.calls.markFailed).toHaveLength(1);
    await s.conductor.tick();
    expect(s.remote.claims.at(-1)?.excludeTickets).toEqual(['t-1']);
  });

  it('holds a ticket whose agent cannot start in the runtime, instead of claiming it again', async () => {
    const rec: Recorded = { wraps: [], cleanups: [] };
    let prepared = false;
    const s = setup(
      {
        ...recordingRuntime([], rec, {
          prepareRun: async () => {
            prepared = true;
            return { homePath: '/private/run' };
          },
        }),
        agentFailure: (a) =>
          a.installCommand ? undefined : `agent ${a.id} has no installCommand`,
      },
      false,
    );
    await s.run(async () => {
      expect(prepared).toBe(false);
      expect(s.executor.started).toHaveLength(0);
      // Refused before any provisioning: no worktree work, no plugin install.
      expect(s.logs.some((line) => line.msg === 'plugins')).toBe(false);
      expect(s.remote.calls.markFailed).toEqual([
        {
          runUuid: 'r-uuid',
          errorLog: expect.stringContaining(
            'agent opus: agent claude has no installCommand',
          ),
        },
      ]);
      s.remote.queue.push({
        runUuid: 'r-2',
        runId: 8,
        ticketUuid: 't-1',
        stateAtStart: 'working',
        handler: 'code',
      });
      await s.conductor.tick();
      expect(s.remote.claims.at(-1)?.excludeTickets).toEqual(['t-1']);
      expect(s.executor.started).toHaveLength(0);
    });
  });

  it('dispatches an agent the runtime can start', async () => {
    const rec: Recorded = { wraps: [], cleanups: [] };
    const s = setup(
      {
        ...recordingRuntime([], rec),
        agentFailure: (a) => (a.installCommand ? undefined : 'no install'),
      },
      false,
      { installCommand: 'npm i -g claude' },
    );
    await s.run();
    expect(s.executor.started).toHaveLength(1);
  });

  it('launches an agent without prepareRun on a non-isolating runtime', async () => {
    const rec: Recorded = { wraps: [], cleanups: [] };
    const runtime: RuntimePlugin = {
      ...recordingRuntime([], rec),
      isolates: false,
    };
    const s = setup(runtime, false, { prepareRun: undefined });
    await s.run();
    expect(rec.wraps).toHaveLength(1);
    expect(s.executor.started).toHaveLength(1);
  });

  it('tells hooks and the run the worktree path and that the runtime isolates', async () => {
    const rec: Recorded = { wraps: [], cleanups: [] };
    const s = setup(recordingRuntime([], rec));
    await s.run();
    expect(s.executor.hookEnv.before_run).toMatchObject({
      BAKERS_WORKTREE_PATH: worktree,
      BAKERS_RUNTIME_ISOLATES: '1',
    });
    expect(rec.wraps[0]?.env).toMatchObject({
      BAKERS_WORKTREE_PATH: worktree,
      BAKERS_RUNTIME_ISOLATES: '1',
    });
    const { hostRuntime } = await import('../../src/plugins/runtime.js');
    const host = setup(hostRuntime);
    await host.run();
    expect(
      (host.executor.started[0] as SpawnRunInput).env.BAKERS_RUNTIME_ISOLATES,
    ).toBe('0');
  });

  it("tells hooks and the run the runtime's boundary and where the environment runs", async () => {
    const rec: Recorded = { wraps: [], cleanups: [] };
    const s = setup({
      ...recordingRuntime([], rec),
      boundary: 'microvm',
      environment: 'run',
    });
    await s.run();
    const sbxLike = {
      BAKERS_RUNTIME_BOUNDARY: 'microvm',
      BAKERS_RUNTIME_ENVIRONMENT: 'run',
    };
    expect(s.executor.hookEnv.before_run).toMatchObject(sbxLike);
    expect(rec.wraps[0]?.env).toMatchObject(sbxLike);
    const { hostRuntime } = await import('../../src/plugins/runtime.js');
    const host = setup(hostRuntime);
    await host.run();
    expect((host.executor.started[0] as SpawnRunInput).env).toMatchObject({
      BAKERS_RUNTIME_BOUNDARY: 'none',
      BAKERS_RUNTIME_ENVIRONMENT: 'host',
    });
  });

  it('keeps protected filesystem mounts out of a host launch', async () => {
    const rec: Recorded = { wraps: [], cleanups: [] };
    const runtime: RuntimePlugin = {
      ...recordingRuntime([], rec),
      isolates: false,
    };
    await setup(runtime).run();
    expect(rec.wraps).toHaveLength(1);
    expect(rec.wraps[0]).not.toHaveProperty('readPaths');
  });

  it('cleans the allocated home when agent preparation fails', async () => {
    const rec: Recorded = { wraps: [], cleanups: [] };
    const s = setup(
      recordingRuntime([], rec, {
        prepareRun: async () => ({ homePath: '/private/run' }),
      }),
      false,
      {
        prepareRun: async () => {
          throw new Error('invalid settings');
        },
      },
    );
    await s.run();
    expect(s.executor.started).toHaveLength(0);
    expect(rec.wraps).toHaveLength(0);
    // One cleanup before dispatch, another after preparation fails.
    expect(rec.cleanups).toHaveLength(2);
  });

  it('uses toolsUrl for the agent and BAKERS_CONDUCTOR_URL', async () => {
    const rec: Recorded = { wraps: [], cleanups: [] };
    const s = setup(
      recordingRuntime([], rec, {
        toolsUrl: (url) => url.replace('127.0.0.1', 'proxy.invalid'),
      }),
      true,
    );
    await s.run();
    expect(s.seen.tools).toMatch(/^http:\/\/proxy\.invalid:\d+$/);
    expect(rec.wraps[0]?.env.BAKERS_CONDUCTOR_URL).toBe(s.seen.tools);
  });

  it('cleans up after cleanupRun at dispatch', async () => {
    const rec: Recorded = { wraps: [], cleanups: [] };
    const s = setup((order) => recordingRuntime(order, rec));
    await s.run();
    expect(s.order).toEqual(['cleanupRun', 'cleanup', 'wrap', 'startRun']);
    expect(rec.cleanups).toEqual([{ uuid: 'r-uuid', id: 7 }]);
  });

  it("registers the runtime's envCommand for the run's worktree", async () => {
    const s = setup(
      recordingRuntime(
        [],
        { wraps: [], cleanups: [] },
        {
          envCommand: (worktreePath, command, names) =>
            `inside ${worktreePath} ${command} ${names.join(',')}`,
        },
      ),
    );
    const commands = new Map<string, EnvCommand | null>();
    s.config.runtime_env_command = commands;
    await s.run();
    expect(commands.get(worktree)?.(worktree, 'up', ['A'])).toBe(
      `inside ${worktree} up A`,
    );
  });

  /** Records the shell hooks of a dispatch into the order; `fail` names hooks that report ok: false. */
  const recordHooks = (s: ReturnType<typeof setup>, fail: HookName[] = []) => {
    s.executor.runHook = async (name: HookName) => {
      if (name !== 'after_run') s.order.push(name);
      return { hook: name, ran: true, ok: !fail.includes(name) };
    };
  };
  const envCommand = (_: string, command: string) => command;

  it('runs after_create and before_run shell hooks after wrap under an envCommand runtime, so the sandbox exists', async () => {
    const s = setup((order) =>
      recordingRuntime(order, { wraps: [], cleanups: [] }, { envCommand }),
    );
    recordHooks(s);
    await s.run();
    expect(s.order).toEqual([
      'cleanupRun',
      'cleanup',
      'wrap',
      'after_create',
      'before_run',
      'startRun',
    ]);
  });

  it('keeps the shell hooks before wrap under a runtime without envCommand', async () => {
    const s = setup((order) =>
      recordingRuntime(order, { wraps: [], cleanups: [] }),
    );
    recordHooks(s);
    await s.run();
    expect(s.order).toEqual([
      'after_create',
      'before_run',
      'cleanupRun',
      'cleanup',
      'wrap',
      'startRun',
    ]);
  });

  it('records after_create as failed when its deferred shell part fails, so the next dispatch runs it again', async () => {
    const s = setup((order) =>
      recordingRuntime(order, { wraps: [], cleanups: [] }, { envCommand }),
    );
    recordHooks(s, ['after_create']);
    await s.run();
    const state = join(CHECKOUT, 'conductor.bootstrapped.json');
    expect(
      existsSync(state) && JSON.parse(readFileSync(state, 'utf8'))[worktree],
    ).toBeFalsy();
  });

  it("replaces an earlier runtime's envCommand before the first hook of a dispatch", async () => {
    const s = setup((order) =>
      recordingRuntime(order, { wraps: [], cleanups: [] }),
    );
    const commands = new Map<string, EnvCommand | null>([
      [worktree, (_, command) => `stale ${command}`],
    ]);
    s.config.runtime_env_command = commands;
    const seen: Array<EnvCommand | null | undefined> = [];
    s.executor.runHook = async (name: HookName) => {
      if (name === 'after_create') seen.push(commands.get(worktree));
      return { hook: name, ran: true, ok: true };
    };
    await s.run();
    expect(seen).toEqual([null]);
  });

  describe('a worktree the runner has not dispatched since a restart', () => {
    it('finds the catalog runtime whose envCommand knows the worktree, and keeps it', async () => {
      const s = setup(
        recordingRuntime(
          [],
          { wraps: [], cleanups: [] },
          {
            envCommand: async (wt, command) => {
              if (wt !== worktree) throw new Error(`no sandbox for ${wt}`);
              return `inside ${command}`;
            },
          },
        ),
      );
      const commands = new Map<string, EnvCommand | null>();
      s.config.runtime_env_command = commands;
      const found = await s.conductor.findEnvCommand(worktree);
      expect(await found?.(worktree, 'up', [])).toBe('inside up');
      expect(commands.get(worktree)).toBe(found);
      expect(await s.conductor.findEnvCommand('/elsewhere')).toBeUndefined();
    });

    const dispatchedBy = (runtime: string) =>
      saveRunClone({
        ...createRunClone({ parent, workspace: worktree, branch: BRANCH }),
        runtime,
      });

    it('records the dispatching runtime in the run clone', async () => {
      const s = setup(recordingRuntime([], { wraps: [], cleanups: [] }));
      await s.run();
      expect(loadRunClone(worktree)?.runtime).toBe('recording');
    });

    it("runs on the host when the worktree's own runtime has no envCommand, though another catalog runtime has one", async () => {
      const s = setup(
        recordingRuntime(
          [],
          { wraps: [], cleanups: [] },
          {
            envCommand: () => {
              throw new Error('no sandbox');
            },
          },
        ),
      );
      dispatchedBy('system');
      expect(await s.conductor.findEnvCommand(worktree)).toBeNull();
    });

    it("refuses when the worktree's own runtime is gone from the catalog or has no environment for it", async () => {
      const s = setup(
        recordingRuntime(
          [],
          { wraps: [], cleanups: [] },
          {
            envCommand: () => {
              throw new Error('no sandbox');
            },
          },
        ),
      );
      dispatchedBy('removed');
      expect(await s.conductor.findEnvCommand(worktree)).toBeUndefined();
      dispatchedBy('recording');
      expect(await s.conductor.findEnvCommand(worktree)).toBeUndefined();
    });

    it('runs on the host when no catalog runtime has an envCommand, even an isolating one', async () => {
      const s = setup(recordingRuntime([], { wraps: [], cleanups: [] }));
      expect(await s.conductor.findEnvCommand(worktree)).toBeNull();
    });
  });

  it('registers null for a runtime without envCommand, so its commands run on the host', async () => {
    const s = setup(recordingRuntime([], { wraps: [], cleanups: [] }));
    const commands = new Map<string, EnvCommand | null>();
    s.config.runtime_env_command = commands;
    await s.run();
    expect(commands.has(worktree)).toBe(true);
    expect(commands.get(worktree)).toBeNull();
  });

  it('fails the dispatch when wrap throws', async () => {
    const order: string[] = [];
    const s = setup(
      recordingRuntime(
        order,
        { wraps: [], cleanups: [] },
        {
          wrap: async () => {
            throw new Error('no docker');
          },
        },
      ),
    );
    await s.run();
    expect(s.executor.started).toHaveLength(0);
    expect(s.order).toContain('after_run');
  });

  it('names the herdr agent to the executor only for an isolating runtime', async () => {
    const rec: Recorded = { wraps: [], cleanups: [] };
    const isolated = setup(recordingRuntime([], rec), false, {
      herdrAgent: 'claude',
    });
    await isolated.run();
    expect(isolated.executor.started[0]?.agent).toBe('claude');
    const { hostRuntime } = await import('../../src/plugins/runtime.js');
    const host = setup(hostRuntime, false, { herdrAgent: 'claude' });
    await host.run();
    expect(host.executor.started[0]).not.toHaveProperty('agent');
  });

  it('host runtime passes the launch through unchanged', async () => {
    const plain = setup(undefined, true);
    await plain.run();
    const { hostRuntime } = await import('../../src/plugins/runtime.js');
    const host = setup(hostRuntime, true);
    await host.run();
    const strip = (i: SpawnRunInput) => ({
      ...i,
      env: {
        ...i.env,
        BAKERS_CONDUCTOR_TOKEN: '<t>',
        BAKERS_CONDUCTOR_URL: '<u>',
      },
    });
    expect(strip(host.executor.started[0] as SpawnRunInput)).toEqual(
      strip(plain.executor.started[0] as SpawnRunInput),
    );
    expect(host.logs.find((l) => l.msg === 'dispatched run')?.obj.runtime).toBe(
      'host',
    );
  });
});

describe('secrets file hand-out', () => {
  const file = { DECLARED_KEY: 'file-declared', OTHER_KEY: 'file-other' };
  let shell: string | undefined;
  beforeEach(() => {
    shell = process.env.DECLARED_KEY;
    delete process.env.DECLARED_KEY;
  });
  afterEach(() => {
    if (shell === undefined) delete process.env.DECLARED_KEY;
    else process.env.DECLARED_KEY = shell;
  });

  it('hands an isolated run only the declared secrets, through runtime and agent', async () => {
    const rec: Recorded = { wraps: [], cleanups: [] };
    const seen: { runtime?: unknown; context?: unknown } = {};
    const s = setup(
      recordingRuntime([], rec, {
        prepareRun: async (_run, info) => {
          seen.runtime = info.secrets;
          return { homePath: '/private/run' };
        },
      }),
      false,
      {
        secretEnv: ['DECLARED_KEY'],
        prepareRun: (context: { secrets?: unknown }) => {
          seen.context = context.secrets;
          return { env: {}, readPaths: [], writePaths: [] };
        },
      },
      'workflow',
      true,
      file,
    );
    await s.run();
    const declared = { DECLARED_KEY: 'file-declared' };
    expect(seen.runtime).toEqual(declared);
    expect(seen.context).toEqual(declared);
    expect(rec.wraps[0]?.secrets).toEqual(declared);
    expect(JSON.stringify(rec.wraps[0])).not.toContain('file-other');
    expect(JSON.stringify(s.executor.started)).not.toContain('file-other');
    expect(JSON.stringify(s.logs)).not.toContain('file-declared');
  });

  it('lets a variable exported in the shell win over the file', async () => {
    process.env.DECLARED_KEY = 'shell-declared';
    const rec: Recorded = { wraps: [], cleanups: [] };
    const s = setup(
      recordingRuntime([], rec),
      false,
      { secretEnv: ['DECLARED_KEY'] },
      'workflow',
      true,
      file,
    );
    await s.run();
    expect(rec.wraps[0]?.secrets).toEqual({ DECLARED_KEY: 'shell-declared' });
  });

  it('adds a file-only declared secret to a host run env, never an undeclared one', async () => {
    const rec: Recorded = { wraps: [], cleanups: [] };
    const runtime: RuntimePlugin = {
      ...recordingRuntime([], rec),
      isolates: false,
    };
    const s = setup(
      runtime,
      false,
      { secretEnv: ['DECLARED_KEY'], prepareRun: undefined },
      'workflow',
      true,
      file,
    );
    await s.run();
    const env = s.executor.started[0]?.env ?? {};
    expect(env.DECLARED_KEY).toBe('file-declared');
    expect(env).not.toHaveProperty('OTHER_KEY');
  });
});

describe('layered env files hand-out', () => {
  const machine = { DECLARED_KEY: 'machine-declared', MACHINE_ONLY: 'm-only' };
  const level = (dir: string, key: string) =>
    join(envsDir(), dir, `.bakers-${key}.env`);
  const names = ['DECLARED_KEY', 'PROJECT_ONLY', 'MACHINE_ONLY'];
  const saved: Record<string, string | undefined> = {};
  beforeEach(() => {
    for (const name of names) {
      saved[name] = process.env[name];
      delete process.env[name];
    }
  });
  afterEach(() => {
    for (const name of names)
      if (saved[name] === undefined) delete process.env[name];
      else process.env[name] = saved[name];
  });

  const isolated = (layers: EnvFiles, rec: Recorded) =>
    setup(
      recordingRuntime([], rec, {
        prepareRun: async () => ({ homePath: '/private/run' }),
      }),
      false,
      { secretEnv: ['DECLARED_KEY'] },
      'workflow',
      true,
      machine,
      layers,
    );

  it('picks a declared name from the most specific matching file into secrets', async () => {
    const rec: Recorded = { wraps: [], cleanups: [] };
    const s = isolated(
      {
        [level('project', 'bakers')]: { DECLARED_KEY: 'project' },
        [level('runtime', 'recording')]: { DECLARED_KEY: 'runtime' },
        [level('agent', 'claude')]: { DECLARED_KEY: 'harness' },
        [level('agent', 'opus')]: { DECLARED_KEY: 'alias' },
      },
      rec,
    );
    await s.run();
    expect(rec.wraps[0]?.secrets).toEqual({ DECLARED_KEY: 'alias' });
    expect(s.executor.started[0]?.env).not.toHaveProperty('DECLARED_KEY');
  });

  it('hands an undeclared name from a layered file to the run env, never a machine-only one', async () => {
    const rec: Recorded = { wraps: [], cleanups: [] };
    const s = isolated(
      { [level('project', 'bakers')]: { PROJECT_ONLY: 'p-only' } },
      rec,
    );
    await s.run();
    const env = s.executor.started[0]?.env ?? {};
    expect(env.PROJECT_ONLY).toBe('p-only');
    expect(env).not.toHaveProperty('MACHINE_ONLY');
    expect(JSON.stringify(s.logs)).not.toContain('p-only');
  });

  it('ignores files of another project, runtime, harness or alias', async () => {
    const rec: Recorded = { wraps: [], cleanups: [] };
    const s = isolated(
      {
        [level('project', 'other')]: { DECLARED_KEY: 'x', PROJECT_ONLY: 'x' },
        [level('runtime', 'system')]: { PROJECT_ONLY: 'x' },
        [level('agent', 'codex')]: { PROJECT_ONLY: 'x' },
        [level('agent', 'sonnet')]: { PROJECT_ONLY: 'x' },
      },
      rec,
    );
    await s.run();
    expect(rec.wraps[0]?.secrets).toEqual({ DECLARED_KEY: 'machine-declared' });
    expect(s.executor.started[0]?.env).not.toHaveProperty('PROJECT_ONLY');
  });

  it('lets a non-empty shell value win over every file, declared or not', async () => {
    process.env.DECLARED_KEY = 'shell-declared';
    process.env.PROJECT_ONLY = 'shell-project';
    const rec: Recorded = { wraps: [], cleanups: [] };
    const s = isolated(
      {
        [level('agent', 'opus')]: {
          DECLARED_KEY: 'alias',
          PROJECT_ONLY: 'alias',
        },
      },
      rec,
    );
    await s.run();
    expect(rec.wraps[0]?.secrets).toEqual({ DECLARED_KEY: 'shell-declared' });
    expect(s.executor.started[0]?.env?.PROJECT_ONLY).toBe('shell-project');
  });

  it('skips the runtime env file for a runtime that opts out, declared names too', async () => {
    const rec: Recorded = { wraps: [], cleanups: [] };
    const s = setup(
      {
        ...recordingRuntime([], rec, {
          prepareRun: async () => ({ homePath: '/private/run' }),
        }),
        runtimeEnvFile: false,
      },
      false,
      { secretEnv: ['DECLARED_KEY'] },
      'workflow',
      true,
      machine,
      {
        [level('runtime', 'recording')]: {
          DECLARED_KEY: 'runtime-declared',
          PROJECT_ONLY: 'runtime-only',
        },
        [level('project', 'bakers')]: { PROJECT_ONLY: 'p-only' },
      },
    );
    await s.run();
    expect(rec.wraps[0]?.secrets).toEqual({ DECLARED_KEY: 'machine-declared' });
    expect(s.executor.started[0]?.env?.PROJECT_ONLY).toBe('p-only');
    expect(JSON.stringify(rec.wraps[0])).not.toMatch(/runtime-(declared|only)/);
  });

  it('still takes the agent model credential from an opted-out runtime file', async () => {
    const rec: Recorded = { wraps: [], cleanups: [] };
    const file = level('runtime', 'recording');
    const s = setup(
      {
        ...recordingRuntime([], rec, {
          prepareRun: async () => ({ homePath: '/private/run' }),
        }),
        runtimeEnvFile: false,
      },
      false,
      {
        secretEnv: ['MODEL_TOKEN', 'DECLARED_KEY'],
        modelApi: { auth: { MODEL_TOKEN: { set: {} } } },
      },
      'workflow',
      true,
      machine,
      {
        [file]: {
          MODEL_TOKEN: 'runtime-model',
          DECLARED_KEY: 'runtime-declared',
        },
      },
    );
    await s.run();
    expect(rec.wraps[0]?.secrets).toEqual({
      MODEL_TOKEN: 'runtime-model',
      DECLARED_KEY: 'machine-declared',
    });
    expect(
      s.logs.filter((l) => l.msg?.startsWith(file)).map((l) => l.msg),
    ).toEqual([
      `${file}: ignored DECLARED_KEY under runtime recording; configure them as secrets of the runtime addon`,
    ]);
  });

  it('warns at start naming the ignored names of an opted-out runtime file, never a value', async () => {
    const rec: Recorded = { wraps: [], cleanups: [] };
    const file = level('runtime', 'recording');
    const s = setup(
      { ...recordingRuntime([], rec), runtimeEnvFile: false },
      false,
      {},
      'workflow',
      true,
      {},
      { [file]: { B_KEY: 'b-value', A_KEY: 'a-value' } },
    );
    await s.run();
    const warned = s.logs.filter((l) => l.msg?.startsWith(file));
    expect(warned.map((l) => l.msg)).toEqual([
      `${file}: ignored A_KEY, B_KEY under runtime recording; configure them as secrets of the runtime addon`,
    ]);
    expect(JSON.stringify(s.logs)).not.toContain('-value');
  });

  it('leaves a host run the shell value of an undeclared layered name', async () => {
    process.env.PROJECT_ONLY = 'shell-project';
    const rec: Recorded = { wraps: [], cleanups: [] };
    const s = setup(
      { ...recordingRuntime([], rec), isolates: false },
      false,
      { secretEnv: ['DECLARED_KEY'], prepareRun: undefined },
      'workflow',
      true,
      {},
      { [level('project', 'bakers')]: { PROJECT_ONLY: 'p' } },
    );
    await s.run();
    expect(s.executor.started[0]?.env).not.toHaveProperty('PROJECT_ONLY');
  });
});

describe('runtime slot — finalise cleanup', () => {
  function finalising(runtime: RuntimePlugin, order: string[]) {
    const remote = new FakeBbRemote({
      tickets: {
        't-1': {
          identifier: 'BB-1',
          title: 'One',
          state: 'done',
          branchName: BRANCH,
        },
      },
      runs: [
        {
          runUuid: 'r-uuid',
          id: 7,
          ticketUuid: 't-1',
          stateAtStart: 'review',
          state: 'done',
          worktreePath: worktree,
          runLogStorageAllowed: true,
        },
      ],
    });
    const logs: string[] = [];
    const mk = (_obj: object, msg?: string) => logs.push(msg ?? '');
    const log: ConductorLogger = { debug: mk, info: mk, warn: mk, error: mk };
    const conductor = new TestConductor(
      {
        site: { base_url: 'http://web', jsonapi_prefix: '/jsonapi' },
        conductor_id: 'bakers-test-conductor',
        project: 'bakers',
        states: ['working'],
        prompt: DEFAULT_AGENT_PROMPT,
        host_key: 'test-host',
        config_path: `${CHECKOUT}/conductor.config.js`,
        marketplaces: [],
        executor: fakeExecutor(),
        runtime,
      } as unknown as ConductorFileConfig,
      remote,
      new Executor(order),
      new Workspace(),
      [
        {
          id: 'claude',
          alias: 'opus',
          permissions: 'sandbox',
          agent: agent({}),
        },
      ],
      log,
      CHECKOUT,
    );
    return { remote, logs, conductor };
  }

  it('cleans up after cleanupRun at finalise', async () => {
    const order: string[] = [];
    const rec: Recorded = { wraps: [], cleanups: [] };
    const f = finalising(recordingRuntime(order, rec), order);
    await f.conductor.start();
    await f.conductor.tick();
    const tail = order.filter((o) => o === 'cleanupRun' || o === 'cleanup');
    expect(tail).toEqual(['cleanupRun', 'cleanup']);
    expect(rec.cleanups).toEqual([{ uuid: 'r-uuid', id: 7 }]);
  });

  const commitInClone = (path = 'work.txt') => {
    const clone = createRunClone({
      parent,
      workspace: worktree,
      branch: BRANCH,
    });
    const run = (...args: string[]) =>
      git(
        worktree,
        `--git-dir=${clone.gitDir}`,
        `--work-tree=${worktree}`,
        ...args,
      );
    writeFileSync(join(worktree, path), 'run work');
    run('add', '-A');
    run(...ident, 'commit', '-qm', 'run work');
    return { clone, tip: run('rev-parse', 'HEAD') };
  };

  it('transfers the run commits to the ticket branch at finalise, without Git in the workspace', async () => {
    const { clone, tip } = commitInClone();
    const other = git(parent, 'rev-parse', 'main');
    const f = finalising(recordingRuntime([], { wraps: [], cleanups: [] }), []);
    await f.conductor.start();
    await f.conductor.tick();
    expect(git(parent, 'rev-parse', BRANCH)).toBe(tip);
    expect(git(parent, 'rev-parse', 'main')).toBe(other);
    expect(loadRunClone(worktree)?.expected).toBe(tip);
    expect(readdirSync(join(worktree, '.git')).sort()).toEqual([
      'HEAD',
      'config',
      'objects',
      'refs',
    ]);
    expect(f.logs).not.toContain(
      'run commits not transferred to the ticket branch',
    );
    expect(clone.expected).not.toBe(tip);
  });

  it('logs a refused transfer and still finalises the run', async () => {
    const clone = createRunClone({
      parent,
      workspace: worktree,
      branch: BRANCH,
    });
    const run = (...args: string[]) =>
      git(worktree, `--git-dir=${clone.gitDir}`, ...args);
    // A submodule (gitlink) commit: the transfer refuses it.
    run('update-index', '--add', '--cacheinfo', `160000,${clone.expected},sub`);
    run(...ident, 'commit', '-qm', 'gitlink');
    const f = finalising(recordingRuntime([], { wraps: [], cleanups: [] }), []);
    await f.conductor.start();
    await f.conductor.tick();
    expect(git(parent, 'rev-parse', BRANCH)).toBe(clone.expected);
    expect(f.logs).toContain(
      'run commits not transferred to the ticket branch',
    );
    expect(f.remote.calls.markFailed).toHaveLength(0);
  });

  it('a throwing cleanup is logged and does not fail finalise', async () => {
    const order: string[] = [];
    const f = finalising(
      recordingRuntime(
        order,
        { wraps: [], cleanups: [] },
        {
          cleanup: async () => {
            throw new Error('docker gone');
          },
        },
      ),
      order,
    );
    await f.conductor.start();
    await f.conductor.tick();
    expect(f.logs).toContain('runtime cleanup failed');
    expect(f.remote.calls.markFailed).toHaveLength(0);
  });
});

describe('runtime slot — ticket teardown', () => {
  const MINUTE = 60_000;
  beforeEach(() => {
    vi.useFakeTimers({ toFake: ['Date'] });
    return () => vi.useRealTimers();
  });
  const later = (ms: number) => vi.setSystemTime(Date.now() + ms);

  /** A closed ticket BB-1 with one run, and a runtime that records its removals. */
  const reaping = (
    outcome: WorktreeTeardown | Error,
    removed: unknown[],
    over: {
      runtime?: Partial<BbRuntime>;
      ticket?: Partial<FakeSeedTicket>;
      run?: Partial<FakeSeedRun>;
    } = {},
  ) => {
    const remote = new FakeBbRemote({
      tickets: {
        't-1': {
          identifier: 'BB-1',
          title: 'One',
          state: 'done',
          branchName: BRANCH,
          closed: true,
          ...over.ticket,
        },
      },
      runs: [
        {
          runUuid: 'r-uuid',
          ticketUuid: 't-1',
          stateAtStart: 'review',
          state: 'done',
          worktreePath: worktree,
          closed: true,
          ...over.run,
        },
      ],
    });
    const order: string[] = [];
    const executor = new Executor(order);
    executor.outcome = outcome;
    executor.runHook = async (name) => {
      order.push(name);
      return { hook: name, ran: true, ok: true };
    };
    const logs: Array<{ level: string; obj: unknown; msg?: string }> = [];
    const mk = (level: string) => (obj: unknown, msg?: string) => {
      logs.push({ level, obj, ...(msg === undefined ? {} : { msg }) });
    };
    const conductor = new TestConductor(
      {
        site: { base_url: 'http://web', jsonapi_prefix: '/jsonapi' },
        conductor_id: 'bakers-test-conductor',
        project: 'bakers',
        states: ['working'],
        prompt: DEFAULT_AGENT_PROMPT,
        host_key: 'test-host',
        config_path: `${CHECKOUT}/conductor.config.js`,
        marketplaces: [],
        executor: fakeExecutor(),
        runtime: recordingRuntime(
          [],
          { wraps: [], cleanups: [] },
          {
            removeTicket: async (ticket) => {
              order.push('removeTicket');
              removed.push(ticket);
            },
            ...over.runtime,
          },
        ),
      } as unknown as ConductorFileConfig,
      remote,
      executor,
      new Workspace(),
      [],
      {
        debug: mk('debug'),
        info: mk('info'),
        warn: mk('warn'),
        error: mk('error'),
      },
      parent,
    );
    return { conductor, remote, executor, order, logs };
  };
  const TICKET = () => ({
    uuid: 't-1',
    identifier: 'BB-1',
    worktreePath: worktree,
  });

  it.each([
    'removed',
    'already_absent',
  ] as const)('removes the ticket from every runtime once its worktree is %s', async (outcome) => {
    const removed: unknown[] = [];
    const r = reaping(outcome, removed);
    await r.conductor.reap();
    expect(removed).toEqual([TICKET()]);
    expect(r.remote.calls.markCleanedUp).toEqual(['t-1']);
  });

  it.each([
    ['throws', new Error('herdr worktree remove failed')],
    ['is unverified', 'unverified'],
  ] as const)('removes the ticket from the runtime after after_done when the worktree removal %s', async (_how, outcome) => {
    mkdirSync(worktree, { recursive: true });
    const removed: unknown[] = [];
    const r = reaping(outcome, removed);
    await r.conductor.reap();
    expect(removed).toEqual([TICKET()]);
    expect(r.order).toEqual(['after_done', 'removeTicket']);
    expect(r.remote.calls.markCleanedUp).toEqual([]);
  });

  it('removes the ticket from the runtime when no worktree path is known', async () => {
    const removed: unknown[] = [];
    const r = reaping('unverified', removed, { run: { worktreePath: '' } });
    await r.conductor.reap();
    expect(removed).toEqual([{ ...TICKET(), worktreePath: '' }]);
    expect(r.remote.calls.markCleanedUp).toEqual(['t-1']);
  });

  it('retries a failed runtime removal with growing delays, notes it once and removes the worktree once', async () => {
    let attempts = 0;
    let fails = true;
    const r = reaping('removed', [], {
      runtime: {
        removeTicket: async () => {
          attempts++;
          if (fails) throw new Error('run `sbx rm -f bb-1`');
        },
      },
    });
    const worktrees = vi.spyOn(r.executor, 'removeWorktree');
    await r.conductor.reap();
    later(MINUTE - 1);
    await r.conductor.reap();
    expect(attempts).toBe(1);
    later(1);
    await r.conductor.reap();
    expect(attempts).toBe(2);
    for (let i = 0; i < 4; i++) {
      later(60 * MINUTE);
      await r.conductor.reap();
    }
    expect(attempts).toBe(6);
    expect(r.remote.calls.markCleanedUp).toEqual([]);
    expect(r.remote.calls.appendRunNote).toEqual([
      {
        runUuid: 'r-uuid',
        note: expect.stringContaining('run `sbx rm -f bb-1`'),
      },
    ]);
    expect(r.logs.filter((l) => l.level === 'warn')).toHaveLength(3);

    fails = false;
    later(60 * MINUTE);
    await r.conductor.reap();
    expect(worktrees).toHaveBeenCalledTimes(1);
    expect(r.remote.calls.markCleanedUp).toEqual(['t-1']);
  });

  /** A run clone at the worktree with one commit no remote has; returns that commit. */
  const unpushed = () => {
    git(parent, 'branch', '-f', BRANCH);
    const { gitDir } = createRunClone({
      parent,
      workspace: worktree,
      branch: BRANCH,
    });
    const run = (...args: string[]) =>
      git(worktree, `--git-dir=${gitDir}`, `--work-tree=${worktree}`, ...args);
    run(...ident, 'commit', '-q', '--allow-empty', '-m', 'unpushed');
    return run('rev-parse', 'HEAD');
  };

  it('keeps the unpushed commits of the run clone before worktree and sandbox go', async () => {
    const tip = unpushed();
    const removed: unknown[] = [];
    const r = reaping('removed', removed);
    await r.conductor.reap();
    expect(git(parent, 'rev-parse', 'backup/BB-1-run')).toBe(tip);
    expect(removed).toHaveLength(1);
  });

  it('removes neither worktree nor sandbox while the backup fails, and notes it once', async () => {
    unpushed();
    // No branch below `backup/` can be made beside this one.
    git(parent, 'branch', 'backup');
    const removed: unknown[] = [];
    const r = reaping('removed', removed);
    const worktrees = vi.spyOn(r.executor, 'removeWorktree');
    for (let i = 0; i < 5; i++) {
      await r.conductor.reap();
      later(60 * MINUTE);
    }
    expect(worktrees).not.toHaveBeenCalled();
    expect(removed).toEqual([]);
    expect(r.remote.calls.appendRunNote).toHaveLength(1);

    git(parent, 'branch', '-D', 'backup');
    await r.conductor.reap();
    expect(
      git(parent, 'rev-parse', '--verify', 'backup/BB-1-run'),
    ).toBeTruthy();
    expect(r.remote.calls.markCleanedUp).toEqual(['t-1']);
  });

  describe('leftovers of closed tickets', () => {
    /** The ticket is off the teardown list; its runtime still lists something for it. */
    const sweeping = (
      over: Parameters<typeof reaping>[2] & { leftover?: RuntimeLeftover } = {},
    ) => {
      const removed: unknown[] = [];
      const sweep = vi.fn(async () => [
        over.leftover ?? { identifier: 'bb-1' },
      ]);
      const r = reaping('removed', removed, {
        ...over,
        ticket: { cleanedUp: true, ...over.ticket },
        runtime: { sweepLeftovers: sweep, ...over.runtime },
      });
      return { ...r, removed, sweep };
    };

    it('removes them at start and again every hour, keeping unpushed commits', async () => {
      const tip = unpushed();
      const s = sweeping();
      await s.conductor.reap();
      expect(s.removed).toEqual([TICKET()]);
      expect(git(parent, 'rev-parse', 'backup/BB-1-run')).toBe(tip);
      later(59 * MINUTE);
      await s.conductor.reap();
      expect(s.sweep).toHaveBeenCalledTimes(1);
      later(MINUTE);
      await s.conductor.reap();
      expect(s.sweep).toHaveBeenCalledTimes(2);
    });

    it.each<[string, Parameters<typeof sweeping>[0]]>([
      ['of an open ticket', { ticket: { closed: false } }],
      ['of an unknown ticket', { leftover: { identifier: 'zz-9' } }],
      ['of a ticket with an active run', { run: { state: 'running' } }],
      [
        "still on another runner's teardown list",
        { ticket: { cleanedUp: false, conductorId: 'another-conductor' } },
      ],
      [
        'made for another worktree',
        { leftover: { identifier: 'bb-1', worktreePath: '/elsewhere' } },
      ],
    ])('keeps those %s', async (_what, over) => {
      const s = sweeping(over);
      await s.conductor.reap();
      expect(s.sweep).toHaveBeenCalledTimes(1);
      expect(s.removed).toEqual([]);
    });

    it('keeps those of a ticket it cannot read, or that its own teardown still handles', async () => {
      const unreadable = sweeping();
      unreadable.remote.findLeftoverTicket = async () => {
        throw new Error('403');
      };
      await unreadable.conductor.reap();
      expect(unreadable.removed).toEqual([]);

      const handled = sweeping({
        ticket: { cleanedUp: false },
        runtime: {
          removeTicket: vi.fn(async () => {
            throw new Error('busy');
          }),
        },
      });
      await handled.conductor.reap();
      const attempts = handled.logs.filter((l) => l.level === 'warn');
      expect(attempts).toHaveLength(1);
    });

    it('retries a failed removal after a minute, not after an hour, and notes it once', async () => {
      let attempts = 0;
      const s = sweeping({
        runtime: {
          removeTicket: async () => {
            attempts++;
            throw new Error('run `sbx rm -f bb-1`');
          },
        },
      });
      await s.conductor.reap();
      await s.conductor.reap();
      expect(attempts).toBe(1);
      later(MINUTE);
      await s.conductor.reap();
      expect(attempts).toBe(2);
      for (let i = 0; i < 3; i++) {
        later(60 * MINUTE);
        await s.conductor.reap();
      }
      expect(attempts).toBe(5);
      expect(s.remote.calls.appendRunNote).toHaveLength(1);
      expect(s.logs.filter((l) => l.level === 'warn')).toHaveLength(3);
    });

    it('warns once while the sweep itself keeps failing, and again after it worked', async () => {
      const s = sweeping();
      const warnings = () => s.logs.filter((l) => l.level === 'warn').length;
      s.sweep.mockRejectedValueOnce(new Error('sbx ls failed'));
      s.sweep.mockRejectedValueOnce(new Error('sbx ls failed'));
      await s.conductor.reap();
      later(60 * MINUTE);
      await s.conductor.reap();
      expect(s.sweep).toHaveBeenCalledTimes(2);
      expect(warnings()).toBe(1);
      later(60 * MINUTE);
      await s.conductor.reap();
      s.sweep.mockRejectedValueOnce(new Error('sbx ls failed'));
      later(60 * MINUTE);
      await s.conductor.reap();
      expect(warnings()).toBe(2);
    });
  });
});

describe('runtime slot — blocked network hosts', () => {
  const message =
    'Network access to `getcomposer.org` blocked. Add it to `.bakers/project.config.js` under `runtime.network.allow` (or `runtime.network.ignore` if it is not needed), commit, and restart the runner.';

  it('keeps the run open and warns once per blocked host with the fix', async () => {
    let polls = 0;
    const ctx = setup((order) =>
      recordingRuntime(
        order,
        { wraps: [], cleanups: [] },
        {
          blockedHosts: async () => {
            polls += 1;
            return polls < 3
              ? ['getcomposer.org']
              : ['getcomposer.org', 'github.com'];
          },
        },
      ),
    );
    await ctx.run(async () => {
      for (let i = 0; i < 4; i += 1) await ctx.conductor.tick();
    });
    expect(polls).toBe(4);
    expect(ctx.remote.calls.markFailed).toEqual([]);
    expect(ctx.order.at(-1)).toBe('startRun');
    expect(
      ctx.logs
        .map((l) => l.msg)
        .filter((msg) => msg?.startsWith('Network access to')),
    ).toEqual([message, message.replace('getcomposer.org', 'github.com')]);
  });

  it('keeps the run when none is blocked and only warns when the poll fails', async () => {
    let calls = 0;
    const ctx = setup((order) =>
      recordingRuntime(
        order,
        { wraps: [], cleanups: [] },
        {
          blockedHosts: async () => {
            calls += 1;
            if (calls === 1) return [];
            throw new Error('sbx gone');
          },
        },
      ),
    );
    await ctx.run(async () => {
      await ctx.conductor.tick();
      await ctx.conductor.tick();
    });
    expect(calls).toBe(2);
    expect(ctx.remote.calls.markFailed).toEqual([]);
    expect(
      ctx.logs.some(
        (l) =>
          l.msg === 'blocked-host check failed' &&
          String(l.obj.err).includes('sbx gone'),
      ),
    ).toBe(true);
  });
});
