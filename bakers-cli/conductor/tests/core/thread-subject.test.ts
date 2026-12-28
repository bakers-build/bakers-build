import { execFileSync, spawn } from 'node:child_process';
import { randomUUID } from 'node:crypto';
import {
  existsSync,
  mkdirSync,
  mkdtempSync,
  readdirSync,
  readFileSync,
  rmSync,
  writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import {
  FakeBbRemote,
  fakeExecutor,
  fakeRemote,
  fakeWorkspace,
} from '@bakers-build/addon-fake';
import type {
  BbAgent,
  BbExecutor,
  ConductorFileConfig,
  ResolvedAgent,
  RuntimeLaunch,
  RuntimePlugin,
  RuntimeRun,
  SpawnRunInputBase,
  SpawnThreadInput,
} from '@bakers-build/conductor/contract';
import { type ConductorLogger, DispatchBlocked } from '@bakers-build/core';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { Conductor } from '../../src/core/conductor.js';
import { startToolServer } from '../../src/core/tool-server.js';
import { hostRuntime } from '../../src/plugins/runtime.js';

const THREAD = '1a2b3c4d-0000-4000-8000-000000000001';
const TICKET = 'ticket-1';

vi.mock('../../src/core/tool-server.js', async (original) => ({
  ...(await original<typeof import('../../src/core/tool-server.js')>()),
  startToolServer: vi.fn(),
}));

let root: string;
beforeEach(() => {
  root = mkdtempSync(join(tmpdir(), 'bakers-thread-'));
  vi.stubEnv('XDG_CACHE_HOME', join(root, 'cache'));
});
afterEach(() => {
  vi.unstubAllEnvs();
  rmSync(root, { recursive: true, force: true });
});

function agentOf(alias: string, holdsConversation: boolean) {
  const launchCommand = vi.fn((prompt: string) => `${alias} '${prompt}'`);
  const getRunLog = vi.fn(async () => 'a transcript');
  const agent: ResolvedAgent = {
    id: alias,
    alias,
    agent: {
      id: alias,
      ...(holdsConversation ? { holdsConversation } : {}),
      launchCommand,
      getRunLog,
      prepareRun: async () => ({ env: {} }),
    } as unknown as BbAgent,
  };
  return { agent, launchCommand, getRunLog };
}

function recordingExecutor() {
  const started: SpawnRunInputBase[] = [];
  const ended: [string, number][] = [];
  const executor: BbExecutor = {
    id: 'recording',
    capabilities: () => ({ persistent: true }),
    async startRun(input: SpawnRunInputBase) {
      started.push(input);
      return { sessionRef: 'session' };
    },
    async stopRun() {},
    async cleanupRun(key, runId) {
      ended.push([key, runId]);
    },
  };
  return { executor, started, ended };
}

function setup(
  config: Record<string, unknown> = {},
  opts: { threads?: boolean; agents?: ResolvedAgent[]; labels?: string[] } = {},
) {
  const remote = new FakeBbRemote({
    tickets: {
      [TICKET]: { identifier: 'BAKERS-1', title: 'T', state: 'working' },
    },
  });
  remote.threadSeeds.set(THREAD, {
    uuid: THREAD,
    title: 'Why is the build slow?',
    projectId: 'project-1',
    projectName: 'Shop',
    workspaceId: 'workspace-1',
    labels: opts.labels ?? [],
    state: 'running',
  });
  const claude = agentOf('claude', true);
  const tickets = recordingExecutor();
  const threads = recordingExecutor();
  const hooks: string[] = [];
  const quiet = () => {};
  const logger: ConductorLogger = {
    debug: quiet,
    info: quiet,
    warn: quiet,
    error: quiet,
  };
  const ensure = vi.fn(() => Promise.reject(new Error('no worktree here')));
  const conductor = new Conductor({
    config: {
      site: { base_url: 'http://web', jsonapi_prefix: '/jsonapi' },
      remote: fakeRemote(),
      executor: fakeExecutor(),
      workspace: fakeWorkspace(),
      label: 'test',
      conductor_id: 'test-conductor',
      project: 'shop',
      states: [],
      prompt: 'Ticket prompt.',
      host_key: 'test-host',
      poll_interval_ms: 5000,
      lease_seconds: 300,
      config_path: join(root, 'conductor.config.js'),
      marketplaces: [],
      ...config,
    } as unknown as ConductorFileConfig,
    remote,
    executor: tickets.executor,
    ...(opts.threads === false ? {} : { threadExecutor: threads.executor }),
    workspace: { ensure, remove: async () => 'removed' },
    agents: opts.agents ?? [claude.agent],
    logger,
    checkoutRoot: join(root, 'checkout'),
    envRoot: root,
    runHook: async (hook) => {
      hooks.push(hook);
      return { hook, ran: true, ok: true };
    },
  });
  const claimThread = () =>
    remote.threadQueue.push({
      runUuid: 'run-1',
      runId: 7,
      threadUuid: THREAD,
      stateAtStart: 'thread',
      handler: 'thread',
    });
  return {
    conductor,
    remote,
    claude,
    tickets,
    threads,
    hooks,
    ensure,
    claimThread,
  };
}

const isolating: RuntimePlugin = {
  ...hostRuntime,
  id: 'vm',
  isolates: true,
  createRuntime: () => Promise.reject(new Error('a thread needs no vm')),
};
/** Tickets run isolated, and the project does not even offer the host. */
const isolatedOnly = {
  catalogs: {
    runtime: {
      slot: 'runtime',
      entries: { vm: isolating },
      default: 'vm',
      routes: {},
    },
  },
};

describe('a claimed thread', () => {
  it('opens the default agent in the project checkout, with no part of a ticket run', async () => {
    const s = setup();
    s.claimThread();
    await s.conductor.start();
    await s.conductor.tick();

    expect(s.threads.started).toHaveLength(1);
    const input = s.threads.started[0] as SpawnThreadInput;
    expect(input).toMatchObject({
      thread: { uuid: THREAD, title: 'Why is the build slow?' },
      run: { uuid: 'run-1', id: 7 },
      workspacePath: join(root, 'checkout'),
      env: {
        BAKERS_RUN_UUID: 'run-1',
        BAKERS_PROJECT_ID: 'project-1',
        BAKERS_WORKSPACE_ID: 'workspace-1',
      },
    });
    for (const key of ['BAKERS_ID', 'BAKERS_TICKET_IDENTIFIER', 'BAKERS_STATE'])
      expect(input.env).not.toHaveProperty(key);
    expect(s.remote.threadRuns).toMatchObject([{ state: 'running' }]);
    expect(s.tickets.started).toEqual([]);
    expect(s.ensure).not.toHaveBeenCalled();
    expect(s.hooks).toEqual([]);
    expect(s.remote.calls).toMatchObject({
      markRunning: [],
      markFailed: [],
      appendRunNote: [],
    });
  });

  it('tells the agent the title, the project and that no ticket applies', async () => {
    const s = setup();
    s.claimThread();
    await s.conductor.start();
    await s.conductor.tick();
    const prompt = s.claude.launchCommand.mock.calls[0]?.[0] ?? '';
    expect(prompt).toContain('Why is the build slow?');
    expect(prompt).toContain('Shop');
    expect(prompt).toMatch(/no ticket and no workflow/i);
    expect(prompt).toMatch(/propose a ticket/i);
    expect(prompt).not.toContain('Ticket prompt.');
    // The host's own text is about a worktree, which a thread does not have.
    expect(prompt).not.toMatch(/inside the worktree|outside the worktree/);
  });

  it("keeps the machine's own text for runs on the host", async () => {
    const system = { ...hostRuntime, prompt: 'Use no sudo.' };
    const s = setup({
      catalogs: {
        runtime: {
          slot: 'runtime',
          entries: { system },
          default: 'system',
          routes: {},
        },
      },
    });
    s.claimThread();
    await s.conductor.start();
    await s.conductor.tick();
    expect(s.claude.launchCommand.mock.calls[0]?.[0]).toContain('Use no sudo.');
  });

  it('runs on the host although tickets run isolated and the machine is full', async () => {
    const s = setup(isolatedOnly);
    s.remote.seedMachinePlaces('test-host', { ticketsTaken: 1 });
    s.claimThread();
    await s.conductor.start();
    await s.conductor.tick();
    expect(s.remote.threadRuns).toMatchObject([{ state: 'running' }]);
    expect(s.threads.started).toHaveLength(1);
  });

  it.each([
    ['asks for approvals where runs are isolated', isolatedOnly, true],
    [
      'keeps the configured permissions where the machine allows unsandboxed runs',
      { ...isolatedOnly, allow_unsandboxed: true },
      false,
    ],
    ['keeps them where no runtime isolates', {}, false],
  ])('%s', async (_name, config, asks) => {
    const s = setup(config);
    s.claimThread();
    await s.conductor.start();
    await s.conductor.tick();
    expect(s.claude.launchCommand.mock.calls[0]?.at(-1)).toBe(asks);
  });

  it('takes the machine default agent', async () => {
    const codex = agentOf('codex', true);
    const s = setup(
      { routes: { default: { '*': 'codex' } } },
      { agents: [agentOf('claude', true).agent, codex.agent] },
    );
    s.claimThread();
    await s.conductor.start();
    await s.conductor.tick();
    expect(codex.launchCommand).toHaveBeenCalledOnce();
  });

  it.each([
    [
      'its agent only answers once',
      { agents: [agentOf('kimi', false).agent] },
      /kimi cannot hold a conversation/,
    ],
    [
      'the executor has no place for threads',
      { threads: false },
      /executor fake cannot host threads/,
    ],
  ])('ends with the reason when %s', async (_name, opts, reason) => {
    const s = setup({}, opts);
    s.claimThread();
    await s.conductor.start();
    await s.conductor.tick();
    expect(s.remote.threadRuns).toMatchObject([
      {
        state: 'failed',
        closed: true,
        errorLog: expect.stringMatching(reason),
      },
    ]);
    expect(s.threads.started).toEqual([]);
  });

  it('ends for good on a failure that would hold a ticket for a retry', async () => {
    const s = setup();
    s.claimThread();
    s.remote.threads.markRunning = async () => {
      throw new DispatchBlocked('blocked for now', () => false);
    };
    await s.conductor.start();
    await s.conductor.tick();
    expect(s.remote.threadRuns).toMatchObject([
      {
        state: 'failed',
        closed: true,
        errorLog: expect.stringContaining('blocked for now'),
      },
    ]);
    // Once before the launch, once for the terminal it had opened.
    expect(s.threads.ended).toEqual([
      [THREAD, 7],
      [THREAD, 7],
    ]);
    await s.conductor.tick();
    expect(s.remote.claims.at(-1)).not.toHaveProperty('excludeTickets');
  });
});

describe('an ended thread', () => {
  it('closes only its own terminal and run, and sends no transcript', async () => {
    const s = setup();
    s.claimThread();
    await s.conductor.start();
    await s.conductor.tick();
    s.threads.ended.length = 0;
    const [run] = s.remote.threadRuns;
    if (run) run.state = 'cancelled';
    await s.conductor.tick();
    expect(s.threads.ended).toEqual([[THREAD, 7]]);
    expect(run).toMatchObject({ state: 'cancelled', closed: true });
    expect(s.tickets.ended).toEqual([]);
    expect(s.remote.calls.finalizeRun).toEqual([]);
    expect(s.claude.getRunLog).not.toHaveBeenCalled();
    expect(s.hooks).toEqual([]);
    // Nothing left to do on the next tick.
    await s.conductor.tick();
    expect(s.threads.ended).toHaveLength(1);
  });

  it('is ended by a runner that was restarted meanwhile', async () => {
    const s = setup();
    s.remote.threadRuns.push(
      {
        runUuid: 'run-1',
        runId: 7,
        threadUuid: THREAD,
        state: 'cancelled',
        closed: false,
      },
      {
        runUuid: 'run-2',
        runId: 8,
        threadUuid: 'another',
        state: 'running',
        closed: false,
      },
    );
    await s.conductor.start();
    await s.conductor.tick();
    expect(s.threads.ended).toEqual([[THREAD, 7]]);
    expect(s.remote.threadRuns).toMatchObject([
      { state: 'cancelled', closed: true },
      { state: 'running', closed: false },
    ]);
  });

  it('keeps its run open until its terminal could be closed', async () => {
    const s = setup();
    s.remote.threadRuns.push({
      runUuid: 'run-1',
      runId: 7,
      threadUuid: THREAD,
      state: 'cancelled',
      closed: false,
    });
    const { cleanupRun } = s.threads.executor;
    s.threads.executor.cleanupRun = async () => {
      throw new Error('the terminal program does not answer');
    };
    await s.conductor.start();
    await s.conductor.tick();
    expect(s.remote.threadRuns).toMatchObject([{ closed: false }]);
    s.threads.executor.cleanupRun = cleanupRun;
    await s.conductor.tick();
    expect(s.threads.ended).toEqual([[THREAD, 7]]);
    expect(s.remote.threadRuns).toMatchObject([{ closed: true }]);
  });

  it('stays ended when it ends while its agent starts', async () => {
    const s = setup();
    s.claimThread();
    const { startRun } = s.threads.executor;
    s.threads.executor.startRun = async (input) => {
      const session = await startRun(input);
      const [run] = s.remote.threadRuns;
      if (run) run.state = 'cancelled';
      return session;
    };
    await s.conductor.start();
    await s.conductor.tick();
    // Once before the launch, once for the terminal that opened too late.
    expect(s.threads.ended).toEqual([
      [THREAD, 7],
      [THREAD, 7],
    ]);
  });
});

describe('a runner restart', () => {
  it('leaves a running thread alone and keeps its tools', async () => {
    const s = setup({ tools: { list: () => [] } });
    s.remote.threadRuns.push({
      runUuid: 'run-1',
      runId: 7,
      threadUuid: THREAD,
      state: 'running',
      closed: false,
    });
    vi.mocked(startToolServer).mockResolvedValue({
      url: 'http://tools',
      issueRunToken: () => 'token',
      revokeRunToken: () => {},
      stop: async () => {},
    });
    await s.conductor.startTools();
    await s.conductor.start();
    await s.conductor.tick();
    // The tool server drops every grant that is not named here.
    expect(vi.mocked(startToolServer).mock.calls[0]?.[0].openRuns).toEqual([
      'run-1',
    ]);
    expect(s.threads.ended).toEqual([]);
    expect(s.remote.threadRuns).toMatchObject([
      { state: 'running', closed: false },
    ]);
  });
});

describe('a running thread whose terminal is gone', () => {
  /** A running thread, whose executor answers each check with the next of `answers`. */
  async function withAnswers(...answers: (boolean | Error)[]) {
    const s = setup();
    s.remote.threadRuns.push({
      runUuid: 'run-1',
      runId: 7,
      threadUuid: THREAD,
      state: 'running',
      closed: false,
    });
    const hasTerminal = vi.fn(async (_key: string) => {
      const answer = answers.shift() ?? true;
      if (answer instanceof Error) throw answer;
      return answer;
    });
    s.threads.executor.hasTerminal = hasTerminal;
    await s.conductor.start();
    return { ...s, hasTerminal };
  }
  const untouched = [{ state: 'running', closed: false }];

  it('ends with that reason after two misses, its terminal cleaned up first', async () => {
    const s = await withAnswers(false, false);
    const { markFailed } = s.remote.threads;
    s.remote.threads.markFailed = async (...args) => {
      expect(s.threads.ended).toEqual([[THREAD, 7]]);
      await markFailed(...args);
    };
    await s.conductor.tick();
    expect(s.remote.threadRuns).toMatchObject(untouched);
    await s.conductor.tick();
    expect(s.hasTerminal).toHaveBeenCalledWith(THREAD);
    expect(s.remote.threadRuns).toMatchObject([
      { state: 'failed', closed: true, errorLog: 'its terminal is gone' },
    ]);
    await s.conductor.tick();
    expect(s.threads.ended).toHaveLength(1);
  });

  it('counts from the start again once the terminal is found', async () => {
    const s = await withAnswers(false, true, false, true);
    for (let i = 0; i < 4; i++) await s.conductor.tick();
    expect(s.remote.threadRuns).toMatchObject(untouched);
    expect(s.threads.ended).toEqual([]);
  });

  it('counts from the start again after a check that failed', async () => {
    const s = await withAnswers(false, new Error('no server'), false);
    for (let i = 0; i < 3; i++) await s.conductor.tick();
    expect(s.hasTerminal).toHaveBeenCalledTimes(3);
    expect(s.remote.threadRuns).toMatchObject(untouched);
    expect(s.threads.ended).toEqual([]);
  });

  it('stays running while the client cannot be asked', async () => {
    const down = new Error('no server');
    const s = await withAnswers(down, down, down);
    for (let i = 0; i < 3; i++) await s.conductor.tick();
    expect(s.remote.threadRuns).toMatchObject(untouched);
    expect(s.threads.ended).toEqual([]);
  });

  it('is not looked for while its terminal may still be opening', async () => {
    const s = await withAnswers(false, false);
    const [run] = s.remote.threadRuns;
    if (run) run.state = 'claimed';
    await s.conductor.tick();
    await s.conductor.tick();
    expect(s.hasTerminal).not.toHaveBeenCalled();
    expect(s.remote.threadRuns).toMatchObject([{ closed: false }]);
  });

  it('is not marked failed when its owner ends it meanwhile', async () => {
    const s = await withAnswers(false, false);
    const { cleanupRun } = s.threads.executor;
    s.threads.executor.cleanupRun = async (key, runId) => {
      await cleanupRun(key, runId);
      const [run] = s.remote.threadRuns;
      if (run) run.state = 'cancelled';
    };
    await s.conductor.tick();
    await s.conductor.tick();
    expect(s.remote.threadRuns).toMatchObject([
      { state: 'cancelled', closed: true },
    ]);
  });

  it('stays running with its agent when its client fails before the end', async () => {
    const s = await withAnswers(false, false, true);
    const [run] = s.remote.threadRuns;
    const runUuid = randomUUID();
    if (run) run.runUuid = runUuid;
    s.threads.executor.cleanupRun = async () => {
      throw new Error('no server');
    };
    const agent = spawn('sleep', ['60'], {
      env: { ...process.env, BAKERS_RUN_UUID: runUuid },
      stdio: 'ignore',
    });
    try {
      await s.conductor.tick();
      await s.conductor.tick();
      expect(s.remote.threadRuns).toMatchObject(untouched);
      expect(agent.signalCode).toBeNull();
    } finally {
      agent.kill('SIGKILL');
    }
  });
});

/** A runtime that isolates and only records what it is asked. */
function recordingRuntime(id: string) {
  const launches: RuntimeLaunch[] = [];
  const removed: object[] = [];
  const cleaned: RuntimeRun[] = [];
  const fail: { wrap?: Error; remove?: Error } = {};
  const plugin: RuntimePlugin = {
    ...isolating,
    id,
    createRuntime: async () => ({
      id,
      prepareRun: async () => ({ homePath: join(root, 'home') }),
      wrap: async (launch) => {
        launches.push(launch);
        if (fail.wrap) throw fail.wrap;
        return { command: `boxed ${launch.command}`, env: launch.env };
      },
      cleanup: async (run) => {
        cleaned.push(run);
      },
      removeTicket: async (ticket) => {
        if (fail.remove) throw fail.remove;
        // The sandbox goes before the copy it has mounted.
        expect(existsSync(ticket.worktreePath)).toBe(true);
        removed.push(ticket);
      },
    }),
  };
  return { plugin, launches, removed, cleaned, fail };
}

const catalogOf = (
  entries: Record<string, RuntimePlugin>,
  routes: Record<string, Record<string, string>> = {},
) => ({
  catalogs: {
    runtime: {
      slot: 'runtime',
      entries,
      default: Object.keys(entries)[0],
      routes,
    },
  },
});

const dispatch = async (s: ReturnType<typeof setup>) => {
  s.claimThread();
  await s.conductor.start();
  await s.conductor.tick();
};

describe('the labels of a thread', () => {
  it('are asked for by the claim', async () => {
    const s = setup();
    await s.conductor.start();
    await s.conductor.tick();
    expect(s.remote.claims[0]).toMatchObject({ acceptsThreadLabels: true });
  });

  it.each([
    ['its alias', 'agent:codex'],
    ['a named route', 'agent:deep'],
  ])('choose the agent by %s', async (_name, label) => {
    const codex = agentOf('codex', true);
    const claude = agentOf('claude', true);
    const s = setup(
      { routes: { default: { '*': 'claude' }, deep: { '*': 'codex' } } },
      { agents: [claude.agent, codex.agent], labels: ['idea', label] },
    );
    await dispatch(s);
    expect(codex.launchCommand).toHaveBeenCalledOnce();
    expect(claude.launchCommand).not.toHaveBeenCalled();
    expect(s.threads.started[0]?.workspacePath).toBe(join(root, 'checkout'));
  });

  it.each([
    ['an unknown agent', ['agent:gone'], /agent.*'gone'/],
    ['an agent label without an alias', ['agent:'], /'agent:'/],
    [
      'an agent label for a state',
      ['agent:claude@plan'],
      /'agent:claude@plan'/,
    ],
    ['an agent label in other letters', ['Agent:claude'], /'Agent:claude'/],
    ['a route with nothing for a thread', ['agent:plans'], /'agent:plans'/],
    [
      'two agents',
      ['agent:claude', 'agent:codex'],
      /'agent:claude', 'agent:codex'/,
    ],
    ['an unknown runtime', ['runtime:gone'], /runtime.*'gone'/],
    ['a runtime label without an alias', ['runtime:'], /'runtime:'/],
    [
      'two runtimes',
      ['runtime:vm', 'runtime:box'],
      /'runtime:vm', 'runtime:box'/,
    ],
  ])('end the thread with the reason for %s', async (_name, labels, reason) => {
    const s = setup(
      { routes: { default: { '*': 'claude' }, plans: { plan: 'codex' } } },
      {
        agents: [agentOf('claude', true).agent, agentOf('codex', true).agent],
        labels,
      },
    );
    await dispatch(s);
    expect(s.remote.threadRuns).toMatchObject([
      {
        state: 'failed',
        closed: true,
        errorLog: expect.stringMatching(reason),
      },
    ]);
    expect(s.threads.started).toEqual([]);
  });
});

it('a thread that ended after its claim starts nothing', async () => {
  // Its deleted `runtime:` label is gone, so it would open on the host.
  const s = setup();
  const thread = s.remote.threadSeeds.get(THREAD);
  if (thread) thread.state = 'ended';
  await dispatch(s);
  expect(s.threads.started).toEqual([]);
  expect(s.remote.threadRuns).toMatchObject([
    { errorLog: expect.stringContaining('the thread is ended') },
  ]);
});

describe('a thread in an isolating runtime', () => {
  const COPY = 'thread-1a2b3c4d';
  const checkout = () => join(root, 'checkout');
  const copy = () => join(root, 'cache/bakers/threads', COPY);
  const git = (...args: string[]) =>
    execFileSync(
      'git',
      ['-c', 'user.name=t', '-c', 'user.email=t@t', ...args],
      { cwd: checkout(), encoding: 'utf8', stdio: 'pipe' },
    ).trim();
  beforeEach(() => {
    execFileSync('git', ['init', '-q', '-b', 'main', checkout()]);
    writeFileSync(join(checkout(), '.gitignore'), '.env\n');
    writeFileSync(join(checkout(), 'file'), 'committed');
    mkdirSync(join(checkout(), '.bakers'));
    writeFileSync(join(checkout(), '.bakers/project.config.js'), '');
    git('add', '.');
    git('commit', '-qm', 'base');
    git('checkout', '-q', '--detach');
    writeFileSync(join(checkout(), 'file'), 'uncommitted');
    writeFileSync(join(checkout(), '.env'), 'SECRET=1');
  });
  const boxed = (
    box: ReturnType<typeof recordingRuntime>,
    label = 'runtime:box',
  ) =>
    setup(
      catalogOf({ vm: isolating, box: box.plugin }, { closed: { '*': 'box' } }),
      { labels: [label] },
    );

  it.each([
    'runtime:box',
    'runtime:closed',
  ])('works in a throwaway copy of the current commit with %s', async (label) => {
    const box = recordingRuntime('box');
    const s = boxed(box, label);
    const before = git('for-each-ref');
    await dispatch(s);

    expect(s.remote.threadRuns).toMatchObject([{ state: 'running' }]);
    expect(s.threads.started[0]).toMatchObject({
      workspacePath: copy(),
      command: expect.stringMatching(/^boxed /),
      env: { BAKERS_PROJECT_ID: 'project-1' },
    });
    expect(box.launches[0]).toMatchObject({
      workspacePath: copy(),
      run: {
        uuid: 'run-1',
        ticket: { uuid: THREAD, identifier: COPY, worktreePath: copy() },
      },
    });
    expect(box.launches[0]).not.toHaveProperty('sharedObjects');
    expect(readdirSync(copy()).sort()).toEqual([
      '.bakers',
      '.git',
      '.gitignore',
      'file',
    ]);
    expect(readFileSync(join(copy(), 'file'), 'utf8')).toBe('committed');
    expect(git('for-each-ref')).toBe(before);
    expect(existsSync(join(checkout(), '.git/worktrees'))).toBe(false);
    for (const key of ['BAKERS_ID', 'BAKERS_TICKET_IDENTIFIER', 'BAKERS_STATE'])
      expect(box.launches[0]?.env).not.toHaveProperty(key);
    // The sandbox is what `yolo` was chosen for.
    expect(s.claude.launchCommand.mock.calls[0]?.at(-1)).toBe(false);
  });

  it('tells the agent that its changes are lost', async () => {
    const s = boxed(recordingRuntime('box'));
    await dispatch(s);
    const prompt = s.claude.launchCommand.mock.calls[0]?.[0] ?? '';
    expect(prompt).toMatch(/copy/);
    expect(prompt).toMatch(/lost when the thread ends/);
    expect(prompt).not.toMatch(/project's own checkout/);
  });

  const nothingLeft = () => {
    expect(existsSync(copy())).toBe(false);
    expect(readdirSync(join(root, 'cache/bakers/run-git'))).toEqual([]);
    expect(readFileSync(join(checkout(), 'file'), 'utf8')).toBe('uncommitted');
  };

  it('is removed with its sandbox when it ends, also by a restarted runner', async () => {
    const box = recordingRuntime('box');
    const first = boxed(box);
    await dispatch(first);
    const s = boxed(box);
    s.remote.threadRuns.push({
      ...(first.remote.threadRuns[0] as (typeof s.remote.threadRuns)[0]),
      state: 'cancelled',
    });
    await s.conductor.start();
    await s.conductor.tick();
    expect(box.removed).toEqual([
      { uuid: THREAD, identifier: COPY, worktreePath: copy() },
    ]);
    expect(s.remote.threadRuns).toMatchObject([{ closed: true }]);
    nothingLeft();
  });

  it('is removed with its sandbox when its terminal is gone', async () => {
    const box = recordingRuntime('box');
    const s = boxed(box);
    await dispatch(s);
    s.threads.executor.hasTerminal = async () => false;
    await s.conductor.tick();
    expect(existsSync(copy())).toBe(true);
    await s.conductor.tick();
    expect(box.removed).toHaveLength(1);
    expect(s.remote.threadRuns).toMatchObject([
      { state: 'failed', closed: true, errorLog: 'its terminal is gone' },
    ]);
    nothingLeft();
  });

  it('keeps its run open until its sandbox could be removed', async () => {
    const box = recordingRuntime('box');
    const s = boxed(box);
    await dispatch(s);
    const [run] = s.remote.threadRuns;
    if (run) run.state = 'cancelled';
    box.fail.remove = new Error('disk busy');
    await s.conductor.tick();
    expect(run).toMatchObject({ closed: false });
    expect(existsSync(copy())).toBe(true);
    delete box.fail.remove;
    await s.conductor.tick();
    expect(run).toMatchObject({ closed: true });
    nothingLeft();
  });

  it('leaves no copy and no sandbox after a failed start, trying again when that fails', async () => {
    const box = recordingRuntime('box');
    const s = boxed(box);
    box.fail.wrap = new Error('no image');
    box.fail.remove = new Error('disk busy');
    await dispatch(s);
    expect(s.remote.threadRuns).toMatchObject([
      { state: 'failed', errorLog: expect.stringContaining('no image') },
    ]);
    expect(existsSync(copy())).toBe(true);
    delete box.fail.remove;
    await s.conductor.tick();
    expect(box.removed).toHaveLength(1);
    nothingLeft();
  });

  it('ends with the reason when the checkout cannot be copied', async () => {
    git(
      'update-index',
      '--add',
      '--cacheinfo',
      `160000,${git('rev-parse', 'HEAD')},sub`,
    );
    git('commit', '-qm', 'submodule');
    const box = recordingRuntime('box');
    const s = boxed(box);
    await dispatch(s);
    expect(s.remote.threadRuns).toMatchObject([
      {
        state: 'failed',
        errorLog: expect.stringContaining('submodules are not supported'),
      },
    ]);
    expect(box.launches).toEqual([]);
    expect(existsSync(copy())).toBe(false);
  });
});

describe('ticket runs beside threads', () => {
  it('go on when the server cannot list threads', async () => {
    const s = setup();
    s.remote.threads.openRuns = () => Promise.reject(new Error('500'));
    await s.conductor.start();
    await s.conductor.tick();
    expect(s.remote.claims).toHaveLength(1);
  });
});
