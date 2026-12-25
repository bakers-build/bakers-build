import {
  chmodSync,
  mkdirSync,
  mkdtempSync,
  readdirSync,
  readFileSync,
  rmSync,
  statSync,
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
import { resolveCliVersion } from '@bakers-build/core';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
  type BbCliDeps,
  buildConductorProgram,
} from '../../src/commands/conductor.js';
import { DEFAULT_AGENT_PROMPT } from '../../src/config.js';
import { watchForRestart } from '../../src/core/self-restart.js';

vi.mock('dropsh', async (orig) => {
  const actual = await orig<typeof import('dropsh')>();
  return { ...actual, authStatus: vi.fn(async () => ({ loggedIn: true })) };
});

const CHANGED = '/project/.bakers/conductor.config.local.js';

/**
 * `runner start --foreground` restarts itself when a loaded file changes: a
 * passing config check drains the loop like SIGTERM, keeps the conductor
 * online and replaces the process in place; a failing one keeps it running.
 */
describe('bakers conductor start --foreground self-restart', () => {
  let home: string;
  const originalHome = process.env.BAKERS_HOME;
  const originalLog = process.env.BAKERS_CONDUCTOR_LOG;

  beforeEach(() => {
    home = mkdtempSync(join(tmpdir(), 'bakers-fg-restart-'));
    process.env.BAKERS_HOME = join(home, '.bakers');
    process.env.BAKERS_CONDUCTOR_LOG = 'file';
    mkdirSync(process.env.BAKERS_HOME);
    secrets = join(process.env.BAKERS_HOME, '.bakers.env');
  });

  let secrets: string;
  const OLD = 'old-secret-value';
  const NEW = 'new-secret-value';
  function writeSecrets(text: string, mode = 0o600): void {
    writeFileSync(secrets, text);
    chmodSync(secrets, mode);
  }

  afterEach(() => {
    rmSync(home, { recursive: true, force: true });
    delete process.env.BAKERS_RESTART_SINCE;
    if (originalHome === undefined) delete process.env.BAKERS_HOME;
    else process.env.BAKERS_HOME = originalHome;
    if (originalLog === undefined) delete process.env.BAKERS_CONDUCTOR_LOG;
    else process.env.BAKERS_CONDUCTOR_LOG = originalLog;
  });

  it('on a passing check, drains, writes no offline and re-execs itself', async () => {
    const remote = new TickRemote();
    const h = harness(remote, async () => undefined);
    remote.onTick = (n) => {
      if (n === 1) void h.change();
    };

    await h.run();

    expect(h.checks).toBe(1);
    expect(h.closed).toBe(true);
    expect(remote.statusWrites).toEqual([]);
    expect(h.execve).toHaveBeenCalledTimes(1);
    const [file, args] = h.execve.mock.calls[0] as [string, string[]];
    expect(file).toBe(process.execPath);
    expect(args).toEqual([
      process.execPath,
      ...process.execArgv,
      ...process.argv.slice(1),
    ]);
    expect(log()).toContain(`${CHANGED} changed; checking config`);
    expect(log()).toContain('config check passed; restarting runner');
  });

  /** The daemon state file names a live pid: this test process. */
  const daemonRunning = () =>
    writeFileSync(
      join(process.env.BAKERS_HOME as string, 'daemon.json'),
      JSON.stringify({ installed: true, pid: process.pid }),
    );

  it('supervised restart exits 75 without execve and logs the reason', async () => {
    daemonRunning();
    const remote = new TickRemote();
    const h = harness(remote, async () => undefined);
    remote.onTick = (n) => {
      if (n === 1) void h.change();
    };
    process.env.BAKERS_SUPERVISED = '1';
    try {
      await h.run();
      expect(process.exitCode).toBe(75);
    } finally {
      delete process.env.BAKERS_SUPERVISED;
      process.exitCode = undefined;
    }

    expect(h.execve).not.toHaveBeenCalled();
    expect(remote.statusWrites).toEqual([]);
    expect(log()).toContain(
      'restart requested; exiting for supervisor (restart)',
    );
  });

  it('supervised without process.execve still watches and exits 75 while the daemon runs', async () => {
    daemonRunning();
    const remote = new TickRemote();
    const h = harness(remote, async () => undefined, {}, false);
    remote.onTick = (n) => {
      if (n === 1) void h.change();
    };
    const saved = Object.getOwnPropertyDescriptor(process, 'execve');
    Object.defineProperty(process, 'execve', {
      value: undefined,
      configurable: true,
    });
    process.env.BAKERS_SUPERVISED = '1';
    try {
      await h.run();
      expect(process.exitCode).toBe(75);
    } finally {
      delete process.env.BAKERS_SUPERVISED;
      process.exitCode = undefined;
      if (saved) Object.defineProperty(process, 'execve', saved);
      else delete (process as { execve?: unknown }).execve;
    }

    expect(h.watched).toBe(true);
    expect(remote.statusWrites).toEqual([]);
  });

  it('supervised but the daemon is gone: restarts itself with execve', async () => {
    // Installed, but its pid is dead: nobody would restart an exit 75.
    writeFileSync(
      join(process.env.BAKERS_HOME as string, 'daemon.json'),
      JSON.stringify({ installed: true, pid: null }),
    );
    const remote = new TickRemote();
    const h = harness(remote, async () => undefined);
    remote.onTick = (n) => {
      if (n === 1) void h.change();
    };
    process.env.BAKERS_SUPERVISED = '1';
    try {
      await h.run();
      expect(process.exitCode).not.toBe(75);
    } finally {
      delete process.env.BAKERS_SUPERVISED;
      process.exitCode = undefined;
    }

    expect(h.execve).toHaveBeenCalledTimes(1);
  });

  it('on a failing check, logs the error and keeps serving; the next change re-checks', async () => {
    const remote = new TickRemote();
    const results = ['SyntaxError: Unexpected token }', undefined];
    const h = harness(remote, async () => results.shift());
    remote.onTick = (n) => {
      if (n === 1) void h.change();
      if (n === 3) void h.change(); // still serving after the failed check
    };

    await h.run();

    expect(h.checks).toBe(2);
    expect(remote.ticks).toBeGreaterThanOrEqual(3);
    expect(log()).toContain('config check failed; keeping the running runner');
    expect(log()).toContain('SyntaxError: Unexpected token }');
    expect(h.execve).toHaveBeenCalledTimes(1);
  });

  it('a stop requested during a passing check stops: offline, no re-exec', async () => {
    const remote = new TickRemote();
    let pass: (v: undefined) => void = () => {};
    const h = harness(
      remote,
      () => new Promise<undefined>((resolve) => (pass = resolve)),
    );
    remote.onTick = (n) => {
      if (n === 1) void h.change();
      if (n === 2) {
        process.emit('SIGTERM');
        pass(undefined);
      }
    };

    await h.run();

    expect(h.checks).toBe(1);
    expect(h.execve).not.toHaveBeenCalled();
    expect(remote.statusWrites).toEqual([['mid-fg', 'offline']]);
  });

  it('a passing change re-execs on the next poll with active runs, claiming until then', async () => {
    const remote = new TickRemote();
    remote.activeRunCount = async () => 3;
    remote.machineCapacity = async () => ({ maxParallel: 5, ticketsTaken: 3 });
    let claims = 0;
    const claimNext = remote.claimNext.bind(remote);
    remote.claimNext = async (c) => {
      claims += 1;
      return claimNext(c);
    };
    const h = harness(remote, async () => undefined);
    let execAt: number | undefined;
    h.execve.mockImplementation(() => {
      execAt = remote.ticks;
    });
    let claimsAtChange = 0;
    remote.onTick = (n) => {
      if (n === 3) {
        claimsAtChange = claims;
        void h.change();
      }
      if (n === 60 && execAt === undefined) process.emit('SIGTERM');
    };

    await h.run();

    expect(claimsAtChange).toBeGreaterThan(0);
    expect(h.execve).toHaveBeenCalledTimes(1);
    expect(execAt).toBeLessThan(10);
    expect(remote.statusWrites).toEqual([]);
    expect(log()).not.toContain('restart pending');
  });

  it('a stop requested after a passing check, during the drain, stops: offline, no re-exec', async () => {
    const remote = new TickRemote();
    const h = harness(remote, async () => undefined);
    remote.onTick = (n) => {
      if (n === 1) void h.change().then(() => process.emit('SIGTERM'));
    };

    await h.run();

    expect(h.checks).toBe(1);
    expect(h.execve).not.toHaveBeenCalled();
    expect(remote.statusWrites).toEqual([['mid-fg', 'offline']]);
  });

  it('creates no watcher when restart_on_change is false', async () => {
    const remote = new TickRemote();
    remote.onTick = () => process.emit('SIGTERM');
    const h = harness(remote, async () => undefined, {
      restart_on_change: false,
    });

    await h.run();

    expect(h.watched).toBe(false);
    expect(remote.statusWrites).toEqual([['mid-fg', 'offline']]);
  });

  it('creates no watcher and warns once without process.execve', async () => {
    const remote = new TickRemote();
    remote.onTick = () => process.emit('SIGTERM');
    const h = harness(remote, async () => undefined, {}, false);
    const saved = Object.getOwnPropertyDescriptor(process, 'execve');
    Object.defineProperty(process, 'execve', {
      value: undefined,
      configurable: true,
    });
    try {
      await h.run();
    } finally {
      if (saved) Object.defineProperty(process, 'execve', saved);
      else delete (process as { execve?: unknown }).execve;
    }

    expect(h.watched).toBe(false);
    expect(
      log().match(/restart_on_change needs process\.execve/g),
    ).toHaveLength(1);
  });

  it('restarts on a machine-config write made while it was starting up, before it watched', async () => {
    const machine = join(home, '.bakers', 'machine.config.js');
    writeFileSync(machine, 'export default { plugins: false };');
    const remote = new TickRemote();
    // The write lands in the start-up window: after the config was read.
    remote.onList = () =>
      writeFileSync(machine, 'export default { plugins: true };');
    remote.onTick = (n) => {
      if (n === 200) process.emit('SIGTERM'); // never restarted: end the test
    };
    const h = harness(
      remote,
      async () => undefined,
      { watch_paths: { files: [machine], dirs: [] } },
      true,
      {
        watchForRestart: (paths, onChange, _debounce, since) =>
          watchForRestart(paths, onChange, 20, since),
      },
    );

    await h.run();

    expect(log()).toContain('config check passed; restarting runner');
    expect(h.execve).toHaveBeenCalledTimes(1);
  });

  it('the restarted process picks up a machine-config write made while the old one restarted', async () => {
    const machine = join(home, '.bakers', 'machine.config.js');
    writeFileSync(machine, 'export default { plugins: false };');
    // Old process: the write lands after its change batch, before its re-exec.
    const old = new TickRemote();
    const first = harness(old, async () => {
      writeFileSync(machine, 'export default { plugins: true };');
      return undefined;
    });
    old.onTick = (n) => {
      if (n === 1) void first.change();
    };
    await first.run();
    expect(first.execve).toHaveBeenCalledTimes(1);

    // New process: same env (execve passes process.env), started later.
    await new Promise((r) => setTimeout(r, 200)); // a drain, beyond the mtime slack
    const next = new TickRemote();
    next.onTick = (n) => {
      if (n === 200) process.emit('SIGTERM'); // never restarted: end the test
    };
    const second = harness(
      next,
      async () => undefined,
      { watch_paths: { files: [machine], dirs: [] } },
      true,
      {
        watchForRestart: (paths, onChange, _debounce, since) =>
          watchForRestart(paths, onChange, 20, since),
      },
    );
    await second.run();

    expect(second.execve).toHaveBeenCalledTimes(1);
  });

  describe('when a watched change needs an addon installation', () => {
    afterEach(() => vi.unstubAllEnvs());

    /** Runs one change per listed tick, with `install` as the installer. */
    function installing(
      install: (signal?: AbortSignal) => Promise<string | undefined>,
      ticks: Record<number, () => void>,
      over: Partial<ConductorFileConfig> = {},
    ) {
      const remote = new TickRemote();
      const steps: string[] = [];
      let started = false;
      const h = harness(
        remote,
        async () => {
          steps.push('check');
          return undefined;
        },
        over,
        true,
        {
          installAddons: async (_config, opts) => {
            // The start itself installs first.
            if (!started) {
              started = true;
              return undefined;
            }
            steps.push('install');
            return install(opts?.signal);
          },
        },
      );
      h.execve.mockImplementation(() => steps.push('restart'));
      remote.onTick = (n) => ticks[n]?.();
      return { h, steps, remote };
    }

    it('installs, checks, then restarts', async () => {
      const t = installing(async () => undefined, {
        1: () => void t.h.change(),
      });
      await t.h.run();
      expect(t.steps).toEqual(['install', 'check', 'restart']);
    });

    it('keeps the runner on a failed install and retries with the next change', async () => {
      const results = ['npm error code E404', undefined];
      const t = installing(async () => results.shift(), {
        1: () => void t.h.change(),
        3: () => {
          expect(t.steps).toEqual(['install']);
          writeSecrets(`TOKEN=${NEW}\n`);
          void t.h.change([secrets]);
        },
      });
      await t.h.run();
      expect(t.steps).toEqual(['install', 'install', 'check', 'restart']);
      expect(log()).toContain('npm error code E404');
      expect(log()).toContain(`${CHANGED}, ${secrets} changed`);
    });

    it('a stop during the install aborts it and stays a stop', async () => {
      const t = installing(
        (signal) =>
          new Promise((resolve) =>
            signal?.addEventListener('abort', () => resolve('stopped')),
          ),
        { 1: () => void t.h.change(), 3: () => process.emit('SIGTERM') },
      );
      await t.h.run();
      expect(t.steps).toEqual(['install']);
      expect(t.remote.statusWrites).toEqual([['mid-fg', 'offline']]);
      expect(log()).not.toContain('stopped; keeping');
    });

    it('a detached start leaves the first installation to its parent only', async () => {
      vi.stubEnv('BAKERS_ADDONS_INSTALLED', String(Date.now()));
      const remote = new TickRemote();
      const installAddons = vi.fn(async () => undefined);
      const h = harness(remote, async () => undefined, {}, true, {
        installAddons,
      });
      remote.onTick = (n) => {
        if (n !== 1) return;
        expect(installAddons).not.toHaveBeenCalled();
        void h.change();
      };
      await h.run();
      expect(installAddons).toHaveBeenCalledTimes(1);
      expect(h.execve.mock.calls[0]?.[2]).not.toHaveProperty(
        'BAKERS_ADDONS_INSTALLED',
      );
    });

    it('a detached start from a run still skips it after dropping the run marker', async () => {
      const since = String(Date.now());
      vi.stubEnv('BAKERS_ADDONS_INSTALLED', since);
      vi.stubEnv('BAKERS_RUN_UUID', 'run-1');
      const installAddons = vi.fn(async () => undefined);
      const h = harness(new TickRemote(), async () => undefined, {}, true, {
        installAddons,
      });
      await h.run();
      expect(installAddons).not.toHaveBeenCalled();
      expect(h.execve.mock.calls[0]?.[2]).toMatchObject({
        BAKERS_ADDONS_INSTALLED: since,
      });
    });

    it('installs nothing while running with restart_on_change off', async () => {
      const t = installing(
        async () => undefined,
        { 1: () => void t.h.change(), 3: () => process.emit('SIGTERM') },
        { restart_on_change: false },
      );
      await t.h.run();
      expect(t.steps).toEqual([]);
    });
  });

  describe('when a layered env file changes', () => {
    const layered = () =>
      join(process.env.BAKERS_HOME as string, 'envs/project/.bakers-x.env');
    function writeLayered(text: string, mode = 0o600): void {
      writeFileSync(layered(), text);
      chmodSync(layered(), mode);
    }

    it('creates the level folders private and watches them', async () => {
      const remote = new TickRemote();
      let watched: { files: string[]; dirs: string[] } | undefined;
      const h = harness(remote, async () => undefined, {}, true, {
        watchForRestart: (paths) => {
          watched = paths;
          return { close: () => {} };
        },
      });
      remote.onTick = (n) => {
        if (n === 1) process.emit('SIGTERM');
      };

      await h.run();

      const envs = join(process.env.BAKERS_HOME as string, 'envs');
      expect(watched?.dirs).toContain(envs);
      for (const level of ['project', 'runtime', 'agent'])
        expect(statSync(join(envs, level)).mode & 0o777).toBe(0o700);
    });

    it('restarts without a config check on a new or changed file, logging no value', async () => {
      const remote = new TickRemote();
      const h = harness(remote, async () => undefined);
      remote.onTick = (n) => {
        if (n === 1) {
          writeLayered(`TOKEN=${NEW}\n`);
          void h.change([layered()]);
        }
      };

      await h.run();

      expect(h.execve).toHaveBeenCalledTimes(1);
      expect(h.checks).toBe(0);
      expect(log()).toContain(layered());
      expect(log()).not.toContain(NEW);
    });

    it('ignores other files in the env folders, such as editor swap files', async () => {
      const remote = new TickRemote();
      const h = harness(remote, async () => undefined);
      remote.onTick = (n) => {
        if (n === 1) void h.change([`${layered()}.swp`]);
        if (n === 3) process.emit('SIGTERM');
      };

      await h.run();

      expect(h.execve).not.toHaveBeenCalled();
      expect(h.checks).toBe(0);
    });

    it('keeps serving on a layered file that fails to load, naming file and line, no value', async () => {
      const remote = new TickRemote();
      const h = harness(remote, async () => undefined);
      remote.onTick = (n) => {
        if (n === 1) {
          writeLayered(`TOKEN ${NEW}\n`);
          void h.change([layered()]);
        }
        if (n === 3) process.emit('SIGTERM');
      };

      await h.run();

      expect(h.execve).not.toHaveBeenCalled();
      expect(log()).toContain(
        `${layered()}: line 1: expected KEY=value; keeping the running runner on its last good secrets`,
      );
      expect(log()).not.toContain(NEW);
    });

    it('logs the names each file sets at start, never a value', async () => {
      mkdirSync(join(process.env.BAKERS_HOME as string, 'envs/project'), {
        recursive: true,
      });
      writeLayered(`TOKEN=${OLD}\nOTHER=${OLD}\n`);
      const remote = new TickRemote();
      const h = harness(remote, async () => undefined);
      remote.onTick = (n) => {
        if (n === 1) process.emit('SIGTERM');
      };

      await h.run();

      expect(log()).toContain(`${layered()}: TOKEN, OTHER set`);
      expect(log()).not.toContain(OLD);
    });

    it('logs each addon *_env name with its source at start, never a value', async () => {
      writeSecrets(`BB_FORGE_TOKEN=${OLD}\n`);
      const remote = new TickRemote();
      const h = harness(remote, async () => undefined, {
        addon_env: { forge: ['BB_FORGE_TOKEN', 'BB_GONE'] },
      });
      remote.onTick = (n) => {
        if (n === 1) process.emit('SIGTERM');
      };

      await h.run();

      expect(log()).toContain(`forge: BB_FORGE_TOKEN from ${secrets}`);
      expect(log()).toContain('forge: BB_GONE from unset');
      expect(log()).not.toContain(OLD);
    });
  });

  describe('when the secrets file changes', () => {
    it('on any write that loads, drains without offline and re-execs without a config check, logging no value', async () => {
      writeSecrets(`TOKEN=${OLD}\nGONE=${OLD}\n`);
      const remote = new TickRemote();
      const h = harness(remote, async () => undefined);
      remote.onTick = (n) => {
        if (n === 1) {
          writeSecrets(`TOKEN=${NEW}\nADDED=${NEW}\n`);
          void h.change([secrets]);
        }
      };

      await h.run();

      expect(h.execve).toHaveBeenCalledTimes(1);
      expect(h.checks).toBe(0);
      expect(remote.statusWrites).toEqual([]);
      expect(log()).toContain('secrets file changed; restarting runner');
      expect(log()).not.toContain(OLD);
      expect(log()).not.toContain(NEW);
    });

    it('keeps serving on a file that fails to load, logs the file and fix without values, and restarts on the next valid write', async () => {
      writeSecrets(`TOKEN=${OLD}\n`);
      const remote = new TickRemote();
      const h = harness(remote, async () => undefined);
      remote.onTick = (n) => {
        if (n === 1) {
          writeSecrets(`TOKEN ${NEW}\n`);
          void h.change([secrets]);
        }
        if (n === 3) {
          writeSecrets(`TOKEN=${NEW}\n`, 0o644);
          void h.change([secrets]);
        }
        if (n === 5) {
          writeSecrets(`TOKEN=${NEW}\n`);
          void h.change([secrets]);
        }
      };

      await h.run();

      expect(remote.ticks).toBeGreaterThanOrEqual(5);
      expect(h.execve).toHaveBeenCalledTimes(1);
      const kept = 'keeping the running runner on its last good secrets';
      expect(log()).toContain(
        `${secrets}: line 1: expected KEY=value; ${kept}`,
      );
      expect(log()).toContain(`chmod 600 ${secrets}; ${kept}`);
      expect(log()).not.toContain(OLD);
      expect(log()).not.toContain(NEW);
    });

    it('does not restart for a config change while the secrets file fails to load', async () => {
      writeSecrets(`TOKEN=${OLD}\n`);
      const remote = new TickRemote();
      const h = harness(remote, async () => undefined);
      remote.onTick = (n) => {
        if (n === 1) {
          writeSecrets(`TOKEN ${NEW}\n`);
          void h.change([CHANGED, secrets]);
        }
        if (n === 3) process.emit('SIGTERM');
      };

      await h.run();

      expect(h.execve).not.toHaveBeenCalled();
      expect(log()).toContain(
        'keeping the running runner on its last good secrets',
      );
    });

    it('re-checks a held-back config change once the secrets file loads again', async () => {
      writeSecrets(`TOKEN=${OLD}\n`);
      const remote = new TickRemote();
      const h = harness(remote, async () => undefined);
      remote.onTick = (n) => {
        if (n === 1) {
          writeSecrets(`TOKEN ${OLD}\n`);
          void h.change([CHANGED, secrets]);
        }
        if (n === 3) {
          writeSecrets(`TOKEN=${OLD}\n`);
          void h.change([secrets]);
        }
        if (n === 6) process.emit('SIGTERM');
      };

      await h.run();

      expect(h.checks).toBe(1);
      expect(h.execve).toHaveBeenCalledTimes(1);
      expect(log()).toContain(
        `${CHANGED}, ${secrets} changed; checking config`,
      );
    });

    it('does not restart for a new CLI version while the secrets file fails to load', async () => {
      writeSecrets(`TOKEN=${OLD}\n`);
      const remote = new TickRemote();
      const versions = ['99.0.0', '99.0.0'];
      const h = harness(remote, async () => undefined, {}, true, {
        readCliVersion: () => {
          const next = versions.shift();
          if (next === undefined) process.emit('SIGTERM');
          else writeSecrets(`TOKEN ${NEW}\n`);
          return next ?? resolveCliVersion();
        },
        migrateConfig: async () => undefined,
      });

      await h.run();

      expect(h.execve).not.toHaveBeenCalled();
      expect(log()).toContain(
        'keeping the running runner on its last good secrets',
      );
    });

    it('during a pending CLI upgrade, a valid write restarts only after migrate and check', async () => {
      writeSecrets(`TOKEN=${OLD}\n`);
      const remote = new TickRemote();
      const calls: string[] = [];
      let reads = 0;
      const h = harness(
        remote,
        async () => {
          calls.push('check');
          return undefined;
        },
        {},
        true,
        {
          readCliVersion: () => {
            reads += 1;
            // Read 2 refuses the upgrade on the broken file; read 3 fixes it.
            if (reads === 1) writeSecrets(`TOKEN ${NEW}\n`);
            if (reads === 3) {
              writeSecrets(`TOKEN=${NEW}\n`);
              void h.change([secrets]);
            }
            if (reads === 10) process.emit('SIGTERM');
            return '99.0.0';
          },
          migrateConfig: async () => {
            calls.push('migrate');
            return undefined;
          },
        },
      );
      h.execve.mockImplementation(() => calls.push('execve'));

      await h.run();

      expect(calls).toEqual(['migrate', 'check', 'execve']);
    });

    it('names the secrets file beside a config change in the same window', async () => {
      writeSecrets(`TOKEN=${OLD}\n`);
      const remote = new TickRemote();
      const h = harness(remote, async () => undefined);
      remote.onTick = (n) => {
        if (n === 1) void h.change([CHANGED, secrets]);
      };

      await h.run();

      expect(h.execve).toHaveBeenCalledTimes(1);
      expect(log()).toContain(
        `${CHANGED}, ${secrets} changed; checking config`,
      );
    });
  });

  describe('after the installed CLI version changes', () => {
    const START = resolveCliVersion();

    /** Reads `versions` in turn; when they run out, stops the conductor. */
    function reads(...versions: string[]) {
      return vi.fn(() => {
        const next = versions.shift();
        if (next === undefined) {
          process.emit('SIGTERM');
          return START;
        }
        return next;
      });
    }

    it('on two equal new reads, migrates, checks, then re-execs itself', async () => {
      const remote = new TickRemote();
      const calls: string[] = [];
      const h = harness(
        remote,
        async () => {
          calls.push('check');
          return undefined;
        },
        { watch_paths: undefined },
        true,
        {
          readCliVersion: reads('99.0.0', '99.0.0'),
          migrateConfig: async () => {
            calls.push('migrate');
            return undefined;
          },
        },
      );
      h.execve.mockImplementation(() => calls.push('execve'));

      await h.run();

      expect(calls).toEqual(['migrate', 'check', 'execve']);
      expect(remote.statusWrites).toEqual([]);
      expect(log()).toContain(`CLI version changed ${START} → 99.0.0`);
      expect(log()).toContain('config check passed; restarting runner');
    });

    it('re-execs after migrate and check while runs are active', async () => {
      const remote = new TickRemote();
      remote.activeRunCount = async () => 3;
      const calls: string[] = [];
      const h = harness(
        remote,
        async () => {
          calls.push('check');
          return undefined;
        },
        { watch_paths: undefined },
        true,
        {
          readCliVersion: reads('99.0.0', '99.0.0', '99.0.0', '99.0.0'),
          migrateConfig: async () => {
            calls.push('migrate');
            return undefined;
          },
        },
      );
      h.execve.mockImplementation(() => calls.push('execve'));

      await h.run();

      expect(calls).toEqual(['migrate', 'check', 'execve']);
      expect(log()).not.toContain('restart pending');
    });

    function watch(
      versions: string[],
      results: { migrate?: string[]; check?: string[] } = {},
      over: Partial<ConductorFileConfig> = {},
    ) {
      const remote = new TickRemote();
      const counts = { migrate: 0, check: 0 };
      const h = harness(
        remote,
        async () => {
          counts.check += 1;
          return results.check?.shift();
        },
        { watch_paths: undefined, ...over },
        true,
        {
          readCliVersion: reads(...versions),
          migrateConfig: async () => {
            counts.migrate += 1;
            return results.migrate?.shift();
          },
        },
      );
      return { remote, counts, h };
    }

    it('ignores a half-written install: one new read, then the old one again', async () => {
      const { remote, counts, h } = watch(['99.0.0', START, START]);
      await h.run();
      expect(counts.migrate).toBe(0);
      expect(h.execve).not.toHaveBeenCalled();
      expect(remote.statusWrites).toEqual([['mid-fg', 'offline']]);
    });

    it('leaves the conductor alone when the version is unchanged or unreadable', async () => {
      const { counts, h } = watch([START, START, '0.0.0', '0.0.0']);
      await h.run();
      expect(counts.migrate).toBe(0);
      expect(h.execve).not.toHaveBeenCalled();
    });

    it('on a failed migration, logs the step and recovery and retries only on a newer version', async () => {
      const { counts, h } = watch(
        ['99.0.0', '99.0.0', '99.0.0', '99.0.0', '99.0.1', '99.0.1'],
        { migrate: ['schema 7 unknown', 'schema 8 unknown'] },
      );
      await h.run();
      expect(counts.migrate).toBe(2);
      expect(counts.check).toBe(0);
      expect(h.execve).not.toHaveBeenCalled();
      expect(log()).toContain(
        `config upgrade failed; keeping the running runner on ${START}: schema 7 unknown`,
      );
      expect(log()).toContain(
        'Recover with `bakers config upgrade --scope all --yes`, then `bakers runner start --force`',
      );
    });

    it('on a failed check after the migration, logs the check step and keeps serving', async () => {
      const { counts, h } = watch(['99.0.0', '99.0.0', '99.0.0'], {
        check: ['SyntaxError: Unexpected token }'],
      });
      await h.run();
      expect(counts).toEqual({ migrate: 1, check: 1 });
      expect(h.execve).not.toHaveBeenCalled();
      expect(log()).toContain(
        `config check failed; keeping the running runner on ${START}: SyntaxError`,
      );
    });

    it('only warns when restart_on_change is false', async () => {
      const { counts, h } = watch(
        ['99.0.0', '99.0.0', '99.0.0'],
        {},
        {
          restart_on_change: false,
        },
      );
      await h.run();
      expect(counts.migrate).toBe(0);
      expect(h.execve).not.toHaveBeenCalled();
      expect(log().match(/restart_on_change is off/g)).toHaveLength(1);
    });
  });

  function log(): string {
    const files = readdirSync(home, { recursive: true, encoding: 'utf8' })
      .filter((f) => f.endsWith('log.txt'))
      .map((f) => readFileSync(join(home, f), 'utf8'));
    return files.join('\n');
  }

  function harness(
    remote: TickRemote,
    checkConfig: () => Promise<string | undefined>,
    over: Partial<ConductorFileConfig> = {},
    injectExecve = true,
    extra: Partial<BbCliDeps> = {},
  ) {
    let trigger: ((paths: string[]) => Promise<void>) | undefined;
    const h = {
      checks: 0,
      watched: false,
      closed: false,
      execve: vi.fn(),
      change: (paths = [CHANGED]) =>
        trigger ? trigger(paths) : Promise.resolve(),
      run: async () => {
        const deps: BbCliDeps = {
          remote,
          config: makeConfig(over),
          executor: new FakeExecutor({ outcome: 'exited' }),
          workspace: new FakeWorkspace(),
          agents: [{ id: 'claude', agent: claudeAgent() }],
          watchForRestart: (_paths, onChange) => {
            h.watched = true;
            trigger = onChange;
            return {
              close: () => {
                h.closed = true;
              },
            };
          },
          checkConfig: async () => {
            h.checks += 1;
            return checkConfig();
          },
          ...(injectExecve ? { execve: h.execve } : {}),
          ...extra,
        };
        await buildConductorProgram(deps).parseAsync(
          ['runner', 'start', '--foreground', '--no-update-check'],
          { from: 'user' },
        );
      },
    };
    return h;
  }

  function makeConfig(over: Partial<ConductorFileConfig>): ConductorFileConfig {
    return {
      site: { base_url: 'http://web', jsonapi_prefix: '/jsonapi' },
      remote: fakeRemote(),
      executor: fakeExecutor(),
      agent: [{ agent: claudeAgent() }],
      workspace: fakeWorkspace(),
      label: 'foreground restart test',
      project: 'bakers',
      states: ['working'],
      prompt: DEFAULT_AGENT_PROMPT,
      max_parallel: 1,
      poll_interval_ms: 5,
      lease_seconds: 300,
      conductor_id: 'mid-fg',
      config_path: join(home, 'project.config.js'),
      restart_on_change: true,
      watch_paths: { files: [CHANGED], dirs: [] },
      ...over,
    } as ConductorFileConfig;
  }
});

/** Counts heartbeats (one per serve tick) and hands each to the test. */
class TickRemote extends FakeBbRemote {
  ticks = 0;
  statusWrites: Array<[string, string]> = [];
  onTick: (n: number) => void = () => {};
  onList: () => void = () => {};

  override async listConductors(owner?: 'me'): Promise<ConductorStatus[]> {
    this.onList();
    return super.listConductors(owner);
  }

  override async heartbeat(
    reg: ConductorRegistration,
    load: number,
    lease?: number,
  ): Promise<string> {
    const status = await super.heartbeat(reg, load, lease);
    this.ticks += 1;
    this.onTick(this.ticks);
    return status;
  }

  override async setConductorStatus(id: string, status: string): Promise<void> {
    this.statusWrites.push([id, status]);
  }
}
