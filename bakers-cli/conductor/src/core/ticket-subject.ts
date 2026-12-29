import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { basename, dirname, join } from 'node:path';
import {
  type ConductorLogger,
  DispatchBlocked,
  loadRunClone,
} from '@bakers-build/core';
import { DEFAULT_AGENT_PROMPT } from '../config.js';
import type { BbAgent } from '../plugins/agent.js';
import type {
  BbExecutor,
  HookListenerContext,
  HookName,
  HookResult,
  SpawnRunInput,
} from '../plugins/executor.js';
import {
  agentReason,
  type ResolvedAgent,
  resolveAgent,
} from '../plugins/plugins.js';
import type { BbRemote, ClaimedRun, Ticket } from '../plugins/remote.js';
import type { RuntimePlugin } from '../plugins/runtime.js';
import {
  type SlotCatalog,
  type SlotChoice,
  selectSlot,
} from '../plugins/slot-catalog.js';
import type { BbWorkspace, EnsuredWorkspace } from '../plugins/workspace.js';
import type { ConductorFileConfig } from '../types.js';
import {
  ensureBaseBranch,
  pickUpThreadBranch,
  THREAD_BRANCH_PREFIX,
} from './base-branch.js';
import type { HoldNotices } from './hold-notice.js';
import { RunSubject } from './run-subject.js';
import { assertClonable, ticketWorktree } from './thread-worktree.js';

/**
 * Where a conductor keeps its own record of which worktrees have a
 * successfully completed `after_create` (BB-663), beside its config file —
 * same pattern as `frozenStateFile` — rather than inside the worktree. An
 * in-tree marker gets picked up by a stray `git add -A`/commit (review F1):
 * once merged, every checkout of that commit then LOOKS bootstrapped and
 * silently skips `after_create` forever. Keyed by worktree path, not by
 * conductor instance, so it survives both a conductor restart and a fresh
 * `Conductor` object dispatching into the same path.
 */
export function bootstrapStateFileOf(config: ConductorFileConfig): string {
  const file = config.config_path;
  return join(dirname(file), `${basename(file, '.js')}.bootstrapped.json`);
}

function loadBootstrapState(file: string): Record<string, boolean> {
  if (!existsSync(file)) return {};
  try {
    return JSON.parse(readFileSync(file, 'utf8'));
  } catch {
    return {};
  }
}

function hasSucceededAfterCreate(file: string, worktreePath: string): boolean {
  return loadBootstrapState(file)[worktreePath] === true;
}

/** Best-effort, like `saveFrozenSeen`: an unwritable state file must not wedge dispatch. */
export function recordAfterCreateOutcome(
  file: string,
  worktreePath: string,
  ok: boolean,
): void {
  try {
    const state = loadBootstrapState(file);
    if (ok) state[worktreePath] = true;
    else delete state[worktreePath];
    mkdirSync(dirname(file), { recursive: true });
    writeFileSync(file, `${JSON.stringify(state)}\n`);
  } catch {
    // best-effort: a later dispatch simply re-runs after_create.
  }
}

function renderPrompt(
  template: string,
  values: {
    identifier: string;
    state: string;
    runUuid: string;
    ticketUuid: string;
  },
): string {
  return template
    .replaceAll('{identifier}', values.identifier)
    .replaceAll('{state}', values.state)
    .replaceAll('{run_uuid}', values.runUuid)
    .replaceAll('{ticket_uuid}', values.ticketUuid);
}

/** What the ticket steps use of their conductor. */
export interface TicketHost {
  id: string;
  config: ConductorFileConfig;
  remote: BbRemote;
  executor: BbExecutor;
  workspace: BbWorkspace;
  agents: ResolvedAgent[];
  runtimes: SlotCatalog<RuntimePlugin>;
  logger: ConductorLogger;
  checkoutRoot: string;
  holdNotices: HoldNotices;
  frozen: {
    has(ticketUuid: string): boolean;
    forget(ticketUuid: string): void;
  };
  /**
   * The open threads with their terminal at the ticket, each with the worktree its
   * agent works in, if any; absent where threads have no place at tickets.
   */
  threadsAt?(ticketUuid: string): Promise<{ worktree?: string }[]>;
  /** Runs git work of the checkout one at a time. */
  serialGit<T>(fn: () => Promise<T>): Promise<T>;
  runEnv(
    t: Ticket,
    runUuid: string,
    state: string,
    agent: BbAgent,
  ): Promise<Record<string, string>>;
  /** One lifecycle slot, listeners first; never throws. */
  runSlot(
    name: HookName,
    cwd: string,
    ticketRef: string,
    ctx: HookListenerContext | undefined,
    shellEnv: Record<string, string>,
    parts?: { listeners?: boolean; shell?: boolean },
  ): Promise<HookResult>;
}

