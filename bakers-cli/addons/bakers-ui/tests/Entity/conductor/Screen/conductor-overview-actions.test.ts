import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createConductorProcessHost } from '../../../../src/Entity/conductor/Data/process.js';
import { ConductorOverviewScreen } from '../../../../src/Entity/conductor/Screen/conductor-overview.js';
import type { ScreenContext } from '../../../../src/Screen/screen.js';
import type { DropshClient } from '../../../../src/types.js';

const NOW = 1_800_000_000;
const STOPPED = 'stopped pid 4242; the runner is offline';

/**
 * The overview with the real process host; only the platform is faked. The
 * signal makes the runner go offline after `offlineAfterReads` further reads
 * (it writes `offline` itself while it exits); the spawn makes it online
 * with a fresh heartbeat, unless the test supplies its own.
 */
function harness(
  options: {
    status?: 'online' | 'offline';
    offlineAfterReads?: number;
    spawn?: () => Promise<void>;
  } = {},
) {
  const runner = {
    status: options.status ?? 'online',
    lastSeen: NOW,
    reads: 0,
    starts: 0,
    stoppedAtRead: undefined as number | undefined,
  };
  const comeOnline = () => {
    runner.status = 'online';
    runner.lastSeen = NOW + 1;
    runner.stoppedAtRead = undefined;
  };
  const statusNow = () => {
    if (
      runner.stoppedAtRead !== undefined &&
      runner.reads - runner.stoppedAtRead > (options.offlineAfterReads ?? 1)
    )
      runner.status = 'offline';
    return runner.status;
  };
  const client = {
    get: async (path: string) => {
      if (path === 'user/user')
        return {
          data: [{ id: 'user-cw', type: 'user--user', attributes: {} }],
        };
      runner.reads++;
      return {
        data: {
          id: 'c-1',
          type: 'bb_conductor--bb_conductor',
          attributes: {
            label: 'cw-framework',
            status: statusNow(),
            workspace_root: '/nowhere/.bakers',
            last_seen: runner.lastSeen,
            lease_expires_at: NOW + 300,
            last_pid: 4242,
            conductor_name: 'conductor',
          },
          relationships: {
            machine: { data: { id: 'm-1', type: 'bb_machine' } },
            owner_user_id: { data: { id: 'user-cw' } },
          },
        },
        included: [
          {
            id: 'm-1',
            type: 'bb_machine--bb_machine',
            attributes: { host_key: 'test-host', max_parallel: 5 },
            relationships: { owner_user_id: { data: { id: 'user-cw' } } },
          },
        ],
      };
    },
  } as unknown as DropshClient;
  let active = true;
  const context: ScreenContext = {
    sessionGeneration: 1,
    params: { conductorId: 'c-1' },
    services: {
      client,
      baseUrl: 'http://web',
      conductorProcess: createConductorProcessHost({
        spawn: async () => {
          runner.starts++;
          if (options.spawn) return options.spawn();
          comeOnline();
        },
        signal: () => {
          runner.stoppedAtRead = runner.reads;
          return { ok: true, pid: 4242, signal: 'SIGTERM' };
        },
        thisHostKey: async () => 'test-host',
      }),
      currentUser: 'cw',
    },
    requestDraw: () => {},
    isActive: () => active,
    nowSeconds: () => NOW,
  } as ScreenContext;
  return {
    runner,
    context,
    comeOnline,
    deactivate: () => {
      active = false;
    },
  };
}

async function openOverview(context: ScreenContext) {
  const screen = new ConductorOverviewScreen();
  screen.enter(context);
  await vi.advanceTimersByTimeAsync(0);
  return screen;
}

const statusRow = (screen: ConductorOverviewScreen, context: ScreenContext) =>
  screen.renderNonInteractive(context)[0] ?? '';
const toast = (screen: ConductorOverviewScreen, context: ScreenContext) =>
  screen.present(context).toast;

