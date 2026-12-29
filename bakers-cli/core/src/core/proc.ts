import { execFileSync } from 'node:child_process';
import { readdirSync, readFileSync, readlinkSync, statSync } from 'node:fs';
import { setTimeout as sleep } from 'node:timers/promises';

/**
 * The platform-facing half of pid verification, injected so tests never touch a
 * real process.
 */
export interface ProcProbe {
  /** Whether this platform can report a running process's identity at all. */
  readonly supported: boolean;
  /**
   * The full command line of a running process (its argv, joined with single
   * spaces), or `undefined` when it cannot be read — the process is gone, or
   * (on some platforms) owned by another user.
   */
  cmdlineOf(pid: number): string | undefined;
  /** The uid that owns a running process, or `undefined` when it cannot be read. */
  uidOf(pid: number): number | undefined;
  /** Deliver a signal. Throws what the platform throws. */
  send(pid: number, signal: NodeJS.Signals): void;
}

export type SignalFailureReason =
  /** Nothing on record to signal — the conductor never reported a pid. */
  | 'no-pid'
  /** The pid is gone, or belongs to something that is not this conductor. */
  | 'stale-pid'
  /** The record's host_key is not this machine's — never signal another host's conductor. */
  | 'host-mismatch'
  /** This platform cannot prove what a pid is, so we refuse to guess. */
  | 'unverifiable-platform'
  /** Verified, but the OS refused the signal (permissions, race). */
  | 'signal-failed';

export type SignalOutcome =
  | { ok: true; pid: number; signal: NodeJS.Signals }
  | { ok: false; reason: SignalFailureReason; message: string };

export interface SignalVerifiedInput {
  /** The last pid the conductor reported, if any. */
  pid: number | undefined;
  /** The conductor's `host_key`, read off its related `bb_machine`. */
  hostKey: string | undefined;
  /** This machine's own host_key, to compare the record against. */
  thisHostKey: string;
  signal: NodeJS.Signals;
  probe?: ProcProbe;
}

/** The same identity proof `signalVerifiedProcess` requires, without the signal. */
export type VerifyProcessInput = Omit<SignalVerifiedInput, 'signal'>;

export type VerifyOutcome =
  | { ok: true; pid: number }
  | {
      ok: false;
      reason: Exclude<SignalFailureReason, 'signal-failed'>;
      message: string;
    };

/**
 * Substrings a live bakers-conductor foreground process's command line must all
 * contain (see `cmdStartBody`'s `fgCmd`: `bakers conductor … start --foreground
 * --no-update-check`). Deliberately loose — the proof this function performs
 * is "is a bakers conductor foreground loop", not an exact argv match.
 */
const CONDUCTOR_CMDLINE_MARKERS = ['start', '--foreground'];
/** `runner`, or `conductor` for a runner an older CLI started. */
const CONDUCTOR_COMMAND = /(^|[\s\0])(runner|conductor)([\s\0]|$)/;

function looksLikeBbConductor(cmdline: string): boolean {
  return (
    CONDUCTOR_COMMAND.test(cmdline) &&
    CONDUCTOR_CMDLINE_MARKERS.every((marker) => cmdline.includes(marker))
  );
}

/**
 * Signals a process only after proving it is a bakers conductor owned by the
 * caller, on this host.
 *
 * BB-450 D1: the proof used to be the process's working directory — herdr
 * starts a conductor with the checkout root as cwd, and that is what
 * `workspace_root` stored — but `workspace_root` and a process's cwd are two
 * different KINDS of value that only coincide over a herdr spawn; over any
 * other start (`--foreground` run by hand, systemd, a container) they diverge
 * and the comparison misreads a perfectly good conductor as a recycled pid.
 * The proof is now process identity: the pid is alive, its command line
 * identifies a bakers-conductor foreground loop, it is owned by the same OS user
 * as the caller, and the record's `host_key` names this machine.
 *
 * The alternative — trusting `last_pid` alone — is unsafe in a way that only
 * shows up rarely and badly: pids are recycled, so a stale one eventually names
 * an unrelated program, and the "stop" would kill it. Refusing to signal an
 * unverified pid costs a stopped conductor nothing (the operator sees why and
 * the lease reaper marks it offline anyway) and costs a mis-signalled process
 * everything.
 *
 * Deliberately never throws: a cockpit calls this from a keypress handler and
 * must render the reason on the row rather than unwind.
 */
