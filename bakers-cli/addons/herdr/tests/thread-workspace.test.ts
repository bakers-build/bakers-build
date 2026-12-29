import type { SpawnThreadInput } from '@bakers-build/conductor/contract';
import { describe, expect, it } from 'vitest';
import herdrExecutor, { HerdrExecutor } from '../src/index.js';
import { ThreadWorkspaces } from '../src/thread-workspaces.js';
import { INSTANT_WATCH, plantStarted } from './plant-started.js';

const THREAD = '1a2b3c4d-0000-4000-8000-000000000001';
const NAME = 'Thread: Same · 1a2b3c4d';
const OTHER = 'Thread: Same · 9f9f9f9f';
const OTHER_THREAD = '9f9f9f9f-0000-4000-8000-000000000002';
const TICKET_TREE = '/repo/.bakers-worktrees/feat/one';
const OWN_TREE = '/repo/.bakers-worktrees/thread/1a2b3c4d0000';
const input: SpawnThreadInput = {
  thread: { uuid: THREAD, title: 'Same' },
  run: { uuid: 'run-uuid', id: 7, handler: 'claude' },
  workspacePath: '/repo',
  instructions: null,
  command: 'claude',
};
const atTicket: SpawnThreadInput = {
  ...input,
  workspacePath: TICKET_TREE,
  worktree: { path: TICKET_TREE, branch: 'feat/one', own: false },
};
const inOwnTree: SpawnThreadInput = {
  ...input,
  workspacePath: OWN_TREE,
  worktree: { path: OWN_TREE, branch: 'thread/1a2b3c4d0000', own: true },
};

interface Workspace {
  id: string;
  label: string;
  /** Its checkout. */
  path: string;
  focused?: boolean;
  tabs: string[];
  /** `workspace list` names the checkout only once a worktree was opened from it. */
  plain?: boolean;
}

const checkout = (extra: Partial<Workspace> = {}): Workspace => ({
  id: 'w1',
  label: 'repo',
  path: '/repo',
  tabs: ['shell'],
  ...extra,
});
const ticket = (extra: Partial<Workspace> = {}): Workspace => ({
  id: 'w2',
  label: 'feat/one',
  path: TICKET_TREE,
  tabs: ['SHOP-1 · New checkout', 'SHOP-1 · working #3'],
  ...extra,
});
/** What versions before thread tabs opened, in the checkout too. */
const oldStyle = (extra: Partial<Workspace> = {}): Workspace => ({
  id: 'w5',
  label: NAME,
  path: '/repo',
  tabs: ['1'],
  plain: true,
  ...extra,
});

