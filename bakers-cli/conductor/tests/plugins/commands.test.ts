import { mkdtemp, realpath } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import { commandRunner, type EnvCommand } from '../../src/plugins/commands.js';
import type { RuntimeTraits } from '../../src/plugins/runtime.js';

const isolating: RuntimeTraits = {
  isolates: true,
  boundary: 'container',
  environment: 'host',
};

// Stands in for `sbx exec … sh -c <command> sh "$@"`: marks the command and the forwarded env names.
const marking: EnvCommand = (_worktreePath, command, envNames) =>
  `echo "MARK ${envNames.join(',')}"; sh -c '${command.replaceAll("'", `'\\''`)}' sh "$@"`;

const tempDir = async () =>
  realpath(await mkdtemp(join(tmpdir(), 'bb-commands-')));

describe('commandRunner', () => {
  it('runs a command on the host unchanged without a runtime wrapper', async () => {
    const dir = await tempDir();
    const result = await commandRunner().run('provision_up', dir, 'echo up');
    expect(result).toEqual({ exitCode: 0, output: 'up\n' });
  });

  it("wraps a command through the worktree runtime's envCommand, args and env names kept", async () => {
    const dir = await tempDir();
    const runner = commandRunner({ envCommand: () => marking });
    const result = await runner.run(
      'provision_exec.show',
      dir,
      'printf "<%s>" "$DB_URL" -- "$@"',
      { args: ['a b', ';id'], env: { DB_URL: 'secret-value' } },
    );
    expect(result.output).toBe(
      'MARK BAKERS_WORKTREE_PATH,BAKERS_RUNTIME_ISOLATES,BAKERS_RUNTIME_BOUNDARY,BAKERS_RUNTIME_ENVIRONMENT,DB_URL\n<secret-value><--><a b><;id>',
    );
  });

  it('keeps the last 64 KiB of output, or the last maxBytes when given', async () => {
    const dir = await tempDir();
    const big = 'head -c 100000 /dev/zero | tr "\\0" x';
    const runner = commandRunner();
    expect((await runner.run('k', dir, big)).output).toHaveLength(64 * 1024);
    expect(
      (await runner.run('k', dir, big, { maxBytes: 200_000 })).output,
    ).toHaveLength(100_000);
  });

  it('never puts env values into the wrapped command', async () => {
    const seen: string[] = [];
    const runner = commandRunner({
      envCommand: () => (wt, command, names) => {
        seen.push(marking(wt, command, names));
        return marking(wt, command, names);
      },
    });
    await runner.run('after_create', await tempDir(), 'true', {
      env: { DB_URL: 'secret-value' },
    });
    expect(seen.join('')).not.toContain('secret-value');
  });

  it('passes the command key to envCommand', async () => {
    const keys: Array<string | undefined> = [];
    const runner = commandRunner({
      envCommand: () => (wt, command, names, key) => {
        keys.push(key);
        return marking(wt, command, names);
      },
    });
    await runner.run('provision_up', await tempDir(), 'true');
    expect(keys).toEqual(['provision_up']);
  });

  it('runs a key the machine placement moves to the host unwrapped', async () => {
    const runner = commandRunner({
      envCommand: () => marking,
      placement: { 'provision_exec.deploy': 'host' },
    });
    const dir = await tempDir();
    expect(
      (await runner.run('provision_exec.deploy', dir, 'echo d')).output,
    ).toBe('d\n');
    expect((await runner.run('provision_up', dir, 'echo u')).output).toMatch(
      /^MARK /,
    );
  });

  it('runs on the host when the runtime has no envCommand', async () => {
    const runner = commandRunner({
      envCommand: () => null,
      runtime: isolating,
    });
    expect(
      (await runner.run('after_create', await tempDir(), 'echo h')).output,
    ).toBe('h\n');
  });

  it('refuses an isolating worktree whose runtime is unknown since a restart', async () => {
    const dir = await tempDir();
    const runner = commandRunner({
      envCommand: () => undefined,
      runtime: () => isolating,
    });
    await expect(runner.run('provision_up', dir, 'echo up')).rejects.toThrow(
      `runtime of ${dir} unknown since the runner restarted; the next dispatch restores it`,
    );
  });

  it("reports the runtime's refusal as the error", async () => {
    const runner = commandRunner({
      envCommand: () => () => {
        throw new Error('runtime-sbx: no sandbox for /w yet');
      },
    });
    await expect(
      runner.run('after_create', await tempDir(), 'true'),
    ).rejects.toThrow('runtime-sbx: no sandbox for /w yet');
  });

  it('joins a running identical call instead of starting a second one', async () => {
    const dir = await tempDir();
    const runner = commandRunner({ envCommand: () => marking });
    const command = 'echo x >> count; sleep 0.2; cat count';
    const [a, b] = await Promise.all([
      runner.run('provision_up', dir, command, { join: true }),
      runner.run('provision_up', dir, command, { join: true }),
    ]);
    expect(a.output).toMatch(/\nx\n$/);
    expect(b).toBe(a);
  });

  it('kills a command at its timeout', async () => {
    const result = await commandRunner({ timeoutMs: 100 }).run(
      'after_create',
      await tempDir(),
      'sleep 5',
    );
    expect(result.exitCode).toBe(124);
    expect(result.output).toContain('(killed: SIGTERM)');
  });
});

describe('commandRunner with an asynchronous runtime lookup', () => {
  it('places a command by the looked-up runtime, on the host for null', async () => {
    const dir = await tempDir();
    const wrapped = commandRunner({
      envCommand: async () => marking,
      runtime: isolating,
    });
    expect((await wrapped.run('after_done', dir, 'echo d')).output).toMatch(
      /^MARK /,
    );
    const host = commandRunner({
      envCommand: async () => null,
      runtime: isolating,
    });
    expect((await host.run('after_done', dir, 'echo d')).output).toBe('d\n');
  });
});

describe('commandRunner stdoutOnly', () => {
  // Like `sbx exec` warning on its own stderr around the placed command.
  const noisy: EnvCommand = (_w, command) =>
    `echo "sbx: warning" >&2; sh -c '${command.replaceAll("'", `'\\''`)}' sh "$@"`;

  it("keeps the wrapper's stderr out of the output it returns", async () => {
    const runner = commandRunner({ envCommand: () => noisy });
    const dir = await tempDir();
    expect(
      (await runner.run('ports', dir, 'echo "[]"', { stdoutOnly: true }))
        .output,
    ).toBe('[]\n');
    expect((await runner.run('ports', dir, 'echo "[]"')).output).toContain(
      'sbx: warning',
    );
  });
});

