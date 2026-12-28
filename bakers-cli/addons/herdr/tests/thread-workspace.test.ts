import type { SpawnThreadInput } from '@bakers-build/conductor/contract';
import { describe, expect, it } from 'vitest';
import herdrExecutor, { HerdrExecutor } from '../src/index.js';
import { ThreadWorkspaces } from '../src/thread-workspaces.js';
import { INSTANT_WATCH, plantStarted } from './plant-started.js';

const THREAD = '1a2b3c4d-0000-4000-8000-000000000001';
const input: SpawnThreadInput = {
  thread: { uuid: THREAD, title: 'Same' },
  run: { uuid: 'run-uuid', id: 7, handler: 'claude' },
  workspacePath: '/repo',
  instructions: null,
  command: 'claude',
};

interface Listed {
  id: string;
  label: string;
  focused?: boolean;
}

/** A scripted herdr that lists `workspaces`, all of the checkout `/repo`. */
function setup(workspaces: Listed[] = [], failOn?: string) {
  const calls: string[][] = [];
  const exec = async (args: string[]): Promise<string> => {
    calls.push(args);
    plantStarted(args);
    const key = `${args[0]} ${args[1]}`;
    if (key === failOn) throw new Error(`herdr ${key} failed`);
    if (key === 'workspace create')
      return JSON.stringify({
        result: {
          workspace: { workspace_id: 'w9' },
          root_pane: { pane_id: 'p9', tab_id: 't9' },
        },
      });
    if (key === 'workspace list')
      return JSON.stringify({
        result: {
          workspaces: workspaces.map((w) => ({
            workspace_id: w.id,
            label: w.label,
            focused: w.focused === true,
            worktree: { repo_root: '/repo', checkout_path: '/repo' },
          })),
        },
      });
    return JSON.stringify({ result: {} });
  };
  const executor = new HerdrExecutor(
    { root: '/repo', launch_watch: INSTANT_WATCH },
    exec,
    undefined,
    new ThreadWorkspaces('/repo', exec),
  );
  return { calls, executor };
}
const closes = (calls: string[][]) =>
  calls.filter((c) => c[0] === 'workspace' && c[1] === 'close');

describe('HerdrExecutor for threads', () => {
  it('opens a workspace of its own in the checkout and runs the agent in its first pane', async () => {
    const { calls, executor } = setup();
    await expect(executor.startRun(input)).resolves.toEqual({
      sessionRef: THREAD,
    });
    expect(calls[0]).toEqual([
      'workspace',
      'create',
      '--cwd',
      '/repo',
      '--label',
      'Thread: Same · 1a2b3c4d',
      '--no-focus',
      '--env',
      'BAKERS_AGENT_SHELL=1',
    ]);
    expect(
      calls.find((c) => c[0] === 'pane' && c[1] === 'run')?.slice(0, 3),
    ).toEqual(['pane', 'run', 'p9']);
    expect(calls.some((c) => c[0] === 'worktree' || c[0] === 'tab')).toBe(
      false,
    );
  });

  it('closes the new workspace when the agent does not launch', async () => {
    const { calls, executor } = setup([], 'pane run');
    await expect(executor.startRun(input)).rejects.toThrow('pane run failed');
    expect(closes(calls)).toEqual([['workspace', 'close', 'w9']]);
  });

  it("closes only its own workspace: the checkout's and a same-titled thread's stay", async () => {
    const { calls, executor } = setup([
      { id: 'w1', label: 'repo' },
      { id: 'w2', label: 'Thread: Same · 1a2b3c4d' },
      { id: 'w3', label: 'Thread: Same · 9f9f9f9f' },
    ]);
    await executor.cleanupRun(THREAD, 7);
    expect(closes(calls)).toEqual([['workspace', 'close', 'w2']]);
  });

  it('ends a thread somebody is looking at', async () => {
    const { calls, executor } = setup([
      { id: 'w1', label: 'repo' },
      { id: 'w2', label: 'Thread: Same · 1a2b3c4d', focused: true },
    ]);
    await executor.cleanupRun(THREAD, 7);
    expect(calls).toContainEqual(['workspace', 'focus', 'w1']);
    expect(closes(calls)).toEqual([['workspace', 'close', 'w2']]);
  });

  it('takes a workspace that is already gone as ended', async () => {
    const { calls, executor } = setup([{ id: 'w1', label: 'repo' }]);
    await expect(executor.cleanupRun(THREAD, 7)).resolves.toBeUndefined();
    expect(closes(calls)).toEqual([]);
  });

  it.each([
    'workspace list',
    'workspace close',
  ])('reports a failed %s, so the runner tries again', async (failOn) => {
    const { executor } = setup(
      [{ id: 'w2', label: 'Thread: Same · 1a2b3c4d' }],
      failOn,
    );
    await expect(executor.cleanupRun(THREAD, 7)).rejects.toThrow(
      `${failOn} failed`,
    );
  });

  it.each([
    ['its workspace', 'Thread: Same · 1a2b3c4d', true],
    ["a same-titled thread's workspace", 'Thread: Same · 9f9f9f9f', false],
    ['the checkout', 'repo', false],
  ])('looks for its terminal beside %s', async (_name, label, found) => {
    const { executor } = setup([{ id: 'w1', label }]);
    await expect(executor.hasTerminal(THREAD)).resolves.toBe(found);
  });

  it('does not take a herdr that fails for a missing terminal', async () => {
    const { executor } = setup([], 'workspace list');
    await expect(executor.hasTerminal(THREAD)).rejects.toThrow(
      'workspace list failed',
    );
  });

  it.each([
    'no json',
    '{}',
    '{"result":{"workspaces":[7]}}',
  ])('does not take the unreadable answer %s for a missing terminal', async (answer) => {
    const executor = new HerdrExecutor({}, async () => answer);
    await expect(executor.hasTerminal(THREAD)).rejects.toThrow();
  });

  it.each([
    '{}',
    '{"result":{"workspaces":[7]}}',
  ])('does not take the unreadable answer %s for a closed terminal', async (answer) => {
    const exec = async () => answer;
    const executor = new HerdrExecutor(
      {},
      exec,
      undefined,
      new ThreadWorkspaces('/repo', exec),
    );
    await expect(executor.cleanupRun(THREAD, 7)).rejects.toThrow('unreadable');
  });

  it('is what the addon hands out for threads', async () => {
    const executor = await herdrExecutor({
      root: '/repo',
    }).createThreadExecutor?.(
      { config_path: '/repo/.bakers/project.config.js' } as never,
      { logger: { debug() {}, info() {}, warn() {}, error() {} } },
    );
    expect(executor?.id).toBe('herdr');
  });
});
