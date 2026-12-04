import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { machineRemote } from '../../src/process/machine-remote.js';

describe('machineRemote', () => {
  let home: string;
  const originalHome = process.env.BAKERS_HOME;

  beforeEach(() => {
    home = mkdtempSync(join(tmpdir(), 'bakers-machine-remote-'));
    process.env.BAKERS_HOME = join(home, '.bakers');
  });

  afterEach(() => {
    rmSync(home, { recursive: true, force: true });
    if (originalHome === undefined) delete process.env.BAKERS_HOME;
    else process.env.BAKERS_HOME = originalHome;
  });

  it('refuses with a fix hint when the machine has no connection', async () => {
    await expect(machineRemote()).rejects.toThrow(
      /No connection config at .*bakers config init --scope connection/,
    );
  });
});
