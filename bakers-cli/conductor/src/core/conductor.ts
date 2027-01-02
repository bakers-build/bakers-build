import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { userInfo } from 'node:os';
import { basename, dirname, join, relative } from 'node:path';
import {
  backupRunClone,
  type ConductorLogger,
  DispatchBlocked,
  type EnvFiles,
  envLayerPaths,
  homeBbDir,
  isDispatchBlocked,
  isValidMachineConnectionUrl,
  killRunProcesses,
  loadRunClone,
  lockedPaths,
  type MachineContext,
  protectedProjectPaths,
  resolveRunEnv,
  saveRunClone,
  shellQuote,
  stemForConfigFile,
  transferIsolatedCommit,
} from '@bakers-build/core';
import { HttpError } from 'dropsh/plugin';
import type { PluginLaunch } from '../plugins/agent.js';
import {
  type BbAgent,
  CONDUCTOR_TOKEN_ENV,
  CONDUCTOR_URL_ENV,
  DEFAULT_ENV_DENY,
  matchesEnvDeny,
  type RunEnvPolicy,
} from '../plugins/agent.js';
import { homeKey, homePath } from '../plugins/agent-home.js';
import { type EnvCommand, runtimeEnv } from '../plugins/commands.js';
import type {
  BbExecutor,
  HookListenerContext,
  HookName,
  HookResult,
  SpawnRunInputBase,
} from '../plugins/executor.js';
import type { ResolvedAgent } from '../plugins/plugins.js';
import type {
  BbRemote,
  ClaimedRun,
  ClaimedThreadRun,
  ConductorRegistration,
  FinalizableRun,
  FrozenTicket,
  KeptWorktree,
  LeftoverTicket,
  OpenThreadRun,
  RunMetrics,
  Thread,
  ThreadPlace,
  ThreadRemote,
  Ticket,
  UncleanTicket,
} from '../plugins/remote.js';
import {
  type BbRuntime,
  blockedHostMessage,
  hostRuntime,
  type RuntimeLeftover,
  type RuntimePlugin,
  type RuntimeRun,
  type RuntimeTraits,
  recordedTraits,
  runtimeAgentFailure,
  runtimeTraits,
} from '../plugins/runtime.js';
import {
  executorFailures,
  runtimeSandboxWarning,
  sandboxFailures,
} from '../plugins/sandbox-preflight.js';
import {
  type SlotCatalog,
  type SlotChoice,
  SlotResolver,
} from '../plugins/slot-catalog.js';
import {
  loadTools,
  type RunTicket,
  type ToolBinding,
} from '../plugins/tools.js';
import type { BbWorkspace, EnsuredWorkspace } from '../plugins/workspace.js';
import { readDaemonState } from '../process/daemon-state.js';
import type { ConductorFileConfig } from '../types.js';
import { ActionQueue } from './action-queue.js';
import { attemptFamily } from './attempt.js';
import { THREAD_BRANCH_PREFIX } from './base-branch.js';
import { measureCodeChanges, storeCodeChanges } from './code-changes.js';
import { HoldNotices } from './hold-notice.js';
import { type HookRunner, shellHookRunner } from './hook-runner.js';
import { memoryWarning } from './host-memory.js';
import { httpErrorDetail, httpErrorText } from './http-error.js';
import { InboxRuntime, runInbox } from './inbox-runtime.js';
import { measureMrChanges, mrChangesRows } from './mr-changes.js';
import type { RunSubject } from './run-subject.js';
import { runStartHooks } from './start-hooks.js';
import { removeThreadCopy, threadCopy } from './thread-copy.js';
import { ThreadSubject } from './thread-subject.js';
import {
  realPath,
  removeThreadWorktree,
  type ThreadWorktreeHost,
  ticketWorktree,
} from './thread-worktree.js';
import {
  bootstrapStateFileOf,
  recordAfterCreateOutcome,
  type TicketHost,
  TicketSubject,
} from './ticket-subject.js';
import { startToolServer, type ToolServer } from './tool-server.js';
import { signalUi } from './ui-signal.js';

function sleep(ms: number, signal?: AbortSignal): Promise<void> {
  return new Promise((resolve) => {
    if (signal?.aborted) {
      resolve();
      return;
    }
    const timer = setTimeout(() => {
      signal?.removeEventListener('abort', onAbort);
      resolve();
    }, ms);
    const onAbort = () => {
      clearTimeout(timer);
      resolve();
    };
    signal?.addEventListener('abort', onAbort, { once: true });
  });
}

/**
 * A run-env key is reserved when it names a conductor-provided core variable:
 * any `BAKERS_*`, `WORKSPACE_ROOT`, or `TICKET_URL`. User `env_vars` may not
 * clobber these — the core vars always win (BB-99). `BB_*` stays reserved: a
 * retired name in the run env would make the agent's `bakers` refuse to start.
 */
function isReservedEnvKey(key: string): boolean {
  return (
    key.startsWith('BAKERS_') ||
    key.startsWith('BB_') ||
    key === 'WORKSPACE_ROOT' ||
    key === 'TICKET_URL'
  );
}

/** The longest wait between claims the server refuses (426). */
const MAX_CLAIM_BACKOFF_MS = 300_000;
/** How long the runner relies on the server telling what changed before it has everything searched. */
const SEARCH_ALL_MS = 60_000;

/** A portable environment variable name. */
const ENV_KEY = /^[A-Za-z_][A-Za-z0-9_]*$/;

/**
 * What a failed listener is logged as: the error's class name, never its
 * message — listener text may carry an env value (BB-599).
 */
function errorKind(err: unknown): string {
  return err instanceof Error ? err.name : typeof err;
}

/**
 * Parse the server-canonicalised effective env_vars (`KEY=value` lines, one per
 * line) into a map. The server already stripped comments/blank/malformed lines,
 * so this is deliberately minimal: split on the first `=`, keep a valid key.
 * Defensive against stray blank lines only — never throws.
 */
function parseEnvLines(text: string): Record<string, string> {
  const out: Record<string, string> = {};
  for (const raw of text.split('\n')) {
    const line = raw.trim();
    if (line === '') {
      continue;
    }
    const eq = line.indexOf('=');
    if (eq <= 0) {
      continue;
    }
    const key = line.slice(0, eq);
    if (!ENV_KEY.test(key)) {
      continue;
    }
    out[key] = line.slice(eq + 1);
  }
  return out;
}

/**
 * Resolve the environment a run executes in (BB-99): parse the ticket's
 * effective env_vars, drop any reserved key (loud warn — key NAME only, never
 * the value), then overlay the conductor's core vars so they always win.
 *
 * Values are potentially secret (e.g. a DB DSN): this function logs key names
 * only, never a value. The returned map is injected into BOTH the agent run env
 * and every workspace hook.
 */
export function mergeTicketEnv(
  effectiveEnvVars: string | undefined,
  core: Record<string, string>,
  logger: ConductorLogger,
  scope: { ticket?: string; policy?: RunEnvPolicy } = {},
): Record<string, string> {
  const policy = scope.policy ?? { drop: true, deny: DEFAULT_ENV_DENY };
  const user = effectiveEnvVars ? parseEnvLines(effectiveEnvVars) : {};
  const clobbered: string[] = [];
  const denied: string[] = [];
  const safe: Record<string, string> = {};
  for (const [key, value] of Object.entries(user)) {
    if (isReservedEnvKey(key)) {
      clobbered.push(key);
      continue;
    }
    if (matchesEnvDeny(key, policy.deny)) {
      denied.push(key);
      if (policy.drop) continue;
    }
    safe[key] = value;
  }
  if (clobbered.length > 0) {
    logger.warn(
      { keys: clobbered },
      'ignored reserved keys in ticket env_vars (core vars win)',
    );
  }
  if (denied.length > 0) {
    logger.warn(
      { ticket: scope.ticket, keys: denied },
      policy.drop
        ? 'dropped denied keys from ticket env_vars (agent run-env policy)'
        : 'passed denied keys from ticket env_vars (agent permissions: yolo)',
    );
  }
  // Core vars overlay last — they can never be overridden.
  return { ...safe, ...core };
}

/** The local user this process runs as; undefined for a UID without a passwd entry. */
function localUser(): string | undefined {
  try {
    return userInfo().username;
  } catch {
    return undefined;
  }
}

/**
 * A conductor's registration payload, built from its config: what the engine
 * heartbeats with, and what `runner start` registers before it spawns one.
 * `conductor_name` is the variant (the config stem, derived through core's
 * own mapping), which the control plane matches a takeover on.
 */
export function registrationOf(
  config: ConductorFileConfig,
  checkoutRoot: string,
): ConductorRegistration {
  const stem = config.config_path
    ? stemForConfigFile(basename(config.config_path))
    : undefined;
  const sshUser = localUser();
  return {
    id: config.conductor_id ?? '',
    ...(config.host_key ? { host_key: config.host_key } : {}),
    project: config.project,
    states: config.states,
    workspace: checkoutRoot,
    label: config.label,
    ...(config.machine_label ? { machine_label: config.machine_label } : {}),
    ...(sshUser ? { ssh_user: sshUser } : {}),
    conductor_name: stem ?? config.variant,
    executor: config.executor.id,
    daemon: readDaemonState(),
  };
}

/** The first wait after a failed teardown attempt; it doubles up to {@link MAX_TEARDOWN_WAIT_MS}. */
const TEARDOWN_WAIT_MS = 60_000;
const MAX_TEARDOWN_WAIT_MS = 3_600_000;
/** A step's failure is warned about this often; the last warning also goes on the run. */
const TEARDOWN_REPORTS = 3;
/** How often the runtimes are asked for leftovers of closed tickets. */
const LEFTOVER_SWEEP_MS = 3_600_000;

/** What the runner did for a frozen ticket. */
interface FrozenRecord {
  identifier: string;
  worktreePath: string;
  /** Its runtimes stopped it; absent in records of runners that stopped nothing. */
  stopped?: boolean;
  /** Unfrozen again, and waiting for its next dispatch. */
  unfrozen?: boolean;
}

/** An unfinished teardown, in memory: a restart starts over and may report again. */
interface Teardown {
  attempts: number;
  /** No attempt before this epoch ms. */
  nextAt: number;
  /** Finished steps; a retry skips them. */
  done: Set<string>;
  /** Failed attempts by step. */
  failed: Map<string, number>;
}

const BACKUP_FAILED =
  'backup of unpushed commits failed, keeping worktree and sandbox';

const runtimeTicket = (
  t: Pick<UncleanTicket, 'ticketUuid' | 'identifier' | 'worktreePath'>,
) => ({
  uuid: t.ticketUuid,
  identifier: t.identifier,
  worktreePath: t.worktreePath,
});

const newTeardown = (): Teardown => ({
  attempts: 0,
  nextAt: 0,
  done: new Set(),
  failed: new Map(),
});

/** Whether the server has not ended the run yet. */
const isActive = ({ state }: Pick<OpenThreadRun, 'state'>) =>
  state === 'claimed' || state === 'running';

const retryLater = (s: Teardown) => {
  s.nextAt =
    Date.now() +
    Math.min(TEARDOWN_WAIT_MS * 2 ** s.attempts, MAX_TEARDOWN_WAIT_MS);
  s.attempts++;
};

/** A started run whose runtime reports blocked hosts, and the hosts already warned about. */
interface BlockWatch {
  runtime: BbRuntime;
  run: RuntimeRun;
  warned: Set<string>;
}

/** What a {@link Conductor} works with, beside its config. */
export interface ConductorDeps {
  remote: BbRemote;
  executor: BbExecutor;
  /** Hosts threads; absent: every thread ends with that reason. */
  threadExecutor?: BbExecutor;
  workspace: BbWorkspace;
  agents: ResolvedAgent[];
  logger: ConductorLogger;
  /** Default: the working directory. */
  checkoutRoot?: string;
  /** Where observed frozen tickets are kept; absent, in memory only. */
  frozenStateFile?: string;
  /** Where the holds shown on tickets are kept; absent, in memory only. */
  holdStateFile?: string;
  /** Default: the shell commands of `config.hooks`. */
  runHook?: HookRunner;
  /** Re-reads machine.config.js per run; absent, `config.tunnel` stays. */
  readMachine?: () => Promise<Partial<MachineContext>>;
  /** Every env file, loaded at start; a run gets its layers (`resolveRunEnv`). */
  envFiles?: EnvFiles;
  /** The `.bakers` folder `envFiles` were loaded from. Default: this user's. */
  envRoot?: string;
}

export class Conductor {
  private uuid: string | null = null;
  /** An address published after registration, until a heartbeat carried it. */
  private pendingConnectionUrl: string | undefined;
  /** The published private network state, until a heartbeat carried it. */
  private pendingVpnJoined: boolean | undefined;
  /** While the server refuses claims (426): the current backoff, else 0. */
  private claimBackoffMs = 0;
  /** No claim before this epoch ms while refused. */
  private claimsRefusedUntil = 0;
  /**
   * Frozen tickets by uuid, kept until their next dispatch here, which runs
   * `on_resume`, or their teardown. Mirrored to `frozenStateFile` when one is
   * given, so a restart neither repeats `on_freeze` nor forgets a stop or an
   * `on_resume`; loaded on the first observation.
   */
  private frozenSeen: Map<string, FrozenRecord> | null = null;
  /** Frozen tickets whose failed stop was already warned about. */
  private readonly failedStops = new Set<string>();
  /** The `max_parallel` last checked against the host's memory. */
  private checkedParallel: number | undefined;

  /** The addons with contract-2 inbox messages this conductor runs. */
  private readonly inboxAddons: InboxRuntime;

  /** The per-item work each tick enqueues. */
  private readonly queue: ActionQueue;

  /** Whether the executor's leftover-workspace sweep has finished this process. */
  private workspaceSweepDone = false;

  /** Unfinished teardowns of closed tickets, by ticket uuid. */
  private readonly teardowns = new Map<string, Teardown>();
  /** Unfinished removals of runtime leftovers, by runtime alias and ticket uuid. */
  private readonly leftovers = new Map<string, Teardown>();
  /** The next leftover sweep, epoch ms; 0: with the first reap. */
  private nextLeftoverSweep = 0;
  /** Runtimes whose last leftover sweep failed, already warned about. */
  private readonly failedSweeps = new Set<string>();

  /** The local MCP server for addon tools; only the serve process runs one. */
  private toolServer: ToolServer | undefined;

  /** Where runs execute, chosen per ticket. */
  private readonly runtimes: SlotCatalog<RuntimePlugin>;

  /** One instance per runtime alias, created on first use. */
  private readonly slots = new SlotResolver();

