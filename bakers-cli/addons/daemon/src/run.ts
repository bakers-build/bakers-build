// The loop behind `bakers daemon run`: one selection pass every 30 s and at
// once when a child exits; it starts this machine's autostart conductors.
// Every side effect but the state file and the markers is injected.

import { existsSync, readFileSync, rmSync } from 'node:fs';
import { join } from 'node:path';
import type {
  BbRemote,
  ConductorStatus,
  DetachedChild,
  DetachedSpawnRequest,
} from '@bakers-build/conductor';
import {
  configHomeOf,
  stopMarkerOf,
  UNKNOWN_VERSION,
} from '@bakers-build/core';
import { RUN_SCOPED, writeState } from './install.js';
import { nextDelay, selectToStart } from './select.js';

export type RunDeps = {
  statePath: string;
  /** Rejects with a fix hint when the machine connection or its login is missing. */
  remote: () => Promise<Pick<BbRemote, 'listConductors'>>;
  hostKey: () => Promise<string>;
  /** Starts the background work of the machine's addons inside this process, so it ends with it. */
  startAddons: () => Promise<void>;
  spawn: (req: DetachedSpawnRequest) => Promise<DetachedChild>;
  /** Whether the conductor's process is alive, as `bakers conductor ls` sees it. */
  running: (row: ConductorStatus, hostKey: string) => boolean;
  readVersion: () => string;
  now: () => number;
  /** Calls `fn` after `ms`; returns its cancel. */
  setTimer: (fn: () => void, ms: number) => () => void;
  onSignal: (signal: 'SIGTERM' | 'SIGINT', fn: () => void) => void;
  exit: (code: number) => void;
  log: (msg: string) => void;
  pid: number;
  execPath: string;
  env: NodeJS.ProcessEnv;
};

const TICK = 30_000;
/** A child that ran this long starts its backoff over. */
const STABLE = 600_000;
/** The exit code of a conductor that asks to be restarted. */
const RESTART = 75;

type State = { last_exit?: unknown; bakers?: unknown };

function readState(path: string): State {
  try {
    return JSON.parse(readFileSync(path, 'utf8')) ?? {};
  } catch {
    return {};
  }
}

const marker = (row: ConductorStatus) =>
  stopMarkerOf(row.workspaceRoot, row.conductorName);

const message = (err: unknown) =>
  err instanceof Error ? err.message : String(err);

