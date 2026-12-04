import {
  chmodSync,
  existsSync,
  mkdtempSync,
  readdirSync,
  readFileSync,
  rmSync,
  statSync,
  writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import type { ConductorStatus } from '@bakers-build/conductor/contract';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { type DaemonDeps, install, status, uninstall } from '../src/install.js';

const row = (o: Partial<ConductorStatus>): ConductorStatus =>
  ({
    id: 'c1',
    project: 'p',
    label: 'one',
    status: 'offline',
    lastSeen: 0,
    load: 0,
    workspaceRoot: '/w/one',
    hostKey: 'host-a',
    autostart: true,
    ...o,
  }) as ConductorStatus;

describe('daemon install/uninstall/status', () => {
  let root: string;
  let calls: string[][];
  let deps: DaemonDeps;

  beforeEach(() => {
    root = mkdtempSync(join(tmpdir(), 'bakers-daemon-install-'));
    calls = [];
    deps = {
      platform: 'linux',
      exec: async (file, args) => {
        calls.push([file, ...args]);
      },
      home: join(root, 'home'),
      env: {
        PATH: '/usr/bin',
        HOME: '/home/u',
        TMPDIR: '/tmp/u',
        BAKERS_HOME: '/home/u/.bakers',
        SECRET_TOKEN: 'no',
        BAKERS_CONDUCTOR: 'other',
        BAKERS_CONDUCTOR_CONFIG: '/w/x.config.js',
        BAKERS_CONDUCTOR_LOG: 'silent',
        BAKERS_CONDUCTOR_TOKEN: 'run-secret',
        BAKERS_CONDUCTOR_URL: 'http://run',
        BAKERS_RUN_UUID: 'run-1',
        BAKERS_RESTART_SINCE: '1',
        BAKERS_SUPERVISED: '1',
      },
      uid: 501,
      bakersBin: '/opt/bakers/bin/bakers',
      statePath: join(root, 'bakers', 'daemon.json'),
      daemonState: () => 'installed',
      conductors: async () => [
        row({}),
        row({ id: 'c2', autostart: false }),
        row({ id: 'c3', hostKey: 'host-b' }),
      ],
      hostKey: async () => 'host-a',
    };
  });

  afterEach(() => {
    rmSync(root, { recursive: true, force: true });
    vi.restoreAllMocks();
  });

  const state = () => JSON.parse(readFileSync(deps.statePath, 'utf8'));
  const unit = () =>
    join(deps.home, '.config', 'systemd', 'user', 'bakers-daemon.service');

  it('linux: writes the user unit, reloads, enables it and hints linger', async () => {
    const result = await install(deps);
    expect(calls).toEqual([
      ['systemctl', '--user', 'daemon-reload'],
      ['systemctl', '--user', 'enable', 'bakers-daemon.service'],
      ['systemctl', '--user', 'restart', 'bakers-daemon.service'],
    ]);
    const text = readFileSync(unit(), 'utf8');
    expect(text).toContain('ExecStart="/opt/bakers/bin/bakers" daemon run');
    expect(text).toContain('Environment="BAKERS_HOME=/home/u/.bakers"');
    expect(text).toContain('Environment="TMPDIR=/tmp/u"');
    expect(text).not.toContain('SECRET_TOKEN');
    // Run- and process-scoped variables would mislead the daemon and its children.
    expect(text.match(/^Environment=/gm)).toHaveLength(4);
    expect(statSync(unit()).mode & 0o777).toBe(0o600);
    expect(result.hint).toContain('loginctl enable-linger $USER');
    expect(state()).toEqual({
      installed: true,
      pid: null,
      last_exit: null,
      bakers: '/opt/bakers/bin/bakers',
    });
    expect(result.installed).toBe(true);
    expect(result.conductors.map((c) => c.id)).toEqual(['c1']);
  });

  it('darwin: writes the launch agent and bootstraps it in the gui domain', async () => {
    deps.platform = 'darwin';
    await install(deps);
    const plist = join(
      deps.home,
      'Library',
      'LaunchAgents',
      'build.bakers.daemon.plist',
    );
    expect(calls).toEqual([
      ['launchctl', 'bootout', 'gui/501/build.bakers.daemon'],
      ['launchctl', 'bootstrap', 'gui/501', plist],
    ]);
    expect(readFileSync(plist, 'utf8')).toContain(
      '<string>/opt/bakers/bin/bakers</string>',
    );
    expect(readdirSync(deps.home)).toEqual(['Library']);
  });

  it('linux reinstall restarts the service so it picks up the new unit', async () => {
    await install(deps);
    calls = [];
    await install(deps);
    expect(calls).toEqual([
      ['systemctl', '--user', 'daemon-reload'],
      ['systemctl', '--user', 'enable', 'bakers-daemon.service'],
      ['systemctl', '--user', 'restart', 'bakers-daemon.service'],
    ]);
  });

  it('darwin reinstall boots out the loaded agent first and ignores its failure', async () => {
    deps.platform = 'darwin';
    deps.exec = async (file, args) => {
      calls.push([file, ...args]);
      if (args[0] === 'bootout') throw new Error('not loaded');
    };
    await install(deps);
    expect(calls.map((c) => c[1])).toEqual(['bootout', 'bootstrap']);
    expect(calls[0]).toEqual([
      'launchctl',
      'bootout',
      'gui/501/build.bakers.daemon',
    ]);
  });

  it('refuses without a machine id and writes nothing', async () => {
    deps.hostKey = async () => {
      throw new Error('no machine id');
    };
    await expect(install(deps)).rejects.toThrow(/machine id/);
    expect(await status(deps)).toMatchObject({
      conductors: [],
      error: 'no machine id',
    });
    expect(calls).toEqual([]);
    expect(existsSync(deps.home)).toBe(false);
  });

  it('refuses win32 and writes nothing', async () => {
    deps.platform = 'win32';
    await expect(install(deps)).rejects.toThrow(/Linux.*macOS/);
    expect(calls).toEqual([]);
    expect(existsSync(deps.home)).toBe(false);
    expect(existsSync(deps.statePath)).toBe(false);
  });

  it('refuses without a usable connection and writes nothing', async () => {
    deps.conductors = async () => {
      throw new Error("not logged in — run 'bakers auth login'");
    };
    await expect(install(deps)).rejects.toThrow(/bakers auth login/);
    expect(calls).toEqual([]);
    expect(existsSync(deps.home)).toBe(false);
  });

  it('uninstall stops only the daemon, removes the unit and never signals a conductor', async () => {
    await install(deps);
    calls = [];
    const kill = vi.spyOn(process, 'kill');
    const result = await uninstall(deps);
    expect(calls).toEqual([
      ['systemctl', '--user', 'disable', '--now', 'bakers-daemon.service'],
    ]);
    expect(existsSync(unit())).toBe(false);
    expect(state().installed).toBe(false);
    expect(result.installed).toBe(false);
    expect(kill).not.toHaveBeenCalled();
  });

  it('darwin uninstall boots the agent out', async () => {
    deps.platform = 'darwin';
    await install(deps);
    calls = [];
    await uninstall(deps);
    expect(calls).toEqual([
      ['launchctl', 'bootout', 'gui/501/build.bakers.daemon'],
    ]);
  });

  it('status reports installed, running and the managed conductors', async () => {
    expect(await status(deps)).toMatchObject({
      installed: false,
      running: false,
    });
    await install(deps);
    deps.daemonState = () => 'running';
    expect(await status(deps)).toEqual({
      installed: true,
      running: true,
      unit: unit(),
      conductors: [
        { id: 'c1', label: 'one', project: 'p', workspace_root: '/w/one' },
      ],
    });
  });

  it('reinstall tightens an existing unit file to the owner', async () => {
    await install(deps);
    writeFileSync(unit(), 'old', { mode: 0o644 });
    await install(deps);
    expect(statSync(unit()).mode & 0o777).toBe(0o600);
  });

  it('replaces the state file through a rename, leaving no temp file', async () => {
    await install(deps);
    // Only a rename replaces a file that cannot be written in place.
    chmodSync(deps.statePath, 0o444);
    await uninstall(deps);
    expect(state().installed).toBe(false);
    expect(readdirSync(join(root, 'bakers'))).toEqual(['daemon.json']);
  });

  it('status still answers when the server is unreachable', async () => {
    deps.conductors = async () => {
      throw new Error('offline');
    };
    expect(await status(deps)).toMatchObject({
      installed: false,
      conductors: [],
      error: 'offline',
    });
  });
});
