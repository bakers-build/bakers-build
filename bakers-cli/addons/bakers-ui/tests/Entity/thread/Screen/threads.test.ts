import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { afterAll, describe, expect, it, vi } from 'vitest';
import { formatActionLadder } from '../../../../src/Component/footer-actions/index.js';
import { ThreadCreateScreen } from '../../../../src/Entity/thread/Screen/thread-create.js';
import { ThreadDetailScreen } from '../../../../src/Entity/thread/Screen/thread-detail.js';
import { ThreadsScreen } from '../../../../src/Entity/thread/Screen/threads.js';
import type { AsyncScreen } from '../../../../src/Screen/async-screen.js';
import type { ConfirmRequest } from '../../../../src/Screen/confirm-dialog.js';
import type { ScreenContext } from '../../../../src/Screen/screen.js';
import type { DropshClient } from '../../../../src/types.js';
import { renderTree } from '../../../render-tree.js';
import { toResource } from '../../../test-support.js';

const HOST = 'host-a';
const ME = '7ec10a10-9703-4f6b-8ae1-7087315d2471';
const settle = async () => {
  for (let i = 0; i < 12; i += 1)
    await new Promise((resolve) => setTimeout(resolve, 0));
};

function checkout(): string {
  const root = mkdtempSync(join(tmpdir(), 'threads-'));
  mkdirSync(join(root, '.git'));
  mkdirSync(join(root, '.bakers'));
  writeFileSync(
    join(root, '.bakers', 'project.config.js'),
    "export default { project: { name: 'bakers' } };\n",
  );
  return root;
}
const ROOT = checkout();
afterAll(() => rmSync(ROOT, { recursive: true, force: true }));

const served = (over: Record<string, unknown> = {}) => ({
  uuid: '1a2b3c4d-0000-4000-8000-000000000001',
  title: 'Why is the build slow?',
  state: 'running',
  conductor: 'c1',
  conductor_label: 'cw-framework',
  owner: 'cw',
  created: '2026-12-28T10:00:00+01:00',
  reason: null,
  ...over,
});
const THREAD = served().uuid;

interface Site {
  /** The checkout's own runner; `null`: none registered. */
  runner?: { online?: boolean; owner?: string } | null;
  /** Open outside a checkout. */
  noCheckout?: boolean;
  tools?: Record<string, unknown>;
}

/** A screen context over a site with one runner of this checkout and the given tool answers. */
function open({ runner = {}, noCheckout, tools = {} }: Site = {}) {
  const online = runner?.online !== false;
  const record = {
    id: 'c1',
    type: 'bb_conductor--bb_conductor',
    attributes: {
      label: 'cw-framework',
      status: online ? 'online' : 'offline',
      workspace_root: ROOT,
      last_seen: new Date().toISOString(),
      lease_expires_at: new Date(
        Date.now() + (online ? 300_000 : -300_000),
      ).toISOString(),
      conductor_name: 'conductor',
    },
    relationships: {
      machine: { data: { id: 'm1' } },
      owner_user_id: { data: { id: runner?.owner ?? ME } },
    },
  };
  const included = [
    {
      id: 'm1',
      type: 'bb_machine--bb_machine',
      attributes: { host_key: HOST },
    },
  ];
  const callTool = vi.fn(async (name: string, _args: unknown) => {
    const answer = tools[name];
    if (answer instanceof Error) throw answer;
    return (answer ?? {}) as Record<string, unknown>;
  });
  const user = { id: ME, type: 'user--user', attributes: { name: 'cw' } };
  const client = {
    callTool,
    get: async (path: string) => {
      if (path.startsWith('bb_conductor/bb_conductor/'))
        return { data: record, included };
      if (path.startsWith('bb_conductor'))
        return { data: runner ? [record] : [], included };
      return { data: [user] };
    },
    collection: () => {
      const c = {
        where: () => c,
        whereIn: () => c,
        sort: () => c,
        page: () => c,
        first: async () => toResource(user),
        list: async () => [toResource(user)],
      };
      return c;
    },
  } as unknown as DropshClient;
  const navigate = vi.fn();
  const back = vi.fn();
  const context: ScreenContext = {
    sessionGeneration: 1,
    project: { id: 'p1', name: 'bakers', slug: 'bakers' },
    params: { projectId: 'p1', projectName: 'bakers', threadId: THREAD },
    services: {
      client,
      currentUser: ME,
      ...(noCheckout ? {} : { bakersDir: join(ROOT, '.bakers') }),
      conductorProcess: { thisHostKey: async () => HOST },
    } as unknown as NonNullable<ScreenContext['services']>,
    requestDraw: () => {},
    isActive: () => true,
    navigate,
    back,
  };
  const calls = (name: string) =>
    callTool.mock.calls.filter(([tool]) => tool === name).map(([, a]) => a);
  return { context, navigate, back, calls };
}

