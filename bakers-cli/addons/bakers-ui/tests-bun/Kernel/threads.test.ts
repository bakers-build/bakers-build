import { expect, it } from 'bun:test';
import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import type { ConductorProcessHost } from '../../src/Entity/conductor/Data/process.js';
import type { DropshClient } from '../../src/types.js';
import { type BootedTui, bootTui, settle } from '../tui-harness.js';

const ME = '7ec10a10-9703-4f6b-8ae1-7087315d2471';
const PROJECT = 'pppppppp-0000-0000-0000-000000000001';
const THREAD = '1a2b3c4d-0000-4000-8000-000000000001';

/** A site that keeps one project's threads, with one online runner of `root`. */
function site(root: string) {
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
    if (name === 'bakers_thread_create')
      threads.unshift({
        uuid: THREAD,
        title: args.title,
        state: 'new',
        conductor: args.conductor,
        conductor_label: 'cw-framework',
        owner: 'cw',
        created: '2026-12-28T10:00:00+01:00',
        reason: null,
      });
    if (name === 'bakers_thread_start') thread.state = 'running';
    if (name === 'bakers_thread_end') thread.state = 'ended';
    return threads[0] ?? {};
  };
  const user = { id: ME, type: 'user--user', attributes: { name: 'cw' } };
  const collection = () => {
    const c = {
      where: () => c,
      whereIn: () => c,
      sort: () => c,
      page: () => c,
      first: async () => null,
      list: async () => [],
    };
    return c;
  };
  return {
    callTool,
    collection,
    get: async (path: string) => {
      if (path.startsWith('bb_conductor/bb_conductor/'))
        return { data: runner, included };
      if (path.startsWith('bb_conductor')) return { data: [runner], included };
      return { data: path.startsWith('user') ? [user] : [] };
    },
  } as unknown as DropshClient;
}

const draw = async (tui: BootedTui) => {
  for (let i = 0; i < 4; i += 1) await settle();
  await tui.renderOnce();
};

it('a thread is created, shown and ended from the Threads tab', async () => {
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
      client: site(root),
      baseUrl: 'http://web',
      currentUser: ME,
      bakersDir,
    },
    columns: 140,
    tui: {
      route: { screen: 'project', projectId: PROJECT, projectName: 'bakers' },
      conductorProcess: {
        thisHostKey: async () => 'host-a',
      } as unknown as ConductorProcessHost,
    },
  });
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
  } finally {
    await tui.stop();
    rmSync(root, { recursive: true });
  }
});
