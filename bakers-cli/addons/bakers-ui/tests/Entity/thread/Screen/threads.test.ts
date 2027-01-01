import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { afterAll, describe, expect, it, vi } from 'vitest';
import { formatActionLadder } from '../../../../src/Component/footer-actions/index.js';
import { createSessionStore } from '../../../../src/Data/session-store.js';
import { ThreadCreateScreen } from '../../../../src/Entity/thread/Screen/thread-create.js';
import { ThreadDetailScreen } from '../../../../src/Entity/thread/Screen/thread-detail.js';
import { ThreadEditScreen } from '../../../../src/Entity/thread/Screen/thread-edit.js';
import { ThreadsScreen } from '../../../../src/Entity/thread/Screen/threads.js';
import { TicketDetailScreen } from '../../../../src/Entity/ticket/Screen/ticket-detail.js';
import { TicketThreadsScreen } from '../../../../src/Entity/ticket/Screen/ticket-threads.js';
import type { AsyncScreen } from '../../../../src/Screen/async-screen.js';
import type { ConfirmRequest } from '../../../../src/Screen/confirm-dialog.js';
import type { ScreenContext } from '../../../../src/Screen/screen.js';
import type {
  DropshClient,
  TicketDetailDocument,
} from '../../../../src/types.js';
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
  /** The names of the workspace's labels, or why they cannot be read. */
  labels?: string[] | Error;
  /** Open outside a checkout. */
  noCheckout?: boolean;
  tools?: Record<string, unknown>;
  ticket?: TicketDetailDocument;
}

