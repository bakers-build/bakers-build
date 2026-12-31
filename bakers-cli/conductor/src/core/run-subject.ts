import type { BbAgent } from '../plugins/agent.js';
import type { BbExecutor } from '../plugins/executor.js';
import type { ResolvedAgent } from '../plugins/plugins.js';
import type { BbRemote, ClaimedRunBase } from '../plugins/remote.js';
import type { RuntimePlugin, RuntimeRun } from '../plugins/runtime.js';
import type { SlotChoice } from '../plugins/slot-catalog.js';
import type { ToolBinding } from '../plugins/tools.js';
import type { EnsuredWorkspace } from '../plugins/workspace.js';

/** Where the run's record is written; what a kind has no use for is absent. */
export type RunWrites = Pick<BbRemote, 'markRunning' | 'markFailed'> &
  Partial<Pick<BbRemote, 'saveWorktree' | 'savePlugins' | 'appendRunNote'>>;

/**
 * What a claimed run works on. The conductor's dispatch knows it only by this
 * class: it calls {@link load} first, then the choices, the workspace and the
 * steps, in the order they are declared here.
 */
export abstract class RunSubject<R extends ClaimedRunBase = ClaimedRunBase> {
  constructor(readonly run: R) {}

  /** What log lines call it, e.g. `ticket`. */
  abstract readonly kind: string;
  /** Its uuid: the lane its work runs in and the key it is held under. */
  abstract readonly key: string;
  /** Its readable name in log lines. */
  abstract get label(): string;
  /** What the executor finds its hosted sessions by; a ticket's branch. */
  abstract get sessionKey(): string;
  /** Hosts this run's terminal. */
  abstract get executor(): BbExecutor;
  abstract get runs(): RunWrites;

  /** Whether an agent set to bypass approvals follows its harness's own settings instead. */
  get asksApprovals(): boolean {
    return false;
  }

  /** Whether the agent must start without write access. */
  get readOnly(): boolean {
    return false;
  }

  /** Whether it works in a worktree of something else, whose runtime settings it leaves alone. */
  get isGuest(): boolean {
    return false;
  }

  /** Whether the workspace's path is recorded before the agent starts, not only once it runs. */
  get recordsPathEarly(): boolean {
    return true;
  }

  /** The agent's own ID of the conversation this run goes on with; none: it begins one. */
  get conversation(): string | undefined {
    return undefined;
  }

  get state(): string {
    return this.run.stateAtStart;
  }

  /** Display name of the conductor's owner, when known. */
  get conductorOwner(): string | undefined {
    return undefined;
  }

  /** Reads the subject; everything below may rely on it. */
  abstract load(): Promise<void>;
  abstract chooseAgent(): {
    agent: ResolvedAgent;
    reason: SlotChoice['reason'];
  };
  abstract chooseRuntime(): SlotChoice;
  /** The run env before the workspace, the plugins and the runtime add theirs. */
  abstract env(agent: BbAgent): Promise<Record<string, string>>;
  abstract ensureWorkspace(runtime: RuntimePlugin): Promise<EnsuredWorkspace>;

  /** Throws when the agent could not work in this workspace. */
  checkWorkspace(_ws: EnsuredWorkspace): void {}

  /**
   * Before the launch is prepared. `env` is the run env itself, so a change
   * reaches the agent. `deferShell`: shell commands wait for {@link afterWrap},
   * because the environment they belong in does not exist yet.
   */
  async beforeStart(
    _ws: EnsuredWorkspace,
    _env: Record<string, string>,
    _opts: { deferShell: boolean },
  ): Promise<void> {}

  abstract prompt(): string;

  /** What the prompt says about the runtime. */
  runtimeNote(runtime: RuntimePlugin): string | undefined {
    return runtime.prompt;
  }

  /** What the prompt says about a workspace that is a run clone. */
  cloneNote(
    _clone: NonNullable<EnsuredWorkspace['clone']>,
    _locked: string[],
  ): string {
    return '';
  }

  /** The end of the prompt, after everything else it says. */
  contextNote(): string {
    return '';
  }

  /** What the run's tools know beside the worktree. */
  toolBinding(): Omit<ToolBinding, 'worktreePath'> {
    return {};
  }

  /** What the runtime knows beside the run. */
  runtimeFields(_worktreePath: string): Omit<RuntimeRun, 'uuid' | 'id'> {
    return {};
  }

  /** The runtime is ready, the agent not started; only with `deferShell`. */
  async afterWrap(_ws: EnsuredWorkspace): Promise<void> {}

  /** What `executor.startRun` gets beside the shared fields. */
  launchFields(): object {
    return {};
  }

  /** The agent runs; never throws. */
  async afterStart(_runtime: SlotChoice, _isolates: boolean): Promise<void> {}

  /** The dispatch failed once a workspace existed; its session is stopped. Not called for a thread. */
  async afterFailure(
    _ws: EnsuredWorkspace,
    _env: Record<string, string>,
  ): Promise<void> {}

  /** The dispatch succeeded. */
  onDispatched(): void {}

  /** The dispatch is held until a person acts; never throws. */
  async onHeld(_message: string): Promise<void> {}
}
