import {
  mkdirSync,
  mkdtempSync,
  realpathSync,
  rmSync,
  writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { basename, join } from 'node:path';
import { afterEach, beforeEach, expect, it } from 'vitest';
import { kitIds, resolveKits, sameKits } from '../src/kits.js';

let root: string;
beforeEach(() => {
  root = mkdtempSync(join(tmpdir(), 'bb-kits-'));
  mkdirSync(join(root, 'ddev'));
  writeFileSync(join(root, 'ddev', 'ddev.yaml'), 'v1');
});
afterEach(() => rmSync(root, { recursive: true, force: true }));

/** The kits as npm installs them below `prefix`: the scope puts an `@` in their path. */
const npmInstall = (prefix: string) => {
  const kits = join(
    root,
    prefix,
    'node_modules/@bakers-build/addon-runtime-sbx/kits',
  );
  for (const kit of ['ddev', 'node']) {
    mkdirSync(join(kits, kit), { recursive: true });
    writeFileSync(join(kits, kit, `${kit}.yaml`), 'v1');
  }
  return kits;
};

it('leaves references that are not bundled names alone', () => {
  const kits = [
    '/srv/kits/node',
    'docker.io/sbx/playwright',
    'git+https://example.test/kits.git',
  ];
  expect(resolveKits(kits, root, join(root, 'links'))).toEqual(kits);
});

it('hands sbx a path named after the kit and without the npm scope, which sbx cuts at', () => {
  const installed = npmInstall('v1');
  const kits = resolveKits(['ddev', 'node'], installed, join(root, 'links'));
  expect(kits.map((kit) => basename(kit))).toEqual(['ddev', 'node']);
  expect(kits.filter((kit) => kit.includes('@'))).toEqual([]);
  expect(kits.map((kit) => realpathSync(kit))).toEqual(
    ['ddev', 'node'].map((kit) => realpathSync(join(installed, kit))),
  );
  // The recorded ids stay those of the installed directories, so no sandbox is held.
  expect(kitIds(kits)).toEqual(
    kitIds([join(installed, 'ddev'), join(installed, 'node')]),
  );
});

it('keeps the links of each installation apart and reuses them', () => {
  const links = join(root, 'links');
  const [v1, v2] = [npmInstall('v1'), npmInstall('v2')];
  const first = resolveKits(['ddev'], v1, links);
  const second = resolveKits(['ddev'], v2, links);
  expect(second).not.toEqual(first);
  expect(resolveKits(['ddev'], v1, links)).toEqual(first);
  expect(realpathSync(first[0] as string)).toBe(realpathSync(join(v1, 'ddev')));
  expect(realpathSync(second[0] as string)).toBe(
    realpathSync(join(v2, 'ddev')),
  );
});

it('names the bundled kits when a name is unknown', () => {
  expect(() => resolveKits(['php'], root, join(root, 'links'))).toThrow(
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