/** A herdr 0.9.5 with these workspaces; closing the last tab closes its workspace. */
function setup(workspaces: Workspace[] = [checkout()], failOn?: string) {
  const calls: string[][] = [];
  const ids = new Map<string, { ws: Workspace; label: string }>();
  let next = 0;
  const addTab = (ws: Workspace, label: string) => {
    const id = `${ws.id}:t${++next}`;
    ids.set(id, { ws, label });
    return id;
  };
  for (const ws of workspaces) for (const label of ws.tabs) addTab(ws, label);
  const tabsOf = (ws: Workspace) =>
    [...ids].filter(([, tab]) => tab.ws === ws).map(([id]) => id);
  const closeWorkspace = (ws: Workspace) => {
    for (const id of tabsOf(ws)) ids.delete(id);
    workspaces.splice(workspaces.indexOf(ws), 1);
  };
  const open = (path: string, label: string) => {
    const ws = { id: `w${10 + ++next}`, label, path, tabs: [] };
    workspaces.push(ws);
    const tab = addTab(ws, '1');
    return {
      workspace: { workspace_id: ws.id },
      root_pane: { pane_id: `${tab}:p`, tab_id: tab },
    };
  };
  const answer = (args: string[]): object => {
    const key = `${args[0]} ${args[1]}`;
    const arg = (name: string) =>
      args.includes(name) ? args[args.indexOf(name) + 1] : undefined;
    const ws = workspaces.find((w) => w.id === (arg('--workspace') ?? args[2]));
    switch (key) {
      case 'workspace list':
        return {
          workspaces: workspaces.map((w) => ({
            workspace_id: w.id,
            label: w.label,
            focused: w.focused === true,
            ...(w.plain
              ? {}
              : {
                  worktree: {
                    repo_root: '/repo',
                    checkout_path: w.path,
                    is_linked_worktree: w.path !== '/repo',
                  },
                }),
          })),
        };
      case 'worktree list':
        return {
          worktrees: [
            { path: '/repo', branch: 'main' },
            { path: TICKET_TREE, branch: 'feat/one' },
            { path: OWN_TREE, branch: 'thread/1a2b3c4d0000' },
          ].map((tree) => ({
            ...tree,
            // The first in the list, whatever its name.
            open_workspace_id: workspaces.find((w) => w.path === tree.path)?.id,
          })),
        };
      case 'workspace create':
        return open(arg('--cwd') as string, 'repo');
      case 'worktree open': {
        if (!workspaces.some((w) => w.path === '/repo')) open('/repo', 'repo');
        const path = arg('--path') ?? TICKET_TREE;
        const there = workspaces.find((w) => w.path === path);
        if (!there) return open(path, arg('--label') ?? 'feat/one');
        // An open one is kept, takes the label and answers with its active tab.
        there.label = arg('--label') ?? there.label;
        const [tab] = tabsOf(there);
        return {
          workspace: { workspace_id: there.id },
          root_pane: { pane_id: `${tab}:p`, tab_id: tab },
        };
      }
      case 'workspace focus':
        for (const w of workspaces) w.focused = w === ws;
        return {};
      case 'workspace close':
        if (ws) closeWorkspace(ws);
        return {};
      case 'tab list':
        return {
          tabs: [...ids]
            .filter(([, tab]) => !arg('--workspace') || tab.ws === ws)
            .map(([id, tab]) => ({
              tab_id: id,
              workspace_id: tab.ws.id,
              label: tab.label,
            })),
        };
      case 'tab create': {
        if (!ws) throw new Error('no such workspace');
        const tab = addTab(ws, arg('--label') ?? '1');
        return { tab: { tab_id: tab }, root_pane: { pane_id: `${tab}:p` } };
      }
      case 'tab close': {
        const tab = ids.get(args[2] as string);
        if (!tab) throw new Error('no such tab');
        if (tabsOf(tab.ws).length === 1) closeWorkspace(tab.ws);
        ids.delete(args[2] as string);
        return {};
      }
      default:
        return {};
    }
  };
  const exec = async (args: string[]): Promise<string> => {
    calls.push(args);
    plantStarted(args);
    if (`${args[0]} ${args[1]}` === failOn)
      throw new Error(`herdr ${failOn} failed`);
    return JSON.stringify({ result: answer(args) });
  };
  const executor = new HerdrExecutor(
    { root: '/repo', launch_watch: INSTANT_WATCH },
    exec,
    undefined,
    new ThreadWorkspaces('/repo', exec),
  );
  /** Every workspace with its tabs, as a person sees them. */
  const seen = () =>
    workspaces.map((w) => [w.label, tabsOf(w).map((id) => ids.get(id)?.label)]);
  const called = (...start: string[]) =>
    calls.filter((c) => start.every((part, i) => c[i] === part));
  return { calls, called, executor, seen };
}