async function show<S extends AsyncScreen<unknown>>(
  screen: S,
  context: ScreenContext,
) {
  screen.enter(context);
  await settle();
  const text = () => renderTree(screen.present(context).body).join('\n');
  const keys = () => formatActionLadder(screen.present(context).actions ?? []);
  return { screen, text, keys };
}

describe('the Threads tab', () => {
  const list = (...threads: unknown[]) => ({
    bakers_thread_list: { threads, next_offset: null },
  });

  it('lists title, runner and state, and opens a thread', async () => {
    const { context, navigate } = open({
      tools: list(
        served(),
        served({
          uuid: 't2',
          title: 'Other',
          state: 'ended',
          conductor_label: 'south',
        }),
      ),
    });
    const { screen, text } = await show(new ThreadsScreen(), context);
    expect(text()).toMatch(/Why is the build slow\?\s+cw-framework\s+running/);
    expect(text()).toMatch(/Other\s+south\s+ended/);
    screen.handleInput('enter', context);
    expect(navigate).toHaveBeenCalledWith('thread.detail', {
      ...context.params,
      threadId: THREAD,
    });
  });

  it('says that there are none', async () => {
    const { context } = open({ tools: list() });
    const { text } = await show(new ThreadsScreen(), context);
    expect(text()).toContain('No threads in this project.');
  });

  it('shows why the site has none to give', async () => {
    const { context } = open({
      tools: { bakers_thread_list: new Error('Unknown tool') },
    });
    const { text } = await show(new ThreadsScreen(), context);
    expect(text()).toMatch(/Threads are not available: Unknown tool/);
  });

  it('moves to the next page', async () => {
    const { context, calls } = open({
      tools: {
        bakers_thread_list: { threads: [served()], next_offset: 20 },
      },
    });
    const { screen } = await show(new ThreadsScreen(), context);
    screen.handleInput('right', context);
    await settle();
    expect(calls('bakers_thread_list')).toMatchObject([
      { offset: 0 },
      { offset: 20 },
    ]);
  });

  it('opens the form with n', async () => {
    const { context, navigate } = open({ tools: list() });
    const { screen, keys } = await show(new ThreadsScreen(), context);
    expect(keys()).toContain('n new thread');
    screen.handleInput('n', context);
    expect(navigate).toHaveBeenCalledWith('thread.create', context.params);
  });

  it("offers no form beside someone else's runner", async () => {
    const { context, navigate } = open({
      runner: { owner: 'someone' },
      tools: list(),
    });
    const { screen, keys } = await show(new ThreadsScreen(), context);
    expect(keys()).not.toContain('n new thread');
    screen.handleInput('n', context);
    expect(navigate).not.toHaveBeenCalled();
  });

  it.each([
    [undefined, undefined],
    ['the runner is retired', { startError: 'the runner is retired' }],
  ])('opens the created thread (start refused: %s)', async (startError, state) => {
    const { context, navigate } = open({ tools: list() });
    const { screen } = await show(new ThreadsScreen(), context);
    screen.receiveResult(
      {
        type: 'thread-created',
        id: 't9',
        ...(startError ? { startError } : {}),
      },
      context,
    );
    expect(navigate).toHaveBeenCalledWith(
      'thread.detail',
      { ...context.params, threadId: 't9' },
      state,
    );
  });

  it('reads the threads again when it is shown again', async () => {
    const { context, calls } = open({ tools: list(served()) });
    const { screen } = await show(new ThreadsScreen(), context);
    screen.leave();
    screen.enter(context);
    await settle();
    expect(calls('bakers_thread_list')).toHaveLength(2);
  });
});