describe('commandRunner wraps', () => {
  it("tells whether the key's run of a worktree goes through a runtime", async () => {
    const dir = await tempDir();
    expect(await commandRunner().wraps('ports', dir)).toBe(false);
    expect(
      await commandRunner({ envCommand: () => marking }).wraps('ports', dir),
    ).toBe(true);
    expect(
      await commandRunner({
        envCommand: () => marking,
        placement: { ports: 'host' },
      }).wraps('ports', dir),
    ).toBe(false);
  });

  it('refuses an isolating worktree whose runtime is unknown', async () => {
    const runner = commandRunner({
      envCommand: () => undefined,
      runtime: isolating,
    });
    await expect(runner.wraps('ports', await tempDir())).rejects.toThrow(
      /unknown since the runner restarted/,
    );
  });
});

describe('commandRunner runtime traits', () => {
  const show =
    'echo "$BAKERS_RUNTIME_ISOLATES $BAKERS_RUNTIME_BOUNDARY $BAKERS_RUNTIME_ENVIRONMENT"';

  it("exports the worktree runtime's boundary and environment to every command", async () => {
    const dir = await tempDir();
    const sbx: RuntimeTraits = {
      isolates: true,
      boundary: 'microvm',
      environment: 'run',
    };
    const runner = commandRunner({
      runtime: (w) => (w === dir ? sbx : isolating),
    });
    expect((await runner.run('provision_up', dir, show)).output).toBe(
      '1 microvm run\n',
    );
    expect(runner.runtime(dir)).toEqual(sbx);
  });

  it('exports the host traits without a runtime', async () => {
    const runner = commandRunner();
    const dir = await tempDir();
    expect((await runner.run('provision_up', dir, show)).output).toBe(
      '0 none host\n',
    );
    expect(runner.runtime(dir)).toEqual({
      isolates: false,
      boundary: 'none',
      environment: 'host',
    });
  });
});