function identifyProcess(input: VerifyProcessInput): VerifyOutcome {
  const { pid, hostKey, thisHostKey } = input;
  const probe = input.probe ?? defaultProcProbe();

  if (pid === undefined || !Number.isInteger(pid) || pid <= 0) {
    return {
      ok: false,
      reason: 'no-pid',
      message:
        'no pid on record for this runner — it must have been started in a way that records one',
    };
  }

  if (!hostKey || hostKey !== thisHostKey) {
    return {
      ok: false,
      reason: 'host-mismatch',
      message: `runner's host_key (${hostKey ?? '(none)'}) is not this machine's (${thisHostKey}) — refusing to signal a runner on another host`,
    };
  }

  if (!probe.supported) {
    return {
      ok: false,
      reason: 'unverifiable-platform',
      message: `cannot verify on this platform that pid ${pid} is a bakers runner; refusing to signal an unverified pid`,
    };
  }

  const cmdline = probe.cmdlineOf(pid);
  if (cmdline === undefined) {
    return {
      ok: false,
      reason: 'stale-pid',
      message: `pid ${pid} is not running; it is the last known pid, not a live one`,
    };
  }

  if (!looksLikeBbConductor(cmdline)) {
    return {
      ok: false,
      reason: 'stale-pid',
      message: `pid ${pid} is running something else (not a bakers runner) — the pid was recycled by another process; not signalling it`,
    };
  }

  const uid = probe.uidOf(pid);
  const callerUid = process.getuid?.();
  if (uid === undefined || callerUid === undefined || uid !== callerUid) {
    return {
      ok: false,
      reason: 'stale-pid',
      message: `pid ${pid} does not belong to this user — the pid was recycled by another process; not signalling it`,
    };
  }

  return { ok: true, pid };
}

/**
 * Proves a recorded pid is a live bakers-conductor foreground loop owned by the
 * caller on this host — the same identity chain `signalVerifiedProcess` uses
 * (pid + `host_key` + `/proc/<pid>/cmdline` + owning uid) — **without**
 * sending it a signal. A start-time guard must observe liveness without
 * touching the process it observes.
 */
export function verifyConductorProcess(
  input: VerifyProcessInput,
): VerifyOutcome {
  return identifyProcess(input);
}

export function signalVerifiedProcess(
  input: SignalVerifiedInput,
): SignalOutcome {
  const identified = identifyProcess(input);
  if (!identified.ok) return identified;

  const probe = input.probe ?? defaultProcProbe();
  try {
    probe.send(identified.pid, input.signal);
  } catch (err) {
    return {
      ok: false,
      reason: 'signal-failed',
      message: `verified pid ${identified.pid} but could not deliver ${input.signal}: ${String(err)}`,
    };
  }
  return { ok: true, pid: identified.pid, signal: input.signal };
}

/** Runs a command and returns its stdout; throws on a non-zero exit. */
export type RunCommand = (file: string, args: string[]) => string;

const runCommand: RunCommand = (file, args) =>
  execFileSync(file, args, {
    encoding: 'utf8',
    stdio: ['ignore', 'pipe', 'ignore'],
  });

/**
 * The real probe: `/proc/<pid>/cmdline` and the owning uid of `/proc/<pid>`
 * on Linux; one `ps -ww -o uid= -o command= -p <pid>` line on macOS (`-ww`
 * keeps the command untruncated, so the markers are always in it).
 *
 * Any other platform reports `supported: false`: a wrong answer here signals
 * the wrong process, so stop degrades with a message rather than guessing.
 * Start is unaffected everywhere.
 */
export function defaultProcProbe(
  platform: NodeJS.Platform = process.platform,
  run: RunCommand = runCommand,
): ProcProbe {
  const send = (pid: number, signal: NodeJS.Signals): void => {
    process.kill(pid, signal);
  };
  if (platform === 'darwin') {
    const psOf = (
      pid: number,
    ): { uid: number; command: string } | undefined => {
      try {
        const match = /^\s*(\d+)\s+(\S.*)$/.exec(
          run('ps', [
            '-ww',
            '-o',
            'uid=',
            '-o',
            'command=',
            '-p',
            String(pid),
          ]).trim(),
        );
        return match
          ? { uid: Number(match[1]), command: match[2] as string }
          : undefined;
      } catch {
        // ps exits non-zero when the pid is gone.
        return undefined;
      }
    };
    return {
      supported: true,
      cmdlineOf: (pid) => psOf(pid)?.command,
      uidOf: (pid) => psOf(pid)?.uid,
      send,
    };
  }
  const supported = platform === 'linux';
  return {
    supported,
    cmdlineOf(pid: number): string | undefined {
      if (!supported) return undefined;
      try {
        return readFileSync(`/proc/${pid}/cmdline`, 'utf8')
          .split('\0')
          .filter((part) => part.length > 0)
          .join(' ');
      } catch {
        // ESRCH (gone) and EACCES (another user's process) are both "cannot
        // prove it is ours", which is the same answer for our purposes.
        return undefined;
      }
    },
    uidOf(pid: number): number | undefined {
      if (!supported) return undefined;
      try {
        // The /proc/<pid> directory itself is owned by the process's real uid.
        return statSync(`/proc/${pid}`).uid;
      } catch {
        return undefined;
      }
    },
    send,
  };
}

