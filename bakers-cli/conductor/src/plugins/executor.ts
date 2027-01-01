import type { ConductorLogger } from '@bakers-build/core';
import type { ExposePort, UnexposePort } from './expose.js';
import type { ResolveLink } from './links.js';
import type { Ticket } from './remote.js';

export interface SpawnedSession {
  sessionRef: string;
}

export interface ExecutorCapabilities {
  persistent: boolean;
  /** Opens a thread's terminal at {@link SpawnThreadInput.worktree}. Without it a thread about a ticket opens in the checkout. */
  placesThreads?: boolean;
}

/** What every launch carries, whatever the run works on. */
export interface SpawnRunInputBase {
  run: { uuid: string; id: number; handler: string };
  workspacePath: string;
  instructions: { path: string; sha256: string; text: string } | null;
  command?: string;
  env?: Record<string, string>;
  /** The harness's herdr agent name, set only for an isolated run: the launcher carries it. */
  agent?: string;
}

/** The launch of a run that works on a ticket. */
export interface SpawnRunInput extends SpawnRunInputBase {
  ticket: {
    uuid: string;
    identifier: string;
    title: string;
    branchName: string;
    state: string;
    url?: string;
  };
}

/** The launch of a run that holds a thread's conversation. */
export interface SpawnThreadInput extends SpawnRunInputBase {
  thread: { uuid: string; title: string };
  /**
   * Where its terminal belongs: its own worktree, else its ticket's. Absent:
   * the main checkout. The agent may start elsewhere, in `workspacePath`.
   */
  worktree?: { path: string; branch: string; own: boolean };
}

/** The lifecycle-hook slots, keyed exactly like `config.hooks`. */
export type HookName =
  | 'after_create'
  | 'before_run'
  | 'after_run'
  | 'after_done'
  | 'on_freeze'
  | 'on_resume';

/**
 * What an addon hook listener receives (BB-599). One context object is
 * shared by every listener of one dispatch, so a key a `before_run` listener
 * adds to `env` reaches the next listener, that slot's shell hook and the
 * agent launch. Reserved keys (`BAKERS_*`, `BB_*`, `WORKSPACE_ROOT`, `TICKET_URL`) and
 * invalid entries are restored after each listener. `env` values may be
 * secret: never log them.
 *
 * At `after_run` and `after_done` the context is rebuilt from the current
 * ticket and the durable run record, not from a launch-time snapshot — a
 * listener must find what it started by `run.uuid`, not by a captured value.
 */
export interface HookListenerContext {
  /** Absolute path of the ticket's worktree (the hook's cwd). */
  worktreePath: string;
  ticket: Ticket;
  /** The run's state at start; at `after_done` the ticket's current state. */
  state: string;
  env: Record<string, string>;
  /** The run this slot belongs to; absent at `after_done` without a run. */
  run?: { uuid: string; id?: number };
}

/** A listener's callback for one slot. Awaited; a failure is logged, never fatal. */
export type HookListenerFn = (ctx: HookListenerContext) => void | Promise<void>;

export interface MachineRegistrationData {
  host_key?: string;
  machine_label?: string;
  connection_url?: string | null;
}

export interface ConductorStartContext {
  id: string;
  project: string;
  variant: string;
  /** The runner is not registered yet, so it cannot ask to join; absent when the server slot offers no VPN call. */
  vpn?: Pick<VpnAccess, 'session'>;
}

/** The preview transport settings the bakers server hands its runner. */
export interface PreviewSession {
  /** The preview zone; null: the server offers no previews. */
  zone: string | null;
  server_addr: string;
  server_port: number;
  /** frpc's `transport.protocol`: `wss` or `websocket`. */
  protocol: string;
  /** Present only when issued; it replaced the runner's earlier token. */
  token?: string | null;
}

/** The runner's preview calls on its bakers server, as this conductor. */
export interface PreviewAccess {
  session(issue: boolean): Promise<PreviewSession>;
  /** The server-assigned public host of a ticket's service. */
  host(ticket: string, key: string): Promise<string>;
}

export interface VpnSession {
  /** The workspace's VPN login server; null: the workspace names none. */
  login_server: string | null;
  /** This machine's UUID, which its own network tag carries; an older server sends none. */
  machine_uuid?: string | null;
  /** False: this machine's owner did not opt in, so a request to join is refused; an older server sends none. */
  may_join?: boolean;
  /** The local user SSH signs in as on this machine; an older server sends none, which means `bakers`. */
  ssh_user?: string;
  /** This machine's host name in the private network; null: its `machine_id` gives no valid one; an older server sends none. */
  host?: string | null;
}