  /** The runtime alias of each run this process dispatched. */
  private readonly runRuntimes = new Map<string, string>();
  /** Started runs whose runtime reports blocked hosts, by run uuid. */
  private readonly blockWatch = new Map<string, BlockWatch>();
  /**
   * Tickets whose dispatch failed for a reason that cannot heal by itself, by
   * ticket uuid; the server does not claim them until the recheck passes.
   * shortcut: in memory, so a restart costs one more failed run before the hold returns; persist beside the frozen-state file if that matters.
   */
  private readonly heldTickets = new Map<string, DispatchBlocked>();
  /** The number of the last empty claim answer, and the held tickets it left out. */
  private claimNumber: { last: number; held: string } | undefined;
  /** When a claim without a number last found nothing. */
  private searchedAllAt = 0;
  /** The holds shown on their tickets. */
  private readonly holdNotices: HoldNotices;

  /** Serializes git worktree add/remove: parallel ones fight over git locks. */
  private gitLock: Promise<unknown> = Promise.resolve();

  /** The last good machine `tunnel` policy, re-read for each run's env. */
  private tunnel: boolean;

  private readonly config: ConductorFileConfig;
  private readonly remote: BbRemote;
  private readonly executor: BbExecutor;
  private readonly threadExecutor: BbExecutor | undefined;
  /** Thread runs whose terminal was missing at the last check. */
  private readonly terminalMissing = new Set<string>();
  /**
   * Thread runs that failed before a worktree could exist, so one on their branch is someone else's.
   * Never cleared: another cleanup of the same run may be queued already.
   * shortcut: lost on a restart, record it on the server if a branch clash ever happens in practice.
   */
  private readonly threadsWithoutWorktree = new Set<string>();
  /** Tickets whose worktree is being removed: a thread that starts now takes the checkout. */
  private readonly tearingDown = new Set<string>();
  private readonly workspace: BbWorkspace;
  private readonly agents: ResolvedAgent[];
  private readonly logger: ConductorLogger;
  private readonly checkoutRoot: string;
  private readonly frozenStateFile: string | undefined;
  private readonly runHook: HookRunner;
  private readonly readMachine: ConductorDeps['readMachine'];
  private readonly envFiles: EnvFiles;
  private readonly envRoot: string;

  constructor({
    config,
    remote,
    executor,
    threadExecutor,
    workspace,
    agents,
    logger,
    checkoutRoot = process.cwd(),
    frozenStateFile,
    holdStateFile,
    runHook = shellHookRunner(config.hooks, logger, config.commands),
    readMachine,
    envFiles = {},
    envRoot = homeBbDir(),
  }: { config: ConductorFileConfig } & ConductorDeps) {
    this.config = config;
    this.remote = remote;
    this.executor = executor;
    this.threadExecutor = threadExecutor;
    this.workspace = workspace;
    this.agents = agents;
    this.logger = logger;
    this.checkoutRoot = checkoutRoot;
    this.frozenStateFile = frozenStateFile;
    this.holdNotices = new HoldNotices(holdStateFile, logger);
    this.runHook = runHook;
    this.readMachine = readMachine;
    this.envFiles = envFiles;
    this.envRoot = envRoot;
    this.tunnel = config.tunnel === true;
    if (config.runtime_env_probe)
      config.runtime_env_probe.find = (worktreePath) =>
        this.findEnvCommand(worktreePath);
    // A config built without the loader: its one runtime beside the host.
    const runtime = config.runtime;
    this.runtimes = config.catalogs?.runtime ?? {
      slot: 'runtime',
      entries: {
        system: hostRuntime,
        ...(runtime ? { [runtime.id]: runtime } : {}),
      },
      default: runtime?.id ?? 'system',
      routes: {},
      ...(runtime ? { preset: runtime.id } : {}),
      fallback: 'system',
    };
    this.inboxAddons = new InboxRuntime(
      config.inboxAddons ?? [],
      remote,
      logger,
      (ticket) => this.runEnv(ticket, undefined, ticket.state),
      config.tools,
    );
    this.queue = new ActionQueue(logger);
  }

  private serialGit<T>(fn: () => Promise<T>): Promise<T> {
    const result = this.gitLock.then(fn);
    this.gitLock = result.catch(() => {});
    return result;
  }

  /**
   * `conductor_id` is derived by the loader from the machine UUID, project and
   * variant; there is no directory-derived fallback (BB-450 D5).
   */
  get id() {
    const id = this.config.conductor_id;
    if (id === undefined || id.trim() === '') {
      throw new Error('machine.config.js has no machine_id; run bakers init');
    }
    return id;
  }

  /** This machine's id (machine_id), bb_machine.host_key. */
  private get hostKey(): string {
    return this.config.host_key?.trim() ?? '';
  }

  /**
   * Whether this instance is the serve-loop process itself (BB-232).
   *
   * Off by default so that only a caller which genuinely owns the process can
   * report a pid — see {@link claimServeProcess}.
   */
  private ownsServeProcess = false;

  /**
   * Declares that this instance runs *as* the conductor process, so its
   * registrations may carry the process identity a cockpit needs to stop it.
   *
   * Only `cmdStartForeground` calls this. `cmdPoll` and `cmdReap` also build a
   * Conductor and call start() + tick(), then exit; if they reported a pid,
   * every `bakers conductor once` would overwrite the running conductor's pid
   * with its own short-lived one and the next stop would signal a dead — or
   * recycled — process. Making the report opt-in means those two commands
   * cannot do so even by accident.
   */
  claimServeProcess(): void {
    this.ownsServeProcess = true;
  }

  /** This conductor's registration payload, built from config. */
  private registration(): ConductorRegistration {
    // `this.id` throws, naming bakers init, before anything is sent.
    const base = {
      ...registrationOf(this.config, this.checkoutRoot),
      id: this.id,
    };
    // Only the serve process reports its pid; poll and reap must not
    // overwrite the running conductor's.
    return this.ownsServeProcess ? { ...base, last_pid: process.pid } : base;
  }

  /**
   * Starts the tool server when an addon declares tools or the remote serves
   * site tools. Only the serve process calls this; `endpointFile` publishes
   * it to the CLI.
   */
  async startTools(endpointFile?: string): Promise<void> {
    const { siteTools } = this.remote;
    const runtimes = await Promise.all(
      Object.keys(this.runtimes.entries).map((alias) => this.runtimeFor(alias)),
    );
    if ((!this.config.tools && !siteTools) || this.toolServer) return;
    const hosts = [
      ...new Set(
        (
          await Promise.all(runtimes.map((r) => r.toolServerHosts?.() ?? []))
        ).flat(),
      ),
    ];
    const registry = this.config.tools ?? (await loadTools([]));
    // Runs closed while no server ran (`runner once`, a crash) lose their grant here.
    const openRuns = await Promise.all([
      this.remote.fetchActiveRuns(this.id),
      this.remote.threads?.openRuns(this.id) ?? [],
    ]).then(
      (runs) => runs.flat().map((r) => r.runUuid),
      (err: unknown) => {
        this.logger.warn(
          { err: String(err) },
          'active runs unreadable, keeping every persisted run grant',
        );
        return undefined;
      },
    );
    this.toolServer = await startToolServer({
      registry,
      workspaceRoot: this.checkoutRoot,
      logger: this.logger,
      ...(endpointFile ? { endpointFile } : {}),
      ...(openRuns ? { openRuns } : {}),
      ...(siteTools ? { siteTools } : {}),
      ...(hosts.length > 0 ? { hosts } : {}),
      onSiteWrite: (b) => this.signalUi(b.worktreePath),
      readTicket: async ({ uuid, identifier }) => {
        // An operator call names its ticket by identifier only.
        const id =
          uuid ??
          (
            await this.remote.resolveTicketByIdentifier(
              this.config.project,
              identifier,
            )
          )?.uuid;
        if (!id) throw new Error(`ticket ${identifier} not found`);
        return this.remote.getTicket(id);
      },
      codeChanges: (ticket, worktreePath) =>
        this.recordCodeChanges(ticket, worktreePath),
    });
    this.logger.info(
      { conductorId: this.config.conductor_id, url: this.toolServer.url },
      'tool server started',
    );
  }

  private runtimeFor(alias: string): Promise<BbRuntime> {
    // Threads run on the host, also where tickets may not.
    const plugin =
      this.runtimes.entries[alias] ??
      (alias === 'system' ? hostRuntime : undefined);
    if (!plugin)
      return Promise.reject(new Error(`runtime alias '${alias}' is unknown`));
    return this.slots.instance('runtime', alias, () =>
      plugin.createRuntime(this.config, {
        logger: this.logger,
        warmProfile: this.config.warm?.[alias],
      }),
    );
  }

  /**
   * The runtime of a worktree this process has not dispatched (a restart): the
   * one its run clone records, else the catalog runtime whose `envCommand`
   * knows it; kept for the next call. `null` when that runtime (unrecorded:
   * every runtime) has no `envCommand`, so commands run on the host;
   * `undefined` when it is unknown or has no environment for the worktree, so
   * an isolating worktree's command refuses.
   */
  async findEnvCommand(
    worktreePath: string,
  ): Promise<EnvCommand | null | undefined> {
    const recorded = loadRunClone(worktreePath)?.runtime;
    let placing = false;
    for (const alias of recorded
      ? [recorded]
      : Object.keys(this.runtimes.entries)) {
      const runtime = await this.runtimeFor(alias).catch(() => undefined);
      if (recorded && runtime && !runtime.envCommand) {
        this.config.runtime_env_command?.set(worktreePath, null);
        return null;
      }
      if (!runtime?.envCommand) continue;
      placing = true;
      try {
        // Throws while the runtime has no environment for this worktree.
        await runtime.envCommand(worktreePath, 'true', []);
      } catch {
        continue;
      }
      const found = runtime.envCommand.bind(runtime);
      this.config.runtime_env_command?.set(worktreePath, found);
      return found;
    }
    return placing || recorded ? undefined : null;
  }

  /** The run's runtime entry; the default for a run this process did not dispatch. */
  private runtimePlugin(runUuid?: string): RuntimePlugin {
    const alias =
      (runUuid && this.runRuntimes.get(runUuid)) || this.runtimes.default;
    return this.runtimes.entries[alias] ?? hostRuntime;
  }

  /** The worktree-relative paths the run mounts read-only: its own runtime's `locked`, `.bakers` first on a host runtime. */
  private lockedOf(runUuid: string): string[] {
    const alias = this.runRuntimes.get(runUuid) || this.runtimes.default;
    return lockedPaths(
      this.runtimePlugin(runUuid),
      this.config.locked?.[alias] ?? [],
    );
  }

  /**
   * The run's runtime traits. A run this process did not dispatch (before a
   * restart) is read from its worktree's run clone.
   */
  private runTraits(runUuid?: string, worktreePath?: string): RuntimeTraits {
    if (worktreePath && !(runUuid && this.runRuntimes.has(runUuid)))
      return recordedTraits(loadRunClone(worktreePath), this.runtimes.entries);
    return runtimeTraits(this.runtimePlugin(runUuid));
  }

  /**
   * Best-effort, like the tab close: logged, never thrown. A run of unknown
   * runtime (dispatched before a restart) is cleaned in every entry.
   */
  private async cleanupRuntime(runUuid: string, runId: number): Promise<void> {
    const known = this.runRuntimes.get(runUuid);
    for (const alias of known ? [known] : Object.keys(this.runtimes.entries)) {
      try {
        await (await this.runtimeFor(alias)).cleanup({
          uuid: runUuid,
          id: runId,
        });
      } catch (err) {
        this.logger.warn(
          { run: runUuid, runtime: alias, err: String(err) },
          'runtime cleanup failed',
        );
      }
    }
  }

  /** Tell an open `bakers ui` in the checkout (and the run's worktree) to reload. */
  private signalUi(worktree?: string): void {
    signalUi(this.checkoutRoot);
    // A run clone keeps its own exclude; the host runs no Git in its workspace.
    if (worktree) signalUi(worktree, !loadRunClone(worktree));
  }

  async stopTools(): Promise<void> {
    // Server first, so no new provision_up starts a run after the stop.
    await this.toolServer?.stop();
    await this.config.commands?.stop();
    await this.remote.siteTools?.close();
    this.toolServer = undefined;
  }

  /** A fresh token for this run's worktree; a re-dispatch replaces the old one. */
  private issueRunTools(
    runUuid: string,
    binding: ToolBinding,
  ): { url: string; token: string } | undefined {
    if (!this.toolServer) return undefined;
    const token = this.toolServer.issueRunToken(runUuid, binding);
    return { url: this.toolServer.url, token };
  }

  /** Never throws: a failed state write leaves the grant on disk, and the next start prunes it. */
  private revokeRunTools(runUuid: string): void {
    try {
      this.toolServer?.revokeRunToken(runUuid);
    } catch (err) {
      this.logger.warn(
        { run: runUuid, err: String(err) },
        'run tool revoke failed',
      );
    }
  }

  /** `RunnerContext.publishConnectionUrl`: warnings never quote the address. */
  publishConnectionUrl(url: string): void {
    if (this.config.connection_url !== undefined) return;
    if (!isValidMachineConnectionUrl(url)) {
      this.logger.warn(
        { conductorId: this.id },
        'an addon published an invalid connection URL; ignored',
      );
      return;
    }
    this.pendingConnectionUrl = url;
  }

  /** `RunnerContext.publishVpnJoined`: `connection_url: null` hides every address. */
  publishVpnJoined(joined: boolean): void {
    this.pendingVpnJoined = joined && this.config.connection_url !== null;
  }

  /** The tick's heartbeat, with what was published until the server took it, or refused the address. */
  private async heartbeat(count: number): Promise<void> {
    const send = (extra: Partial<ConductorRegistration> = {}) =>
      this.remote.heartbeat(
        { ...this.registration(), ...extra },
        count,
        this.config.lease_seconds,
      );
    const url = this.pendingConnectionUrl;
    const joined = this.pendingVpnJoined;
    const vpn = joined === undefined ? {} : { vpn_joined: joined };
    try {
      await send(url === undefined ? vpn : { connection_url: url, ...vpn });
    } catch (err) {
      if (
        url === undefined ||
        !(err instanceof HttpError) ||
        err.status !== 422
      )
        throw err;
      this.logger.warn(
        { conductorId: this.id },
        'the server refused the connection URL; heartbeat repeated without it',
      );
      await send(vpn);
    }
    // Unless a newer one was published meanwhile.
    if (this.pendingConnectionUrl === url)
      this.pendingConnectionUrl = undefined;
    if (this.pendingVpnJoined === joined) this.pendingVpnJoined = undefined;
  }

