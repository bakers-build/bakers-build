import { mkdirSync, mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { describe, expect, it, vi } from 'vitest';
import type { ConductorProcessHost } from '../../../../src/Entity/conductor/Data/process.js';
import { ProjectOverviewScreen } from '../../../../src/Entity/project/Screen/project-overview.js';
import type { ScreenContext } from '../../../../src/Screen/screen.js';
import type { DropshClient } from '../../../../src/types.js';
import { renderTree } from '../../../render-tree.js';

vi.mock('../../../../src/Entity/project/Data/workload.js', () => ({
  loadProjectWorkload: vi.fn(async () => ({
    project: { id: 'p1', name: 'bakers', teams: [] },
    workload: { open: [], running: [], waiting: [], unassigned: [] },
  })),
}));

const tick = () => new Promise((resolve) => setTimeout(resolve, 0));
const settle = async () => {
  for (let i = 0; i < 6; i += 1) await tick();
};

const HOST = 'host-a';

function checkout(variants: Record<string, string> = { conductor: 'bakers' }) {
  const root = mkdtempSync(join(tmpdir(), 'overview-runner-'));
  mkdirSync(join(root, '.git'));
  const bakersDir = join(root, '.bakers');
  mkdirSync(bakersDir);
  for (const [stem, project] of Object.entries(variants))
    writeFileSync(
      join(
        bakersDir,
        stem === 'conductor'
          ? 'project.config.js'
          : `project.${stem}.config.js`,
      ),
      `export default { project: { name: '${project}' } };\n`,
    );
  return { root, bakersDir };
}

/** A `bb_conductor` record of this machine, as the server returns it. */
const record = (workspaceRoot: string, over: Record<string, unknown> = {}) => ({
  id: 'c1',
  type: 'bb_conductor--bb_conductor',
  attributes: {
    label: 'runner',
    status: 'online',
    workspace_root: workspaceRoot,
    last_seen: new Date().toISOString(),
    lease_expires_at: new Date(Date.now() + 300_000).toISOString(),
    last_pid: 4242,
    conductor_name: 'conductor',
    ...over,
  },
  relationships: { machine: { data: { id: 'm1', type: 'bb_machine' } } },
});

function harness(options: {
  bakersDir?: string;
  records?: ReturnType<typeof record>[];
  fail?: boolean;
  /** What the spawned runner does: registers online (default), or never. */
  comesOnline?: boolean;
  startResult?: { ok: boolean; message: string };
}) {
  const records = options.records ?? [];
  const start = vi.fn(
    async (input: Parameters<ConductorProcessHost['start']>[0]) => {
      if (options.comesOnline !== false && !input.id)
        records.push(record(input.workspaceRoot));
      return options.startResult ?? { ok: true, message: 'host message' };
    },
  );
  const stop = vi.fn(
    async (_input: Parameters<ConductorProcessHost['stop']>[0]) => ({
      ok: true,
      message: 'stopped',
    }),
  );
  const reads = vi.fn();
  const context: ScreenContext = {
    sessionGeneration: 1,
    services: {
      client: {
        get: async (path: string) => {
          reads(path);
          if (options.fail) throw new Error('network down');
          return {
            data: records,
            included: [
              {
                id: 'm1',
                type: 'bb_machine--bb_machine',
                attributes: { host_key: HOST },
              },
            ],
          };
        },
      } as unknown as DropshClient,
      baseUrl: 'http://web',
      conductorProcess: { start, stop, thisHostKey: async () => HOST },
      ...(options.bakersDir ? { bakersDir: options.bakersDir } : {}),
    },
    params: { projectId: 'p1' },
    requestDraw: () => {},
    isActive: () => true,
    nowSeconds: () => Math.floor(Date.now() / 1000),
  };
  return { context, start, stop, reads, records };
}

async function open(context: ScreenContext) {
  const screen = new ProjectOverviewScreen();
  screen.enter(context);
  await settle();
  return screen;
}

const keys = (screen: ProjectOverviewScreen, context: ScreenContext) =>
  (screen.present(context).actions ?? []).map((a) => a.key);
const text = (screen: ProjectOverviewScreen, context: ScreenContext) =>
  renderTree(screen.present(context).body).join('\n');

describe('project overview — this checkout’s runner', () => {
  it('a never-started runner shows its status and offers start', async () => {
    const { bakersDir } = checkout();
    const { context } = harness({ bakersDir });
    const screen = await open(context);
    expect(text(screen, context)).toContain('Runner on this machine');
    expect(text(screen, context)).toContain('conductor: never started');
    expect(keys(screen, context)).toContain('s');
    expect(keys(screen, context)).not.toContain('x');
  });

  it('start runs in this checkout without a record, then reloads', async () => {
    const { root, bakersDir } = checkout();
    const { context, start, reads } = harness({ bakersDir });
    const screen = await open(context);
    const before = reads.mock.calls.length;
    expect(screen.handleInput('s', context)).toBe(true);
    await settle();
    expect(start).toHaveBeenCalledTimes(1);
    const input = start.mock.calls[0]?.[0];
    expect(input).toMatchObject({
      workspaceRoot: root,
      conductorName: 'conductor',
      hostKey: HOST,
    });
    expect(input?.id).toBeUndefined();
    expect(reads.mock.calls.length).toBeGreaterThan(before);
    expect(screen.present(context).toast).toBe('conductor is online');
    expect(text(screen, context)).toContain('conductor: online');
  });

  it('start says starting at once', async () => {
    const { bakersDir } = checkout();
    const { context } = harness({ bakersDir });
    const screen = await open(context);
    screen.handleInput('s', context);
    expect(screen.present(context).toast).toBe('starting conductor …');
  });

  it('start decides already online on a fresh read', async () => {
    const { root, bakersDir } = checkout();
    const { context, start, records } = harness({ bakersDir });
    const screen = await open(context);
    records.push(record(root));
    screen.handleInput('s', context);
    await settle();
    expect(start).not.toHaveBeenCalled();
    expect(screen.present(context).toast).toBe('conductor is already online');
  });

  it('a never-started runner that does not register ends in a timeout', async () => {
    vi.useFakeTimers();
    try {
      const { bakersDir } = checkout();
      const { context } = harness({ bakersDir, comesOnline: false });
      const screen = new ProjectOverviewScreen();
      screen.enter(context);
      await vi.advanceTimersByTimeAsync(0);
      screen.handleInput('s', context);
      await vi.advanceTimersByTimeAsync(11_000);
      expect(screen.present(context).toast).toBe(
        'start failed: conductor did not come online within 10 s',
      );
    } finally {
      vi.useRealTimers();
    }
  });

  it('a host refusal reads as start failed with its reason', async () => {
    const { bakersDir } = checkout();
    const { context } = harness({
      bakersDir,
      startResult: { ok: false, message: 'could not start: ENOENT' },
    });
    const screen = await open(context);
    screen.handleInput('s', context);
    await settle();
    expect(screen.present(context).toast).toBe(
      'start failed: could not start: ENOENT',
    );
  });

  it('an offline runner with a record lets the host watch its heartbeat', async () => {
    const { root, bakersDir } = checkout();
    const { context, start } = harness({
      bakersDir,
      records: [record(root, { status: 'offline', last_seen: null })],
    });
    const screen = await open(context);
    screen.handleInput('s', context);
    await settle();
    expect(start.mock.calls[0]?.[0]).toMatchObject({ id: 'c1' });
    expect(start.mock.calls[0]?.[0].stillWanted?.()).toBe(true);
    expect(screen.present(context).toast).toBe('host message');
  });

  it('an online runner offers stop, and stop signals its pid', async () => {
    const { root, bakersDir } = checkout();
    const { context, start, stop } = harness({
      bakersDir,
      records: [record(root)],
    });
    const screen = await open(context);
    expect(text(screen, context)).toContain('conductor: online');
    expect(keys(screen, context)).toContain('x');
    expect(keys(screen, context)).not.toContain('s');
    expect(screen.handleInput('s', context)).toBe(false);
    expect(screen.actionForInput('s')).toBeUndefined();
    expect(start).not.toHaveBeenCalled();
    expect(screen.present(context).toast).toBeUndefined();
    screen.handleInput('x', context);
    await settle();
    expect(stop.mock.calls[0]?.[0]).toMatchObject({
      pid: 4242,
      hostKey: HOST,
      id: 'c1',
    });
    expect(stop.mock.calls[0]?.[0].stillWanted?.()).toBe(true);
  });

  it('x does nothing while no runner is online', async () => {
    const { bakersDir } = checkout({ conductor: 'bakers', review: 'bakers' });
    const { context, stop } = harness({ bakersDir });
    const screen = await open(context);
    expect(screen.handleInput('x', context)).toBe(false);
    expect(screen.actionForInput('x')).toBeUndefined();
    expect(stop).not.toHaveBeenCalled();
    expect(screen.present(context).toast).toBeUndefined();
  });

  it('with one variant per action, s and x act without asking', async () => {
    const { root, bakersDir } = checkout({
      conductor: 'bakers',
      review: 'bakers',
    });
    const { context, start, stop } = harness({
      bakersDir,
      records: [record(root, { conductor_name: 'review' })],
    });
    const screen = await open(context);
    expect(keys(screen, context)).toEqual(['Tab', 's', 'x']);
    expect(screen.handleInput('s', context)).toBe(true);
    expect(screen.handleInput('x', context)).toBe(true);
    await settle();
    expect(start.mock.calls[0]?.[0].conductorName).toBe('conductor');
    expect(stop.mock.calls[0]?.[0]).toMatchObject({ pid: 4242, hostKey: HOST });
  });

  it('the picker lists only the variants the action fits', async () => {
    const { root, bakersDir } = checkout({
      conductor: 'bakers',
      review: 'bakers',
      side: 'bakers',
    });
    const { context } = harness({
      bakersDir,
      records: [record(root, { conductor_name: 'side' })],
    });
    const screen = await open(context);
    expect(screen.handleInput('s', context)).toBe(false);
    const action = screen.actionForInput('s') as {
      result: { runners: { stem: string }[] };
    };
    expect(action.result.runners.map((r) => r.stem)).toEqual([
      'conductor',
      'review',
    ]);
  });

  it('another project or no checkout shows no runner section', async () => {
    for (const bakersDir of [
      checkout({ conductor: 'other' }).bakersDir,
      undefined,
    ]) {
      const { context } = harness(bakersDir ? { bakersDir } : {});
      const screen = await open(context);
      expect(text(screen, context)).not.toContain('Runner on this machine');
      expect(keys(screen, context)).not.toContain('s');
      expect(keys(screen, context)).not.toContain('x');
    }
  });

  it('a failed record read still renders the overview, without actions', async () => {
    const { bakersDir } = checkout();
    const { context } = harness({ bakersDir, fail: true });
    const screen = await open(context);
    expect(text(screen, context)).toContain('Current work');
    expect(text(screen, context)).toContain(
      'Runner status unavailable: network down',
    );
    expect(keys(screen, context)).not.toContain('s');
  });

  it('with several variants, s first asks which one', async () => {
    const { bakersDir } = checkout({ conductor: 'bakers', review: 'bakers' });
    const { context, start } = harness({ bakersDir });
    const screen = await open(context);
    expect(screen.handleInput('s', context)).toBe(false);
    const action = screen.actionForInput('s');
    expect(action).toMatchObject({
      type: 'navigate',
      routeId: 'conductor.runner-variant-picker',
      result: { action: 'start' },
    });
    expect(start).not.toHaveBeenCalled();
    screen.receiveResult(
      { type: 'runner-variant-picked', action: 'start', stem: 'review' },
      context,
    );
    await settle();
    expect(start).toHaveBeenCalledTimes(1);
    expect(start.mock.calls[0]?.[0].conductorName).toBe('review');
  });

  it('s pressed twice while starting spawns once', async () => {
    const { bakersDir } = checkout();
    const { context, start } = harness({ bakersDir });
    const screen = await open(context);
    screen.handleInput('s', context);
    screen.handleInput('s', context);
    await settle();
    expect(start).toHaveBeenCalledTimes(1);
  });
});
