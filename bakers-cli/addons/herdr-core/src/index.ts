import { rmSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import {
  type LaunchScript,
  type LaunchWatchOptions,
  requireRows,
  threadToken,
  watchLaunch,
  writeLaunchScript,
} from '@bakers-build/addon-herdr/shared';
import type {
  BbExecutor,
  ExecutorCapabilities,
  ExecutorDeps,
  ExecutorPlugin,
  SpawnedSession,
  SpawnRunInput,
  SpawnRunInputBase,
  SpawnThreadInput,
} from '@bakers-build/conductor/contract';
import {
  type ConductorLogger,
  ExecError,
  exec,
  shellQuote,
} from '@bakers-build/core';

/**
 * Runs `hc <args>` with optional stdin; resolves with stdout, rejects on a
 * non-zero exit.
 */
export type HcExec = (args: string[], input?: string) => Promise<string>;

export interface HerdrCoreExecutorOptions {
  /** Fallback agent command when the conductor supplies none. Default `claude`. */
  command?: string;
  /** As for herdr: `start_timeout_ms` (default 60 s), then `timeout_ms` (4 s). */
  launch_watch?: Omit<LaunchWatchOptions, 'readPane'>;
}

/** The oldest `hc` whose `terminal.run` (`no_parent`, `outlive_parent`, `size`) this addon uses. */
export const MIN_HC_VERSION = '0.1.18';

/** `hc` is not on PATH. */
export class HcNotFound extends Error {
  constructor() {
    super(
      `hc not found on PATH: install herdr-core ${MIN_HC_VERSION} or later (https://herdr.dev/core/)`,
    );
    this.name = 'HcNotFound';
  }
}

/** The real CLI, resolved through PATH. */
export const defaultHc: HcExec = async (args, input) => {
  try {
    return await exec('hc', args, input === undefined ? {} : { input });
  } catch (err) {
    const cause = (err instanceof ExecError ? err.cause : err) as {
      code?: unknown;
    };
    if (cause?.code === 'ENOENT') throw new HcNotFound();
    throw err;
  }
};

/** Built beside this module; forwards pane resizes to a sandboxed agent. */
const RESIZE_FORWARDER = fileURLToPath(
  new URL('./resize-forwarding.js', import.meta.url),
);

const noopLogger: ConductorLogger = {
  debug() {},
  info() {},
  warn() {},
  error() {},
};

function versionParts(version: string): number[] {
  return version.split('.').map(Number);
}

/** Rejects unless `hc --version` reports at least {@link MIN_HC_VERSION}. */
export async function assertHcVersion(hc: HcExec): Promise<void> {
  const out = await hc(['--version']);
  const found = out.match(/(\d+)\.(\d+)\.(\d+)/)?.[0];
  if (!found) {
    throw new Error(`hc --version printed no version: ${out.trim()}`);
  }
  const have = versionParts(found);
  const need = versionParts(MIN_HC_VERSION);
  for (let i = 0; i < need.length; i++) {
    if ((have[i] ?? 0) > (need[i] ?? 0)) return;
    if ((have[i] ?? 0) < (need[i] ?? 0)) {
      throw new Error(
        `hc ${found} is too old: upgrade herdr-core to ${MIN_HC_VERSION} or later (hc update)`,
      );
    }
  }
}

/**
 * The run's terminal name, `<identifier>-<id>`: hc allows 1-32 of
 * `a-z0-9-_`, unique among live terminals. The id suffix is never cut.
 */
export function terminalName(identifier: string, id: number | string): string {
  const suffix = `-${id}`;
  const key = identifier.toLowerCase().replace(/[^a-z0-9_-]/g, '-');
  return `${key.slice(0, Math.max(1, 32 - suffix.length))}${suffix}`;
}

/** What a run's terminal is called and the labels it is found by. */
interface TerminalNames {
  name(input: SpawnRunInputBase): string;
  labels(input: SpawnRunInputBase): Record<string, string>;
  /** The labels only this run's terminal has; `key` is what `cleanupRun` gets. */
  find(key: string, runId: number): Record<string, string>;
  /** A failed cleanup is thrown: nothing but another call would end the agent. */
  throwOnFailure?: true;
}

const ticketTerminals: TerminalNames = {
  name: ({ ticket, run }: SpawnRunInput) =>
    terminalName(ticket.identifier, run.id),
  labels: ({ ticket, run }: SpawnRunInput) => ({
    'bakers.branch': ticket.branchName,
    'bakers.run': String(run.id),
    'bakers.ticket': ticket.identifier,
  }),
  find: (branch, runId) => ({
    'bakers.branch': branch,
    'bakers.run': String(runId),
  }),
};

export const threadTerminals: TerminalNames = {
  name: ({ thread }: SpawnThreadInput) =>
    terminalName(`Thread: ${thread.title}`, threadToken(thread.uuid)),
  labels: ({ thread }: SpawnThreadInput) => ({ 'bakers.thread': thread.uuid }),
  find: (thread) => ({ 'bakers.thread': thread }),
  throwOnFailure: true,
};

/** A terminal of `hc ls --json`. */
interface HcTerminal {
  id: string;
  live: boolean;
}

/**
 * `hc ls --json` prints `{hidden_finished, terminals: [{address, name, state}]}`
 * (hc 0.1.18); `address` (`t4`) is unique even among finished terminals.
 */
function parseTerminals(output: string, strict = false): HcTerminal[] {
  const list = (JSON.parse(output) as { terminals?: unknown } | null)
    ?.terminals;
  if (strict) requireRows(list, 'address', 'state');
  if (!Array.isArray(list)) return [];
  return list.flatMap((t) => {
    const r = t as { address?: unknown; state?: unknown } | null;
    return typeof r?.address === 'string' && r.address
      ? [{ id: r.address, live: r.state !== 'finished' }]
      : [];
  });
}

/**
 * Executor hosting each run's agent in a herdr-core terminal (`hc`). The
 * terminal lives in the herdr-core server, so it survives the Herdr app quitting
 * or crashing. It is found again by its `bakers.*` labels.
 * herdr-core has no workspace notion: the worktree comes from the workspace
 * slot, and there is no `openWorkspace`.
 */
export class HerdrCoreExecutor implements BbExecutor {
  readonly id = 'herdr-core';

  constructor(
    private readonly options: HerdrCoreExecutorOptions,
    private readonly hc: HcExec = defaultHc,
    private readonly logger: ConductorLogger = noopLogger,
    private readonly names: TerminalNames = ticketTerminals,
  ) {}

  capabilities(): ExecutorCapabilities {
    return { persistent: true };
  }

  async startRun(input: SpawnRunInputBase): Promise<SpawnedSession> {
    await assertHcVersion(this.hc);
    const name = this.names.name(input);
    let launch: LaunchScript | undefined;
    let started = false;
    try {
      // The run's env travels inside the 0600 launch script, never in argv.
      launch = writeLaunchScript(this.commandFor(input), input.agent);
      // hc's CLI cannot set the start size, its API can: hc's headless default
      // (200x120) rewraps the agent's first draw in any smaller pane.
      await this.terminalRun({
        argv: [process.execPath, RESIZE_FORWARDER, ...launch.argv],
        cwd: input.workspacePath,
        name,
        labels: this.names.labels(input),
        no_parent: true,
        outlive_parent: true,
        size: { cols: 80, rows: 24 },
      });
      started = true;
      await watchLaunch(launch, {
        ...(this.options.launch_watch ?? {}),
        readPane: () => this.hc(['read', name, '--lines', '40']),
      });
      return { sessionRef: name };
    } catch (err) {
      if (launch) rmSync(launch.dir, { recursive: true, force: true });
      if (started) await this.drop(name, true);
      throw err;
    }
  }

  /** No-op: `cleanupRun` ends the program; the transcript is already on disk. */
  async stopRun(_key: string): Promise<void> {}

  /**
   * End and remove the terminals of ONE run, found by its labels; a sibling
   * run's terminal is left alone. Best-effort: a failure is logged, and thrown
   * only for {@link TerminalNames.throwOnFailure}; a missing match is warned about,
   * since it may leave an agent running.
   */
  async cleanupRun(key: string, runId: number): Promise<void> {
    try {
      const terminals = parseTerminals(
        await this.hc([
          'ls',
          '--all',
          ...Object.entries(this.names.find(key, runId)).flatMap(
            ([label, value]) => ['--label', `${label}=${value}`],
          ),
          '--json',
        ]),
        this.names.throwOnFailure,
      );
      if (terminals.length === 0) {
        this.logger.warn(
          { branch: key, runId },
          'no herdr-core terminal found for this run; its agent may still be running',
        );
        return;
      }
      for (const t of terminals)
        await this.drop(t.id, t.live, this.names.throwOnFailure);
    } catch (err) {
      if (this.names.throwOnFailure) throw err;
      this.logger.warn(
        { branch: key, runId, err: String(err) },
        'herdr-core cleanup failed (best-effort)',
      );
    }
  }

  /** A finished terminal stays listed, but its agent is gone. */
  async hasTerminal(thread: string): Promise<boolean> {
    const listed = JSON.parse(
      await this.hc([
        'ls',
        '--all',
        '--label',
        `bakers.thread=${thread}`,
        '--json',
      ]),
    ) as { terminals?: unknown } | null;
    return requireRows(listed?.terminals, 'address', 'state').some(
      (t) => t.state !== 'finished',
    );
  }

  /**
   * One `terminal.run` over `hc connect`, the background start (`run --bg`).
   * hc answers an error with exit 0, so the reply decides.
   */
  private async terminalRun(params: object): Promise<void> {
    const reply = JSON.parse(
      await this.hc(
        ['connect', '--json'],
        `${JSON.stringify({ jsonrpc: '2.0', id: 1, method: 'terminal.run', params })}\n`,
      ),
    ) as { error?: { message?: string; data?: { kind?: string } } };
    if (reply.error) {
      const kind = reply.error.data?.kind ?? 'error';
      throw new Error(
        `hc terminal.run failed (${kind}): ${reply.error.message ?? 'no message'}`,
      );
    }
  }

  /** `hc kill` (when live) then `hc rm`; each step best-effort, a failed kill thrown with `rethrow`. */
  private async drop(
    terminal: string,
    live: boolean,
    rethrow = false,
  ): Promise<void> {
    if (live) {
      await this.hc(['kill', terminal, '--json']).catch((err) => {
        if (rethrow) throw err;
      });
    }
    await this.hc(['rm', terminal, '--json']).catch(() => {});
  }

  private commandFor(input: SpawnRunInputBase): string {
    const env = Object.entries(input.env ?? {}).map(([key, value]) => {
      if (!/^[A-Za-z_][A-Za-z0-9_]*$/.test(key)) {
        throw new Error(
          `invalid environment variable name for herdr-core: ${key}`,
        );
      }
      return `${key}=${shellQuote(value)}`;
    });
    const command = input.command ?? this.options.command ?? 'claude';
    return [...env, command].join(' ');
  }
}

export function herdrCoreExecutor(
  options: HerdrCoreExecutorOptions = {},
): ExecutorPlugin {
  const create =
    (names: TerminalNames) => async (_: unknown, deps: ExecutorDeps) =>
      new HerdrCoreExecutor(
        { ...options, command: options.command ?? 'claude' },
        defaultHc,
        deps.logger,
        names,
      );
  return {
    kind: 'executor',
    id: 'herdr-core',
    requiredModules: [],
    createExecutor: create(ticketTerminals),
    createThreadExecutor: create(threadTerminals),
  };
}

// The class is exported too, so the default export is what lets the config
// resolver pick the factory without an `export:` key.
export default herdrCoreExecutor;
