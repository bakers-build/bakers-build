import type { BbExecutor, SpawnThreadInput } from '../plugins/executor.js';
import type { ResolvedAgent } from '../plugins/plugins.js';
import type {
  ClaimedThreadRun,
  KeptWorktree,
  Thread,
  ThreadRemote,
} from '../plugins/remote.js';
import { hostRuntime, type RuntimePlugin } from '../plugins/runtime.js';
import type { SlotCatalog, SlotChoice } from '../plugins/slot-catalog.js';
import type { ToolBinding } from '../plugins/tools.js';
import type { EnsuredWorkspace } from '../plugins/workspace.js';
import type { ConductorFileConfig } from '../types.js';
import { RunSubject, type RunWrites } from './run-subject.js';
import {
  createThreadWorktree,
  removeThreadWorktree,
  type ThreadWorktreeHost,
  threadBase,
} from './thread-worktree.js';

/** What the thread steps use of their conductor. */
export interface ThreadHost extends ThreadWorktreeHost {
  config: ConductorFileConfig;
  threads: ThreadRemote;
  /** Absent: the executor addon has no place for threads. */
  executor: BbExecutor | undefined;
  agents: ResolvedAgent[];
  runtimes: SlotCatalog<RuntimePlugin>;
  /** Runs git work of the checkout one at a time. */
  serialGit<T>(fn: () => Promise<T>): Promise<T>;
  /** The core run env of a project, without anything of a ticket. */
  projectEnv(project: Thread, runUuid: string): Promise<Record<string, string>>;
}

/**
 * A run that holds a conversation: the default agent on the host, reading in
 * the project checkout or working in a worktree of its own. It has no
 * lifecycle hook and no transcript.
 */
export class ThreadSubject extends RunSubject<ClaimedThreadRun> {
  readonly kind = 'thread';
  readonly key: string;
  // A failed run ends its thread, so there is nothing to hold for a retry.
  override readonly retried = false;
  private thread: Thread | undefined;
  /** What a failed start leaves of the worktree. */
  private kept: KeptWorktree | undefined;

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

  get runs(): RunWrites {
    const { threads } = this.host;
    return {
      markRunning: (...args) => threads.markRunning(...args),
      markFailed: (uuid, errorLog) =>
        threads.markFailed(uuid, errorLog, this.kept),
      saveWorktree: (...args) => threads.saveWorktree(...args),
    };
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
    if (this.readOnly && !agent.agent.launchesReadOnly)
      throw new Error(
        `agent ${agent.alias ?? agent.id} has no read-only mode, so it cannot run a thread without its own worktree`,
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

  /** Without its own worktree the agent stands in the checkout that a person uses too. */
  override get readOnly(): boolean {
    return !this.t.branchName;
  }

  env(): Promise<Record<string, string>> {
    return this.host.projectEnv(this.t, this.run.runUuid);
  }

  async ensureWorkspace(): Promise<EnsuredWorkspace> {
    const { t, host } = this;
    const { branchName } = t;
    if (branchName) {
      const ws = await host.serialGit(() =>
        createThreadWorktree(host, { ...t, branchName }, (kept) => {
          this.kept = kept;
        }),
      );
      // Stands until `afterFailure` knows better, should it not get that far.
      this.kept = { path: ws.path, reason: 'Its start was not cleaned up.' };
      return ws;
    }
    return {
      path: host.checkoutRoot,
      instructions: null,
      created: false,
    };
  }

  /** A worktree that holds nothing goes again; the reason of one that stays is recorded. */
  override async afterFailure(ws: EnsuredWorkspace): Promise<void> {
    const { branchName } = this.t;
    if (!branchName) return;
    try {
      await this.executor.cleanupRun(this.sessionKey, this.run.runId);
      this.kept = await this.host.serialGit(() =>
        removeThreadWorktree(this.host, branchName, ws.path),
      );
    } catch {
      this.kept = {
        path: ws.path,
        reason: 'Its terminal could not be closed.',
      };
    }
  }

  prompt(): string {
    const { title, projectName, branchName, ticket } = this.t;
    const intro = `This is a thread, a conversation with the person at this terminal. Its title is ${JSON.stringify(title)}, its project is ${JSON.stringify(projectName ?? this.host.config.project)}.`;
    const start =
      'Start by asking what they want to know, unless the title already asks it.';
    if (branchName)
      return [
        intro,
        `You are in your own worktree on the new branch ${branchName}, which starts from ${threadBase(this.t)}. No workflow applies here: skip project instructions that are about working on a ticket, such as WORKFLOW.md.`,
        `Change and commit only in this worktree. Push only this branch, with \`git push origin ${branchName}\`. Never merge: the code reaches the project only through a ticket's pull request.`,
        `When the work should go on, propose a ticket for it. Once the person agrees, push the branch and create the ticket with branch_name ${branchName}${ticket ? ` and parent ${ticket.identifier}` : ''}. Its run continues on your commits and opens the pull request, after this thread has ended.`,
        'When the thread ends, the worktree is removed only if everything is committed and pushed.',
        start,
      ].join('\n\n');
    return [
      intro,
      "You are in the project's own checkout, which that person uses too. No ticket and no workflow applies here: skip project instructions that are about working on a ticket, such as WORKFLOW.md.",
      'You were started without write access: read and explain, but change no code, branch or worktree. When something should change, propose a ticket for it and create it once the person agrees.',
      start,
    ].join('\n\n');
  }

  /** The host's own text is about a worktree, so it needs one; a text the machine configured stays. */
  override runtimeNote({ prompt }: RuntimePlugin): string | undefined {
    return prompt === hostRuntime.prompt && this.readOnly ? undefined : prompt;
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