describe('a thread opens', () => {
  it("as a tab of the checkout's workspace, where its agent runs", async () => {
    const { called, executor, seen } = setup([checkout(), ticket()]);
    await expect(executor.startRun(input)).resolves.toEqual({
      sessionRef: THREAD,
    });
    expect(seen()).toEqual([
      ['repo', ['shell', NAME]],
      ['feat/one', ['SHOP-1 · New checkout', 'SHOP-1 · working #3']],
    ]);
    const [create] = called('tab', 'create');
    expect(create).toEqual([
      ...['tab', 'create', '--workspace', 'w1', '--cwd', '/repo'],
      ...['--label', NAME, '--no-focus', '--env', 'BAKERS_AGENT_SHELL=1'],
    ]);
    expect(called('pane', 'run')[0]?.[2]).toMatch(/^w1:/);
  });

  it('there also when it runs in a sandbox copy, in the directory of the copy', async () => {
    const { called, executor, seen } = setup();
    await executor.startRun({ ...input, workspacePath: '/cache/thread-1' });
    expect(seen()).toEqual([['repo', ['shell', NAME]]]);
    expect(called('tab', 'create')[0]).toContain('/cache/thread-1');
  });

  it('in a new workspace of the checkout when that has none, which then stays', async () => {
    const { called, executor, seen } = setup([]);
    await executor.startRun(input);
    expect(called('workspace', 'create')[0]).toEqual([
      ...['workspace', 'create', '--cwd', '/repo', '--no-focus'],
    ]);
    expect(seen()).toEqual([['repo', ['1', NAME]]]);
    await executor.cleanupRun(THREAD, 7);
    expect(seen()).toEqual([['repo', ['1']]]);
  });

  it.each([
    ['is listed after it', [oldStyle({ label: OTHER }), checkout()], 0],
    ['is not open', [oldStyle({ label: OTHER })], 1],
  ])("never in another thread's old workspace when the checkout's %s", async (_name, workspaces, created) => {
    const { called, executor, seen } = setup(workspaces);
    await executor.startRun(input);
    expect(seen()[0]).toEqual([OTHER, ['1']]);
    expect(seen()[1]?.[1]).toContain(NAME);
    expect(called('workspace', 'create')).toHaveLength(created);
  });

  it("as a tab of its ticket's workspace, beside the ticket's runs", async () => {
    const { called, executor, seen } = setup([checkout(), ticket()]);
    await executor.startRun(atTicket);
    expect(seen()).toEqual([
      ['repo', ['shell']],
      ['feat/one', ['SHOP-1 · New checkout', 'SHOP-1 · working #3', NAME]],
    ]);
    expect(called('tab', 'create')[0]).toContain(TICKET_TREE);
  });

  it("in its ticket's workspace also when that has to be opened first", async () => {
    const { called, executor, seen } = setup();
    await executor.startRun(atTicket);
    expect(seen()).toEqual([
      ['repo', ['shell']],
      ['feat/one', ['1', NAME]],
    ]);
    expect(called('worktree', 'open')[0]).toContain('--no-focus');
  });

  it('at its ticket but in the directory it is given, for a sandboxed ticket', async () => {
    const { called, executor } = setup([checkout(), ticket()]);
    await executor.startRun({ ...atTicket, workspacePath: '/repo' });
    const [create] = called('tab', 'create');
    expect(create?.slice(2, 6)).toEqual([
      '--workspace',
      'w2',
      '--cwd',
      '/repo',
    ]);
  });

  it.each([
    ['open', [checkout()]],
    ['not open', []],
  ])('with its own worktree as an entry below the checkout, that being %s', async (_name, workspaces) => {
    const { called, executor, seen } = setup(workspaces);
    await executor.startRun(inOwnTree);
    expect(called('worktree', 'open')).toEqual([
      [
        ...['worktree', 'open', '--cwd', '/repo', '--path', OWN_TREE],
        ...['--label', NAME, '--no-focus', '--json'],
      ],
    ]);
    expect(called('workspace', 'create')).toEqual([]);
    expect(seen()).toHaveLength(2);
    // Only the tab with the agent-shell marker is left.
    expect(seen()).toContainEqual([NAME, [NAME]]);
    expect(called('tab', 'create')[0]).toContain('BAKERS_AGENT_SHELL=1');
  });

  it('as that entry also when its worktree is already open under its branch name', async () => {
    const { executor, seen } = setup([
      checkout(),
      { id: 'w5', label: 'thread/1a2b3c4d0000', path: OWN_TREE, tabs: ['1'] },
    ]);
    await executor.startRun(inOwnTree);
    expect(seen()).toEqual([
      ['repo', ['shell']],
      [NAME, [NAME]],
    ]);
    await executor.cleanupRun(THREAD, 7);
    expect(seen()).toEqual([['repo', ['shell']]]);
  });

  it('in one workspace of the checkout when two threads start at once', async () => {
    const { executor, seen } = setup([]);
    await Promise.all([
      executor.startRun(input),
      executor.startRun({
        ...input,
        thread: { uuid: OTHER_THREAD, title: 'Same' },
      }),
    ]);
    expect(seen()).toEqual([['repo', ['1', NAME, OTHER]]]);
  });

  it.each([
    ['the checkout', input],
    ['its ticket', atTicket],
    ['its own worktree', inOwnTree],
  ])('at %s without taking the focus, and leaves nothing when its agent does not launch', async (_name, thread) => {
    const { calls, executor, seen } = setup([checkout(), ticket()], 'pane run');
    const before = seen();
    await expect(executor.startRun(thread)).rejects.toThrow('pane run failed');
    expect(calls.flat()).not.toContain('focus');
    expect(calls.flat()).not.toContain('--focus');
    expect(seen()).toEqual(before);
  });
});

