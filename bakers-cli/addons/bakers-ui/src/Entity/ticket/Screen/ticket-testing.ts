import { BoxRenderable, h, type VNode } from '@opentui/core';
import {
  type ActionItem,
  actionItem,
} from '../../../Component/footer-actions/index.js';
import { MarkdownLines } from '../../../Component/markdown/index.js';
import { FOREGROUND_HIGHLIGHT } from '../../../lib/theme.js';
import {
  type KindedLink,
  linkRuns,
  ticketTestLinks,
} from '../../../lib/ticket-links.js';
import { paragraphNode, textNode } from '../../../lib/vnode.js';
import type { RouteMetadata } from '../../../Routing/route.js';
import { AsyncScreen } from '../../../Screen/async-screen.js';
import type { FullScreenChrome } from '../../../Screen/full-screen.js';
import type { ScreenAction, ScreenContext } from '../../../Screen/screen.js';
import type { TicketDetailDocument } from '../../../types.js';
import {
  addonsCard,
  hasAddonsMessages,
} from '../Component/ticket-content/index.js';
import {
  commentItems,
  isReadyToTest,
  ticketHeaderTree,
  ticketTitleOf,
} from '../Component/ticket-detail/index.js';
import { readTicketAddons, type TicketAddons } from '../Data/addons.js';
import { ticketDetailInputContext, ticketInputContext } from '../Data/input.js';
import {
  loadTicketView,
  readTicket,
  refreshTicket,
  ticketLoaded,
  watchTicket,
} from '../Data/store.js';

const INCLUDES = ['comments'];

/** The web's Test links: the report, ddev and entry links, one `* <title>` row each. */
const testLinks = (links: readonly KindedLink[]): VNode[] =>
  links.length === 0
    ? []
    : [
        textNode({
          id: 'ticket-testing-links-title',
          content: 'Test links',
          bold: true,
        }),
        ...links.map((link, index) =>
          paragraphNode({
            id: `ticket-testing-links-${index}`,
            runs: linkRuns(link.href, link.title),
            fg: FOREGROUND_HIGHLIGHT,
          }),
        ),
      ];
const EMPTY = 'Nothing to test yet.';
const NOT_READY = 'Not ready to test.';

/** The Testing tab: the newest testing_instruction comment and its add-on card. */
export class TicketTestingScreen extends AsyncScreen<TicketDetailDocument> {
  static readonly route = {
    id: 'ticket.testing',
    path: '/tickets/:ticketId/testing',
    parent: 'project.tickets',
    tab: {
      id: 'testing',
      label: 'Testing',
      scope: 'ticket',
      weight: 20,
      available: (context) =>
        isReadyToTest(readTicket(context as ScreenContext)),
    },
    fallback: { routeId: 'my.work' },
    context: ticketInputContext,
  } satisfies RouteMetadata;
  readonly id = TicketTestingScreen.route.id;
  readonly frameId = 'ticket';
  private releaseStore: (() => void) | undefined;
  private addons: TicketAddons | undefined;
  private addonsGeneration = 0;

  reload(context: ScreenContext): void {
    refreshTicket(context);
    this.retry(context);
  }
  get document(): TicketDetailDocument | undefined {
    return this.readyValue;
  }

  override enter(context: ScreenContext): void {
    this.releaseStore?.();
    super.enter(context);
    if (context.contexts?.has(ticketDetailInputContext))
      this.replaceReady(readTicket(context));
    if (this.state === 'ready' && context.store) {
      this.replaceReady(readTicket(context, this.document));
      if (!ticketLoaded(context, INCLUDES)) this.retry(context);
    }
    this.releaseStore = watchTicket(context, (document) => {
      if (this.state === 'ready') this.replaceReady(document);
      context.requestDraw();
    });
    this.loadAddons(context);
    context.requestDraw();
  }

  /** Best-effort, as on the Overview: a failed fetch leaves the card absent. */
  private loadAddons(context: ScreenContext): void {
    this.addons = undefined;
    const client = context.services?.client;
    const ticketId = context.params?.ticketId;
    if (!client || !ticketId) return;
    const generation = ++this.addonsGeneration;
    void readTicketAddons(client, ticketId)
      .then((model) => {
        if (generation !== this.addonsGeneration || !context.isActive()) return;
        this.addons = model;
        context.requestDraw();
      })
      .catch(() => undefined);
  }

