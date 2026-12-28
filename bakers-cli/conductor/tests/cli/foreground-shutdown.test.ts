import {
  existsSync,
  mkdirSync,
  mkdtempSync,
  rmSync,
  writeFileSync,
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
  RunnerContext,
} from '@bakers-build/conductor/contract';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
  type BbCliDeps,
  buildConductorProgram,
} from '../../src/commands/conductor.js';
import { DEFAULT_AGENT_PROMPT } from '../../src/config.js';

vi.mock('dropsh', async (orig) => {
  const actual = await orig<typeof import('dropsh')>();
  return { ...actual, authStatus: vi.fn(async () => ({ loggedIn: true })) };
});

/**
 * The exiting conductor writes its own `offline`.
 *
 * It has to be this process that writes it. ConductorRegistrar sets `online`
 * unconditionally on every heartbeat, so a status written by anyone else — a
 * cockpit, another CLI — is erased by the next tick. Only after the heartbeats
 * have stopped is the value trustworthy, and the only party that knows they
 * have stopped is the process that stopped them.
 */
describe('bakers conductor start --foreground shutdown', () => {
  let home: string;
  const originalHome = process.env.BAKERS_HOME;
  const originalLog = process.env.BAKERS_CONDUCTOR_LOG;

  beforeEach(() => {
    home = mkdtempSync(join(tmpdir(), 'bakers-fg-shutdown-'));
    process.env.BAKERS_HOME = join(home, '.bakers');
    process.env.BAKERS_CONDUCTOR_LOG = 'silent';
  });

  afterEach(() => {
    rmSync(home, { recursive: true, force: true });
    if (originalHome === undefined) delete process.env.BAKERS_HOME;
    else process.env.BAKERS_HOME = originalHome;
    if (originalLog === undefined) delete process.env.BAKERS_CONDUCTOR_LOG;
    else process.env.BAKERS_CONDUCTOR_LOG = originalLog;
  });

  it('writes offline for its own conductor once serve unwinds', async () => {
    const remote = new ShutdownRemote();

    await runForeground(remote);

    expect(remote.statusWrites).toEqual([['mid-fg', 'offline']]);
  });

  it('reports its pid while running, so a cockpit can stop it', async () => {
    const remote = new ShutdownRemote();

    await runForeground(remote);

    expect(remote.registrations[0]?.last_pid).toBe(process.pid);
    expect(remote.registrations[0]?.conductor_name).toBe('conductor');
  });

  it('SIGTERM writes the stopped marker, and start removes it', async () => {
    const marker = join(home, '.bakers', 'stopped');

    await runForeground(new ShutdownRemote());
    expect(existsSync(marker)).toBe(true);

    // The next start removes it before it serves; its own SIGTERM writes it anew.
    const remote = new ShutdownRemote();
    remote.onRegister = () => {
      seenAtRegister = existsSync(marker);
    };
    let seenAtRegister: boolean | undefined;
    await runForeground(remote);
    expect(seenAtRegister).toBe(false);
  });

  it('a variant writes and clears only its own marker', async () => {
    const bakers = join(home, '.bakers');
    mkdirSync(bakers, { recursive: true });
    // The default conductor of this checkout was stopped on purpose.
    writeFileSync(join(bakers, 'stopped'), '');
    const config = {
      ...makeConfig(),
      config_path: join(home, 'project.review.config.js'),
    };

    await runForeground(new ShutdownRemote(), { config });

    expect(existsSync(join(bakers, 'stopped'))).toBe(true);
    expect(existsSync(join(bakers, 'stopped.review'))).toBe(true);
  });

  it('a supervised restart exits 75 and writes no marker', async () => {
    const remote = new ShutdownRemote();
    remote.restartOnTick = true;
    const execve = vi.fn();
    // The daemon is running: this test process holds its pid.
    mkdirSync(join(home, '.bakers'), { recursive: true });
    writeFileSync(
      join(home, '.bakers', 'daemon.json'),
      JSON.stringify({ installed: true, pid: process.pid }),
    );
    process.env.BAKERS_SUPERVISED = '1';
    try {
      await runForeground(remote, {
        readCliVersion: () => '999.0.0',
        execve,
      });
      expect(process.exitCode).toBe(75);
    } finally {
      delete process.env.BAKERS_SUPERVISED;
      process.exitCode = undefined;
    }

    expect(execve).not.toHaveBeenCalled();
    expect(existsSync(join(home, '.bakers', 'stopped'))).toBe(false);
    expect(remote.statusWrites).toEqual([]);
  });

  it('writes the stopped marker before the offline call, so a hung call cannot lose it', async () => {
    const remote = new ShutdownRemote();
    let markerAtOffline: boolean | undefined;
    remote.onStatusWrite = () => {
      markerAtOffline = existsSync(join(home, '.bakers', 'stopped'));
    };

    await runForeground(remote);

    expect(markerAtOffline).toBe(true);
  });

  it('still exits when the control plane rejects the offline write', async () => {
    const remote = new ShutdownRemote();
    remote.failStatusWrite = true;

    await expect(runForeground(remote)).resolves.toBeUndefined();
  });

  /**
   * Drives one serve cycle and then asks the process to stop, exactly as a
   * `bakers runner stop` would: the SIGTERM handler cmdStartForeground
   * installs aborts the loop.
   */
  it('starts runner_started listeners after registering and stops them before writing offline', async () => {
    const remote = new ShutdownRemote();
    const events: string[] = [];
    remote.onStatusWrite = () => events.push('offline');
    let preview: unknown;
    const config = {
      ...makeConfig(),
      hookListeners: [
        {
          runner_started: async (ctx: {
            conductorId: string;
            home: string;
            preview?: { session(issue: boolean): Promise<unknown> };
          }) => {
            events.push(`started:${ctx.conductorId}:${ctx.home}`);
            preview = await ctx.preview?.session(false);
            return {
              stop: async () => {
                events.push('stopped');
              },
            };
          },
        },
      ],
    } as ConductorFileConfig;

    await runForeground(remote, { config });

    expect(events).toEqual([
      `started:mid-fg:${join(home, '.bakers')}`,
      'stopped',
      'offline',
    ]);
    expect(preview).toEqual({ zone: 'preview.test', conductor: 'mid-fg' });
  });

  it('a runner_started listener publishes address and network state with a heartbeat', async () => {
    const remote = new ShutdownRemote();
    const config = {
      ...makeConfig(),
      hookListeners: [
        {
          runner_started: async (ctx: RunnerContext) => {
            ctx.publishConnectionUrl?.('ssh://bakers@bb-box-1');
            ctx.publishVpnJoined?.(true);
            return undefined;
          },
        },
      ],
    } as ConductorFileConfig;

    await runForeground(remote, { config });

    expect(remote.registrations[0]).not.toHaveProperty('connection_url');
    expect(remote.heartbeats[0]).toMatchObject({
      connection_url: 'ssh://bakers@bb-box-1',
      vpn_joined: true,
    });
  });

  it('a failing runner_started listener is logged and the runner still serves', async () => {
    const remote = new ShutdownRemote();
    const config = {
      ...makeConfig(),
      hookListeners: [
        {
          runner_started: async () => {
            throw new Error('frpc download failed');
          },
        },
      ],
    } as ConductorFileConfig;

    await runForeground(remote, { config });

    expect(remote.statusWrites).toEqual([['mid-fg', 'offline']]);
  });

  it('a runner_started listener that never settles does not hold the runner up', async () => {
    const remote = new ShutdownRemote();
    const config = {
      ...makeConfig(),
      hookListeners: [{ runner_started: () => new Promise<never>(() => {}) }],
    } as ConductorFileConfig;

    await runForeground(remote, { config });

    expect(remote.statusWrites).toEqual([['mid-fg', 'offline']]);
  });

  it('a runner_started listener that settles after shutdown is stopped at once', async () => {
    const remote = new ShutdownRemote();
    const events: string[] = [];
    let settle: (value: { stop(): Promise<void> }) => void = () => {};
    const config = {
      ...makeConfig(),
      hookListeners: [
        {
          runner_started: () =>
            new Promise<{ stop(): Promise<void> }>((resolve) => {
              settle = resolve;
            }),
        },
      ],
    } as ConductorFileConfig;

    await runForeground(remote, { config });
    settle({ stop: async () => void events.push('stopped') });
    await new Promise((resolve) => setImmediate(resolve));

    expect(events).toEqual(['stopped']);
  });

  async function runForeground(
    remote: ShutdownRemote,
    extra: Partial<BbCliDeps> = {},
  ): Promise<void> {
    const deps: BbCliDeps = {
      remote,
      config: makeConfig(),
      executor: new FakeExecutor({ outcome: 'exited' }),
      workspace: new FakeWorkspace(),
      agents: [{ id: 'claude', agent: claudeAgent() }],
      // An upgrade found on the version poll is the restart these tests drive.
      migrateConfig: async () => undefined,
      checkConfig: async () => undefined,
      ...extra,
    };
    const program = buildConductorProgram(deps);
    await program.parseAsync(['runner', 'start', '--foreground'], {
      from: 'user',
    });
  }

  function makeConfig(): ConductorFileConfig {
    return {
      site: { base_url: 'http://web', jsonapi_prefix: '/jsonapi' },
      remote: fakeRemote(),
      executor: fakeExecutor(),
      agent: [{ agent: claudeAgent() }],
      workspace: fakeWorkspace(),
      label: 'foreground test',
      project: 'bakers',
      states: ['working'],
      prompt: DEFAULT_AGENT_PROMPT,
      max_parallel: 1,
      poll_interval_ms: 5,
      lease_seconds: 300,
      conductor_id: 'mid-fg',
      config_path: join(home, 'project.config.js'),
    } as ConductorFileConfig;
  }
});

