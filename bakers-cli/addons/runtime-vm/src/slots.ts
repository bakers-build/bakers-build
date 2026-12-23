import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { basename, join } from 'node:path';
import { alive } from '@bakers-build/core';
import { lockWarm, unlockWarm } from './lock.js';

/**
 * Host-wide bound on running sandboxes (`maxSandboxes`). A slot belongs to a sandbox, not a
 * process: sandboxes keep running after their run, so preview links stay up until a new
 * sandbox needs the room; then the least recently used idle one is stopped.
 */
interface Slot {
  sandbox: string;
  /** The runner process that prepares or runs a run in it. */
  busyPid?: number | undefined;
  /** Epoch milliseconds when a command was let in: busy for START_MS, until its own process shows. */
  held?: number;
  /** Epoch milliseconds of the last claim or release. */
  used: number;
}

export interface SlotDeps {
  /** Every running or booting bakers sandbox, true while a host process works in it (an agent outlives its runner). */
  running(): Promise<Map<string, boolean>>;
  stop(name: string): Promise<void>;
  /** The claiming runner, for a run; absent for a single command. */
  pid?: number | undefined;
  now(): number;
}

const GIB = 1024 ** 3;
/** What the host keeps for itself (memory.md's rule of thumb). */
const HOST_RESERVE = 8 * GIB;
const UNITS: Record<string, number> = { k: 1024, m: 1024 ** 2, g: GIB };
const START_MS = 10_000;
const LOCK_WAIT_MS = 120_000;

/** `memory` as the runtimes take it (`8g`, `16384m`, bytes). */
const bytesOf = (memory: string, label: string) => {
  const m = /^(\d+)([kmg]?)$/i.exec(memory);
  if (!m) throw new Error(`${label}: invalid memory ${memory}`);
  return Number(m[1]) * (UNITS[(m[2] as string).toLowerCase()] ?? 1);
};

export const defaultMaxSandboxes = (
  totalBytes: number,
  memory: string,
  label = 'runtime-vm',
) =>
  Math.max(1, Math.floor((totalBytes - HOST_RESERVE) / bytesOf(memory, label)));

const fileOf = (dir: string) => join(dir, 'slots.json');
const read = (dir: string): Slot[] => {
  try {
    return JSON.parse(readFileSync(fileOf(dir), 'utf8'));
  } catch {
    return [];
  }
};
const write = (dir: string, slots: Slot[]) =>
  writeFileSync(fileOf(dir), JSON.stringify(slots), { mode: 0o600 });

/** One claim at a time on the host: several conductors share the slots. */
async function locked<T>(dir: string, fn: () => T | Promise<T>): Promise<T> {
  mkdirSync(dir, { recursive: true, mode: 0o700 });
  // `dir` is the runtime's cache directory, named after it.
  const lock = join(dir, 'slots');
  const until = Date.now() + LOCK_WAIT_MS;
  while (!lockWarm(lock)) {
    if (Date.now() > until)
      throw new Error(
        `${basename(dir)}: the sandbox slot lock ${lock}.lock is held`,
      );
    await new Promise((r) => setTimeout(r, 20));
  }
  try {
    return await fn();
  } finally {
    unlockWarm(lock);
  }
}

/** `slot` busy with the runner `pid`, or for a single command until that had time to start. */
const marked = (slot: Slot, pid: number | undefined, now: number): Slot =>
  pid === undefined ? { ...slot, held: now } : { ...slot, busyPid: pid };

/** A command was let in, and its own process may not show yet. */
const starts = (slot: Slot, now: number) =>
  slot.held !== undefined && now - slot.held < START_MS;

/** Whether a command was let into `sandbox` just now. */
export const commandStarts = (dir: string, sandbox: string, now = Date.now()) =>
  read(dir).some((s) => s.sandbox === sandbox && starts(s, now));

/** Marks `sandbox` used in its slot, adding one or taking those of idle sandboxes; `full` when too few are idle. */
export const ensureSlot = (
  dir: string,
  sandbox: string,
  limit: number,
  deps: SlotDeps,
): Promise<'kept' | 'added' | { evicted: string[] } | 'full'> =>
  locked(dir, async () => {
    const running = await deps.running();
    const now = deps.now();
    const busy = (s: Slot) =>
      (s.busyPid !== undefined && alive(s.busyPid)) ||
      starts(s, now) ||
      running.get(s.sandbox) === true;
    // A busy record that does not run yet is a sandbox being created or started.
    const slots = read(dir).filter((s) => running.has(s.sandbox) || busy(s));
    for (const name of running.keys())
      if (!slots.some((s) => s.sandbox === name))
        slots.push({ sandbox: name, used: 0 });
    const own = slots.find((s) => s.sandbox === sandbox);
    const others = slots.filter((s) => s !== own);
    // Stamped when written: a slow stop must not use up the command's time to start.
    const mine = () => {
      const at = deps.now();
      return marked({ ...own, sandbox, used: at }, deps.pid, at);
    };
    if (own) {
      write(dir, [...others, mine()]);
      return 'kept';
    }
    const excess = others.length + 1 - limit;
    if (excess <= 0) {
      write(dir, [...others, mine()]);
      return 'added';
    }
    const evicted = others
      .filter((s) => !busy(s))
      .sort((a, b) => a.used - b.used)
      .slice(0, excess);
    if (evicted.length < excess) return 'full';
    for (const s of evicted) await deps.stop(s.sandbox);
    write(dir, [...others.filter((s) => !evicted.includes(s)), mine()]);
    return { evicted: evicted.map((s) => s.sandbox) };
  });

/**
 * Marks a running `sandbox` busy without counting as use, so no claim stops it before the
 * caller's next command in it shows; false, marking nothing, when it does not run.
 */
export const holdSlot = (
  dir: string,
  sandbox: string,
  deps: Pick<SlotDeps, 'pid' | 'now'> & { runs(): Promise<boolean> },
): Promise<boolean> =>
  locked(dir, async () => {
    if (!(await deps.runs())) return false;
    const slots = read(dir);
    const own = slots.find((s) => s.sandbox === sandbox);
    write(dir, [
      ...slots.filter((s) => s !== own),
      marked(own ?? { sandbox, used: 0 }, deps.pid, deps.now()),
    ]);
    return true;
  });

/** Marks `sandbox` idle, but for a command just let in; `drop` frees its slot, for a sandbox that is removed. */
export const releaseSlot = (
  dir: string,
  sandbox: string,
  drop = false,
  now = Date.now(),
) =>
  locked(dir, () => {
    const slots = read(dir);
    write(
      dir,
      drop
        ? slots.filter((s) => s.sandbox !== sandbox)
        : slots.map((s) =>
            s.sandbox === sandbox ? { ...s, busyPid: undefined, used: now } : s,
          ),
    );
  });
