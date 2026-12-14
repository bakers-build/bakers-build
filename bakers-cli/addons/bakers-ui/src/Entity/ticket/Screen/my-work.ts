import { actionItem } from '../../../Component/footer-actions/index.js';
import type { RouteMetadata } from '../../../Routing/route.js';
import type {
  FullScreenChrome,
  ListFilterBadge,
} from '../../../Screen/full-screen.js';
import { ListScreen } from '../../../Screen/list-screen.js';
import type { ScreenContext } from '../../../Screen/screen.js';
import { resolveWhoCandidate } from '../../user/Data/users.js';
import {
  DEFAULT_TICKET_CRITERIA,
  describeCriteria,
  type ParentCriterion,
  type ProjectCriterion,
  type TicketCriteria,
} from '../Data/query.js';
import {
  loadFilteredUserTickets,
  TICKET_TABLE,
  type TicketPage,
  type TicketRow,
} from '../Data/tickets.js';
import { TicketFilterBar } from './ticket-filter-bar.js';
import { TicketSearch } from './ticket-search.js';

const MY_WORK_TABLE = {
  ...TICKET_TABLE,
  emptyMessage: 'No open tickets.',
};

export class MyWorkScreen extends ListScreen<TicketRow, number> {
  readonly frameId = 'my-work';
  static readonly route = {
    id: 'my.work',
    path: '/work',
    tab: { id: 'my-work', label: 'My work', scope: 'root', weight: 5 },
  } satisfies RouteMetadata;
  readonly id = MyWorkScreen.route.id;
  protected readonly table = MY_WORK_TABLE;
  private currentCriteria: TicketCriteria = { ...DEFAULT_TICKET_CRITERIA };
  // BB-540: a single bar shared with the project ticket list, disabled for
  // `who` (My work = my tickets, the criterion is implicit) and `mine` (the
  // shortcut makes no sense when the assignee is fixed). The bar still
  // dispatches `s`/`x`/`p`/`r`/`c`. The bar's `applyTo` still guards
  // state/closed/parent/project on a cached re-entry; the search line is
  // the server's.
  private readonly filter = new TicketFilterBar(this, new Set(['who', 'mine']));
  private readonly search = new TicketSearch(this);

  get searchQuery(): string {
    return this.currentCriteria.query;
  }
  set searchQuery(query: string) {
    this.currentCriteria = { ...this.currentCriteria, query };
  }

  /** The search is a criteria change like any other: page one. */
  reloadSearch(context: ScreenContext): Promise<boolean> {
    this.page = 0;
    this.selectedIndex = 0;
    return this.reloadInPlace(context);
  }

  protected tableContext(context: ScreenContext): number {
    return context.nowSeconds?.() ?? Math.floor(Date.now() / 1000);
  }

  protected async loadRows(
    context: ScreenContext,
    page: number,
  ): Promise<TicketPage> {
    if (!context.services) throw new Error('My work requires services');
    const currentUser = context.services.currentUser;
    if (!currentUser) throw new Error('My work requires a current user');
    const identity = await resolveWhoCandidate(
      context.services.client,
      currentUser,
    );
    if (identity.error) throw new Error(identity.error);
    const user = identity.rows[0];
    if (!user) throw new Error(`current user '${currentUser}' was not found`);
    // BB-540: server-side filtered. The My work overload passes
    // `projectFromCriteria: true` to the builder, so `criteria.project`
    // becomes a filter when set. Every other criterion rides along.
    return loadFilteredUserTickets(
      context.services.client,
      user.id,
      this.currentCriteria,
      page,
    );
  }

  protected renderLoading(): string[] {
    return ['Loading my work…'];
  }

  renderNonInteractive(context: ScreenContext): string[] {
    const notice = this.noticeRows(context);
    if (notice) return notice;
    return this.rows.length === 0
      ? [MY_WORK_TABLE.emptyMessage]
      : this.rows.map((row) => `${row.identifier}  ${row.state}  ${row.title}`);
  }

