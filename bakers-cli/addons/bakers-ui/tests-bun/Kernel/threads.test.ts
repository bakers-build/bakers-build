import { expect, it } from 'bun:test';
import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import type { ConductorProcessHost } from '../../src/Entity/conductor/Data/process.js';
import type { DropshClient, ResolvedRoute } from '../../src/types.js';
import { type BootedTui, bootTui, settle } from '../tui-harness.js';

const ME = '7ec10a10-9703-4f6b-8ae1-7087315d2471';
const PROJECT = 'pppppppp-0000-0000-0000-000000000001';
const THREAD = '1a2b3c4d-0000-4000-8000-000000000001';
const EPIC = {
  data: {
    id: 'epic-1',
    type: 'bb_ticket--bb_ticket',
    attributes: { identifier: 'BB-1', title: 'New checkout', state: 'plan' },
    relationships: {
      project_id: { data: { id: PROJECT } },
      ticket_type: { data: { id: 'type-epic' } },
    },
  },
  included: [
    {
      id: PROJECT,
      type: 'bb_project--bb_project',
      attributes: { name: 'bakers' },
    },
    { id: 'type-epic', type: 'bb_term--type', attributes: { name: 'epic' } },
  ],
};

interface SiteOptions {
  /** The names of the workspace's labels. */
  labels?: string[];
  /** Why the site refuses to create a thread. */
  refusal?: string;
  /** Why the site refuses to resume a thread, one per try. */
  resumeRefusals?: string[];
  /** Why the site refuses to delete a thread, one per try. */
  deleteRefusals?: string[];
  /** What each create call carried. */
  created?: Record<string, unknown>[];
}

/** A site that keeps one project's threads, with one online runner of `root`. */
function site(
  root: string,
  {
    labels = [],
    refusal,
    resumeRefusals = [],
    deleteRefusals = [],
    created = [],
  }: SiteOptions,
) {
  const threads: Record<string, unknown>[] = [];
  const runner = {
    id: 'c1',
    type: 'bb_conductor--bb_conductor',
    attributes: {
      label: 'cw-framework',
      status: 'online',
      workspace_root: root,
      last_seen: new Date().toISOString(),
      lease_expires_at: new Date(Date.now() + 300_000).toISOString(),
      conductor_name: 'conductor',
    },
    relationships: {
      machine: { data: { id: 'm1', type: 'bb_machine' } },
      owner_user_id: { data: { id: ME, type: 'user' } },
      project_id: { data: { id: PROJECT } },
    },
  };
  const included = [
    {
      id: 'm1',
      type: 'bb_machine--bb_machine',
      attributes: { host_key: 'host-a' },
    },
  ];
  const callTool = async (name: string, args: Record<string, unknown>) => {
    const thread = threads[0] ?? {};
    if (name === 'bakers_thread_list') return { threads, next_offset: null };
    if (name === 'bakers_thread_create') {
      created.push(args);
      if (refusal) throw new Error(refusal);
      threads.unshift({
        uuid: THREAD,
        title: args.title,
        context: args.context ?? null,
        ticket: args.ticket === 'epic-1' ? 'BB-1' : null,
        state: 'new',
        conductor: args.conductor,
        conductor_label: 'cw-framework',
        owner: 'cw',
        created: '2026-12-28T10:00:00+01:00',
        reason: null,
      });
    }
    if (name === 'bakers_thread_start') thread.state = 'running';
    if (name === 'bakers_thread_end') thread.state = 'ended';
    if (name === 'bakers_thread_resume') {
      const reason = resumeRefusals.shift();
      if (reason) throw new Error(reason);
      thread.state = 'waiting';
    }
    if (name === 'bakers_thread_update') Object.assign(thread, args);
    if (name === 'bakers_thread_delete') {
      const reason = deleteRefusals.shift();
      if (reason) throw new Error(reason);
      threads.shift();
    }
    return threads[0] ?? {};
  };
  const user = { id: ME, type: 'user--user', attributes: { name: 'cw' } };
  const collection = (path: string) => {
    const c = {
      where: () => c,
      whereIn: () => c,
      sort: () => c,
      page: () => c,
      first: async () => null,
      list: async () =>
        path === 'bb_term/label'
          ? labels.map((name) => ({
              id: `id of ${name}`,
              attr: (key: string) => (key === 'name' ? name : undefined),
            }))
          : [],
    };
    return c;
  };
  return {
    callTool,
    collection,
    get: async (path: string) => {
      if (path.startsWith('bb_conductor/bb_conductor/'))
        return { data: runner, included };
      if (path.startsWith('bb_ticket/bb_ticket/')) return EPIC;
      if (path.startsWith('bb_conductor')) return { data: [runner], included };
      return { data: path.startsWith('user') ? [user] : [] };
    },
  } as unknown as DropshClient;
}