/** A run that works on a ticket: its branch, worktree, lifecycle hooks and freeze. */
export class TicketSubject extends RunSubject<ClaimedRun> {
  readonly kind = 'ticket';
  readonly key: string;
  private ticket: Ticket | undefined;
  private context: HookListenerContext | undefined;
  /** The env as the listeners left it, for the deferred shell hooks. */
  private hookEnv: Record<string, string> = {};
  /** The listeners' `after_create` result; absent: the slot did not run. */
  private listened: HookResult | undefined;
  private resumes = false;

  constructor(
    run: ClaimedRun,
    private readonly host: TicketHost,
  ) {
    super(run);
    this.key = run.ticketUuid;
  }

  private get t(): Ticket {
    if (!this.ticket) throw new Error('the ticket is not loaded');
    return this.ticket;
  }

  get label(): string {
    return this.t.identifier;
  }

  get sessionKey(): string {
    return this.t.branchName;
  }

  get executor(): BbExecutor {
    return this.host.executor;
  }

  get runs(): BbRemote {
    return this.host.remote;
  }

  override get state(): string {
    return this.t.state;
  }

  override get conductorOwner(): string | undefined {
    return this.t.conductorOwner;
  }

  async load(): Promise<void> {
    const fetched = await this.host.remote.getTicket(this.run.ticketUuid);
    // JSON:API can return the pre-transition state; the run knows the state it was started for.
    this.ticket = {
      ...fetched,
      state: this.run.stateAtStart || fetched.state,
    };
  }

  chooseAgent(): { agent: ResolvedAgent; reason: SlotChoice['reason'] } {
    const { config, agents } = this.host;
    // Resolve the ticket alias and machine defaults, or the project selection hook.
    // The project's select_agent wins; then the machine's agents select.
    const agentCatalog = config.catalogs?.agent;
    if (!config.selectAgent && agentCatalog?.select) {
      const pick = selectSlot(agentCatalog, this.t);
      const agent = agents.find((a) => (a.alias ?? a.id) === pick.alias);
      if (!agent) throw new Error(`agent alias '${pick.alias}' is not loaded`);
      return { agent, reason: pick.reason };
    }
    const agent = resolveAgent(agents, this.t, {
      selectAgent: config.selectAgent,
      routes: config.routes,
      defaultAgent: config.default_agent,
      warn: this.warn,
    });
    return {
      agent,
      reason: config.selectAgent
        ? 'function'
        : agentReason(this.t, agent.alias ?? agent.id, config.routes),
    };
  }

  /**
   * An unknown alias throws and fails the run. A label may choose a runtime
   * that does not isolate only where the machine allows it.
   */
  chooseRuntime(): SlotChoice {
    const { config, runtimes } = this.host;
    return selectSlot(runtimes, this.t, {
      labelAllowed: (alias) =>
        runtimes.entries[alias]?.isolates === true ||
        config.allow_unsandboxed === true,
      denied:
        'does not isolate runs; ignored (set allow_unsandboxed to allow it)',
      warn: this.warn,
    });
  }

  private readonly warn = (message: string) =>
    this.host.logger.warn({ ticket: this.t.identifier }, message);

  env(agent: BbAgent): Promise<Record<string, string>> {
    return this.host.runEnv(
      this.t,
      this.run.runUuid,
      this.run.stateAtStart,
      agent,
    );
  }

