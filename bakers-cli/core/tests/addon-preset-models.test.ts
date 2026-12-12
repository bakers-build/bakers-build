import { existsSync, readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { expect, it } from 'vitest';

const addons = join(import.meta.dirname, '../../addons');

it('no addon preset pins a model version', () => {
  const presets = readdirSync(addons)
    .map((name) => join(addons, name, 'src/preset.ts'))
    .filter(existsSync);
  expect(presets.length).toBeGreaterThan(0);
  const pinned = presets.filter((file) =>
    /model:\s*['"][^'"]*\d[^'"]*['"]/.test(readFileSync(file, 'utf8')),
  );
  expect(pinned).toEqual([]);
});