/** A screen context over a site with one runner of this checkout and the given tool answers. */
function open({
  runner = {},
  labels = [],
  noCheckout,
  tools = {},
  ticket,
}: Site = {}) {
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
      // A copy, as from a site: a shared object would hide a stale one.
      if (path.startsWith('bb_ticket/')) return structuredClone(ticket);
      return { data: [user] };
    },
    collection: (path: string) => {
      const c = {
        where: () => c,
        whereIn: () => c,
        sort: () => c,
        page: () => c,
        first: async () => toResource(user),
        list: async () => {
          if (path !== 'bb_term/label') return [toResource(user)];
          if (labels instanceof Error) throw labels;
          return labels.map((name, i) =>
            toResource({
              id: `label-${i}`,
              type: 'bb_term--label',
              attributes: { name },
            }),
          );
        },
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

/** Ticket BB-1 of the project, of the given type and with that many readable children. */
const ticketOf = (type = 'feature', children = 0): TicketDetailDocument => {
  const subs = Array.from({ length: children }, (_, i) => ({
    type: 'bb_ticket--bb_ticket',
    id: `sub-${i}`,
    attributes: { identifier: `BB-${i + 2}`, title: 'Child', state: 'plan' },
  }));
  return {
    data: {
      id: 'k1',
      type: 'bb_ticket--bb_ticket',
      attributes: { identifier: 'BB-1', title: 'Checkout', state: 'plan' },
      relationships: {
        project_id: { data: { id: 'p1' } },
        ticket_type: { data: { id: 'type-1' } },
        sub_tickets: { data: subs.map(({ id }) => ({ id })) },
      },
    },
    included: [
      {
        type: 'bb_project--bb_project',
        id: 'p1',
        attributes: { name: 'bakers' },
      },
      { type: 'bb_term--type', id: 'type-1', attributes: { name: type } },
      ...subs,
    ],
  };
};

/** `open()` at the ticket, whose routes carry no project, with the session's store. */
function openTicket(site: Site) {
  const opened = open({ ticket: ticketOf(), ...site });
  const { project: _project, ...context } = opened.context;
  return {
    ...opened,
    context: {
      ...context,
      params: { ticketId: 'k1' },
      store: createSessionStore(),
    },
  };
}
const PROJECT = { projectId: 'p1', projectName: 'bakers' };
const atTicket = (over: Record<string, unknown> = {}) =>
  served({ ticket: 'BB-1', ...over });
const listOf = (threads: unknown[], next_offset: number | null = null) => ({
  bakers_thread_list: { threads, next_offset },
});

describe("a ticket's Threads tab", () => {
  it('lists its threads page by page and opens one', async () => {
    const { context, navigate, calls } = openTicket({
      tools: listOf([atTicket()], 20),
    });
    const { screen, text } = await show(new TicketThreadsScreen(), context);
    expect(text()).toMatch(/Why is the build slow\?\s+cw-framework\s+running/);
    expect(screen.present(context).title).toBe('BB-1 · Checkout');
    screen.handleInput('enter', context);
    expect(navigate).toHaveBeenCalledWith('thread.detail', {
      ...PROJECT,
      threadId: THREAD,
    });
    screen.handleInput('right', context);
    await settle();
    expect(calls('bakers_thread_list')).toEqual([
      { project: 'p1', ticket: 'k1', limit: 20, offset: 0 },
      { project: 'p1', ticket: 'k1', limit: 20, offset: 20 },
    ]);
  });

  it('says that there are none and creates one about the ticket', async () => {
    const { context, navigate } = openTicket({ tools: listOf([]) });
    const { screen, text, keys } = await show(
      new TicketThreadsScreen(),
      context,
    );
    expect(text()).toContain('No threads at this ticket.');
    expect(keys()).toContain('n new thread');
    screen.handleInput('n', context);
    expect(navigate).toHaveBeenCalledWith('thread.create', {
      ...PROJECT,
      ticketId: 'k1',
    });
    screen.receiveResult({ type: 'thread-created', id: 't9' }, context);
    expect(navigate).toHaveBeenLastCalledWith(
      'thread.detail',
      { ...PROJECT, threadId: 't9' },
      undefined,
    );
  });

  it("offers no form beside someone else's runner", async () => {
    const { context, navigate } = openTicket({
      runner: { owner: 'someone' },
      tools: listOf([atTicket()]),
    });
    const { screen, text, keys } = await show(
      new TicketThreadsScreen(),
      context,
    );
    expect(text()).toContain('Why is the build slow?');
    expect(keys()).not.toContain('n new thread');
    screen.handleInput('n', context);
    expect(navigate).not.toHaveBeenCalled();
  });

  it.each<[string, unknown, RegExp]>([
    [
      'refuses the ticket',
      new Error('ticket: This input is not defined for the tool.'),
      /not available: ticket: This input is not defined/,
    ],
    [
      'ignores the ticket',
      { threads: [atTicket(), served()], next_offset: null },
      /not available: .*too old/,
    ],
  ])('says so when an older site %s, and lists nothing', async (_name, answer, message) => {
    const { context } = openTicket({ tools: { bakers_thread_list: answer } });
    const { screen, text, keys } = await show(
      new TicketThreadsScreen(),
      context,
    );
    expect(text()).toMatch(message);
    expect(text()).not.toContain('Why is the build slow?');
    expect(keys()).not.toContain('n new thread');
    expect(screen.renderNonInteractive(context).join('\n')).toMatch(message);
  });

  it('reads the ticket again with its threads on reload', async () => {
    const ticket = ticketOf();
    const { context, calls } = openTicket({ ticket, tools: listOf([]) });
    const { screen } = await show(new TicketThreadsScreen(), context);
    expect(screen.present(context).title).toBe('BB-1 · Checkout');
    Object.assign(ticket.data?.attributes ?? {}, { title: 'Payment' });
    await screen.reload(context);
    expect(screen.present(context).title).toBe('BB-1 · Payment');
    expect(calls('bakers_thread_list')).toHaveLength(2);
  });

  it('stays with its ticket when the answer for the one left before arrives', async () => {
    const { context, navigate } = openTicket({ tools: listOf([]) });
    const other = ticketOf();
    Object.assign(other.data ?? {}, {
      id: 'k2',
      attributes: { identifier: 'BB-9', title: 'Refund', state: 'plan' },
    });
    let visited = 'k1';
    const visit = (ticketId: string): ScreenContext => ({
      ...context,
      params: { ticketId },
      isActive: () => visited === ticketId,
    });
    const { screen } = await show(new TicketThreadsScreen(), visit('k1'));
    let answer = (_: TicketDetailDocument) => {};
    const client = context.services?.client as DropshClient;
    const get = client.get.bind(client);
    client.get = (async (path: string) => {
      if (path.endsWith('/k1'))
        return new Promise((resolve) => {
          answer = resolve;
        });
      return path.endsWith('/k2') ? structuredClone(other) : get(path);
    }) as DropshClient['get'];
    void screen.reload(visit('k1'));
    screen.leave();
    visited = 'k2';
    const second = visit('k2');
    await show(screen, second);
    answer(ticketOf());
    await settle();
    expect(screen.present(second).title).toBe('BB-9 · Refund');
    screen.handleInput('n', second);
    expect(navigate).toHaveBeenLastCalledWith('thread.create', {
      ...PROJECT,
      ticketId: 'k2',
    });
  });

  it('prints its rows when piped', async () => {
    const { context } = openTicket({ tools: listOf([atTicket()]) });
    const { screen } = await show(new TicketThreadsScreen(), context);
    const lines = screen.renderNonInteractive(context).join('\n');
    expect(lines).toMatch(/Threads[\s\S]*Why is the build slow\?/);
  });
});

describe('the create key of a Threads tab', () => {
  const mine = {};
  const foreign = { owner: 'someone' };
  it.each([
    ['project', 'shows', mine, foreign],
    ['project', 'hides', foreign, mine],
    ['ticket', 'shows', mine, foreign],
    ['ticket', 'hides', foreign, mine],
  ])("on a %s's tab, a late answer of the one left before never %s it", async (tab, _name, left, shown) => {
    const at = (id: string, runner: Site['runner']) => {
      const site = { runner, tools: listOf([]) };
      const { context } = tab === 'ticket' ? openTicket(site) : open(site);
      return {
        ...context,
        params: { ...context.params, [`${tab}Id`]: id },
      } as ScreenContext;
    };
    const first = at('k1', left);
    const second = at('k2', shown);
    const { screen } = await show(
      tab === 'ticket' ? new TicketThreadsScreen() : new ThreadsScreen(),
      first,
    );
    let answer = (_: Record<string, unknown>) => {};
    vi.mocked(
      (first.services as { client: DropshClient }).client.callTool,
    ).mockImplementationOnce(
      () =>
        new Promise((resolve) => {
          answer = resolve;
        }),
    );
    void screen.reload(first);
    await settle();
    screen.leave();
    const { keys: keysAtSecond } = await show(screen, second);
    const before = keysAtSecond();
    expect(before.includes('n new thread')).toBe(shown === mine);
    answer({ threads: [], next_offset: null });
    await settle();
    expect(keysAtSecond()).toBe(before);
  });
});

describe("the threads on a ticket's Overview", () => {
  it.each([
    ['an epic', ticketOf('epic')],
    ['a ticket with children', ticketOf('feature', 1)],
  ])('show the newest three and the create action at %s', async (_name, ticket) => {
    const { context, navigate, calls } = openTicket({
      ticket,
      tools: listOf(
        [atTicket(), atTicket({ uuid: 't2' }), atTicket({ uuid: 't3' })],
        3,
      ),
    });
    const { screen, text, keys } = await show(
      new TicketDetailScreen(),
      context,
    );
    expect(calls('bakers_thread_list')).toEqual([
      { project: 'p1', ticket: 'k1', limit: 3, offset: 0 },
    ]);
    expect(text()).toContain('Threads · newest 3');
    expect(text()).toContain('Why is the build slow? · cw-framework · running');
    expect(keys()).toContain('n new thread');
    expect(screen.actionForInput('n', context, context)).toEqual({
      type: 'navigate',
      routeId: 'thread.create',
      params: { ...PROJECT, ticketId: 'k1' },
    });
    const row = screen
      .contentProps(context)
      .model.selectableKeys.indexOf(`thread:${THREAD}`);
    expect(screen.activate(row, context)).toBe(true);
    expect(navigate).toHaveBeenLastCalledWith('thread.detail', {
      ...PROJECT,
      threadId: THREAD,
    });
    screen.receiveResult(
      { type: 'thread-created', id: 't9', startError: 'retired' },
      context,
    );
    expect(navigate).toHaveBeenLastCalledWith(
      'thread.detail',
      { ...PROJECT, threadId: 't9' },
      { startError: 'retired' },
    );
  });

  it('say that an epic has none yet', async () => {
    const { context } = openTicket({
      ticket: ticketOf('epic'),
      tools: listOf([]),
    });
    const { text } = await show(new TicketDetailScreen(), context);
    expect(text()).toContain('Threads · none yet');
  });

  it('are read again on reload', async () => {
    const tools = listOf([]);
    const { context, calls } = openTicket({ ticket: ticketOf('epic'), tools });
    const { screen, text } = await show(new TicketDetailScreen(), context);
    Object.assign(tools, listOf([atTicket()]));
    screen.reload(context);
    await settle();
    expect(calls('bakers_thread_list')).toHaveLength(2);
    expect(text()).toContain('Why is the build slow?');
  });

  const parent = ticketOf('feature', 1);
  it.each<
    [
      string,
      (
        screen: TicketDetailScreen,
        at: ScreenContext,
        ticket: TicketDetailDocument,
      ) => unknown,
    ]
  >([
    ['on reload', (screen, at) => screen.reload(at)],
    [
      'on return from its reloaded Threads tab',
      async (screen, at, ticket) => {
        screen.leave();
        // The tab includes no children, so its answer only refers to them.
        ticket.included = ticketOf().included;
        const tab = new TicketThreadsScreen();
        tab.enter(at);
        await settle();
        await tab.reload(at);
        tab.leave();
        ticket.included = parent.included;
        screen.enter(at);
      },
    ],
  ])('appear with the first child %s', async (_name, again) => {
    const ticket = ticketOf();
    const { context } = openTicket({ ticket, tools: listOf([]) });
    const { screen, text, keys } = await show(
      new TicketDetailScreen(),
      context,
    );
    expect(text()).not.toContain('Threads');
    Object.assign(ticket, structuredClone(parent));
    await again(screen, context, ticket);
    await settle();
    expect(text()).toContain('Sub-tickets');
    expect(text()).toContain('Threads · none yet');
    expect(keys()).toContain('n new thread');
  });

  it('are neither read nor offered at another ticket', async () => {
    const { context, calls } = openTicket({ tools: listOf([atTicket()]) });
    const { screen, text, keys } = await show(
      new TicketDetailScreen(),
      context,
    );
    expect(calls('bakers_thread_list')).toEqual([]);
    expect(text()).not.toContain('Threads');
    expect(keys()).not.toContain('n new thread');
    expect(screen.actionForInput('n', context, context)).toBeUndefined();
  });

  it("offer no create beside someone else's runner", async () => {
    const { context } = openTicket({
      ticket: ticketOf('epic'),
      runner: { owner: 'someone' },
      tools: listOf([atTicket()]),
    });
    const { screen, text, keys } = await show(
      new TicketDetailScreen(),
      context,
    );
    expect(text()).toContain('Why is the build slow?');
    expect(keys()).not.toContain('n new thread');
    expect(screen.actionForInput('n', context, context)).toBeUndefined();
  });

  it('are left out when they cannot be read, and the page stays', async () => {
    const { context } = openTicket({
      ticket: ticketOf('epic', 1),
      tools: { bakers_thread_list: new Error('no such input') },
    });
    const { text, keys } = await show(new TicketDetailScreen(), context);
    expect(text()).toContain('Sub-tickets');
    expect(text()).not.toContain('Threads');
    expect(keys()).not.toContain('n new thread');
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

  it('creates the thread about the ticket it was opened at', async () => {
    const { context, calls } = open({ tools });
    const at = { ...context, params: { ...context.params, ticketId: 'k1' } };
    const { screen } = await show(new ThreadCreateScreen(), at);
    type(screen, 'Why?', at);
    screen.handleInput('enter', at);
    await settle();
    expect(calls('bakers_thread_create')).toEqual([
      { conductor: 'c1', title: 'Why?', ticket: 'k1' },
    ]);
  });

  const LABELS = ['agent:opus-high', 'docs', 'runtime:box'];
  const press = (
    screen: ThreadCreateScreen,
    context: ScreenContext,
    ...keys: string[]
  ) => {
    for (const key of keys) screen.handleInput(key, context);
  };
  const atTicketOf = (context: ScreenContext) => ({
    ...context,
    params: { ...context.params, ticketId: 'k1' },
  });

  it('starts without a worktree and with no label selected', async () => {
    const { context } = open({ tools, labels: LABELS });
    const { text, keys } = await show(new ThreadCreateScreen(), context);
    expect(text()).toMatch(/Worktree:?\s+< no >/);
    for (const label of LABELS) expect(text()).toContain(`[ ] ${label}`);
    expect(text()).not.toContain('[x]');
    for (const key of ['↑↓ field', '←→ change', 'Space select', 'Enter create'])
      expect(keys()).toContain(key);
  });

  it.each([
    ['in a project', (context: ScreenContext) => context, {}],
    ['at a ticket', atTicketOf, { ticket: 'k1' }],
  ])('creates the thread with the chosen labels and worktree %s', async (_name, where, extra) => {
    const { context, calls } = open({ tools, labels: LABELS });
    const at = where(context);
    const { screen, text } = await show(new ThreadCreateScreen(), at);
    type(screen, 'Why?', at);
    press(screen, at, 'tab', 'tab', 'right');
    press(screen, at, 'down', ' ', 'right', 'right', ' ');
    expect(text()).toMatch(/Worktree:?\s+< yes >/);
    expect(text()).toContain('[x] agent:opus-high');
    expect(text()).toContain('[ ] docs');
    expect(text()).toContain('[x] runtime:box');
    press(screen, at, 'enter');
    await settle();
    expect(calls('bakers_thread_create')).toEqual([
      {
        conductor: 'c1',
        title: 'Why?',
        labels: ['agent:opus-high', 'runtime:box'],
        worktree: true,
        ...extra,
      },
    ]);
  });

  it.each([
    ['Title', []],
    ['Worktree', ['tab', 'tab']],
    ['Labels', ['tab', 'tab', 'tab']],
  ])('creates with Enter from %s', async (_field, moves) => {
    const { context, calls } = open({ tools, labels: LABELS });
    const { screen } = await show(new ThreadCreateScreen(), context);
    type(screen, 'Why?', context);
    press(screen, context, ...moves, 'enter');
    await settle();
    expect(calls('bakers_thread_create')).toEqual([
      { conductor: 'c1', title: 'Why?' },
    ]);
  });

  it('breaks the line with Enter in Context and creates with Ctrl+S', async () => {
    const { context, calls } = open({ tools, labels: LABELS });
    const { screen } = await show(new ThreadCreateScreen(), context);
    type(screen, 'Why?', context);
    press(screen, context, 'tab');
    type(screen, 'a', context);
    press(screen, context, 'enter');
    type(screen, 'b', context);
    await settle();
    expect(calls('bakers_thread_create')).toEqual([]);
    press(screen, context, 'ctrl+s');
    await settle();
    expect(calls('bakers_thread_create')).toEqual([
      { conductor: 'c1', title: 'Why?', context: 'a\nb' },
    ]);
  });

  it('is empty again when it is reopened', async () => {
    const { context } = open({ tools, labels: LABELS });
    const { screen, text } = await show(new ThreadCreateScreen(), context);
    type(screen, 'Why?', context);
    press(screen, context, 'tab', 'tab', 'right', 'tab', ' ');
    screen.leave();
    screen.enter(context);
    await settle();
    expect(text()).not.toContain('Why?');
    expect(text()).toMatch(/Worktree:?\s+< no >/);
    expect(text()).toContain('[ ] agent:opus-high');
    expect(text()).not.toContain('[x]');
  });

  it('says that the labels could not be read and still creates without', async () => {
    const { context, calls } = open({
      tools,
      labels: new Error('403 Forbidden'),
    });
    const { screen, text } = await show(new ThreadCreateScreen(), context);
    const shown = text().replace(/\s+/g, ' ');
    expect(shown).toContain('Labels could not be loaded: 403 Forbidden');
    expect(shown).toContain('A thread without labels can still be created.');
    type(screen, 'Why?', context);
    press(screen, context, 'enter');
    await settle();
    expect(calls('bakers_thread_create')).toEqual([
      { conductor: 'c1', title: 'Why?' },
    ]);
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

  it('keeps the line breaks of a pasted context, not of a title', async () => {
    const { context, calls } = open({ tools });
    const { screen, text } = await show(new ThreadCreateScreen(), context);
    screen.handlePaste('Why so?', context, 'Why\nso?');
    press(screen, context, 'tab');
    screen.handlePaste('Goal State', context, 'Goal\nState');
    expect(text()).toContain('Context');
    press(screen, context, 'ctrl+s');
    await settle();
    expect(calls('bakers_thread_create')).toEqual([
      { conductor: 'c1', title: 'Why so?', context: 'Goal\nState' },
    ]);
  });

  it('refuses a context that is too long', async () => {
    const { context, calls } = open({ tools });
    const { screen, text } = await show(new ThreadCreateScreen(), context);
    type(screen, 'Why?', context);
    press(screen, context, 'tab');
    screen.handlePaste('a'.repeat(8001), context);
    press(screen, context, 'ctrl+s');
    await settle();
    expect(text()).toContain('8001');
    expect(calls('bakers_thread_create')).toEqual([]);
  });

  it('saves nothing without a title', async () => {
    const { context, calls } = open({ tools });
    const { screen, text } = await show(new ThreadCreateScreen(), context);
    screen.handleInput('enter', context);
    await settle();
    expect(text()).toContain('Enter a title.');
    expect(calls('bakers_thread_create')).toEqual([]);
  });

  it("keeps every entry beside the site's refusal", async () => {
    const { context, back, calls } = open({
      labels: LABELS,
      tools: { bakers_thread_create: new Error('not your runner') },
    });
    const { screen, text } = await show(new ThreadCreateScreen(), context);
    type(screen, 'Why?', context);
    press(screen, context, 'tab', 'tab', 'right', 'tab', ' ', 'enter');
    await settle();
    expect(text()).toContain('not your runner');
    expect(back).not.toHaveBeenCalled();
    screen.handleInput('enter', context);
    await settle();
    expect(calls('bakers_thread_create')).toMatchObject([
      { title: 'Why?', labels: ['agent:opus-high'], worktree: true },
      { title: 'Why?', labels: ['agent:opus-high'], worktree: true },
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
    bakers_thread_resume: { uuid: THREAD, state: 'waiting' },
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
    expect(text()).not.toContain('Ticket');
  });

  it('names its ticket', async () => {
    const { context } = open({ tools: read({ ticket: 'BB-1' }) });
    const { text } = await show(new ThreadDetailScreen(), context);
    expect(text()).toContain('Ticket: BB-1');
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
  ])('offers no end, resume or edit with %s', async (_name, site, over) => {
    for (const state of ['running', 'ended']) {
      const { context } = open({ ...site, tools: read({ ...over, state }) });
      const { screen, keys } = await show(new ThreadDetailScreen(), context);
      expect(keys()).not.toMatch(/(end|resume|edit) thread/);
      for (const key of ['x', 'r', 'e'])
        expect(screen.actionForInput(key, context)).toBeUndefined();
    }
  });

  it('resumes an ended thread once it is confirmed, then shows the new state', async () => {
    const { context, calls } = open({ tools: read({ state: 'ended' }) });
    const { screen, keys } = await show(new ThreadDetailScreen(), context);
    expect(keys()).toContain('r resume thread');
    expect(screen.actionForInput('x', context)).toBeUndefined();
    const action = screen.actionForInput('r', context) as {
      result: ConfirmRequest;
    };
    const prompt = await action.result.prepare(context);
    expect(prompt.message).toContain('Why is the build slow?');
    expect(calls('bakers_thread_resume')).toEqual([]);
    const result = await prompt.confirm?.(context, []);
    expect(calls('bakers_thread_resume')).toEqual([{ thread: THREAD }]);
    screen.receiveResult(result, context);
    await settle();
    expect(calls('bakers_thread_read')).toHaveLength(2);
  });

  it.each([
    'new',
    'waiting',
    'running',
  ])('offers no resume while the thread is %s', async (state) => {
    const { context } = open({ tools: read({ state }) });
    const { screen, keys } = await show(new ThreadDetailScreen(), context);
    expect(keys()).not.toContain('resume thread');
    expect(screen.actionForInput('r', context)).toBeUndefined();
  });

  it('ends the thread once it is confirmed, then shows the new state', async () => {
    const { context, calls } = open({ tools: read() });
    const { screen } = await show(new ThreadDetailScreen(), context);
    const action = screen.actionForInput('x', context) as {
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

  it.each<[string, Site, Record<string, unknown>, boolean]>([
    ['a new thread', {}, { state: 'new' }, true],
    ['an ended thread', {}, { state: 'ended' }, true],
    ['a waiting thread', {}, { state: 'waiting' }, false],
    ['a running thread', {}, { state: 'running' }, false],
    [
      "a thread on someone else's runner",
      { runner: { owner: 'someone' } },
      { state: 'ended' },
      false,
    ],
    // Who may do it is the server's answer: only the thread's own owner.
    [
      'a thread without a runner',
      { noCheckout: true },
      { state: 'ended', conductor: null, conductor_label: null },
      true,
    ],
  ])('offers delete for %s only when it can be deleted (%#)', async (_name, site, over, offered) => {
    const { context } = open({ ...site, tools: read(over) });
    const { screen, keys } = await show(new ThreadDetailScreen(), context);
    expect(keys().includes('d delete thread')).toBe(offered);
    expect(screen.actionForInput('d', context) !== undefined).toBe(offered);
  });

  it.each([
    ['goes back', true],
    ['opens the list when there is nowhere to go back to', false],
  ])('deletes the thread once it is confirmed, then %s', async (_name, went) => {
    const { context, calls, back, navigate } = open({
      tools: {
        ...read({
          state: 'ended',
          worktree: '/w/t1',
          worktree_reason: 'it holds unsaved work',
        }),
        bakers_thread_delete: {},
      },
    });
    const { screen } = await show(new ThreadDetailScreen(), context);
    const action = screen.actionForInput('d', context) as {
      result: ConfirmRequest;
    };
    const prompt = await action.result.prepare(context);
    expect(prompt.message).toContain('Why is the build slow?');
    expect(prompt.detail).toContain('can no longer be resumed');
    expect(prompt.detail).toContain('/w/t1');
    expect(prompt.detail).toContain('it holds unsaved work');
    expect(calls('bakers_thread_delete')).toEqual([]);
    const result = await prompt.confirm?.(context, []);
    expect(calls('bakers_thread_delete')).toEqual([{ thread: THREAD }]);
    back.mockReturnValue(went);
    screen.receiveResult(result, context);
    expect(back).toHaveBeenCalledOnce();
    if (went) expect(navigate).not.toHaveBeenCalled();
    else
      expect(navigate).toHaveBeenCalledExactlyOnceWith(
        'project.threads',
        context.params,
      );
  });

  it('names no worktree when none was kept', async () => {
    const { context } = open({ tools: read({ state: 'ended' }) });
    const { screen } = await show(new ThreadDetailScreen(), context);
    const action = screen.actionForInput('d', context) as {
      result: ConfirmRequest;
    };
    expect((await action.result.prepare(context)).detail).not.toContain(
      'worktree',
    );
  });

  it.each([
    'new',
    'waiting',
    'running',
    'ended',
  ])('opens the edit form while the thread is %s', async (state) => {
    const { context } = open({ tools: read({ state }) });
    const { screen, keys } = await show(new ThreadDetailScreen(), context);
    expect(keys()).toContain('e edit thread');
    expect(screen.actionForInput('e', context)).toMatchObject({
      type: 'navigate',
      routeId: 'thread.edit',
      params: { threadId: THREAD },
    });
  });
});

describe('the edit form', () => {
  const tools = (over: Record<string, unknown>, update: unknown = {}) => ({
    bakers_thread_read: served(over),
    bakers_thread_update: update,
  });
  const press = (
    screen: ThreadEditScreen,
    context: ScreenContext,
    ...keys: string[]
  ) => {
    for (const key of keys) screen.handleInput(key, context);
  };

  it('changes title and context of a new thread', async () => {
    const { context, back, calls } = open({
      tools: tools({ state: 'new', context: 'Goal' }),
    });
    const { screen, text } = await show(new ThreadEditScreen(), context);
    expect(text()).toContain('Goal');
    press(screen, context, '!', 'tab', 'enter');
    screen.handlePaste('a b', context, 'a\nb');
    press(screen, context, 'ctrl+s', 'ctrl+s');
    await settle();
    expect(calls('bakers_thread_update')).toEqual([
      {
        thread: THREAD,
        title: 'Why is the build slow?!',
        context: 'Goal\na\nb',
      },
    ]);
    expect(back).toHaveBeenCalledExactlyOnceWith({ type: 'thread-moved' });
  });

  it('changes only the title once the thread was started', async () => {
    const { context, calls } = open({
      tools: tools({ state: 'running', context: 'Goal' }),
    });
    const { screen, text } = await show(new ThreadEditScreen(), context);
    expect(text()).not.toContain('Goal');
    press(screen, context, '!', 'enter');
    await settle();
    expect(calls('bakers_thread_update')).toEqual([
      { thread: THREAD, title: 'Why is the build slow?!' },
    ]);
  });

  it('writes nothing when nothing changed or the form is closed', async () => {
    const { context, calls } = open({ tools: tools({ state: 'new' }) });
    const { screen } = await show(new ThreadEditScreen(), context);
    press(screen, context, 'ctrl+s');
    expect(screen.takeAction()).toEqual({ type: 'back' });
    press(screen, context, '!', 'escape');
    expect(screen.takeAction()).toEqual({ type: 'back' });
    await settle();
    expect(calls('bakers_thread_update')).toEqual([]);
  });

  it('refuses an empty title and a context that is too long', async () => {
    const { context, calls } = open({
      tools: tools({ state: 'new', title: 'a' }),
    });
    const { screen, text } = await show(new ThreadEditScreen(), context);
    press(screen, context, 'backspace', 'ctrl+s');
    expect(text()).toContain('Enter a title.');
    press(screen, context, 'a', 'tab');
    screen.handlePaste('a'.repeat(8001), context);
    press(screen, context, 'ctrl+s');
    expect(text()).toContain('8001');
    await settle();
    expect(calls('bakers_thread_update')).toEqual([]);
  });

  it("keeps the entries beside the site's refusal", async () => {
    const { context, back } = open({
      tools: tools({ state: 'new' }, new Error('the thread was started')),
    });
    const { screen, text } = await show(new ThreadEditScreen(), context);
    press(screen, context, '!', 'ctrl+s');
    await settle();
    expect(text()).toContain('the thread was started');
    press(screen, context, 'tab'); // the field in use draws itself, not as text
    expect(text()).toContain('slow?!');
    expect(back).not.toHaveBeenCalled();
  });
});