  async start() {
    const registration = this.registration();
    const { vpnSession } = this.remote;
    const machine = this.ownsServeProcess
      ? await runStartHooks(
          this.config.hookListeners ?? [],
          {
            ...(registration.host_key !== undefined
              ? { host_key: registration.host_key }
              : {}),
            ...(registration.machine_label !== undefined
              ? { machine_label: registration.machine_label }
              : {}),
            ...(this.config.connection_url !== undefined
              ? { connection_url: this.config.connection_url }
              : {}),
          },
          {
            id: registration.id,
            project: registration.project,
            variant: registration.conductor_name ?? this.config.variant,
            ...(vpnSession
              ? {
                  vpn: {
                    session: () =>
                      vpnSession.call(this.remote, registration.id),
                  },
                }
              : {}),
          },
          (reason) => this.logger.warn({ conductorId: this.id }, reason),
        )
      : {};
    try {
      this.uuid = await this.remote.registerConductor({
        ...registration,
        ...machine,
      });
    } catch (err) {
      if (typeof machine.connection_url !== 'string') throw err;
      // A server that refuses the address must not stop the start; without
      // the field the stored address stays unchanged.
      // Value-free: the error may quote the address.
      this.logger.warn(
        { conductorId: this.id },
        'registration failed with the connection URL; retrying without it',
      );
      const rest = { ...machine };
      delete rest.connection_url;
      this.uuid = await this.remote.registerConductor({
        ...registration,
        ...rest,
      });
    }
    this.logger.info(
      { conductorId: this.id, uuid: this.uuid, project: this.config.project },
      'runner started',
    );
    try {
      await this.inboxAddons.register(this.id);
    } catch (err) {
      // Without addons nothing depends on it (and an older server has no
      // registration resource); with addons the tick retries it.
      const log = this.inboxAddons.empty ? this.logger.warn : this.logger.error;
      log.call(
        this.logger,
        { conductorId: this.id, err: String(err) },
        'addon registration failed',
      );
    }
    const warning = runtimeSandboxWarning(this.config.runtime);
    if (warning) this.logger.warn({ conductorId: this.id }, warning);
    if (Object.keys(this.runtimes.entries).join() === 'system')
      this.logger.info(
        { conductorId: this.id },
        'no runtime configured; runs start on the host (system)',
      );
    for (const [alias, plugin] of Object.entries(this.runtimes.entries)) {
      if (plugin.runtimeEnvFile !== false) continue;
      const [, file] = envLayerPaths(
        { project: '', runtime: alias, harness: '', alias: '' },
        this.envRoot,
      );
      if (!file) continue;
      const model = new Set(
        this.agents.flatMap((a) => Object.keys(a.agent.modelApi?.auth ?? {})),
      );
      const names = Object.keys(this.envFiles[file] ?? {})
        .filter((name) => !model.has(name))
        .sort();
      if (names.length)
        this.logger.warn(
          { conductorId: this.id },
          `${file}: ignored ${names.join(', ')} under runtime ${alias}; configure them as secrets of the runtime addon`,
        );
    }
    for (const line of [
      ...(await sandboxFailures(this.agents)),
      ...(await executorFailures(this.config.executor)),
    ]) {
      this.logger.error({ conductorId: this.id }, line);
    }
  }

  /**
   * The server refuses claims from this CLI version (426): say so once with
   * its remedy, then retry claims at a doubling interval up to five minutes.
   */
  private refuseClaims(err: HttpError): void {
    if (this.claimBackoffMs) {
      this.claimBackoffMs = Math.min(
        this.claimBackoffMs * 2,
        MAX_CLAIM_BACKOFF_MS,
      );
      this.logger.debug(
        {
          conductorId: this.id,
          status: err.status,
          backoffMs: this.claimBackoffMs,
        },
        'claims still refused',
      );
    } else {
      this.claimBackoffMs = this.config.poll_interval_ms * 2;
      this.logger.error(
        { conductorId: this.id, status: err.status },
        `claims refused by the server: ${httpErrorDetail(err)}`,
      );
    }
    this.claimsRefusedUntil = Date.now() + this.claimBackoffMs;
  }

  /** One tick that also waits for its actions: `bakers conductor once`, tests. */
  async tick(): Promise<void> {
    await this.produce();
    await this.queue.drain();
  }

  /** A failing list query must not stop the other steps or the claims. */
  private async step(name: string, fn: () => Promise<void>): Promise<void> {
    try {
      await fn();
    } catch (err) {
      this.logger.warn(
        { conductorId: this.id, err: httpErrorText(err) },
        `${name} query failed`,
      );
    }
  }

  /**
   * The tick body: heartbeat, the list queries and the claim loop. Every
   * per-item job becomes an action on the queue, so no slow item can delay
   * the heartbeat or the claims.
   */
  async produce(): Promise<void> {
    if (!this.uuid) throw new Error('not started');
    let count = await this.remote.activeRunCount(this.id);
    // A heartbeat is the server-side self-heal: it upserts by conductor_id (so
    // it never 404s and recreates a vanished registration) and refreshes the
    // lease — no client-side re-register, no separate status read. It also
    // recomputes bb_machine.current_load, the runs the machine reports.
    await this.heartbeat(count);
    const capacity = await this.remote.machineCapacity(this.hostKey);
    // Without a readable machine row, claim nothing this tick and retry on the next.
    if (!capacity) {
      this.logger.warn(
        { conductorId: this.id },
        'machine budget unreadable; claiming nothing this tick',
      );
    }
    this.logger.info(
      {
        conductorId: this.id,
        active: count,
        ticketsTaken: capacity?.ticketsTaken,
        capacity: capacity?.maxParallel,
      },
      'runner tick',
    );
    if (capacity) this.warnMemory(capacity.maxParallel);
    // A hung action blocks only its ticket's lane; make it visible.
    this.queue.warnOverdue(this.config.lease_seconds * 1000);
    this.enqueueBlockedHostChecks();
    await this.step('finalize', () => this.enqueueFinalize());
    await this.step('threads', () => this.enqueueThreads());
    await this.step('reap', () => this.enqueueReap());
    await this.step('freeze', () => this.observeFreezes());
    await runInbox(
      this.remote,
      this.inboxAddons,
      this.id,
      this.logger,
      this.queue,
    );
    // A run that cannot start its sandbox or executor would only fail and count
    // against the retry cap; claim nothing until both can start.
    const unavailable = capacity
      ? [
          ...(await sandboxFailures(this.agents)),
          ...(await executorFailures(this.config.executor)),
        ]
      : [];
    for (const line of unavailable) {
      this.logger.warn({ conductorId: this.id }, `claims withheld: ${line}`);
    }
    await this.releaseHeals();
    let claimed = 0;
    // A refusal backs off silently: counted as withheld, so no idle line.
    let withheld =
      unavailable.length > 0 || Date.now() < this.claimsRefusedUntil;
    // The server decides on the machine's places: a full machine still gets the
    // next runs of the tickets it has. Ask until nothing is left or it refuses.
    while (capacity && !withheld) {
      let run: Awaited<ReturnType<BbRemote['claimNext']>>;
      // Not the time of day, which can be set back.
      const askedAt = performance.now();
      const held = [...this.heldTickets.keys()].join();
      // A released ticket has not changed, and once a minute everything is
      // searched for what the server's log cannot tell.
      const last =
        this.claimNumber?.held === held &&
        askedAt - this.searchedAllAt < SEARCH_ALL_MS
          ? this.claimNumber.last
          : undefined;
      try {
        run = await this.remote.claimNext({
          leaseSeconds: this.config.lease_seconds,
          conductorId: this.id,
          ...(this.heldTickets.size
            ? { excludeTickets: [...this.heldTickets.keys()] }
            : {}),
          ...(this.remote.threads
            ? {
                acceptsThreads: true,
                acceptsThreadLabels: true,
                acceptsThreadResume: true,
                acceptsThreadContext: true,
              }
            : {}),
          ...(last === undefined ? {} : { last }),
        });
      } catch (err) {
        if (!(err instanceof HttpError) || err.status !== 426) throw err;
        this.refuseClaims(err);
        withheld = true;
        break;
      }
      if (this.claimBackoffMs) {
        this.claimBackoffMs = 0;
        this.claimsRefusedUntil = 0;
        this.logger.info({ conductorId: this.id }, 'claims accepted again');
      }
      if (!run || 'last' in run) {
        this.claimNumber = run ? { last: run.last, held } : undefined;
        if (last === undefined) this.searchedAllAt = askedAt;
        break;
      }
      if ('reason' in run) {
        withheld = true;
        this.logger.info(
          { conductorId: this.id, ...run },
          'claim withheld: machine at capacity',
        );
        break;
      }
      const subject = this.subjectOf(run);
      this.logger.info(
        {
          conductorId: this.id,
          run: run.runUuid,
          [subject.kind]: subject.key,
        },
        'claimed run',
      );
      this.signalUi();
      this.queue.enqueue({
        key: `dispatch:${run.runUuid}`,
        lane: subject.key,
        run: () => this.dispatchOrFail(subject),
      });
      // A thread takes no place, so it is no load either.
      if ('ticketUuid' in run) count += 1;
      claimed += 1;
    }
    if (claimed > 0) {
      // The machine row shows this tick's claims at once, not after the next poll.
      await this.remote.heartbeat(
        this.registration(),
        count,
        this.config.lease_seconds,
      );
    }
    if (claimed === 0 && !withheld) {
      this.logger.info(
        {
          conductorId: this.id,
          active: count,
        },
        'idle, nothing to claim',
      );
    }
  }

  /** Warns when `max_parallel` tickets may need more RAM than the host has; at start and per changed value. */
  private warnMemory(maxParallel: number): void {
    if (this.checkedParallel === maxParallel) return;
    this.checkedParallel = maxParallel;
    const warning = memoryWarning(
      Object.values(this.runtimes.entries),
      maxParallel,
    );
    if (warning) this.logger.warn({ conductorId: this.id }, warning);
  }

  /**
   * One-shot finalisation: for each of this conductor's runs that is state in
   * (done, cancelled) but not yet closed, read the agent transcript from its
   * worktree and write it as the final log, then mark the run closed. Keyed off
   * the durable terminal-state query — no in-memory state, so a restarted
   * conductor still finalises any unclosed run on its next tick.
   */
  private async enqueueFinalize(): Promise<void> {
    const runs = await this.remote.fetchFinalizableRuns(this.id);
    for (const r of runs) {
      this.queue.enqueue({
        key: `finalize:${r.runUuid}`,
        lane: r.ticketUuid || r.runUuid,
        run: () => this.finalizeOne(r),
      });
    }
  }

  /**
   * Threads that ended while their agent may still be open, which needs no state
   * of this process, and running ones whose terminal may be gone.
   */
  private async enqueueThreads(): Promise<void> {
    const { threads } = this.remote;
    if (!threads) return;
    for (const r of await threads.openRuns(this.id)) {
      // Its terminal may still be opening.
      if (r.state === 'claimed') continue;
      if (r.state === 'running') {
        this.queue.enqueue({
          key: `terminal:${r.runUuid}`,
          lane: r.threadUuid,
          run: () => this.checkTerminal(threads, r),
        });
        continue;
      }
      this.terminalMissing.delete(r.runUuid);
      this.queue.enqueue({
        key: `finalize:${r.runUuid}`,
        lane: r.threadUuid,
        run: () => this.finalizeThread(threads, r),
      });
    }
  }

  /** Ends a running thread whose terminal is missing twice in a row: a client may be restarting. */
  private async checkTerminal(
    threads: ThreadRemote,
    run: OpenThreadRun,
  ): Promise<void> {
    const { runUuid, threadUuid } = run;
    let found: boolean | undefined;
    try {
      found = await this.threadExecutor?.hasTerminal?.(threadUuid);
    } catch (err) {
      this.terminalMissing.delete(runUuid);
      this.logger.warn(
        { run: runUuid, thread: threadUuid, err: String(err) },
        'thread terminal check failed; the thread stays running',
      );
      return;
    }
    if (found !== false) this.terminalMissing.delete(runUuid);
    else if (!this.terminalMissing.has(runUuid))
      this.terminalMissing.add(runUuid);
    else await this.finalizeThread(threads, run, 'its terminal is gone');
  }

  /**
   * Ends a thread whose start failed. It shows its reason at once, unless that
   * cannot be written; the ticks after this one go on until its run is closed.
   */
  private async failThread(
    threads: ThreadRemote,
    { run: { runUuid, runId, threadUuid }, mayHaveWorktree }: ThreadSubject,
    reason: string,
  ): Promise<void> {
    if (!mayHaveWorktree) this.threadsWithoutWorktree.add(runUuid);
    let run: OpenThreadRun = { runUuid, runId, threadUuid, state: 'claimed' };
    try {
      // Read again: its owner may have ended it meanwhile, which is no failure.
      // Unread, the reason is still written: the server refuses it for an ended run.
      const open = await threads.openRuns(this.id).catch(() => []);
      run = open.find((r) => r.runUuid === runUuid) ?? run;
      if (isActive(run)) {
        await threads.markFailed(runUuid, reason);
        run = { ...run, state: 'failed' };
        this.signalUi();
      }
    } catch (err) {
      this.logger.warn(
        { run: runUuid, thread: threadUuid, err: String(err) },
        'markFailed failed',
      );
    }
    await this.finalizeThread(threads, run);
  }

  /**
   * Ends what the thread left on this machine, then closes its run; a failure is
   * retried next tick. `reason` is why a thread that still runs has to end;
   * without one, a run that has not ended on the server stays open there.
   */
  private async finalizeThread(
    threads: ThreadRemote,
    { runUuid, runId, threadUuid, state, worktreePath }: OpenThreadRun,
    reason?: string,
  ): Promise<void> {
    // Known without this process having started it: no other runtime has to be asked.
    const { path } = threadCopy(threadUuid);
    this.runRuntimes.set(
      runUuid,
      loadRunClone(path)?.runtime ?? this.runRuntimes.get(runUuid) ?? 'system',
    );
    try {
      const closed = await this.closeRunTab(
        this.threadExecutor,
        threadUuid,
        runUuid,
        runId,
        reason !== undefined,
      );
      // A client that fails now may still hold the agent, which then keeps its tools.
      if (closed || !reason) this.revokeRunTools(runUuid);
      // No worktree reap follows for a thread: only its open run brings the next try.
      if (!closed) return;
      // Before anything of the thread is read: an unreadable one must not keep its copy.
      await this.removeCopy({ runUuid, runId, threadUuid });
      let kept: KeptWorktree | undefined;
      // Before the run closes: a ticket on this branch may start right after.
      if (
        !this.threadsWithoutWorktree.has(runUuid) &&
        worktreePath !== this.checkoutRoot &&
        worktreePath !== path
      ) {
        const { branchName } = await threads.placeOf(threadUuid);
        // Without one it stood in its ticket's worktree, which stays as it is.
        // A resume records the path before it makes a worktree, so without a path
        // it is a kept one whose agent never ran, or one of someone else.
        if (
          branchName &&
          (worktreePath ||
            !(await threads.earlierRuns(threadUuid, runUuid)).length)
        ) {
          kept = await this.serialGit(() =>
            removeThreadWorktree(
              this.threadWorktrees(),
              branchName,
              worktreePath,
            ),
          );
          if (worktreePath) {
            this.config.runtime_isolation?.delete(worktreePath);
            this.config.runtime_env_command?.delete(worktreePath);
          }
        }
      }
      if (reason !== undefined) {
        // Read again: its owner may have ended it meanwhile, which is no failure.
        const stillRuns = (await threads.openRuns(this.id)).some(
          (r) => r.runUuid === runUuid && r.state === 'running',
        );
        if (stillRuns) await threads.markFailed(runUuid, reason);
      } else if (isActive({ state })) return;
      await threads.closeRun(runUuid, kept);
      this.terminalMissing.delete(runUuid);
      this.runRuntimes.delete(runUuid);
      this.signalUi();
      this.logger.info(
        {
          run: runUuid,
          thread: threadUuid,
          state,
          ...(reason ? { reason } : {}),
        },
        'thread ended',
      );
    } catch (err) {
      this.logger.warn(
        { run: runUuid, thread: threadUuid, err: String(err) },
        'thread end failed',
      );
    }
  }

