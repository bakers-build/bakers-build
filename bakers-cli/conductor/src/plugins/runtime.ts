// The `runtime` slot: WHERE an agent process runs. The executor still decides
// in which client the run appears; the runtime rewrites the finished launch
// (for example into `docker run …`) just before `executor.startRun`.

import type { ConductorLogger } from '@bakers-build/core';
import type { ConductorFileConfig } from '../types.js';
import type { AgentRuntimeInfo, BbAgent, RunBind } from './agent.js';
import type { EnvCommand } from './commands.js';
import type { SandboxPreflight } from './sandbox-preflight.js';

/** The run a launch belongs to. */
export interface RuntimeRun {
  uuid: string;
  id: number;
  /** The run's ticket and its worktree; set at `prepareRun` and `wrap`. */
  ticket?: { uuid: string; identifier: string; worktreePath: string };
}

/** The finished launch the conductor would hand to `executor.startRun`. */
export interface RuntimeLaunch extends AgentRuntimeInfo {
  command: string;
  /** The run env, run token included. */
  env: Record<string, string>;
  workspacePath: string;
  run: RuntimeRun;
  /** The run clone's Git directory, mounted as `<workspace>/.git`; absent: the run has no Git. */
  gitDir?: string;
  /** A `shared` clone's parent object store, mounted read-only at its own path. */
  sharedObjects?: string;
  /** The harness id of the chosen agent (`claude`, `codex`, …). */
  harness: string;
  homePath?: string;
  readPaths?: string[];
  writePaths?: string[];
  /** Mounted read-write after the home; each target lies inside `homePath`. */
  bindPaths?: RunBind[];
}

/** The runner log's warning when a runtime blocked `host`: what to change, where. */
export const blockedHostMessage = (host: string) =>
  `Network access to \`${host}\` blocked. Add it to \`.bakers/project.config.js\` under \`runtime.network.allow\` (or \`runtime.network.ignore\` if it is not needed), commit, and restart the runner.`;

/** What a runtime still keeps for one ticket. */
export interface RuntimeLeftover {
  /** The ticket's identifier in any case. */
  identifier: string;
  /** The worktree it was made for, when recorded. */
  worktreePath?: string;
}

export interface BbRuntime {
  id: string;
  /** Allocate a private home before the agent prepares its command and files. */
  prepareRun?(
    run: RuntimeRun,
    agent: AgentRuntimeInfo,
  ): Promise<{ homePath: string; env?: Record<string, string> }>;
  /** Rewrite the launch; a rejection fails the dispatch, never falls back to the host. */
  wrap(
    launch: RuntimeLaunch,
  ): Promise<{ command: string; env: Record<string, string> }>;
  /** Remove what `wrap` left for this run; called after each `cleanupRun`. Throws when something may still run. */
  cleanup(run: RuntimeRun): Promise<void>;
  /**
   * Hosts this runtime refused for the run since its launch, those matching
   * `network.ignore` left out; polled each tick, each one logged once and never failing the run.
   */
  blockedHosts?(run: RuntimeRun): Promise<string[]>;
  /** URL the run uses for the tool server, given the host URL; absent = unchanged. */
  toolsUrl?(hostUrl: string): string;
  /** Extra addresses the tool server also listens on; absent = 127.0.0.1 only. */
  toolServerHosts?(): Promise<string[]>;
  /**
   * Stop what the runtime keeps running for a frozen or moved ticket, and keep
   * its disk for the next run; called once the ticket's runs are over and after
   * `on_freeze`, for every runtime entry. A rejection is retried on the next poll.
   */
  stopTicket?(ticket: {
    uuid: string;
    identifier: string;
    worktreePath: string;
  }): Promise<void>;
  /**
   * Remove what the runtime keeps for a closed ticket, for every runtime entry;
   * called after `after_done` and the commit backup, whatever became of the
   * worktree (`worktreePath` is '' when unknown). A rejection is retried later
   * and reported with its message, so that names what an operator can do.
   */
  removeTicket?(ticket: {
    uuid: string;
    identifier: string;
    worktreePath: string;
  }): Promise<void>;
  /**
   * What this runtime still keeps for tickets, idle ones only; it also removes
   * its own leftovers that belong to no ticket. The conductor removes those of
   * closed tickets with {@link removeTicket}, at start and hourly.
   */
  sweepLeftovers?(): Promise<RuntimeLeftover[]>;
  /**
   * A command tool of the worktree (a hook, `provision_up`, `provision_exec`, a
   * link, an addon command tool), rewritten to run where the run's environment
   * lives. The result runs in `sh -c` on the host with the same positional
   * parameters, so it forwards `"$@"`, and forwards the named env variables by
   * name, never their values. Throws when that environment does not exist yet;
   * absent: every command runs on the host.
   */
  envCommand?: EnvCommand;
}