const draw = async (tui: BootedTui) => {
  for (let i = 0; i < 4; i += 1) await settle();
  await tui.renderOnce();
};

/** `bakers ui` opened at a route, in a checkout with one online runner. */
async function boot(
  route: ResolvedRoute,
  options: SiteOptions = {},
  rows?: number,
) {
  const root = mkdtempSync(join(tmpdir(), 'threads-tui-'));
  mkdirSync(join(root, '.git'));
  const bakersDir = join(root, '.bakers');
  mkdirSync(bakersDir);
  writeFileSync(
    join(bakersDir, 'project.config.js'),
    "export default { project: { name: 'bakers' } };\n",
  );
  const tui = await bootTui({
    services: {
      client: site(root, options),
      baseUrl: 'http://web',
      currentUser: ME,
      bakersDir,
    },
    columns: 140,
    ...(rows ? { rows } : {}),
    tui: {
      route,
      conductorProcess: {
        thisHostKey: async () => 'host-a',
      } as unknown as ConductorProcessHost,
    },
  });
  return {
    tui,
    stop: async () => {
      await tui.stop();
      rmSync(root, { recursive: true });
    },
  };
}

it("a thread is created from an epic's Overview and listed in its Threads tab", async () => {
  const { tui, stop } = await boot({
    screen: 'ticket',
    ticketId: 'epic-1',
    view: 'full',
  });
  try {
    await draw(tui);
    expect(tui.frame()).toContain('Threads · none yet');
    expect(tui.frame()).toContain('n:New thread');
    await tui.press('n');
    await draw(tui);
    expect(tui.frame()).toContain('Runs on cw-framework');
    for (const key of 'Split it') await tui.press(key);
    await tui.press('\r');
    await draw(tui);
    expect(tui.frame()).toContain('State: running');
    expect(tui.frame()).toContain('Ticket: BB-1');

    await tui.press('\x1b');
    await draw(tui);
    expect(tui.frame()).toContain('[Overview]');
    expect(tui.frame()).toContain('Split it · cw-framework · running');
    for (let i = 0; i < 2; i += 1) await tui.press('\t');
    await draw(tui);
    expect(tui.frame()).toContain('[Threads]');
    expect(tui.frame()).toContain('BB-1 · New checkout');
    expect(tui.frame()).toMatch(/Split it\s+cw-framework\s+running/);
  } finally {
    await stop();
  }
});

it('a thread is created, shown, ended and resumed from the Threads tab', async () => {
  const { tui, stop } = await boot(
    { screen: 'project', projectId: PROJECT, projectName: 'bakers' },
    { resumeRefusals: ['the last run is still open'] },
  );
  try {
    // By click, found where the bar draws it, then away and back by key.
    const bar = tui.rows().findIndex((row) => row.includes('[Overview]'));
    await tui.mockMouse.click((tui.rows()[bar] ?? '').indexOf('Threads'), bar);
    await draw(tui);
    expect(tui.frame()).toContain('[Threads]');
    expect(tui.frame()).toContain('No threads in this project.');
    await tui.press('\t');
    expect(tui.frame()).toContain('[Runners]');
    for (let i = 0; i < 4; i += 1) await tui.press('\t');
    expect(tui.frame()).toContain('[Threads]');

    await tui.press('n');
    await draw(tui);
    expect(tui.frame()).toContain('New thread');
    expect(tui.frame()).toContain('Runs on cw-framework');
    for (const key of 'Why slow?') await tui.press(key);
    expect(tui.frame()).toContain('Why slow?');
    await tui.press('\r');
    await draw(tui);
    expect(tui.frame()).toContain('State: running');
    expect(tui.frame()).toContain('Thread: Why slow? · 1a2b3c4d');

    await tui.press('x');
    await draw(tui);
    expect(tui.frame()).toContain('End the thread "Why slow?"?');
    await tui.press('\r');
    await draw(tui);
    expect(tui.frame()).toContain('State: ended');
    expect(tui.frame()).not.toContain('end thread');

    await tui.press('\x1b');
    await draw(tui);
    expect(tui.frame()).toContain('[Threads]');
    expect(tui.frame()).toMatch(/Why slow\?\s+cw-framework\s+ended/);
    // Only the detail resumes.
    expect(tui.frame()).not.toContain('resume thread');

    await tui.press('\r');
    await draw(tui);
    await tui.press('r');
    await draw(tui);
    expect(tui.frame()).toContain('Resume the thread "Why slow?"?');
    await tui.press('\r');
    await draw(tui);
    expect(tui.frame()).toContain('the last run is still open');
    await tui.press('\x1b');
    await draw(tui);
    expect(tui.frame()).toContain('State: ended');
    await tui.press('r');
    await draw(tui);
    await tui.press('\r');
    await draw(tui);
    expect(tui.frame()).toContain('State: waiting');
  } finally {
    await stop();
  }
});