describe('the create form', () => {
  const tools = {
    bakers_thread_create: { uuid: 't9', state: 'new' },
    bakers_thread_start: { uuid: 't9', state: 'waiting' },
  };
  const type = (
    screen: ThreadCreateScreen,
    text: string,
    context: ScreenContext,
  ) => {
    for (const key of text) screen.handleInput(key, context);
  };

  it('names the current runner and creates the thread there', async () => {
    const { context, back, calls } = open({ tools });
    const { screen, text } = await show(new ThreadCreateScreen(), context);
    expect(text()).toContain('cw-framework');
    type(screen, ' Why? ', context);
    screen.handleInput('enter', context);
    // A second press while it saves creates no second thread, nor does Esc leave.
    screen.handleInput('enter', context);
    screen.handleInput('escape', context);
    await settle();
    expect(calls('bakers_thread_create')).toEqual([
      { conductor: 'c1', title: 'Why?' },
    ]);
    expect(back).toHaveBeenCalledExactlyOnceWith({
      type: 'thread-created',
      id: 't9',
    });
    expect(screen.takeAction()).toBeUndefined();
  });

  it('takes a pasted title and refuses one that is too long', async () => {
    const { context, back, calls } = open({ tools });
    const { screen, text } = await show(new ThreadCreateScreen(), context);
    screen.handlePaste('a'.repeat(256), context);
    screen.handleInput('ctrl+s', context);
    await settle();
    expect(text()).toContain('255');
    expect(calls('bakers_thread_create')).toEqual([]);
    screen.handleInput('backspace', context);
    screen.handleInput('ctrl+s', context);
    await settle();
    expect(back).toHaveBeenCalledOnce();
  });

  it('saves nothing without a title', async () => {
    const { context, calls } = open({ tools });
    const { screen, text } = await show(new ThreadCreateScreen(), context);
    screen.handleInput('enter', context);
    await settle();
    expect(text()).toContain('Enter a title.');
    expect(calls('bakers_thread_create')).toEqual([]);
  });

  it("keeps the title beside the site's refusal", async () => {
    const { context, back, calls } = open({
      tools: { bakers_thread_create: new Error('not your runner') },
    });
    const { screen, text } = await show(new ThreadCreateScreen(), context);
    type(screen, 'Why?', context);
    screen.handleInput('enter', context);
    await settle();
    expect(text()).toContain('not your runner');
    expect(back).not.toHaveBeenCalled();
    screen.handleInput('enter', context);
    await settle();
    expect(calls('bakers_thread_create')).toMatchObject([
      { title: 'Why?' },
      { title: 'Why?' },
    ]);
  });

  it.each<[string, Site, RegExp]>([
    [
      'the runner is offline',
      { runner: { online: false } },
      /cw-framework is offline.*Overview/s,
    ],
    [
      'the runner never started',
      { runner: null },
      /conductor was never started.*Overview/s,
    ],
    [
      'the checkout has no runner',
      { noCheckout: true },
      /No runner for this project in this checkout/,
    ],
    [
      "the runner is someone else's",
      { runner: { owner: 'someone' } },
      /belongs to someone else/,
    ],
  ])('says why it saves nothing when %s', async (_name, site, reason) => {
    const { context, calls } = open({ ...site, tools });
    const { screen, text } = await show(new ThreadCreateScreen(), context);
    expect(text()).toMatch(reason);
    type(screen, 'Why?', context);
    screen.handleInput('ctrl+s', context);
    await settle();
    expect(calls('bakers_thread_create')).toEqual([]);
    screen.handleInput('escape', context);
    expect(screen.takeAction()).toEqual({ type: 'back' });
  });
});

