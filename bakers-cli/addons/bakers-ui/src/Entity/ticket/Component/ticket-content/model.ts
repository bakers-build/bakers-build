import {
  lineText,
  panelSectionKey,
  type Section,
  type SectionLine,
  styledOf,
} from '../../../../Component/section-list/index.js';
import { ticketLinkStrip } from '../../../../lib/ticket-links.js';
import type { TicketDetailDocument } from '../../../../types.js';
import { listTableRows, type Page } from '../../../collection.js';
import { TICKET_RUN_TABLE, ticketRunRows } from '../../../run/Data/runs.js';
import type { ThreadRow } from '../../../thread/Data/threads.js';
import { stallLabel } from '../../Data/tickets.js';
import {
  type CanvasZone,
  type InspectorGroup,
  TICKET_CANVAS,
  TICKET_CODE,
  TICKET_DOCUMENTS,
  TICKET_INSPECTOR,
  TICKET_PROPERTIES,
  type TicketPropertyField,
} from '../../placement.js';
import { type CommentItem, relativeCreated } from '../comment-item/index.js';
import {
  type AssignmentLabels,
  commentItems,
  descriptionSummary,
  detailSections,
  headerAssignee,
  headerCreatedBy,
  headerLabels,
  termName,
  toManyIds,
} from '../ticket-detail/index.js';

export interface TicketContentEntry {
  readonly key: string;
  readonly title: string;
  readonly metadata?: string;
  readonly expandable: boolean;
  readonly collapsed: readonly SectionLine[];
  readonly expanded: readonly SectionLine[];
  /** A truncated body's `… +N more lines` row, drawn apart from the body. */
  readonly more?: string;
  /** The ticket this entry opens instead of expanding (a Sub-tickets row). */
  readonly ticketId?: string;
  /** The thread this entry opens instead of expanding (a Threads row). */
  readonly threadId?: string;
}

export interface TicketProperty {
  readonly key: string;
  readonly value: string;
  readonly ticketId?: string;
  readonly href?: string;
}

/** One sidebar group, in `TICKET_INSPECTOR` order. */
export interface TicketSidebarGroup {
  readonly title: InspectorGroup;
  readonly items: readonly TicketProperty[];
}

export interface TicketSidebar {
  readonly groups: readonly TicketSidebarGroup[];
}

/** One canvas zone and the entries it holds, in `TICKET_CANVAS` order. */
export interface TicketZone {
  readonly title: CanvasZone;
  /** A headline drawn above the entries (Sub-tickets and Threads). */
  readonly heading?: string;
  readonly entries: readonly TicketContentEntry[];
}

export interface TicketContentModel {
  readonly zones: readonly TicketZone[];
  /** Every zone's entries, flattened in zone order. */
  readonly entries: readonly TicketContentEntry[];
  readonly selectableKeys: readonly string[];
  readonly sidebar: TicketSidebar;
}

const ROW_PREFIX = 'ticket-content';

/** The sidebar card's own selectable key. */
export const DETAILS_KEY = 'section:Details';

const isBlankBody = (lines: readonly SectionLine[]): boolean =>
  lines.length === 0 || lines.every((line) => lineText(line).trim() === '');

const contentEntry = (
  key: string,
  title: string,
  expandable: boolean,
  collapsed: readonly SectionLine[],
  expanded: readonly SectionLine[],
  metadata?: string,
): TicketContentEntry =>
  metadata === undefined
    ? { key, title, expandable, collapsed, expanded }
    : { key, title, metadata, expandable, collapsed, expanded };

const sectionKey = (heading: string): string => `section:${heading}`;

/** A collapsible body: a short summary and a more row until expanded. */
const described = (
  key: string,
  title: string,
  lines: readonly SectionLine[],
  empty: string,
  metadata?: string,
): TicketContentEntry => {
  const expanded = isBlankBody(lines) ? [empty] : lines;
  const source = expanded.map(styledOf);
  const summary = descriptionSummary(source);
  // The marker is the one line `descriptionSummary` makes rather than takes.
  const marker = summary.at(-1);
  if (marker === undefined || source.includes(marker))
    return contentEntry(key, title, false, summary, expanded, metadata);
  return {
    ...contentEntry(key, title, true, summary.slice(0, -1), expanded, metadata),
    more: marker.text,
  };
};

