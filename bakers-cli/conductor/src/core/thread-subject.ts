import type { BbExecutor, SpawnThreadInput } from '../plugins/executor.js';
import type { ResolvedAgent } from '../plugins/plugins.js';
import type {
  ClaimedThreadRun,
  Thread,
  ThreadRemote,
} from '../plugins/remote.js';
import { hostRuntime, type RuntimePlugin } from '../plugins/runtime.js';
import type { SlotCatalog, SlotChoice } from '../plugins/slot-catalog.js';
import type { ToolBinding } from '../plugins/tools.js';
import type { EnsuredWorkspace } from '../plugins/workspace.js';
import type { ConductorFileConfig } from '../types.js';
import { RunSubject } from './run-subject.js';

/** What the thread steps use of their conductor. */
export interface ThreadHost {
  config: ConductorFileConfig;
  threads: ThreadRemote;
  /** Absent: the executor addon has no place for threads. */
  executor: BbExecutor | undefined;
  agents: ResolvedAgent[];
  runtimes: SlotCatalog<RuntimePlugin>;
  checkoutRoot: string;
  /** The core run env of a project, without anything of a ticket. */
  projectEnv(project: Thread, runUuid: string): Promise<Record<string, string>>;
}

/**
 * A run that holds a conversation: the default agent in the project checkout,
 * on the host. It has no worktree, branch, lifecycle hook or transcript.
 */
export class ThreadSubject extends RunSubject<ClaimedThreadRun> {
  readonly kind = 'thread';
  readonly key: string;
  // A failed run ends its thread, so there is nothing to hold for a retry.
  override readonly retried = false;
  private thread: Thread | undefined;

  constructor(
    run: ClaimedThreadRun,
    private readonly host: ThreadHost,
  ) {
    super(run);
    this.key = run.threadUuid;
  }

  private get t(): Thread {
    if (!this.thread) throw new Error('the thread is not loaded');
    return this.thread;
  }

  get label(): string {
    return this.t.title;
  }

  get sessionKey(): string {
    return this.key;
  }

  get executor(): BbExecutor {
    const { executor, config } = this.host;
    if (!executor)
      throw new Error(`executor ${config.executor.id} cannot host threads`);
    return executor;
  }

  get runs(): ThreadRemote {
    return this.host.threads;
  }

  async load(): Promise<void> {
    // Throws before anything is started.
    void this.executor;
    this.thread = await this.host.threads.get(this.key);
    if (!this.thread.projectId)
      throw new Error('the project of the thread is not readable');
  }

  /** The machine's default agent: labels, states and `priority` need a ticket. */
  chooseAgent(): { agent: ResolvedAgent; reason: SlotChoice['reason'] } {
    const { config, agents } = this.host;
    const byAlias = (alias: string | undefined) =>
      alias === undefined ? undefined : agents.find((a) => a.alias === alias);
    const routed = byAlias(config.routes?.default?.['*']);
    const agent = routed ?? byAlias(config.default_agent) ?? agents[0];
    if (!agent) throw new Error('no agent configured');
    if (!agent.agent.holdsConversation)
      throw new Error(
        `agent ${agent.alias ?? agent.id} cannot hold a conversation, so it cannot run a thread`,
      );
    return { agent, reason: routed ? 'default-route' : 'fallback' };
  }

  chooseRuntime(): SlotChoice {
    return { alias: 'system', reason: 'fallback' };
  }

  /** Where runs are isolated, `yolo` was chosen for the sandbox and not for this host. */
  override get asksApprovals(): boolean {
    const { config, runtimes } = this.host;
    return (
      config.allow_unsandboxed !== true &&
      Object.values(runtimes.entries).some((r) => r.isolates)
    );
  }

  env(): Promise<Record<string, string>> {
    return this.host.projectEnv(this.t, this.run.runUuid);
  }

  async ensureWorkspace(): Promise<EnsuredWorkspace> {
    return {
      path: this.host.checkoutRoot,
      instructions: null,
      created: false,
    };
  }

  prompt(): string {
    const { title, projectName } = this.t;
    return [
      `This is a thread, a conversation with the person at this terminal. Its title is ${JSON.stringify(title)}, its project is ${JSON.stringify(projectName ?? this.host.config.project)}.`,
      "You are in the project's own checkout, which that person uses too. No ticket and no workflow applies here: skip project instructions that are about working on a ticket, such as WORKFLOW.md.",
      'Read and explain, but change no code, branch or worktree. When something should change, propose a ticket for it and create it once the person agrees.',
      'Start by asking what they want to know, unless the title already asks it.',
    ].join('\n\n');
  }

  /** The host's own text is about a worktree; one the machine configured stays. */
  override runtimeNote({ prompt }: RuntimePlugin): string | undefined {
    return prompt === hostRuntime.prompt ? undefined : prompt;
  }

  override toolBinding(): Omit<ToolBinding, 'worktreePath'> {
    const { projectId, workspaceId } = this.t;
    return {
      project: {
        id: projectId as string,
        ...(workspaceId ? { workspaceId } : {}),
      },
    };
  }

  override launchFields(): Pick<SpawnThreadInput, 'thread'> {
    const { uuid, title } = this.t;
    return { thread: { uuid, title } };
  }
}
