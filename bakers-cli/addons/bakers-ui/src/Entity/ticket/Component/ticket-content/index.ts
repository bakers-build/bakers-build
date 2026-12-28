import { BoxRenderable, h, type RGBA, type VNode } from '@opentui/core';
import { Card } from '../../../../Component/card/index.js';
import { Divider } from '../../../../Component/divider/index.js';
import { KeyValue } from '../../../../Component/key-value/index.js';
import {
  HeadlineMarkdown,
  Markdown,
  MarkdownLines,
} from '../../../../Component/markdown/index.js';
import {
  lineText,
  type SectionCells,
  type SectionLine,
} from '../../../../Component/section-list/index.js';
import {
  BORDER,
  FOREGROUND,
  FOREGROUND_ACTIVE,
  FOREGROUND_HIGHLIGHT,
} from '../../../../lib/theme.js';
import {
  BOLD,
  DIM,
  paragraphNode,
  plainRun,
  pressHandler,
  type StyledLine,
} from '../../../../lib/vnode.js';
import { type AddonSlot, addonsInSlot } from '../../addon-slots.js';
import type { TicketAddons } from '../../Data/addons.js';
import { TICKET_INSPECTOR } from '../../placement.js';
import {
  DETAILS_KEY,
  type TicketContentEntry,
  type TicketContentModel,
  type TicketProperty,
  type TicketSidebar,
  type TicketZone,
  ticketContentRowId,
} from './model.js';

export interface TicketContentProps {
  /** The owner every node id derives from. */
  readonly id: string;
  readonly model: TicketContentModel;
  readonly selectedKey?: string;
  readonly expandedKeys: ReadonlySet<string>;
  readonly select: (key: string) => void;
  readonly toggle: (key: string) => void;
  readonly activateProperty?: (item: TicketProperty) => void;
  readonly openThread?: (id: string) => void;
  /** Terminal width — the side-by-side breakpoint reads it. */
  readonly terminalColumns: number;
  /** The Documents tab last chosen in this visit. */
  readonly documentKey?: string;
  readonly onDocumentTab: (key: string) => void;
  /**
   * The ticket's conductor-run addons (BB-661), rendered as a second,
   * unlabeled card below the sidebar — never visible as "addon" wording.
   * Absent (or empty) omits the card entirely.
   */
  readonly addonsPreview?: TicketAddons;
  readonly onOpenAddons?: () => void;
}

const isCells = (line: SectionLine): line is SectionCells =>
  typeof line !== 'string' && 'cells' in line;

const isStyled = (line: SectionLine): line is StyledLine =>
  typeof line !== 'string' && 'runs' in line;

const WIDE_OVERVIEW_COLUMNS = 100;

const column = (
  id: string,
  props: Record<string, unknown>,
  ...children: VNode[]
): VNode =>
  h(BoxRenderable, { id, flexDirection: 'column', ...props }, ...children);

/** Plain and cell rows as wrapped paragraphs, styled runs as Markdown. */
const lines = (
  id: string,
  source: readonly SectionLine[],
  emphasis: boolean,
): VNode => {
  const parts: VNode[] = [];
  let styled: StyledLine[] = [];
  const flushStyled = () => {
    if (styled.length === 0) return;
    parts.push(
      MarkdownLines({ id: `${id}-${parts.length}`, lines: styled, emphasis }),
    );
    styled = [];
  };
  for (const line of source) {
    if (typeof line === 'string' || isCells(line)) {
      flushStyled();
      const text = typeof line === 'string' ? line : lineText(line);
      parts.push(
        paragraphNode({
          id: `${id}-${parts.length}`,
          runs: [plainRun(text, emphasis ? BOLD : 0)],
          fg: emphasis ? FOREGROUND_HIGHLIGHT : FOREGROUND,
          width: '100%',
          flexShrink: 0,
        }),
      );
      continue;
    }
    if (isStyled(line)) styled.push(line);
  }
  flushStyled();
  return column(id, { width: '100%' }, ...parts);
};

/**
 * A press on a region that does nothing. A selectable entry's row id sits on
 * an ENCLOSING node the kernel binds clicks to, so an area that must stay
 * inert has to consume its own press rather than let it bubble there.
 */
const INERT = (): void => {};

const activate = (
  entry: TicketContentEntry,
  select: (key: string) => void,
  toggle: (key: string) => void,
) => {
  select(entry.key);
  if (entry.expandable) toggle(entry.key);
};

const visibleLines = (
  entry: TicketContentEntry,
  expandedKeys: ReadonlySet<string>,
): readonly SectionLine[] =>
  expandedKeys.has(entry.key) ? entry.expanded : entry.collapsed;