const EPIC_ROUTE: ResolvedRoute = {
  screen: 'ticket',
  ticketId: 'epic-1',
  view: 'full',
};

it('a thread is created with labels and a worktree by keyboard', async () => {
  const created: Record<string, unknown>[] = [];
  const { tui, stop } = await boot(EPIC_ROUTE, {
    labels: ['agent:opus-high', 'docs', 'runtime:box'],
    created,
  });
  try {
    await draw(tui);
    await tui.press('n');
    await draw(tui);
    expect(tui.frame()).toContain('< no >');
    expect(tui.frame()).toContain('[ ] agent:opus-high');
    expect(tui.frame()).toContain('Space select');
    for (const key of 'Try it') await tui.press(key);
    // Tab twice to Worktree, → to yes, ↓ to Labels, → to the second, Space selects it.
    for (const key of ['\t', '\t', '\x1b[C', '\x1b[B', '\x1b[C', ' '])
      await tui.press(key);
    expect(tui.frame()).toContain('< yes >');
    expect(tui.frame()).toContain('[ ] agent:opus-high');
    expect(tui.frame()).toContain('[x] docs');
    await tui.press('\r');
    await draw(tui);
    expect(tui.frame()).toContain('State: running');
    expect(created).toEqual([
      {
        conductor: 'c1',
        title: 'Try it',
        ticket: 'epic-1',
        labels: ['docs'],
        worktree: true,
      },
    ]);
  } finally {
    await stop();
  }
});

it('a refusal stays visible above many labels on a short terminal', async () => {
  const { tui, stop } = await boot(
    EPIC_ROUTE,
    {
      labels: Array.from({ length: 19 }, (_, i) => `label-${i + 1}`),
      refusal: 'not your runner',
    },
    24,
  );
  try {
    await draw(tui);
    await tui.press('n');
    await draw(tui);
    for (const key of 'Why?') await tui.press(key);
    for (const key of ['\t', '\t', '\x1b[C', '\t', ' ', '\r'])
      await tui.press(key);
    await draw(tui);
    expect(tui.frame()).toContain('not your runner');
    expect(tui.frame()).toContain('Why?');
    expect(tui.frame()).toContain('< yes >');
    expect(tui.frame()).toContain('[x] label-1');
  } finally {
    await stop();
  }
});

it('a thread is created with a pasted context, renamed and deleted', async () => {
  const created: Record<string, unknown>[] = [];
  const { tui, stop } = await boot(
    { screen: 'project', projectId: PROJECT, projectName: 'bakers' },
    { created, deleteRefusals: ['its last run is still open'] },
  );
  try {
    const bar = tui.rows().findIndex((row) => row.includes('[Overview]'));
    await tui.mockMouse.click((tui.rows()[bar] ?? '').indexOf('Threads'), bar);
    await draw(tui);
    await tui.press('n');
    await draw(tui);
    for (const key of 'Why?') await tui.press(key);
    await tui.press('\t');
    await tui.mockInput.pasteBracketedText('Goal: faster\r\nqueue is full');
    await draw(tui);
    expect(tui.frame()).toContain('Goal: faster');
    expect(tui.frame()).toContain('queue is full');
    await tui.press('\t');
    await tui.press('\r');
    await draw(tui);
    expect(created).toEqual([
      {
        conductor: 'c1',
        title: 'Why?',
        context: 'Goal: faster\nqueue is full',
      },
    ]);

    await tui.press('e');
    await draw(tui);
    expect(tui.frame()).toContain('Edit thread');
    await tui.press('!');
    await tui.press('\r');
    await draw(tui);
    expect(tui.frame()).toContain('Title: Why?!');

    await tui.press('x');
    await draw(tui);
    await tui.press('\r');
    await draw(tui);
    expect(tui.frame()).toContain('State: ended');
    await tui.press('d');
    await draw(tui);
    expect(tui.frame()).toContain('Delete the thread "Why?!"?');
    expect(tui.frame()).toContain('longer be resumed.');
    await tui.press('\r');
    await draw(tui);
    expect(tui.frame()).toContain('its last run is still open');
    await tui.press('\r');
    await draw(tui);
    expect(tui.frame()).toContain('No threads in this project.');
  } finally {
    await stop();
  }
});