const NONE = 'none';

const property = (
  key: string,
  value: string,
  extra: { ticketId?: string; href?: string } = {},
): TicketProperty => {
  const trimmed = value.trim();
  const empty =
    trimmed === '' || trimmed === '—' || /^(no\s|not\s)/i.test(trimmed);
  return {
    key,
    value: empty ? NONE : trimmed,
    ...(extra.ticketId === undefined ? {} : { ticketId: extra.ticketId }),
    ...(extra.href === undefined ? {} : { href: extra.href }),
  };
};

const asString = (value: unknown): string | undefined =>
  typeof value === 'string' && value !== '' ? value : undefined;

const relationshipIds = (
  document: TicketDetailDocument,
  name: string,
): string[] => {
  const data = document.data?.relationships?.[name]?.data;
  return (Array.isArray(data) ? data : data ? [data] : [])
    .map((item) => item?.id)
    .filter((id): id is string => typeof id === 'string' && id !== '');
};

const ticketLabel = (document: TicketDetailDocument, id: string): string => {
  const ticket = (document.included ?? []).find(
    (resource) =>
      resource.id === id && resource.type === 'bb_ticket--bb_ticket',
  );
  const identifier = asString(ticket?.attributes?.identifier);
  const title = asString(ticket?.attributes?.title);
  if (identifier === undefined && title === undefined) return id;
  return [identifier, title].filter((part) => part !== undefined).join(' · ');
};

const relatedTicketProperties = (
  document: TicketDetailDocument,
  name: string,
  key: string,
): TicketProperty[] => {
  const ids = relationshipIds(document, name);
  if (ids.length === 0) return [property(key, '')];
  return ids.map((id) =>
    property(key, ticketLabel(document, id), { ticketId: id }),
  );
};

const colonValue = (text: string): string => {
  const index = text.indexOf(':');
  return index < 0 ? text : text.slice(index + 1);
};

const PRIORITY_LABEL: Record<string, string> = {
  '1': 'high',
  '2': 'medium',
  '3': 'low',
  high: 'high',
  medium: 'medium',
  low: 'low',
};

/** `key: value` rows of one detail section, keyed by the lower-cased key. */
const sectionValues = (section: Section | undefined): Map<string, string> => {
  const values = new Map<string, string>();
  for (const line of section?.lines ?? []) {
    const text = lineText(line).trim();
    const index = text.indexOf(':');
    if (index > 0)
      values.set(text.slice(0, index).trim().toLowerCase(), colonValue(text));
  }
  return values;
};

const firstLine = (section: Section | undefined): string =>
  lineText(section?.lines[0] ?? '');

const originProperty = (document: TicketDetailDocument): TicketProperty => {
  const origin = asString(document.data?.attributes?.origin) ?? '';
  return property(
    'origin',
    origin,
    origin.startsWith('http') ? { href: origin } : {},
  );
};

/** The Properties group: the web property form's fields, in its order. */
const propertyItems = (
  byHeading: Map<string, Section>,
  document: TicketDetailDocument,
): TicketProperty[] => {
  const attributes = document.data?.attributes ?? {};
  const assignment = sectionValues(byHeading.get('Assignment'));
  const time = sectionValues(byHeading.get('Time'));
  const rows: Record<TicketPropertyField, () => TicketProperty[]> = {
    assignee_user_id: () => [property('', assignment.get('assignee') ?? '')],
    reviewers: () => [property('', assignment.get('reviewers') ?? '')],
    conductor_id: () => [property('', assignment.get('runner') ?? '')],
    priority: () => [
      property(
        '',
        PRIORITY_LABEL[String(attributes.priority ?? '').toLowerCase()] ?? '',
      ),
    ],
    time_estimate: () => [property('', time.get('estimate') ?? '')],
    labels: () => [property('', headerLabels(document))],
    recipe: () => [property('', firstLine(byHeading.get('Recipe')))],
    ticket_type: () => [property('', firstLine(byHeading.get('Type')))],
    parent_id: () => relatedTicketProperties(document, 'parent_id', ''),
    blocked_by: () => relatedTicketProperties(document, 'blocked_by', ''),
    origin: () => [originProperty(document)],
  };
  return TICKET_PROPERTIES.flatMap(({ field, label }) =>
    rows[field]().map((item) => ({ ...item, key: label })),
  );
};