  /** Removes the sandbox and the copy of a thread that has them; throws while either is still there. */
  private async removeCopy(
    r: Pick<OpenThreadRun, 'runUuid' | 'runId' | 'threadUuid'>,
  ): Promise<void> {
    const { id, path } = threadCopy(r.threadUuid);
    const alias = loadRunClone(path)?.runtime;
    if (alias) {
      const runtime = await this.runtimeFor(alias);
      // Again, because closing the terminal only logs a failure of it.
      await runtime.cleanup({ uuid: r.runUuid, id: r.runId });
      await runtime.removeTicket?.({
        uuid: r.threadUuid,
        identifier: id,
        worktreePath: path,
      });
    }
    this.config.runtime_isolation?.delete(path);
    this.config.runtime_env_command?.delete(path);
    removeThreadCopy(r.threadUuid);
  }

  /** One blocked-host check per watched run; its own lane, so a running agent never delays it. */
  private enqueueBlockedHostChecks(): void {
    for (const [uuid, watched] of this.blockWatch) {
      if (!this.runRuntimes.has(uuid)) {
        this.blockWatch.delete(uuid);
        continue;
      }
      this.queue.enqueue({
        key: `blocked:${uuid}`,
        lane: `blocked:${uuid}`,
        run: () => this.warnBlocked(uuid, watched),
      });
    }
  }

  /** Warns once per blocked host; the run goes on. */
  private async warnBlocked(uuid: string, watched: BlockWatch): Promise<void> {
    let hosts: string[];
    try {
      hosts = (await watched.runtime.blockedHosts?.(watched.run)) ?? [];
    } catch (err) {
      this.logger.warn(
        { run: uuid, err: String(err) },
        'blocked-host check failed',
      );
      return;
    }
    for (const host of hosts) {
      if (watched.warned.has(host)) continue;
      watched.warned.add(host);
      this.logger.warn({ run: uuid, host }, blockedHostMessage(host));
    }
  }

  /** Finalises one run; a failure is logged and retried next tick. */
  private async finalizeOne(r: FinalizableRun): Promise<void> {
    try {
      // Signal the agent to stop before capturing its log. Best-effort and
      // gated on the persistent capability (only hosted executors have a live
      // agent). For herdr this is a no-op
      // (the tab-close in closeRunTab kills the PTY); a stop failure must
      // never block finalisation.
      const branch = this.executor.capabilities().persistent
        ? await this.remote.getRunTicketBranchName(r.runUuid)
        : '';
      if (branch) {
        try {
          await this.executor.stopRun(branch);
        } catch (err) {
          this.logger.warn(
            { run: r.runUuid, err: String(err) },
            'agent stop failed',
          );
        }
      }
      // BB-599: a failed capture must not skip the worker and sidecar
      // cleanup below, so it is held and re-thrown before the close write —
      // the run then stays unclosed and the next tick retries all of it.
      let captured: { log: string; metrics: RunMetrics } | undefined;
      let captureError: unknown;
      try {
        captured = await this.captureRun(r);
      } catch (err) {
        captureError = err;
      }
      // The transcript is captured, so killing the PTY is safe (BB-171).
      if (branch)
        await this.closeRunTab(this.executor, branch, r.runUuid, r.runId);
      await this.transferRunCommits(r.worktreePath, r.runUuid);
      // BB-599: `after_run` fires at run end — after the worker is gone,
      // before the durable close. A failed close write repeats it next tick,
      // which is why listeners must be idempotent.
      await this.runFinalizeHook(r);
      if (!captured) throw captureError;
      // The server's policy decides first (missing means no), and the local
      // `capture_logs` opt-out can only narrow it. `finalizeRun()` spreads
      // `...(log ? { log } : {})`, so an empty string omits the attribute
      // from the PATCH entirely; the server re-checks its policy anyway.
      const uploadedLog =
        r.runLogStorageAllowed === true && (this.config.capture_logs ?? true)
          ? captured.log
          : '';
      // Revoke before the durable close: a crash between the two must not leave a closed run's grant.
      this.revokeRunTools(r.runUuid);
      await this.remote.finalizeRun(r.runUuid, uploadedLog, captured.metrics);
      this.runRuntimes.delete(r.runUuid);
      if (r.worktreePath) {
        this.config.runtime_isolation?.delete(r.worktreePath);
      }
      this.signalUi(r.worktreePath);
      this.logger.info(
        { run: r.runUuid, state: r.state, footprint: captured.metrics },
        'run finalised',
      );
    } catch (err) {
      this.logger.warn(
        { run: r.runUuid, err: String(err) },
        'run finalise failed',
      );
    }
  }

  /**
   * Bring an isolated run's commits to the ticket branch in the parent
   * repository. Best-effort: a refused transfer is logged and leaves the run's
   * Git directory in place until the next run of the ticket starts.
   */
  private async transferRunCommits(
    worktreePath: string | undefined,
    runUuid: string,
  ): Promise<void> {
    const clone = worktreePath ? loadRunClone(worktreePath) : undefined;
    if (!clone) return;
    try {
      await this.serialGit(async () => {
        const tip = transferIsolatedCommit(clone);
        saveRunClone({ ...clone, expected: tip });
      });
    } catch (err) {
      this.logger.warn(
        { run: runUuid, branch: clone.branch, err: String(err) },
        'run commits not transferred to the ticket branch',
      );
    }
  }

  /** Read the run's transcript and parse its footprint for the close write. */
  private async captureRun(
    r: FinalizableRun,
  ): Promise<{ log: string; metrics: RunMetrics }> {
    // Route to the agent that actually ran (BB-144): the persisted
    // run.agent id, falling back to the first candidate for a run written
    // before the field existed (empty id).
    const resolved =
      this.agents.find((a) => a.id === r.agent) ?? this.agents[0];
    if (!resolved) {
      throw new Error('no agent candidates configured for finalize');
    }
    // Scoped to this run's own identity (BB-473): the run's UUID as a
    // session id, its deterministic attempt family (review round 4,
    // Critical 2) so a re-dispatch resolves by WHICH attempt rather than
    // by a time window a sibling session could still beat, plus its
    // recorded start as a lower-bound tie-breaker for agents with no
    // session mechanism at all — so a foreign transcript left behind by
    // a resumed/re-dispatched/reused worktree can never be finalised
    // here.
    const log = r.worktreePath
      ? await resolved.agent.getRunLog(r.worktreePath, {
          sessionId: r.runUuid,
          attemptFamily: attemptFamily(r.runUuid),
          ...(r.startedAt ? { startedAt: r.startedAt } : {}),
        })
      : '';
    // Footprint (BB-132): the agent parses its own transcript for the
    // effort metrics AND its wall-clock duration_s (from the transcript's
    // first→last timestamps — BB-151). Deriving duration from the log
    // keeps it a single source with one format, avoiding the earlier
    // `started_at` re-read that mis-parsed the JSON:API ISO string to 0.
    // The conductor owns the run, so this write always lands (the agent
    // session could not).
    const parsed = resolved.agent.parseFootprint(log);
    // Runtime provenance beside the footprint: the harness that drove the
    // session, the model that actually ran, and the exact model id the
    // transcript records. All three ride the SAME close PATCH — no extra
    // write path, so the conductor-owner field access that already covers
    // the metrics covers these too.
    //
    // `model` and `model_version` each prefer an explicit configured pin
    // (`resolved.model` / `resolved.modelVersion`) when one is set — a
    // human's own answer beats a guess. Absent a pin, each falls back to
    // the raw, unmodified model id the transcript names (`parsed.model`)
    // rather than staying empty: that is the real model that ran, not a
    // fabricated placeholder. No per-harness splitting or abbreviation
    // happens on either source, which is what keeps the columns
    // comparable across harnesses. Each key is spread conditionally: an
    // unresolved value sends no key at all.
    const metrics: RunMetrics = {
      tokens: parsed.tokens,
      duration_s: parsed.duration_s,
      agent_turns: parsed.agent_turns,
      tool_calls: parsed.tool_calls,
      user_prompts: parsed.user_prompts,
      user_prompt_words: parsed.user_prompt_words,
      active_s: parsed.active_s,
      harness: resolved.id,
      ...(resolved.model !== undefined
        ? { model: resolved.model }
        : parsed.model !== undefined
          ? { model: parsed.model }
          : {}),
      ...(resolved.modelVersion !== undefined
        ? { model_version: resolved.modelVersion }
        : parsed.model !== undefined
          ? { model_version: parsed.model }
          : {}),
    };
    return { log, metrics };
  }

  /**
   * Close one run's tab. Run-scoped (BB-183): only the `#<runId>` tab, never
   * a sibling run's. Best-effort: a close failure never mislabels the run as
   * "finalise failed" or replaces a dispatch error; it is logged and returned
   * as `false`. With `keepOnFailure` it also leaves the run's processes alive.
   */
  private async closeRunTab(
    executor: BbExecutor | undefined,
    key: string,
    runUuid: string,
    runId: number,
    keepOnFailure = false,
  ): Promise<boolean> {
    let closed = true;
    try {
      await executor?.cleanupRun(key, runId);
    } catch (err) {
      closed = false;
      this.logger.warn(
        { run: runUuid, err: String(err) },
        'run tab cleanup failed',
      );
      if (keepOnFailure) return false;
    }
    await this.cleanupRuntime(runUuid, runId);
    // Background commands and their sandboxes outlive the closed PTY.
    try {
      const { pids } = await killRunProcesses(runUuid);
      if (pids.length > 0) {
        this.logger.info(
          { run: runUuid, pids },
          'ended leftover run processes',
        );
      }
    } catch (err) {
      this.logger.warn(
        { run: runUuid, err: String(err) },
        'run process cleanup failed',
      );
    }
    return closed;
  }

  /**
   * `after_run` for an ended run (BB-599), rebuilt from durable state: the
   * run record names its ticket and start state, and the env is resolved from
   * the CURRENT ticket — so a restarted conductor stops the same sidecars.
   * Like `after_done`, it needs the worktree directory to exist.
   */
  private async runFinalizeHook(r: FinalizableRun): Promise<void> {
    if (!r.worktreePath || !existsSync(r.worktreePath)) return;
    const ctx = await this.listenerContext(r.ticketUuid, r.worktreePath, {
      hook: 'after_run',
      run: { uuid: r.runUuid, id: r.runId },
      ...(r.stateAtStart ? { state: r.stateAtStart } : {}),
      agent: this.agents.find((a) => a.id === r.agent)?.agent,
    });
    await this.runSlot(
      'after_run',
      r.worktreePath,
      ctx?.ticket.identifier || r.ticketUuid || r.runUuid,
      ctx,
      ctx?.env,
    );
  }

  /**
   * Rebuild a listener context from the ticket's current record, or
   * `undefined` (logged) when it cannot be read — the caller still runs the
   * project shell hook, it only loses the addon listeners. Built even with no
   * listeners: the shell `after_run` takes its env from it.
   */
  private async listenerContext(
    ticketUuid: string | undefined,
    worktreePath: string,
    opts: {
      hook: HookName;
      run?: { uuid: string; id?: number };
      state?: string;
      /** The run's agent, whose env policy applies; omitted → the default. */
      agent?: BbAgent | undefined;
    },
  ): Promise<HookListenerContext | undefined> {
    try {
      if (!ticketUuid) throw new Error('run has no ticket');
      const ticket = await this.remote.getTicket(ticketUuid);
      return {
        worktreePath,
        ticket,
        state: opts.state ?? ticket.state,
        env: await this.runEnv(
          ticket,
          opts.run?.uuid,
          opts.state ?? ticket.state,
          opts.agent,
          worktreePath,
        ),
        ...(opts.run ? { run: opts.run } : {}),
      };
    } catch (err) {
      this.logger.warn(
        {
          hook: opts.hook,
          ticket: ticketUuid,
          run: opts.run?.uuid,
          err: String(err),
        },
        'hook listener context unavailable — listeners not run',
      );
      return undefined;
    }
  }

  private get listeners() {
    return this.config.hookListeners ?? [];
  }

  /**
   * Run one lifecycle slot (BB-599): every addon listener in accumulator
   * order, awaited, then the project shell hook through {@link runHook}. Never
   * throws. A failing listener is logged by slot, listener, ticket and run —
   * never with its message or the env — and reported in the returned result
   * the same way a failing shell command is, so the rest of the slot, the
   * shell hook and dispatch all continue.
   */
  private async runSlot(
    name: HookName,
    cwd: string,
    ticketRef: string,
    ctx: HookListenerContext | undefined,
    shellEnv: Record<string, string> | undefined,
    parts: { listeners?: boolean; shell?: boolean } = {},
  ): Promise<HookResult> {
    const failed: string[] = [];
    if (ctx && parts.listeners !== false) {
      const env = ctx.env;
      for (const [index, listener] of this.listeners.entries()) {
        const fn = listener[name];
        if (!fn) continue;
        const id = listener.id ?? `#${index}`;
        const before = { ...env };
        try {
          await fn(ctx);
        } catch (err) {
          failed.push(id);
          this.logger.error(
            {
              hook: name,
              listener: id,
              ticket: ticketRef,
              run: ctx.run?.uuid,
              err: errorKind(err),
            },
            'hook listener failed',
          );
        }
        ctx.env = env;
        this.guardEnv(env, before, {
          hook: name,
          listener: id,
          ticket: ticketRef,
        });
      }
    }
    // Host scripts take the worktree from here: a run clone has no Git to ask.
    const shell: HookResult =
      parts.shell === false
        ? { hook: name, ran: false, ok: true }
        : await this.runHook(
            name,
            cwd,
            { ticket: ticketRef },
            { ...shellEnv, BAKERS_WORKTREE_PATH: cwd },
          );
    if (failed.length === 0) return shell;
    const error = `hook listener failed: ${failed.join(', ')}`;
    return {
      hook: name,
      ran: true,
      ok: false,
      error: shell.ok ? error : `${shell.error}; ${error}`,
    };
  }

