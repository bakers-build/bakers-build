import { realpathSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, it } from 'vitest';
import { dockerPackageDir } from '../src/index.js';

const cli = realpathSync(fileURLToPath(new URL('../../..', import.meta.url)));

it('finds the Docker runtime from a source checkout, whose launcher does not depend on it', () => {
  expect(() => dockerPackageDir([])).toThrow('does not provide');
  expect(
    realpathSync(
      dockerPackageDir([
        join(cli, 'bin/bakers'),
        join(cli, 'host/package.json'),
      ]),
    ),
  ).toBe(join(cli, 'addons/runtime-docker'));
});
