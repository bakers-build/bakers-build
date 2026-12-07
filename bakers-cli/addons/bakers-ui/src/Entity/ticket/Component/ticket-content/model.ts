import {
  lineText,
  panelSectionKey,
  type Section,
  type SectionLine,
  styledOf,
} from '../../../../Component/section-list/index.js';
import { ticketTopLinks } from '../../../../lib/ticket-links.js';
import type { TicketDetailDocument } from '../../../../types.js';
import { listTableRows } from '../../../collection.js';
import { TICKET_RUN_TABLE, ticketRunRows } from '../../../run/Data/runs.js';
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
  headerCreatedBy,
  headerLabels,
} from '../ticket-detail/index.js';

export interface TicketContentEntry {
  readonly key: string;
  readonly title: string;
  readonly metadata?: string;
  readonly expandable: boolean;
  readonly collapsed: readonly SectionLine[];
  readonly expanded: readonly SectionLine[];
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

/** A collapsible body: a short summary until expanded. */
const described = (
  key: string,
  title: string,
  lines: readonly SectionLine[],
  empty: string,
  metadata?: string,
): TicketContentEntry => {
  const expanded = isBlankBody(lines) ? [empty] : lines;
  return contentEntry(
    key,
    title,
    true,
    descriptionSummary(expanded.map(styledOf)),
    expanded,
    metadata,
  );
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

/** Relations: links, sub-tickets and referenced tickets (TUI only). */
const relationItems = (document: TicketDetailDocument): TicketProperty[] => [
  ...ticketTopLinks(document).map(({ key, href }) =>
    property(key, href, { href }),
  ),
  ...relatedTicketProperties(document, 'sub_tickets', 'sub-ticket'),
  ...relatedTicketProperties(document, 'referenced_tickets', 'referenced'),
];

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
    Code: () => codeItems(byHeading),
    Relations: () => relationItems(document),
    Status: () => statusItems(byHeading, document, labels),
  };
  return {
    groups: TICKET_INSPECTOR.map((title) => ({
      title,
      items: groups[title](),
    })),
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

/** The Documents zone: the newest comment of each kind present, in web order. */
const documentEntries = (
  items: readonly CommentItem[],
  nowSeconds: number,
): TicketContentEntry[] =>
  TICKET_DOCUMENTS.flatMap(({ type, label }) => {
    // `commentItems` is newest first, so the first match is the newest.
    const item = items.find((comment) => comment.type === type);
    if (item === undefined) return [];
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

/** The Comments zone: every comment except the handoff summaries. */
const commentEntries = (
  items: readonly CommentItem[],
  nowSeconds: number,
): TicketContentEntry[] =>
  items
    .filter((item) => item.type !== 'summary')
    .map((item) => {
      const blank = isBlankBody(item.bodyLines);
      return contentEntry(
        `comment:${item.id}`,
        item.type,
        true,
        blank ? ['No comment content.'] : [],
        blank ? ['No comment content.'] : item.bodyLines,
        authored(item, nowSeconds),
      );
    });

export function ticketContentModel(
  document: TicketDetailDocument,
  labels: AssignmentLabels | undefined,
  nowSeconds: number,
): TicketContentModel {
  const byHeading = new Map(
    detailSections(document, labels, nowSeconds).map((section) => [
      section.heading,
      section,
    ]),
  );
  const items = commentItems(document);
  const acceptance = items.find((item) => item.type === 'acceptance');
  const zoneEntries: Record<CanvasZone, () => TicketContentEntry[]> = {
    Description: () => [
      described(
        sectionKey('Description'),
        'Description',
        byHeading.get('Description')?.lines ?? [],
        'No description.',
      ),
    ],
    'Acceptance criteria': () => [
      described(
        sectionKey('Acceptance criteria'),
        'Acceptance criteria',
        acceptance?.bodyLines ?? [],
        'No acceptance criteria.',
        acceptance === undefined ? undefined : authored(acceptance, nowSeconds),
      ),
    ],
    Runs: () => [runsEntry(document, nowSeconds)],
    Documents: () => documentEntries(items, nowSeconds),
    Comments: () => commentEntries(items, nowSeconds),
  };
  const zones = TICKET_CANVAS.map((title) => ({
    title,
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

/**
 * What a fresh visit shows open: the description, and the first document
 * (the newest summary when there is one), which says where the work stands.
 */
export function initialExpandedKeys(model: TicketContentModel): Set<string> {
  const firstDocument = model.zones.find((zone) => zone.title === 'Documents')
    ?.entries[0]?.key;
  return new Set(
    [sectionKey('Description'), firstDocument].filter(
      (key): key is string => key !== undefined,
    ),
  );
}
