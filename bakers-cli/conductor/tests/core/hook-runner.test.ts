import { mkdtemp, realpath } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import { shellHookRunner } from '../../src/core/hook-runner.js';
import {
  type CommandRunner,
  commandRunner,
} from '../../src/plugins/commands.js';

// The conductor owns lifecycle-hook invocation, best-effort. These cases moved
// here from the herdr and orca executors, which no longer run hooks.
describe('shellHookRunner (best-effort)', () => {
  interface ErrLog {
    obj: Record<string, unknown>;
    msg?: string;
  }
  function spyLogger() {
    const errors: ErrLog[] = [];
    return {
      errors,
      logger: {
        debug() {},
        info() {},
        warn() {},
        error(obj: object, msg?: string) {
          errors.push({ obj: obj as Record<string, unknown>, msg });
        },
      },
    };
  }
  type Call = {
    key: string;
    cwd: string;
    command: string;
    env?: Record<string, string>;
  };
  /** A runner double: records each call and answers with `exitCode`. */
  function fakeRunner(exitCode = 0, output = '') {
    const calls: Call[] = [];
    const runner: Pick<CommandRunner, 'run'> = {
      run: async (key, cwd, command, opts) => {
        calls.push({
          key,
          cwd,
          command,
          ...(opts?.env ? { env: opts.env } : {}),
        });
        return { exitCode, output };
      },
    };
    return { calls, runner };
  }

  it('logs an error (name+worktree+ticket) and does NOT throw when the command fails', async () => {
    const { logger, errors } = spyLogger();
    const { calls, runner } = fakeRunner(2, 'hook boom');
    const runHook = shellHookRunner(
      { after_create: 'make worktree' },
      logger,
      runner,
    );

    // BB-237 AC-6: never throws, but REPORTS the outcome so the caller can
    // record the failure against the run.
    await expect(
      runHook('after_create', '/wt/x', { ticket: 'BB-1' }),
    ).resolves.toMatchObject({ hook: 'after_create', ran: true, ok: false });

    expect(calls).toEqual([
      { key: 'after_create', cwd: '/wt/x', command: 'make worktree' },
    ]);
    expect(errors).toHaveLength(1);
    expect(errors[0]?.msg).toBe('lifecycle hook failed');
    expect(errors[0]?.obj).toMatchObject({
      hook: 'after_create',
      worktree: '/wt/x',
      ticket: 'BB-1',
    });
    expect(String(errors[0]?.obj.err)).toContain('exit 2');
    expect(String(errors[0]?.obj.err)).toContain('hook boom');
  });

  it('reports a runner refusal (no environment yet) as a failed hook', async () => {
    const { logger } = spyLogger();
    const runHook = shellHookRunner({ after_done: 'x' }, logger, {
      run: async () => {
        throw new Error('runtime-sbx: no sandbox for /w yet');
      },
    });
    const result = await runHook('after_done', '/w', { ticket: 'BB-1' });
    expect(result).toMatchObject({ ran: true, ok: false });
    expect(result.error).toContain('runtime-sbx: no sandbox for /w yet');
  });

  it('is a silent no-op when no command is configured for the hook', async () => {
    const { logger, errors } = spyLogger();
    const { calls, runner } = fakeRunner();
    const runHook = shellHookRunner({}, logger, runner);

    const result = await runHook('before_run', '/wt/x', { ticket: 'BB-1' });

    expect(calls).toEqual([]);
    expect(errors).toEqual([]);
    // BB-237: "nothing configured" is reported as ran=false / ok=true, so the
    // caller can tell an unconfigured slot from a successful command.
    expect(result).toEqual({ hook: 'before_run', ran: false, ok: true });
  });

  it('is a silent no-op when the config has no hooks at all', async () => {
    const { logger } = spyLogger();
    const runHook = shellHookRunner(undefined, logger, {
      run: async () => {
        throw new Error('must not run');
      },
    });
    await expect(
      runHook('after_create', '/w', { ticket: 'BAKERS-1' }),
    ).resolves.toEqual({ hook: 'after_create', ran: false, ok: true });
  });

  it('runs the configured command in the given cwd on success', async () => {
    const { logger, errors } = spyLogger();
    const { calls, runner } = fakeRunner();
    const runHook = shellHookRunner(
      { after_done: 'make clean' },
      logger,
      runner,
    );

    const result = await runHook('after_done', '/wt/done', { ticket: 'BB-9' });

    expect(calls).toEqual([
      { key: 'after_done', cwd: '/wt/done', command: 'make clean' },
    ]);
    expect(errors).toEqual([]);
    expect(result).toEqual({ hook: 'after_done', ran: true, ok: true });
  });

  it('forwards the resolved run env to the runner (BB-99)', async () => {
    const { logger, errors } = spyLogger();
    const { calls, runner } = fakeRunner();
    const runHook = shellHookRunner({ before_run: 'echo hi' }, logger, runner);

    await runHook(
      'before_run',
      '/wt/x',
      { ticket: 'BB-1' },
      { DRUPAL11_DB_URL: 'mysql://a' },
    );

    expect(calls[0]?.env).toEqual({ DRUPAL11_DB_URL: 'mysql://a' });
    expect(errors).toEqual([]);
  });

  it('reports a failing hook without logging env values', async () => {
    const { logger, errors } = spyLogger();
    const runHook = shellHookRunner(
      { before_run: 'exit 3' },
      logger,
      fakeRunner(3).runner,
    );
    const result = await runHook(
      'before_run',
      '/w',
      { ticket: 'BAKERS-1' },
      { SECRET: 'hunter2' },
    );
    expect(result).toMatchObject({ hook: 'before_run', ran: true, ok: false });
    expect(result.error).toContain('exit 3');
    expect(errors).toHaveLength(1);
    expect(JSON.stringify(errors)).not.toContain('hunter2');
  });

  it("runs a hook through the worktree runtime's envCommand, its env forwarded by name", async () => {
    const { logger } = spyLogger();
    const dir = await realpath(await mkdtemp(join(tmpdir(), 'bb-hook-')));
    const placed: string[] = [];
    const runHook = shellHookRunner(
      { after_create: 'echo "$DB_URL" > hook.out' },
      logger,
      commandRunner({
        envCommand: () => (_, command, names) => {
          placed.push(`${names.join(',')} ${command}`);
          return command;
        },
      }),
    );
    const result = await runHook(
      'after_create',
      dir,
      { ticket: 'BB-1' },
      { DB_URL: 'mysql://secret' },
    );
    expect(result).toEqual({ hook: 'after_create', ran: true, ok: true });
    expect(placed).toEqual([
      'BAKERS_WORKTREE_PATH,BAKERS_RUNTIME_ISOLATES,BAKERS_RUNTIME_BOUNDARY,BAKERS_RUNTIME_ENVIRONMENT,DB_URL echo "$DB_URL" > hook.out',
    ]);
  });
});
