import { flattenSections } from '../../../Component/section-list/index.js';
import type { RouteMetadata } from '../../../Routing/route.js';
import type { FullScreenChrome } from '../../../Screen/full-screen.js';
import type { ScreenContext } from '../../../Screen/screen.js';
import { listTableRows } from '../../collection.js';
import { THREAD_TABLE } from '../../thread/Data/threads.js';
import {
  type ThreadScope,
  ThreadsScreen,
} from '../../thread/Screen/threads.js';
import {
  ticketHeaderTree,
  ticketTitleOf,
} from '../Component/ticket-detail/index.js';
import { ticketInputContext } from '../Data/input.js';
import { loadTicketView, readTicket, refreshTicket } from '../Data/store.js';
import { ticketThreadParams, ticketThreadScope } from '../Data/threads.js';

/** The ticket's threads, with the rules of the project's Threads tab. */
export class TicketThreadsScreen extends ThreadsScreen {
  static override readonly route = {
    id: 'ticket.threads',
    path: '/tickets/:ticketId/threads',
    parent: 'project.tickets',
    tab: { id: 'threads', label: 'Threads', scope: 'ticket', weight: 45 },
    fallback: { routeId: 'my.work' },
    context: ticketInputContext,
  } satisfies RouteMetadata;
  override readonly id = TicketThreadsScreen.route.id;
  override readonly frameId = 'ticket';
  protected override readonly table = {
    ...THREAD_TABLE,
    emptyMessage: 'No threads at this ticket.',
  };

  protected override async scope(context: ScreenContext): Promise<ThreadScope> {
    const scope = ticketThreadScope(
      await loadTicketView(context, ['project_id']),
    );
    if (!scope) throw new Error("the ticket's project is not readable");
    return scope;
  }

  protected override threadParams(
    context: ScreenContext,
  ): ScreenContext['params'] {
    return ticketThreadParams(readTicket(context));
  }

  protected override createParams(
    context: ScreenContext,
  ): ScreenContext['params'] {
    const document = readTicket(context);
    return {
      ...ticketThreadParams(document),
      ticketId: document.data?.id ?? '',
    };
  }

  protected override chrome(context: ScreenContext): FullScreenChrome {
    const document = readTicket(context);
    if (!document.data) return { title: context.params?.ticketId ?? 'ticket' };
    const { identifier, title } = ticketTitleOf(document);
    return {
      ...super.chrome(context),
      title: `${identifier} · ${title}`,
      header: ticketHeaderTree(document, identifier, title, []),
    };
  }

  override reload(context: ScreenContext): Promise<void> {
    refreshTicket(context);
    return super.reload(context);
  }

  renderNonInteractive(context: ScreenContext): string[] {
    return flattenSections([
      {
        heading: 'Threads',
        lines:
          // Without the key hint below an error: a pipe takes no input.
          this.noticeRows(context)?.slice(0, 1) ??
          listTableRows(this.table, this.rows, undefined),
      },
    ]).lines;
  }
}
