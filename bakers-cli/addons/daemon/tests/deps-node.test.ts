import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { nodeDaemonDeps } from '../src/deps-node.js';

describe('nodeDaemonDeps', () => {
  let home: string;
  const originalHome = process.env.BAKERS_HOME;

  beforeEach(() => {
    home = mkdtempSync(join(tmpdir(), 'bakers-daemon-deps-'));
    process.env.BAKERS_HOME = join(home, '.bakers');
  });

  afterEach(() => {
    rmSync(home, { recursive: true, force: true });
    if (originalHome === undefined) delete process.env.BAKERS_HOME;
    else process.env.BAKERS_HOME = originalHome;
  });

  it('refuses with a fix hint when the machine has no machine id', async () => {
    await expect(nodeDaemonDeps().hostKey()).rejects.toThrow(
      /machine id.*bakers config init --scope machine/,
    );
  });
});