  override leave(): void {
    this.releaseStore?.();
    this.releaseStore = undefined;
    super.leave();
  }
  override reset(): void {
    this.releaseStore?.();
    this.releaseStore = undefined;
    super.reset();
    this.addons = undefined;
    this.addonsGeneration += 1;
  }

  protected load(context: ScreenContext): Promise<TicketDetailDocument> {
    return loadTicketView(context, INCLUDES);
  }
  protected renderLoading(): string[] {
    return ['Loading testing…'];
  }

  /** Comments come newest first, so the first published match is the newest. */
  private instruction(document: TicketDetailDocument) {
    // The API also returns the author's own unpublished comments.
    const drafts = new Set(
      (document.included ?? [])
        .filter((resource) => resource.attributes?.status === false)
        .map((resource) => resource.id),
    );
    return commentItems(document).find(
      (item) => item.type === 'testing_instruction' && !drafts.has(item.id),
    );
  }

  private hasCard(): boolean {
    return (
      !!this.addons && hasAddonsMessages(this.addons, 'TICKET_TESTING_SIDEBAR')
    );
  }
  commandForInput(input: string): string | undefined {
    return input === 'a' && this.state === 'ready' && this.hasCard()
      ? 'open-addons'
      : undefined;
  }
  actionForInput(
    input: string,
    context: ScreenContext,
  ): ScreenAction | undefined {
    return this.commandForInput(input) === 'open-addons'
      ? {
          type: 'navigate',
          routeId: 'ticket.addons',
          params: { ticketId: context.params?.ticketId ?? '' },
        }
      : undefined;
  }

  protected renderReady(
    document: TicketDetailDocument,
    context: ScreenContext,
  ): VNode {
    const item = this.instruction(document);
    const card = this.addons
      ? addonsCard(
          'ticket-testing-addons',
          this.addons,
          'TICKET_TESTING_SIDEBAR',
          () =>
            context.isActive() &&
            context.navigate?.('ticket.addons', {
              ticketId: context.params?.ticketId ?? '',
            }),
          false,
        )
      : null;
    // As on the Web: the test links atop the sidebar, beside the instruction.
    const aside = [
      ...(isReadyToTest(document) ? testLinks(ticketTestLinks(document)) : []),
      ...(card ? [card] : []),
    ];
    return h(
      BoxRenderable,
      {
        id: 'ticket-testing',
        flexDirection: 'row',
        width: '100%',
        flexGrow: 1,
        gap: 2,
      },
      h(
        BoxRenderable,
        {
          id: 'ticket-testing-main',
          flexDirection: 'column',
          width: '100%',
          flexShrink: 1,
        },
        ...(!isReadyToTest(document)
          ? [textNode({ id: 'ticket-testing-empty', content: NOT_READY })]
          : [
              item
                ? MarkdownLines({
                    id: 'ticket-testing-body',
                    lines: item.bodyLines,
                  })
                : textNode({ id: 'ticket-testing-empty', content: EMPTY }),
            ]),
      ),
      ...(aside.length > 0
        ? [
            h(
              BoxRenderable,
              {
                id: 'ticket-testing-aside',
                flexDirection: 'column',
                width: '100%',
                flexShrink: 1,
              },
              ...aside,
            ),
          ]
        : []),
    );
  }
  protected chrome(context: ScreenContext): FullScreenChrome {
    const document = this.document;
    if (!document) return { title: context.params?.ticketId ?? 'ticket' };
    const { identifier, title } = ticketTitleOf(document);
    return {
      selectable: 0,
      cursorMode: 'scroll',
      title: `${identifier} · ${title}`,
      header: ticketHeaderTree(document, identifier, title, []),
    };
  }
  protected actions(): readonly ActionItem[] {
    return this.document
      ? [
          actionItem('detail-tab', 'Tab', 'section'),
          ...(this.hasCard()
            ? [actionItem('detail-addons', 'a', 'addons')]
            : []),
        ]
      : [];
  }
  // The pipe already prints every comment; this tab adds nothing to it.
  renderNonInteractive(context: ScreenContext): string[] {
    return this.document ? [] : (this.noticeRows(context) ?? []);
  }
}