/** What finding and ending a run's processes needs from the platform, injected for tests. */
export interface RunProcessProbe {
  readonly supported: boolean;
  /** Every running pid. */
  pids(): number[];
  /** A process's environment entries, or `undefined` when gone or unreadable. */
  environOf(pid: number): string[] | undefined;
  cmdlineOf(pid: number): string | undefined;
  uidOf(pid: number): number | undefined;
  send(pid: number, signal: NodeJS.Signals): void;
}

/** Linux only: it lists and reads `/proc`. */
export function defaultRunProcessProbe(
  platform: NodeJS.Platform = process.platform,
): RunProcessProbe {
  const base = defaultProcProbe(platform);
  const supported = platform === 'linux';
  return {
    supported,
    pids() {
      if (!supported) return [];
      return readdirSync('/proc')
        .filter((name) => /^\d+$/.test(name))
        .map(Number);
    },
    environOf(pid) {
      try {
        return readFileSync(`/proc/${pid}/environ`, 'utf8').split('\0');
      } catch {
        return undefined;
      }
    },
    cmdlineOf: (pid) => base.cmdlineOf(pid),
    uidOf: (pid) => base.uidOf(pid),
    send: (pid, signal) => base.send(pid, signal),
  };
}

/**
 * The processes of this OS user that carry `BAKERS_RUN_UUID` of one of the runs.
 * One whose environment cannot be read counts when its command line names one of
 * `ids`. Signals nothing.
 * shortcut: a process that clears its environment is not found; track
 * process groups or cgroups if that ever matters.
 */
export function findRunProcesses(
  runUuids: string[],
  ids: string[] = [],
  probe: RunProcessProbe = defaultRunProcessProbe(),
): { supported: boolean; pids: number[] } {
  if (!probe.supported) return { supported: false, pids: [] };
  const markers = runUuids.map((uuid) => `BAKERS_RUN_UUID=${uuid}`);
  const uid = process.getuid?.();
  const ofRun = (pid: number) => {
    const env = probe.environOf(pid);
    if (env) return markers.some((marker) => env.includes(marker));
    const command = ids.length ? probe.cmdlineOf(pid) : undefined;
    return command !== undefined && ids.some((id) => command.includes(id));
  };
  const pids = probe
    .pids()
    .filter(
      (pid) => pid !== process.pid && probe.uidOf(pid) === uid && ofRun(pid),
    );
  return { supported: true, pids };
}

/**
 * Ends every process of this OS user that carries `BAKERS_RUN_UUID=<runUuid>`:
 * the run's agent, its sandbox and background commands that outlive the
 * PTY. SIGTERM first, SIGKILL for survivors after `graceMs`. Best-effort, see
 * {@link findRunProcesses}.
 */
export async function killRunProcesses(
  runUuid: string,
  probe: RunProcessProbe = defaultRunProcessProbe(),
  graceMs = 2000,
): Promise<{ supported: boolean; pids: number[] }> {
  if (!probe.supported || runUuid === '') {
    return { supported: probe.supported, pids: [] };
  }
  const { pids } = findRunProcesses([runUuid], [], probe);
  const signal = (signal: NodeJS.Signals) => (pid: number) => {
    try {
      probe.send(pid, signal);
    } catch {
      // Gone already.
    }
  };
  if (pids.length === 0) return { supported: true, pids };
  pids.forEach(signal('SIGTERM'));
  if (graceMs > 0) await new Promise((r) => setTimeout(r, graceMs));
  const left = findRunProcesses([runUuid], [], probe).pids;
  pids.filter((pid) => left.includes(pid)).forEach(signal('SIGKILL'));
  return { supported: true, pids };
}

/** What tells one process from another that later gets the same pid. */
export interface ProcessIdentity {
  /** Empty for a process that ended and was not reaped yet. */
  argv: string[];
  /** The executable's path; empty when only its owner may read it. */
  exe: string;
  uid: number;
  /** Clock ticks since boot; `null` when the platform's line has none. */
  startTime: number | null;
  /** The boot's time, which `startTime` counts from. */
  bootId: string;
}