/** The runner's VPN calls on its bakers server, as this conductor. */
export interface VpnAccess {
  session(): Promise<VpnSession>;
  /** Asks the workspace's VPN sync to admit this machine's waiting login; absent: not offered. */
  join?(loginId: string): Promise<void>;
}

/** What `runner_started` and `runner_check` listeners get. */
export interface RunnerContext {
  /** The conductor's registration id. */
  conductorId: string;
  /** This machine's `machine_id`; absent when `machine.config.js` has none. */
  machineId?: string;
  /** Absent when the server slot offers no VPN call. */
  vpn?: VpnAccess;
  /** `~/.bakers`. */
  home: string;
  /** Absent when the server slot offers no previews. */
  preview?: PreviewAccess;
  /**
   * Sends this machine's SSH or HTTPS address with the next heartbeat, for a
   * listener that learns it after registration. A configured `connection_url`
   * wins. Absent in `runner check`.
   */
  publishConnectionUrl?(url: string): void;
  /**
   * Sends whether this machine is in the private network with the next
   * heartbeat, also beside a configured `connection_url`; `null` there always
   * sends false. Absent in `runner check`.
   */
  publishVpnJoined?(joined: boolean): void;
  logger: Pick<ConductorLogger, 'info' | 'warn' | 'error'>;
}

/** What `daemon_started` listeners get. */
export interface DaemonContext {
  /** Where the running CLI resolves packages, for `loadBbConfig`. */
  resolveBases: string[];
  log: (line: string) => void;
}

/** One `runner check` row; `ok: false` fails the check. */
export interface RunnerCheckRow {
  text: string;
  ok: boolean;
}

/**
 * One addon contribution to the conductor `hooks` accumulator (BB-599): an
 * object with an optional function per lifecycle slot. Listeners run in
 * accumulator order, each before the slot's project shell hook.
 */
export type HookListener = { [K in HookName]?: HookListenerFn } & {
  before_conductor_start?: (
    machine: MachineRegistrationData,
    conductor: Readonly<ConductorStartContext>,
  ) => void | Promise<void>;
  /** Rewrites a link's local URL to a shared one; the first result wins. */
  resolve_link?: ResolveLink;
  /** Makes a discovered service reachable on the host for a tunnel; the first result wins. */
  expose_port?: ExposePort;
  /** Ends what `expose_port` started, once the service's tunnel is down. */
  unexpose_port?: UnexposePort;
  /**
   * Background work of `bakers daemon`, once per machine and only for addons in
   * the machine config. It may run until the daemon's process ends; a rejection
   * is logged and not retried.
   */
  daemon_started?: (ctx: DaemonContext) => void | Promise<void>;
  /** Starts what lives as long as the serving runner; `stop` runs on its way out. A failure is logged, never fatal. */
  runner_started?: (
    ctx: RunnerContext,
  ) => Promise<{ stop(): Promise<void> } | undefined>;
  /** Rows for `bakers runner check`. */
  runner_check?: (ctx: RunnerContext) => Promise<readonly RunnerCheckRow[]>;
  /** Names the listener in conductor logs. */
  id?: string;
};

/** Context for a hook invocation — carries the ticket for observable logging. */
export interface HookContext {
  /** The ticket identifier/uuid the hook is running for (log context). */
  ticket: string;
}

/**
 * What a lifecycle hook invocation DID (BB-237). The conductor's hook runner
 * never throws, but it does not swallow the outcome silently either: it reports
 * it, so a caller can record a failed provisioning hook against the run it is
 * about to dispatch instead of relying on a log line to survive (AC-6).
 * Reporting — rather than throwing — keeps the never-wedge property; boundedness
 * stays with the conductor's circuit breaker.
 */
export interface HookResult {
  /** The hook slot that was invoked. */
  hook: HookName;
  /** false when no command is configured for the slot — nothing ran. */
  ran: boolean;
  /** false ONLY when a configured command actually failed. */
  ok: boolean;
  /** The stringified failure; present iff `ok` is false. */
  error?: string;
}

/**
 * Outcome of a worktree teardown (BB-293).
 *
 * - `removed`        — the worktree was torn down on this host, or the prunable
 *                      admin entry it left behind was swept.
 * - `already_absent` — nothing to tear down: neither git nor the filesystem
 *                      still has it. A FINISHED teardown, not a failure.
 * - `unverified`     — it could not be resolved or removed and may still be on
 *                      disk; the reaper leaves the ticket on its work list.
 *
 * Replaces the former `boolean`, which could not distinguish "gone because we
 * removed it" from "gone before we got here" — the distinction the reaper needs
 * in order to record the absence rather than swallow it. The mapping preserves
 * the old semantics exactly: `removed` is the old `true`, `unverified` the old
 * `false`.
 */
