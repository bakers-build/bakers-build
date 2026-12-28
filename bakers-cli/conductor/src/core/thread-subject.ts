import type { BbExecutor, SpawnThreadInput } from '../plugins/executor.js';
import type { ResolvedAgent } from '../plugins/plugins.js';
import type {
  ClaimedThreadRun,
  KeptWorktree,
  Thread,
  ThreadRemote,
} from '../plugins/remote.js';
import {
  hostRuntime,
  type RuntimePlugin,
  type RuntimeRun,
} from '../plugins/runtime.js';
import {
  type SlotCatalog,
  type SlotChoice,
  selectSlot,
} from '../plugins/slot-catalog.js';
import type { ToolBinding } from '../plugins/tools.js';
import type { EnsuredWorkspace } from '../plugins/workspace.js';
import type { ConductorFileConfig } from '../types.js';
import { RunSubject, type RunWrites } from './run-subject.js';
import { createThreadCopy, threadCopy } from './thread-copy.js';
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
  /** Removes the thread's copy and sandbox, now or on a later tick; never throws. */
  removeCopy(run: ClaimedThreadRun): Promise<void>;
}

/**
 * A run that holds a conversation: reading in the project checkout or working in
 * a worktree of its own on the host, or in a throwaway copy of the checkout where
 * a `runtime:` label chooses a runtime that isolates. It has no lifecycle hook
 * and no transcript.
 */