/**
 * A remote that lets the serve loop run exactly one tick, then signals the
 * process to stop — the same SIGTERM a `bakers runner stop` sends.
 */
class ShutdownRemote extends FakeBbRemote {
  registrations: ConductorRegistration[] = [];
  heartbeats: ConductorRegistration[] = [];
  statusWrites: Array<[string, string]> = [];
  failStatusWrite = false;
  /** Keep serving instead of stopping, so a restart can end the loop. */
  restartOnTick = false;
  onRegister?: () => void;
  onStatusWrite?: () => void;

  override async registerConductor(
    reg: ConductorRegistration,
  ): Promise<string> {
    this.registrations.push(reg);
    this.onRegister?.();
    return super.registerConductor(reg);
  }

  override async heartbeat(
    reg: ConductorRegistration,
    load: number,
    lease?: number,
  ): Promise<string> {
    this.heartbeats.push(reg);
    const status = await super.heartbeat(reg, load, lease);
    // One tick is enough to prove the loop ran; ask it to wind down.
    if (!this.restartOnTick) process.emit('SIGTERM');
    return status;
  }

  async previewSession(conductorId: string, _issue: boolean) {
    return { zone: 'preview.test', conductor: conductorId } as never;
  }

  async previewHost(_id: string, ticket: string, key: string) {
    return `${ticket}-${key}.preview.test`;
  }

  override async setConductorStatus(id: string, status: string): Promise<void> {
    this.onStatusWrite?.();
    if (this.failStatusWrite) {
      throw new Error('control plane unreachable');
    }
    this.statusWrites.push([id, status]);
  }
}