describe('ending a thread', () => {
  it("closes only its own tab: runs and a same-titled thread's stay", async () => {
    const { called, executor, seen } = setup([
      checkout({ tabs: ['shell', OTHER] }),
      ticket({ focused: true, tabs: ['SHOP-1 · working #3', NAME] }),
    ]);
    await executor.cleanupRun(THREAD, 7);
    expect(seen()).toEqual([
      ['repo', ['shell', OTHER]],
      ['feat/one', ['SHOP-1 · working #3']],
    ]);
    expect(called('workspace', 'close')).toEqual([]);
  });

  it.each([
    ['the checkout', checkout({ tabs: [NAME] }), '/repo'],
    ['the checkout, unnamed', checkout({ tabs: [NAME], plain: true }), '/repo'],
    ['its ticket', ticket({ tabs: [NAME] }), TICKET_TREE],
  ])('keeps the workspace of %s when its tab is the last one', async (_name, ws, cwd) => {
    const { called, executor, seen } = setup([ws]);
    await executor.cleanupRun(THREAD, 7);
    expect(seen()).toEqual([[ws.label, ['1']]]);
    expect(called('tab', 'create')).toEqual([
      ['tab', 'create', '--workspace', ws.id, '--cwd', cwd, '--no-focus'],
    ]);
  });

  it('keeps the workspace when two threads, its only tabs, end at once', async () => {
    const { executor, seen } = setup([checkout({ tabs: [NAME, OTHER] })]);
    await Promise.all([
      executor.cleanupRun(THREAD, 7),
      executor.cleanupRun(OTHER_THREAD, 8),
    ]);
    expect(seen()).toEqual([['repo', ['1']]]);
  });

  it.each([
    [
      'its own worktree',
      { id: 'w5', label: NAME, path: OWN_TREE, tabs: [NAME] },
    ],
    ['an earlier version', oldStyle()],
  ])('closes the whole workspace of %s, also a focused one', async (_name, ws) => {
    const { called, executor, seen } = setup([
      checkout(),
      { ...ws, focused: true },
    ]);
    await executor.cleanupRun(THREAD, 7);
    expect(seen()).toEqual([['repo', ['shell']]]);
    expect(called('tab', 'close')).toEqual([]);
  });

  it('moves a watching client to the checkout before its workspace closes', async () => {
    const { called, executor } = setup([
      checkout(),
      { id: 'w5', label: NAME, path: OWN_TREE, tabs: [NAME], focused: true },
    ]);
    await executor.cleanupRun(THREAD, 7);
    expect(called('workspace', 'focus')).toEqual([
      ['workspace', 'focus', 'w1'],
    ]);
  });

  it('takes a terminal that is already gone as ended', async () => {
    const { executor, seen } = setup();
    await expect(executor.cleanupRun(THREAD, 7)).resolves.toBeUndefined();
    expect(seen()).toEqual([['repo', ['shell']]]);
  });

  it.each([
    ['workspace list', checkout()],
    ['tab list', checkout()],
    ['workspace close', oldStyle()],
    ['tab close', checkout({ tabs: ['shell', NAME] })],
  ])('reports a failed %s, so the runner tries again', async (failOn, ws) => {
    const { executor } = setup([ws], failOn);
    await expect(executor.cleanupRun(THREAD, 7)).rejects.toThrow(
      `${failOn} failed`,
    );
  });
});

describe("a thread's terminal", () => {
  it.each([
    ['its tab', checkout({ tabs: ['shell', NAME] }), true],
    ['its workspace', oldStyle(), true],
    ["a same-titled thread's tab", checkout({ tabs: [OTHER] }), false],
    ["a same-titled thread's workspace", oldStyle({ label: OTHER }), false],
  ])('is found by %s: %#', async (_name, ws, found) => {
    const { executor } = setup([ws]);
    await expect(executor.hasTerminal(THREAD)).resolves.toBe(found);
  });

  const workspaces = '{"result":{"workspaces":[]}}';
  it.each([
    ['no json', workspaces],
    ['{}', workspaces],
    ['{"result":{"workspaces":[7]}}', workspaces],
    [workspaces, 'no json'],
    [workspaces, '{}'],
    [workspaces, '{"result":{"tabs":[{"tab_id":"t1"}]}}'],
  ])('is neither missing nor closed when herdr answers %s and %s', async (list, tabs) => {
    const exec = async ([noun]: string[]) => (noun === 'tab' ? tabs : list);
    const executor = new HerdrExecutor(
      {},
      exec,
      undefined,
      new ThreadWorkspaces('/repo', exec),
    );
    await expect(executor.hasTerminal(THREAD)).rejects.toThrow();
    await expect(executor.cleanupRun(THREAD, 7)).rejects.toThrow();
  });

  it.each([
    'workspace list',
    'tab list',
  ])('is not missing when %s fails', async (failOn) => {
    const { executor } = setup([checkout()], failOn);
    await expect(executor.hasTerminal(THREAD)).rejects.toThrow('failed');
  });

  it('is what the addon hands out for threads, at their tickets too', async () => {
    const executor = await herdrExecutor({
      root: '/repo',
    }).createThreadExecutor?.(
      { config_path: '/repo/.bakers/project.config.js' } as never,
      { logger: { debug() {}, info() {}, warn() {}, error() {} } },
    );
    expect(executor?.id).toBe('herdr');
    expect(executor?.capabilities().placesThreads).toBe(true);
  });
});
