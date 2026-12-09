import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { ConductorActionResult } from '../../../../src/Entity/conductor/Data/process.js';
import { ConductorOverviewScreen } from '../../../../src/Entity/conductor/Screen/conductor-overview.js';
import type { ScreenContext } from '../../../../src/Screen/screen.js';
import type { DropshClient } from '../../../../src/types.js';

const NOW = 1_800_000_000;
const STOPPED = 'stopped pid 4242; it writes its own offline as it exits';

/**
 * A runner whose status the fakes move: `stop` makes it go offline after
 * `offlineAfterReads` further reads (the runner writes `offline` itself while
 * it exits), `start` makes it online unless the test supplies its own.
 */
function harness(
  options: {
    status?: 'online' | 'offline';
    offlineAfterReads?: number;
    start?: () => Promise<ConductorActionResult>;
  } = {},
) {
  const runner = {
    status: options.status ?? 'online',
    reads: 0,
    starts: 0,
    stoppedAtRead: undefined as number | undefined,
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
            last_seen: NOW,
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
      conductorProcess: {
        start: async () => {
          runner.starts++;
          if (options.start) return options.start();
          runner.status = 'online';
          runner.stoppedAtRead = undefined;
          return { ok: true, message: 'conductor is online' };
        },
        stop: async () => {
          runner.stoppedAtRead = runner.reads;
          return { ok: true, message: STOPPED };
        },
        thisHostKey: async () => 'test-host',
      },
      currentUser: 'cw',
    },
    requestDraw: () => {},
    isActive: () => active,
    nowSeconds: () => NOW,
  } as ScreenContext;
  return {
    runner,
    context,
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
  beforeEach(() => vi.useFakeTimers());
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
      'stop failed: cw-framework did not go offline within 10 s',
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

  it('T4: a refused start reads as start failed', async () => {
    const { context } = harness({
      status: 'offline',
      start: async () => ({ ok: false, message: 'boom' }),
    });
    const screen = await openOverview(context);
    screen.handleInput('s', context);
    await vi.advanceTimersByTimeAsync(10_000);
    expect(toast(screen, context)).toBe('start failed: boom');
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
    let settle: (result: ConductorActionResult) => void = () => {};
    const { context, runner } = harness({
      status: 'offline',
      start: () =>
        new Promise((resolve) => {
          settle = resolve;
        }),
    });
    const screen = await openOverview(context);
    screen.handleInput('s', context);
    expect(toast(screen, context)).toBe('starting cw-framework …');
    await vi.advanceTimersByTimeAsync(0);
    expect(toast(screen, context)).toBe('starting cw-framework …');
    runner.status = 'online';
    settle({ ok: true, message: 'conductor is online' });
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
