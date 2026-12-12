import { execFileSync } from 'node:child_process';
import {
  chmodSync,
  lstatSync,
  mkdirSync,
  mkdtempSync,
  readdirSync,
  readFileSync,
  rmSync,
  writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { expect, it } from 'vitest';

const machineOf = (file: string): Record<string, unknown> =>
  JSON.parse(
    execFileSync(
      process.execPath,
      [
        '--input-type=module',
        '-e',
        'const {default: m} = await import(process.argv[1]); console.log(JSON.stringify(m));',
        file,
      ],
      { encoding: 'utf8' },
    ),
  );

it('gives the playground its own machine and home, nothing taken from the host machine or the calling run', () => {
  const root = mkdtempSync(join(tmpdir(), 'playground-machine-'));
  try {
    const scripts = join(root, '.bakers/scripts');
    const hostHome = join(root, 'real-machine');
    mkdirSync(scripts, { recursive: true });
    mkdirSync(hostHome);
    mkdirSync(join(root, 'workspaces/bakers-playground'), { recursive: true });
    const script = join(scripts, 'conductor-e2e.sh');
    writeFileSync(
      script,
      readFileSync(
        new URL(
          '../../../../.bakers/scripts/conductor-e2e.sh',
          import.meta.url,
        ),
      ),
    );
    // The teardown it calls records the environment it was given.
    const seen = join(root, 'teardown-env');
    writeFileSync(
      join(scripts, 'teardown-test-project.sh'),
      `env > ${JSON.stringify(seen)}\n`,
    );
    chmodSync(join(scripts, 'teardown-test-project.sh'), 0o755);
    const original = `export default ${JSON.stringify({ machine_id: 'host-machine', addons: ['@bakers-build/addon-runtime-docker'] })};`;
    const hostMachine = join(hostHome, 'machine.config.js');
    writeFileSync(hostMachine, original);
    const run = {
      ...process.env,
      BAKERS_HOME: hostHome,
      BAKERS_PROJECT: 'bakers',
      BAKERS_URL: 'https://app.example',
      BAKERS_CONDUCTOR_ID: 'host-machine-bakers-conductor',
    };

    execFileSync('bash', [script, 'teardown'], { env: run });

    const home = join(root, 'workspaces/.bakers-playground-home');
    const file = join(home, 'machine.config.js');
    const machine = machineOf(file);
    expect(machine.machine_id).toMatch(/^[0-9a-f-]{36}$/);
    expect(readFileSync(file, 'utf8')).not.toContain(hostHome);
    expect(
      readdirSync(home).filter((name) =>
        lstatSync(join(home, name)).isSymbolicLink(),
      ),
    ).toEqual([]);
    const env = readFileSync(seen, 'utf8').split('\n');
    expect(env.filter((line) => line.startsWith('BAKERS_'))).toEqual([
      `BAKERS_HOME=${home}`,
    ]);
    // runtime-sbx keeps its sandbox prefix and secret record under the cache, not BAKERS_HOME.
    expect(env).toContain(`XDG_CACHE_HOME=${join(home, 'cache')}`);
    expect(readFileSync(hostMachine, 'utf8')).toBe(original);

    // A second call, and a child conductor inheriting this home, keep the same machine.
    execFileSync('bash', [script, 'teardown'], { env: run });
    execFileSync('bash', [script, 'teardown'], {
      env: { ...process.env, BAKERS_HOME: home },
    });
    expect(machineOf(file).machine_id).toBe(machine.machine_id);
  } finally {
    rmSync(root, { recursive: true, force: true });
  }
});