  ensureWorkspace(runtime: RuntimePlugin): Promise<EnsuredWorkspace> {
    const { t } = this;
    const { checkoutRoot, logger, workspace } = this.host;
    return this.host.serialGit(async () => {
      await this.assertNoThreadMoved(runtime);
      // A missing base is created (the parent's branch) or stops the run here, never a silent fallback.
      await ensureBaseBranch(checkoutRoot, t, logger);
      await pickUpThreadBranch(checkoutRoot, t.branchName);
      if (runtime.isolates && t.branchName.startsWith(THREAD_BRANCH_PREFIX))
        await assertClonable(checkoutRoot, t.branchName);
      return workspace.ensure(
        t.identifier,
        t.branchName,
        t.baseBranch ? `origin/${t.baseBranch}` : undefined,
        {
          clone: runtime.isolates === true,
          // Only a runtime that states `shared` overrides the workspace option.
          ...(runtime.shared !== undefined && { shared: runtime.shared }),
        },
      );
    });
  }

  /** Holds the run where it would turn the worktree under an open thread into a run clone, or back. */
  private async assertNoThreadMoved(runtime: RuntimePlugin): Promise<void> {
    const { t } = this;
    const isolates = runtime.isolates === true;
    const path = await this.worktreeUnderThread(isolates);
    if (!path) return;
    throw new DispatchBlocked(
      `a thread about ${t.identifier} is open, and this run would move the worktree ${path} ${isolates ? 'into' : 'out of'} a sandbox. End the thread; the run then starts by itself.`,
      async () => !(await this.worktreeUnderThread(isolates)),
      true,
    );
  }

  /** The worktree a run would move into or out of a sandbox while a thread is open at it. */
  private async worktreeUnderThread(
    isolates: boolean,
  ): Promise<string | undefined> {
    const { t, host } = this;
    if (!host.threadsAt) return undefined;
    const path = await ticketWorktree(host.checkoutRoot, t.branchName);
    // A clone takes the folder whatever is checked out there; a clone itself always has the branch.
    if (path ? !!loadRunClone(path) === isolates : !isolates) return undefined;
    const threads = await host.threadsAt(t.uuid);
    return threads.length
      ? (path ?? threads.find((thread) => thread.worktree)?.worktree)
      : undefined;
  }

  /**
   * The default prompt sends the agent to ./WORKFLOW.md: without the file it
   * would idle, so fail the dispatch (markFailed shows why); an own prompt runs.
   */
  override checkWorkspace(ws: EnsuredWorkspace): void {
    if (!ws.instructions && this.host.config.prompt === DEFAULT_AGENT_PROMPT) {
      throw new Error(
        `WORKFLOW.md missing in ${ws.path}: the default prompt sends the agent to ./WORKFLOW.md. ` +
          'Add the file or set an own prompt in the project config.',
      );
    }
  }

  /**
   * BB-599: one listener context per dispatch. Its `env` IS the run env, so
   * what a listener adds reaches later listeners, the shell hooks and
   * `startRun`.
   */
  private contextOf(
    ws: EnsuredWorkspace,
    env: Record<string, string>,
  ): HookListenerContext {
    this.context ??= {
      worktreePath: ws.path,
      ticket: this.t,
      state: this.run.stateAtStart,
      env,
      run: { uuid: this.run.runUuid, id: this.run.runId },
    };
    return this.context;
  }

  private settleAfterCreate(
    ws: EnsuredWorkspace,
    provisioning: HookResult,
  ): void {
    recordAfterCreateOutcome(
      bootstrapStateFileOf(this.host.config),
      ws.path,
      provisioning.ok,
    );
    // AC-6: an agent is never dispatched into a worktree whose bootstrap failed
    // without that being visible. Dispatch is NOT withheld — runHook's
    // never-throw contract exists so a hook cannot wedge a run, and withholding
    // would re-introduce that wedge — so the failure is recorded against the run
    // instead (ticket + run + hook + workspace + err) and the run proceeds.
    // Boundedness stays with the existing circuit breaker.
    if (!provisioning.ok) {
      this.host.logger.error(
        {
          hook: provisioning.hook,
          ticket: this.t.identifier,
          run: this.run.runUuid,
          workspace: ws.path,
          err: provisioning.error,
        },
        'lifecycle hook failed',
      );
    }
  }

