import {
  existsSync,
  mkdirSync,
  mkdtempSync,
  readFileSync,
  rmSync,
  writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import type {
  SpawnRunInput,
  SpawnThreadInput,
} from '@bakers-build/conductor/contract';
import {
  type ConductorLogger,
  type RunClone,
  runCloneGitDir,
  saveRunClone,
} from '@bakers-build/core';
import { afterEach, describe, expect, it, vi } from 'vitest';
import orcaExecutor, { OrcaExecutor, threadTerminals } from '../src/index.js';
import { fakeOrca } from './fakes.js';

const INSTANT_WATCH = { timeout_ms: 0, poll_ms: 1 } as const;

/** The launch dir behind a typed `sh '<dir>/run.sh'` command. */
function launchDir(args: string[]): string {
  const typed = args[args.indexOf('--command') + 1] ?? '';
  return dirname(typed.slice(4, -1));
}

/** Plays the launch wrapper: the agent started, or exited at once. */
function terminalCreate(outcome: 'started' | 'exit') {
  const seen: { dir?: string; command?: string } = {};
  const handler = (args: string[]) => {
    const dir = launchDir(args);
    seen.dir = dir;
    seen.command = readFileSync(join(dir, 'command'), 'utf8');
    writeFileSync(join(dir, 'started'), 'started');
    if (outcome === 'exit') writeFileSync(join(dir, 'exit'), 'exit 1\n');
    return { terminal: { handle: 'term-1', title: 'x' } };
  };
  return { handler, seen };
}

function input(overrides: Partial<SpawnRunInput> = {}): SpawnRunInput {
  return {
    ticket: {
      uuid: 'u-1',
      identifier: 'BAKERS-1',
      title: 'My Title',
      branchName: 'feat/x',
      state: 'coding',
    },
    run: { uuid: 'run-uuid', id: 7, handler: 'claude' },
    workspacePath: '/repo/.bakers-worktrees/feat/x',
    instructions: null,
    command: 'claude --resume',
    env: { FOO: 'bar' },
    ...overrides,
  };
}

function logger(sink: { errors: unknown[] }): ConductorLogger {
  return {
    debug() {},
    info() {},
    warn() {},
    error(obj: object) {
      sink.errors.push(obj);
    },
  };
}

describe('OrcaExecutor', () => {
  it('is a persistent executor with id orca', () => {
    const ex = new OrcaExecutor({});
    expect(ex.id).toBe('orca');
    expect(ex.capabilities()).toEqual({ persistent: true });
  });
});

describe('OrcaExecutor.startRun', () => {
  it('runs the agent in an Orca terminal titled with the run token', async () => {
    const create = terminalCreate('started');
    const { orca, calls } = fakeOrca({ 'terminal create': create.handler });
    const ex = new OrcaExecutor({ launch_watch: INSTANT_WATCH }, orca);
    await expect(ex.startRun(input())).resolves.toEqual({
      sessionRef: 'feat/x',
    });
    const createCall = calls.find((c) => c[0] === 'terminal');
    expect(createCall?.slice(0, 6)).toEqual([
      'terminal',
      'create',
      '--worktree',
      'path:/repo/.bakers-worktrees/feat/x',
      '--title',
      'BAKERS-1 · coding #7',
    ]);
    expect(createCall?.[7]).toMatch(/^sh '.+\/run\.sh'$/);
    expect(create.seen.command).toBe("FOO='bar' claude --resume");
    for (const call of calls) expect(call.join(' ')).not.toContain('bar');
  });

  it('renames the terminal so the run title survives the agent', async () => {
    const create = terminalCreate('started');
    const { orca, calls } = fakeOrca({ 'terminal create': create.handler });
    const ex = new OrcaExecutor({ launch_watch: INSTANT_WATCH }, orca);
    await ex.startRun(input());
    expect(calls).toContainEqual([
      'terminal',
      'rename',
      '--terminal',
      'term-1',
      '--title',
      'BAKERS-1 · coding #7',
    ]);
  });

  it('fails the launch and closes the terminal when the title cannot be pinned', async () => {
    const create = terminalCreate('started');
    const { orca, calls } = fakeOrca({
      'terminal create': create.handler,
      'terminal rename': () => {
        throw new Error('rename refused');
      },
    });
    const ex = new OrcaExecutor({ launch_watch: INSTANT_WATCH }, orca);
    await expect(ex.startRun(input())).rejects.toThrow(/rename refused/);
    expect(calls).toContainEqual(['terminal', 'close', '--terminal', 'term-1']);
    expect(existsSync(create.seen.dir as string)).toBe(false);
  });

  it('uses a per-state tab label template', async () => {
    const create = terminalCreate('started');
    const { orca, calls } = fakeOrca({ 'terminal create': create.handler });
    const ex = new OrcaExecutor(
      {
        launch_watch: INSTANT_WATCH,
        states: { coding: { tab_label: '{identifier} build' } },
      },
      orca,
    );
    await ex.startRun(input());
    const createCall = calls.find((c) => c[0] === 'terminal');
    expect(createCall?.[5]).toBe('BAKERS-1 build #7');
  });

  it('places the state with {state} in a per-state tab label', async () => {
    const create = terminalCreate('started');
    const { orca, calls } = fakeOrca({ 'terminal create': create.handler });
    const ex = new OrcaExecutor(
      {
        launch_watch: INSTANT_WATCH,
        states: {
          coding: { tab_label: '{identifier} [{state}] {title_slug}' },
        },
      },
      orca,
    );
    await ex.startRun(input());
    const createCall = calls.find((c) => c[0] === 'terminal');
    expect(createCall?.[5]).toBe('BAKERS-1 [coding] my-title #7');
  });

  it('rejects a tab label without {identifier}', async () => {
    const ex = new OrcaExecutor(
      { default: { tab_label: '{title}' } },
      fakeOrca().orca,
    );
    await expect(ex.startRun(input())).rejects.toThrow(/\{identifier\}/);
  });

  it('fails a launch whose agent exits at once and closes its terminal', async () => {
    const create = terminalCreate('exit');
    const { orca, calls } = fakeOrca({
      'terminal create': create.handler,
      'terminal read': () => ({ terminal: { tail: ['command not found'] } }),
    });
    const ex = new OrcaExecutor({ launch_watch: INSTANT_WATCH }, orca);
    await expect(ex.startRun(input())).rejects.toThrow(
      /Launch failed: exit 1\ncommand not found/,
    );
    expect(calls).toContainEqual(['terminal', 'close', '--terminal', 'term-1']);
    expect(existsSync(create.seen.dir as string)).toBe(false);
  });

  it('fails without creating a terminal when Orca is not reachable', async () => {
    const { orca, calls } = fakeOrca({
      status: () => ({ runtime: { reachable: false, state: 'starting' } }),
    });
    const ex = new OrcaExecutor({}, orca);
    await expect(ex.startRun(input())).rejects.toThrow(
      /not reachable \(state: starting\)/,
    );
    expect(calls.some((c) => c[0] === 'terminal')).toBe(false);
  });
});

describe('OrcaExecutor.cleanupRun', () => {
  const terminals = [
    { handle: 'a', branch: 'refs/heads/b', title: 'X #7' },
    { handle: 'b', branch: 'b', title: 'X #8' },
    { handle: 'c', branch: 'c', title: 'X #7' },
    { handle: 'd', branch: 'b', title: null },
    { handle: 'e', branch: 'b', title: 'X #77' },
  ];

  it('closes only the terminal of this run on this branch', async () => {
    const { orca, calls } = fakeOrca({
      'terminal list': () => ({ terminals }),
    });
    await new OrcaExecutor({}, orca).cleanupRun('b', 7);
    expect(calls.filter((c) => c[1] === 'close')).toEqual([
      ['terminal', 'close', '--terminal', 'a'],
    ]);
  });

  it('finds the run by its tab title when the agent retitled the terminal', async () => {
    // Desktop Orca: the rename lives on the tab; the terminal reports the agent's title.
    const tab = (tabId: string, title: string) => ({ tabId, title });
    const { orca, calls } = fakeOrca({
      'terminal list': () => ({
        terminals: [
          { handle: 'a', branch: 'b', tabId: 't1', title: '✳ Claude Code' },
          { handle: 'f', branch: 'b', tabId: 't2', title: '✳ Claude Code' },
        ],
        visualLayouts: [
          {
            root: {
              type: 'split',
              first: { type: 'group', tabs: [tab('t2', 'X #8')] },
              second: { type: 'group', tabs: [tab('t1', 'X #7')] },
            },
          },
        ],
      }),
    });
    await new OrcaExecutor({}, orca).cleanupRun('b', 7);
    expect(calls.filter((c) => c[1] === 'close')).toEqual([
      ['terminal', 'close', '--terminal', 'a'],
    ]);
  });

  it("lists past Orca's default page of 200 terminals, with tab layouts", async () => {
    const { orca, calls } = fakeOrca({
      'terminal list': () => ({ terminals: [] }),
    });
    await new OrcaExecutor({}, orca).cleanupRun('b', 7);
    expect(calls).toEqual([
      ['terminal', 'list', '--include-visual-layouts', '--limit', '10000'],
    ]);
  });

  it('warns once when no terminal of this run is found', async () => {
    const warnings: unknown[] = [];
    const log = {
      ...logger({ errors: [] }),
      warn: (o: object) => warnings.push(o),
    };
    const { orca, calls } = fakeOrca({
      'terminal list': () => ({ terminals }),
    });
    await new OrcaExecutor({}, orca, log).cleanupRun('b', 9);
    expect(calls.filter((c) => c[1] === 'close')).toEqual([]);
    expect(warnings).toEqual([{ branch: 'b', runId: 9 }]);
  });

  it('swallows a failing close', async () => {
    const { orca } = fakeOrca({
      'terminal list': () => ({ terminals }),
      'terminal close': () => {
        throw new Error('terminal_stop_live');
      },
    });
    await expect(
      new OrcaExecutor({}, orca).cleanupRun('b', 7),
    ).resolves.toBeUndefined();
  });

  it('swallows an unreachable Orca', async () => {
    const { orca } = fakeOrca({
      'terminal list': () => {
        throw new Error('runtime_unavailable');
      },
    });
    await expect(
      new OrcaExecutor({}, orca).cleanupRun('b', 7),
    ).resolves.toBeUndefined();
  });
});

describe('OrcaExecutor.stopRun', () => {
  it('calls nothing, so the transcript survives until cleanupRun', async () => {
    const { orca, calls } = fakeOrca();
    await new OrcaExecutor({}, orca).stopRun('b');
    expect(calls).toEqual([]);
  });
});

describe('orcaExecutor factory', () => {
  it('builds an executor plugin with id orca', () => {
    const plugin = orcaExecutor({ root: '/repo' });
    expect(plugin.kind).toBe('executor');
    expect(plugin.id).toBe('orca');
  });
});

// The overview terminal moved from the Orca workspace to the executor. The
// conductor calls openWorkspace only on a created worktree.
describe('OrcaExecutor.openWorkspace', () => {
  const path = '/repo/.bakers-worktrees/feat/x';
  const ctx = {
    identifier: 'BAKERS-1',
    branch: 'feat/x',
    title: 'Fix the labels',
  };

  it('opens the ticket overview terminal on a freshly created worktree', async () => {
    const { orca, calls } = fakeOrca();
    await new OrcaExecutor({ root: '/repo' }, orca).openWorkspace(path, ctx);
    expect(calls).toContainEqual([
      'terminal',
      'create',
      '--worktree',
      `path:${path}`,
      '--title',
      'BAKERS-1 · Fix the labels',
      '--command',
      'bakers ui --ticket BAKERS-1',
    ]);
  });

  it('registers the repo so Orca adopts a worktree any workspace made', async () => {
    const { orca, calls } = fakeOrca();
    await new OrcaExecutor({ root: '/repo' }, orca).openWorkspace(path, ctx);
    const register = calls.findIndex((c) => c[0] === 'repo' && c[1] === 'set');
    const create = calls.findIndex(
      (c) => c[0] === 'terminal' && c[1] === 'create',
    );
    expect(register).toBeGreaterThanOrEqual(0);
    expect(register).toBeLessThan(create);
  });

  it('opens nothing with open: {}', async () => {
    const { orca, calls } = fakeOrca();
    await new OrcaExecutor({ root: '/repo', open: {} }, orca).openWorkspace(
      path,
      ctx,
    );
    expect(calls).toEqual([]);
  });

  it('logs and swallows a failing terminal create', async () => {
    const warnings: unknown[] = [];
    const warnLogger: ConductorLogger = {
      debug() {},
      info() {},
      warn(obj: object) {
        warnings.push(obj);
      },
      error() {},
    };
    const { orca } = fakeOrca({
      'terminal create': () => {
        throw new Error('boom');
      },
    });
    await expect(
      new OrcaExecutor({ root: '/repo' }, orca, warnLogger).openWorkspace(
        path,
        ctx,
      ),
    ).resolves.toBeUndefined();
    expect(warnings).toHaveLength(1);
  });
});

describe('OrcaExecutor for threads', () => {
  const THREAD = '1a2b3c4d-0000-4000-8000-000000000001';
  const threadInput: SpawnThreadInput = {
    thread: { uuid: THREAD, title: 'Same' },
    run: { uuid: 'run-uuid', id: 7, handler: 'claude' },
    workspacePath: '/repo',
    instructions: null,
    command: 'claude',
  };
  const threads = (orca: ReturnType<typeof fakeOrca>['orca']) =>
    new OrcaExecutor(
      { launch_watch: INSTANT_WATCH, root: '/repo' },
      orca,
      undefined,
      undefined,
      threadTerminals,
    );

  it('starts the agent in a terminal of the main checkout named after the thread', async () => {
    const create = terminalCreate('started');
    const { orca, calls } = fakeOrca({ 'terminal create': create.handler });
    await expect(threads(orca).startRun(threadInput)).resolves.toEqual({
      sessionRef: THREAD,
    });
    expect(
      calls.find((c) => c[0] === 'terminal' && c[1] === 'create')?.slice(2, 6),
    ).toEqual([
      '--worktree',
      'path:/repo',
      '--title',
      'Thread: Same · 1a2b3c4d',
    ]);
  });

  let cache: string | undefined;
  afterEach(() => {
    vi.unstubAllEnvs();
    if (cache) rmSync(cache, { recursive: true, force: true });
  });

  it('opens it in the own worktree of the thread, never in the checkout', async () => {
    const worktree = '/repo/.bakers-worktrees/thread/1a2b3c4d0000';
    const create = terminalCreate('started');
    const { orca, calls } = fakeOrca({ 'terminal create': create.handler });
    await threads(orca).startRun({ ...threadInput, workspacePath: worktree });
    expect(
      calls.find((c) => c[0] === 'terminal' && c[1] === 'create')?.slice(2, 4),
    ).toEqual(['--worktree', `path:${worktree}`]);
  });

  it("opens it in the main checkout also when the thread works in a copy, which is no worktree of Orca's", async () => {
    const create = terminalCreate('started');
    const { orca, calls } = fakeOrca({ 'terminal create': create.handler });
    cache = mkdtempSync(join(tmpdir(), 'orca-copy-'));
    vi.stubEnv('XDG_CACHE_HOME', cache);
    const workspace = '/cache/threads/thread-1a2b3c4d';
    // The runner records a copy before it starts the agent.
    const gitDir = runCloneGitDir(workspace);
    mkdirSync(dirname(gitDir), { recursive: true });
    saveRunClone({
      workspace,
      gitDir,
      parentGitDir: '/repo/.git',
      branch: 'thread-1a2b3c4d',
    } as RunClone);
    await threads(orca).startRun({ ...threadInput, workspacePath: workspace });
    expect(calls.flat().filter((arg) => arg.startsWith('path:'))).toEqual(
      expect.arrayContaining(['path:/repo']),
    );
    expect(calls.flat().join(' ')).not.toContain('/cache/threads');
  });

  it('closes only its own terminal, whatever branch the checkout is on', async () => {
    const { orca, calls } = fakeOrca({
      'terminal list': () => ({
        terminals: [
          { handle: 'a', branch: 'main', title: 'Thread: Same · 1a2b3c4d' },
          { handle: 'b', branch: 'main', title: 'Thread: Same · 9f9f9f9f' },
          { handle: 'c', branch: 'main', title: 'zsh' },
          { handle: 'd', branch: 'feat/x', title: 'BAKERS-1 · coding #7' },
        ],
      }),
    });
    await threads(orca).cleanupRun(THREAD, 7);
    expect(calls.filter((c) => c[1] === 'close')).toEqual([
      ['terminal', 'close', '--terminal', 'a'],
    ]);
  });

  it('takes a terminal that is already gone as ended', async () => {
    const { orca, calls } = fakeOrca({
      'terminal list': () => ({ terminals: [] }),
    });
    await expect(threads(orca).cleanupRun(THREAD, 7)).resolves.toBeUndefined();
    expect(calls.some((c) => c[1] === 'close')).toBe(false);
  });

  it.each([
    'terminal list',
    'terminal close',
  ])('reports a failed %s, so the runner tries again', async (failOn) => {
    const { orca } = fakeOrca({
      'terminal list': () => ({
        terminals: [{ handle: 'a', title: 'Thread: Same · 1a2b3c4d' }],
      }),
      [failOn]: () => {
        throw new Error('boom');
      },
    });
    await expect(threads(orca).cleanupRun(THREAD, 7)).rejects.toThrow('boom');
  });

  it.each([
    [
      'by its own title',
      { terminals: [{ handle: 'a', title: 'Thread: Same · 1a2b3c4d' }] },
      true,
    ],
    [
      "by its tab's title",
      {
        terminals: [{ handle: 'a', tabId: 'tab-1', title: 'claude' }],
        visualLayouts: [
          {
            root: {
              tabs: [{ tabId: 'tab-1', title: 'Thread: Same · 1a2b3c4d' }],
            },
          },
        ],
      },
      true,
    ],
    [
      "not by another thread's",
      { terminals: [{ handle: 'b', title: 'Thread: Same · 9f9f9f9f' }] },
      false,
    ],
    ['not in an empty list', { terminals: [] }, false],
    [
      'not in a terminal no tab shows, which carries its own name',
      { terminals: [{ handle: 'a', tabId: 'pty:1', title: 'zsh' }] },
      false,
    ],
    [
      'not in a tab without a name',
      {
        terminals: [{ handle: 'a', tabId: 'tab-1', title: 'zsh' }],
        visualLayouts: [{ root: { tabs: [{ tabId: 'tab-1', title: null }] } }],
      },
      false,
    ],
  ])('finds its terminal %s', async (_name, listed, found) => {
    const { orca } = fakeOrca({ 'terminal list': () => listed });
    await expect(threads(orca).hasTerminal(THREAD)).resolves.toBe(found);
  });

  it.each([
    ['no list', { 'terminal list': () => ({}) }],
    ['an unreadable row', { 'terminal list': () => ({ terminals: [7] }) }],
    [
      'an Orca that is not running',
      {
        status: () => ({ runtime: { reachable: false } }),
        'terminal list': () => ({ terminals: [] }),
      },
    ],
    [
      'a failed list',
      {
        'terminal list': () => {
          throw new Error('boom');
        },
      },
    ],
  ])('does not take %s for a missing terminal', async (_name, handlers) => {
    const { orca } = fakeOrca(handlers);
    await expect(threads(orca).hasTerminal(THREAD)).rejects.toThrow();
  });

  it.each([
    ['no tab layouts', undefined],
    ['malformed tab layouts', 'x'],
    ['empty tab layouts', []],
    ['a tab layout without a root', [{}]],
    ['a tab without a title', [{ root: { tabs: [{ tabId: 'tab-1' }] } }]],
  ])('does not take %s for a missing terminal', async (_name, visualLayouts) => {
    const { orca } = fakeOrca({
      'terminal list': () => ({
        terminals: [{ handle: 'a', tabId: 'tab-1', title: 'claude' }],
        visualLayouts,
      }),
    });
    await expect(threads(orca).hasTerminal(THREAD)).rejects.toThrow();
  });

  it.each([
    ['no list', {}],
    ['an unreadable row', { terminals: [7] }],
    [
      'a tab without a title',
      { terminals: [{ handle: 'a', tabId: 'tab-1', title: 'claude' }] },
    ],
  ])('does not take %s for a closed terminal, unlike a ticket run', async (_name, listed) => {
    const { orca } = fakeOrca({ 'terminal list': () => listed });
    await expect(threads(orca).cleanupRun(THREAD, 7)).rejects.toThrow();
    await expect(
      new OrcaExecutor({}, orca).cleanupRun('feat/x', 7),
    ).resolves.toBeUndefined();
  });

  it('is what the addon hands out for threads', async () => {
    const executor = await orcaExecutor({
      root: '/repo',
    }).createThreadExecutor?.(
      { config_path: '/repo/.bakers/project.config.js' } as never,
      { logger: { debug() {}, info() {}, warn() {}, error() {} } },
    );
    expect(executor?.id).toBe('orca');
  });
});