describe('the thread detail', () => {
  const read = (over: Record<string, unknown> = {}) => ({
    bakers_thread_read: served(over),
    bakers_thread_end: { uuid: THREAD, state: 'ended' },
  });

  it('shows the facts and the name to look for, and no message', async () => {
    const { context } = open({ tools: read() });
    const { text } = await show(new ThreadDetailScreen(), context);
    expect(text()).toMatch(/State: running$/m);
    expect(text()).toContain('Runner: cw-framework');
    expect(text()).toContain('Owner: cw');
    expect(text()).toContain('Created: 2026-12-28T10:00:00+01:00');
    expect(text()).toContain('Thread: Why is the build slow? · 1a2b3c4d');
    // The rest of the name differs between clients; the id is the same everywhere.
    expect(text()).toContain('Look for the id 1a2b3c4d');
    expect(text()).not.toContain('Reason');
  });

  it('marks running as not checked while the runner is offline', async () => {
    const { context } = open({ runner: { online: false }, tools: read() });
    const { text, keys } = await show(new ThreadDetailScreen(), context);
    expect(text()).toContain('State: running (runner offline, not checked)');
    expect(keys()).toContain('x end thread');
  });

  it('shows why the thread failed', async () => {
    const { context } = open({
      tools: read({ state: 'ended', reason: 'its terminal is gone' }),
    });
    const { text, keys } = await show(new ThreadDetailScreen(), context);
    expect(text()).toContain('Reason: its terminal is gone');
    expect(text()).not.toContain('1a2b3c4d');
    expect(keys()).not.toContain('x end thread');
  });

  it('says that the thread was created but not started, and offers end', async () => {
    const { context } = open({ tools: read({ state: 'new' }) });
    const { text, keys } = await show(new ThreadDetailScreen(), {
      ...context,
      navigationState: { startError: 'the runner is retired' },
    });
    expect(text()).toContain('State: new (created but not started)');
    expect(text()).toContain('Reason: the runner is retired');
    expect(keys()).toContain('x end thread');
  });

  it.each<[string, Site, Record<string, unknown>]>([
    ["someone else's runner", { runner: { owner: 'someone' } }, {}],
    ['another runner', {}, { conductor: 'c2' }],
    ['a deleted runner', {}, { conductor: null, conductor_label: null }],
    ['no checkout', { noCheckout: true }, {}],
  ])('offers no end with %s', async (_name, site, over) => {
    const { context } = open({ ...site, tools: read(over) });
    const { screen, keys } = await show(new ThreadDetailScreen(), context);
    expect(keys()).not.toContain('x end thread');
    expect(screen.actionForInput('x')).toBeUndefined();
  });

  it('ends the thread once it is confirmed, then shows the new state', async () => {
    const { context, calls } = open({ tools: read() });
    const { screen } = await show(new ThreadDetailScreen(), context);
    const action = screen.actionForInput('x') as {
      routeId: string;
      result: ConfirmRequest;
    };
    expect(action.routeId).toBe('confirm');
    const prompt = await action.result.prepare(context);
    expect(prompt.message).toContain('Why is the build slow?');
    expect(calls('bakers_thread_end')).toEqual([]);
    const result = await prompt.confirm?.(context, []);
    expect(calls('bakers_thread_end')).toEqual([{ thread: THREAD }]);
    screen.receiveResult(result, context);
    await settle();
    expect(calls('bakers_thread_read')).toHaveLength(2);
  });
});