  /**
   * Undo a listener's env change the conductor does not accept: a reserved
   * key keeps the conductor's value, and an invalid name or a non-string value
   * never reaches a spawn. Key names only are logged.
   */
  private guardEnv(
    env: Record<string, string>,
    before: Record<string, string>,
    log: { hook: HookName; listener: string; ticket: string },
  ): void {
    const rejected: string[] = [];
    for (const key of Object.keys(env)) {
      const value: unknown = env[key];
      const ok = isReservedEnvKey(key)
        ? before[key] === value
        : ENV_KEY.test(key) && typeof value === 'string';
      if (ok) continue;
      rejected.push(key);
      if (key in before) env[key] = before[key] as string;
      else delete env[key];
    }
    for (const key of Object.keys(before)) {
      if (isReservedEnvKey(key) && !(key in env)) {
        env[key] = before[key] as string;
        rejected.push(key);
      }
    }
    if (rejected.length > 0) {
      this.logger.warn(
        { ...log, keys: rejected },
        'hook listener env change rejected',
      );
    }
  }

  /**
   * Run `on_freeze` once for each newly frozen ticket, in its worktree on this
   * machine, then stop what its runtimes keep running. A failed stop is retried
   * on the next poll without the hook. A ticket without a worktree here gets no
   * hook. `on_resume` waits for the next dispatch ({@link launch}): an unfrozen
   * ticket has no place until then. Never throws: an unreadable list keeps the
   * previous observation for the next poll.
   */
  private async observeFreezes(): Promise<void> {
    let frozen: FrozenTicket[];
    try {
      frozen = await this.remote.fetchFrozenTickets(this.id);
    } catch (err) {
      this.logger.warn(
        { conductorId: this.id, err: String(err) },
        'frozen tickets unreadable — freeze hooks deferred',
      );
      return;
    }
    const seen = this.loadFrozenSeen();
    const current = new Set(frozen.map((t) => t.ticketUuid));
    let changed = false;
    for (const [uuid, was] of [...seen]) {
      if (current.has(uuid)) continue;
      if (was.unfrozen) continue;
      was.unfrozen = true;
      changed = true;
    }
    for (const t of frozen) {
      const was = seen.get(t.ticketUuid);
      if (was?.stopped && !was.unfrozen) continue;
      // Frozen again before it ran: its `on_freeze` still holds.
      // The same object: a stop still under way records itself in it.
      const record: FrozenRecord = Object.assign(was ?? {}, {
        identifier: t.identifier,
        worktreePath: t.worktreePath,
        stopped: false,
        unfrozen: false,
      });
      seen.set(t.ticketUuid, record);
      changed = true;
      this.queue.enqueue({
        key: `freeze:${t.ticketUuid}`,
        lane: t.ticketUuid,
        run: async () => {
          if (!was) await this.runOnFreeze(t);
          await this.stopFrozen(t, record);
        },
      });
    }
    if (changed) this.saveFrozenSeen(seen);
  }

  private loadFrozenSeen(): NonNullable<typeof this.frozenSeen> {
    if (this.frozenSeen) return this.frozenSeen;
    this.frozenSeen = new Map();
    const file = this.frozenStateFile;
    if (file && existsSync(file)) {
      try {
        this.frozenSeen = new Map(
          Object.entries(JSON.parse(readFileSync(file, 'utf8'))),
        );
      } catch (err) {
        this.logger.warn(
          { file, err: String(err) },
          'frozen ticket state unreadable — starting empty',
        );
      }
    }
    return this.frozenSeen;
  }

  private saveFrozenSeen(seen: NonNullable<typeof this.frozenSeen>): void {
    const file = this.frozenStateFile;
    if (!file) return;
    try {
      mkdirSync(dirname(file), { recursive: true });
      writeFileSync(file, `${JSON.stringify(Object.fromEntries(seen))}\n`);
    } catch (err) {
      this.logger.warn(
        { file, err: String(err) },
        'frozen ticket state not saved',
      );
    }
  }

  private async runOnFreeze(t: FrozenTicket): Promise<void> {
    if (!t.worktreePath || !existsSync(t.worktreePath)) return;
    const ctx = await this.listenerContext(t.ticketUuid, t.worktreePath, {
      hook: 'on_freeze',
    });
    await this.runSlot(
      'on_freeze',
      t.worktreePath,
      t.identifier,
      ctx,
      ctx?.env,
    );
  }

  /** Stops what the runtimes keep running for a frozen ticket; the next poll tries again until `stopped` is recorded. */
  private async stopFrozen(
    t: FrozenTicket,
    record: FrozenRecord,
  ): Promise<void> {
    // Cancelled by the freeze after this poll's finalize step: its transcript comes first.
    const open = await this.remote.fetchFinalizableRuns(this.id);
    if (open.some((r) => r.ticketUuid === t.ticketUuid)) return;
    // Read again, now in the ticket's lane: a dispatch before it may have stored a new path.
    const now = (await this.remote.fetchFrozenTickets(this.id)).find(
      (f) => f.ticketUuid === t.ticketUuid,
    );
    if (!now) return;
    let failed: unknown;
    for (const alias of Object.keys(this.runtimes.entries))
      try {
        await (await this.runtimeFor(alias)).stopTicket?.(runtimeTicket(now));
      } catch (err) {
        failed = err;
      }
    if (failed === undefined) {
      this.failedStops.delete(t.ticketUuid);
      record.stopped = true;
      this.saveFrozenSeen(this.loadFrozenSeen());
      return;
    }
    this.logger[this.failedStops.has(t.ticketUuid) ? 'debug' : 'warn'](
      { ticket: t.identifier, err: String(failed) },
      'the runtime of a frozen ticket could not be stopped; every poll tries again',
    );
    this.failedStops.add(t.ticketUuid);
  }

  private forgetFrozen(ticketUuid: string): void {
    this.failedStops.delete(ticketUuid);
    const seen = this.loadFrozenSeen();
    if (seen.delete(ticketUuid)) this.saveFrozenSeen(seen);
  }

  /**
   * Reconcile closed tickets against their herdr worktrees and tear down any
   * whose workspace still lingers (BB-89). Driven by the durable `cleaned_up`
   * flag via {@link BbRemote.fetchUncleanedTickets}: every ticket the server
   * has already closed but not yet cleaned. The SAME reconciliation runs on
   * every tick AND standalone as `bakers conductor clean`, and the query is
   * scoped to THIS conductor (BB-121) — so it catches the orphans a
   * live-tick-only path structurally cannot (the conductor was down when the
   * ticket closed, or crashed mid-cleanup) for its OWN tickets. A foreign
   * (non-bakers) worktree has no bakers ticket, so it is never on the work list; a
   * ticket assigned to another conductor is filtered out at the query — both are
   * left untouched with no host enumeration.
   *
   * The conductor is structurally UNABLE to close a ticket (BB-451): closing
   * is a server-side projection of terminality written by
   * `BbTicket::preSave()` on any save of a terminal, unclosed ticket, so it
   * holds for every write path and cannot be withheld by a teardown hiccup —
   * the reap reasons about `cleaned_up` alone. `cleaned_up` is withheld unless
   * the teardown is ACCOUNTED FOR (BB-141 RC-2), which `workspace.remove`
   * reports as one of three outcomes (BB-293):
   *   - `removed` — gone because this host tore it down → flag cleaned;
   *   - `already_absent` — nothing was there to tear down. A FINISHED teardown,
   *     not a failure: it is recorded in this log AND on the run record, then
   *     flagged cleaned. Recording it is the point — swallowing the absence and
   *     leaving `cleaned_up=0` is what made every later reap repeat the same
   *     failing teardown;
   *   - `unverified` — it could not be resolved and may still be on disk (e.g.
   *     its `worktree_path` was never persisted). Like a THROW, it leaves
   *     `cleaned_up=0`, so a later reconciliation retries: after a minute,
   *     doubling up to an hour, reported on the first three attempts only.
   * Flagging cleaned on an unverified teardown was the root cause of the ~28
   * never-touched leftovers, because the ticket then dropped off the
   * (cleaned_up=0) work list forever.
   * Re-running on an already-cleaned ticket is a no-op — it is off the list
   * (idempotent). Each ticket is isolated in a try/catch so one failure never
   * aborts the rest.
   *
   * The `after_done` hook runs through the executor (BB-84), which owns the
   * best-effort policy — it logs+swallows a hook failure and never throws, so
   * the core needs no per-call-site try/catch around it.
   */
  async reap(): Promise<void> {
    await this.enqueueReap();
    await this.queue.drain();
  }

  private async enqueueReap(): Promise<void> {
    const unclean = await this.remote.fetchUncleanedTickets(this.id);
    // Off the list: cleaned or reopened. A later close starts over.
    for (const uuid of this.teardowns.keys())
      if (!unclean.some((t) => t.ticketUuid === uuid))
        this.teardowns.delete(uuid);
    const tickets = await this.withoutOpenThreads(unclean);
    for (const t of tickets) {
      if (Date.now() < (this.teardowns.get(t.ticketUuid)?.nextAt ?? 0))
        continue;
      this.queue.enqueue({
        key: `reap:${t.ticketUuid}`,
        lane: t.ticketUuid,
        run: () => this.reapOne(t),
      });
    }
    if (Date.now() >= this.nextLeftoverSweep)
      this.queue.enqueue({
        key: 'reap:leftovers',
        lane: 'reap:leftovers',
        run: () => this.sweepLeftovers(),
      });
    const sweep = this.executor.sweepWorkspaces?.bind(this.executor);
    if (
      sweep &&
      !this.workspaceSweepDone &&
      this.executor.capabilities().persistent
    ) {
      this.queue.enqueue({
        key: 'reap:workspace-sweep',
        lane: 'reap:workspace-sweep',
        run: async () => {
          try {
            this.workspaceSweepDone = await sweep();
          } catch (err) {
            // A sweep that throws would throw again: give up for this process.
            this.workspaceSweepDone = true;
            this.logger.warn({ err: String(err) }, 'workspace sweep failed');
          }
        },
      });
    }
  }

  /** Whether threads open at their ticket's worktree here. */
  private get placesThreads(): boolean {
    return this.threadExecutor?.capabilities().placesThreads === true;
  }

  /** What this runner's open threads are bound to. */
  private async openPlaces(
    threads: ThreadRemote,
  ): Promise<(ThreadPlace & { run: OpenThreadRun })[]> {
    const runs = await threads.openRuns(this.id);
    return Promise.all(
      runs.map(async (run) => ({
        ...(await threads.placeOf(run.threadUuid)),
        run,
      })),
    );
  }

  /**
   * See {@link TicketHost.threadsAt}.
   * shortcut: also lists one that opened in the checkout because the ticket had no worktree then; record the place on the run if that wait matters.
   */
  private async threadsAt(
    ticketUuid: string,
  ): Promise<{ worktree?: string }[]> {
    const { threads } = this.remote;
    if (!threads || !this.placesThreads) return [];
    return (await this.openPlaces(threads))
      .filter((p) => !p.branchName && p.ticketUuid === ticketUuid)
      .map(({ run: { threadUuid, worktreePath: path } }) =>
        path &&
        path !== this.checkoutRoot &&
        path !== threadCopy(threadUuid).path &&
        existsSync(path)
          ? { worktree: path }
          : {},
      );
  }

  /** See {@link ThreadHost.ticketPlace}. */
  private async ticketPlace(
    threads: ThreadRemote,
    { uuid, branchName }: { uuid: string; branchName: string },
  ): Promise<string | undefined> {
    if (!this.placesThreads || this.tearingDown.has(uuid)) return undefined;
    // Another thread's own worktree goes, with its workspace, when that thread ends.
    if (
      branchName.startsWith(THREAD_BRANCH_PREFIX) &&
      (await this.openPlaces(threads)).some((p) => p.branchName === branchName)
    )
      return undefined;
    return ticketWorktree(this.checkoutRoot, branchName);
  }

  /** Leaves out tickets whose worktree an open thread still uses: as its own, or as its place. */
  private async withoutOpenThreads(
    tickets: UncleanTicket[],
  ): Promise<UncleanTicket[]> {
    const { threads } = this.remote;
    const onThread = (t: UncleanTicket) =>
      t.branchName.startsWith(THREAD_BRANCH_PREFIX);
    const places = this.placesThreads;
    const affected = (t: UncleanTicket) => places || onThread(t);
    if (!threads || !tickets.some(affected)) return tickets;
    try {
      const open = await this.openPlaces(threads);
      return tickets.filter(
        (t) =>
          !open.some((p) =>
            p.branchName
              ? p.branchName === t.branchName
              : places && p.ticketUuid === t.ticketUuid,
          ),
      );
    } catch (err) {
      this.logger.warn(
        { err: String(err) },
        'open threads unknown: tickets a thread may use are not cleaned up yet',
      );
      return tickets.filter((t) => !affected(t));
    }
  }

  /**
   * Record the merge request's size on a done ticket while its worktree still
   * exists. The server keeps `metrics` writable until `cleaned_up`; a failure
   * is logged and never holds up the teardown.
   */
  private async recordMrChanges(t: UncleanTicket): Promise<void> {
    if (t.state !== 'done' || !t.hasMr) return;
    try {
      if (!t.baseBranch) throw new Error('ticket has no base branch');
      // Under the git lock: workspace.ensure fetches the same ref into this repo.
      const values = await this.serialGit(() =>
        // A run clone has no Git on the host: measure its branch in the parent.
        loadRunClone(t.worktreePath)
          ? measureMrChanges(this.checkoutRoot, t.baseBranch, t.branchName)
          : measureMrChanges(t.worktreePath, t.baseBranch),
      );
      await this.remote.replaceTicketMetrics(
        t.ticketUuid,
        'mr_changes.',
        mrChangesRows(values, Math.floor(Date.now() / 1000)),
      );
    } catch (err) {
      this.logger.warn(
        { ticket: t.ticketUuid, err: String(err) },
        'mr_changes not recorded',
      );
    }
  }

  /** Measures the ticket's branch per code area, as {@link recordMrChanges} does, and stores it; returns the report. */
  private async recordCodeChanges(
    { uuid, baseBranch, branchName }: RunTicket,
    worktreePath: string,
  ): Promise<string> {
    if (!uuid || !baseBranch) throw new Error('ticket has no base branch');
    const clone = loadRunClone(worktreePath) !== undefined;
    const changes = await this.serialGit(() =>
      measureCodeChanges(
        clone ? this.checkoutRoot : worktreePath,
        baseBranch,
        this.config.code_areas,
        clone ? branchName : undefined,
      ),
    );
    return storeCodeChanges(changes, async (rows) => {
      await this.remote.replaceTicketMetrics(uuid, 'code_changes.', rows);
      this.signalUi(worktreePath);
    });
  }

  /**
   * One teardown attempt of a closed ticket. Its steps fail on their own: a
   * worktree that cannot be removed never keeps the runtime's sandbox. Only a
   * failed commit backup holds up both, since each could take the commits along.
   */
  private async reapOne(t: UncleanTicket): Promise<void> {
    this.tearingDown.add(t.ticketUuid);
    try {
      // A thread may have opened there since the list was made; from here on none does.
      if (this.placesThreads && !(await this.withoutOpenThreads([t])).length)
        return;
      const s = this.teardowns.get(t.ticketUuid) ?? newTeardown();
      this.teardowns.set(t.ticketUuid, s);
      if (await this.tearDown(t, s)) this.teardowns.delete(t.ticketUuid);
      else retryLater(s);
    } finally {
      this.tearingDown.delete(t.ticketUuid);
    }
  }

