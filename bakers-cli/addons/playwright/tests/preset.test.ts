import { basename, isAbsolute } from 'node:path';
import { parseKit } from '@bakers-build/addon-runtime-vm';
import { expect, it } from 'vitest';
import { kits } from '../preset.js';

it('offers the kit playwright, which every VM runtime can apply', () => {
  const other = { alias: 'other', description: 'Another kit', kit: '/other' };
  const [first, offered, ...rest] = kits([other]);
  expect([first, rest]).toEqual([other, []]);
  expect(offered?.alias).toBe('playwright');
  const dir = offered?.kit ?? '';
  expect(isAbsolute(dir)).toBe(true);
  expect(basename(dir)).toBe('playwright');
  expect(parseKit(dir)).toMatchObject({
    requires: ['node'],
    startup: [],
    unsupported: [],
  });
});
