import {
  mkdirSync,
  mkdtempSync,
  readdirSync,
  readFileSync,
  rmSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { claudeAgent } from '@bakers-build/addon-claude';
import {
  FakeBbRemote,
  FakeExecutor,
  FakeWorkspace,
  fakeExecutor,
  fakeRemote,
  fakeWorkspace,
} from '@bakers-build/addon-fake';
import type {
  ConductorFileConfig,
  ConductorRegistration,
} from '@bakers-build/conductor/contract';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
  type BbCliDeps,
  buildConductorProgram,
} from '../../src/commands/conductor.js';
import { DEFAULT_AGENT_PROMPT } from '../../src/config.js';
import { Conductor } from '../../src/core/conductor.js';

vi.mock('dropsh', async (orig) => {
  const actual = await orig<typeof import('dropsh')>();
  return { ...actual, authStatus: vi.fn(async () => ({ loggedIn: true })) };
});

/**
 * A conductor started from an agent run's shell must not carry the run's
 * `BAKERS_RUN_UUID`: run cleanup SIGTERMs every process holding it. And a
 * conductor that stops says why in its log.
 */
describe('bakers conductor start --foreground: run marker and exit log', () => {
  let home: string;
  const saved = {
    home: process.env.BAKERS_HOME,
    log: process.env.BAKERS_CONDUCTOR_LOG,
    run: process.env.BAKERS_RUN_UUID,
  };

  beforeEach(() => {
    home = mkdtempSync(join(tmpdir(), 'bakers-run-marker-'));
    process.env.BAKERS_HOME = join(home, '.bakers');
    process.env.BAKERS_CONDUCTOR_LOG = 'file';
    mkdirSync(process.env.BAKERS_HOME);
  });

  afterEach(() => {
    rmSync(home, { recursive: true, force: true });
    for (const [key, value] of [
      ['BAKERS_HOME', saved.home],
      ['BAKERS_CONDUCTOR_LOG', saved.log],
      ['BAKERS_RUN_UUID', saved.run],
    ] as const) {
      if (value === undefined) delete process.env[key];
      else process.env[key] = value;
    }
  });

  it('started inside a run, re-execs once without the run marker and says so', async () => {
    process.env.BAKERS_RUN_UUID = 'run-1';
    const remote = new TickRemote();
    const execve = vi.fn();

    await start(remote, { execve });

    expect(execve).toHaveBeenCalledTimes(1);
    const [file, args, env] = execve.mock.calls[0] as [
      string,
      string[],
      NodeJS.ProcessEnv,
    ];
    expect(file).toBe(process.execPath);
    expect(args).toEqual([
      process.execPath,
      ...process.execArgv,
      ...process.argv.slice(1),
    ]);
    expect(env).not.toHaveProperty('BAKERS_RUN_UUID');
    expect(log()).toContain('started from run run-1; dropping the run marker');
    // The re-exec'd process is the conductor; this one never registered.
    expect(remote.registrations).toEqual([]);
  });

  it('started outside a run, serves without a re-exec', async () => {
    delete process.env.BAKERS_RUN_UUID;
    const remote = new TickRemote();
    remote.onTick = () => process.emit('SIGTERM');
    const execve = vi.fn();

    await start(remote, { execve });

    expect(execve).not.toHaveBeenCalled();
    expect(remote.registrations).not.toEqual([]);
  });

  it.each([
    'SIGTERM',
    'SIGINT',
    'SIGHUP',
  ] as const)('logs the stopping signal %s and why it stopped', async (signal) => {
    const remote = new TickRemote();
    remote.onTick = () => process.emit(signal);

    await start(remote);

    expect(log()).toContain(`stopping on ${signal}`);
    expect(entry('conductor stopped')).toMatchObject({ reason: signal });
    expect(remote.statusWrites).toEqual([['mid-fg', 'offline']]);
  });

  it('logs the error a failing serve loop throws', async () => {
    vi.spyOn(Conductor.prototype, 'serve').mockRejectedValueOnce(
      new Error('serve exploded'),
    );

    await expect(start(new TickRemote())).rejects.toThrow('serve exploded');

    expect(log()).toContain('conductor failed: Error: serve exploded');
    expect(entry('conductor stopped')).toMatchObject({ reason: 'error' });
  });

  async function start(
    remote: TickRemote,
    extra: Partial<BbCliDeps> = {},
  ): Promise<void> {
    const deps: BbCliDeps = {
      remote,
      config: makeConfig(),
      executor: new FakeExecutor({ outcome: 'exited' }),
      workspace: new FakeWorkspace(),
      agents: [{ id: 'claude', agent: claudeAgent() }],
      ...extra,
    };
    await buildConductorProgram(deps).parseAsync(
      ['conductor', 'start', '--foreground', '--no-update-check'],
      { from: 'user' },
    );
  }

  function log(): string {
    return readdirSync(home, { recursive: true, encoding: 'utf8' })
      .filter((f) => f.endsWith('log.txt'))
      .map((f) => readFileSync(join(home, f), 'utf8'))
      .join('\n');
  }

  function entry(msg: string): Record<string, unknown> | undefined {
    return log()
      .split('\n')
      .filter(Boolean)
      .map((line) => JSON.parse(line) as Record<string, unknown>)
      .find((e) => e.msg === msg);
  }

  function makeConfig(): ConductorFileConfig {
    return {
      site: { base_url: 'http://web', jsonapi_prefix: '/jsonapi' },
      remote: fakeRemote(),
      executor: fakeExecutor(),
      agent: [{ agent: claudeAgent() }],
      workspace: fakeWorkspace(),
      label: 'run marker test',
      project: 'bakers',
      states: ['working'],
      prompt: DEFAULT_AGENT_PROMPT,
      max_parallel: 1,
      poll_interval_ms: 5,
      lease_seconds: 300,
      conductor_id: 'mid-fg',
      config_path: join(home, 'project.config.js'),
      restart_on_change: false,
    } as ConductorFileConfig;
  }
});

class TickRemote extends FakeBbRemote {
  registrations: ConductorRegistration[] = [];
  statusWrites: Array<[string, string]> = [];
  onTick: () => void = () => {};

  override async registerConductor(
    reg: ConductorRegistration,
  ): Promise<string> {
    this.registrations.push(reg);
    return super.registerConductor(reg);
  }

  override async heartbeat(
    reg: ConductorRegistration,
    load: number,
    lease?: number,
  ): Promise<string> {
    const status = await super.heartbeat(reg, load, lease);
    this.onTick();
    return status;
  }

  override async setConductorStatus(id: string, status: string): Promise<void> {
    this.statusWrites.push([id, status]);
  }
}