  /** Whether every step is accounted for and the ticket flagged cleaned. */
  private async tearDown(t: UncleanTicket, s: Teardown): Promise<boolean> {
    /** Once done, a step never runs again; a rejection leaves it for the next attempt. */
    const step = async (
      name: string,
      msg: string,
      run: () => Promise<void>,
    ) => {
      if (s.done.has(name)) return true;
      try {
        await run();
        s.done.add(name);
        return true;
      } catch (err) {
        await this.teardownFailed(t, s, name, msg, err);
        return false;
      }
    };
    const failed = 'ticket cleanup failed';
    if (!(await step('after_done', failed, () => this.windUp(t)))) return false;
    try {
      // On each attempt: the clone goes with the worktree, and may get commits until then.
      await this.backupCommits(t);
    } catch (err) {
      await this.teardownFailed(t, s, 'backup', BACKUP_FAILED, err);
      return false;
    }
    let complete = await step('worktree', 'worktree teardown failed', () =>
      this.removeWorktree(t, s),
    );
    if (complete)
      complete = await step('workspace', 'branch workspace not closed', () =>
        this.closeBranchWorkspace(t),
      );
    for (const alias of Object.keys(this.runtimes.entries))
      if (
        !(await step(
          `runtime:${alias}`,
          'runtime ticket cleanup failed',
          async () =>
            (await this.runtimeFor(alias)).removeTicket?.(runtimeTicket(t)),
        ))
      )
        complete = false;
    if (!complete) return false;
    if (t.worktreePath) this.config.runtime_env_command?.delete(t.worktreePath);
    if (
      !(await step('flag', failed, () =>
        this.remote.markTicketCleanedUp(t.ticketUuid),
      ))
    )
      return false;
    this.holdNotices.clear(t.ticketUuid);
    this.forgetFrozen(t.ticketUuid);
    this.logger.info({ ticket: t.ticketUuid }, 'ticket cleaned up');
    return true;
  }

  /**
   * Reports a failed teardown step: a warning for the first attempts, the last
   * of them also as a note on the ticket's run, then only at debug.
   */
  private async teardownFailed(
    t: Pick<UncleanTicket, 'ticketUuid' | 'runUuid' | 'worktreePath'> & {
      branchName?: string;
    },
    s: Teardown,
    step: string,
    msg: string,
    err: unknown,
  ): Promise<void> {
    const attempt = (s.failed.get(step) ?? 0) + 1;
    s.failed.set(step, attempt);
    this.logger[attempt <= TEARDOWN_REPORTS ? 'warn' : 'debug'](
      {
        ticket: t.ticketUuid,
        branch: t.branchName,
        worktreePath: t.worktreePath,
        attempt,
        err: String(err),
      },
      msg,
    );
    // A workspace that waits for its focus to move is no failure to put on record.
    if (attempt === TEARDOWN_REPORTS && step !== 'workspace')
      await this.noteOnRun(
        t,
        `${msg} ${attempt} times, still retrying: ${String(err)}`,
      );
  }

  /** Best-effort: an unreachable control plane must not fail a teardown. */
  private async noteOnRun(
    t: Pick<UncleanTicket, 'ticketUuid' | 'runUuid'>,
    note: string,
  ): Promise<void> {
    // Without a run the runner log is the whole account.
    if (!t.runUuid) return;
    try {
      await this.remote.appendRunNote(t.runUuid, note);
    } catch (err) {
      this.logger.warn(
        { ticket: t.ticketUuid, run: t.runUuid, err: String(err) },
        'run note write failed',
      );
    }
  }

  /** Keeps commits of the ticket's run clone that no remote has as local branches of the checkout. */
  private async backupCommits(
    t: Pick<UncleanTicket, 'ticketUuid' | 'identifier' | 'worktreePath'>,
  ): Promise<void> {
    const record = t.worktreePath ? loadRunClone(t.worktreePath) : undefined;
    if (!record) return;
    const branches = await this.serialGit(async () =>
      backupRunClone(record, t.identifier),
    );
    if (branches.length)
      this.logger.info(
        { ticket: t.ticketUuid, branches },
        `kept unpushed commits of ${t.identifier} on ${branches.join(', ')}`,
      );
  }

  /** Ends the ticket's provisioning and runs `after_done` in its worktree. */
  private async windUp(t: UncleanTicket): Promise<void> {
    // Infra teardown. The `after_done` hook runs in the worktree, then the
    // workspace removes it — for every executor kind: a non-persistent
    // executor still leaves an on-disk worktree behind. Pass the stable
    // worktreePath so the workspace resolves the worktree by path, not by
    // the mutable checked-out branch (the coding agent may rename it).
    // Teardown is idempotent: a worktree no longer tracked is a no-op /
    // on-disk reclaim, not a failure.
    //
    // The hook needs the DIRECTORY, not just a recorded path (BB-293): a
    // hook is a shell spawned with the worktree as its `cwd`, so against an
    // absent one the spawn fails with ENOENT and the shared exec helper logs
    // `ERROR: exec failed` — for the very condition this ticket declares
    // normal. There is no useful work such a hook could do either: a command
    // that must run inside the worktree cannot run anywhere else.
    //
    // The absence is logged rather than passed over in silence, because an
    // `after_done` can reach beyond the directory it runs in — deleting a
    // container runtime's project also drops its registration and database — and
    // that leftover is then an operator's to clear by hand.
    //
    // But the line states the CONDITION, not a decision about a hook: an
    // `after_done` may be a listener, a shell command or nothing at all.
    // Saying a hook was "skipped" would be false wherever none exists (the
    // generated playground config is exactly such a case). What the core
    // does know is that the directory is gone and that no `after_done` ran —
    // both true in every configuration.
    //
    // `existsSync` here is a plain filesystem question, not worktree
    // knowledge: the core stays executor-agnostic and asks nothing about
    // git. The check is deliberately reap-local — at dispatch a worktree the
    // workspace just created MUST exist, and silencing a hook there would
    // hide a real provisioning failure.
    if (!t.worktreePath) return;
    // A provisioning outlives its run, never its ticket: end it before teardown.
    await this.config.commands?.stop(t.worktreePath);
    if (existsSync(t.worktreePath)) {
      await this.recordMrChanges(t);
      // BB-599: listeners get the ticket's current context; the shell
      // hook keeps its inherited env, exactly as before.
      const ctx =
        this.listeners.length === 0
          ? undefined
          : await this.listenerContext(t.ticketUuid, t.worktreePath, {
              hook: 'after_done',
              ...(t.runUuid ? { run: { uuid: t.runUuid } } : {}),
            });
      await this.runSlot(
        'after_done',
        t.worktreePath,
        t.ticketUuid,
        ctx,
        undefined,
      );
      // BB-663 review F2: a torn-down environment invalidates any
      // recorded `after_create` success — otherwise a worktree that
      // survives teardown (non-persistent executor, unverified reap)
      // looks bootstrapped forever and a reopened ticket dispatches
      // straight into a worktree with no provisioned environment.
      recordAfterCreateOutcome(
        bootstrapStateFileOf(this.config),
        t.worktreePath,
        false,
      );
    } else {
      this.logger.info(
        {
          ticket: t.ticketUuid,
          hook: 'after_done',
          worktreePath: t.worktreePath,
        },
        'worktree directory absent — after_done not run',
      );
    }
  }

  private async removeWorktree(t: UncleanTicket, s: Teardown): Promise<void> {
    // It never ran, so what is on this branch is the work the thread left behind.
    if (t.branchName.startsWith(THREAD_BRANCH_PREFIX) && !t.runUuid) {
      s.done.add('workspace');
      return;
    }
    await this.beforeWorktreeRemoval(t);
    // workspace.remove reports what the teardown DID (BB-293):
    // `removed` = the worktree is gone because this host removed it;
    // `already_absent` = there was nothing to tear down; `unverified` =
    // it could NOT be resolved and may still be on disk (BB-141 RC-2
    // — e.g. worktree_path was never persisted and herdr lost track of
    // the branch). A THROW is a hard failure.
    const outcome = await this.serialGit(() =>
      this.workspace.remove(t.branchName, t.worktreePath || undefined),
    );
    if (outcome === 'unverified') {
      // BB-468: with NO run and NO recorded path nothing is left for a retry
      // to resolve (no run will appear on a terminal ticket), so it counts as
      // done. Every other ticket stays on the work list: a later attempt may
      // resolve it through a persisted path or the repository's worktree list.
      if (t.runUuid || t.worktreePath)
        throw new Error('unverified: the worktree may still be on disk');
      this.logger.info(
        { ticket: t.ticketUuid, branch: t.branchName },
        'no run and no recorded path — nothing to tear down',
      );
      s.done.add('workspace');
    }
    if (outcome === 'already_absent') {
      // A FINISHED teardown, so it is recorded rather than swallowed (BB-293).
      this.logger.info(
        {
          ticket: t.ticketUuid,
          branch: t.branchName,
          worktreePath: t.worktreePath,
        },
        'worktree already absent — teardown complete',
      );
      await this.noteOnRun(
        t,
        `worktree already absent at teardown: ${t.worktreePath || '(path unknown)'}`,
      );
    }
  }

  /** Lets the executor close what it shows in the worktree; a failure never keeps the worktree. */
  private async beforeWorktreeRemoval(t: UncleanTicket): Promise<void> {
    if (!this.executor.beforeWorktreeRemoval || !t.worktreePath) return;
    try {
      // The path is the checkout or contains it: what is open there stays.
      const checkout = relative(
        realPath(t.worktreePath),
        realPath(this.checkoutRoot),
      );
      if (!checkout.startsWith('..')) return;
      await this.executor.beforeWorktreeRemoval(t.worktreePath);
    } catch (err) {
      this.logger.warn(
        {
          ticket: t.ticketUuid,
          worktreePath: t.worktreePath,
          err: String(err),
        },
        'executor could not close what is open in the worktree; removing it anyway',
      );
    }
  }

  /** Closes the branch workspace the executor opened, which another workspace addon's teardown leaves behind. */
  private async closeBranchWorkspace(t: UncleanTicket): Promise<void> {
    if (
      !this.executor.closeWorkspace ||
      !this.executor.capabilities().persistent
    )
      return;
    let closed = true;
    try {
      closed = await this.executor.closeWorkspace(
        t.branchName,
        t.worktreePath || undefined,
      );
    } catch (err) {
      this.logger.warn(
        { ticket: t.ticketUuid, branch: t.branchName, err: String(err) },
        'branch workspace close failed',
      );
    }
    if (!closed) throw new Error('not safe to close yet');
  }

  /**
   * Removes what the runtimes still keep for closed tickets, such as a sandbox
   * whose teardown an older version gave up on.
   */
  private async sweepLeftovers(): Promise<void> {
    this.nextLeftoverSweep = Date.now() + LEFTOVER_SWEEP_MS;
    for (const alias of Object.keys(this.runtimes.entries)) {
      try {
        const runtime = await this.runtimeFor(alias);
        for (const left of (await runtime.sweepLeftovers?.()) ?? []) {
          const t = await this.leftoverTicket(left);
          if (!t) continue;
          const run = this.isGone(t, left)
            ? () => this.removeLeftover(alias, runtime, left)
            : this.isIdle(t, left)
              ? () => this.stopIdle(runtime, left)
              : undefined;
          if (run)
            this.queue.enqueue({
              key: `leftover:${alias}:${t.ticketUuid}`,
              lane: t.ticketUuid,
              run,
            });
        }
        this.failedSweeps.delete(alias);
      } catch (err) {
        this.logger[this.failedSweeps.has(alias) ? 'debug' : 'warn'](
          { runtime: alias, err: String(err) },
          'runtime leftover sweep failed',
        );
        this.failedSweeps.add(alias);
      }
    }
  }

  /**
   * Whether the leftover may go: its ticket is closed and cleaned up, without
   * an active run. Runners of one host share their sandboxes' prefix, so
   * anything else is kept: a ticket not cleaned up yet belongs to the teardown
   * of its own runner, this one or another. A ticket that moved away was
   * cleaned up there, so its sandbox of this checkout goes too.
   */
  private isGone(t: LeftoverTicket, left: RuntimeLeftover): boolean {
    return (
      t.closed &&
      t.cleanedUp &&
      !t.active &&
      (!left.worktreePath ||
        left.worktreePath === t.worktreePath ||
        this.isOfCheckout(left))
    );
  }

  private isOfCheckout(left: RuntimeLeftover): boolean {
    return left.worktreePath?.startsWith(`${this.checkoutRoot}/`) === true;
  }

  /**
   * Whether an open ticket of this checkout is frozen or runs elsewhere by now,
   * so its sandbox here serves nobody; not while a run is active, which may be
   * here. A freeze this runner observes itself is {@link stopFrozen}'s.
   * shortcut: a machine with the same worktree path is not told apart, compare the run's machine once two machines share one path.
   */
  private isIdle(t: LeftoverTicket, left: RuntimeLeftover): boolean {
    if (t.closed || t.active || !this.isOfCheckout(left)) return false;
    if (t.worktreePath !== '' && left.worktreePath !== t.worktreePath)
      return true;
    const own = this.loadFrozenSeen().get(t.ticketUuid);
    return t.frozen && (!own || own.unfrozen === true);
  }

  /** Stops, and keeps, the sandbox of a ticket that is frozen or moved away; the next sweep retries a failure. */
  private async stopIdle(
    runtime: BbRuntime,
    left: RuntimeLeftover,
  ): Promise<void> {
    // Again, now in the ticket's lane: it may have come back meanwhile.
    const t = await this.leftoverTicket(left);
    if (!t || !this.isIdle(t, left)) return;
    await runtime.stopTicket?.({
      ...runtimeTicket(t),
      worktreePath: left.worktreePath as string,
    });
    this.forgetFrozen(t.ticketUuid);
  }

  /** The leftover's ticket in this runner's project, when readable. */
  private async leftoverTicket(
    left: RuntimeLeftover,
  ): Promise<LeftoverTicket | undefined> {
    try {
      return (
        (await this.remote.findLeftoverTicket(
          this.config.project,
          left.identifier,
        )) ?? undefined
      );
    } catch (err) {
      this.logger.debug(
        { ticket: left.identifier, err: String(err) },
        'ticket of a runtime leftover unreadable, keeping it',
      );
      return undefined;
    }
  }