// Documents and zone bodies paint emphasised.
const sectionBody = (
  id: string,
  entry: TicketContentEntry,
  expandedKeys: ReadonlySet<string>,
): VNode => lines(id, visibleLines(entry, expandedKeys), true);

/**
 * A body that activates its entry while collapsed, and nothing once open,
 * then a truncated body's `… +N more lines` row, `… less` once open, which
 * toggles it either way.
 */
const entryBody = (
  id: string,
  entry: TicketContentEntry,
  props: TicketContentProps,
  layout: Record<string, unknown>,
): VNode => {
  const open = props.expandedKeys.has(entry.key);
  const bodyActivates = entry.expandable && !open;
  const more =
    entry.more === undefined
      ? []
      : [
          paragraphNode({
            id: `${id}-more`,
            runs: [plainRun(open ? '… less' : entry.more, DIM)],
            fg: FOREGROUND,
            flexShrink: 0,
            onMouseDown: () => activate(entry, props.select, props.toggle),
          }),
        ];
  return h(
    BoxRenderable,
    {
      id,
      flexDirection: 'column',
      width: '100%',
      ...layout,
      onMouseDown: pressHandler(
        bodyActivates
          ? () => activate(entry, props.select, props.toggle)
          : undefined,
      ),
    },
    sectionBody(`${id}-content`, entry, props.expandedKeys),
    ...more,
  );
};

const tabLabel = (
  id: string,
  label: string,
  active: boolean,
  fg: RGBA,
  onPress: () => void,
): VNode =>
  paragraphNode({
    id,
    runs: [plainRun(active ? `[${label}]` : ` ${label} `, active ? BOLD : 0)],
    fg,
    onMouseDown: onPress,
  });

const headlineContent = (
  id: string,
  tabs: readonly { id: string; label: string }[],
  activeId: string,
  selected: boolean,
  onTab: (id: string) => void,
  body: VNode,
): VNode => {
  const many = tabs.length > 1;
  return column(
    id,
    { width: '100%', flexGrow: 1, flexShrink: 1 },
    h(
      BoxRenderable,
      {
        id: ticketContentRowId(activeId),
        flexDirection: 'row',
        width: '100%',
        flexShrink: 0,
      },
      h(
        BoxRenderable,
        {
          id: `${id}-tabs`,
          flexDirection: 'row',
          width: '100%',
          flexShrink: 0,
          gap: 1,
          onMouseDown: pressHandler(INERT),
        },
        ...(many
          ? tabs.map((tab) =>
              tabLabel(
                `${id}-tab-${tab.id}`,
                tab.label,
                tab.id === activeId,
                tab.id === activeId
                  ? selected
                    ? FOREGROUND_ACTIVE
                    : FOREGROUND_HIGHLIGHT
                  : FOREGROUND,
                () => onTab(tab.id),
              ),
            )
          : [
              paragraphNode({
                id: `${id}-tab-only`,
                runs: [plainRun(tabs[0]?.label ?? '', BOLD)],
                fg: selected ? FOREGROUND_ACTIVE : FOREGROUND_HIGHLIGHT,
                onMouseDown: () => onTab(tabs[0]?.id ?? activeId),
              }),
            ]),
      ),
    ),
    Divider({
      id: `${id}-divider`,
      color: selected ? FOREGROUND_HIGHLIGHT : BORDER,
    }),
    column(
      `${id}-pane`,
      {
        width: '100%',
        flexGrow: 1,
        flexShrink: 1,
        paddingLeft: 1,
        marginTop: 1,
      },
      body,
    ),
  );
};

const zoneEntries = (
  id: string,
  entries: readonly TicketContentEntry[],
  props: TicketContentProps,
): VNode[] =>
  entries.map((entry) =>
    HeadlineMarkdown({
      id: `${id}-${entry.key}`,
      headline:
        entry.metadata === undefined
          ? entry.title
          : `${entry.title} · ${entry.metadata}`,
      headlineId: ticketContentRowId(entry.key),
      onMouseDown: () => activate(entry, props.select, props.toggle),
      selected: props.selectedKey === entry.key,
      paddingBottom: 1,
      paddingLeft: 1,
      children: [
        entryBody(`${id}-${entry.key}-entry`, entry, props, {
          flexShrink: 0,
        }),
      ],
    }),
  );

