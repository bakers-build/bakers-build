// Install, remove and inspect the user-level service that runs `bakers daemon
// run`. Every side effect but the files under `home` and `statePath` is
// injected, so tests run on any OS without systemd or launchd.

import {
  chmodSync,
  existsSync,
  mkdirSync,
  readFileSync,
  renameSync,
  rmSync,
  writeFileSync,
} from 'node:fs';
import { dirname, join } from 'node:path';
import type { ConductorStatus } from '@bakers-build/conductor/contract';
import { selectToStart } from './select.js';
import { launchdPlist, systemdUnit } from './units.js';

export type DaemonDeps = {
  platform: NodeJS.Platform;
  /** Runs a service-manager command; rejects when it fails. */
  exec: (file: string, args: string[]) => Promise<void>;
  /** The user's home, where the unit file goes. */
  home: string;
  /** The installing shell's environment. */
  env: NodeJS.ProcessEnv;
  uid: number;
  /** The `bakers` entry the unit runs. */
  bakersBin: string;
  statePath: string;
  daemonState: () => 'none' | 'installed' | 'running';
  /** The signed-in user's conductors; rejects with a fix hint when the
   *  machine connection or its login is missing. */
  conductors: () => Promise<ConductorStatus[]>;
  /** This machine's host key. */
  hostKey: () => Promise<string>;
};

export type DaemonStatus = {
  installed: boolean;
  running: boolean;
  unit: string;
  /** This machine's conductors with `autostart` on. */
  conductors: {
    id: string;
    label: string;
    project: string;
    workspace_root: string;
  }[];
  error?: string;
  hint?: string;
};

const SYSTEMD_UNIT = 'bakers-daemon.service';
const LAUNCHD_LABEL = 'build.bakers.daemon';

function unitPath(d: DaemonDeps): string {
  if (d.platform === 'linux')
    return join(d.home, '.config', 'systemd', 'user', SYSTEMD_UNIT);
  if (d.platform === 'darwin')
    return join(d.home, 'Library', 'LaunchAgents', `${LAUNCHD_LABEL}.plist`);
  throw new Error(
    `the bakers daemon runs on Linux (systemd) and macOS (launchd) only, not ${d.platform}`,
  );
}

/** Scoped to one run, conductor or process: never baked into the unit or passed to a child. */
export const RUN_SCOPED = [
  'BAKERS_CONDUCTOR',
  'BAKERS_CONDUCTOR_CONFIG',
  'BAKERS_CONDUCTOR_LOG',
  'BAKERS_CONDUCTOR_TOKEN',
  'BAKERS_CONDUCTOR_URL',
  'BAKERS_RESTART_SINCE',
  'BAKERS_RUN_UUID',
  'BAKERS_SUPERVISED',
];

/** PATH, HOME, TMPDIR and the machine-wide BAKERS_* variables of the installing shell. */
function unitEnv(env: NodeJS.ProcessEnv): Record<string, string> {
  return Object.fromEntries(
    Object.entries(env).filter(
      (e): e is [string, string] =>
        e[1] !== undefined &&
        (['PATH', 'HOME', 'TMPDIR'].includes(e[0]) ||
          (e[0].startsWith('BAKERS_') && !RUN_SCOPED.includes(e[0]))),
    ),
  );
}

export function writeState(path: string, patch: Record<string, unknown>): void {
  let prev = {};
  try {
    prev = JSON.parse(readFileSync(path, 'utf8'));
  } catch {}
  mkdirSync(dirname(path), { recursive: true });
  // A reader never sees a half-written file.
  const tmp = `${path}.${process.pid}.tmp`;
  writeFileSync(tmp, `${JSON.stringify({ ...prev, ...patch })}\n`);
  renameSync(tmp, path);
}

export async function status(
  d: DaemonDeps,
  rows?: ConductorStatus[],
): Promise<DaemonStatus> {
  const unit = unitPath(d);
  let error: string | undefined;
  let hostKey = '';
  try {
    rows ??= await d.conductors();
    hostKey = await d.hostKey();
  } catch (err) {
    error = err instanceof Error ? err.message : String(err);
    rows = [];
  }
  const managed = selectToStart(rows ?? [], {
    hostKey,
    firstPass: true,
    exists: () => true,
    running: () => false,
    stopped: () => false,
  });
  return {
    installed: existsSync(unit),
    running: d.daemonState() === 'running',
    unit,
    conductors: managed.map((r) => ({
      id: r.id,
      label: r.label,
      project: r.project,
      workspace_root: r.workspaceRoot,
    })),
    ...(error ? { error } : {}),
  };
}

export async function install(d: DaemonDeps): Promise<DaemonStatus> {
  const unit = unitPath(d);
  // Refuses before writing anything: the daemon cannot list conductors without it.
  const rows = await d.conductors();
  await d.hostKey();
  const opts = { bakersBin: d.bakersBin, env: unitEnv(d.env), home: d.home };
  mkdirSync(dirname(unit), { recursive: true });
  writeFileSync(
    unit,
    d.platform === 'linux' ? systemdUnit(opts) : launchdPlist(opts),
    { mode: 0o600 },
  );
  // The mode above applies to a new file only; a reinstall keeps the old one.
  chmodSync(unit, 0o600);
  // Before the service starts, so the daemon's own pid write is not overwritten.
  writeState(d.statePath, {
    installed: true,
    pid: null,
    last_exit: null,
    bakers: d.bakersBin,
  });
  if (d.platform === 'linux') {
    await d.exec('systemctl', ['--user', 'daemon-reload']);
    await d.exec('systemctl', ['--user', 'enable', SYSTEMD_UNIT]);
    // restart, not --now: an already running daemon must load the new unit.
    await d.exec('systemctl', ['--user', 'restart', SYSTEMD_UNIT]);
    return {
      ...(await status(d, rows)),
      hint: 'to keep it running without an open login session, run: loginctl enable-linger $USER',
    };
  }
  // A loaded agent would make bootstrap fail; not loaded is fine.
  await d
    .exec('launchctl', ['bootout', `gui/${d.uid}/${LAUNCHD_LABEL}`])
    .catch(() => {});
  await d.exec('launchctl', ['bootstrap', `gui/${d.uid}`, unit]);
  return status(d, rows);
}

/** Stops and removes only the daemon; the conductors it started keep running. */
export async function uninstall(d: DaemonDeps): Promise<DaemonStatus> {
  const unit = unitPath(d);
  if (existsSync(unit)) {
    if (d.platform === 'linux')
      await d.exec('systemctl', ['--user', 'disable', '--now', SYSTEMD_UNIT]);
    else
      await d.exec('launchctl', ['bootout', `gui/${d.uid}/${LAUNCHD_LABEL}`]);
    rmSync(unit);
  }
  writeState(d.statePath, { installed: false });
  return status(d);
}
