import { readFileSync, rmSync, statSync, writeFileSync } from 'node:fs';

/** A lock this old belongs to a warm-up that died with its process. */
const LOCK_MS = 3 * 3_600_000;
/** A takeover takes milliseconds; a marker this old belongs to a process that died in it. */
const TAKEOVER_MS = 60_000;

export const pidRuns = (pid: number) => {
  try {
    process.kill(pid, 0);
    return true;
  } catch (err) {
    return (err as NodeJS.ErrnoException).code !== 'ESRCH';
  }
};

/** Whether the process that wrote `lock` still runs; unreadable counts as running. */
const holderRuns = (lock: string) => {
  const pid = Number(readFileSync(lock, 'utf8'));
  return !Number.isInteger(pid) || pid <= 0 || pidRuns(pid);
};

/** Whether `lock` was left behind: its process is gone, or its age says so (the backstop for reused pids). */
const abandoned = (lock: string) =>
  Date.now() - statSync(lock).mtimeMs > LOCK_MS || !holderRuns(lock);

/** `<dir>.lock` for this process: a template's warm-up, or the sandbox slots; false when another holds it. */
export function lockWarm(dir: string): boolean {
  const lock = `${dir}.lock`;
  const takeover = `${lock}.takeover`;
  try {
    writeFileSync(lock, String(process.pid), { flag: 'wx' });
    return true;
  } catch {
    // Held, or left by a runner that died holding it.
  }
  try {
    if (!abandoned(lock)) return false;
    try {
      writeFileSync(takeover, '', { flag: 'wx' });
    } catch {
      // shortcut: two claims clearing a leftover marker at once can still both take over; use flock if Node gets it.
      if (Date.now() - statSync(takeover).mtimeMs > TAKEOVER_MS)
        rmSync(takeover, { force: true });
      return false;
    }
    try {
      // Again, now alone: another claim may have taken the lock over since the first look.
      if (!abandoned(lock)) return false;
      rmSync(lock, { force: true });
      writeFileSync(lock, String(process.pid), { flag: 'wx' });
      return true;
    } finally {
      rmSync(takeover, { force: true });
    }
  } catch {
    return false;
  }
}

export const unlockWarm = (dir: string) =>
  rmSync(`${dir}.lock`, { force: true });
