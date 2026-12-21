import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { afterEach, beforeEach, expect, it } from 'vitest';
import {
  defaultMaxSandboxes,
  ensureSlot,
  releaseSlot,
  type SlotDeps,
} from '../src/slots.js';

const GIB = 1024 ** 3;
/** A pid no process has: Linux caps pids at 2^22. */
const DEAD_PID = 2 ** 22 + 1;

let dir: string;
let listed: Set<string>;
let stopped: string[];
let clock: number;

beforeEach(() => {
  dir = mkdtempSync(join(tmpdir(), 'bb-slots-'));
  listed = new Set();
  stopped = [];
  clock = 1000;
});
afterEach(() => rmSync(dir, { recursive: true, force: true }));

const deps = (pid = process.pid): SlotDeps => ({
  listed: async () => [...listed],
  stop: async (name) => {
    stopped.push(name);
  },
  pid,
  now: () => clock++,
});

/** A sandbox that exists and holds a slot, busy with `pid`. */
const take = async (name: string, pid = process.pid, limit = 2) => {
  listed.add(name);
  return ensureSlot(dir, name, limit, deps(pid));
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
  expect(await take('c')).toEqual({ evicted: 'b' });
  expect(stopped).toEqual(['b']);
  expect(await take('a')).toBe('kept');
});

it('counts a sandbox whose busy process died as idle', async () => {
  await take('a');
  await take('b', DEAD_PID);
  expect(await take('c')).toEqual({ evicted: 'b' });
});

it('drops the slot of an idle sandbox sbx no longer lists', async () => {
  await take('a');
  await take('b');
  await releaseSlot(dir, 'a');
  listed.delete('a');
  expect(await take('c')).toBe('added');
  expect(stopped).toEqual([]);
});

it('drops a released sandbox for good when asked', async () => {
  await take('a');
  await take('b');
  await releaseSlot(dir, 'a', true);
  expect(await take('c')).toBe('added');
});

it('gives the last slot to one of two concurrent claims', async () => {
  await take('a');
  listed.add('b').add('c');
  const results = await Promise.all([
    ensureSlot(dir, 'b', 2, deps()),
    ensureSlot(dir, 'c', 2, deps()),
  ]);
  expect(results.sort()).toEqual(['added', 'full']);
});

it('keeps the busy slot of a sandbox still being created, which sbx does not list yet', async () => {
  await ensureSlot(dir, 'a', 2, deps());
  await take('b');
  expect(await take('c')).toBe('full');
});
