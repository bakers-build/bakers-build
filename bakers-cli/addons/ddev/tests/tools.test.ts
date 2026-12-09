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

/** `ddev describe` answers with `described`, every other command with `result`. */
function fake(
  result: { exitCode: number; output: string },
  described = describeJson(),
) {
  const calls: { command: string; timeoutMs?: number }[] = [];
  const req = (): Request => ({
    worktreePath: '/work/bb-7',
    args: {},
    signal: new AbortController().signal,
    // The conductor's command runner: the runtime places every command.
    run: async (command, opts) => {
      calls.push({ command, timeoutMs: opts?.timeoutMs });
      return command.startsWith('ddev describe')
        ? { exitCode: 0, output: described }
        : result;
    },
  });
  return { tools: ddevTools(), calls, req };
}

const describeCall = { command: 'ddev describe -j', timeoutMs: 300_000 };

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
    ]);
  });

  it('declares both tools as command tools and spawns no process itself', () => {
    expect(preset.tools.ddev_status.kind).toBe('command');
    expect(preset.tools.ddev_start.kind).toBe('command');
    const source = readFileSync(
      new URL('../src/tools.ts', import.meta.url),
      'utf8',
    );
    expect(source).not.toContain('child_process');
  });

  it('serves no ddev_exec: site commands run through provision_exec', async () => {
    const { tools } = fake({ exitCode: 0, output: '' });
    expect(Object.keys(tools).sort()).toEqual(['ddev_start', 'ddev_status']);
    expect(Object.keys(preset.tools).sort()).toEqual([
      'ddev_start',
      'ddev_status',
    ]);
    // The project lists `.ddev` itself; the addon declares no protected path.
    expect(presetModule).not.toHaveProperty('runtime');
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
