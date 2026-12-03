import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { homeBbDir } from '@bakers-build/core';

/** The machine daemon's state file: `{ installed, pid, last_exit }`, written by the daemon addon. */
export function daemonStatePath(): string {
  return join(homeBbDir(), 'daemon.json');
}

function pidAlive(pid: number): boolean {
  try {
    process.kill(pid, 0);
    return true;
  } catch (err) {
    // EPERM: the pid exists but belongs to another user.
    return (err as NodeJS.ErrnoException).code === 'EPERM';
  }
}

/** What a heartbeat reports as `daemon`: the state file plus a liveness check of its pid. */
export function readDaemonState(
  alive: (pid: number) => boolean = pidAlive,
): 'none' | 'installed' | 'running' {
  let state: { installed?: unknown; pid?: unknown };
  try {
    state = JSON.parse(readFileSync(daemonStatePath(), 'utf8'));
  } catch {
    return 'none';
  }
  if (state?.installed !== true) return 'none';
  const pid = state.pid;
  return typeof pid === 'number' && pid > 0 && alive(pid)
    ? 'running'
    : 'installed';
}