export type WorktreeTeardown = 'removed' | 'already_absent' | 'unverified';

/** What {@link BbExecutor.openWorkspace} knows about the fresh worktree. */
export interface OpenWorkspaceContext {
  identifier: string;
  branch: string;
  title: string;
}

/**
 * The executor hosts terminals, nothing else: the workspace owns the worktree
 * and the conductor runs the lifecycle hooks. The two share only the worktree
 * path and branch, so any executor runs on any workspace.
 */
export interface BbExecutor {
  id: string;
  /** `persistent` = the agent lives in a hosted terminal; gates `stopRun`/`cleanupRun` only. */
  capabilities(): ExecutorCapabilities;
  /**
   * Present a freshly created worktree in the tool (panes, tabs, an open
   * layout). Optional: an executor without a UI surface omits it.
   *
   * The conductor calls it after `after_create`, before `before_run`, and ONLY
   * when the workspace reported the worktree as created (BB-237): the layout's
   * startup command may name what `after_create` builds, and re-applying it on
   * reuse would start a duplicate process on every reattach. Best-effort:
   * implementations log and swallow a failure so it never wedges dispatch.
   */
  openWorkspace?(path: string, ctx: OpenWorkspaceContext): Promise<void>;
  /**
   * A ticket's run always comes as {@link SpawnRunInput}; an executor of
   * `createThreadExecutor` only gets {@link SpawnThreadInput}.
   */
  startRun(input: SpawnRunInputBase): Promise<SpawnedSession>;
  /**
   * Signal the run's agent to stop. Called by the conductor's run-finalise pass
   * BEFORE it captures the agent transcript (BB-132), so a stop must not
   * destroy the log. For herdr this is a NO-OP: at finalise time the agent is
   * idle and its jsonl transcript is already fully written to disk, and the
   * subsequent {@link cleanupRun} tab-close kills the PTY (the agent dies with
   * it). The seam exists for executors whose agent outlives its UI surface.
   * Best-effort; gated by the conductor on `capabilities().persistent`.
   */
  stopRun(key: string): Promise<void>;
  /**
   * Tear down ONE run's hosted UI surface — for herdr, close only the tab whose
   * label carries the `#<runId>` token (`startRun` labels every tab
   * `<identifier> · <state> #<run.id>`), via `herdr tab close <tab_id>` (killing
   * that PTY). Run-scoped by design (BB-183): a sibling run's tab in the same
   * branch workspace — a still-open prior-state run or a concurrent re-claim —
   * and any non-run tab are left untouched. Called as the LAST finalisation step,
   * strictly after the transcript is captured, and again at dispatch to clear a
   * reused workspace's leftover tab for the run being (re-)started. No matching
   * tab → a quiet no-op. Does NOT touch the branch worktree (that is
   * {@link BbWorkspace.remove}). Best-effort: a failing tab-close is
   * swallowed and never aborts finalisation or dispatch. A no-op for
   * non-persistent executors. `key` is the ticket's branch, for a thread's run
   * the thread's UUID. An executor of `createThreadExecutor` throws when it
   * could not look for the terminal or close it: no worktree reap follows, so
   * the conductor keeps the run open and calls again.
   */
  cleanupRun(key: string, runId: number): Promise<void>;
  /**
   * Whether the thread `key` (its UUID) still has its terminal. Optional; asked
   * only of an executor of `createThreadExecutor`, on every tick. Two misses in a
   * row end the thread for good, so throw when the client cannot be asked or its
   * answer cannot be read. Without it a thread runs until its owner ends it.
   */
  hasTerminal?(key: string): Promise<boolean>;
  /**
   * Close what the tool shows in a closed ticket's worktree, just before the
   * workspace removes it. Optional; called on every removal attempt, never for
   * the main checkout. The executor limits its own duration: the removal waits.
   * A throw is logged and does not hold up the removal.
   */
  beforeWorktreeRemoval?(worktreePath: string): Promise<void>;
  /**
   * Close the branch's hosted workspace once the reaper has torn its worktree
   * down (`removed` or `already_absent`), whichever workspace addon did it.
   * Optional; called only for a persistent executor. `false` = not safe yet
   * (e.g. focused with nowhere to move focus): the ticket stays on the reap
   * list and the next reap retries. A workspace that holds anything besides
   * bakers terminals is kept, reported, and counts as `true`.
   */
  closeWorkspace?(branch: string, worktreePath?: string): Promise<boolean>;
  /**
   * Close workspaces left over by earlier versions, whose tickets are already
   * cleaned up. Optional; the reaper runs it once per process for a persistent
   * executor and again on later passes while it returns `false`.
   */
  sweepWorkspaces?(): Promise<boolean>;
}
