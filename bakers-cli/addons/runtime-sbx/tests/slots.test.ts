import { mkdtempSync, rmSync, utimesSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { afterEach, beforeEach, expect, it } from 'vitest';
import {
  defaultMaxSandboxes,
  ensureSlot,
  holdSlot,
  releaseSlot,
  type SlotDeps,
} from '../src/slots.js';

const GIB = 1024 ** 3;
/** A pid no process has: Linux caps pids at 2^22. */
const DEAD_PID = 2 ** 22 + 1;

let dir: string;
/** The running sandboxes; true while a host process works in one. */
let running: Map<string, boolean>;
let stopped: string[];
let clock: number;

beforeEach(() => {
  dir = mkdtempSync(join(tmpdir(), 'bb-slots-'));
  running = new Map();
  stopped = [];
  clock = 1000;
});
afterEach(() => rmSync(dir, { recursive: true, force: true }));

const deps = (pid?: number): SlotDeps => ({
  running: async () => running,
  stop: async (name) => {
    stopped.push(name);
    running.delete(name);
  },
  pid,
  now: () => clock++,
});

/** A sandbox that runs and holds a slot, busy with `pid`. */
const take = async (name: string, pid = process.pid, limit = 2) => {
  const result = await ensureSlot(dir, name, limit, deps(pid));
  if (result !== 'full') running.set(name, false);
  return result;
};

it('fits as many sandboxes as the host has RAM beyond 8 GiB for, at least one', () => {
  expect(defaultMaxSandboxes(60 * GIB, '8g')).toBe(6);
  expect(defaultMaxSandboxes(4 * GIB, '8g')).toBe(1);
  expect(defaultMaxSandboxes(40 * GIB, '16384m')).toBe(2);
});

it('keeps the slot a sandbox already holds', async () => {
  expect(await take('a')).toBe('added');
  expect(await take('a')).toBe('kept');
});

it('is full when every slot belongs to a running, busy sandbox', async () => {
  await take('a');
  await take('b');
  expect(await take('c')).toBe('full');
  expect(stopped).toEqual([]);
});

it('stops the least recently used idle sandbox and takes its slot', async () => {
  await take('a');
  await take('b');
  await releaseSlot(dir, 'b', false, clock++);
  await releaseSlot(dir, 'a', false, clock++);
  // b was released first: least recently used.
  expect(await take('c')).toEqual({ evicted: ['b'] });
  expect(stopped).toEqual(['b']);
  expect(await take('a')).toBe('kept');
  expect(await take('b')).toBe('full');
});

it('counts a sandbox whose busy process died as idle', async () => {
  await take('a');
  await take('b', DEAD_PID);
  expect(await take('c')).toEqual({ evicted: ['b'] });
});

it('drops the slot of an idle sandbox that no longer runs', async () => {
  await take('a');
  await take('b');
  await releaseSlot(dir, 'a');
  running.delete('a');
  expect(await take('c')).toBe('added');
  expect(stopped).toEqual([]);
});

it('drops a released sandbox for good when asked', async () => {
  await take('a');
  await take('b');
  await releaseSlot(dir, 'a', true);
  running.delete('a');
  expect(await take('c')).toBe('added');
});

it('gives the last slot to one of two concurrent claims', async () => {
  await take('a');
  const results = await Promise.all([
    ensureSlot(dir, 'b', 2, deps(process.pid)),
    ensureSlot(dir, 'c', 2, deps(process.pid)),
  ]);
  expect(results.sort()).toEqual(['added', 'full']);
});

it('keeps the busy slot of a sandbox still being created, which does not run yet', async () => {
  await ensureSlot(dir, 'a', 2, deps(process.pid));
  await take('b');
  expect(await take('c')).toBe('full');
});

it('keeps a sandbox a process still works in after its runner died', async () => {
  await take('a', DEAD_PID, 1);
  running.set('a', true);
  expect(await take('b', process.pid, 1)).toBe('full');
  expect(stopped).toEqual([]);
});

it('counts running sandboxes that hold no slot, and stops as many idle ones as needed', async () => {
  running.set('x', false).set('y', true).set('z', false);
  expect(await take('a', process.pid, 2)).toEqual({ evicted: ['x', 'z'] });
  expect(stopped).toEqual(['x', 'z']);
});

it('stops nothing when stopping every idle sandbox would not make room', async () => {
  running.set('x', false).set('y', true);
  expect(await take('a', process.pid, 1)).toBe('full');
  expect(stopped).toEqual([]);
});

it('gives a claim without a process a slot others may take once its command had time to start', async () => {
  await ensureSlot(dir, 'a', 1, deps());
  expect(await take('b', process.pid, 1)).toBe('full');
  clock += 60_000;
  expect(await take('b', process.pid, 1)).toBe('added');
});

it('gives a command its full time to start after a slow stop made its room', async () => {
  running.set('a', false);
  const claimed = await ensureSlot(dir, 'b', 1, {
    ...deps(),
    stop: async (name) => {
      running.delete(name);
      clock += 60_000;
    },
  });
  expect(claimed).toEqual({ evicted: ['a'] });
  expect(await take('c', process.pid, 1)).toBe('full');
});

it("leaves a run's mark in place when a command claims the same sandbox", async () => {
  await take('a', process.pid, 1);
  expect(await ensureSlot(dir, 'a', 1, deps())).toBe('kept');
  clock += 60_000;
  expect(await take('b', process.pid, 1)).toBe('full');
});

it('never takes the lock of a live claim, however long its stop runs', async () => {
  await take('a', DEAD_PID, 1);
  let finish = () => {};
  const slow = ensureSlot(dir, 'b', 1, {
    ...deps(process.pid),
    stop: () =>
      new Promise((resolve) => {
        finish = resolve;
      }),
  });
  await new Promise((r) => setTimeout(r, 50));
  const past = new Date(Date.now() - 10 * 60_000);
  utimesSync(join(dir, 'slots.lock'), past, past);
  let entered = false;
  const second = ensureSlot(dir, 'c', 1, deps(process.pid)).then((r) => {
    entered = true;
    return r;
  });
  await new Promise((r) => setTimeout(r, 100));
  expect(entered).toBe(false);
  finish();
  await slow;
  expect(await second).toBe('full');
});

it('takes the lock a dead process left', async () => {
  writeFileSync(join(dir, 'slots.lock'), String(DEAD_PID));
  expect(await take('a')).toBe('added');
});

it('holds the slot for a command whose sandbox still names a dead runner', async () => {
  await take('a', DEAD_PID, 1);
  await ensureSlot(dir, 'a', 1, deps());
  expect(await take('b', process.pid, 1)).toBe('full');
});

/** A hold on `name`, which runs or not. */
const hold = (name: string, pid?: number) =>
  holdSlot(dir, name, {
    runs: async () => running.has(name),
    pid,
    now: () => clock++,
  });

it('stops no sandbox a command was just let into, until the command had time to start', async () => {
  await take('a', DEAD_PID, 1);
  expect(await hold('a')).toBe(true);
  expect(await take('b', process.pid, 1)).toBe('full');
  expect(stopped).toEqual([]);
  clock += 60_000;
  expect(await take('b', process.pid, 1)).toEqual({ evicted: ['a'] });
});

it('holds nothing for a sandbox that does not run', async () => {
  expect(await hold('a')).toBe(false);
  expect(await take('b', process.pid, 1)).toBe('added');
});

it('keeps the eviction order when a hold ends', async () => {
  await take('a', DEAD_PID);
  await take('b', DEAD_PID);
  await hold('a');
  clock += 60_000;
  expect(await take('c')).toEqual({ evicted: ['a'] });
});

it('keeps a command safe whose run ends before it starts', async () => {
  await take('a', process.pid, 1);
  await hold('a');
  await releaseSlot(dir, 'a', false, clock++);
  expect(await take('b', process.pid, 1)).toBe('full');
});

it("ends a runner's hold with its release", async () => {
  await take('a', DEAD_PID, 1);
  await hold('a', process.pid);
  clock += 60_000;
  expect(await take('b', process.pid, 1)).toBe('full');
  await releaseSlot(dir, 'a', false, clock++);
  expect(await take('b', process.pid, 1)).toEqual({ evicted: ['a'] });
});
