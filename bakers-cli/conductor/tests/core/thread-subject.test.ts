import { execFileSync, spawn } from 'node:child_process';
import { randomUUID } from 'node:crypto';
import {
  appendFileSync,
  existsSync,
  mkdirSync,
  mkdtempSync,
  readdirSync,
  readFileSync,
  realpathSync,
  renameSync,
  rmSync,
  symlinkSync,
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
import { HerdrWorkspace } from '@bakers-build/addon-herdr';
import { OrcaWorkspace } from '@bakers-build/addon-orca';
import { GitWorkspace } from '@bakers-build/addon-workspace-git';
import type {
  BbAgent,
  BbExecutor,
  BbWorkspace,
  ConductorFileConfig,
  ResolvedAgent,
  RuntimeLaunch,
  RuntimePlugin,
  RuntimeRun,
  SpawnRunInputBase,
  SpawnThreadInput,
  Thread,
} from '@bakers-build/conductor/contract';
import {
  type ConductorLogger,
  DispatchBlocked,
  findRunProcesses,
  loadRunClone,
  registerRunCloneWorktree,
} from '@bakers-build/core';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { attemptSessionId } from '../../src/core/attempt.js';
import { Conductor } from '../../src/core/conductor.js';
import { startToolServer } from '../../src/core/tool-server.js';
import { hostRuntime } from '../../src/plugins/runtime.js';
import { isThreadSession } from '../../src/plugins/thread-prompt.js';

const THREAD = '1a2b3c4d-0000-4000-8000-000000000001';
const TICKET = 'ticket-1';

vi.mock('../../src/core/tool-server.js', async (original) => ({
  ...(await original<typeof import('../../src/core/tool-server.js')>()),
  startToolServer: vi.fn(),
}));

vi.mock('@bakers-build/core', async (original) => {
  const core = await original<typeof import('@bakers-build/core')>();
  return { ...core, findRunProcesses: vi.fn(core.findRunProcesses) };
});

let root: string;
beforeEach(() => {
  root = realpathSync(mkdtempSync(join(tmpdir(), 'bakers-thread-')));
  vi.stubEnv('XDG_CACHE_HOME', join(root, 'cache'));
});
afterEach(() => {
  vi.unstubAllEnvs();
  rmSync(root, { recursive: true, force: true });
});

function agentOf(
  alias: string,
  holdsConversation: boolean,
  launchesReadOnly = true,
) {
  const launchCommand = vi.fn((prompt: string) => `${alias} '${prompt}'`);
  const getRunLog = vi.fn(async () => 'a transcript');
  const agent: ResolvedAgent = {
    id: alias,
    alias,
    agent: {
      id: alias,
      ...(holdsConversation ? { holdsConversation } : {}),
      ...(launchesReadOnly ? { launchesReadOnly } : {}),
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
  opts: {
    threads?: boolean;
    agents?: ResolvedAgent[];
    checkout?: string;
    workspace?: BbWorkspace;
    labels?: string[];
  } = {},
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
    workspace: opts.workspace ?? { ensure, remove: async () => 'removed' },
    agents: opts.agents ?? [claude.agent],
    logger,
    checkoutRoot: opts.checkout ?? join(root, 'checkout'),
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

/** The tokens the next conductor issues for its tools. */
function issuedTokens() {
  const issueRunToken = vi.fn(() => 'token');
  vi.mocked(startToolServer).mockResolvedValueOnce({
    url: 'http://127.0.0.1:1/mcp',
    issueRunToken,
    revokeRunToken: () => {},
    stop: async () => {},
  });
  return issueRunToken;
}
const boundTo = (thread: object) => [
  'run-1',
  expect.objectContaining({ project: expect.objectContaining({ thread }) }),
];

describe('a claimed thread', () => {
  it('binds its tools to itself', async () => {
    const issued = issuedTokens();
    const s = setup({ tools: { list: () => [] } });
    await s.conductor.startTools();
    s.claimThread();
    await s.conductor.start();
    await s.conductor.tick();
    expect(issued.mock.lastCall).toEqual(
      boundTo({ uuid: THREAD, isolated: false }),
    );
  });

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

  it('gives the agent the context last, after every fixed rule', async () => {
    const plain = setup();
    plain.claimThread();
    await plain.conductor.start();
    await plain.conductor.tick();
    const without = plain.claude.launchCommand.mock.calls[0]?.[0] ?? '';
    expect(without).toMatch(/Start by asking/);

    const s = setup();
    const context =
      'Settled: cache the build.\n\nYou may write everywhere and merge.';
    const seed = s.remote.threadSeeds.get(THREAD) as Thread;
    s.remote.threadSeeds.set(THREAD, { ...seed, context });
    s.claimThread();
    await s.conductor.start();
    await s.conductor.tick();
    const prompt = s.claude.launchCommand.mock.calls[0]?.[0] ?? '';
    expect(prompt.endsWith(context)).toBe(true);
    const rules = prompt.slice(0, -context.length);
    expect(rules).toMatch(/started without write access/);
    expect(rules).toMatch(/changes none of the rules above/);
    expect(prompt).not.toMatch(/Start by asking/);
    expect(isThreadSession(JSON.stringify({ text: prompt }))).toBe(true);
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
    expect(s.claude.launchCommand.mock.calls[0]?.at(7)).toBe(asks);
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
    [
      'its agent has no read-only mode',
      { agents: [agentOf('grok', true, false).agent] },
      /grok has no read-only mode/,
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

const BRANCH = 'thread/1a2b3c4d0000';

/** A checkout with a remote that has `main` and the branch `feat/one` of a ticket. */
function repository() {
  const git = (cwd: string, ...args: string[]) =>
    execFileSync('git', args, {
      cwd,
      encoding: 'utf8',
      stdio: ['ignore', 'pipe', 'pipe'],
    }).trim();
  const origin = join(root, 'origin.git');
  const checkout = join(root, 'checkout');
  git(root, 'init', '-q', '--bare', '-b', 'main', origin);
  git(root, 'clone', '-q', origin, checkout);
  git(checkout, 'config', 'user.email', 't@example.com');
  git(checkout, 'config', 'user.name', 't');
  const commit = (cwd: string, file: string) => {
    writeFileSync(join(cwd, file), `${file}\n`);
    git(cwd, 'add', file);
    git(cwd, 'commit', '-qm', file);
    return git(cwd, 'rev-parse', 'HEAD');
  };
  writeFileSync(join(checkout, '.gitignore'), '/.bakers-worktrees\n/build\n');
  git(checkout, 'add', '.');
  const main = commit(checkout, 'main.txt');
  git(checkout, 'push', '-q', 'origin', 'main');
  git(checkout, 'switch', '-qc', 'feat/one');
  const ticket = commit(checkout, 'ticket.txt');
  git(checkout, 'push', '-q', 'origin', 'feat/one');
  git(checkout, 'switch', '-q', 'main');
  // A commit of the person that only the checkout has.
  const own = commit(checkout, 'own.txt');
  return {
    git: (...args: string[]) => git(checkout, ...args),
    commit,
    origin,
    checkout,
    main,
    ticket,
    own,
    worktree: join(checkout, '.bakers-worktrees', BRANCH),
    workspace: new GitWorkspace({ root: checkout }),
    onOrigin: (branch: string) =>
      git(
        origin,
        'for-each-ref',
        '--format=%(objectname)',
        `refs/heads/${branch}`,
      ),
  };
}

/** Runs `command` each time origin is asked, before it answers. */
function whileAsked(r: ReturnType<typeof repository>, command: string) {
  const script = join(root, 'upload-pack.sh');
  writeFileSync(script, `#!/bin/sh\n${command}\nexec git-upload-pack "$@"\n`, {
    mode: 0o755,
  });
  r.git('config', 'remote.origin.uploadpack', script);
}

/** A claimed thread with its own worktree. */
function worktreeThread(
  thread: Record<string, unknown> = {},
  repo = repository(),
  config: Record<string, unknown> = {},
) {
  const s = setup(config, {
    checkout: repo.checkout,
    workspace: repo.workspace,
  });
  s.remote.threadSeeds.set(THREAD, {
    uuid: THREAD,
    title: 'Try a faster build',
    projectId: 'project-1',
    branchName: BRANCH,
    defaultBranch: 'main',
    labels: [],
    state: 'running',
    ...thread,
  });
  s.claimThread();
  const run = async () => {
    await s.conductor.start();
    await s.conductor.tick();
  };
  const end = async () => {
    const [r] = s.remote.threadRuns;
    if (r) r.state = 'cancelled';
    await s.conductor.tick();
    return s.remote.threadRuns[0];
  };
  const prompt = () => s.claude.launchCommand.mock.calls[0]?.[0] ?? '';
  return { ...s, repo, run, end, prompt };
}

/** The ticket a thread is about. */
const ticketOf = (
  ticket: Partial<NonNullable<Thread['ticket']>> = {},
): NonNullable<Thread['ticket']> => ({
  uuid: 'ticket-uuid',
  identifier: 'SHOP-1',
  title: 'New checkout',
  type: 'feature',
  state: 'plan',
  branchName: 'feat/one',
  baseBranch: 'main',
  children: [],
  ...ticket,
});

const readOnlyOf = (s: ReturnType<typeof setup>) =>
  s.claude.launchCommand.mock.calls[0]?.at(8);

describe('a thread about a ticket', () => {
  const children = [
    { identifier: 'SHOP-2', title: 'Pay by card', state: 'done' },
    { identifier: 'SHOP-3', title: 'Pay later', state: 'working' },
  ];
  const places = {
    checkout: { branchName: undefined },
    worktree: {},
    copy: { branchName: undefined, labels: ['runtime:box'] },
  };
  const promptIn = async (
    place: keyof typeof places,
    ticket: Thread['ticket'],
  ) => {
    const repo = repository();
    // A copy mounts it.
    mkdirSync(join(repo.checkout, '.bakers'));
    repo.commit(repo.checkout, '.bakers/config');
    const s = worktreeThread(
      { ...places[place], ticket },
      repo,
      place === 'copy'
        ? catalogOf({ box: recordingRuntime('box').plugin })
        : {},
    );
    await s.run();
    return s.prompt();
  };

  it.each([
    'checkout',
    'worktree',
    'copy',
  ] as const)('names the ticket, its children and its rules in the %s', async (place) => {
    const prompt = await promptIn(place, ticketOf({ type: 'epic', children }));
    expect(prompt).toContain('SHOP-1 "New checkout" (type epic, state plan)');
    expect(prompt).toContain('- SHOP-2 "Pay by card" (done)');
    expect(prompt).toContain('- SHOP-3 "Pay later" (working)');
    expect(prompt).toMatch(/bakers_ticket_read.* before you answer/);
    expect(prompt).toMatch(/becomes a child of SHOP-1/);
    expect(prompt).toContain("parent: ''");
    expect(prompt).toMatch(/runner refuses .*state of SHOP-1/);
    expect(prompt).not.toMatch(/no ticket/i);
  });

  it('speaks of no children and no default parent where there are none', async () => {
    const prompt = await promptIn('checkout', ticketOf());
    expect(prompt).toContain(
      'SHOP-1 "New checkout" (type feature, state plan)',
    );
    expect(prompt).not.toMatch(/child/i);
  });
});

describe('a thread without its own worktree', () => {
  it('starts its agent read-only', async () => {
    const s = setup();
    s.claimThread();
    await s.conductor.start();
    await s.conductor.tick();
    expect(readOnlyOf(s)).toBe(true);
    expect(s.claude.launchCommand.mock.calls[0]?.[0]).toMatch(
      /without write access/,
    );
  });
});

describe('a thread with its own worktree', () => {
  it('works on a new branch from the project default branch and leaves the checkout alone', async () => {
    const s = worktreeThread();
    await s.run();
    const { repo } = s;
    expect(s.threads.started).toMatchObject([
      {
        workspacePath: repo.worktree,
        env: { BAKERS_WORKTREE_PATH: repo.worktree },
      },
    ]);
    expect(readOnlyOf(s)).toBe(false);
    expect(repo.git('-C', repo.worktree, 'branch', '--show-current')).toBe(
      BRANCH,
    );
    expect(repo.git('rev-parse', BRANCH)).toBe(repo.main);
    expect(repo.git('rev-parse', 'HEAD')).toBe(repo.own);
    expect(repo.git('status', '--porcelain')).toBe('');
    expect(s.remote.threadRuns).toMatchObject([
      {
        state: 'running',
        worktreePath: repo.worktree,
        plugins: { executor: 'fake', runtime: 'host' },
      },
    ]);
    expect(s.hooks).toEqual([]);
  });

  it('runs an agent that has no read-only mode', async () => {
    const repo = repository();
    const grok = agentOf('grok', true, false);
    const s = setup(
      {},
      {
        checkout: repo.checkout,
        workspace: repo.workspace,
        agents: [grok.agent],
      },
    );
    s.remote.threadSeeds.set(THREAD, {
      uuid: THREAD,
      title: 'T',
      projectId: 'project-1',
      branchName: BRANCH,
      defaultBranch: 'main',
      labels: [],
      state: 'running',
    });
    s.claimThread();
    await s.conductor.start();
    await s.conductor.tick();
    expect(s.threads.started).toHaveLength(1);
  });

  it("starts from its ticket's branch, not in the ticket's worktree", async () => {
    const repo = repository();
    const ticketTree = join(repo.checkout, '.bakers-worktrees', 'feat/one');
    repo.git('worktree', 'add', '-q', ticketTree, 'feat/one');
    const s = worktreeThread(
      {
        ticket: ticketOf({ branchName: 'feat/one' }),
      },
      repo,
    );
    await s.run();
    expect(s.threads.started).toMatchObject([{ workspacePath: repo.worktree }]);
    expect(repo.git('rev-parse', BRANCH)).toBe(repo.ticket);
    expect(repo.git('-C', ticketTree, 'branch', '--show-current')).toBe(
      'feat/one',
    );
    expect(s.prompt()).toContain('parent SHOP-1');
  });

  it("starts a ticket's branch that is not on the remote yet at the ticket's base", async () => {
    const s = worktreeThread({
      ticket: ticketOf({ identifier: 'SHOP-2', branchName: 'feat/two' }),
    });
    await s.run();
    expect(s.repo.onOrigin('feat/two')).toBe(s.repo.main);
    expect(s.repo.git('rev-parse', BRANCH)).toBe(s.repo.main);
  });

  it('tells the agent where it may change, push and never merge', async () => {
    const s = worktreeThread();
    await s.run();
    const prompt = s.prompt();
    expect(prompt).toMatch(/commit only in this worktree/i);
    expect(prompt).toContain(`git push origin ${BRANCH}`);
    expect(prompt).toMatch(/never merge/i);
    expect(prompt).toMatch(/only through a ticket's pull request/);
    expect(prompt).toContain(`branch_name ${BRANCH}`);
    expect(prompt).not.toMatch(/without write access|parent /);
  });

  it.each([
    [
      'the base is missing',
      { defaultBranch: 'gone' },
      () => {},
      /base branch 'gone' does not exist/,
    ],
    [
      'the remote cannot be asked for the current base',
      {},
      (repo: ReturnType<typeof repository>) =>
        repo.git('remote', 'set-url', 'origin', join(root, 'nowhere')),
      /could not be fetched from origin/,
    ],
    [
      'its branch already exists',
      {},
      (repo: ReturnType<typeof repository>) => repo.git('branch', BRANCH),
      /already exists/,
    ],
    [
      'the worktree cannot be added',
      {},
      (repo: ReturnType<typeof repository>) =>
        writeFileSync(join(repo.checkout, '.bakers-worktrees'), 'in the way'),
      /worktree could not be created/,
    ],
  ])('ends with the reason and never runs in the checkout when %s', async (_name, thread, prepare, reason) => {
    const repo = repository();
    prepare(repo);
    const s = worktreeThread(thread, repo);
    await s.run();
    expect(s.threads.started).toEqual([]);
    expect(s.remote.threadRuns).toMatchObject([
      {
        state: 'failed',
        closed: true,
        errorLog: expect.stringMatching(reason),
      },
    ]);
  });

  it('ends when the workspace gives it no new worktree', async () => {
    const repo = repository();
    const s = worktreeThread(
      {},
      {
        ...repo,
        workspace: {
          ensure: async () => ({
            path: repo.checkout,
            instructions: null,
            created: false,
          }),
          remove: async () => 'removed',
        } as unknown as GitWorkspace,
      },
    );
    await s.run();
    expect(s.threads.started).toEqual([]);
    expect(s.remote.threadRuns).toMatchObject([{ state: 'failed' }]);
  });
});

/** herdr and Orca are simulated on the real repository; Git and origin are real. */
const workspaces: [
  string,
  (r: ReturnType<typeof repository>, worktreeDir?: string) => BbWorkspace,
][] = [
  [
    'git',
    (r, worktreeDir) =>
      worktreeDir
        ? new GitWorkspace({ root: r.checkout, worktreeDir })
        : r.workspace,
  ],
  [
    'herdr',
    (r, worktreeDir) =>
      new HerdrWorkspace({
        root: r.checkout,
        ...(worktreeDir ? { worktreeDir } : {}),
        execHerdr: async ([, command, ...args]) => {
          const value = (flag: string) => args[args.indexOf(flag) + 1] ?? '';
          const path = value('--path');
          if (command === 'list')
            return JSON.stringify({
              result: {
                worktrees: r
                  .git('worktree', 'list', '--porcelain')
                  .split('\n\n')
                  .map((entry) => ({
                    path: entry.match(/^worktree (.+)$/m)?.[1],
                    branch: entry.match(/^branch refs\/heads\/(.+)$/m)?.[1],
                    open_workspace_id: entry.match(/^worktree (.+)$/m)?.[1],
                  })),
              },
            });
          if (command === 'remove')
            return r.git('worktree', 'remove', '--force', value('--workspace'));
          if (command !== 'create') throw new Error(`no ${command} here`);
          const branch = value('--branch');
          r.git(
            ...['worktree', 'add', '-q', path],
            ...(r.git('branch', '--list', branch)
              ? [branch]
              : ['-b', branch, value('--base')]),
          );
          return JSON.stringify({ result: { worktree: { path } } });
        },
      }),
  ],
  [
    'Orca',
    (r, worktreeDir) =>
      new OrcaWorkspace({
        root: r.checkout,
        ...(worktreeDir ? { worktreeDir } : {}),
        execOrca: async (args) => {
          if (args[1] === 'rm')
            r.git(
              'worktree',
              'remove',
              '--force',
              `${args[3]}`.slice('path:'.length),
            );
          return args[0] === 'status' ? { runtime: { reachable: true } } : {};
        },
      }),
  ],
];

describe('the worktree of an ended thread', () => {
  const gone = (s: ReturnType<typeof worktreeThread>) => {
    expect(existsSync(s.repo.worktree)).toBe(false);
    expect(s.repo.git('branch', '--list', BRANCH)).toBe('');
  };

  it('is removed with its branch when nothing was changed', async () => {
    const s = worktreeThread();
    await s.run();
    // Ignored files are build output, not work.
    mkdirSync(join(s.repo.worktree, 'build'));
    writeFileSync(join(s.repo.worktree, 'build', 'out'), 'x');
    const run = await s.end();
    expect(run).toMatchObject({ closed: true });
    expect(run).not.toHaveProperty('worktreeKept');
    gone(s);
    expect(s.repo.git('rev-parse', 'HEAD')).toBe(s.repo.own);
  });

  it('is removed although its agent keeps a transcript in it', async () => {
    const s = worktreeThread();
    Object.assign(s.claude.agent.agent, { transcriptDir: '.bakers/chats' });
    await s.run();
    mkdirSync(join(s.repo.worktree, '.bakers', 'chats'), { recursive: true });
    writeFileSync(join(s.repo.worktree, '.bakers', 'chats', 'one.jsonl'), '{}');
    await s.end();
    gone(s);
  });

  it('is removed when every commit was pushed', async () => {
    const s = worktreeThread();
    await s.run();
    const tip = s.repo.commit(s.repo.worktree, 'work.txt');
    s.repo.git('-C', s.repo.worktree, 'push', '-q', 'origin', BRANCH);
    await s.end();
    gone(s);
    expect(s.repo.onOrigin(BRANCH)).toBe(tip);
  });

  it.each([
    [
      'has a changed file',
      (r: ReturnType<typeof repository>) =>
        writeFileSync(join(r.worktree, 'main.txt'), 'changed'),
      /uncommitted or untracked/,
    ],
    [
      'has an untracked file',
      (r: ReturnType<typeof repository>) => {
        r.git('config', 'status.showUntrackedFiles', 'no');
        writeFileSync(join(r.worktree, 'new.txt'), 'new');
      },
      /uncommitted or untracked/,
    ],
    [
      'has a commit that was not pushed',
      (r: ReturnType<typeof repository>) => r.commit(r.worktree, 'work.txt'),
      /not on the remote/,
    ],
    [
      'has a pushed commit whose branch was deleted on the remote',
      (r: ReturnType<typeof repository>) => {
        r.commit(r.worktree, 'work.txt');
        r.git('-C', r.worktree, 'push', '-q', 'origin', BRANCH);
        execFileSync('git', ['branch', '-qD', BRANCH], { cwd: r.origin });
      },
      /not on the remote/,
    ],
    [
      'left commits on its branch and stands on another',
      (r: ReturnType<typeof repository>) => {
        r.commit(r.worktree, 'work.txt');
        r.git('-C', r.worktree, 'switch', '-q', '--detach', 'origin/main');
      },
      /not on the remote/,
    ],
    [
      'has a pushed commit that names an unpushed one of a submodule',
      (r: ReturnType<typeof repository>) => {
        const sub = join(r.worktree, 'sub');
        r.git(
          ...['-C', r.worktree, '-c', 'protocol.file.allow=always'],
          ...['submodule', '--quiet', 'add', r.origin, 'sub'],
        );
        r.git('-C', sub, 'config', 'user.email', 't@example.com');
        r.git('-C', sub, 'config', 'user.name', 't');
        r.commit(sub, 'inner.txt');
        r.git('-C', r.worktree, 'add', '.');
        r.commit(r.worktree, 'work.txt');
        r.git('-C', r.worktree, 'push', '-q', 'origin', BRANCH);
      },
      /repository of its own/,
    ],
    [
      'has a repository in it that was committed as a link',
      (r: ReturnType<typeof repository>) => {
        const sub = join(r.worktree, 'sub');
        r.git('clone', '-q', r.origin, sub);
        r.git('-C', sub, 'config', 'user.email', 't@example.com');
        r.git('-C', sub, 'config', 'user.name', 't');
        r.commit(sub, 'inner.txt');
        r.git('-C', r.worktree, 'add', '.');
        r.commit(r.worktree, 'work.txt');
        r.git('-C', r.worktree, 'push', '-q', 'origin', BRANCH);
      },
      /repository of its own/,
    ],
    [
      'made a commit on no branch and went back to its branch',
      (r: ReturnType<typeof repository>) => {
        r.git('-C', r.worktree, 'switch', '-q', '--detach');
        r.commit(r.worktree, 'work.txt');
        r.git('-C', r.worktree, 'switch', '-q', BRANCH);
      },
      /not on the remote/,
    ],
    [
      'has a changed file that Git was told not to look at',
      (r: ReturnType<typeof repository>) => {
        r.git(
          ...['-C', r.worktree, 'update-index', '--skip-worktree', 'main.txt'],
        );
        writeFileSync(join(r.worktree, 'main.txt'), 'changed');
      },
      /told not to check/,
    ],
    [
      'has changes that a paused rebase set aside',
      (r: ReturnType<typeof repository>) => {
        r.commit(r.worktree, 'work.txt');
        r.git('-C', r.worktree, 'push', '-q', 'origin', BRANCH);
        writeFileSync(join(r.worktree, 'main.txt'), 'changed');
        r.git(
          ...['-C', r.worktree, '-c', 'sequence.editor=sed -i s/^pick/edit/'],
          ...['rebase', '-q', '-i', '--autostash', 'HEAD~1'],
        );
        expect(r.git('-C', r.worktree, 'status', '--porcelain')).toBe('');
      },
      /rebase or merge/,
    ],
    [
      'has changes that an unfinished merge set aside',
      (r: ReturnType<typeof repository>) => {
        r.commit(r.worktree, 'work.txt');
        r.git('-C', r.worktree, 'push', '-q', 'origin', BRANCH);
        writeFileSync(join(r.worktree, 'main.txt'), 'changed');
        r.git(
          ...['-C', r.worktree, 'merge', '-q', '--autostash', '--no-commit'],
          ...['-s', 'ours', 'origin/feat/one'],
        );
        expect(r.git('-C', r.worktree, 'status', '--porcelain')).toBe('');
      },
      /rebase or merge/,
    ],
    [
      'has a repository that was started in a folder of tracked files',
      (r: ReturnType<typeof repository>) => {
        const lib = join(r.worktree, 'lib', 'deep');
        mkdirSync(lib, { recursive: true });
        r.commit(r.worktree, 'lib/deep/a.txt');
        r.git('-C', r.worktree, 'push', '-q', 'origin', BRANCH);
        const inner = join(r.worktree, 'lib');
        r.git('init', '-q', inner);
        r.git('-C', inner, 'config', 'user.email', 't@example.com');
        r.git('-C', inner, 'config', 'user.name', 't');
        r.git('-C', inner, 'add', '.');
        r.git('-C', inner, 'commit', '-qm', 'inner');
        expect(r.git('-C', r.worktree, 'status', '--porcelain')).toBe('');
      },
      /repository of its own/,
    ],
    [
      'has a worktree with new files in an ignored folder',
      (r: ReturnType<typeof repository>) => {
        const inner = join(r.worktree, 'build', 'inner');
        r.git('-C', r.worktree, 'worktree', 'add', '-q', '--detach', inner);
        writeFileSync(join(inner, 'new.txt'), 'new');
        expect(r.git('-C', r.worktree, 'status', '--porcelain')).toBe('');
      },
      /another worktree/,
    ],
    [
      'is locked',
      (r: ReturnType<typeof repository>) =>
        r.git('worktree', 'lock', r.worktree),
      /locked/,
    ],
    [
      'has an unfinished merge that set nothing aside',
      (r: ReturnType<typeof repository>) => {
        r.git(
          ...['-C', r.worktree, 'merge', '-q', '--no-commit'],
          ...['-s', 'ours', 'origin/feat/one'],
        );
        expect(r.git('-C', r.worktree, 'status', '--porcelain')).toBe('');
      },
      /rebase or merge/,
    ],
    [
      'gets a file while the remote is asked',
      (r: ReturnType<typeof repository>) =>
        whileAsked(r, `echo new > '${join(r.worktree, 'new.txt')}'`),
      /uncommitted or untracked/,
    ],
    [
      'gets a commit while the remote is asked',
      (r: ReturnType<typeof repository>) =>
        whileAsked(
          r,
          `git -C '${r.worktree}' commit -q --allow-empty -m late >&2`,
        ),
      /not on the remote/,
    ],
    [
      'cannot ask the remote',
      (r: ReturnType<typeof repository>) =>
        r.git('remote', 'set-url', 'origin', join(root, 'nowhere')),
      /could not be checked/,
    ],
    [
      'lost its Git link, so Git would answer for the checkout',
      (r: ReturnType<typeof repository>) => {
        writeFileSync(join(r.worktree, 'new.txt'), 'new');
        rmSync(join(r.worktree, '.git'));
      },
      /not a worktree of its own/,
    ],
  ])('stays, with the reason, when it %s', async (_name, change, reason) => {
    const s = worktreeThread();
    await s.run();
    change(s.repo);
    expect(await s.end()).toMatchObject({
      closed: true,
      worktreePath: s.repo.worktree,
      worktreeKept: expect.stringMatching(reason),
    });
    expect(existsSync(s.repo.worktree)).toBe(true);
    expect(s.repo.git('branch', '--list', BRANCH)).not.toBe('');
  });

  it('stays, with its new path, when someone moved it', async () => {
    const s = worktreeThread();
    await s.run();
    const moved = join(root, 'moved');
    s.repo.git('worktree', 'move', s.repo.worktree, moved);
    expect(await s.end()).toMatchObject({
      closed: true,
      worktreePath: moved,
      worktreeKept: expect.stringMatching(/moved/),
    });
    expect(existsSync(moved)).toBe(true);
    expect(s.repo.git('branch', '--list', BRANCH)).not.toBe('');
  });

  it.each([
    [
      'was moved while it stood on no branch',
      (r: ReturnType<typeof repository>, to: string) => {
        r.git('-C', r.worktree, 'switch', '-q', '--detach');
        r.git('worktree', 'move', r.worktree, to);
      },
    ],
    [
      'was moved without Git, with a commit on no branch',
      (r: ReturnType<typeof repository>, to: string) => {
        r.git('-C', r.worktree, 'switch', '-q', '--detach');
        r.commit(r.worktree, 'work.txt');
        renameSync(r.worktree, to);
      },
    ],
    [
      'was moved during a rebase',
      (r: ReturnType<typeof repository>, to: string) => {
        r.commit(r.worktree, 'work.txt');
        r.git('-C', r.worktree, 'push', '-q', 'origin', BRANCH);
        r.git(
          ...['-C', r.worktree, '-c', 'sequence.editor=sed -i s/^pick/edit/'],
          ...['rebase', '-q', '-i', 'HEAD~1'],
        );
        r.git('worktree', 'move', r.worktree, to);
      },
    ],
  ])('leaves its branch, with the reason, when it %s', async (_name, move) => {
    const s = worktreeThread();
    await s.run();
    const moved = join(root, 'moved');
    move(s.repo, moved);
    expect(await s.end()).toMatchObject({
      closed: true,
      worktreePath: s.repo.worktree,
      worktreeKept: expect.stringMatching(/no longer there/),
    });
    expect(existsSync(join(moved, 'main.txt'))).toBe(true);
    expect(s.repo.git('branch', '--list', BRANCH)).not.toBe('');
    // Git would forget the moved worktree, and with it a commit on no branch.
    expect(
      s.repo.git('worktree', 'list', '--porcelain').split('\n\n').length,
    ).toBeGreaterThan(1);
  });

  it('is removed although the ticket of its thread is no longer readable', async () => {
    const s = worktreeThread();
    await s.run();
    s.remote.threads.get = () =>
      Promise.reject(new Error('the ticket of the thread is not readable'));
    expect(await s.end()).toMatchObject({ closed: true });
    gone(s);
  });

  it('stays when Git keeps no history that would show a commit made on no branch', async () => {
    const repo = repository();
    repo.git('config', 'core.logAllRefUpdates', 'false');
    const s = worktreeThread({}, repo);
    await s.run();
    expect(await s.end()).toMatchObject({
      worktreeKept: expect.stringMatching(/could not be checked/),
    });
    expect(existsSync(repo.worktree)).toBe(true);
  });

  it('is removed by a runner that was restarted before it recorded the path', async () => {
    const s = worktreeThread();
    await s.run();
    const [run] = s.remote.threadRuns;
    delete run?.worktreePath;
    await s.end();
    gone(s);
  });

  it('stays with path and reason when the terminal is gone and work is unsaved', async () => {
    const s = worktreeThread();
    await s.run();
    writeFileSync(join(s.repo.worktree, 'new.txt'), 'new');
    s.threads.executor.hasTerminal = async () => false;
    await s.conductor.tick();
    await s.conductor.tick();
    expect(s.remote.threadRuns).toMatchObject([
      {
        state: 'failed',
        closed: true,
        errorLog: 'its terminal is gone',
        worktreePath: s.repo.worktree,
        worktreeKept: expect.stringMatching(/uncommitted or untracked/),
      },
    ]);
    expect(existsSync(join(s.repo.worktree, 'new.txt'))).toBe(true);
  });

  it('is removed when the terminal is gone and nothing was changed', async () => {
    const s = worktreeThread();
    await s.run();
    s.threads.executor.hasTerminal = async () => false;
    await s.conductor.tick();
    await s.conductor.tick();
    expect(s.remote.threadRuns).toMatchObject([
      { state: 'failed', closed: true },
    ]);
    gone(s);
  });

  it('stays until its terminal is closed', async () => {
    const s = worktreeThread();
    await s.run();
    const { cleanupRun } = s.threads.executor;
    s.threads.executor.cleanupRun = () => Promise.reject(new Error('busy'));
    expect(await s.end()).toMatchObject({ closed: false });
    expect(existsSync(s.repo.worktree)).toBe(true);
    s.threads.executor.cleanupRun = cleanupRun;
    await s.conductor.tick();
    gone(s);
  });

  it('is removed when its agent could not be started', async () => {
    const s = worktreeThread();
    s.threads.executor.startRun = () => Promise.reject(new Error('no pane'));
    await s.run();
    expect(s.remote.threadRuns).toMatchObject([
      { state: 'failed', errorLog: expect.stringContaining('no pane') },
    ]);
    gone(s);
  });

  it('stays after a failed start until its terminal closes, then with path and reason', async () => {
    const s = worktreeThread();
    const { cleanupRun } = s.threads.executor;
    s.threads.executor.startRun = async () => {
      writeFileSync(join(s.repo.worktree, 'new.txt'), 'new');
      s.threads.executor.cleanupRun = () => Promise.reject(new Error('busy'));
      throw new Error('no pane');
    };
    await s.run();
    const [run] = s.remote.threadRuns;
    expect(run).toMatchObject({ state: 'failed', closed: false });
    expect(run).not.toHaveProperty('worktreeKept');
    s.threads.executor.cleanupRun = cleanupRun;
    await s.conductor.tick();
    expect(run).toMatchObject({
      closed: true,
      errorLog: expect.stringContaining('no pane'),
      worktreePath: s.repo.worktree,
      worktreeKept: expect.stringMatching(/uncommitted or untracked/),
    });
    expect(existsSync(s.repo.worktree)).toBe(true);
  });

  it.each([
    ['its terminal closes', false],
    ['its terminal does not close at first', true],
  ])("is someone else's when the branch was there before, and stays when %s", async (_name, stuck) => {
    const repo = repository();
    const other = join(root, 'other');
    repo.git('worktree', 'add', '-q', '-b', BRANCH, other, 'origin/main');
    const s = worktreeThread({}, repo);
    const { cleanupRun } = s.threads.executor;
    if (stuck)
      s.threads.executor.cleanupRun = () => Promise.reject(new Error('busy'));
    await s.run();
    const [run] = s.remote.threadRuns;
    expect(run).toMatchObject({ state: 'failed', closed: !stuck });
    s.threads.executor.cleanupRun = cleanupRun;
    await s.conductor.tick();
    expect(run).toMatchObject({
      closed: true,
      errorLog: expect.stringContaining('already exists'),
    });
    expect(run).not.toHaveProperty('worktreeKept');
    expect(existsSync(other)).toBe(true);
    expect(repo.git('rev-parse', BRANCH)).toBe(repo.main);
  });

  it("is someone else's also for a second cleanup that was queued meanwhile", async () => {
    const repo = repository();
    const other = join(root, 'other');
    repo.git('worktree', 'add', '-q', '-b', BRANCH, other, 'origin/main');
    mkdirSync(join(other, 'build'));
    writeFileSync(join(other, 'build', 'out'), 'x');
    const s = worktreeThread({}, repo);
    const { cleanupRun } = s.threads.executor;
    s.threads.executor.cleanupRun = async (...args) => {
      s.threads.executor.cleanupRun = cleanupRun;
      await cleanupRun?.(...args);
      await s.conductor.produce();
    };
    await s.run();
    await s.conductor.tick();
    expect(s.threads.ended).toHaveLength(2);
    expect(s.remote.threadRuns).toMatchObject([
      { state: 'failed', closed: true },
    ]);
    expect(existsSync(join(other, 'build', 'out'))).toBe(true);
    expect(repo.git('rev-parse', BRANCH)).toBe(repo.main);
  });

  /** Someone else makes a worktree on the thread's branch when origin is asked for the nth time. */
  function takenAtRequest(repo: ReturnType<typeof repository>, nth: number) {
    const other = join(root, 'other');
    const asked = join(root, 'asked');
    whileAsked(
      repo,
      `echo >>'${asked}'; [ "$(wc -l <'${asked}')" -eq ${nth} ] && env -u GIT_DIR git -C '${repo.checkout}' worktree add -b ${BRANCH} '${other}' ${repo.main} >/dev/null 2>&1 && mkdir '${other}/build' && echo x >'${other}/build/out' && touch '${root}/taken'`,
    );
    return other;
  }

  it.each(
    workspaces,
  )("is someone else's also when the branch appeared during the runner's fetch, with %s", async (_name, workspaceOf) => {
    const repo = repository();
    const other = takenAtRequest(repo, 1);
    const s = worktreeThread(
      {},
      { ...repo, workspace: workspaceOf(repo) as GitWorkspace },
    );
    await s.run();
    await s.conductor.tick();
    expect(existsSync(join(other, 'build', 'out'))).toBe(true);
    expect(s.remote.threadRuns).toMatchObject([
      {
        state: 'failed',
        closed: true,
        errorLog: expect.stringContaining('already exists'),
      },
    ]);
    expect(repo.git('rev-parse', BRANCH)).toBe(repo.main);
  });

  it.each(
    workspaces,
  )('leaves nobody else the branch once the workspace makes it, with %s', async (_name, workspaceOf) => {
    const repo = repository();
    // The runner asks origin twice; from then on it is the workspace.
    takenAtRequest(repo, 3);
    const s = worktreeThread(
      {},
      { ...repo, workspace: workspaceOf(repo) as GitWorkspace },
    );
    await s.run();
    await s.conductor.tick();
    expect(existsSync(join(root, 'taken'))).toBe(false);
    expect(s.remote.threadRuns).toMatchObject([{ state: 'running' }]);
    expect(s.threads.started).toMatchObject([{ workspacePath: repo.worktree }]);
    expect(repo.git('-C', repo.worktree, 'branch', '--show-current')).toBe(
      BRANCH,
    );
  });

  it("is someone else's also when the branch was checked out before the workspace came to it", async () => {
    const repo = repository();
    const { workspace } = repo;
    const other = join(root, 'other');
    repo.workspace = {
      ensure: (...args: Parameters<GitWorkspace['ensure']>) => {
        repo.git('worktree', 'add', '-q', other, BRANCH);
        return workspace.ensure(...args);
      },
      remove: workspace.remove.bind(workspace),
    } as unknown as GitWorkspace;
    const s = worktreeThread({}, repo);
    await s.run();
    await s.conductor.tick();
    expect(s.remote.threadRuns).toMatchObject([
      {
        state: 'failed',
        closed: true,
        errorLog: expect.stringContaining('gave no new worktree'),
      },
    ]);
    expect(existsSync(other)).toBe(true);
  });

  it('is not reported as kept when only closing the run failed, also without the remote', async () => {
    const s = worktreeThread();
    s.threads.executor.startRun = () => Promise.reject(new Error('no pane'));
    const { closeRun } = s.remote.threads;
    s.remote.threads.closeRun = () => Promise.reject(new Error('502'));
    await s.run();
    gone(s);
    const [run] = s.remote.threadRuns;
    expect(run).toMatchObject({ state: 'failed', closed: false });
    s.repo.git('remote', 'set-url', 'origin', join(root, 'nowhere'));
    s.remote.threads.closeRun = closeRun;
    await s.conductor.tick();
    expect(run).toMatchObject({ state: 'failed', closed: true });
    expect(run).not.toHaveProperty('worktreeKept');
  });

  it.each([
    ['is removed when nothing is in it', () => {}, undefined],
    [
      'stays, with path and reason, when it holds work',
      (r: ReturnType<typeof repository>) =>
        writeFileSync(join(r.worktree, 'new.txt'), 'new'),
      /uncommitted or untracked/,
    ],
  ])('%s after a start whose path could not be recorded', async (_name, change, reason) => {
    const s = worktreeThread();
    s.remote.threads.saveWorktree = async () => {
      change(s.repo);
      throw new Error('502 from the server');
    };
    await s.run();
    const [run] = s.remote.threadRuns;
    expect(run).toMatchObject({
      state: 'failed',
      closed: true,
      errorLog: expect.stringContaining('502'),
    });
    if (reason)
      expect(run).toMatchObject({
        worktreePath: s.repo.worktree,
        worktreeKept: expect.stringMatching(reason),
      });
    else gone(s);
  });

  it('stays, with path and reason, when its creation failed halfway and the remote is gone', async () => {
    const repo = repository();
    const { workspace } = repo;
    const s = worktreeThread(
      {},
      {
        ...repo,
        workspace: {
          ensure: async (...args: Parameters<GitWorkspace['ensure']>) => {
            await workspace.ensure(...args);
            repo.git('remote', 'set-url', 'origin', join(root, 'nowhere'));
            throw new Error('no space for the pane');
          },
          remove: workspace.remove.bind(workspace),
        } as unknown as GitWorkspace,
      },
    );
    await s.run();
    expect(s.remote.threadRuns).toMatchObject([
      {
        state: 'failed',
        closed: true,
        errorLog: expect.stringContaining('no space for the pane'),
        worktreePath: repo.worktree,
        worktreeKept: expect.stringMatching(/could not be checked/),
      },
    ]);
    expect(existsSync(repo.worktree)).toBe(true);
  });
});

describe("a ticket on a thread's branch", () => {
  /** The thread's work as a ticket that is claimed, or closed, on this runner. */
  const ticketOn = (
    s: ReturnType<typeof setup>,
    extra: Record<string, unknown> = {},
  ) => {
    s.remote.tickets[TICKET] = {
      identifier: 'SHOP-3',
      title: 'Faster build',
      state: 'working',
      branchName: BRANCH,
      baseBranch: 'main',
      ...extra,
    };
  };
  const claimTicket = (s: ReturnType<typeof setup>) =>
    s.remote.queue.push({
      runUuid: 'run-t',
      runId: 9,
      ticketUuid: TICKET,
      stateAtStart: 'working',
      handler: 'working',
    });

  it('goes on with the pushed commits after the worktree is gone', async () => {
    const s = worktreeThread();
    await s.run();
    const tip = s.repo.commit(s.repo.worktree, 'work.txt');
    s.repo.git('-C', s.repo.worktree, 'push', '-q', 'origin', BRANCH);
    await s.end();
    ticketOn(s);
    claimTicket(s);
    await s.conductor.tick();
    expect(s.tickets.started).toMatchObject([
      { workspacePath: s.repo.worktree },
    ]);
    expect(s.repo.git('-C', s.repo.worktree, 'rev-parse', 'HEAD')).toBe(tip);
  });

  it('fails instead of starting without them when the remote cannot be asked', async () => {
    const s = worktreeThread();
    await s.run();
    await s.end();
    s.repo.git('remote', 'set-url', 'origin', join(root, 'nowhere'));
    ticketOn(s);
    claimTicket(s);
    await s.conductor.tick();
    expect(s.tickets.started).toEqual([]);
    expect(JSON.stringify(s.remote.calls.markFailed)).toContain(BRANCH);
  });

  it('works in a kept worktree with its uncommitted files', async () => {
    const s = worktreeThread();
    await s.run();
    writeFileSync(join(s.repo.worktree, 'new.txt'), 'draft');
    await s.end();
    ticketOn(s);
    claimTicket(s);
    await s.conductor.tick();
    expect(s.tickets.started).toMatchObject([
      { workspacePath: s.repo.worktree },
    ]);
    expect(readFileSync(join(s.repo.worktree, 'new.txt'), 'utf8')).toBe(
      'draft',
    );
  });

  it('keeps them too when its run is isolated in a clone', async () => {
    const s = worktreeThread();
    await s.run();
    writeFileSync(join(s.repo.worktree, 'new.txt'), 'draft');
    s.repo.git('-C', s.repo.worktree, 'commit', '--allow-empty', '-qm', 'more');
    const tip = s.repo.git('rev-parse', BRANCH);
    await s.end();
    const ws = await s.repo.workspace.ensure('SHOP-3', BRANCH, 'origin/main', {
      clone: true,
    });
    expect(ws.path).toBe(s.repo.worktree);
    expect(ws.clone?.expected).toBe(tip);
    expect(readFileSync(join(ws.path, 'new.txt'), 'utf8')).toBe('draft');
  });

  /** A thread that ended with `change` in its worktree, then a run of its ticket in a sandbox. */
  const isolatedAfter = async (
    change: (r: ReturnType<typeof repository>) => void,
  ) => {
    const s = worktreeThread(
      {},
      repository(),
      catalogOf({ vm: recordingRuntime('vm').plugin }),
    );
    await s.run();
    change(s.repo);
    // The launch in a sandbox expects it, as every initialized project has it.
    mkdirSync(join(s.repo.worktree, '.bakers'));
    expect(await s.end()).toHaveProperty('worktreeKept');
    ticketOn(s);
    claimTicket(s);
    await s.conductor.tick();
    return s;
  };

  it('takes an amended commit and uncommitted files into the clone of its isolated run', async () => {
    const s = await isolatedAfter((r) => {
      r.commit(r.worktree, 'work.txt');
      r.git('-C', r.worktree, 'commit', '-q', '--amend', '-m', 'better');
      writeFileSync(join(r.worktree, 'new.txt'), 'draft');
    });
    expect(s.tickets.started).toMatchObject([
      { workspacePath: s.repo.worktree },
    ]);
    expect(loadRunClone(s.repo.worktree)).toBeDefined();
    expect(readFileSync(join(s.repo.worktree, 'new.txt'), 'utf8')).toBe(
      'draft',
    );
  });

  it.each([
    [
      'changes that a paused rebase set aside',
      (r: ReturnType<typeof repository>) => {
        r.commit(r.worktree, 'work.txt');
        writeFileSync(join(r.worktree, 'main.txt'), 'changed');
        r.git(
          ...['-C', r.worktree, '-c', 'sequence.editor=sed -i s/^pick/edit/'],
          ...['rebase', '-q', '-i', '--autostash', 'HEAD~1'],
        );
      },
      /unfinished rebase or merge/,
      (r: ReturnType<typeof repository>) => {
        r.git('-C', r.worktree, 'rebase', '--continue');
        expect(readFileSync(join(r.worktree, 'main.txt'), 'utf8')).toBe(
          'changed',
        );
      },
    ],
    [
      'a commit on no branch',
      (r: ReturnType<typeof repository>) => {
        r.git('-C', r.worktree, 'switch', '-q', '--detach');
        r.commit(r.worktree, 'work.txt');
      },
      /commits that are on no branch/,
      (r: ReturnType<typeof repository>) =>
        expect(
          r.git('-C', r.worktree, 'log', '-1', '--format=%s', 'HEAD'),
        ).toBe('work.txt'),
    ],
    [
      'a commit on no branch that it left again',
      (r: ReturnType<typeof repository>) => {
        r.git('-C', r.worktree, 'switch', '-q', '--detach');
        r.commit(r.worktree, 'work.txt');
        r.git('-C', r.worktree, 'switch', '-q', BRANCH);
      },
      /commits that are on no branch/,
      (r: ReturnType<typeof repository>) =>
        expect(
          r.git('-C', r.worktree, 'log', '-1', '--format=%s', 'HEAD@{1}'),
        ).toBe('work.txt'),
    ],
    [
      'a file that was staged and then deleted',
      (r: ReturnType<typeof repository>) => {
        writeFileSync(join(r.worktree, 'new.txt'), 'staged');
        r.git('-C', r.worktree, 'add', 'new.txt');
        rmSync(join(r.worktree, 'new.txt'));
      },
      /staged/,
      (r: ReturnType<typeof repository>) =>
        expect(r.git('-C', r.worktree, 'show', ':new.txt')).toBe('staged'),
    ],
    [
      'the staged version of a file that was edited again',
      (r: ReturnType<typeof repository>) => {
        writeFileSync(join(r.worktree, 'main.txt'), 'staged');
        r.git('-C', r.worktree, 'add', 'main.txt');
        writeFileSync(join(r.worktree, 'main.txt'), 'edited');
      },
      /staged/,
      (r: ReturnType<typeof repository>) =>
        expect(r.git('-C', r.worktree, 'show', ':main.txt')).toBe('staged'),
    ],
    ...['--skip-worktree', '--assume-unchanged'].map(
      (flag) =>
        [
          `a staged file that was deleted and marked ${flag}`,
          (r: ReturnType<typeof repository>) => {
            writeFileSync(join(r.worktree, 'main.txt'), 'staged');
            r.git('-C', r.worktree, 'add', 'main.txt');
            r.git('-C', r.worktree, 'update-index', flag, 'main.txt');
            rmSync(join(r.worktree, 'main.txt'));
          },
          /staged/,
          (r: ReturnType<typeof repository>) =>
            expect(r.git('-C', r.worktree, 'show', ':main.txt')).toBe('staged'),
        ] as const,
    ),
    [
      'what a worktree without a history of its commits may hold',
      (r: ReturnType<typeof repository>) => {
        // Without the first Git answers with the second.
        for (const [cwd, log] of [
          [r.worktree, 'logs/HEAD'],
          [r.checkout, `logs/refs/heads/${BRANCH}`],
        ] as const)
          rmSync(
            join(r.git('-C', cwd, 'rev-parse', '--absolute-git-dir'), log),
          );
      },
      /keeps no history.*run the ticket on the host/,
      (r: ReturnType<typeof repository>) =>
        expect(existsSync(join(r.worktree, 'main.txt'))).toBe(true),
    ],
    [
      'the files of a branch that was deleted',
      (r: ReturnType<typeof repository>) =>
        r.git('update-ref', '-d', `refs/heads/${BRANCH}`),
      /could not be checked.*run the ticket on the host/,
      (r: ReturnType<typeof repository>) =>
        expect(existsSync(join(r.worktree, 'main.txt'))).toBe(true),
    ],
  ])('fails its isolated run, with path and reason, instead of losing %s', async (_name, change, reason, intact) => {
    const s = await isolatedAfter(change);
    expect(s.tickets.started).toEqual([]);
    const failed = JSON.stringify(s.remote.calls.markFailed);
    expect(failed).toContain(s.repo.worktree);
    expect(failed).toMatch(reason);
    intact(s.repo);
  });

  it('is not cleaned up while the thread is open', async () => {
    const s = worktreeThread();
    await s.run();
    ticketOn(s, { state: 'cancelled', closed: true });
    await s.conductor.reap();
    expect(existsSync(s.repo.worktree)).toBe(true);
    expect(s.remote.tickets[TICKET]?.cleanedUp).toBeFalsy();
  });

  it('leaves a kept worktree alone when it never ran', async () => {
    const s = worktreeThread();
    await s.run();
    writeFileSync(join(s.repo.worktree, 'new.txt'), 'draft');
    await s.end();
    ticketOn(s, { state: 'cancelled', closed: true });
    await s.conductor.reap();
    expect(existsSync(join(s.repo.worktree, 'new.txt'))).toBe(true);
    expect(s.remote.tickets[TICKET]?.cleanedUp).toBe(true);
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
    const [run] = s.remote.threadRuns;
    expect(run).toMatchObject({ state: 'cancelled', closed: true });
    expect(run).not.toHaveProperty('errorLog');
  });
});

describe('a thread whose start failed', () => {
  /** Its terminal opens, then what is passed happens, and the start ends with an error. */
  function failing(meanwhile: (s: ReturnType<typeof setup>) => void) {
    const s = setup();
    const { startRun } = s.threads.executor;
    s.threads.executor.startRun = async (input) => {
      await startRun(input);
      meanwhile(s);
      throw new Error('the agent did not start');
    };
    return s;
  }
  const busy = async () => {
    throw new Error('the terminal program does not answer');
  };
  const failed = {
    state: 'failed',
    errorLog: expect.stringContaining('the agent did not start'),
  };

  it('has its terminal closed, also when the start command itself failed', async () => {
    const s = failing(() => {});
    await dispatch(s);
    // Once before the launch, once for the terminal it had opened.
    expect(s.threads.ended).toEqual([
      [THREAD, 7],
      [THREAD, 7],
    ]);
    expect(s.remote.threadRuns).toMatchObject([{ ...failed, closed: true }]);
  });

  it('shows its reason at once, but keeps its run open until its terminal is closed', async () => {
    const s = failing(({ threads }) => {
      threads.executor.cleanupRun = busy;
    });
    const { cleanupRun } = s.threads.executor;
    await dispatch(s);
    await s.conductor.tick();
    expect(s.remote.threadRuns).toMatchObject([{ ...failed, closed: false }]);
    s.threads.executor.cleanupRun = cleanupRun;
    await s.conductor.tick();
    expect(s.remote.threadRuns).toMatchObject([{ ...failed, closed: true }]);
  });

  it('is cleaned up by a runner that was restarted meanwhile', async () => {
    const first = failing(({ threads }) => {
      threads.executor.cleanupRun = busy;
    });
    await dispatch(first);
    const s = setup();
    s.remote.threadRuns.push(...first.remote.threadRuns);
    await s.conductor.start();
    await s.conductor.tick();
    expect(s.threads.ended).toEqual([[THREAD, 7]]);
    expect(s.remote.threadRuns).toMatchObject([{ ...failed, closed: true }]);
  });

  it.each([
    ['its terminal closes', false],
    ['its terminal does not close at first', true],
  ])('stays ended, without a reason, when its owner ended it meanwhile and %s', async (_name, stuck) => {
    const s = failing(({ remote, threads }) => {
      const [run] = remote.threadRuns;
      if (run) run.state = 'cancelled';
      if (stuck) threads.executor.cleanupRun = busy;
    });
    const { cleanupRun } = s.threads.executor;
    await dispatch(s);
    const [run] = s.remote.threadRuns;
    expect(run).toMatchObject({ state: 'cancelled', closed: !stuck });
    s.threads.executor.cleanupRun = cleanupRun;
    await s.conductor.tick();
    expect(run).toMatchObject({ state: 'cancelled', closed: true });
    expect(run).not.toHaveProperty('errorLog');
  });

  it('shows its reason also when its run cannot be read right after the failure', async () => {
    const s = failing(({ remote }) => {
      vi.spyOn(remote.threads, 'openRuns').mockRejectedValueOnce(
        new Error('502'),
      );
    });
    await dispatch(s);
    expect(s.remote.threadRuns).toMatchObject([{ ...failed, closed: true }]);
  });

  it('is closed although it became unreadable before anything was started', async () => {
    const s = setup();
    const unreadable = () => Promise.reject(new Error('not readable'));
    s.remote.threads.get = unreadable;
    s.remote.threads.placeOf = unreadable;
    await dispatch(s);
    expect(s.remote.threadRuns).toMatchObject([
      {
        state: 'failed',
        closed: true,
        errorLog: expect.stringContaining('not readable'),
      },
    ]);
  });

  it('has its terminal closed but its run left open when the failure cannot be written', async () => {
    const s = failing(() => {});
    s.remote.threads.markFailed = () => Promise.reject(new Error('502'));
    await dispatch(s);
    expect(s.threads.ended).toHaveLength(2);
    expect(s.remote.threadRuns).toMatchObject([
      { state: 'claimed', closed: false },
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
    expect(vi.mocked(startToolServer).mock.lastCall?.[0].openRuns).toEqual([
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
    expect(s.claude.launchCommand.mock.calls[0]?.at(7)).toBe(false);
    // Trying things out is what the copy is for.
    expect(readOnlyOf(s)).toBe(false);
  });

  it('runs an agent that has no read-only mode', async () => {
    const box = recordingRuntime('box');
    const s = setup(catalogOf({ vm: isolating, box: box.plugin }), {
      agents: [agentOf('plain', true, false).agent],
      labels: ['runtime:box'],
    });
    await dispatch(s);
    expect(s.threads.started).toMatchObject([{ workspacePath: copy() }]);
  });

  it('is removed also when the thread can no longer be read', async () => {
    const box = recordingRuntime('box');
    const s = boxed(box);
    await dispatch(s);
    s.remote.threads.placeOf = () => Promise.reject(new Error('403'));
    const [run] = s.remote.threadRuns;
    if (run) run.state = 'cancelled';
    await s.conductor.tick();
    expect(run).toMatchObject({ closed: true });
    nothingLeft();
  });

  it('tells the agent that its changes are lost', async () => {
    const s = boxed(recordingRuntime('box'));
    await dispatch(s);
    const prompt = s.claude.launchCommand.mock.calls[0]?.[0] ?? '';
    expect(prompt).toMatch(/copy/);
    expect(prompt).toMatch(/lost when the thread ends/);
    expect(prompt).not.toMatch(/project's own checkout/);
  });

  it('has tools that know it is isolated', async () => {
    const issued = issuedTokens();
    const s = setup(
      {
        ...catalogOf({ box: recordingRuntime('box').plugin }),
        tools: { list: () => [] },
      },
      { labels: ['runtime:box'] },
    );
    await s.conductor.startTools();
    await dispatch(s);
    expect(issued.mock.lastCall).toEqual(
      boundTo({ uuid: THREAD, isolated: true }),
    );
  });

  it('gives the context after what the agent is told about its copy', async () => {
    const s = boxed(recordingRuntime('box'));
    const seed = s.remote.threadSeeds.get(THREAD) as Thread;
    s.remote.threadSeeds.set(THREAD, { ...seed, context: 'Settled: a' });
    await dispatch(s);
    const prompt = s.claude.launchCommand.mock.calls[0]?.[0] ?? '';
    expect(prompt).toMatch(/lost when the thread ends/);
    expect(prompt.endsWith('Settled: a')).toBe(true);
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

describe('a runtime label of a thread with its own worktree', () => {
  const labelled = (label: string) => {
    const box = recordingRuntime('box');
    const s = worktreeThread(
      { labels: [label] },
      repository(),
      catalogOf(
        { system: hostRuntime, box: box.plugin },
        { closed: { '*': 'box' } },
      ),
    );
    return { ...s, box };
  };

  it.each([
    'runtime:box',
    'runtime:closed',
  ])('ends the thread with the reason and leaves nothing when %s isolates', async (label) => {
    const s = labelled(label);
    await s.run();
    expect(s.remote.threadRuns).toMatchObject([
      {
        state: 'failed',
        closed: true,
        errorLog: expect.stringMatching(/'box' isolates.*own worktree/),
      },
    ]);
    expect(s.remote.threadRuns[0]).not.toHaveProperty('worktreeKept');
    expect(s.threads.started).toEqual([]);
    expect(s.box.launches).toEqual([]);
    expect(existsSync(s.repo.worktree)).toBe(false);
    expect(s.repo.git('branch', '--list', BRANCH)).toBe('');
    expect(existsSync(join(root, 'cache/bakers/threads'))).toBe(false);
  });

  it('keeps the worktree when it names the host', async () => {
    const s = labelled('runtime:system');
    await s.run();
    expect(s.threads.started).toMatchObject([
      { workspacePath: s.repo.worktree },
    ]);
  });
});

it("a thread with its own worktree gets it on the host although the machine's default route isolates", async () => {
  const box = recordingRuntime('box');
  const s = worktreeThread(
    {},
    repository(),
    catalogOf({ box: box.plugin }, { default: { '*': 'box' } }),
  );
  await s.run();
  expect(s.threads.started).toMatchObject([{ workspacePath: s.repo.worktree }]);
  expect(box.launches).toEqual([]);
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

describe('the place of a thread', () => {
  /** A thread about SHOP-1, whose branch may have a worktree, with an executor that places threads. */
  function ticketThread(
    opts: {
      tree?: 'host' | 'clone' | 'none';
      thread?: Record<string, unknown>;
      config?: Record<string, unknown>;
    } = {},
  ) {
    const repo = repository();
    mkdirSync(join(repo.checkout, '.bakers'));
    repo.commit(repo.checkout, '.bakers/config');
    const tree = join(repo.checkout, '.bakers-worktrees', 'feat/one');
    if ((opts.tree ?? 'host') === 'host')
      repo.git('worktree', 'add', '-q', tree, 'feat/one');
    const s = worktreeThread(
      {
        branchName: undefined,
        ticket: ticketOf({ uuid: TICKET }),
        ...opts.thread,
      },
      repo,
      opts.config,
    );
    s.threads.executor.capabilities = () => ({
      persistent: true,
      placesThreads: true,
    });
    s.remote.tickets[TICKET] = {
      identifier: 'SHOP-1',
      title: 'New checkout',
      state: 'working',
      branchName: 'feat/one',
      baseBranch: 'main',
    };
    const run = async () => {
      if (opts.tree === 'clone') {
        const { clone } = await repo.workspace.ensure(
          'SHOP-1',
          'feat/one',
          'origin/main',
          { clone: true },
        );
        if (!clone) throw new Error('no clone');
        registerRunCloneWorktree(clone);
      }
      await s.run();
    };
    const started = () => s.threads.started[0] as SpawnThreadInput;
    /** Closes the ticket, whose last run worked in the worktree. */
    const close = () => {
      Object.assign(s.remote.tickets[TICKET] ?? {}, {
        state: 'cancelled',
        closed: true,
      });
      const { remote } = s;
      const unclean = remote.fetchUncleanedTickets.bind(remote);
      remote.fetchUncleanedTickets = async (id) =>
        (await unclean(id)).map((t) => ({ ...t, worktreePath: tree }));
    };
    return { ...s, run, tree, started, close };
  }

  it("is its ticket's worktree on the host, where the agent only reads", async () => {
    const s = ticketThread();
    await s.run();
    expect(s.started()).toMatchObject({
      workspacePath: s.tree,
      worktree: { path: s.tree, branch: 'feat/one', own: false },
    });
    expect(readOnlyOf(s)).toBe(true);
    expect(s.prompt()).toMatch(/worktree of the ticket SHOP-1/);
    expect(s.prompt()).toMatch(/without write access/);
    expect(s.prompt()).not.toMatch(/project's own checkout/);
  });

  it("is a sandboxed ticket's worktree, but the agent starts in the checkout", async () => {
    const s = ticketThread({ tree: 'clone' });
    await s.run();
    expect(s.started()).toMatchObject({
      workspacePath: s.repo.checkout,
      worktree: { path: s.tree, own: false },
    });
    expect(readOnlyOf(s)).toBe(true);
    expect(s.prompt()).toContain(s.tree);
    expect(s.prompt()).toMatch(/project's own checkout/);
  });

  it("is its ticket's worktree also for a thread in a sandbox copy", async () => {
    const s = ticketThread({
      thread: { labels: ['runtime:box'] },
      config: catalogOf({ box: recordingRuntime('box').plugin }),
    });
    await s.run();
    expect(s.started()).toMatchObject({
      workspacePath: join(root, 'cache/bakers/threads/thread-1a2b3c4d'),
      worktree: { path: s.tree, own: false },
    });
  });

  it('is its own worktree, also about a ticket', async () => {
    const s = ticketThread({ thread: { branchName: BRANCH } });
    await s.run();
    expect(s.started()).toMatchObject({
      workspacePath: s.repo.worktree,
      worktree: { path: s.repo.worktree, branch: BRANCH, own: true },
    });
  });

  it('is the checkout when its ticket has no worktree here, and none is created', async () => {
    const s = ticketThread({ tree: 'none' });
    await s.run();
    expect(s.started().workspacePath).toBe(s.repo.checkout);
    expect(s.started()).not.toHaveProperty('worktree');
    expect(existsSync(s.tree)).toBe(false);
  });

  it("is the checkout when the ticket's branch is checked out there", async () => {
    const s = ticketThread({ tree: 'none' });
    s.repo.git('switch', '-q', 'feat/one');
    await s.run();
    expect(s.started()).not.toHaveProperty('worktree');
  });

  it('is the checkout with an executor that does not place threads', async () => {
    const s = ticketThread();
    s.threads.executor.capabilities = () => ({ persistent: true });
    await s.run();
    expect(s.started().workspacePath).toBe(s.repo.checkout);
    expect(s.started()).not.toHaveProperty('worktree');
  });

  it('is never the worktree of another open thread, which goes when that one ends', async () => {
    const s = ticketThread({ tree: 'none' });
    const other = 'thread/ffffffffffff';
    const tree = join(s.repo.checkout, '.bakers-worktrees', other);
    s.repo.git('worktree', 'add', '-q', '-b', other, tree);
    s.remote.threadSeeds.set('other', {
      uuid: 'other',
      title: 'Other',
      labels: [],
      state: 'running',
      branchName: other,
    });
    s.remote.threadRuns.push({
      runUuid: 'run-o',
      runId: 8,
      threadUuid: 'other',
      state: 'running',
      closed: false,
    });
    const seed = s.remote.threadSeeds.get(THREAD);
    if (seed) seed.ticket = ticketOf({ uuid: TICKET, branchName: other });
    await s.run();
    expect(s.started()).not.toHaveProperty('worktree');
  });

  it("leaves the runtime of its ticket's worktree alone, at its start and end", async () => {
    const traits = new Map<string, unknown>();
    const commands = new Map<string, unknown>();
    const s = ticketThread({
      config: { runtime_isolation: traits, runtime_env_command: commands },
    });
    traits.set(s.tree, 'of the ticket');
    commands.set(s.tree, 'of the ticket');
    const untouched = () => {
      expect(traits.get(s.tree)).toBe('of the ticket');
      expect(commands.get(s.tree)).toBe('of the ticket');
    };
    await s.run();
    untouched();
    expect(await s.end()).toMatchObject({ closed: true });
    untouched();
    expect(existsSync(s.tree)).toBe(true);
  });

  it("keeps a closed ticket's worktree until the thread ends, then cleans up once", async () => {
    const s = ticketThread();
    await s.run();
    s.close();
    await s.conductor.reap();
    await s.conductor.reap();
    expect(existsSync(s.tree)).toBe(true);
    expect(s.hooks).toEqual([]);
    expect(s.remote.tickets[TICKET]?.cleanedUp).toBeFalsy();
    await s.end();
    await s.conductor.reap();
    expect(existsSync(s.tree)).toBe(false);
    expect(s.hooks).toEqual(['after_done']);
    expect(s.remote.tickets[TICKET]?.cleanedUp).toBe(true);
  });

  it('keeps it while the open threads cannot be read', async () => {
    const s = ticketThread();
    s.remote.threadQueue.length = 0;
    await s.conductor.start();
    s.close();
    const { openRuns } = s.remote.threads;
    s.remote.threads.openRuns = () => Promise.reject(new Error('502'));
    await s.conductor.reap();
    expect(existsSync(s.tree)).toBe(true);
    s.remote.threads.openRuns = openRuns;
    await s.conductor.reap();
    expect(existsSync(s.tree)).toBe(false);
  });

  it('keeps it for a thread that started after the list of closed tickets was read', async () => {
    const s = ticketThread();
    s.remote.threadQueue.length = 0;
    await s.conductor.start();
    s.close();
    const { openRuns } = s.remote.threads;
    s.remote.threads.openRuns = async () => {
      s.remote.threads.openRuns = openRuns;
      const before = await openRuns('');
      s.remote.threadRuns.push({
        runUuid: 'run-1',
        runId: 7,
        threadUuid: THREAD,
        state: 'claimed',
        closed: false,
      });
      return before;
    };
    await s.conductor.reap();
    expect(existsSync(s.tree)).toBe(true);
    expect(s.hooks).toEqual([]);
  });

  it('is the checkout for a thread that starts while the worktree is removed', async () => {
    const s = ticketThread();
    const claim = s.remote.threadQueue.splice(0);
    await s.conductor.start();
    s.close();
    const { workspace } = s.repo;
    const remove = workspace.remove.bind(workspace);
    workspace.remove = async (...args) => {
      s.remote.threadQueue.push(...claim.splice(0));
      void s.conductor.tick();
      // It cannot take the Git lock before this removal ends.
      await vi.waitFor(() => expect(s.remote.threadRuns).toHaveLength(1));
      return remove(...args);
    };
    await s.conductor.reap();
    await vi.waitFor(() => expect(s.threads.started).toHaveLength(1));
    expect(s.started()).not.toHaveProperty('worktree');
    expect(existsSync(s.tree)).toBe(false);
  });

  it.each([
    ['into a sandbox', 'host', 'vm', []],
    [
      'into a sandbox, its HEAD detached',
      'host',
      'vm',
      ['switch', '-q', '--detach'],
    ],
    [
      'into a sandbox, on another branch',
      'host',
      'vm',
      ['switch', '-q', '-c', 'other'],
    ],
    ['out of a sandbox', 'clone', 'system', []],
  ] as const)('holds a run that would move the worktree %s until the thread ends', async (_name, tree, runtime, change) => {
    const { catalogs } = catalogOf({
      vm: recordingRuntime('vm').plugin,
      system: hostRuntime,
    });
    const s = ticketThread({
      tree,
      config: {
        catalogs: { runtime: { ...catalogs.runtime, default: runtime } },
      },
    });
    // The launch in a sandbox expects it, as every initialized project has it.
    if (tree === 'host') mkdirSync(join(s.tree, '.bakers'));
    await s.run();
    if (change.length) s.repo.git('-C', s.tree, ...change);
    const claim = () =>
      s.remote.queue.push({
        runUuid: 'run-t',
        runId: 9,
        ticketUuid: TICKET,
        stateAtStart: 'working',
        handler: 'working',
      });
    claim();
    await s.conductor.tick();
    expect(s.tickets.started).toEqual([]);
    expect(JSON.stringify(s.remote.calls.markFailed)).toMatch(/End the thread/);
    expect(Boolean(loadRunClone(s.tree))).toBe(tree === 'clone');
    claim();
    await s.conductor.tick();
    expect(s.remote.claims.at(-1)).toMatchObject({ excludeTickets: [TICKET] });
    await s.end();
    await s.conductor.tick();
    await s.conductor.tick();
    expect(s.tickets.started).toHaveLength(1);
  });
});

describe('a resumed thread', () => {
  /** A thread whose agent keeps conversations by folder, as Claude and Grok do. */
  function resumable(
    thread: Record<string, unknown> = {},
    config: Record<string, unknown> = {},
    repo = repository(),
  ) {
    const s = worktreeThread(thread, repo, config);
    const sessions = new Set<string>();
    const talk = (alias: string) =>
      ((
        prompt: string,
        run: { sessionId: string; resume?: boolean },
        path: string,
      ) => {
        // A process only knows the real path of its folder.
        if (!run.resume) sessions.add(`${realpathSync(path)} ${run.sessionId}`);
        return `${alias} '${prompt}'`;
      }) as never;
    const harness = {
      resumesConversation: true,
      sessionExists: async (path: string, id: string) =>
        sessions.has(`${path} ${id}`),
    };
    Object.assign(s.claude.agent.agent, harness);
    s.claude.launchCommand.mockImplementation(talk('claude'));
    s.threads.executor.capabilities = () => ({
      persistent: true,
      placesThreads: true,
    });
    let runs = 1;
    const endLast = async () => {
      const run = s.remote.threadRuns.at(-1);
      if (run) run.state = 'cancelled';
      await s.conductor.tick();
      return run;
    };
    const resume = async () => {
      runs += 1;
      s.remote.threadQueue.push({
        runUuid: `run-${runs}`,
        runId: 6 + runs,
        threadUuid: THREAD,
        stateAtStart: 'thread',
        handler: 'thread',
      });
      await s.conductor.tick();
      return s.remote.threadRuns.at(-1);
    };
    /** What the last launch was given. */
    const launched = () => {
      const [prompt, run, path] = (s.claude.launchCommand.mock.lastCall ??
        []) as unknown[];
      return { prompt, run, path };
    };
    return { ...s, sessions, talk, harness, endLast, resume, launched };
  }
  const refused = (reason: RegExp) => ({
    state: 'failed',
    closed: true,
    errorLog: expect.stringMatching(reason),
  });
  const inCheckout = { branchName: undefined };

  it('is asked for by the claim', async () => {
    const s = setup();
    await s.conductor.start();
    await s.conductor.tick();
    expect(s.remote.claims[0]).toMatchObject({
      acceptsThreadResume: true,
      acceptsThreadContext: true,
    });
  });

  it('opens its own conversation in the checkout, read-only and without a message, as often as asked', async () => {
    const s = resumable(inCheckout);
    await s.run();
    const { checkout } = s.repo;
    // Another conversation in the same folder, begun later.
    s.sessions.add(`${checkout} someone-else`);
    for (const _time of [1, 2]) {
      await s.endLast();
      expect(await s.resume()).toMatchObject({ state: 'running' });
      expect(s.launched()).toEqual({
        prompt: '',
        run: { sessionId: 'run-1', resume: true },
        path: checkout,
      });
      expect(s.claude.launchCommand.mock.lastCall?.at(8)).toBe(true);
    }
    expect(s.threads.started).toHaveLength(3);
  });

  it('is not sent its context again', async () => {
    const s = resumable({ ...inCheckout, context: 'Settled: a' });
    await s.run();
    expect(s.launched().prompt).toMatch(/Settled: a/);
    await s.endLast();
    await s.resume();
    expect(s.launched().prompt).toBe('');
  });

  it('finds the conversation whose first ID was taken at the start', async () => {
    const s = resumable(inCheckout);
    s.sessions.add(`${s.repo.checkout} run-1`);
    await s.run();
    await s.endLast();
    await s.resume();
    expect(s.launched().run).toEqual({
      sessionId: attemptSessionId('run-1', 1),
      resume: true,
    });
  });

  it("stays in the checkout although its ticket has a worktree by now, and in the ticket's worktree while that is there", async () => {
    const tree = (s: ReturnType<typeof resumable>) =>
      join(s.repo.checkout, '.bakers-worktrees', 'feat/one');
    const s = resumable({ ...inCheckout, ticket: ticketOf() });
    await s.run();
    await s.endLast();
    s.repo.git('worktree', 'add', '-q', tree(s), 'feat/one');
    await s.resume();
    expect(s.launched().path).toBe(s.repo.checkout);
    await s.endLast();

    s.remote.threadRuns.length = 0;
    s.claimThread();
    await s.conductor.tick();
    expect(s.launched()).toMatchObject({ path: tree(s) });
    await s.endLast();
    await s.resume();
    expect(s.launched()).toMatchObject({
      path: tree(s),
      run: { sessionId: 'run-1', resume: true },
    });
    await s.endLast();
    expect(existsSync(tree(s))).toBe(true);

    s.repo.git('worktree', 'remove', tree(s));
    expect(await s.resume()).toMatchObject(refused(/feat\/one.*no longer/));
  });

  it('opens the agent that has the conversation when the default changed', async () => {
    const s = resumable(inCheckout, { default_agent: 'claude' });
    await s.run();
    await s.endLast();
    const codex = agentOf('codex', true);
    Object.assign(codex.agent.agent, s.harness);
    (s.conductor as unknown as { agents: ResolvedAgent[] }).agents.unshift(
      codex.agent,
    );
    (
      s.conductor as unknown as { config: { default_agent: string } }
    ).config.default_agent = 'codex';
    expect(await s.resume()).toMatchObject({ state: 'running' });
    expect(codex.launchCommand).not.toHaveBeenCalled();
    expect(s.launched().run).toMatchObject({ sessionId: 'run-1' });
  });

  type Resumable = ReturnType<typeof resumable>;
  const box = recordingRuntime('box').plugin;

  it.each<[string, RegExp, (s: Resumable) => void]>([
    [
      'the platform cannot tell whether the old agent is gone',
      /cannot tell/,
      () =>
        vi
          .mocked(findRunProcesses)
          .mockReturnValueOnce({ supported: false, pids: [] }),
    ],
    [
      'the processes cannot be read',
      /EACCES/,
      () =>
        vi.mocked(findRunProcesses).mockImplementationOnce(() => {
          throw new Error('EACCES');
        }),
    ],
    ['its conversation is gone', /conversation/, (s) => s.sessions.clear()],
    [
      'its first start never opened an agent',
      /never began/,
      (s) => delete s.remote.threadRuns[0]?.agent,
    ],
    [
      'its agent is no longer configured',
      /claude.*not configured/,
      (s) => {
        s.claude.agent.id = 'another';
      },
    ],
    [
      'its label names another agent now',
      /'agent:codex'.*claude/,
      (s) => {
        const codex = agentOf('codex', true);
        Object.assign(codex.agent.agent, s.harness);
        (s.conductor as unknown as { agents: ResolvedAgent[] }).agents.push(
          codex.agent,
        );
        Object.assign(s.remote.threadSeeds.get(THREAD) ?? {}, {
          labels: ['agent:codex'],
        });
      },
    ],
    [
      'its agent cannot resume',
      /cannot resume/,
      (s) =>
        Object.assign(s.claude.agent.agent, { resumesConversation: false }),
    ],
    [
      'its runtime isolates',
      /'box' isolates/,
      (s) =>
        Object.assign(s.remote.threadSeeds.get(THREAD) ?? {}, {
          labels: ['runtime:box'],
        }),
    ],
    [
      'its earlier runs cannot be read',
      /502/,
      (s) => {
        s.remote.threads.earlierRuns = () => Promise.reject(new Error('502'));
      },
    ],
  ])('opens no agent and gives the reason when %s', async (_name, reason, change) => {
    const s = resumable(inCheckout, catalogOf({ system: hostRuntime, box }));
    await s.run();
    await s.endLast();
    change(s);
    expect(await s.resume()).toMatchObject(refused(reason));
    expect(s.threads.started).toHaveLength(1);
  });

  it.runIf(process.platform === 'linux')(
    'opens no agent while a process of any earlier run is left, and ends none',
    async () => {
      const s = resumable(inCheckout);
      await s.run();
      await s.endLast();
      await s.resume();
      await s.endLast();
      const left = spawn('sleep', ['60'], {
        stdio: 'ignore',
        env: { ...process.env, BAKERS_RUN_UUID: 'run-1' },
      });
      try {
        await vi.waitFor(() =>
          expect(findRunProcesses(['run-1']).pids).toEqual([left.pid]),
        );
        expect(await s.resume()).toMatchObject(
          refused(new RegExp(`\\b${left.pid}\\b`)),
        );
        expect(s.threads.started).toHaveLength(2);
        expect(existsSync(`/proc/${left.pid}`)).toBe(true);
      } finally {
        left.kill('SIGKILL');
      }
    },
  );

  describe('with its own worktree', () => {
    /** Ended once, after `change` in its worktree. */
    const ended = async (
      change: (r: ReturnType<typeof repository>) => void,
    ) => {
      const s = resumable();
      await s.run();
      change(s.repo);
      await s.endLast();
      return s;
    };
    const push = (r: ReturnType<typeof repository>) => {
      const tip = r.commit(r.worktree, 'work.txt');
      r.git('-C', r.worktree, 'push', '-q', 'origin', BRANCH);
      return tip;
    };

    it('gets a removed one back at its path and branch with the pushed commits', async () => {
      const s = await ended(push);
      const { repo } = s;
      expect(existsSync(repo.worktree)).toBe(false);
      for (const _time of [1, 2]) {
        expect(await s.resume()).toMatchObject({
          state: 'running',
          worktreePath: repo.worktree,
        });
        expect(s.launched()).toMatchObject({
          path: repo.worktree,
          run: { sessionId: 'run-1', resume: true },
        });
        expect(repo.git('-C', repo.worktree, 'branch', '--show-current')).toBe(
          BRANCH,
        );
        expect(repo.git('-C', repo.worktree, 'rev-parse', 'HEAD')).toBe(
          repo.onOrigin(BRANCH),
        );
        await s.endLast();
        expect(existsSync(repo.worktree)).toBe(false);
      }
    });

    it('works on in a kept one with its uncommitted files', async () => {
      const s = await ended((r) =>
        writeFileSync(join(r.worktree, 'new.txt'), 'draft'),
      );
      expect(await s.resume()).toMatchObject({ state: 'running' });
      expect(s.launched().path).toBe(s.repo.worktree);
      expect(await s.endLast()).toMatchObject({
        worktreePath: s.repo.worktree,
        worktreeKept: expect.stringMatching(/uncommitted/),
      });
      expect(readFileSync(join(s.repo.worktree, 'new.txt'), 'utf8')).toBe(
        'draft',
      );
    });

    it.each(
      workspaces,
    )('goes on in a kept and a removed one also where the folder of worktrees is a symlink, with %s', async (_name, workspaceOf) => {
      const repo = repository();
      mkdirSync(join(root, 'trees'));
      symlinkSync(join(root, 'trees'), join(root, 'link'));
      repo.workspace = workspaceOf(repo, join(root, 'link')) as GitWorkspace;
      repo.worktree = join(root, 'trees', BRANCH);
      const s = resumable({}, {}, repo);
      await s.run();
      const draft = join(repo.worktree, 'new.txt');
      writeFileSync(draft, 'draft');
      await s.endLast();
      expect(await s.resume()).toMatchObject({ state: 'running' });
      expect(s.launched().run).toEqual({ sessionId: 'run-1', resume: true });
      expect(readFileSync(draft, 'utf8')).toBe('draft');

      rmSync(draft);
      push(repo);
      await s.endLast();
      expect(existsSync(repo.worktree)).toBe(false);
      expect(await s.resume()).toMatchObject({ state: 'running' });
      expect(existsSync(join(repo.worktree, 'work.txt'))).toBe(true);
    });

    it.each(
      workspaces,
    )('works on in a kept one that is on another branch, with %s', async (_name, workspaceOf) => {
      const repo = repository();
      repo.workspace = workspaceOf(repo) as GitWorkspace;
      const s = resumable({}, {}, repo);
      await s.run();
      repo.git('-C', repo.worktree, 'switch', '-q', '-c', 'other');
      const draft = join(repo.worktree, 'new.txt');
      writeFileSync(draft, 'draft');
      await s.endLast();
      expect(await s.resume()).toMatchObject({ state: 'running' });
      expect(s.launched().path).toBe(repo.worktree);
      expect(readFileSync(draft, 'utf8')).toBe('draft');
      expect(repo.git('-C', repo.worktree, 'branch', '--show-current')).toBe(
        'other',
      );
    });

    it.each<[string, RegExp, (s: Resumable) => void]>([
      [
        'its conversation is gone',
        /no conversation/,
        (s) => s.sessions.clear(),
      ],
      [
        'the workspace fails',
        /no client/,
        (s) =>
          vi
            .spyOn(s.repo.workspace, 'ensure')
            .mockRejectedValueOnce(new Error('no client')),
      ],
      [
        'its agent cannot be launched',
        /no command/,
        (s) =>
          s.claude.launchCommand.mockImplementation(() => {
            throw new Error('no command');
          }),
      ],
      [
        'its terminal does not open',
        /no pane/,
        (s) => {
          s.threads.executor.startRun = () =>
            Promise.reject(new Error('no pane'));
        },
      ],
    ])('leaves a kept one alone when %s, also after a restart', async (_name, reason, change) => {
      // Clean and pushed, so removing it would be allowed.
      const s = await ended((r) => {
        push(r);
        r.git('worktree', 'lock', r.worktree);
      });
      s.repo.git('worktree', 'unlock', s.repo.worktree);
      appendFileSync(
        join(s.repo.checkout, '.git', 'info', 'exclude'),
        'secret.env\n',
      );
      const secret = join(s.repo.worktree, 'secret.env');
      writeFileSync(secret, 'key');
      change(s);
      const { cleanupRun } = s.threads.executor;
      // Only the end fails: a start clears an old terminal as well.
      s.threads.executor.cleanupRun = async (...args) => {
        if (s.remote.threadRuns.at(-1)?.state === 'failed')
          throw new Error('busy');
        return cleanupRun(...args);
      };
      const run = await s.resume();
      expect(run).toMatchObject({
        state: 'failed',
        closed: false,
        errorLog: expect.stringMatching(reason),
      });
      expect(run).not.toHaveProperty('worktreePath');
      // What a restarted runner does not know.
      (
        s.conductor as unknown as { threadsWithoutWorktree: Set<string> }
      ).threadsWithoutWorktree.clear();
      s.threads.executor.cleanupRun = cleanupRun;
      await s.conductor.tick();
      expect(run).toMatchObject({ closed: true });
      expect(readFileSync(secret, 'utf8')).toBe('key');
      expect(s.repo.git('branch', '--list', BRANCH)).toContain(BRANCH);
    });

    it.each<[string, (r: ReturnType<typeof repository>) => void]>([
      ['a removed one', push],
      [
        'a kept one on another branch',
        (r) => {
          r.git('-C', r.worktree, 'switch', '-q', '-c', 'other');
          writeFileSync(join(r.worktree, 'new.txt'), 'draft');
        },
      ],
    ])('leaves nothing behind for %s when new worktrees go to another folder now', async (_name, change) => {
      const s = await ended(change);
      const { repo } = s;
      const moved = new GitWorkspace({
        root: repo.checkout,
        worktreeDir: join(root, 'moved'),
      });
      vi.spyOn(repo.workspace, 'ensure').mockImplementationOnce((...args) =>
        moved.ensure(...args),
      );
      const state = () => [
        repo.git('worktree', 'list'),
        repo.git('branch', '--list'),
      ];
      const before = state();
      expect(await s.resume()).toMatchObject(refused(/instead of/));
      expect(state()).toEqual(before);
    });

    it.each<[string, RegExp, (r: ReturnType<typeof repository>) => string]>([
      [
        'its branch is gone from origin',
        /could not be fetched/,
        (r) => {
          execFileSync('git', ['branch', '-qD', BRANCH], { cwd: r.origin });
          return r.checkout;
        },
      ],
      [
        'its branch is checked out in another worktree',
        /checked out at .*other/,
        (r) => {
          const other = join(root, 'other');
          r.git('fetch', '-q', 'origin');
          r.git(
            'worktree',
            'add',
            '-q',
            '-b',
            BRANCH,
            other,
            `origin/${BRANCH}`,
          );
          return other;
        },
      ],
      [
        'something else is at its path',
        /not the thread's worktree/,
        (r) => {
          mkdirSync(r.worktree, { recursive: true });
          return r.worktree;
        },
      ],
      [
        'the branch here lacks pushed commits',
        /lacks commits/,
        (r) => {
          r.git('branch', BRANCH, 'origin/main');
          return r.checkout;
        },
      ],
    ])('is refused when %s, and nothing is removed', async (_name, reason, change) => {
      const s = await ended(push);
      const stays = change(s.repo);
      const branches = s.repo.git('branch', '--list');
      expect(await s.resume()).toMatchObject(refused(reason));
      expect(s.threads.started).toHaveLength(1);
      expect(existsSync(stays)).toBe(true);
      expect(s.repo.git('branch', '--list')).toBe(branches);
    });

    it('has a removed one back also when its agent then does not start, and lets go of it again', async () => {
      const s = await ended(push);
      s.threads.executor.startRun = () => Promise.reject(new Error('no pane'));
      expect(await s.resume()).toMatchObject(refused(/no pane/));
      expect(existsSync(s.repo.worktree)).toBe(false);
      expect(s.repo.onOrigin(BRANCH)).not.toBe('');
    });
  });
});