/** The Documents zone's active tab: the selection, the visit's tab, or the first. */
export const activeDocumentKey = (
  documents: readonly TicketContentEntry[],
  selectedKey: string | undefined,
  documentKey: string | undefined,
): string | undefined => {
  const isDocument = (key: string | undefined) =>
    key !== undefined && documents.some((entry) => entry.key === key);
  if (isDocument(selectedKey)) return selectedKey;
  if (isDocument(documentKey)) return documentKey;
  return documents[0]?.key;
};

const documentPane = (
  id: string,
  documents: readonly TicketContentEntry[],
  props: TicketContentProps,
): VNode => {
  const activeKey = activeDocumentKey(
    documents,
    props.selectedKey,
    props.documentKey,
  );
  const active =
    documents.find((entry) => entry.key === activeKey) ?? documents[0];
  if (active === undefined) return column(id, {});
  return headlineContent(
    id,
    documents.map((entry) => ({ id: entry.key, label: entry.title })),
    active.key,
    props.selectedKey === active.key,
    (key) => {
      props.onDocumentTab(key);
      if (key === active.key) props.toggle(key);
      else props.select(key);
    },
    entryBody(`${id}-body`, active, props, { flexGrow: 1, flexShrink: 1 }),
  );
};

const properties = (
  id: string,
  items: readonly TicketProperty[],
  activateProperty: ((item: TicketProperty) => void) | undefined,
): VNode =>
  KeyValue({
    id,
    items: items.map((item) => {
      const linked = item.ticketId !== undefined || item.href !== undefined;
      return {
        key: item.key,
        value: item.value,
        underline: linked,
        ...(linked && activateProperty !== undefined
          ? { onMouseDown: () => activateProperty(item) }
          : {}),
      };
    }),
    keyColor: FOREGROUND,
    valueColor: FOREGROUND_HIGHLIGHT,
  });

/**
 * One Details card: the inspector's groups and add-on slot in
 * `TICKET_INSPECTOR` order, the slot's card (if any) drawn in its place.
 */
const sidebarCard = (
  id: string,
  sidebar: TicketSidebar,
  props: TicketContentProps,
  slotCard: VNode | null,
): VNode =>
  Card({
    id,
    width: '100%',
    paddingY: 1,
    borderColor:
      props.selectedKey === DETAILS_KEY ? FOREGROUND_HIGHLIGHT : BORDER,
    children: [
      // The row carries the card's selectable id, which the kernel scrolls to.
      h(
        BoxRenderable,
        {
          id: ticketContentRowId(DETAILS_KEY),
          flexDirection: 'row',
          width: '100%',
          flexShrink: 0,
          onMouseDown: pressHandler(() => props.select(DETAILS_KEY)),
        },
        paragraphNode({
          id: `${id}-title`,
          runs: [plainRun('Details', BOLD)],
          fg: FOREGROUND_HIGHLIGHT,
        }),
      ),
      ...TICKET_INSPECTOR.flatMap((item) => {
        if (item === 'TICKET_OVERVIEW_SIDEBAR')
          return slotCard === null
            ? []
            : [
                column(
                  `${id}-slot`,
                  { width: '100%', flexShrink: 0, marginTop: 1 },
                  slotCard,
                ),
              ];
        const group = sidebar.groups.find((entry) => entry.title === item);
        if (group === undefined) return [];
        const groupId = `${id}-${group.title.toLowerCase()}`;
        return column(
          groupId,
          { width: '100%', flexShrink: 0, marginTop: 1 },
          paragraphNode({
            id: `${groupId}-title`,
            runs: [plainRun(group.title, DIM)],
            fg: FOREGROUND,
          }),
          properties(
            `${groupId}-properties`,
            group.items,
            props.activateProperty,
          ),
        );
      }),
    ],
  });

/**
 * The row id a Tab/arrow-key visit lands on for the inline messages card —
 * exported so the screen can add it to `selectableKeys` and open the full
 * send/poll screen on Enter, the same way Details/Related are reached
 * by keyboard even though their own pane switching stays mouse-only.
 */
export const ADDONS_KEY = 'addons-card';

/** Whether the slot's add-ons have at least one message worth a keyboard stop. */
export const hasAddonsMessages = (
  preview: TicketAddons,
  slot: AddonSlot,
): boolean =>
  addonsInSlot(preview.addons, slot).some((addon) => addon.messages.length > 0);

/**
 * The conductor-run messages of the add-ons in one slot (BB-661): one pressable line per
 * message, opening the full send/poll screen, and the requester's own latest
 * answer as a one-line preview. Nothing here ever reads "addon".
 */
