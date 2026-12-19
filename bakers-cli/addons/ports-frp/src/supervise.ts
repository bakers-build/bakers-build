// frpc as a child of the runner: started with it, restarted when it exits,
// stopped with it. No user service is installed; `bakers daemon` starts the
// runner at login, and so frpc.

import { execFileSync, spawn } from 'node:child_process';
import { readFileSync, rmSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';

interface Child {
  readonly pid?: number | undefined;
  kill(signal: NodeJS.Signals): boolean;
  once(event: 'exit' | 'error', listener: (error?: unknown) => void): unknown;
}

export interface SuperviseDeps {
  spawn(binary: string, args: string[]): Child;
  now(): number;
  setTimer(fn: () => void, ms: number): unknown;
  clearTimer(timer: unknown): void;
  readFile(path: string): string | undefined;
  writeFile(path: string, data: string): void;
  removeFile(path: string): void;
  /** The process's command line (`/proc`, else `ps`), undefined when unreadable. */
  cmdline(pid: number): string | undefined;
  kill(pid: number, signal: NodeJS.Signals): void;
}

const FIRST_BACKOFF_MS = 1000;
const MAX_BACKOFF_MS = 30_000;
/** Up this long counts as healthy: the next exit starts the backoff over. */
const HEALTHY_MS = 10 * 60_000;
const KILL_AFTER_MS = 5000;

const nodeDeps: SuperviseDeps = {
  // Not detached; a crashed runner leaves it running, the next start kills it.
  spawn: (binary, args) => spawn(binary, args, { stdio: 'ignore' }),
  now: () => Date.now(),
  setTimer: (fn, ms) => setTimeout(fn, ms),
  clearTimer: (timer) => clearTimeout(timer as NodeJS.Timeout),
  readFile: (path) => {
    try {
      return readFileSync(path, 'utf8');
    } catch {
      return undefined;
    }
  },
  writeFile: (path, data) => writeFileSync(path, data, { mode: 0o600 }),
  removeFile: (path) => rmSync(path, { force: true }),
  cmdline: (pid) => {
    try {
      return readFileSync(`/proc/${pid}/cmdline`, 'utf8');
    } catch {
      // macOS has no /proc.
      try {
        return execFileSync('ps', ['-o', 'command=', '-p', String(pid)], {
          encoding: 'utf8',
        });
      } catch {
        return undefined;
      }
    }
  },
  kill: (pid, signal) => {
    try {
      process.kill(pid, signal);
    } catch {
      // Already gone.
    }
  },
};

export function superviseFrpc(opts: {
  binary: string;
  config: string;
  dir: string;
  logger: {
    info(obj: object, msg?: string): void;
    warn(obj: object, msg?: string): void;
  };
  deps?: SuperviseDeps;
}): { stop(): Promise<void> } {
  const deps = opts.deps ?? nodeDeps;
  const pidFile = join(opts.dir, 'frpc.pid');
  // A runner that crashed left its frpc running; a reused pid is not ours.
  const stale = Number(deps.readFile(pidFile));
  if (stale > 0 && deps.cmdline(stale)?.includes(opts.config))
    deps.kill(stale, 'SIGKILL');

  let child: Child | undefined;
  let timer: unknown;
  let stopping = false;
  let backoff = FIRST_BACKOFF_MS;
  let exited: (() => void) | undefined;

  const start = () => {
    timer = undefined;
    if (stopping) return;
    const startedAt = deps.now();
    const current = deps.spawn(opts.binary, ['-c', opts.config]);
    child = current;
    if (current.pid !== undefined) deps.writeFile(pidFile, String(current.pid));
    let ended = false;
    // A launch failure (EACCES, ENOEXEC, ENOENT) emits 'error' and no 'exit'.
    const end = () => {
      if (ended) return;
      ended = true;
      child = undefined;
      if (stopping) {
        exited?.();
        return;
      }
      if (deps.now() - startedAt >= HEALTHY_MS) backoff = FIRST_BACKOFF_MS;
      opts.logger.warn(
        { restartInMs: backoff },
        `preview tunnel: frpc exited; restarting in ${backoff / 1000}s`,
      );
      timer = deps.setTimer(start, backoff);
      backoff = Math.min(backoff * 2, MAX_BACKOFF_MS);
    };
    current.once('exit', end);
    current.once('error', (error: unknown) => {
      opts.logger.warn(
        { error: String(error) },
        'preview tunnel: frpc failed to start',
      );
      end();
    });
  };
  start();

  return {
    stop: async () => {
      stopping = true;
      if (timer !== undefined) deps.clearTimer(timer);
      const running = child;
      if (running) {
        const gone = new Promise<void>((resolve) => {
          exited = resolve;
        });
        running.kill('SIGTERM');
        const killTimer = deps.setTimer(
          () => running.kill('SIGKILL'),
          KILL_AFTER_MS,
        );
        await gone;
        deps.clearTimer(killTimer);
      }
      deps.removeFile(pidFile);
    },
  };
}
