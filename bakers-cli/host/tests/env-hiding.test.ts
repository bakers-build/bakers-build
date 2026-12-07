import { mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { pathToFileURL } from 'node:url';
import { configExport } from '@bakers-build/core';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { runHost } from '../src/host.js';

// Any command error that quotes a value env() returned prints env('NAME').
describe('host error output', () => {
  const savedCode = process.exitCode;
  const savedCommands = process.env.BAKERS_COMMANDS;
  afterEach(() => {
    process.exitCode = savedCode;
    if (savedCommands === undefined) delete process.env.BAKERS_COMMANDS;
    else process.env.BAKERS_COMMANDS = savedCommands;
    vi.restoreAllMocks();
  });

  it('writes env(NAME) in place of a value env() returned', async () => {
    await configExport(
      ({ env }: { env: (name: string) => string }) => env('HOST_SECRET'),
      { project: '', shell: { HOST_SECRET: 'host-secret-value' } },
    );
    const dir = mkdtempSync(join(tmpdir(), 'bakers-host-env-'));
    const plugin = join(dir, 'boom.mjs');
    writeFileSync(
      plugin,
      `export default { kind: 'command', name: 'boom', register(program) {
  program.command('boom').action(() => { throw new Error('rejected host-secret-value'); });
} };`,
    );
    process.env.BAKERS_COMMANDS = JSON.stringify([
      { name: 'boom', plugin: './boom.mjs', describe: 'boom' },
    ]);
    let err = '';
    vi.spyOn(process.stderr, 'write').mockImplementation((chunk) => {
      err += chunk;
      return true;
    });
    await runHost(['boom'], { bases: [pathToFileURL(`${dir}/`).href] });
    expect(err).toContain("rejected env('HOST_SECRET')");
    expect(err).not.toContain('host-secret-value');
  });
});