/** The Links group: one line per strip link, its group named on the first. */
const linkItems = (document: TicketDetailDocument): TicketProperty[] =>
  ticketLinkStrip(document).flatMap((group) =>
    group.links.map((link, at) => ({
      key: at === 0 ? group.label : '',
      value: link.title,
      href: link.href,
    })),
  );

/** The Code group: branch, base branch, environments. */
const codeItems = (byHeading: Map<string, Section>): TicketProperty[] => {
  const branch = sectionValues(byHeading.get('Branch'));
  const environments = firstLine(byHeading.get('Environments')).trim();
  const count = /^(\d+)\s+environments$/i.exec(environments)?.[1];
  const values: Record<(typeof TICKET_CODE)[number]['field'], string> = {
    branch_name: branch.get('branch') ?? '',
    base_branch: branch.get('base') ?? '',
    environments: count ?? environments,
  };
  return TICKET_CODE.map(({ field, label }) => property(label, values[field]));
};

/** The Reviews group: submitted reviews, then the assignee's pending ones. */
const reviewItems = (
  byHeading: Map<string, Section>,
  items: readonly CommentItem[],
  nowSeconds: number,
): TicketProperty[] => {
  const reviews = items
    .filter((item) => item.type === 'review')
    .map((item) =>
      property(
        `${item.author || '—'} · ${relativeCreated(item.created, nowSeconds)}`,
        item.preview,
      ),
    );
  const pending = (byHeading.get('Pending reviews')?.lines ?? []).map((line) =>
    property('pending', lineText(line)),
  );
  const all = [...reviews, ...pending];
  return all.length > 0 ? all : [property('reviews', '')];
};

/** Status: what the web page header shows (TUI only). */
const statusItems = (
  byHeading: Map<string, Section>,
  document: TicketDetailDocument,
  labels: AssignmentLabels | undefined,
): TicketProperty[] => {
  const attributes = document.data?.attributes ?? {};
  const items: TicketProperty[] = [
    property('closed', attributes.closed === true ? 'yes' : 'no'),
  ];
  if (attributes.frozen === true) {
    items.push(property('frozen', 'yes'));
    const at = attributes.frozen_at;
    const frozenAt =
      asString(at) ??
      (typeof at === 'number' && at > 0
        ? new Date(at * 1000).toISOString()
        : undefined);
    if (frozenAt !== undefined) items.push(property('frozen at', frozenAt));
  }
  const stall = asString(attributes.stall_reason);
  // `property()` reads a leading "no " as empty; `no runner` is a real reason.
  if (stall !== undefined)
    items.push({ key: 'stall', value: stallLabel(stall) });
  // Named only for `failing`, as on the web; the server also sets it under other stalls.
  const retryAt = asString(attributes.retry_at);
  if (stall === 'failing' && retryAt !== undefined)
    items.push(property('retry at', retryAt));
  const spent = sectionValues(byHeading.get('Time')).get('spent');
  items.push(property('spent', spent ?? ''));
  const created = asString(attributes.created);
  if (created !== undefined) items.push(property('created at', created));
  const changed = asString(attributes.changed);
  if (changed !== undefined) items.push(property('changed', changed));
  items.push(property('created by', headerCreatedBy(document, labels)));
  return items;
};