  /**
   * Lifecycle hooks are conductor-owned + best-effort (BB-84): `runSlot` never
   * throws, so no hook can abort dispatch or wedge a run in `claimed`. It runs
   * the addon listeners first under the same rule (BB-599). Both get the
   * resolved run env so a setup/pre hook sees the same vars (e.g. a DB DSN)
   * the agent does (BB-99).
   *
   * Under a runtime with `envCommand` the shell hooks run in the environment
   * `wrap` ensures (a sandbox): their shell part waits until after `wrap`; the
   * listeners stay here, so their env edits still reach the launch.
   */
  override async beforeStart(
    ws: EnsuredWorkspace,
    env: Record<string, string>,
    { deferShell }: { deferShell: boolean },
  ): Promise<void> {
    const { t, host } = this;
    const ctx = this.contextOf(ws, env);
    const early = deferShell ? { shell: false } : {};
    // BB-237 / BB-663: `after_create` runs when the worktree was just
    // created OR this worktree has no record of a successful `after_create`.
    // `created` alone answers "was this worktree born just now?", which is
    // not the question dispatch needs answered — a worktree whose bootstrap
    // aborted, an interrupted earlier run, or a hand-made `git worktree add`
    // all exist WITHOUT being provisioned, and under a creation-only gate
    // they never got another chance (BB-237). But the inverse bug is just
    // as real: a worktree whose `after_create` already succeeded got the
    // hook re-run on EVERY later dispatch, because the conductor tracked no
    // outcome at all — every workflow step re-ran the project bootstrap
    // (BB-663). The record lives beside the conductor's own config file,
    // keyed by worktree path (not inside the worktree — review F1 — and not
    // in conductor memory, so it survives a conductor restart). `created`
    // always wins over a leftover record: `reapOne` clears it on `after_done`
    // (review F2), so a worktree torn down and reopened bootstraps again too.
    const bootstrapped =
      !ws.created &&
      hasSucceededAfterCreate(bootstrapStateFileOf(host.config), ws.path);
    this.listened = bootstrapped
      ? undefined
      : await host.runSlot(
          'after_create',
          ws.path,
          t.identifier,
          ctx,
          env,
          early,
        );
    if (this.listened && !deferShell) this.settleAfterCreate(ws, this.listened);
    // BB-237: open the fresh worktree in the executor HERE — after `after_create`,
    // before the run starts. The layout's startup command names the bakers CLI
    // that `after_create` builds; applied inside `workspace.ensure()` (where it
    // used to live) it necessarily fired first, so a self-hosting checkout had
    // to paper over the ordering with a sentinel wait loop inside the pane
    // command. Ordering the two correctly removes the need for any handshake.
    //
    // Gated on `ws.created` — DELIBERATELY narrower than the `after_create` gate
    // right above it, which is convergent (a worktree can exist without ever
    // having been provisioned). Only a fresh create has an initial pane to lay
    // out; re-applying on reuse would start a duplicate editor on reattach.
    // Optional on the contract, so a workspace with no layout concept is a
    // no-op. Best-effort by contract: implementations swallow their own errors.
    if (ws.created) {
      await host.executor.openWorkspace?.(ws.path, {
        identifier: t.identifier,
        branch: t.branchName,
        title: t.title,
      });
    }
    // Its `on_freeze` ran in this worktree; a new one has nothing to resume.
    this.resumes = !ws.created && host.frozen.has(t.uuid);
    if (this.resumes)
      await host.runSlot('on_resume', ws.path, t.identifier, ctx, env, early);
    if (!this.resumes || !deferShell) host.frozen.forget(t.uuid);
    await host.runSlot('before_run', ws.path, t.identifier, ctx, env, early);
    // The deferred shell hooks get the env as the listeners left it, not the launch's additions.
    this.hookEnv = { ...env };
  }

  prompt(): string {
    return renderPrompt(this.host.config.prompt, {
      identifier: this.t.identifier,
      state: this.t.state || 'qualification',
      runUuid: this.run.runUuid,
      ticketUuid: this.t.uuid,
    });
  }