  private async removeLeftover(
    alias: string,
    runtime: BbRuntime,
    left: RuntimeLeftover,
  ): Promise<void> {
    // Again, now in the ticket's lane: it may have been reopened meanwhile.
    const t = await this.leftoverTicket(left);
    if (!t || !this.isGone(t, left)) return;
    const here = { ...t, worktreePath: left.worktreePath ?? t.worktreePath };
    const key = `${alias}:${t.ticketUuid}`;
    const s = this.leftovers.get(key) ?? newTeardown();
    const sweepBy = () => {
      this.nextLeftoverSweep = Math.min(this.nextLeftoverSweep, s.nextAt);
    };
    if (Date.now() < s.nextAt) return sweepBy();
    let step = 'backup';
    try {
      await this.backupCommits(here);
      step = 'runtime';
      await runtime.removeTicket?.(runtimeTicket(here));
      this.leftovers.delete(key);
      this.logger.info(
        { ticket: t.ticketUuid, runtime: alias },
        `removed what the runtime kept for the closed ${t.identifier}`,
      );
    } catch (err) {
      const msg =
        step === 'backup' ? BACKUP_FAILED : 'runtime ticket cleanup failed';
      await this.teardownFailed(t, s, step, msg, err);
      retryLater(s);
      this.leftovers.set(key, s);
      sweepBy();
    }
  }

  /**
   * The env a run executes in: the ticket's effective env_vars under the core
   * vars. Used at dispatch and, rebuilt from the current ticket, for the
   * `after_run` / `after_done` listener contexts (BB-599).
   */
  private async runEnv(
    t: Ticket,
    runUuid: string | undefined,
    state: string,
    agent?: BbAgent,
    worktreePath?: string,
  ): Promise<Record<string, string>> {
    const core: Record<string, string> = {
      ...(await this.projectEnv(
        t,
        runUuid,
        this.runTraits(runUuid, worktreePath),
      )),
      BAKERS_ID: t.uuid,
      // BB-569: lets a launch wrapper key off the ticket and the run's
      // start state without parsing the prompt (addon-claude `measure`).
      ...(t.identifier ? { BAKERS_TICKET_IDENTIFIER: t.identifier } : {}),
      ...(state ? { BAKERS_STATE: state } : {}),
      // A host script names the worktree's DDEV project after it without asking Git.
      ...(t.branchName ? { BAKERS_BRANCH_NAME: t.branchName } : {}),
      ...(t.issueUrl ? { TICKET_URL: t.issueUrl } : {}),
    };
    return mergeTicketEnv(t.effectiveEnvVars, core, this.logger, {
      ticket: t.identifier,
      ...(agent?.runEnvPolicy ? { policy: agent.runEnvPolicy } : {}),
    });
  }

  /** The core vars of any run in a project. */
  private async projectEnv(
    t: Pick<
      Thread,
      'uuid' | 'projectId' | 'projectName' | 'workspaceId' | 'workspaceName'
    >,
    runUuid: string | undefined,
    traits: RuntimeTraits,
  ): Promise<Record<string, string>> {
    // BB-495: the agent names the workspace on its own calls now (the
    // dropsh transport stamps none), so it has to know which one it is
    // standing in and the full radius it may reach. Reserved core keys
    // always win over per-ticket env_vars (below), so no precedence code is
    // needed here. A key whose value could not be resolved is OMITTED, never
    // exported empty — an empty variable reads as "set but blank" to a skill,
    // which is worse than absent.
    let workspaceIds: string | undefined;
    try {
      const ids = await this.remote.getReachableWorkspaces();
      if (ids.length) workspaceIds = ids.join(',');
    } catch (err) {
      this.logger.warn(
        { run: runUuid, err: String(err) },
        'could not resolve reachable workspaces for BAKERS_WORKSPACE_IDS',
      );
    }
    return {
      BAKERS_URL: this.config.site.base_url,
      // The agent finds its own conductor in bakers_user_read by this id.
      ...(this.config.conductor_id
        ? { BAKERS_CONDUCTOR_ID: this.config.conductor_id }
        : {}),
      ...(runUuid ? { BAKERS_RUN_UUID: runUuid } : {}),
      BAKERS_TUNNEL: (await this.currentTunnel()) ? '1' : '0',
      // Host scripts skip what an isolated run does in its own container.
      ...runtimeEnv(traits),
      WORKSPACE_ROOT: this.checkoutRoot,
      ...(t.projectName ? { BAKERS_PROJECT: t.projectName } : {}),
      ...(t.projectId ? { BAKERS_PROJECT_ID: t.projectId } : {}),
      ...(t.workspaceName ? { BAKERS_WORKSPACE: t.workspaceName } : {}),
      ...(t.workspaceId ? { BAKERS_WORKSPACE_ID: t.workspaceId } : {}),
      ...(workspaceIds ? { BAKERS_WORKSPACE_IDS: workspaceIds } : {}),
    };
  }

  /**
   * The machine's `tunnel` policy as of now, so a changed machine.config.js
   * reaches the next run without a restart. A file without `machine_id`
   * (missing or broken) or a failed read keeps the last good value.
   */
  private async currentTunnel(): Promise<boolean> {
    if (!this.readMachine) return this.tunnel;
    try {
      const machine = await this.readMachine();
      if (machine.machine_id) {
        this.tunnel = machine.tunnel === true;
        return this.tunnel;
      }
      this.logger.warn(
        {},
        'machine.config.js has no machine_id; keeping the last tunnel value',
      );
    } catch (err) {
      this.logger.warn(
        { err: String(err) },
        'could not re-read machine.config.js; keeping the last tunnel value',
      );
    }
    return this.tunnel;
  }

  /** Releases every held ticket whose cause is gone; a failing recheck keeps the hold. */
  private async releaseHeals(): Promise<void> {
    for (const [ticket, blocked] of this.heldTickets) {
      if (
        !(await Promise.resolve()
          .then(() => blocked.recheck())
          .catch(() => false))
      )
        continue;
      this.heldTickets.delete(ticket);
      this.logger.info({ ticket }, 'dispatch unblocked');
    }
  }

  private subjectOf(run: ClaimedRun | ClaimedThreadRun): RunSubject {
    if ('ticketUuid' in run) return new TicketSubject(run, this.ticketHost());
    const { threads } = this.remote;
    if (!threads)
      throw new Error('a thread was claimed without asking for one');
    return new ThreadSubject(run, {
      config: this.config,
      threads,
      executor: this.threadExecutor,
      agents: this.agents,
      runtimes: this.runtimes,
      ...this.threadWorktrees(),
      ticketPlace: (ticket) => this.ticketPlace(threads, ticket),
      serialGit: (fn) => this.serialGit(fn),
      projectEnv: (project, runUuid) =>
        this.projectEnv(project, runUuid, this.runTraits(runUuid)),
    });
  }

  private threadWorktrees(): ThreadWorktreeHost {
    const { checkoutRoot, workspace, logger } = this;
    const transcriptDirs = this.agents.flatMap(
      ({ agent }) => agent.transcriptDir ?? [],
    );
    return { checkoutRoot, workspace, transcriptDirs, logger };
  }

  /** What a {@link TicketSubject} uses of this conductor. */
  private ticketHost(): TicketHost {
    return {
      id: this.id,
      config: this.config,
      remote: this.remote,
      executor: this.executor,
      workspace: this.workspace,
      agents: this.agents,
      runtimes: this.runtimes,
      logger: this.logger,
      checkoutRoot: this.checkoutRoot,
      holdNotices: this.holdNotices,
      frozen: {
        has: (uuid) => this.loadFrozenSeen().has(uuid),
        forget: (uuid) => this.forgetFrozen(uuid),
      },
      ...(this.placesThreads
        ? { threadsAt: (uuid: string) => this.threadsAt(uuid) }
        : {}),
      serialGit: (fn) => this.serialGit(fn),
      runEnv: (...args) => this.runEnv(...args),
      runSlot: (...args) => this.runSlot(...args),
    };
  }

  /** Dispatches one claimed run; a failure terminalises it (BB-149). */
  async dispatchOrFail(subject: RunSubject): Promise<void> {
    const { run } = subject;
    const at: { worktree?: string } = {};
    try {
      await this.dispatch(subject, at);
      subject.onDispatched();
    } catch (err) {
      // A thread goes to `failThread`; the rest is about tickets.
      // BB-149: terminalise the run to `failed` with the error captured,
      // instead of leaving it `claimed` to expire after the ~300s lease (the
      // old silent stall). `failed` is a terminal sibling of `expired`
      // (dispatch/setup error vs lease lapse); it does NOT reopen the ticket
      // the way the BB-41-era fabricated `done` did, so there is no runaway.
      // Marking it now frees the ticket immediately and records *why* it
      // failed; a persistently-failing setup is then parked by the server-side
      // circuit breaker (FailedRunCircuitBreaker) after the
      // retry cap, not by a hot re-dispatch loop. Best-effort: a markFailed
      // that itself errors must not stop the claim loop, so it is swallowed
      // (the run then falls back to lease-expiry recovery).
      this.logger.error(
        { run: run.runUuid, err: String(err) },
        'dispatch failed',
      );
      const { threads } = this.remote;
      if (subject instanceof ThreadSubject && threads)
        return this.failThread(threads, subject, String(err));
      // A failed dispatch keeps no per-run runtime state behind.
      this.runRuntimes.delete(run.runUuid);
      if (at.worktree) {
        this.config.runtime_isolation?.delete(at.worktree);
        this.config.runtime_env_command?.delete(at.worktree);
      }
      if (isDispatchBlocked(err)) {
        this.heldTickets.set(subject.key, err);
        this.logger.warn(
          { run: run.runUuid, [subject.kind]: subject.key, err: err.message },
          'dispatch blocked',
        );
      }
      try {
        await subject.runs.markFailed(run.runUuid, String(err));
        this.signalUi(at.worktree);
      } catch (markErr) {
        this.logger.warn(
          { run: run.runUuid, err: String(markErr) },
          'markFailed failed',
        );
      }
      if (isDispatchBlocked(err) && err.needsPerson)
        await subject.onHeld(err.message);
    }
  }

  /**
   * Install the project's `marketplaces` into the run's agent home and log
   * one `plugins` entry. A failed install throws, failing the run start.
   */
  private async installPlugins(
    chosen: ResolvedAgent,
    subject: RunSubject,
    secrets: Record<string, string>,
    workspacePath: string,
  ): Promise<{ env: Record<string, string>; args: string[] }> {
    const marketplaces = this.config.marketplaces ?? [];
    const harness = chosen.agent.id;
    const entry: Record<string, unknown> = {
      harness,
      alias: chosen.alias ?? chosen.id,
      mode: chosen.permissions,
    };
    const where = {
      [subject.kind]: subject.label,
      run: subject.run.runUuid,
    };
    const log = () => this.logger.info({ ...where, plugins: entry }, 'plugins');
    const off =
      marketplaces.length === 0
        ? 'none declared'
        : chosen.agent.pluginsDisabled
          ? 'disabled'
          : !chosen.agent.installPlugins
            ? 'unsupported'
            : undefined;
    if (off || !chosen.agent.installPlugins) {
      entry.state = `off (${off})`;
      log();
      return { env: {}, args: [] };
    }
    const hash = homeKey(marketplaces);
    const home = homePath(harness, hash);
    Object.assign(entry, { state: 'on', hash, home, marketplaces });
    let launch: PluginLaunch;
    try {
      launch = await chosen.agent.installPlugins(
        marketplaces,
        home,
        secrets,
        workspacePath,
      );
      // A host install used the person's own config dir, not this home.
      if (launch.home === 'host') {
        delete entry.hash;
        delete entry.home;
      }
      Object.assign(entry, {
        outcome: launch.home,
        ...(launch.versions ? { versions: launch.versions } : {}),
        ...(launch.trust_bypass?.length
          ? { trust_bypass: launch.trust_bypass }
          : {}),
        ...(launch.gaps?.length ? { gaps: launch.gaps } : {}),
        ...(launch.warnings?.length ? { warnings: launch.warnings } : {}),
      });
      for (const warning of launch.warnings ?? [])
        this.logger.warn(where, warning);
    } catch (err) {
      entry.failure = err instanceof Error ? err.message : String(err);
      log();
      const message = `plugins: ${harness} install failed: ${entry.failure}`;
      // A block (e.g. a missing login) keeps its recheck, so the ticket is held.
      if (isDispatchBlocked(err))
        throw new DispatchBlocked(message, err.recheck);
      throw new Error(message);
    }
    log();
    return { env: launch.env, args: launch.args };
  }

  /** `at.worktree` is set once the workspace exists, so a failure can signal it. */
  private async dispatch(subject: RunSubject, at: { worktree?: string }) {
    const { run } = subject;
    await subject.load();
    // The package id is persisted below so finalize can choose its transcript parser.
    const { agent: chosen, reason: agentWhy } = subject.chooseAgent();
    const runtime = subject.chooseRuntime();
    this.runRuntimes.set(run.runUuid, runtime.alias);
    try {
      await subject.runs.savePlugins?.(run.runUuid, {
        executor: this.config.executor.id,
        runtime: this.runtimePlugin(run.runUuid).id,
      });
    } catch (err) {
      // Information only; a server without the fields refuses it.
      this.logger.warn(
        { run: run.runUuid, err: String(err) },
        "the run's executor and runtime were not recorded",
      );
    }
    // The tick's gate may be stale by now; spawn nothing that cannot start.
    const [unavailable] = await sandboxFailures([chosen]);
    if (unavailable) throw new Error(unavailable);
    // Checked before any provisioning and held: only a runner restart (new addon or option) can change it.
    const unable = runtimeAgentFailure(
      this.runtimePlugin(run.runUuid),
      chosen.agent,
    );
    if (unable)
      throw new DispatchBlocked(
        `agent ${chosen.alias ?? chosen.id}: ${unable}`,
        () => false,
      );
    // Resolve the run env once (the subject's env_vars + core BAKERS_* vars) and
    // inject it into BOTH the lifecycle hooks AND the agent run
    // env (BB-99). Reserved core keys always win; values may be sensitive so
    // only key names are ever logged.
    const env = await subject.env(chosen.agent);
    const ws = await subject.ensureWorkspace(this.runtimePlugin(run.runUuid));
    at.worktree = ws.path;
    if (subject.recordsPathEarly)
      await subject.runs.saveWorktree?.(run.runUuid, ws.path);
    // The record is the host's alone.
    if (ws.clone) saveRunClone({ ...ws.clone, runtime: runtime.alias });
    if (ws.clone?.stash || ws.clone?.setAside)
      this.logger.warn(
        {
          run: run.runUuid,
          stash: ws.clone.stash,
          setAside: ws.clone.setAside,
        },
        'run clone: uncommitted work of the previous run kept',
      );
    env.BAKERS_WORKTREE_PATH = ws.path;
    // The backend's own vars (Git config) join the run env; core keys still win.
    for (const [key, value] of Object.entries(ws.env ?? {})) {
      if (!isReservedEnvKey(key)) env[key] = value;
    }
    subject.checkWorkspace(ws);
    // From here on a sidecar may exist (BB-599), so any failure unwinds
    // through the subject's `afterFailure` before it propagates. What a thread
    // leaves is cleaned up by `failThread`, however far its start got.
    const launch = { started: false };
    try {
      await this.launch(subject, chosen, runtime, agentWhy, ws, env, launch);
    } catch (err) {
      if (!(subject instanceof ThreadSubject))
        await this.unwindDispatch(subject, ws, env, launch.started);
      throw err;
    }
  }