export class ThreadSubject extends RunSubject<ClaimedThreadRun> {
  readonly kind = 'thread';
  readonly key: string;
  // A failed run ends its thread, so there is nothing to hold for a retry.
  override readonly retried = false;
  private thread: Thread | undefined;
  /** What a failed start leaves of the worktree. */
  private kept: KeptWorktree | undefined;
  private copied = false;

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
    // The server ends a claimed thread whose label is renamed or deleted.
    if (this.thread.state !== 'running')
      throw new Error(`the thread is ${this.thread.state}`);
    if (!this.thread.projectId)
      throw new Error('the project of the thread is not readable');
  }

  /**
   * What the thread's label of this slot names; `undefined` without one. A label
   * that cannot be followed throws, where a ticket warns and falls back: the
   * person at the terminal asked for this one and would not see a warning.
   */
  private labelled<P>(
    slot: 'agent' | 'runtime',
    entries: Record<string, P>,
    routes: SlotCatalog<P>['routes'],
  ): SlotChoice | undefined {
    const prefix = `${slot}:`;
    const labels = this.t.labels.filter((label) =>
      label.toLowerCase().startsWith(prefix),
    );
    const [label] = labels;
    if (label === undefined) return undefined;
    if (labels.length > 1)
      throw new Error(
        `a thread takes one ${slot} label, not '${labels.join("', '")}'`,
      );
    // `@<state>` is for tickets: a thread has no such state.
    if (!label.startsWith(prefix) || label.includes('@'))
      throw new Error(`malformed ${slot} label '${label}'`);
    return selectSlot(
      { slot, entries, default: '', routes },
      { identifier: 'thread', labels, state: '' },
      {
        warn: () => {
          throw new Error(
            `${slot} label '${label}' names a route without an entry for '*'`,
          );
        },
      },
    );
  }

  /** The labelled agent, else the machine's default: states and `priority` need a ticket. */
  chooseAgent(): { agent: ResolvedAgent; reason: SlotChoice['reason'] } {
    const { config, agents } = this.host;
    const entries = Object.fromEntries(agents.map((a) => [a.alias ?? a.id, a]));
    const chosen = this.labelled('agent', entries, config.routes ?? {});
    const byAlias = (alias: string | undefined) =>
      alias === undefined ? undefined : agents.find((a) => a.alias === alias);
    const routed = byAlias(config.routes?.default?.['*']);
    const agent = chosen
      ? entries[chosen.alias]
      : (routed ?? byAlias(config.default_agent) ?? agents[0]);
    if (!agent) throw new Error('no agent configured');
    if (!agent.agent.holdsConversation)
      throw new Error(
        `agent ${agent.alias ?? agent.id} cannot hold a conversation, so it cannot run a thread`,
      );
    if (this.readOnly && !agent.agent.launchesReadOnly)
      throw new Error(
        `agent ${agent.alias ?? agent.id} has no read-only mode, so it can run a thread only with its own worktree or in a runtime that isolates`,
      );
    return {
      agent,
      reason: chosen?.reason ?? (routed ? 'default-route' : 'fallback'),
    };
  }

  /** The labelled runtime, else the host, whatever the machine's default for tickets is. */
  chooseRuntime(): SlotChoice {
    const { entries, routes } = this.host.runtimes;
    const chosen = this.labelled('runtime', entries, routes) ?? {
      alias: 'system',
      reason: 'fallback',
    };
    // Its copy is deleted at the end, and a worktree keeps what is not pushed.
    if (this.t.branchName && entries[chosen.alias]?.isolates)
      throw new Error(
        `runtime '${chosen.alias}' isolates, so it cannot run a thread with its own worktree`,
      );
    return chosen;
  }

  /** Where runs are isolated, `yolo` was chosen for the sandbox and not for this host. */
  override get asksApprovals(): boolean {
    const { config, runtimes } = this.host;
    return (
      !this.copied &&
      config.allow_unsandboxed !== true &&
      Object.values(runtimes.entries).some((r) => r.isolates)
    );
  }

  /** On the host and without its own worktree the agent stands in the checkout that a person uses too. */
  override get readOnly(): boolean {
    const { entries } = this.host.runtimes;
    return !this.t.branchName && !entries[this.chooseRuntime().alias]?.isolates;
  }

  env(): Promise<Record<string, string>> {
    return this.host.projectEnv(this.t, this.run.runUuid);
  }

  async ensureWorkspace(runtime: RuntimePlugin): Promise<EnsuredWorkspace> {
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
    const { checkoutRoot } = host;
    if (!runtime.isolates)
      return { path: checkoutRoot, instructions: null, created: false };
    const clone = createThreadCopy(checkoutRoot, this.key);
    this.copied = true;
    return { path: clone.workspace, instructions: null, created: true, clone };
  }

  override runtimeFields(
    worktreePath: string,
  ): Omit<RuntimeRun, 'uuid' | 'id'> {
    if (!this.copied) return {};
    const { id: identifier } = threadCopy(this.key);
    return { ticket: { uuid: this.key, identifier, worktreePath } };
  }

  /** A copy goes, and so does a worktree that holds nothing; the reason of one that stays is recorded. */
  override async afterFailure(ws: EnsuredWorkspace): Promise<void> {
    if (this.copied) return this.host.removeCopy(this.run);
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

  /** What the agent must know of the thread's ticket; nothing without one. */
  private ticketNote(): string[] {
    const { ticket } = this.t;
    if (!ticket) return [];
    const { identifier, title, type, state, children } = ticket;
    const about = `This thread is about the ticket ${identifier} ${JSON.stringify(title)} (${type ? `type ${type}, ` : ''}state ${state}). Read it with \`bakers_ticket_read\` before you answer: its description and comments are not repeated here.`;
    return [
      children.length
        ? [
            `${about} Its children are:`,
            ...children.map(
              (c) =>
                `- ${c.identifier} ${JSON.stringify(c.title)} (${c.state})`,
            ),
          ].join('\n')
        : about,
      ...(this.atEpic
        ? [
            `A ticket you create becomes a child of ${identifier} unless you name another \`parent\`. Pass \`parent: ''\` for a ticket without one, and also whenever you pass \`base_branch\`, which the server refuses beside a parent.`,
          ]
        : []),
      `The runner refuses to change the state of ${identifier} from this thread: leave that to the person.`,
    ];
  }

  private get atEpic(): boolean {
    return this.t.ticket?.type === 'epic';
  }

  prompt(): string {
    const { title, projectName, branchName, ticket } = this.t;
    const intro = `This is a thread, a conversation with the person at this terminal. Its title is ${JSON.stringify(title)}, its project is ${JSON.stringify(projectName ?? this.host.config.project)}.`;
    const start =
      'Start by asking what they want to know, unless the title already asks it.';
    if (branchName)
      return [
        intro,
        ...this.ticketNote(),
        `You are in your own worktree on the new branch ${branchName}, which starts from ${threadBase(this.t)}. No workflow applies here: skip project instructions that are about working on a ticket, such as WORKFLOW.md.`,
        `Change and commit only in this worktree. Push only this branch, with \`git push origin ${branchName}\`. Never merge: the code reaches the project only through a ticket's pull request.`,
        `When the work should go on, propose a ticket for it. Once the person agrees, push the branch and create the ticket with branch_name ${branchName}${ticket ? ` and parent ${ticket.identifier}` : ''}. Its run continues on your commits and opens the pull request, after this thread has ended.`,
        'When the thread ends, the worktree is removed only if everything is committed and pushed.',
        start,
      ].join('\n\n');
    return [
      intro,
      ...this.ticketNote(),
      `${this.copied ? "You are in a throwaway copy of the current commit of the project's checkout, without uncommitted or ignored files." : "You are in the project's own checkout, which that person uses too."} ${ticket ? 'No workflow applies' : 'No ticket and no workflow applies'} here: skip project instructions that are about working on a ticket, such as WORKFLOW.md.`,
      `${this.copied ? 'Read, explain and try things out, but everything you change here is lost when the thread ends, commits too: tell the person so before you change something.' : 'You were started without write access: read and explain, but change no code, branch or worktree.'} When something should change, propose a ticket for it and create it once the person agrees.`,
      start,
    ].join('\n\n');
  }

  /** The host's own text is about a worktree, so it needs one; a text the machine configured stays. */
  override runtimeNote({ prompt }: RuntimePlugin): string | undefined {
    return prompt === hostRuntime.prompt && !this.t.branchName
      ? undefined
      : prompt;
  }

  override toolBinding(): Omit<ToolBinding, 'worktreePath'> {
    const { projectId, workspaceId, ticket } = this.t;
    return {
      project: {
        id: projectId as string,
        ...(workspaceId ? { workspaceId } : {}),
        ...(ticket ? { ticket: { uuid: ticket.uuid, epic: this.atEpic } } : {}),
      },
    };
  }

  override launchFields(): Pick<SpawnThreadInput, 'thread'> {
    const { uuid, title } = this.t;
    return { thread: { uuid, title } };
  }
}