  protected chrome(context: ScreenContext): FullScreenChrome {
    const describe = describeCriteria(this.currentCriteria);
    const meta = [
      this.countLabel(),
      ...this.pagingSegments(),
      describe,
      context.services?.workspace ?? '',
      this.search.hint(),
    ]
      .filter(Boolean)
      .join(' · ');
    return {
      title: 'My work',
      meta,
      selectable: this.rows.length,
      selectedIndex: this.selectedIndex,
      rowIds: this.rowNodeIds,
    };
  }

  /**
   * BB-540 — the filter chips as a single helper the bar already owns.
   * `disable: new Set(['who', 'mine'])` drops those two; the remaining six
   * render in the order spec F1 / the test amendment pinned (search · state ·
   * parent · project · closed · clear).
   */
  protected badges(): readonly ListFilterBadge[] {
    return this.filter.badges();
  }

  protected notice(): string | undefined {
    return this.search.status || undefined;
  }

  protected actions() {
    return [
      actionItem('my-work-open', 'Enter', 'open'),
      actionItem('my-work-tab', 'Tab', 'tabs'),
      ...this.pagingActionItems(),
    ];
  }

  activate(index: number, context: ScreenContext): boolean {
    const row = this.rows[index];
    if (!row || !context.navigate) return false;
    context.navigate('ticket.detail', { ticketId: row.id });
    return true;
  }

  handlePaste(text: string, context: ScreenContext): boolean {
    return this.search.handlePaste(text, context);
  }

  override handleInput(input: string, context: ScreenContext): boolean {
    if (super.handleInput(input, context)) return true;
    // The open search field takes every key, so it goes before the bar.
    if (this.search.handleKey(input, context)) return true;
    // The bar next: its key dispatch covers `s`/`x`/`p`/`r`/`c`. The
    // cursor/enter branches stay below so the bar claims only the keys it
    // names.
    if (this.filter.handleKey(input, context)) return true;
    // After the search branch, so the arrows stay inert while `/` is open.
    if (this.handlePagingInput(input, context)) return true;
    if (this.handleCursorInput(input, context)) return true;
    if (input === 'enter') return this.activate(this.selectedIndex, context);
    return false;
  }

  override leave(): void {
    this.search.close();
    super.leave();
  }

  override reset(): void {
    this.search.reset();
    this.resetList();
    this.currentCriteria = { ...DEFAULT_TICKET_CRITERIA };
    super.reset();
  }

  // ---- TicketFilterBarHost -------------------------------------------------

  get criteria(): TicketCriteria {
    return this.currentCriteria;
  }

  /** Every criteria change starts over at page one, as on `TicketsScreen`. */
  setCriteria(next: TicketCriteria, context: ScreenContext): void {
    this.currentCriteria = { ...next };
    this.page = 0;
    this.selectedIndex = 0;
    this.retry(context);
  }

  /**
   * The pickers' picks land here through `context.back(result)`, as on
   * `TicketsScreen.receiveResult`. A null pick clears only that criterion.
   */
  receiveResult(result: unknown, context: ScreenContext): void {
    if (!result || typeof result !== 'object') return;
    const returned = result as {
      type?: unknown;
      project?: ProjectCriterion | null;
      parent?: ParentCriterion | null;
    };
    if (returned.type === 'project-filter-set')
      this.setCriteria(
        { ...this.criteria, project: returned.project ?? null },
        context,
      );
    if (returned.type === 'parent-filter-set')
      this.setCriteria(
        { ...this.criteria, parent: returned.parent ?? null },
        context,
      );
  }

  /** My work has no `mine` shortcut — the assignee is the current user. */
  resolveMine(): undefined {
    return undefined;
  }

  /** The bar dispatches `r` only when the host marks itself as My work. */
  navigateToProjectFilter(context: ScreenContext): boolean {
    return context.navigate?.('my.work.project-filter', {}) ?? false;
  }

  /** `p` opens My work's own parent picker, not the project list's. */
  navigateToParentFilter(context: ScreenContext): boolean {
    return context.navigate?.('my.work.parent-filter', {}) ?? false;
  }

  /** Mirror of `TicketsScreen.filterRow` — delegates to the bar. */
  protected override filterRow(row: TicketRow): boolean {
    return this.filter.applyTo(row);
  }
}
