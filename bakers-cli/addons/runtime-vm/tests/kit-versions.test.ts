import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { afterEach, beforeEach, expect, it } from 'vitest';
import { ddevVersion } from '../src/kit-versions.js';

let root: string;
let file: string;
beforeEach(() => {
  root = mkdtempSync(join(tmpdir(), 'bb-kit-versions-'));
  file = join(root, 'config.yaml');
});
afterEach(() => rmSync(root, { recursive: true, force: true }));

const withRange = (range: string) => {
  writeFileSync(
    file,
    `name: x\nddev_version_constraint: ${JSON.stringify(range)}\n`,
  );
  return () => ddevVersion(file, '1.25.6');
};

it('takes the default without a config or a constraint', () => {
  expect(ddevVersion(file, '1.25.6')).toBe('1.25.6');
  expect(withRange('')()).toBe('1.25.6');
  writeFileSync(file, '# empty\n');
  expect(ddevVersion(file, '1.25.6')).toBe('1.25.6');
});

it.each([
  '>= 1.24.8',
  '>= 1.24, < 2',
  '>=v1.25.0',
  '^1.25 || ^2',
  '~1.25',
  '>= 1.25.0-alpha1',
])('takes the default when it satisfies %s', (range) => {
  expect(withRange(range)()).toBe('1.25.6');
});

it.each([
  '>= 1.26',
  '< 1.25',
  '1.24.8',
])('asks for a version when the default misses %s', (range) => {
  expect(withRange(range)).toThrow(
    `the ddev kit's default version 1.25.6 does not satisfy ddev_version_constraint "${range}" of ${file}; set runtime.kits.ddev.version in the project config`,
  );
});

it('asks for a version when the constraint cannot be read', () => {
  expect(withRange('newest')).toThrow(
    /cannot read .*"newest".*runtime\.kits\.ddev\.version/,
  );
});

it('names a config that cannot be read', () => {
  writeFileSync(file, 'a: [');
  expect(() => ddevVersion(file, '1.25.6')).toThrow(file);
  rmSync(file);
  mkdirSync(file);
  expect(() => ddevVersion(file, '1.25.6')).toThrow(file);
});