const sidebarModel = (
  byHeading: Map<string, Section>,
  document: TicketDetailDocument,
  items: readonly CommentItem[],
  labels: AssignmentLabels | undefined,
  nowSeconds: number,
): TicketSidebar => {
  const groups: Record<InspectorGroup, () => TicketProperty[]> = {
    Reviews: () => reviewItems(byHeading, items, nowSeconds),
    Properties: () => propertyItems(byHeading, document),
    Links: () => linkItems(document),
    Code: () => codeItems(byHeading),
    Status: () => statusItems(byHeading, document, labels),
  };
  // The inspector's add-on slots are drawn by the view, not modelled here.
  const isGroup = (title: string): title is InspectorGroup => title in groups;
  return {
    groups: TICKET_INSPECTOR.filter(isGroup)
      .map((title) => ({ title, items: groups[title]() }))
      // A ticket without links has no Links group.
      .filter((group) => group.title !== 'Links' || group.items.length > 0),
  };
};

/** The tickets `name` refers to; ids not sideloaded are skipped: the reader may not view them. */
const readableTickets = (document: TicketDetailDocument, name: string) =>
  relationshipIds(document, name).flatMap((id) => {
    const ticket = (document.included ?? []).find(
      (resource) =>
        resource.id === id && resource.type === 'bb_ticket--bb_ticket',
    );
    return ticket === undefined ? [] : [{ ...ticket, id }];
  });

/** Whether the page names the ticket's threads: at an epic and at a ticket with children. */
export const showsThreads = (document: TicketDetailDocument): boolean =>
  termName(document, 'ticket_type', 'bb_term--type') === 'epic' ||
  readableTickets(document, 'sub_tickets').length > 0;

const threadZone = (
  threads: Page<ThreadRow> | undefined,
): Pick<TicketZone, 'heading' | 'entries'> => {
  if (threads === undefined) return { entries: [] };
  const { rows, hasNext } = threads;
  const note = hasNext
    ? ` · newest ${rows.length}`
    : rows.length === 0
      ? ' · none yet'
      : '';
  return {
    heading: `Threads${note}`,
    entries: rows.map(({ id, title, runner, state }) => ({
      ...contentEntry(
        `thread:${id}`,
        [title, runner, state].join(' · '),
        false,
        [],
        [],
      ),
      threadId: id,
    })),
  };
};

/**
 * The web's child row: the sub-tickets, or a ship ticket's referenced tickets,
 * one selectable entry each.
 */
const childZone = (
  document: TicketDetailDocument,
  byHeading: Map<string, Section>,
  labels: AssignmentLabels | undefined,
): Pick<TicketZone, 'heading' | 'entries'> => {
  const ship = firstLine(byHeading.get('Type')).trim() === 'ship';
  const children = readableTickets(
    document,
    ship ? 'referenced_tickets' : 'sub_tickets',
  );
  if (children.length === 0) return { entries: [] };
  const done = children.filter(
    (child) => child.attributes?.state === 'done',
  ).length;
  return {
    heading: ship
      ? 'Tickets in this shipment'
      : `Sub-tickets · ${done} of ${children.length} done`,
    entries: children.map((child) => {
      const title = [
        ticketLabel(document, child.id),
        asString(child.attributes?.state) ?? '—',
        headerAssignee(
          { data: child, included: document.included ?? [] },
          labels,
        ),
      ].join(' · ');
      return {
        ...contentEntry(`ticket:${child.id}`, title, false, [], []),
        ticketId: child.id,
      };
    }),
  };
};

const authored = (item: CommentItem, nowSeconds: number): string =>
  `${item.author || '—'} · ${relativeCreated(item.created, nowSeconds)}`;

