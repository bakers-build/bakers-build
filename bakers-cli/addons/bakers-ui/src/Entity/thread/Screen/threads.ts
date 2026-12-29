import { actionItem } from '../../../Component/footer-actions/index.js';
import type { RouteMetadata } from '../../../Routing/route.js';
import type { FullScreenChrome } from '../../../Screen/full-screen.js';
import { ListScreen } from '../../../Screen/list-screen.js';
import type { ScreenContext } from '../../../Screen/screen.js';
import type { ListTable, Page } from '../../collection.js';
import { OwnerIdentity } from '../../conductor/Data/own-rows.js';
import { resolveWhoCandidate } from '../../user/Data/users.js';
import {
  listThreads,
  THREAD_TABLE,
  type ThreadRow,
  type ThreadTicket,
} from '../Data/threads.js';
import { readCurrentRunners } from './current-runner.js';

/** What the create form hands back once the thread exists. */
export interface ThreadCreatedResult {
  readonly type: 'thread-created';
  readonly id: string;
  /** Why the created thread was not started. */
  readonly startError?: string;
}

/** The threads of a project, or of one ticket in it. */
export interface ThreadScope {
  readonly project: NonNullable<ScreenContext['project']>;
  readonly ticket?: ThreadTicket;
}

/** A page of threads as this screen keeps it. */
type ThreadsPage = Page<ThreadRow> & { creatable: boolean };

/** One page of a scope's threads, and whether this checkout may get a new one. */
export async function readThreads(
  context: ScreenContext,
  identity: OwnerIdentity,
  { project, ticket }: ThreadScope,
  page: number,
  limit?: number,
): Promise<{ threads: Page<ThreadRow>; creatable: boolean }> {
  const [threads, runners] = await Promise.all([
    listThreads(context.services, project.id, page, ticket, limit),
    // The form says what is wrong with the runner; the list stays readable.
    readCurrentRunners({ ...context, project }, identity).catch(
      () => undefined,
    ),
  ]);
  return { threads, creatable: !runners?.foreign };
}

/** Opens the thread the create form handed back; false for any other result. */
export function openCreatedThread(
  result: unknown,
  context: ScreenContext,
  params: ScreenContext['params'],
): boolean {
  const created = result as ThreadCreatedResult | undefined;
  if (created?.type !== 'thread-created') return false;
  context.navigate?.(
    'thread.detail',
    { ...params, threadId: created.id },
    created.startError ? { startError: created.startError } : undefined,
  );
  return true;
}

/** The project's threads; a row only opens its thread, `n` creates one. */
export class ThreadsScreen extends ListScreen<ThreadRow> {
  static readonly route = {
    id: 'project.threads',
    path: '/projects/:projectId/threads',
    parent: 'project.overview',
    tab: { id: 'threads', label: 'Threads', scope: 'project', weight: 45 },
  } satisfies RouteMetadata;
  readonly id = ThreadsScreen.route.id;
  readonly frameId: string = 'threads';
  protected readonly table: ListTable<ThreadRow> = THREAD_TABLE;
  private readonly identity = new OwnerIdentity(resolveWhoCandidate);

  protected tableContext(): void {}

  /** Whose threads these are. */
  protected async scope(context: ScreenContext): Promise<ThreadScope> {
    if (!context.project) throw new Error('Threads requires project context');
    return { project: context.project };
  }

  /** The route parameters a thread opens with. */
  protected threadParams(context: ScreenContext): ScreenContext['params'] {
    return context.params;
  }

  /** The route parameters the create form opens with. */
  protected createParams(context: ScreenContext): ScreenContext['params'] {
    return context.params;
  }

  /** A thread moves on without this screen, so coming back reads it again. */
  override enter(context: ScreenContext): void {
    const shown = this.state === 'ready';
    super.enter(context);
    if (shown && this.state === 'ready') void this.retry(context);
  }

  protected async loadRows(
    context: ScreenContext,
    page: number,
  ): Promise<ThreadsPage> {
    const { threads, creatable } = await readThreads(
      context,
      this.identity,
      await this.scope(context),
      page,
    );
    return { ...threads, creatable };
  }

  protected renderLoading(): string[] {
    return ['Loading threads…'];
  }

  protected override renderError(error: Error): string[] {
    return [
      `Threads are not available: ${error.message}`,
      '',
      'Press Enter to retry.',
    ];
  }

  protected chrome(context: ScreenContext): FullScreenChrome {
    return {
      selectable: this.rows.length,
      selectedIndex: this.selectedIndex,
      rowIds: this.rowNodeIds,
      title: `${context.project?.name ?? ''} · threads`,
      meta: [this.countLabel(), ...this.pagingSegments()]
        .filter(Boolean)
        .join(' · '),
    };
  }

  private get creatable(): boolean {
    // `loadRows` answered it with the rows, so a late answer is dropped with them.
    return !!(this.readyValue as ThreadsPage | undefined)?.creatable;
  }

  protected actions() {
    return [
      actionItem('threads-enter', 'Enter', 'open'),
      ...(this.creatable ? [actionItem('threads-new', 'n', 'new thread')] : []),
      actionItem('threads-tab', 'Tab', 'tabs'),
      ...this.pagingActionItems(),
    ];
  }

  activate(index: number, context: ScreenContext): boolean {
    const row = this.rows[index];
    if (!row || !context.navigate) return false;
    context.navigate('thread.detail', {
      ...this.threadParams(context),
      threadId: row.id,
    });
    return true;
  }

  override handleInput(input: string, context: ScreenContext): boolean {
    if (super.handleInput(input, context)) return true;
    if (input === 'n' && this.creatable) {
      context.navigate?.('thread.create', this.createParams(context));
      return true;
    }
    if (this.handlePagingInput(input, context)) return true;
    if (this.handleCursorInput(input, context)) return true;
    return input === 'enter' && this.activate(this.selectedIndex, context);
  }

  receiveResult(result: unknown, context: ScreenContext): void {
    // The new thread is the first row of the first page.
    if (openCreatedThread(result, context, this.threadParams(context)))
      this.resetList();
  }

  override reset(): void {
    this.resetList();
    this.identity.reset();
    super.reset();
  }
}
