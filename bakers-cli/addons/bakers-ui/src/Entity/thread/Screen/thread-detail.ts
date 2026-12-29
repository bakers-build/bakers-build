import type { VNode } from '@opentui/core';
import { actionItem } from '../../../Component/footer-actions/index.js';
import { FOREGROUND } from '../../../lib/theme.js';
import { columnNode, paragraphNode, plainRun } from '../../../lib/vnode.js';
import type { RouteMetadata } from '../../../Routing/route.js';
import { AsyncScreen } from '../../../Screen/async-screen.js';
import {
  type ConfirmRequest,
  confirmNavigation,
} from '../../../Screen/confirm-dialog.js';
import type { FullScreenChrome } from '../../../Screen/full-screen.js';
import type { ScreenAction, ScreenContext } from '../../../Screen/screen.js';
import {
  forgetConductorDetail,
  readConductorDetail,
} from '../../conductor/Data/detail.js';
import { OwnerIdentity } from '../../conductor/Data/own-rows.js';
import { resolveWhoCandidate } from '../../user/Data/users.js';
import {
  endThread,
  readThread,
  resumeThread,
  type ThreadDetail,
} from '../Data/threads.js';
import { readCurrentRunners } from './current-runner.js';

type RunnerStatus = 'online' | 'offline' | 'unknown';

interface ShownThread extends ThreadDetail {
  /** Only an online runner keeps a running thread's state true. */
  readonly runnerStatus: RunnerStatus;
  /** Its runner is this checkout's own and the user's. */
  readonly own: boolean;
}

const UNCHECKED: Record<RunnerStatus, string> = {
  online: '',
  offline: ' (runner offline, not checked)',
  unknown: ' (runner status unknown, not checked)',
};

function threadRows(thread: ShownThread, startError: string): string[] {
  const { title, state } = thread;
  const isNew = state === 'new';
  const note = isNew
    ? ' (created but not started)'
    : state === 'running'
      ? UNCHECKED[thread.runnerStatus]
      : '';
  const reason = thread.reason || (isNew ? startError : '');
  return [
    `Title: ${title}`,
    `State: ${state}${note}`,
    ...(thread.ticket ? [`Ticket: ${thread.ticket}`] : []),
    `Runner: ${thread.runner}`,
    `Owner: ${thread.owner}`,
    `Created: ${thread.created}`,
    ...(reason ? [`Reason: ${reason}`] : []),
    // Clients differ in which names they allow, but every executor ends the name with this id.
    ...(state === 'running'
      ? [
          '',
          `Terminal: Thread: ${title} · ${thread.id.slice(0, 8)}`,
          `Look for the id ${thread.id.slice(0, 8)} at the end of the name in your terminal client. The rest may look different there.`,
        ]
      : []),
  ].flatMap((row) => row.split('\n'));
}

const endRequest = (thread: ThreadDetail): ConfirmRequest => ({
  title: '✕ End thread',
  prepare: async () => ({
    message: `End the thread "${thread.title}"?`,
    detail: 'Its runner closes the terminal. You can resume the thread later.',
    confirm: async (context) => {
      await endThread(context.services, thread.id);
      return { type: 'thread-moved' };
    },
  }),
});

const resumeRequest = (thread: ThreadDetail): ConfirmRequest => ({
  title: '↻ Resume thread',
  prepare: async () => ({
    message: `Resume the thread "${thread.title}"?`,
    detail: 'Its runner opens the same conversation in a new terminal.',
    confirm: async (context) => {
      await resumeThread(context.services, thread.id);
      return { type: 'thread-moved' };
    },
  }),
});

/** What the thread's owner can do with it in its state. */
const moveOf = (thread: ThreadDetail) =>
  thread.state === 'ended'
    ? {
        id: 'thread-resume',
        key: 'r',
        label: 'resume thread',
        request: resumeRequest,
      }
    : { id: 'thread-end', key: 'x', label: 'end thread', request: endRequest };

/** One thread's facts; `x` ends it and `r` resumes an ended one, for the owner of this checkout's runner. */
export class ThreadDetailScreen extends AsyncScreen<ShownThread> {
  static readonly route = {
    id: 'thread.detail',
    path: '/projects/:projectId/threads/:threadId',
    parent: 'project.threads',
    fallback: { routeId: 'project.threads', preserveParams: true },
  } satisfies RouteMetadata;
  readonly id = ThreadDetailScreen.route.id;
  readonly frameId = 'thread';
  private readonly identity = new OwnerIdentity(resolveWhoCandidate);

  reload(context: ScreenContext): Promise<void> {
    return this.retry(context);
  }

  protected async load(context: ScreenContext): Promise<ShownThread> {
    const [thread, ownIds] = await Promise.all([
      readThread(context.services, context.params?.threadId ?? ''),
      // Without a readable runner the thread still shows, only without a move.
      readCurrentRunners(context, this.identity).then(
        (runners) => runners.ownIds,
        (): readonly string[] => [],
      ),
    ]);
    const { runnerId } = thread;
    return {
      ...thread,
      runnerStatus: runnerId
        ? await runnerStatus(context, runnerId)
        : 'unknown',
      own: runnerId !== null && ownIds.includes(runnerId),
    };
  }

  protected renderLoading(): string[] {
    return ['Loading thread…'];
  }

  protected renderReady(thread: ShownThread, context: ScreenContext): VNode {
    return columnNode(
      'thread-detail',
      ...this.lines(thread, context).map((line, index) =>
        paragraphNode({
          id: `thread-detail-${index}`,
          runs: [plainRun(line)],
          fg: FOREGROUND,
          width: '100%',
        }),
      ),
    );
  }

  private lines(thread: ShownThread, context: ScreenContext): string[] {
    const state = context.navigationState as
      | { startError?: string }
      | undefined;
    return threadRows(thread, state?.startError ?? '');
  }

  protected chrome(): FullScreenChrome {
    const title = this.readyValue?.title;
    return { title: title ? `thread — ${title}` : 'thread' };
  }

  protected actions() {
    const thread = this.readyValue;
    if (!thread?.own) return [];
    const { id, key, label } = moveOf(thread);
    return [actionItem(id, key, label)];
  }

  actionForInput(input: string): ScreenAction | undefined {
    const thread = this.readyValue;
    if (!thread?.own) return undefined;
    const { key, request } = moveOf(thread);
    return input === key ? confirmNavigation(request(thread)) : undefined;
  }

  receiveResult(result: unknown, context: ScreenContext): void {
    if ((result as { type?: unknown } | undefined)?.type === 'thread-moved')
      void this.reload(context);
  }

  renderNonInteractive(context: ScreenContext): string[] {
    return this.readyValue ? this.lines(this.readyValue, context) : [];
  }

  override reset(): void {
    this.identity.reset();
    super.reset();
  }
}

async function runnerStatus(
  context: ScreenContext,
  runnerId: string,
): Promise<RunnerStatus> {
  try {
    forgetConductorDetail(context, runnerId);
    const { status } = await readConductorDetail(
      context,
      runnerId,
      context.nowSeconds?.(),
    );
    return status === 'online' ? 'online' : 'offline';
  } catch {
    return 'unknown';
  }
}