/** What the functions below need from the platform, injected for tests. */
export interface ProcessProbe {
  /** `undefined` when the process is gone; throws when it cannot be read. */
  identityOf(pid: number): ProcessIdentity | undefined;
  /** Signal 0 only asks. Throws what the platform throws. */
  send(pid: number, signal: NodeJS.Signals | 0): void;
}

const codeOf = (err: unknown) => (err as NodeJS.ErrnoException).code;

/** The 22nd field of `/proc/<pid>/stat`; the 2nd, `(comm)`, may hold spaces and parentheses. */
export function startTimeOf(stat: string): number | null {
  const startTime = Number(
    stat.slice(stat.lastIndexOf(')') + 2).split(' ')[19],
  );
  return Number.isFinite(startTime) ? startTime : null;
}

let bootId: string | undefined;
const readBootId = () => {
  try {
    bootId ??= /^btime (\d+)/m.exec(readFileSync('/proc/stat', 'utf8'))?.[1];
  } catch {
    // No boot time: every process of this host reports the same unknown.
  }
  return bootId ?? 'unknown';
};

// shortcut: Linux only, elsewhere every process reads as gone; read `ps` when a caller must stop processes on macOS.
const procfs: ProcessProbe = {
  identityOf(pid) {
    const read = (name: string) => readFileSync(`/proc/${pid}/${name}`, 'utf8');
    try {
      const argv = read('cmdline').split('\0').filter(Boolean);
      const uid = /^Uid:\s+(\d+)/m.exec(read('status'))?.[1];
      const startTime = startTimeOf(read('stat'));
      let exe = '';
      try {
        exe = readlinkSync(`/proc/${pid}/exe`).replace(/ \(deleted\)$/, '');
      } catch {
        // Another user's process.
      }
      return {
        argv,
        exe,
        uid: uid === undefined ? -1 : Number(uid),
        startTime,
        bootId: readBootId(),
      };
    } catch (err) {
      if (codeOf(err) === 'ENOENT' || codeOf(err) === 'ESRCH') return undefined;
      throw err;
    }
  },
  send(pid, signal) {
    process.kill(pid, signal);
  },
};

/** `undefined` when the process is gone; throws when it runs but cannot be read. */
export const processIdentity = (
  pid: number,
  probe: ProcessProbe = procfs,
): ProcessIdentity | undefined => probe.identityOf(pid);

/** Whether a process with this pid runs, another user's included. */
export function alive(pid: number, probe: ProcessProbe = procfs): boolean {
  // 0 and negative numbers address process groups.
  if (!Number.isInteger(pid) || pid <= 0) return false;
  try {
    probe.send(pid, 0);
    return true;
  } catch (err) {
    return codeOf(err) === 'EPERM';
  }
}

const POLL_MS = 50;

/** How long to wait after each signal; a missing one is never sent. */
export type StopWaits = (
  | { graceMs: number; killMs?: number }
  | { graceMs?: number; killMs: number }
) & {
  /** Ends the waiting with `running`; the first signal is still sent. */
  signal?: AbortSignal | undefined;
};

/**
 * Stops the process only while `isOwned` recognises it: SIGTERM, then SIGKILL
 * after `graceMs`; without `killMs` only SIGTERM, without `graceMs` only
 * SIGKILL. The identity is read again before each signal, so a recycled pid is
 * never hit. `running`: it outlived the last wait, or the wait was aborted.
 * Throws when the identity cannot be read or a signal is refused.
 */
export async function stopOwned(
  pid: number,
  isOwned: (identity: ProcessIdentity) => boolean,
  { graceMs, killMs, signal: abort }: StopWaits,
  probe: ProcessProbe = procfs,
): Promise<'gone' | 'stopped' | 'not-owned' | 'running'> {
  const ours = () => {
    const identity = probe.identityOf(pid);
    return identity !== undefined && isOwned(identity);
  };
  const first = probe.identityOf(pid);
  if (!first) return 'gone';
  if (!isOwned(first)) return 'not-owned';
  for (const [signal, waitMs] of [
    ['SIGTERM', graceMs],
    ['SIGKILL', killMs],
  ] as const) {
    if (waitMs === undefined) continue;
    try {
      probe.send(pid, signal);
    } catch (err) {
      if (codeOf(err) !== 'ESRCH') throw err;
    }
    const until = Date.now() + waitMs;
    while (ours()) {
      if (abort?.aborted) return 'running';
      if (Date.now() >= until) break;
      await sleep(POLL_MS);
    }
    if (!ours()) return 'stopped';
  }
  return 'running';
}