/** The boundary between the agent and the host. */
export type RuntimeBoundary = 'none' | 'container' | 'microvm';
/** Where the project environment (DDEV, site, Storybook) runs: inside the run's boundary, or on the host. */
export type RuntimeEnvironment = 'run' | 'host';

export interface RuntimeTraits {
  isolates: boolean;
  boundary: RuntimeBoundary;
  environment: RuntimeEnvironment;
}

export interface RuntimePlugin {
  readonly kind: 'runtime';
  readonly id: string;
  /** True when runs are isolated from the host; agent permissions remain unchanged. */
  readonly isolates: boolean;
  /** Absent: `container` when it isolates, else `none`. */
  readonly boundary?: RuntimeBoundary;
  /** Absent: `host`. */
  readonly environment?: RuntimeEnvironment;
  /** Run clones borrow the parent's objects (`git clone --shared`); undefined = the workspace decides. */
  readonly shared?: boolean;
  /**
   * `false`: no value of the runtime's env file (`envs/runtime/.bakers-<alias>.env`) reaches
   * a run, declared or not; the runtime hands credentials over its own way.
   */
  readonly runtimeEnvFile?: false;
  /** Appended to every run's prompt: what a run may or may not do here; `''` or unset adds nothing. */
  readonly prompt?: string;
  readonly requiredModules: string[];
  /** Why this runtime cannot start `agent`, or undefined; asked before a dispatch and by `bakers runner check`. */
  agentFailure?(agent: {
    id: string;
    installCommand?: string;
  }): string | undefined;
  /** Whether runs can start on this machine; `bakers runner check` reports it. */
  preflight?(): Promise<SandboxPreflight>;
  /**
   * RAM a ticket may use on this host while it holds its place, in bytes, and
   * whether a warm-up may run one more such environment; absent: nothing outlives
   * a run. The runner warns when `max_parallel` tickets do not fit the host.
   */
  readonly ticketMemory?: { bytes: number; warm: boolean };
  /** True when the runtime itself checks, before the first launch, that the agent can start inside it. */
  readonly probesAgent?: boolean;
  createRuntime(
    config: ConductorFileConfig,
    deps: {
      logger: ConductorLogger;
      /** The project's `runtime.<alias>.warm` for this entry's alias. */
      warmProfile?: string | undefined;
    },
  ): Promise<BbRuntime>;
}

/** Why `agent` cannot start under `plugin`, or undefined; shared by dispatch and `bakers runner check`. */
export function runtimeAgentFailure(
  plugin: RuntimePlugin,
  agent: Pick<BbAgent, 'id' | 'installCommand' | 'prepareRun'>,
): string | undefined {
  const failure = plugin.agentFailure?.(agent);
  if (failure) return failure;
  // Without it the run starts in an empty private home and cannot sign in.
  if (plugin.isolates && !agent.prepareRun)
    return 'the runtime isolates runs, but the agent has no prepareRun to prepare its login and configuration';
  return undefined;
}

/** A runtime's declared traits, undeclared ones defaulted. */
export function runtimeTraits(plugin: RuntimePlugin): RuntimeTraits {
  return {
    isolates: plugin.isolates,
    boundary: plugin.boundary ?? (plugin.isolates ? 'container' : 'none'),
    environment: plugin.environment ?? 'host',
  };
}

/**
 * The traits of a worktree no dispatch of this process recorded (a restart):
 * an isolating run always has a run clone, which records its runtime alias; a
 * host run never.
 */
export function recordedTraits(
  clone: { runtime?: string } | undefined,
  entries: Readonly<Record<string, RuntimePlugin>>,
): RuntimeTraits {
  if (!clone) return runtimeTraits(hostRuntime);
  const plugin = clone.runtime ? entries[clone.runtime] : undefined;
  return plugin
    ? { ...runtimeTraits(plugin), isolates: true }
    : { isolates: true, boundary: 'container', environment: 'host' };
}

/** The default: runs start on the host exactly as the executor launches them. */
export const hostRuntime: RuntimePlugin = {
  kind: 'runtime',
  id: 'host',
  isolates: false,
  boundary: 'none',
  environment: 'host',
  prompt:
    "Not isolated: touch no file outside the worktree. Install only the project's own dependencies, inside the worktree or its containers.",
  requiredModules: [],
  createRuntime: async () => ({
    id: 'host',
    wrap: async ({ command, env }) => ({ command, env }),
    cleanup: async () => {},
  }),
};