  override cloneNote(
    clone: NonNullable<EnsuredWorkspace['clone']>,
    locked: string[],
  ): string {
    const note =
      '\n\nRuntime context: fresh clone of the ticket branch. ' +
      'Commit before you end; untracked files stay, other uncommitted changes come back as a stash. ' +
      'forge_push transfers and pushes your commits; forge_fetch refreshes origin refs. ' +
      (locked.length === 0 ? '' : `Read-only here: ${locked.join(', ')}. `) +
      'forge_update_branch merges the target into your branch; follow its sync: in_place, run the returned git merge --ff-only; conflict, resolve it in the run; if Git cannot write a read-only path, stop and report it.';
    const stashed = clone.stash?.paths.length;
    return stashed
      ? `${note}\nstash@{0} holds the previous run's uncommitted changes (${stashed} file${stashed === 1 ? '' : 's'}): review with git stash show -p, then apply or drop it.`
      : note;
  }

  override toolBinding() {
    return { ticket: this.t };
  }

  override runtimeFields(worktreePath: string) {
    const { uuid, identifier } = this.t;
    return { ticket: { uuid, identifier, worktreePath } };
  }

  /** The shell hooks that waited for the runtime's environment. */
  override async afterWrap(ws: EnsuredWorkspace): Promise<void> {
    const { t, host, listened, context: ctx } = this;
    const hookEnv = this.hookEnv;
    const late = { listeners: false };
    if (listened) {
      const shell = await host.runSlot(
        'after_create',
        ws.path,
        t.identifier,
        ctx,
        hookEnv,
        late,
      );
      this.settleAfterCreate(
        ws,
        listened.ok
          ? shell
          : {
              ...listened,
              ...(shell.ok
                ? {}
                : { error: `${shell.error}; ${listened.error}` }),
            },
      );
    }
    if (this.resumes) {
      await host.runSlot(
        'on_resume',
        ws.path,
        t.identifier,
        ctx,
        hookEnv,
        late,
      );
      host.frozen.forget(t.uuid);
    }
    await host.runSlot('before_run', ws.path, t.identifier, ctx, hookEnv, late);
  }

  override launchFields(): Pick<SpawnRunInput, 'ticket'> {
    const { t } = this;
    return {
      ticket: {
        uuid: t.uuid,
        identifier: t.identifier,
        title: t.title,
        branchName: t.branchName,
        state: t.state,
        ...(t.issueUrl ? { url: t.issueUrl } : {}),
      },
    };
  }

  /** A ticket comment when a label put the run on a runtime that does not isolate. */
  override async afterStart(
    runtime: SlotChoice,
    isolates: boolean,
  ): Promise<void> {
    const { siteTools } = this.host.remote;
    if (isolates || runtime.reason !== 'label' || !siteTools) return;
    const owner = this.t.conductorOwner
      ? `runner owner ${this.t.conductorOwner}`
      : 'runner owner unknown';
    try {
      await siteTools.call('bakers_comment_create', {
        ticket: this.t.identifier,
        type: 'comment',
        body: `Run ${this.run.runUuid} uses runtime '${runtime.alias}', chosen by the label ${runtime.label ?? `runtime:${runtime.alias}`}; it is unsandboxed (does not isolate the run). ${owner}.`,
      });
    } catch (err) {
      this.host.logger.warn(
        { ticket: this.t.identifier, err: String(err) },
        'unsandboxed comment failed',
      );
    }
  }

  /** From the first listener on a sidecar may exist, so `after_run` stops it (BB-599). */
  override async afterFailure(
    ws: EnsuredWorkspace,
    env: Record<string, string>,
  ): Promise<void> {
    const ctx = this.contextOf(ws, env);
    await this.host.runSlot(
      'after_run',
      ws.path,
      this.t.identifier,
      ctx,
      ctx.env,
    );
  }

  override onDispatched(): void {
    this.host.holdNotices.clear(this.key);
  }

  override onHeld(message: string): Promise<void> {
    return this.host.holdNotices.show(
      this.key,
      message,
      this.host.id,
      this.host.remote.siteTools,
    );
  }
}
