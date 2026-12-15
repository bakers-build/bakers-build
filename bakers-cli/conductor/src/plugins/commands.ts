// The one execution path of every command tool: hooks, `provision_up`,
// `provision_exec.<key>`, `link.<key>` and addon tools declared
// `kind: 'command'`. The worktree's runtime places each command
// (`BbRuntime.envCommand`); only the machine config may move one to the host.

import { spawn } from 'node:child_process';
import { hostRuntime, type RuntimeTraits, runtimeTraits } from './runtime.js';

export const PROVISION_TIMEOUT_MS = 30 * 60_000;
const OUTPUT_CAP = 64 * 1024;

export type ShellResult = { exitCode: number; output: string };

/**
 * `BbRuntime.envCommand`: the command rewritten to run where the worktree's
 * environment lives. It forwards `"$@"` and the named env variables by name;
 * it throws when that environment does not exist yet. `key` is the command's
 * key (`provision_up`, `provision_exec.<key>`, a hook name), absent for a probe.
 */
export type EnvCommand = (
  worktreePath: string,
  command: string,
  envNames: readonly string[],
  key?: string,
) => string;

export interface CommandRunnerOptions {
  /**
   * The worktree's dispatched runtime: its `envCommand`, `null` when that
   * runtime has none (the host), `undefined` when no dispatch is known.
   */
  envCommand?: (
    worktreePath: string,
  ) => EnvCommand | null | undefined | Promise<EnvCommand | null | undefined>;
  /** Machine `runtime.placement`: command keys that run on the host unwrapped. */
  placement?: Readonly<Record<string, 'host'>>;
  /** The run's runtime traits, or how to read them per worktree; exported to every command. Absent: the host. */
  runtime?: RuntimeTraits | ((worktreePath: string) => RuntimeTraits);
  timeoutMs?: number | undefined;
}

export interface CommandRunOptions {
  /** Positional parameters (`"$@"`), never shell text. */
  args?: readonly string[] | undefined;
  /** Merged over the conductor's env; forwarded into the runtime by name only. */
  env?: Record<string, string>;
  signal?: AbortSignal;
  timeoutMs?: number | undefined;
  /** How much of the output's tail is kept; default 64 KiB. */
  maxBytes?: number | undefined;
  /** Join a running identical call of the worktree; the call's signal is then ignored. */
  join?: boolean;
  /** Only the command's stdout, e.g. for output that is parsed; stderr is dropped. */
  stdoutOnly?: boolean | undefined;
}

export interface CommandRunner {
  run(
    key: string,
    worktreePath: string,
    command: string,
    options?: CommandRunOptions,
  ): Promise<ShellResult>;
  /** Whether `key`'s run of the worktree goes through its runtime; rejects as `run` does for an unknown one. */
  wraps(key: string, worktreePath: string): Promise<boolean>;
  /** The traits of the worktree's runtime. */
  runtime(worktreePath: string): RuntimeTraits;
  /** Kills the joinable runs of one worktree, or all; resolves once they closed. */
  stop(worktreePath?: string): Promise<void>;
}

