import { actionItem } from '../../../Component/footer-actions/index.js';
import type { RouteMetadata } from '../../../Routing/route.js';
import type { FullScreenChrome } from '../../../Screen/full-screen.js';
import { ListScreen } from '../../../Screen/list-screen.js';
import type { ScreenContext } from '../../../Screen/screen.js';
import type { Page } from '../../collection.js';
import { OwnerIdentity } from '../../conductor/Data/own-rows.js';
import { resolveWhoCandidate } from '../../user/Data/users.js';
import { listThreads, THREAD_TABLE, type ThreadRow } from '../Data/threads.js';
import { readCurrentRunners } from './current-runner.js';

/** What the create form hands back once the thread exists. */
export interface ThreadCreatedResult {
  readonly type: 'thread-created';
  readonly id: string;
  /** Why the created thread was not started. */
  readonly startError?: string;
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
  readonly frameId = 'threads';
  protected readonly table = THREAD_TABLE;
  private readonly identity = new OwnerIdentity(resolveWhoCandidate);
  private foreignRunner = false;

  protected tableContext(): void {}

  /** A thread moves on without this screen, so coming back reads it again. */
  override enter(context: ScreenContext): void {
    const shown = this.state === 'ready';
    super.enter(context);
    if (shown && this.state === 'ready') void this.retry(context);
  }

  protected async loadRows(
    context: ScreenContext,
    page: number,
  ): Promise<Page<ThreadRow>> {
    if (!context.project) throw new Error('Threads requires project context');
    const [threads, runners] = await Promise.all([
      listThreads(context.services, context.project.id, page),
      // The form says what is wrong with the runner; the list stays readable.
      readCurrentRunners(context, this.identity).catch(() => undefined),
    ]);
    this.foreignRunner = runners?.foreign ?? false;
    return threads;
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
    return this.readyValue !== undefined && !this.foreignRunner;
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
    context.navigate('thread.detail', { ...context.params, threadId: row.id });
    return true;
  }

  override handleInput(input: string, context: ScreenContext): boolean {
    if (super.handleInput(input, context)) return true;
    if (input === 'n' && this.creatable) {
      context.navigate?.('thread.create', context.params);
      return true;
    }
    if (this.handlePagingInput(input, context)) return true;
    if (this.handleCursorInput(input, context)) return true;
    return input === 'enter' && this.activate(this.selectedIndex, context);
  }

  receiveResult(result: unknown, context: ScreenContext): void {
    const created = result as ThreadCreatedResult | undefined;
    if (created?.type !== 'thread-created') return;
    // The new thread is the first row of the first page.
    this.resetList();
    context.navigate?.(
      'thread.detail',
      { ...context.params, threadId: created.id },
      created.startError ? { startError: created.startError } : undefined,
    );
  }

  override reset(): void {
    this.resetList();
    this.identity.reset();
    this.foreignRunner = false;
    super.reset();
  }
}
