import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import * as presetModule from '../src/preset.js';
import { ddevTools, OUTPUT_CAP, type Request } from '../src/tools.js';

const preset = { ...presetModule, tools: presetModule.tools.tools };

const describeJson = (approot = '/work/bb-7') =>
  JSON.stringify({
    raw: {
      name: 'bb-7',
      approot,
      status: 'running',
      primary_url: 'https://bb-7.ddev.site',
      services: { web: { status: 'running' }, db: { status: 'running' } },
    },
  });

/** `ddev describe` answers with `described`, the image build log with `stderr`, every other command with `result`. */
function fake(
  result: { exitCode: number; output: string },
  described = describeJson(),
  stderr = '',
) {
  const calls: {
    command: string;
    timeoutMs?: number;
    args?: readonly string[];
  }[] = [];
  const req = (args: Record<string, unknown> = {}): Request => ({
    worktreePath: '/work/bb-7',
    args,
    signal: new AbortController().signal,
    // The conductor's command runner: the runtime places every command.
    run: async (command, opts) => {
      calls.push({
        command,
        timeoutMs: opts?.timeoutMs,
        ...(opts?.args ? { args: opts.args } : {}),
      });
      if (command === GUARD) return { exitCode: 0, output: stderr };
      return command.startsWith('ddev describe')
        ? { exitCode: 0, output: described }
        : result;
    },
  });
  return { tools: ddevTools(), calls, req };
}

const describeCall = { command: 'ddev describe -j', timeoutMs: 300_000 };
const GUARD = 'ddev exec log-stderr.sh --show';
const guardCall = { command: GUARD, timeoutMs: 300_000 };

describe('ddev tools', () => {
  it("ddev_status describes the worktree's project as a summary", async () => {
    const { tools, calls, req } = fake({ exitCode: 0, output: '' });
    const result = await tools.ddev_status(req());
    expect(calls).toEqual([describeCall]);
    expect(JSON.parse(result.text)).toEqual({
      name: 'bb-7',
      status: 'running',
      primary_url: 'https://bb-7.ddev.site',
      services: { web: 'running', db: 'running' },
    });
  });

  it('ddev_start starts the project in the worktree with a 10 minute timeout', async () => {
    const { tools, calls, req } = fake({ exitCode: 0, output: 'Started' });
    expect((await tools.ddev_start(req())).text).toBe('exit 0\nStarted');
    expect(calls).toEqual([
      describeCall,
      { command: 'ddev start', timeoutMs: 600_000 },
      guardCall,
    ]);
  });

  it('fails a start whose image build logged errors, with that log', async () => {
    const log = 'composer self-update --2 failed: getcomposer.org blocked';
    const { tools, req } = fake(
      { exitCode: 0, output: 'Started' },
      describeJson(),
      log,
    );
    await expect(tools.ddev_start(req())).rejects.toThrow(
      `exit 0\nStarted\n${GUARD}:\n${log}`,
    );
    await expect(tools.ddev(req({ args: ['restart'] }))).rejects.toThrow(log);
    await expect(tools.ddev(req({ args: ['start', '-y'] }))).rejects.toThrow(
      log,
    );
  });

  it('checks the image build log only after start and restart', async () => {
    const { tools, calls, req } = fake(
      { exitCode: 0, output: 'ok' },
      describeJson(),
      'stale error',
    );
    await tools.ddev(req({ args: ['exec', 'ls'] }));
    expect(calls.map((c) => c.command)).not.toContain(GUARD);
    const clean = fake({ exitCode: 0, output: 'ok' });
    expect(
      (await clean.tools.ddev(clean.req({ args: ['restart'] }))).text,
    ).toBe('exit 0\nok');
    expect(clean.calls.at(-1)).toEqual(guardCall);
  });

  it('declares every tool as a command tool and spawns no process itself', () => {
    expect(preset.tools.ddev_status.kind).toBe('command');
    expect(preset.tools.ddev_start.kind).toBe('command');
    expect(preset.tools.ddev.kind).toBe('command');
    const source = readFileSync(
      new URL('../src/tools.ts', import.meta.url),
      'utf8',
    );
    expect(source).not.toContain('child_process');
  });

  it('offers ddev_status and ddev_start where DDEV runs on the host, ddev where it runs in the run', async () => {
    const { tools } = fake({ exitCode: 0, output: '' });
    expect(Object.keys(tools).sort()).toEqual([
      'ddev',
      'ddev_start',
      'ddev_status',
    ]);
    expect(preset.tools.ddev_status.environment).toBe('host');
    expect(preset.tools.ddev_start.environment).toBe('host');
    expect(preset.tools.ddev.environment).toBe('run');
    expect(preset.tools.ddev_status.description).toMatch(
      /DDEV runs on the host.*only through these tools and the project's `provision_exec` keys/,
    );
    expect(preset.tools.ddev.description).toMatch(
      /environment runs inside this run.*everything ddev may do is allowed/,
    );
    expect(preset.tools.ddev.input).toEqual({
      type: 'object',
      required: ['args'],
      properties: {
        args: expect.objectContaining({
          type: 'array',
          items: { type: 'string' },
        }),
      },
    });
    // The project lists `.ddev` itself; the addon declares no protected path.
    expect(presetModule).not.toHaveProperty('runtime');
  });

  it('ddev passes its argv unchanged, flags and shell text included, never through a shell', async () => {
    const { tools, calls, req } = fake({ exitCode: 0, output: 'done' });
    const args = ['exec', '-s', 'db', 'echo "$x"; ls'];
    expect((await tools.ddev(req({ args }))).text).toBe('exit 0\ndone');
    expect(calls).toEqual([
      { command: 'ddev "$@"', timeoutMs: 1_800_000, args },
    ]);
  });

  it('ddev fails with the exit code and the output tail', async () => {
    const { tools, req } = fake({ exitCode: 1, output: 'no such command' });
    await expect(tools.ddev(req({ args: ['nope'] }))).rejects.toThrow(
      'exit 1\nno such command',
    );
  });

  it('fails with the exit code and keeps only the output tail', async () => {
    const big = `${'a'.repeat(OUTPUT_CAP)}TAIL`;
    const { tools, req } = fake({ exitCode: 2, output: big }, describeJson());
    const error = await tools.ddev_start(req()).then(
      () => undefined,
      (err: Error) => err,
    );
    expect(error?.message.startsWith('exit 2\n')).toBe(true);
    expect(error?.message.endsWith('TAIL')).toBe(true);
    expect(error?.message.length).toBeLessThanOrEqual(OUTPUT_CAP + 8);
  });

  // An unregistered worktree makes DDEV resolve the registered parent checkout.
  it.each([
    ['ddev_status', {}],
    ['ddev_start', {}],
  ])('%s refuses a project other than the worktree, message unchanged', async (tool) => {
    const described = describeJson('/projects/main');
    const { tools, calls, req } = fake(
      { exitCode: 0, output: 'ran' },
      described,
    );
    await expect(tools[tool](req())).rejects.toThrow(
      `DDEV resolves the project at /projects/main, not this worktree (/work/bb-7); run bash .bakers/scripts/worktree-post.sh in the worktree to register it.\n${described}`,
    );
    expect(calls).toEqual([describeCall]);
  });

  it('refuses without a command runner instead of running on the host', async () => {
    await expect(
      ddevTools().ddev_status({
        worktreePath: '/work/bb-7',
        args: {},
        signal: new AbortController().signal,
      }),
    ).rejects.toThrow(/command runner/);
  });
});