export function commandRunner(opts: CommandRunnerOptions = {}): CommandRunner {
  const running = new Map<
    string,
    { worktreePath: string; abort: AbortController; done: Promise<ShellResult> }
  >();
  const placed = async (
    key: string,
    worktreePath: string,
    command: string,
    envNames: readonly string[],
  ): Promise<string> => {
    if (opts.placement?.[key] === 'host' || !opts.envCommand) return command;
    const wrap = await opts.envCommand(worktreePath);
    if (wrap) return wrap(worktreePath, command, envNames, key);
    // A run clone outlives a runner restart; its runtime does not: never fall back to the host.
    if (wrap === undefined && runtimeAt(worktreePath, opts.runtime).isolates)
      throw new Error(
        `runtime of ${worktreePath} unknown since the runner restarted; the next dispatch restores it`,
      );
    return command;
  };
  return {
    run(key, worktreePath, command, options = {}) {
      const env = { ...envFor(worktreePath, opts.runtime), ...options.env };
      const timeoutMs =
        options.timeoutMs ?? opts.timeoutMs ?? PROVISION_TIMEOUT_MS;
      const args = options.args ?? [];
      const start = async (signal: AbortSignal) =>
        shell(
          await placed(key, worktreePath, command, Object.keys(env)),
          worktreePath,
          signal,
          timeoutMs,
          env,
          args,
          options.maxBytes,
          options.stdoutOnly,
        );
      if (!options.join)
        return start(options.signal ?? new AbortController().signal);
      // Registered before placement resolves, so stop() reaches a run still being placed.
      const id = JSON.stringify([worktreePath, key, command, args]);
      const current = running.get(id);
      if (current) return current.done;
      const abort = new AbortController();
      const done = start(abort.signal);
      running.set(id, { worktreePath, abort, done });
      const forget = () => running.delete(id);
      done.then(forget, forget);
      return done;
    },
    async wraps(key, worktreePath) {
      return (await placed(key, worktreePath, 'true', [])) !== 'true';
    },
    runtime: (worktreePath) => runtimeAt(worktreePath, opts.runtime),
    async stop(worktreePath) {
      const ending = [...running.values()].filter(
        (r) => worktreePath === undefined || r.worktreePath === worktreePath,
      );
      for (const r of ending) r.abort.abort();
      await Promise.allSettled(ending.map((r) => r.done));
    },
  };
}

function runtimeAt(
  worktreePath: string,
  runtime: CommandRunnerOptions['runtime'],
): RuntimeTraits {
  return typeof runtime === 'function'
    ? runtime(worktreePath)
    : (runtime ?? runtimeTraits(hostRuntime));
}

/** What a host script needs instead of asking Git in a workspace without one. */
export function envFor(
  worktreePath: string,
  runtime: CommandRunnerOptions['runtime'],
): Record<string, string> {
  return {
    BAKERS_WORKTREE_PATH: worktreePath,
    ...runtimeEnv(runtimeAt(worktreePath, runtime)),
  };
}

/** The runtime's traits as the run, hooks and command tools see them. */
export function runtimeEnv(traits: RuntimeTraits): Record<string, string> {
  return {
    BAKERS_RUNTIME_ISOLATES: traits.isolates ? '1' : '0',
    BAKERS_RUNTIME_BOUNDARY: traits.boundary,
    BAKERS_RUNTIME_ENVIRONMENT: traits.environment,
  };
}

/**
 * `sh -c` with stdout and stderr interleaved (stdout alone when asked), the tail kept. Its own process
 * group, killed whole at the timeout or abort, so no child outlives it.
 */
export function shell(
  command: string,
  cwd: string,
  signal: AbortSignal,
  timeoutMs: number,
  env: Record<string, string> = {},
  args: readonly string[] = [],
  maxBytes = OUTPUT_CAP,
  stdoutOnly = false,
): Promise<ShellResult> {
  return new Promise((done, fail) => {
    // `args` become "$@": positional parameters, never shell text.
    const child = spawn('sh', ['-c', command, 'sh', ...args], {
      cwd,
      env: { ...process.env, ...env },
      detached: true,
      stdio: ['ignore', 'pipe', stdoutOnly ? 'ignore' : 'pipe'],
    });
    let killed = false;
    const kill = () => {
      try {
        if (child.pid) process.kill(-child.pid, 'SIGTERM');
        killed = true;
      } catch {
        // The group is already gone.
      }
    };
    // Armed until 'close', not 'exit': a child of sh can hold the output open after sh exits.
    const timer = setTimeout(kill, timeoutMs);
    if (signal.aborted) kill();
    else signal.addEventListener('abort', kill, { once: true });
    let output = '';
    const collect = (chunk: Buffer) => {
      output = (output + chunk.toString('utf8')).slice(-maxBytes);
    };
    child.stdout?.on('data', collect);
    child.stderr?.on('data', collect);
    child.on('error', (err) => {
      clearTimeout(timer);
      fail(err);
    });
    child.on('close', (code, sig) => {
      clearTimeout(timer);
      const by = sig ?? (killed ? 'SIGTERM' : null);
      done({
        exitCode: by ? 124 : (code ?? 124),
        output: by ? `${output}\n(killed: ${by})` : output,
      });
    });
  });
}