  /**
   * The part of a dispatch that can leave a sidecar or a worker behind
   * (BB-599): its caller unwinds it on any failure.
   */
  private async launch(
    subject: RunSubject,
    chosen: ResolvedAgent,
    runtimeChoice: SlotChoice,
    agentWhy: SlotChoice['reason'],
    ws: EnsuredWorkspace,
    env: Record<string, string>,
    launch: { started: boolean },
  ): Promise<void> {
    const { run } = subject;
    const runtime = await this.runtimeFor(runtimeChoice.alias);
    // Before the first hook, so this dispatch's hooks never run in an earlier runtime;
    // kept past the run: after_run, after_done and operator links still run there.
    // The checkout itself is no run's own, so a run in it decides nothing for others.
    if (ws.path !== this.checkoutRoot && !subject.isGuest) {
      this.config.runtime_isolation?.set(
        ws.path,
        runtimeTraits(this.runtimePlugin(run.runUuid)),
      );
      this.config.runtime_env_command?.set(
        ws.path,
        runtime.envCommand?.bind(runtime) ?? null,
      );
    }
    // Under a runtime with `envCommand` shell commands wait for `afterWrap`.
    const deferShell = runtime.envCommand !== undefined;
    await subject.beforeStart(ws, env, { deferShell });
    // Clear a leftover tab for THIS run id in a reused workspace before
    // starting it (BB-183): run-scoped so a still-open sibling run's tab is
    // never killed. A fresh dispatch has no matching tab yet → a quiet no-op;
    // a re-dispatch of the same run drops its stale duplicate before startRun
    // re-creates it. Sibling prior-state run tabs are left to the worktree reap.
    await subject.executor.cleanupRun(subject.sessionKey, run.runId);
    await this.cleanupRuntime(run.runUuid, run.runId);
    let prompt = subject.prompt();
    const runtimeText = subject.runtimeNote(this.runtimePlugin(run.runUuid));
    if (prompt && runtimeText) prompt += `\n\n${runtimeText}`;
    if (prompt && ws.clone)
      prompt += subject.cloneNote(ws.clone, this.lockedOf(run.runUuid));
    if (prompt) prompt += subject.contextNote();
    // BB-473 review round 2 (Critical 1): pinning the run's own UUID
    // unconditionally makes a re-dispatch of the same run — an existing,
    // supported path (see the cleanupRun comment above) — fail to launch,
    // because `claude`/`grok --session-id` refuse a session id that already
    // exists.
    //
    // BB-473 review round 4 (Critical 2): a `startedAt` time window is not
    // an identity — it can still select a SIBLING run's transcript that
    // happens to be newer than the bound, in the very worktree-keyed
    // directory this ticket exists to stop scanning by recency. Walking this
    // run's deterministic attempt family (attempt 0 == the run's own UUID)
    // and pinning the first member whose transcript does not already exist
    // gives dispatch a collision-free id AND gives finalise something to
    // select by that nothing outside this run can collide with — no
    // `sessionExists?` on the agent means every candidate reads as "free", so
    // an agent without the capability keeps pinning attempt 0 exactly as
    // before.
    const family = attemptFamily(run.runUuid);
    let pinnedSessionId: string | undefined;
    for (const candidate of family) {
      const exists =
        (await chosen.agent.sessionExists?.(ws.path, candidate)) ?? false;
      if (!exists) {
        pinnedSessionId = candidate;
        break;
      }
    }
    const { conversation } = subject;
    const identity = conversation
      ? { sessionId: conversation, resume: true }
      : pinnedSessionId
        ? { sessionId: pinnedSessionId }
        : undefined;
    // BB-473 round 4 (review round 3, Critical 1): captured BEFORE
    // `startRun` so it precedes any transcript the agent is about to write —
    // re-stamped into `bb_run.started_at` on every dispatch, including a
    // re-dispatch, as a tie-breaker for agents with no session mechanism at
    // all (codex, opencode). Sent as whole seconds, matching every other
    // timestamp this method writes (`heartbeat`, `closed_date`) — a
    // fractional-second ISO string is not one of the Drupal `timestamp`
    // field's accepted formats and the PATCH would be rejected (review round
    // 4, Critical 1).
    const dispatchedAt = Math.floor(Date.now() / 1000);
    const tools = chosen.agent.withoutConductorTools
      ? undefined
      : this.issueRunTools(run.runUuid, {
          worktreePath: ws.path,
          ...subject.toolBinding(),
        });
    const toolsUrl = tools
      ? (runtime.toolsUrl?.(tools.url) ?? tools.url)
      : undefined;
    const envInput = {
      key: {
        project: this.config.project,
        runtime: runtimeChoice.alias,
        harness: chosen.agent.id,
        alias: chosen.alias ?? chosen.id,
      },
      root: this.envRoot,
      files: this.envFiles,
      shell: process.env,
      declared: chosen.agent.secretEnv ?? [],
      runtimeOptsOutOfEnvFile:
        this.runtimePlugin(run.runUuid).runtimeEnvFile === false,
      modelAuthNames: Object.keys(chosen.agent.modelApi?.auth ?? {}),
    };
    // The runtime needs the secrets to prepare; the env additions depend on what it prepared.
    const { secrets } = resolveRunEnv(envInput);
    const plugins = await this.installPlugins(
      chosen,
      subject,
      secrets,
      ws.path,
    );
    Object.assign(env, plugins.env);
    const agentInfo = {
      ...(chosen.agent.installCommand
        ? { installCommand: chosen.agent.installCommand }
        : {}),
      ...(chosen.agent.modelApi ? { modelApi: chosen.agent.modelApi } : {}),
      ...(chosen.agent.proxyServices
        ? { proxyServices: chosen.agent.proxyServices }
        : {}),
      ...(chosen.agent.launchRequires
        ? { launchRequires: chosen.agent.launchRequires }
        : {}),
      secrets,
    };
    const isolates = this.runtimePlugin(run.runUuid).isolates === true;
    const runtimeRun = {
      uuid: run.runUuid,
      id: run.runId,
      ...subject.runtimeFields(ws.path),
    };
    const runtimeContext = await runtime.prepareRun?.(runtimeRun, agentInfo);
    if (runtimeContext?.env) Object.assign(env, runtimeContext.env);
    const preparation = runtimeContext
      ? await chosen.agent.prepareRun?.({
          ...runtimeContext,
          workspacePath: ws.path,
          env,
          secrets,
        })
      : undefined;
    if (preparation) Object.assign(env, preparation.env);
    Object.assign(
      env,
      resolveRunEnv({ ...envInput, isolated: !!runtimeContext, own: env }).env,
    );
    // An isolated run without its own clone would share the parent's Git data.
    if (isolates && !ws.clone)
      throw new Error(
        'the runtime isolates runs, but the workspace provides no run clone',
      );
    const locked = this.lockedOf(run.runUuid);
    // Nothing locked (a host run, or a runtime without a list): no worktree to check.
    const protectedPaths =
      locked.length > 0 ? protectedProjectPaths(ws.path, locked) : [];
    const command = chosen.agent.launchCommand(
      prompt,
      identity,
      ws.path,
      toolsUrl ? { url: toolsUrl } : undefined,
      env,
      plugins.args,
      isolates,
      subject.asksApprovals,
      subject.readOnly,
    );
    // Read after launchCommand: a warning may depend on what this launch got.
    const warnings = chosen.agent.launchWarnings;
    if (warnings?.length) {
      const alias = chosen.alias ?? chosen.id;
      for (const warning of warnings) {
        this.logger.info(
          {
            [subject.kind]: subject.label,
            run: run.runUuid,
            harness: chosen.agent.id,
            alias,
          },
          `${chosen.agent.id}/${alias}: ${warning}`,
        );
      }
    }
    // The token travels in the env, never in argv or the launch log.
    const runEnv = tools
      ? {
          ...env,
          [CONDUCTOR_URL_ENV]: toolsUrl as string,
          [CONDUCTOR_TOKEN_ENV]: tools.token,
        }
      : env;
    // A wrap failure fails the dispatch: an isolated run never falls back to the host.
    const wrapped = await runtime.wrap({
      command,
      env: runEnv,
      workspacePath: ws.path,
      ...(ws.clone
        ? {
            gitDir: ws.clone.gitDir,
            ...(ws.clone.shared
              ? { sharedObjects: join(ws.clone.parentGitDir, 'objects') }
              : {}),
          }
        : {}),
      run: runtimeRun,
      harness: chosen.agent.id,
      ...agentInfo,
      ...(runtimeContext
        ? {
            homePath: runtimeContext.homePath,
            readPaths: [
              ...(preparation?.readPaths ?? []),
              ...(isolates ? protectedPaths : []),
            ],
            writePaths: preparation?.writePaths ?? [],
            ...(preparation?.bindPaths?.length
              ? { bindPaths: preparation.bindPaths }
              : {}),
          }
        : {}),
      ...(isolates && !runtimeContext ? { readPaths: protectedPaths } : {}),
    });
    if (deferShell) await subject.afterWrap(ws);
    const input: SpawnRunInputBase = {
      ...subject.launchFields(),
      run: { uuid: run.runUuid, id: run.runId, handler: run.handler },
      workspacePath: ws.path,
      instructions: ws.instructions,
      command: wrapped.command,
      env: wrapped.env,
      ...(isolates && chosen.agent.herdrAgent
        ? { agent: chosen.agent.herdrAgent }
        : {}),
    };
    await subject.executor.startRun(input);
    launch.started = true;
    if (runtime.blockedHosts)
      this.blockWatch.set(run.runUuid, {
        runtime,
        run: runtimeRun,
        warned: new Set(),
      });
    this.logger.info(
      {
        [subject.kind]: subject.label,
        run: run.runUuid,
        state: subject.state,
        workspace: ws.path,
        // Key names only — env values may be sensitive (BB-99).
        envKeys: Object.keys(env),
        harness: chosen.agent.id,
        alias: chosen.alias ?? chosen.id,
        runtime: runtime.id,
        runtimeAlias: runtimeChoice.alias,
        runtimeReason: runtimeChoice.reason,
        agentReason: agentWhy,
        conductorOwner: subject.conductorOwner ?? 'unknown',
        // The launch with its options; the prompt is long and in the subject.
        launch: command.replace(shellQuote(prompt), "'<prompt>'"),
      },
      'dispatched run',
    );
    await this.recordChoices(
      subject,
      chosen.alias ?? chosen.id,
      agentWhy,
      runtimeChoice,
    );
    await subject.afterStart(runtimeChoice, isolates);
    // The conductor — not the agent — knows the per-run git worktree path, so
    // it persists `worktree_path` to bb_run here alongside the running state.
    // It also persists the chosen agent id (BB-144) for finalize footprint
    // routing.
    await subject.runs.markRunning(run.runUuid, {
      worktree_path: ws.path,
      agent: chosen.id,
      startedAt: dispatchedAt,
    });
    this.signalUi(ws.path);
  }

  /** The run's slot choices as a run note. Never fails the run. */
  private async recordChoices(
    subject: RunSubject,
    agent: string,
    agentWhy: SlotChoice['reason'],
    runtime: SlotChoice,
  ): Promise<void> {
    const owner = subject.conductorOwner
      ? `runner owner ${subject.conductorOwner}`
      : 'runner owner unknown';
    try {
      await subject.runs.appendRunNote?.(
        subject.run.runUuid,
        `agent ${agent} (${agentWhy}); runtime ${runtime.alias} (${runtime.reason}); ${owner}`,
      );
    } catch (err) {
      this.logger.warn(
        { [subject.kind]: subject.label, err: String(err) },
        'run note write failed',
      );
    }
  }

  /**
   * Stop what a failed dispatch started (BB-599): the worker if it was
   * launched, then the subject's own cleanup. Best-effort — it
   * never replaces the dispatch error the caller re-throws.
   */
  private async unwindDispatch(
    subject: RunSubject,
    ws: EnsuredWorkspace,
    env: Record<string, string>,
    launched: boolean,
  ): Promise<void> {
    const { runUuid, runId } = subject.run;
    this.revokeRunTools(runUuid);
    try {
      if (launched && subject.executor.capabilities().persistent) {
        try {
          await subject.executor.stopRun(subject.sessionKey);
        } catch (err) {
          this.logger.warn(
            { run: runUuid, err: String(err) },
            'agent stop failed',
          );
        }
        await this.closeRunTab(
          subject.executor,
          subject.sessionKey,
          runUuid,
          runId,
        );
      } else {
        await this.cleanupRuntime(runUuid, runId);
      }
      await subject.afterFailure(ws, env);
    } catch (err) {
      this.logger.warn(
        { run: runUuid, err: String(err) },
        'dispatch cleanup failed',
      );
    }
    this.runRuntimes.delete(runUuid);
  }

  async serve(signal?: AbortSignal) {
    await this.pollLoop(signal);
  }

  /**
   * True once this conductor's own checkout has been removed from disk (its
   * worktree was reaped while the process kept running). Such a conductor is a
   * pure liability: it still heartbeats and still claims runs, but every
   * dispatch fails — no git command and no relative path can resolve from a
   * deleted directory — so each claim burns one attempt and three of them park
   * the ticket behind the circuit breaker. Observed as 30 orphans claiming and
   * failing tickets they could never dispatch.
   */
  private checkoutGone(): boolean {
    return !existsSync(this.checkoutRoot);
  }

  private async pollLoop(signal?: AbortSignal) {
    while (!signal?.aborted) {
      if (this.checkoutGone()) {
        // Stop claiming and let the loop end — the process exits and the cron
        // reaper flips status to offline on lease expiry, same as any crash.
        // Deliberately NOT an offline write from here: the loop never owns that
        // transition (see the note at the end of this method).
        this.logger.error(
          { conductorId: this.id, workspace: this.checkoutRoot },
          'checkout is gone — stopping runner instead of claiming runs it cannot dispatch',
        );
        await this.queue.drain();
        return;
      }
      // Only produces: the loop never waits for the actions it enqueued.
      try {
        await this.produce();
      } catch (err) {
        this.logger.error(
          { conductorId: this.id, err: httpErrorText(err) },
          'tick failed',
        );
      }
      await sleep(this.config.poll_interval_ms, signal);
    }
    await this.queue.drain();
    // NB: the poll loop never writes status=offline itself. A graceful stop
    // (`bakers conductor stop`) writes offline directly server-side; a crash or
    // hard-kill leaves a stale lease that the Drupal cron reaper flips to
    // offline (bb_core cron → ConductorReaper). Liveness is thus always
    // derived from status + last_seen/lease_expires_at, never from the loop.
  }
}