describe('runner overview start and stop', () => {
  beforeEach(() => {
    vi.useFakeTimers();
    vi.setSystemTime(NOW * 1000);
  });
  afterEach(() => vi.useRealTimers());

  it('T1: after x the row follows to offline without R', async () => {
    const { context } = harness();
    const screen = await openOverview(context);
    screen.handleInput('x', context);
    await vi.advanceTimersByTimeAsync(10_000);
    expect(statusRow(screen, context)).toMatch(/^Status: offline/);
    expect(toast(screen, context)).toBe(STOPPED);
  });

  it('T2: a runner that never goes offline ends with a bounded failure', async () => {
    const { context, runner } = harness({ offlineAfterReads: 1_000 });
    const screen = await openOverview(context);
    screen.handleInput('x', context);
    await vi.advanceTimersByTimeAsync(11_000);
    expect(toast(screen, context)).toBe(
      'stop failed: pid 4242 got SIGTERM but the runner did not go offline within 10 s',
    );
    const reads = runner.reads;
    await vi.advanceTimersByTimeAsync(10_000);
    expect(runner.reads).toBe(reads);
  });

  it('T3: after s on an offline runner the row shows online', async () => {
    const { context } = harness({ status: 'offline' });
    const screen = await openOverview(context);
    screen.handleInput('s', context);
    await vi.advanceTimersByTimeAsync(10_000);
    expect(statusRow(screen, context)).toMatch(/^Status: online/);
  });

  it('T4: a failed start reads as start failed with its reason', async () => {
    const { context } = harness({
      status: 'offline',
      spawn: async () => {
        throw new Error('boom');
      },
    });
    const screen = await openOverview(context);
    screen.handleInput('s', context);
    await vi.advanceTimersByTimeAsync(10_000);
    expect(toast(screen, context)).toBe('start failed: could not start: boom');
  });

  it('T5: on, off, on works without R', async () => {
    const { context, runner } = harness();
    const screen = await openOverview(context);
    screen.handleInput('x', context);
    await vi.advanceTimersByTimeAsync(10_000);
    screen.handleInput('s', context);
    await vi.advanceTimersByTimeAsync(10_000);
    expect(runner.starts).toBe(1);
    expect(statusRow(screen, context)).toMatch(/^Status: online/);
  });

  it('T6: already online is decided on a fresh read', async () => {
    const { context, runner } = harness({ status: 'offline' });
    const screen = await openOverview(context);
    runner.status = 'online';
    screen.handleInput('s', context);
    await vi.advanceTimersByTimeAsync(10_000);
    expect(runner.starts).toBe(0);
    expect(toast(screen, context)).toBe('cw-framework is already online');
  });

  it('T7: s says starting at once, and the outcome stays after the closing reload', async () => {
    let settle: () => void = () => {};
    const { context, comeOnline } = harness({
      status: 'offline',
      spawn: () =>
        new Promise((resolve) => {
          settle = resolve;
        }),
    });
    const screen = await openOverview(context);
    screen.handleInput('s', context);
    expect(toast(screen, context)).toBe('starting cw-framework …');
    await vi.advanceTimersByTimeAsync(0);
    expect(toast(screen, context)).toBe('starting cw-framework …');
    comeOnline();
    settle();
    await vi.advanceTimersByTimeAsync(10_000);
    expect(toast(screen, context)).toBe('conductor is online');
    expect(statusRow(screen, context)).toMatch(/^Status: online/);
  });

  it('T8: leaving during the wait stops the re-reads and sets no message', async () => {
    const { context, runner, deactivate } = harness({
      offlineAfterReads: 1_000,
    });
    const screen = await openOverview(context);
    screen.handleInput('x', context);
    await vi.advanceTimersByTimeAsync(1_500);
    screen.leave();
    deactivate();
    const reads = runner.reads;
    await vi.advanceTimersByTimeAsync(10_000);
    expect(runner.reads).toBe(reads);
    expect(toast(screen, context)).toBeUndefined();
  });
});
