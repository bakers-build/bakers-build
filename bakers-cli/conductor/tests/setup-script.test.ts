import { spawnSync } from 'node:child_process';
import {
  chmodSync,
  copyFileSync,
  existsSync,
  lstatSync,
  mkdirSync,
  mkdtempSync,
  readFileSync,
  realpathSync,
  writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { describe, expect, it } from 'vitest';

// setup.sh takes a fresh clone to a working CLI. Its build step delegates to pnpm's
// topological `pnpm -r run build`, so a new package or dependency edge needs no
// script change; a hand-ordered tsc list once skipped @bakers-build/message and
// built addons before their dependencies. Here the real script runs in a temp
// repo with a fake pnpm that only logs its arguments; the real build is pnpm's job.

const SETUP = fileURLToPath(new URL('../../scripts/setup.sh', import.meta.url));
const SHIM = fileURLToPath(
  new URL('../../templates/bakers.pathshim.sh', import.meta.url),
);

function runSetupOnFreshRepo() {
  const box = mkdtempSync(join(tmpdir(), 'setup-sh-'));
  const repo = join(box, 'repo');
  const cli = join(repo, 'bakers-cli');
  mkdirSync(join(cli, 'scripts'), { recursive: true });
  mkdirSync(join(cli, 'templates'), { recursive: true });
  mkdirSync(join(cli, 'core'), { recursive: true });
  copyFileSync(SETUP, join(cli, 'scripts', 'setup.sh'));
  copyFileSync(SHIM, join(cli, 'templates', 'bakers.pathshim.sh'));
  writeFileSync(
    join(cli, 'core', 'package.json'),
    JSON.stringify({ name: '@bakers-build/core' }),
  );

  const bin = join(box, 'bin');
  const pnpmLog = join(box, 'pnpm.log');
  mkdirSync(bin);
  writeFileSync(
    join(bin, 'pnpm'),
    `#!/bin/sh\necho "$*" >> "${pnpmLog}"\n`,
  );
  chmodSync(join(bin, 'pnpm'), 0o755);

  const home = join(box, 'home');
  mkdirSync(home);
  const result = spawnSync('bash', [join(cli, 'scripts', 'setup.sh')], {
    encoding: 'utf8',
    // No herdr and no real pnpm: only the fake bin, node's own dir and coreutils.
    env: {
      HOME: home,
      PATH: `${bin}:${dirname(process.execPath)}:/usr/bin:/bin`,
    },
  });
  const pnpmCalls = existsSync(pnpmLog)
    ? readFileSync(pnpmLog, 'utf8').trim().split('\n')
    : [];
  return { result, pnpmCalls, repo, cli };
}

describe('setup.sh on a fresh clone', () => {
  it('builds every workspace package through pnpm and links the farm', () => {
    const { result, pnpmCalls, repo, cli } = runSetupOnFreshRepo();

    expect(result.status, result.stderr).toBe(0);
    expect(pnpmCalls).toContain('-r run build');

    const link = join(repo, 'node_modules', '@bakers-build', 'core');
    expect(lstatSync(link).isSymbolicLink()).toBe(true);
    expect(realpathSync(link)).toBe(realpathSync(join(cli, 'core')));
  });
});
