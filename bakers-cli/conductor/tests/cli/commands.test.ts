import { mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import {
  FakeBbRemote,
  FakeExecutor,
  FakeWorkspace,
} from '@bakers-build/addon-fake';
import type { ConductorFileConfig } from '@bakers-build/conductor/contract';
import { afterEach, describe, expect, it, vi } from 'vitest';
import {
  type BbCliDeps,
  buildConductorProgram,
} from '../../src/commands/conductor.js';

function quietProgram() {
  const program = buildConductorProgram().exitOverride();
  program.configureOutput({ writeErr: () => {} });
  for (const command of program.commands)
    command.exitOverride().configureOutput({ writeErr: () => {} });
  return program;
}

it('mounts the conductor group with autostart, start, once, check, clean, stop, ls, status and tools', () => {
  const oven = buildConductorProgram().commands.find(
    (c) => c.name() === 'conductor',
  );
  expect(oven?.commands.map((c) => c.name()).sort()).toEqual([
    'autostart',
    'check',
    'clean',
    'ls',
    'once',
    'start',
    'status',
    'stop',
    'tools',
  ]);
  expect(oven?.options.map((o) => o.long)).toEqual([
    '--log-level',
    '--log-sink',
  ]);
});

// `oven` is only a host-level alias (rewritten by the host); a program built
// from createConductorCommand knows `conductor` alone.
it.each([['oven'], ['bake']])('`%s` is an unknown command', async (name) => {
  await expect(
    quietProgram().parseAsync([name, 'start'], { from: 'user' }),
  ).rejects.toMatchObject({ code: 'commander.unknownCommand' });
});

it('removed conductor init, poll and reap are ordinary unknown subcommands before configuration loading', async () => {
  for (const sub of ['init', 'poll', 'reap'])
    await expect(
      quietProgram().parseAsync(['conductor', sub], { from: 'user' }),
    ).rejects.toMatchObject({ code: 'commander.unknownCommand' });
});

describe('conductor start --dry-run', () => {
  afterEach(() => {
    vi.unstubAllEnvs();
    process.exitCode = undefined;
  });

  async function dryRun(deps: BbCliDeps): Promise<string[]> {
    const errors: string[] = [];
    const err = vi.spyOn(console, 'error').mockImplementation((m) => {
      errors.push(String(m));
    });
    const log = vi.spyOn(console, 'log').mockImplementation(() => {});
    try {
      await buildConductorProgram(deps).parseAsync(
        ['conductor', 'start', '--dry-run'],
        {
          from: 'user',
        },
      );
    } finally {
      err.mockRestore();
      log.mockRestore();
    }
    return errors;
  }

  it('exits 0 on a config that loads, without registering a conductor', async () => {
    const dir = mkdtempSync(join(tmpdir(), 'bakers-dry-run-'));
    vi.stubEnv('BAKERS_CONDUCTOR_LOG', 'file');
    const remote = new FakeBbRemote();
    const register = vi.spyOn(remote, 'registerConductor');

    await dryRun({
      remote,
      config: {
        config_path: join(dir, 'project.config.js'),
      } as ConductorFileConfig,
      executor: new FakeExecutor({ outcome: 'exited' }),
      workspace: new FakeWorkspace(),
      agents: [],
    });

    expect(process.exitCode ?? 0).toBe(0);
    expect(register).not.toHaveBeenCalled();
  });

  it.each([
    [
      'a syntax error',
      "export default { project: { name: 'bakers' }, oops: };",
      /project: \{ name/,
    ],
    [
      'a throwing import',
      "const t = typo.value;\nexport default { project: { name: 'bakers' } };",
      /typo is not defined/,
    ],
  ])('exits 1 naming the error on a config with %s', async (_name, body, error) => {
    const dir = mkdtempSync(join(tmpdir(), 'bakers-dry-run-'));
    const file = join(dir, 'project.config.js');
    writeFileSync(file, body);
    vi.stubEnv('BAKERS_CONDUCTOR_CONFIG', file);

    const errors = await dryRun({});

    expect(process.exitCode).toBe(1);
    expect(errors.join('\n')).toMatch(error);
  });
});

describe('conductor autostart and ls', () => {
  afterEach(() => {
    process.exitCode = undefined;
    vi.restoreAllMocks();
  });
  const config = {
    config_path: '/tmp/x/project.config.js',
    conductor_id: 'cid-1',
  } as ConductorFileConfig;
  const run = (deps: BbCliDeps, ...args: string[]) =>
    buildConductorProgram(deps).parseAsync(['conductor', ...args], {
      from: 'user',
    });

  it('autostart on writes the flag for this checkout conductor', async () => {
    vi.spyOn(console, 'log').mockImplementation(() => {});
    const remote = new FakeBbRemote();
    const update = vi.spyOn(remote, 'updateConductor');
    await run({ remote, config }, 'autostart', 'on');
    expect(update).toHaveBeenCalledWith('cid-1', { autostart: true });
  });

  it('autostart maybe exits non-zero without writing', async () => {
    const err = vi.spyOn(console, 'error').mockImplementation(() => {});
    const remote = new FakeBbRemote();
    const update = vi.spyOn(remote, 'updateConductor');
    await run({ remote, config }, 'autostart', 'maybe');
    expect(process.exitCode).toBe(1);
    expect(err).toHaveBeenCalledWith(expect.stringMatching(/usage/));
    expect(update).not.toHaveBeenCalled();
  });

  it('ls prints the autostart column per row', async () => {
    const lines: string[] = [];
    vi.spyOn(console, 'log').mockImplementation((m) => {
      lines.push(String(m));
    });
    const remote = new FakeBbRemote();
    const row = {
      project: 'p',
      label: 'l',
      status: 'online',
      lastSeen: 0,
      load: 0,
      workspaceRoot: '/w',
      leaseExpiresAt: 0,
      maxParallel: 1,
    };
    vi.spyOn(remote, 'listConductors').mockResolvedValue([
      { ...row, id: 'a', autostart: true },
      { ...row, id: 'b', autostart: false },
    ]);
    await run({ remote, config }, 'ls');
    // label, status, project, workspaceRoot, autostart, id (id stays last).
    const cols = (id: string) =>
      lines.find((l) => l.endsWith(`\t${id}`))?.split('\t');
    expect(cols('a')).toEqual(['l', expect.any(String), 'p', '/w', 'yes', 'a']);
    expect(cols('b')).toEqual(['l', expect.any(String), 'p', '/w', 'no', 'b']);
  });
});
