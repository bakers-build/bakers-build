import {
  existsSync,
  mkdirSync,
  mkdtempSync,
  readFileSync,
  rmSync,
  writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import type {
  ConductorStatus,
  DetachedSpawnRequest,
} from '@bakers-build/conductor';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { type RunDeps, run } from '../src/run.js';

const flush = async () => {
  for (let i = 0; i < 10; i++) await new Promise((r) => setImmediate(r));
};

describe('bakers daemon run', () => {
  let root: string;
  let statePath: string;
  let rows: ConductorStatus[];
  let spawns: DetachedSpawnRequest[];
  let exits: Map<string, (code: number | null) => void>;
  let timers: { fn: () => void; at: number }[];
  let now: number;
  let version: string;
  let signals: Map<string, () => void>;
  let exitCodes: number[];
  let listFails: boolean;
  let deps: RunDeps;

  const row = (name: string, checkout = name): ConductorStatus => {
    const workspaceRoot = join(root, checkout);
    mkdirSync(join(workspaceRoot, '.bakers'), { recursive: true });
    return {
      id: `id-${name}`,
      label: name,
      project: 'p',
      status: 'offline',
      lastSeen: 0,
      load: 0,
      workspaceRoot,
      leaseExpiresAt: 0,
      maxParallel: 1,
      conductorName: name,
      hostKey: 'host-a',
      autostart: true,
    };
  };
  const marker = (r: ConductorStatus) =>
    join(
      r.workspaceRoot,
      '.bakers',
      r.conductorName === 'conductor'
        ? 'stopped'
        : `stopped.${r.conductorName}`,
    );
  const state = () => JSON.parse(readFileSync(statePath, 'utf8'));
  /** The variant a spawn selects: `--conductor <name>`, else `conductor`. */
  const nameOf = (s: DetachedSpawnRequest) =>
    s.argv.includes('--runner')
      ? s.argv[s.argv.indexOf('--runner') + 1]
      : 'conductor';
  const started = () => spawns.map(nameOf);
  /** Advances the clock and fires the timers that are due. */
  const advance = async (ms: number) => {
    now += ms;
    for (const t of timers.filter((t) => t.at <= now)) {
      timers.splice(timers.indexOf(t), 1);
      t.fn();
    }
    await flush();
  };

  beforeEach(() => {
    root = mkdtempSync(join(tmpdir(), 'bakers-daemon-run-'));
    statePath = join(root, 'daemon.json');
    writeFileSync(
      statePath,
      JSON.stringify({
        installed: true,
        pid: null,
        last_exit: null,
        bakers: '/opt/bakers',
      }),
    );
    rows = [];
    spawns = [];
    exits = new Map();
    timers = [];
    now = 0;
    version = '1.0.0';
    signals = new Map();
    exitCodes = [];
    listFails = false;
    deps = {
      statePath,
      remote: async () => ({
        listConductors: async () => {
          if (listFails) throw new Error('ECONNREFUSED');
          return rows;
        },
      }),
      hostKey: async () => 'host-a',
      startAddons: async () => {},
      spawn: async (req) => {
        spawns.push(req);
        const id = `id-${nameOf(req)}`;
        return {
          pid: 1000 + spawns.length,
          exited: new Promise((resolve) => exits.set(id, resolve)),
        };
      },
      running: () => false,
      readVersion: () => version,
      now: () => now,
      setTimer: (fn, ms) => {
        const t = { fn, at: now + ms };
        timers.push(t);
        return () => {
          const i = timers.indexOf(t);
          if (i >= 0) timers.splice(i, 1);
        };
      },
      onSignal: (signal, fn) => {
        signals.set(signal, fn);
      },
      exit: (code) => {
        exitCodes.push(code);
      },
      log: () => {},
      pid: 4242,
      execPath: '/usr/bin/node',
      env: { PATH: '/usr/bin' },
    };
  });

  afterEach(() => {
    rmSync(root, { recursive: true, force: true });
  });

  it('spawns like a detached start, supervised, and records its pid', async () => {
    rows = [row('one')];
    await run(deps);
    expect(spawns).toEqual([
      {
        argv: [
          '/usr/bin/node',
          '/opt/bakers',
          '--runner',
          'one',
          'runner',
          'start',
          '--foreground',
          '--no-update-check',
        ],
        cwd: join(root, 'one'),
        env: {
          PATH: '/usr/bin',
          BAKERS_CONDUCTOR_LOG: 'file',
          BAKERS_SUPERVISED: '1',
        },
        logPath: join(root, 'one', '.bakers', 'log.txt'),
      },
    ]);
    expect(state()).toEqual({
      installed: true,
      pid: 4242,
      last_exit: 'restart',
      bakers: '/opt/bakers',
    });
  });

  it('keeps stopped conductors down after a daemon crash', async () => {
    writeFileSync(
      statePath,
      JSON.stringify({ ...state(), last_exit: 'shutdown' }),
    );
    const one = row('one');
    rows = [one];
    await run(deps);
    expect(started()).toEqual(['one']);
    // The conductor was stopped on purpose, then the daemon crashed.
    writeFileSync(marker(one), '');
    exits.get('id-one')?.(0);
    await flush();
    await run(deps);
    expect(started()).toEqual(['one']);
    expect(existsSync(marker(one))).toBe(true);
  });

  it('respawns a 75 exit once even when its row still shows the old pid online', async () => {
    rows = [row('one')];
    await run(deps);
    // Off Linux the pid probe is unavailable: the row stays online.
    rows[0] = { ...rows[0], status: 'online', lastPid: 1001 };
    deps.running = (r) => r.lastPid != null;
    exits.get('id-one')?.(75);
    await flush();
    expect(started()).toEqual(['one', 'one']);
    await advance(30_000);
    await advance(30_000);
    expect(started()).toEqual(['one', 'one']);
  });

  it('survives a pass that throws and tries again on the next tick', async () => {
    rows = [row('one')];
    let fail = true;
    deps.running = () => {
      if (fail) throw new Error('EACCES');
      return false;
    };
    const unhandled: unknown[] = [];
    const onUnhandled = (e: unknown) => unhandled.push(e);
    process.on('unhandledRejection', onUnhandled);
    try {
      await run(deps);
      await flush();
      expect(started()).toEqual([]);
      fail = false;
      await advance(30_000);
      expect(started()).toEqual(['one']);
      expect(unhandled).toEqual([]);
    } finally {
      process.off('unhandledRejection', onUnhandled);
    }
  });

  it('respawns a child that exits 75 exactly once, at once, with no duplicate', async () => {
    rows = [row('one')];
    await run(deps);
    await advance(30_000);
    expect(started()).toEqual(['one']);
    exits.get('id-one')?.(75);
    await flush();
    expect(started()).toEqual(['one', 'one']);
    await advance(30_000);
    await advance(30_000);
    expect(started()).toEqual(['one', 'one']);
  });

  it('backs off a crashing conductor and reads the bakers path again', async () => {
    rows = [row('one')];
    await run(deps);
    writeFileSync(
      statePath,
      JSON.stringify({ ...state(), bakers: '/opt/bakers-2' }),
    );
    exits.get('id-one')?.(1);
    await flush();
    expect(started()).toEqual(['one']);
    await advance(1000);
    expect(spawns.map((s) => s.argv[1])).toEqual([
      '/opt/bakers',
      '/opt/bakers-2',
    ]);
    exits.get('id-one')?.(1);
    await flush();
    await advance(1000);
    expect(spawns).toHaveLength(2);
    await advance(1000);
    expect(spawns).toHaveLength(3);
  });

  it('never spawns a conductor that is already running', async () => {
    rows = [row('one')];
    deps.running = () => true;
    await run(deps);
    expect(spawns).toEqual([]);
  });

  it('first pass starts every candidate and clears its marker; later passes skip marked ones', async () => {
    const one = row('one');
    const two = row('two');
    rows = [one, two];
    writeFileSync(marker(one), '');
    await run(deps);
    expect(started()).toEqual(['one', 'two']);
    expect(existsSync(marker(one))).toBe(false);

    // The conductor was stopped on purpose: it wrote its marker and exited.
    writeFileSync(marker(one), '');
    exits.get('id-one')?.(0);
    await advance(60_000);
    expect(started()).toEqual(['one', 'two']);
    expect(existsSync(marker(one))).toBe(true);
  });

  it("one variant's marker neither keeps down nor clears another variant of the checkout", async () => {
    const main = row('conductor', 'shop');
    const review = row('review', 'shop');
    rows = [main, review];
    await run(deps);
    expect(started()).toEqual(['conductor', 'review']);

    // The default conductor was stopped on purpose; the review variant crashed.
    writeFileSync(marker(main), '');
    exits.get('id-conductor')?.(0);
    exits.get('id-review')?.(1);
    await flush();
    await advance(60_000);
    expect(started()).toEqual(['conductor', 'review', 'review']);
    expect(existsSync(marker(main))).toBe(true);
  });

  it('after its own restart starts only conductors without a marker', async () => {
    writeFileSync(
      statePath,
      JSON.stringify({ ...state(), last_exit: 'restart' }),
    );
    const one = row('one');
    rows = [one, row('two')];
    writeFileSync(marker(one), '');
    await run(deps);
    expect(started()).toEqual(['two']);
    expect(existsSync(marker(one))).toBe(true);
  });

  it('retries an unreachable server with backoff', async () => {
    rows = [row('one')];
    listFails = true;
    await run(deps);
    expect(timers.map((t) => t.at)).toEqual([1000]);
    await advance(1000);
    expect(timers.map((t) => t.at)).toEqual([3000]);
    listFails = false;
    await advance(2000);
    expect(started()).toEqual(['one']);
  });

  it('SIGTERM records a shutdown and exits 0 without touching children', async () => {
    rows = [row('one')];
    await run(deps);
    signals.get('SIGTERM')?.();
    expect(exitCodes).toEqual([0]);
    expect(state()).toEqual({
      installed: true,
      pid: null,
      last_exit: 'shutdown',
      bakers: '/opt/bakers',
    });
    exits.get('id-one')?.(0);
    await advance(60_000);
    expect(started()).toEqual(['one']);
  });

  it('a new CLI version read twice records a restart and exits non-zero', async () => {
    await run(deps);
    version = '1.1.0';
    await advance(30_000);
    expect(exitCodes).toEqual([]);
    await advance(30_000);
    expect(exitCodes).toEqual([1]);
    expect(state()).toMatchObject({ pid: null, last_exit: 'restart' });
  });

  it('ignores a half-written install: one new read, then the old one again', async () => {
    await run(deps);
    version = '1.1.0';
    await advance(30_000);
    version = '1.0.0';
    await advance(30_000);
    await advance(30_000);
    expect(exitCodes).toEqual([]);
  });

  it('starts children without the installing run and conductor variables', async () => {
    rows = [row('one')];
    deps.env = {
      PATH: '/usr/bin',
      BAKERS_HOME: '/h/.bakers',
      BAKERS_CONDUCTOR: 'other',
      BAKERS_CONDUCTOR_CONFIG: '/x.js',
      BAKERS_RUN_UUID: 'r1',
      BAKERS_CONDUCTOR_TOKEN: 't',
      BAKERS_CONDUCTOR_URL: 'http://u',
      BAKERS_RESTART_SINCE: '1',
    };
    await run(deps);
    expect(spawns[0]?.env).toEqual({
      PATH: '/usr/bin',
      BAKERS_HOME: '/h/.bakers',
      BAKERS_CONDUCTOR_LOG: 'file',
      BAKERS_SUPERVISED: '1',
    });
  });

  it('exits non-zero when the machine connection or login is missing', async () => {
    deps.remote = async () => {
      throw new Error("not logged in — run 'bakers auth login'");
    };
    await run(deps);
    expect(exitCodes).toEqual([1]);
    expect(state().pid).toBe(null);
  });
});