export const addonsCard = (
  id: string,
  preview: TicketAddons,
  slot: AddonSlot,
  onOpen: (() => void) | undefined,
  selected: boolean,
): VNode | null => {
  const lines: VNode[] = [];
  for (const addon of addonsInSlot(preview.addons, slot)) {
    for (const message of addon.messages) {
      lines.push(
        paragraphNode({
          id: `${id}-${addon.name}-${message.key}`,
          runs: [plainRun(message.label)],
          fg: FOREGROUND_HIGHLIGHT,
          onMouseDown: onOpen,
        }),
      );
    }
    const result = addon.latest?.result;
    const answer =
      addon.contract === 2 && result && 'markdown' in result
        ? result.markdown
        : undefined;
    // The same wording as the Web card: never another requester's answer.
    const notice =
      addon.messages.length > 0 && !addon.latest
        ? 'You have not sent a message to this addon.'
        : answer === ''
          ? 'Completed without a response.'
          : undefined;
    if (notice)
      lines.push(
        paragraphNode({
          id: `${id}-${addon.name}-latest`,
          runs: [plainRun(notice, DIM)],
          fg: FOREGROUND,
        }),
      );
    // The whole answer, as the Web card renders it.
    else if (answer)
      lines.push(
        Markdown({ id: `${id}-${addon.name}-latest`, source: answer }),
      );
  }
  if (lines.length === 0) return null;
  return Card({
    id: ticketContentRowId(ADDONS_KEY),
    width: '100%',
    paddingY: 1,
    borderColor: selected ? FOREGROUND_HIGHLIGHT : BORDER,
    children: lines,
  });
};

/** One canvas zone: its entries, or the Documents tabs. */
const zone = (
  id: string,
  item: TicketZone,
  props: TicketContentProps,
): VNode[] => {
  // The same headline as every other zone; its tabs carry the selection.
  if (item.title === 'Documents')
    return item.entries.length === 0
      ? []
      : [
          HeadlineMarkdown({
            id,
            headline: 'Documents',
            children: [documentPane(`${id}-tabs`, item.entries, props)],
          }),
        ];
  if (item.heading !== undefined)
    return [
      HeadlineMarkdown({
        id,
        headline: item.heading,
        children: item.entries.map((entry) =>
          h(
            BoxRenderable,
            {
              id: ticketContentRowId(entry.key),
              flexDirection: 'row',
              flexShrink: 0,
            },
            paragraphNode({
              id: `${ticketContentRowId(entry.key)}-text`,
              runs: [plainRun(entry.title)],
              fg:
                props.selectedKey === entry.key
                  ? FOREGROUND_ACTIVE
                  : FOREGROUND,
              onMouseDown: () => {
                props.select(entry.key);
                if (entry.ticketId !== undefined)
                  props.activateProperty?.({
                    key: entry.key,
                    value: entry.title,
                    ticketId: entry.ticketId,
                  });
                if (entry.threadId !== undefined)
                  props.openThread?.(entry.threadId);
              },
            }),
          ),
        ),
      }),
    ];
  return zoneEntries(id, item.entries, props);
};

/**
 * ONE tree for both widths: side by side at 100 columns and wider, stacked
 * below. Only layout props differ between the two, so a resize across the
 * breakpoint patches them instead of rebuilding nodes that keep their row ids.
 */
export function TicketContent(props: TicketContentProps): VNode {
  const id = `${props.id}-overview`;
  const { model } = props;
  const wide = props.terminalColumns >= WIDE_OVERVIEW_COLUMNS;
  const addons = props.addonsPreview
    ? addonsCard(
        `${id}-addons`,
        props.addonsPreview,
        'TICKET_OVERVIEW_SIDEBAR',
        props.onOpenAddons,
        props.selectedKey === ADDONS_KEY,
      )
    : null;
  return h(
    BoxRenderable,
    {
      id,
      flexDirection: wide ? 'row' : 'column',
      width: '100%',
      flexGrow: 1,
      flexShrink: 1,
      gap: 2,
    },
    column(
      `${id}-main`,
      {
        width: wide ? 'auto' : '100%',
        flexGrow: 1,
        // Side by side it yields WIDTH to the sidebar; stacked, nothing may
        // squeeze its height below the zones it holds.
        flexShrink: wide ? 1 : 0,
        marginTop: 1,
      },
      ...model.zones.flatMap((item) =>
        zone(
          `${id}-zone-${item.title.toLowerCase().replace(/\W+/g, '-')}`,
          item,
          props,
        ),
      ),
    ),
    column(
      `${id}-side`,
      { width: wide ? '30%' : '100%', flexShrink: 0, gap: 1 },
      sidebarCard(`${id}-sidebar`, model.sidebar, props, addons),
    ),
  );
}
