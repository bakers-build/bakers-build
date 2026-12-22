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
  ConductorStatus,
} from '@bakers-build/conductor/contract';
import type { ProcProbe } from '@bakers-build/core';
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
 * BB-474: `bakers runner start --foreground` carries no one-per-project
 * guard at all — `cmdStartForeground` goes straight from `resolveConfig` to
 * `conductor.claimServeProcess()` / `start()`, unlike the detached path's
 * `cmdStartBody`, which refuses a second start when an existing record is
 * `online`. This is the RED case: a second `--foreground` invocation must be
 * refused, verified by an actual process probe of the recorded `last_pid`,
 * not by the entity's derived liveness alone.
 */
describe('bakers conductor start --foreground duplicate guard (BB-474)', () => {
  const HOST = 'mid-fg';
  const CONDUCTOR_CMDLINE =
    'node /usr/local/bin/bakers runner start --foreground --no-update-check';

  let home: string;
  const originalHome = process.env.BAKERS_HOME;
  const originalLog = process.env.BAKERS_CONDUCTOR_LOG;

  beforeEach(() => {
    home = mkdtempSync(join(tmpdir(), 'bakers-fg-duplicate-'));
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

  function runningRow(over: Partial<ConductorStatus> = {}): ConductorStatus {
    const now = Math.floor(Date.now() / 1000);
    return {
      id: 'mid-fg',
      project: 'bakers',
      label: 'test',
      status: 'online',
      lastSeen: now,
      load: 0,
      workspaceRoot: '/home/dev/project',
      leaseExpiresAt: now + 300,
      maxParallel: 1,
      lastPid: 4242,
      hostKey: HOST,
      ...over,
    };
  }

  function fakeProcProbe(pid: number): ProcProbe {
    return {
      supported: true,
      cmdlineOf: (p: number) => (p === pid ? CONDUCTOR_CMDLINE : undefined),
      uidOf: (p: number) => (p === pid ? (process.getuid?.() ?? 0) : undefined),
      send: () => {
        throw new Error('this test must never signal a process');
      },
    };
  }

  class RunningRemote extends FakeBbRemote {
    registrations: ConductorRegistration[] = [];

    override async listConductors(): Promise<ConductorStatus[]> {
      return [runningRow()];
    }

    override async registerConductor(
      reg: ConductorRegistration,
    ): Promise<string> {
      this.registrations.push(reg);
      return super.registerConductor(reg);
    }
  }

  function makeConfig(): ConductorFileConfig {
    return {
      site: { base_url: 'http://web', jsonapi_prefix: '/jsonapi' },
      remote: fakeRemote(),
      executor: fakeExecutor(),
      agent: [{ agent: claudeAgent() }],
      workspace: fakeWorkspace(),
      label: 'foreground duplicate test',
      project: 'bakers',
      states: ['working'],
      prompt: DEFAULT_AGENT_PROMPT,
      max_parallel: 1,
      poll_interval_ms: 5,
      lease_seconds: 300,
      conductor_id: 'mid-fg',
      host_key: HOST,
      config_path: join(home, 'project.config.js'),
    } as ConductorFileConfig;
  }

  it('refuses to start a second --foreground process when one is already live, verified by a real pid probe', async () => {
    const remote = new RunningRemote();
    // Nothing injected: the start would select these itself, but only after the guard.
    const config = makeConfig();
    const agent = claudeAgent();
    config.agents = [{ agent }];
    const selections = [
      vi.spyOn(config.executor, 'createExecutor'),
      vi.spyOn(config.workspace, 'createWorkspace'),
      vi.spyOn(agent, 'createAgent'),
    ];
    const deps: BbCliDeps = {
      remote,
      config,
      procProbe: fakeProcProbe(4242),
    };
    const program = buildConductorProgram(deps);

    const logSpy = vi.spyOn(console, 'log').mockImplementation(() => {});
    let lines: string[] = [];
    try {
      await program.parseAsync(['runner', 'start', '--foreground'], {
        from: 'user',
      });
    } finally {
      lines = logSpy.mock.calls.map((c) => String(c[0]));
      logSpy.mockRestore();
    }

    // Expected (post-fix) behaviour: a refusal naming the running pid, and no
    // second registration under the same identity.
    expect(lines.some((l) => l.includes('already running'))).toBe(true);
    expect(remote.registrations).toHaveLength(0);
    for (const select of selections) expect(select).not.toHaveBeenCalled();
  });

  it('--force removes the stopped marker the replaced process writes as it exits', async () => {
    const marker = join(home, '.bakers', 'stopped');
    let alive = true;
    let markerAtRegister: boolean | undefined;
    class ForceRemote extends RunningRemote {
      override async registerConductor(
        reg: ConductorRegistration,
      ): Promise<string> {
        markerAtRegister ??= existsSync(marker);
        return super.registerConductor(reg);
      }
      override async heartbeat(
        reg: ConductorRegistration,
        load: number,
        lease?: number,
      ): Promise<string> {
        process.emit('SIGTERM');
        return super.heartbeat(reg, load, lease);
      }
    }
    const deps: BbCliDeps = {
      remote: new ForceRemote(),
      config: makeConfig(),
      executor: new FakeExecutor({ outcome: 'exited' }),
      workspace: new FakeWorkspace(),
      agents: [{ id: 'claude', agent: claudeAgent() }],
      procProbe: {
        ...fakeProcProbe(4242),
        cmdlineOf: (p) => (alive && p === 4242 ? CONDUCTOR_CMDLINE : undefined),
        // The old conductor writes its marker on SIGTERM, then exits.
        send: () => {
          mkdirSync(join(home, '.bakers'), { recursive: true });
          writeFileSync(marker, '');
          alive = false;
        },
      },
      sleep: async () => {},
    };
    const logSpy = vi.spyOn(console, 'log').mockImplementation(() => {});
    try {
      await buildConductorProgram(deps).parseAsync(
        ['runner', 'start', '--foreground', '--force', '--no-update-check'],
        { from: 'user' },
      );
    } finally {
      logSpy.mockRestore();
    }

    expect(alive).toBe(false);
    expect(markerAtRegister).toBe(false);
  });

  it('starts when the live record is this very process, as after a self-restart', async () => {
    let served = false;
    class SelfRemote extends RunningRemote {
      override async listConductors(): Promise<ConductorStatus[]> {
        return [runningRow({ lastPid: process.pid })];
      }
      override async heartbeat(
        reg: ConductorRegistration,
        load: number,
        lease?: number,
      ): Promise<string> {
        served = true;
        process.emit('SIGTERM');
        return super.heartbeat(reg, load, lease);
      }
    }
    const deps: BbCliDeps = {
      remote: new SelfRemote(),
      config: makeConfig(),
      executor: new FakeExecutor({ outcome: 'exited' }),
      workspace: new FakeWorkspace(),
      agents: [{ id: 'claude', agent: claudeAgent() }],
      // --force must not signal this process either.
      procProbe: fakeProcProbe(process.pid),
    };
    const logSpy = vi.spyOn(console, 'log').mockImplementation(() => {});
    try {
      await buildConductorProgram(deps).parseAsync(
        ['runner', 'start', '--foreground', '--force', '--no-update-check'],
        { from: 'user' },
      );
    } finally {
      logSpy.mockRestore();
    }

    expect(served).toBe(true);
  });
});
