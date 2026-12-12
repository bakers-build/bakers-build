import { spawnSync } from 'node:child_process';
import { mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import { type PlacedRun, placedClaimerDeps } from '../src/placed.js';

// Like the conductor's runner around `sbx exec`: `sh -c` with "$@", the
// wrapper's and the command's stderr interleaved unless `stdoutOnly`.
const run: PlacedRun = async (command, options = {}) => {
  const r = spawnSync('sh', ['-c', command, 'sh', ...(options.args ?? [])], {
    encoding: 'utf8',
  });
  const stderr = `sbx: warning\n${r.stderr}`;
  return {
    exitCode: r.status ?? 124,
    output: options.stdoutOnly ? r.stdout : stderr + r.stdout,
  };
};

describe('placedClaimerDeps', () => {
  const worktree = mkdtempSync(join(tmpdir(), 'bb-placed-'));
  const deps = placedClaimerDeps(run, worktree);

  it('hands every argument to the command intact, in the worktree by default', async () => {
    const r = await deps.run('printf', ['<%s>', 'a b', `"q'`, '$(id)']);
    expect(r).toMatchObject({ ok: true, stdout: `<a b><"q'><$(id)>` });
    expect((await deps.run('pwd', [])).stdout.trim()).toBe(worktree);
    expect((await deps.run('pwd', [], '/')).stdout.trim()).toBe('/');
  });

  it("keeps the command's and the runtime wrapper's stderr out of its stdout and reports a failure", async () => {
    const r = await deps.run('sh', ['-c', 'echo out; echo err >&2; exit 3']);
    expect(r).toMatchObject({ ok: false, stdout: 'out\n', exitCode: 3 });
  });

  it('reads a file, null when it is missing', async () => {
    const file = join(worktree, 'config yaml');
    writeFileSync(file, 'name: x\n');
    expect(await deps.readFile(file)).toBe('name: x\n');
    expect(await deps.readFile(join(worktree, 'missing'))).toBeNull();
  });
});
