import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { afterEach, beforeEach, expect, it } from 'vitest';
import { kitIds, resolveKits, sameKits } from '../src/kits.js';

let root: string;
beforeEach(() => {
  root = mkdtempSync(join(tmpdir(), 'bb-kits-'));
  mkdirSync(join(root, 'ddev'));
  writeFileSync(join(root, 'ddev', 'ddev.yaml'), 'v1');
});
afterEach(() => rmSync(root, { recursive: true, force: true }));

it('resolves a bundled kit name to its directory and leaves other references alone', () => {
  expect(
    resolveKits(['ddev', '/srv/kits/node', 'docker.io/sbx/playwright'], root),
  ).toEqual([join(root, 'ddev'), '/srv/kits/node', 'docker.io/sbx/playwright']);
});

it('names the bundled kits when a name is unknown', () => {
  expect(() => resolveKits(['php'], root)).toThrow(
    'runtime-sbx: no bundled kit php; bundled: ddev',
  );
});

it('identifies a local kit by its name and recipe, so new content under the same path is noticed', () => {
  const dir = join(root, 'ddev');
  const before = kitIds([dir, 'docker.io/sbx/playwright']);
  expect(before[0]).toMatch(/^ddev#[0-9a-f]{8}$/);
  expect(before[1]).toBe('docker.io/sbx/playwright');
  // Documentation is not the kit.
  writeFileSync(join(dir, 'README.md'), 'notes');
  expect(kitIds([dir])).toEqual([before[0]]);
  writeFileSync(join(dir, 'ddev.yaml'), 'v2');
  expect(kitIds([dir])[0]).not.toBe(before[0]);
});

it('keeps the id when only the install path moves, as with a Node upgrade', () => {
  const moved = join(root, 'v2', 'ddev');
  mkdirSync(moved, { recursive: true });
  writeFileSync(join(moved, 'ddev.yaml'), 'v1');
  expect(kitIds([moved])).toEqual(kitIds([join(root, 'ddev')]));
});

it('matches a record made before kits carried their content hash by path', () => {
  const ids = kitIds([join(root, 'ddev')]);
  expect(sameKits([join(root, 'ddev')], ids)).toBe(true);
  expect(sameKits(ids, ids)).toBe(true);
  expect(sameKits(['ddev#00000000'], ids)).toBe(false);
  expect(sameKits([], ids)).toBe(false);
});