/** The Runs zone: a summary line, the run trail once expanded. */
const runsEntry = (
  document: TicketDetailDocument,
  nowSeconds: number,
): TicketContentEntry => {
  const runs = ticketRunRows(document);
  const newest = runs[0];
  const summary =
    newest === undefined
      ? TICKET_RUN_TABLE.emptyMessage
      : `${runs.length} ${runs.length === 1 ? 'run' : 'runs'} · newest ${newest.state} (${newest.phase || '—'}), ${relativeCreated(newest.startedAt, nowSeconds)}`;
  return contentEntry(
    sectionKey('Runs'),
    'Runs',
    runs.length > 0,
    [summary],
    runs.length > 0
      ? [summary, ...listTableRows(TICKET_RUN_TABLE, runs, nowSeconds)]
      : [summary],
  );
};

/**
 * The Documents zone: the comments the ticket's computed `documents` field
 * names, in its order. The server decides which comments are documents.
 */
const documentEntries = (
  document: TicketDetailDocument,
  items: readonly CommentItem[],
  nowSeconds: number,
): TicketContentEntry[] =>
  toManyIds(document, 'documents').flatMap((id) => {
    const item = items.find((comment) => comment.id === id);
    if (item === undefined) return [];
    const { type } = item;
    const label =
      TICKET_DOCUMENTS.find((kind) => kind.type === type)?.label ??
      type.charAt(0).toUpperCase() + type.slice(1);
    return [
      described(
        `document:${type}`,
        label,
        item.bodyLines,
        'No content.',
        authored(item, nowSeconds),
      ),
    ];
  });

export function ticketContentModel(
  document: TicketDetailDocument,
  labels: AssignmentLabels | undefined,
  nowSeconds: number,
  threads?: Page<ThreadRow>,
): TicketContentModel {
  const byHeading = new Map(
    detailSections(document, labels, nowSeconds).map((section) => [
      section.heading,
      section,
    ]),
  );
  const items = commentItems(document);
  const zoneEntries: Record<CanvasZone, () => TicketContentEntry[]> = {
    Description: () => [
      described(
        sectionKey('Description'),
        'Description',
        byHeading.get('Description')?.lines ?? [],
        'No description.',
      ),
    ],
    'Sub-tickets': () => [...children.entries],
    Threads: () => [...threadEntries.entries],
    // The newest acceptance comment, as the web's latest_acceptance block.
    'Acceptance criteria': () => {
      const latest = items
        .filter((item) => item.type === 'acceptance')
        .reduce<CommentItem | undefined>(
          (newest, item) =>
            newest === undefined ||
            (item.created ?? '') > (newest.created ?? '')
              ? item
              : newest,
          undefined,
        );
      return latest === undefined
        ? []
        : [
            described(
              sectionKey('Acceptance criteria'),
              'Acceptance criteria',
              latest.bodyLines,
              'No content.',
              authored(latest, nowSeconds),
            ),
          ];
    },
    Runs: () => [runsEntry(document, nowSeconds)],
    Documents: () => documentEntries(document, items, nowSeconds),
  };
  const children = childZone(document, byHeading, labels);
  const threadEntries = threadZone(threads);
  const zones: TicketZone[] = TICKET_CANVAS.map((title) => ({
    title,
    ...(title === 'Sub-tickets' ? children : {}),
    ...(title === 'Threads' ? threadEntries : {}),
    entries: zoneEntries[title](),
  }));
  const entries = zones.flatMap((zone) => zone.entries);
  return {
    zones,
    entries,
    selectableKeys: [...entries.map((entry) => entry.key), DETAILS_KEY],
    sidebar: sidebarModel(byHeading, document, items, labels, nowSeconds),
  };
}

export function ticketContentRowId(key: string): string {
  return `${ROW_PREFIX}-${panelSectionKey(key)}`;
}

export function resolveSelectedKey(
  selectableKeys: readonly string[],
  previous: string | undefined,
): string | undefined {
  if (previous !== undefined && selectableKeys.includes(previous))
    return previous;
  return selectableKeys[0];
}

export function retainExpandedKeys(
  keys: readonly string[],
  previous: ReadonlySet<string>,
): Set<string> {
  const live = new Set(keys);
  return new Set([...previous].filter((key) => live.has(key)));
}
