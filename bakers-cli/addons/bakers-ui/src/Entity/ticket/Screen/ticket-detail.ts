import {
  flattenSections,
  type Section,
} from '../../../Component/section-list/index.js';
import { ticketLinkStrip } from '../../../lib/ticket-links.js';
import type { RouteMetadata } from '../../../Routing/route.js';
import type { ScreenContext } from '../../../Screen/screen.js';
import type { TicketDetailDocument } from '../../../types.js';
import { ticketContentModel } from '../Component/ticket-content/model.js';
import { detailSections } from '../Component/ticket-detail/index.js';
import { ticketInputContext } from '../Data/input.js';
import { TicketContentScreen } from './ticket-content-screen.js';

export type { TicketDetailInput } from '../Data/input.js';
export { ticketDetailInputContext } from '../Data/input.js';

const INCLUDES = [
  'labels',
  'ticket_type',
  'recipe',
  'parent_id',
  'blocked_by',
  'conductor_id',
  'assignee_user_id',
  'comments',
  // The Runs zone's summary and trail.
  'runs',
  // The sidebar resolves references to names, not raw uuids: the owner
  // (created by), and the sub-/referenced tickets under Relations.
  // parent_id and blocked_by are already above.
  'owner_user_id',
  'sub_tickets',
  'referenced_tickets',
  'reviewers',
  'pending_reviews',
  'documents',
];

/** Public Overview route: the ticket page, placed as the web places it. */
export class TicketDetailScreen extends TicketContentScreen {
  static readonly route = {
    id: 'ticket.detail',
    path: '/tickets/:ticketId',
    pipe: 'scope',
    parent: 'project.tickets',
    activeTab: (params) =>
      params.view === 'teaser' || params.view === 'board_card'
        ? null
        : { scope: 'ticket', id: 'overview' },
    tab: { id: 'overview', label: 'Overview', scope: 'ticket', weight: 10 },
    fallback: { routeId: 'my.work' },
    context: ticketInputContext,
  } satisfies RouteMetadata;
  readonly id = TicketDetailScreen.route.id;
  protected readonly includes = INCLUDES;
  protected renderLoading(): string[] {
    return ['Loading ticket…'];
  }
  protected fullNonInteractive(
    document: TicketDetailDocument,
    context: ScreenContext,
  ): string[] {
    const nowSeconds = context.nowSeconds?.() ?? Math.floor(Date.now() / 1000);
    const model = ticketContentModel(document, this.labels, nowSeconds);
    // The link strip, the canvas zones in order, then the Details groups: the page as placed.
    const strip = ticketLinkStrip(document);
    const links: Section[] =
      strip.length === 0
        ? []
        : [
            {
              heading: 'Links',
              lines: strip.flatMap((group) => [
                group.label,
                ...group.links.map((link) => `* ${link.title}`),
              ]),
            },
          ];
    const zones: Section[] = model.zones.flatMap((zone) =>
      zone.heading !== undefined
        ? [
            {
              heading: zone.heading,
              lines: zone.entries.map((entry) => entry.title),
            },
          ]
        : zone.entries.map((entry) => ({
            heading:
              entry.metadata === undefined
                ? entry.title
                : `${entry.title} · ${entry.metadata}`,
            lines: [...entry.expanded],
          })),
    );
    const details: Section[] = model.sidebar.groups.map((group) => ({
      heading: group.title,
      lines: group.items.map((item) => `${item.key}: ${item.value}`),
    }));
    return flattenSections([
      ...detailSections(document, this.labels, nowSeconds).filter(
        (section) => section.heading === 'State',
      ),
      ...links,
      ...zones,
      ...details,
    ]).lines;
  }
}
