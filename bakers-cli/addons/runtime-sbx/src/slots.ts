import {
  mkdirSync,
  readFileSync,
  rmSync,
  statSync,
  utimesSync,
  writeFileSync,
} from 'node:fs';
import { join } from 'node:path';

/**
 * Host-wide bound on running sandboxes (`maxSandboxes`). A slot belongs to a sandbox, not a
 * process: sandboxes keep running after their run, so preview links stay up until a new
 * sandbox needs the room; then the least recently used idle one is stopped.
 */
interface Slot {
  sandbox: string;
  /** The runner process using it now; absent or dead means idle. */
  busyPid?: number;
  /** Epoch milliseconds of the last claim or release. */
  used: number;
}

export interface SlotDeps {
  /** Every sandbox sbx knows (`sbx ls`); a slot of any other is dropped. */
  listed(): Promise<string[]>;
  stop(name: string): Promise<void>;
  pid: number;
  now(): number;
}

const GIB = 1024 ** 3;
/** What the host keeps for itself (memory.md's rule of thumb). */
const HOST_RESERVE = 8 * GIB;
const UNITS: Record<string, number> = { k: 1024, m: 1024 ** 2, g: GIB };
/** A lock this old belongs to a claim that died with its process. */
const LOCK_STALE_MS = 60_000;
const LOCK_WAIT_MS = 120_000;

/** `memory` as sbx create -m takes it (`8g`, `16384m`, bytes). */
const bytesOf = (memory: string) => {
  const m = /^(\d+)([kmg]?)$/i.exec(memory);
  if (!m) throw new Error(`runtime-sbx: invalid memory ${memory}`);
  return Number(m[1]) * (UNITS[(m[2] as string).toLowerCase()] ?? 1);
};

export const defaultMaxSandboxes = (totalBytes: number, memory: string) =>
  Math.max(1, Math.floor((totalBytes - HOST_RESERVE) / bytesOf(memory)));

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

const alive = (pid: number | undefined) => {
  if (!pid) return false;
  try {
    process.kill(pid, 0);
    return true;
  } catch (err) {
    return (err as NodeJS.ErrnoException).code !== 'ESRCH';
  }
};

/** One claim at a time on the host: several conductors share the slots. */
async function locked<T>(dir: string, fn: () => T | Promise<T>): Promise<T> {
  mkdirSync(dir, { recursive: true, mode: 0o700 });
  const lock = join(dir, 'slots.lock');
  const until = Date.now() + LOCK_WAIT_MS;
  for (;;) {
    try {
      mkdirSync(lock);
      break;
    } catch {
      try {
        if (Date.now() - statSync(lock).mtimeMs > LOCK_STALE_MS)
          rmSync(lock, { recursive: true, force: true });
      } catch {
        // Released meanwhile.
      }
      if (Date.now() > until)
        throw new Error(`runtime-sbx: the sandbox slot lock ${lock} is held`);
      await new Promise((r) => setTimeout(r, 20));
    }
  }
  try {
    return await fn();
  } finally {
    rmSync(lock, { recursive: true, force: true });
  }
}

/** Marks `sandbox` busy in its slot, adding one or taking an idle sandbox's; `full` when none is free. */
export const ensureSlot = (
  dir: string,
  sandbox: string,
  limit: number,
  deps: SlotDeps,
): Promise<'kept' | 'added' | { evicted: string } | 'full'> =>
  locked(dir, async () => {
    const known = new Set(await deps.listed());
    // A busy record sbx does not list yet is a sandbox being created.
    const slots = read(dir).filter(
      (s) => s.sandbox === sandbox || known.has(s.sandbox) || alive(s.busyPid),
    );
    const mine = { sandbox, busyPid: deps.pid, used: deps.now() };
    const own = slots.findIndex((s) => s.sandbox === sandbox);
    if (own >= 0) {
      slots[own] = mine;
      write(dir, slots);
      return 'kept';
    }
    if (slots.length < limit) {
      write(dir, [...slots, mine]);
      return 'added';
    }
    const idle = slots
      .filter((s) => !alive(s.busyPid))
      .sort((a, b) => a.used - b.used)[0];
    if (!idle) {
      write(dir, slots);
      return 'full';
    }
    // A slow stop must not let a waiter take this lock for stale.
    utimesSync(join(dir, 'slots.lock'), new Date(), new Date());
    await deps.stop(idle.sandbox);
    write(dir, [...slots.filter((s) => s !== idle), mine]);
    return { evicted: idle.sandbox };
  });

/** Marks `sandbox` idle; `drop` frees its slot, for a sandbox that is removed. */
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
            s.sandbox === sandbox ? { sandbox, used: now } : s,
          ),
    );
  });