/** Resolves after the first pass; the timers drive the rest. */
export async function run(d: RunDeps): Promise<void> {
  const last = readState(d.statePath).last_exit;
  // After boot, login, install or a shutdown; a crash or update keeps the markers.
  let firstPass = last === 'shutdown' || last == null;
  let remote: Pick<BbRemote, 'listConductors'>;
  let hostKey: string;
  try {
    remote = await d.remote();
    hostKey = await d.hostKey();
  } catch (err) {
    d.log(`bakers daemon: ${message(err)}`);
    writeState(d.statePath, { pid: null });
    d.exit(1);
    return;
  }
  // Until a signal records a shutdown, a crash must read as one that keeps the markers.
  writeState(d.statePath, { pid: d.pid, last_exit: 'restart' });
  void d
    .startAddons()
    .catch((err) =>
      d.log(`bakers daemon: could not start the addons: ${message(err)}`),
    );
  const startVersion = d.readVersion();
  let lastVersion: string | undefined;
  /** Conductor id → pid of the live child this daemon started. */
  const children = new Map<string, number>();
  /** Conductor id → pid of its last child that exited; its row may still show it alive. */
  const exited = new Map<string, number>();
  const backoff = new Map<string, { attempts: number; notBefore: number }>();
  let serverAttempts = 0;
  let cancel = () => {};
  let done = false;
  let busy = false;
  let again = false;

  const finish = (lastExit: 'shutdown' | 'restart', code: number) => {
    done = true;
    cancel();
    // The children keep running: they are detached and outlive the daemon.
    writeState(d.statePath, { pid: null, last_exit: lastExit });
    d.exit(code);
  };
  for (const signal of ['SIGTERM', 'SIGINT'] as const)
    d.onSignal(signal, () => {
      d.log(`bakers daemon: stopping on ${signal}`);
      finish('shutdown', 0);
    });

  const schedule = (ms: number) => {
    cancel();
    cancel = d.setTimer(() => void pass(), ms);
  };

  const failed = (id: string, uptime: number) => {
    const attempts = uptime >= STABLE ? 0 : (backoff.get(id)?.attempts ?? 0);
    backoff.set(id, {
      attempts: attempts + 1,
      notBefore: d.now() + nextDelay(attempts),
    });
  };

  const start = async (row: ConductorStatus) => {
    const name = row.conductorName;
    try {
      // Read again on every spawn: a reinstall may point at a new binary.
      const bakers = readState(d.statePath).bakers;
      if (typeof bakers !== 'string')
        throw new Error(
          `no bakers path in ${d.statePath}; run: bakers daemon install`,
        );
      const child = await d.spawn({
        // The argv of a detached `bakers runner start`.
        argv: [
          d.execPath,
          bakers,
          ...(name && name !== 'conductor' ? ['--runner', name] : []),
          'runner',
          'start',
          '--foreground',
          '--no-update-check',
        ],
        cwd: row.workspaceRoot,
        // The argv alone selects the conductor; the daemon's own run variables do not leak.
        env: {
          ...Object.fromEntries(
            Object.entries(d.env).filter(([k]) => !RUN_SCOPED.includes(k)),
          ),
          BAKERS_CONDUCTOR_LOG: 'file',
          BAKERS_SUPERVISED: '1',
        },
        logPath: join(configHomeOf(row.workspaceRoot), 'log.txt'),
      });
      const startedAt = d.now();
      children.set(row.id, child.pid);
      d.log(
        `bakers daemon: started ${row.label} (${row.id}), pid ${child.pid}`,
      );
      void child.exited.then((code) => {
        children.delete(row.id);
        exited.set(row.id, child.pid);
        if (done) return;
        d.log(`bakers daemon: ${row.label} (${row.id}) exited with ${code}`);
        // A requested restart is respawned at once.
        if (code === RESTART) backoff.delete(row.id);
        else failed(row.id, d.now() - startedAt);
        void pass();
      });
    } catch (err) {
      d.log(`bakers daemon: could not start ${row.label}: ${message(err)}`);
      failed(row.id, 0);
    }
  };

  const selectAndStart = async () => {
    const version = d.readVersion();
    const previous = lastVersion;
    lastVersion = version;
    // A half-written install reads differently on the next pass, as in the conductor.
    if (
      version !== UNKNOWN_VERSION &&
      version !== startVersion &&
      version === previous
    ) {
      d.log(`bakers daemon: CLI version changed ${startVersion} → ${version}`);
      finish('restart', 1);
      return;
    }
    let rows: ConductorStatus[];
    try {
      // shortcut: one page of 200 conductors, page further when remote-drupal exposes a next page
      rows = await remote.listConductors('me');
      serverAttempts = 0;
    } catch (err) {
      const ms = nextDelay(serverAttempts++);
      d.log(`bakers daemon: ${message(err)}; retrying in ${ms / 1000} s`);
      schedule(ms);
      return;
    }
    if (done) return;
    const toStart = selectToStart(rows, {
      hostKey,
      firstPass,
      exists: existsSync,
      // A live child counts too: its row may not show it yet.
      // shortcut: a daemon restart between spawn and the child's first heartbeat can start a duplicate, add an exclusive lock in .bakers when that shows up
      running: (r) =>
        children.has(r.id) ||
        (!(exited.has(r.id) && r.lastPid === exited.get(r.id)) &&
          d.running(r, hostKey)),
      stopped: (r) => existsSync(marker(r)),
    });
    const clear = firstPass;
    firstPass = false;
    for (const row of toStart) {
      if (done) return;
      if ((backoff.get(row.id)?.notBefore ?? 0) > d.now()) continue;
      if (clear) rmSync(marker(row), { force: true });
      await start(row);
    }
    if (done) return;
    const waits = [...backoff.values()]
      .map((b) => b.notBefore - d.now())
      .filter((ms) => ms > 0);
    schedule(Math.min(TICK, ...waits));
  };

  // Passes never overlap: one asked for during a pass runs right after it.
  const pass = async (): Promise<void> => {
    if (done) return;
    if (busy) {
      again = true;
      return;
    }
    busy = true;
    try {
      await selectAndStart();
    } catch (err) {
      d.log(`bakers daemon: pass failed: ${message(err)}`);
      schedule(TICK);
    } finally {
      busy = false;
    }
    if (again) {
      again = false;
      return pass();
    }
  };

  await pass();
}
