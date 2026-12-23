import { execFileSync, spawnSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import {
  chmodSync,
  existsSync,
  lstatSync,
  mkdirSync,
  mkdtempSync,
  readdirSync,
  readFileSync,
  realpathSync,
  rmSync,
  symlinkSync,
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

/** Runs `conductor-e2e.sh teardown` in a scratch checkout with a stub sandbox CLI that lists `names`. */
function teardownWith(
  names: (prefix: string) => string[],
  options: {
    cli?: 'sbx' | 'msb' | undefined;
    playground?: boolean;
    rmFails?: boolean;
  } = {},
) {
  const { playground = true, rmFails = false } = options;
  const cli = 'cli' in options ? options.cli : 'sbx';
  const root = realpathSync(mkdtempSync(join(tmpdir(), 'playground-sbx-')));
  try {
    const scripts = join(root, '.bakers/scripts');
    const bin = join(root, 'bin');
    const log = join(root, 'log');
    mkdirSync(scripts, { recursive: true });
    mkdirSync(bin);
    if (playground)
      mkdirSync(join(root, 'workspaces/bakers-playground'), {
        recursive: true,
      });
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
    writeFileSync(
      join(scripts, 'teardown-test-project.sh'),
      `echo teardown >> '${log}'\n`,
    );
    // As addon-runtime-vm names them (its sandboxPrefix).
    const cache = join(
      root,
      'workspaces/.bakers-playground-home/cache/bakers',
      cli === 'msb' ? 'runtime-microsandbox' : 'runtime-sbx',
    );
    if (cli === 'msb') mkdirSync(cache, { recursive: true });
    const prefix = `bb-${createHash('sha256').update(cache).digest('hex').slice(0, 8)}-`;
    const list = JSON.stringify(names(prefix).map((name) => ({ name })));
    // Only what the script needs: a host's own sandbox CLI must stay out of reach.
    for (const tool of [
      'bash',
      'dirname',
      'mkdir',
      'env',
      'grep',
      'cat',
      'node',
    ])
      symlinkSync(
        execFileSync('bash', ['-c', `type -P ${tool}`], {
          encoding: 'utf8',
        }).trim(),
        join(bin, tool),
      );
    if (cli)
      writeFileSync(
        join(bin, cli),
        `#!/bin/bash\nif [ "$1" = ls ]; then echo '${list}'; else echo "$*" >> '${log}'; ${rmFails ? 'exit 1' : ''}\nfi\n`,
        { mode: 0o755 },
      );
    const run = spawnSync('bash', [script, 'teardown'], {
      env: { PATH: bin, HOME: root },
      encoding: 'utf8',
    });
    return {
      prefix,
      status: run.status,
      stderr: run.stderr,
      log: existsSync(log)
        ? readFileSync(log, 'utf8').split('\n').filter(Boolean)
        : [],
    };
  } finally {
    rmSync(root, { recursive: true, force: true });
  }
}

const mixed = (prefix: string) => [
  `${prefix}gle2e-1`,
  'bb-00000000-bakers-1',
  `${prefix}warm-shop-0123abcd`,
];

it('teardown removes the msb VMs of the playground as well', () => {
  const run = teardownWith(mixed, { cli: 'msb' });
  expect(run.status, run.stderr).toBe(0);
  expect(run.log).toEqual([
    'teardown',
    `rm -f ${run.prefix}gle2e-1`,
    `rm -f ${run.prefix}warm-shop-0123abcd`,
  ]);
});

it.each([
  true,
  false,
])('teardown removes the sandboxes of the playground prefix only, after its runner stopped (playground directory: %s)', (playground) => {
  const run = teardownWith(mixed, { playground });
  expect(run.status, run.stderr).toBe(0);
  expect(run.log).toEqual([
    ...(playground ? ['teardown'] : []),
    `rm -f ${run.prefix}gle2e-1`,
    `rm -f ${run.prefix}warm-shop-0123abcd`,
  ]);
});

it('teardown succeeds without sbx, and only warns when a sandbox cannot be removed', () => {
  const without = teardownWith(mixed, { cli: undefined });
  expect(without.status, without.stderr).toBe(0);
  expect(without.log).toEqual(['teardown']);

  const failing = teardownWith(mixed, { rmFails: true });
  expect(failing.status).toBe(0);
  expect(failing.stderr).toContain(`sbx rm -f ${failing.prefix}gle2e-1`);
});
