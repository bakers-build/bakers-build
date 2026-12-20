import {
  existsSync,
  mkdtempSync,
  rmSync,
  utimesSync,
  writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { afterEach, beforeEach, expect, it } from 'vitest';
import {
  lockWarm,
  profileCommand,
  readWarm,
  templateOf,
  unlockWarm,
  warmName,
  warmState,
  writeWarm,
} from '../src/warm.js';

let root: string;
beforeEach(() => {
  root = mkdtempSync(join(tmpdir(), 'bb-warm-'));
});
afterEach(() => rmSync(root, { recursive: true, force: true }));

const DAY = 86_400_000;

it('names a different template per project', () => {
  const a = warmName('Bakers Build', undefined, []);
  const b = warmName('Kontor', undefined, []);
  expect(a).toMatch(/^bakers-build-[0-9a-f]{8}$/);
  expect(b).toMatch(/^kontor-[0-9a-f]{8}$/);
  expect(templateOf(a)).toBe(`bakers-warm/${a}`);
  // A slug alone could collide: the hash covers the full name.
  expect(warmName('bakers build', undefined, [])).not.toBe(a);
});

it('names another template when image or kits differ', () => {
  const base = warmName('bakers', undefined, []);
  expect(warmName('bakers', 'my/image:1', [])).not.toBe(base);
  expect(warmName('bakers', undefined, ['docker.io/sbx/node'])).not.toBe(base);
});

it('tells a fresh, stale and absent template apart', () => {
  const now = 100 * DAY;
  const record = { template: 'bakers-warm/x', created: now - 2 * DAY };
  expect(warmState(undefined, true, undefined, now)).toBe('absent');
  expect(warmState(record, false, undefined, now)).toBe('absent');
  expect(warmState(record, true, undefined, now)).toBe('fresh');
  expect(warmState(record, true, 1, now)).toBe('stale');
  expect(
    warmState({ ...record, created: now - 8 * DAY }, true, undefined, now),
  ).toBe('stale');
});

it('keeps the record on the host per template name', () => {
  expect(readWarm(root, 'x-1')).toBeUndefined();
  writeWarm(root, 'x-1', { template: 'bakers-warm/x-1', created: 5 });
  expect(readWarm(root, 'x-1')).toEqual({
    template: 'bakers-warm/x-1',
    created: 5,
  });
  expect(readWarm(root, 'y-2')).toBeUndefined();
});

it('skips a warm-up another process holds the lock for, and takes over a lock older than 3 h', () => {
  const dir = join(root, 'warm-x');
  expect(lockWarm(dir)).toBe(true);
  expect(lockWarm(dir)).toBe(false);
  const old = (Date.now() - 4 * 3_600_000) / 1000;
  utimesSync(`${dir}.lock`, old, old);
  expect(lockWarm(dir)).toBe(true);
  unlockWarm(dir);
  expect(existsSync(`${dir}.lock`)).toBe(false);
  writeFileSync(`${dir}.lock`, '');
  expect(lockWarm(dir)).toBe(false);
});

it('resolves the warm-up command from provision_up and the profile', () => {
  expect(profileCommand('make up', undefined)).toBe('make up');
  expect(profileCommand({ a: 'make a', b: { command: 'make b' } }, 'b')).toBe(
    'make b',
  );
  expect(profileCommand({ a: 'make a' }, 'a')).toBe('make a');
  // Several profiles and none named: nothing to warm.
  expect(profileCommand({ a: 'make a', b: 'make b' }, undefined)).toBeUndefined();
  expect(profileCommand({ a: 'make a' }, 'missing')).toBeUndefined();
  expect(profileCommand(undefined, 'a')).toBeUndefined();
});
