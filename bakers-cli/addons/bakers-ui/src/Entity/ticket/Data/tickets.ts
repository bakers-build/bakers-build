// The TICKET list read: the row type, the sideload-aware mapper and the
// server-side filtered list. Split out of `Service/project-data.ts` by BB-236
// phase 3 — that file carried a ticket half and a project half under a name that
// announced only the project. The project half is `project/Data/with-tickets.ts`.

import { asString, humanizeAge } from '../../../lib/format.js';
import type {
  DropshClient,
  JsonApiRelationship,
  JsonApiResource,
} from '../../../types.js';
import {
  type ListColumn,
  type ListTable,
  loadPage,
  type Page,
  type PageWindow,
} from '../../collection.js';
import { LIST_PAGE_SIZE } from '../../cycle.js';
import { TICKET_LIST_COLUMNS } from '../placement.js';
import {
  buildTicketQueryParams,
  buildUserTicketQueryParams,
  type TicketCriteria,
} from './query.js';

/** One flat-table row derived from a `bb_ticket` dropsh resource. */
export interface TicketRow {
  id: string;
  identifier: string;
  title: string;
  state: string;
  assigneeInitials: string;
  /** ISO time of the last change, else null. */
  changed: string | null;
  derivedStatus: string;
  labels?: string[];
  type: string | null;
  /** Parent ticket identifier (`BB-nnn`) from `parent_id`, else null (AC-1/2). */
  parent: string | null;
  /** Assigned conductor label from `conductor_id`, else null (AC-3/4). */
  conductor: string | null;
  /** Assignee uuid from the `assignee_user_id` linkage, else null (BB-299 D4). */
  assigneeId: string | null;
  /** Project uuid from the `project_id` linkage, else null (BB-540). */
  projectId: string | null;
  /** Boolean closed flag; an absent attribute reads as open (spec D5). */
  closed: boolean;
  /** Operator hold; an absent attribute reads as not frozen (BB-302). */
  frozen: boolean;
  /** The ticket's web URL as the server serves it; the client never builds it. */
  url?: string | undefined;
}

/** A `(id) → resource` lookup over a document's sideloaded `included` entries.
 *  JSON:API ids are UUIDs (unique across bundles), so id alone keys uniquely. */
type IncludedIndex = Map<string, JsonApiResource>;

/** Build the {@link IncludedIndex} from a document's `included` array. */
function indexIncluded(included: JsonApiResource[] | undefined): IncludedIndex {
  const index: IncludedIndex = new Map();
  for (const r of included ?? []) if (r.id) index.set(r.id, r);
  return index;
}

/** Read the id of a single-valued relationship linkage (`data` object), or
 *  null when the linkage is absent, null, or an (unexpected) array. */
export function singleRelId(
  rel: JsonApiRelationship | undefined,
): string | null {
  const data = rel?.data;
  if (!data || Array.isArray(data)) return null;
  return data.id ?? null;
}

/**
 * The RELATIONSHIPS the row resolves through, and they belong in the fieldset.
 *
 * Still declared explicitly rather than derived from the column set, for two
 * reasons. The mapper's `rel()` accessor must accept relationship names and
 * REFUSE attribute names, which needs the two vocabularies kept apart; and
 * `tests/Entity/ticket/Data/tickets.test.ts` pins this exact ORDER, while column
 * order would emit `parent_id, conductor_id, labels`.
 *
 * Measured (BB-292 spec fact 5): a fieldset listing attributes only comes back
 * with `relationships: (none)` while `included` still arrives — the sideloaded
 * parent and conductor are present but nothing maps them to a row, so PARENT,
 * COND and the label suffix blank with no error at all.
 */
export const TICKET_LIST_RELATIONSHIPS = [
  'labels',
  'parent_id',
  'conductor_id',
  // No column renders it: the who filter's client-side guard compares
  // `TicketRow.assigneeId` (BB-299 D4), so the linkage must survive the
  // sparse fieldset exactly like the rendered ones. The project filter's
  // client-side guard (BB-540) needs `projectId` for the same reason.
  'assignee_user_id',
  'project_id',
] as const;
type TicketListRelationship = (typeof TICKET_LIST_RELATIONSHIPS)[number];

/**
 * Requested but rendered by NO column: `workflow` feeds `TicketRow.type` (the
 * row's workflow mapping, kept after BB-299 dropped the type filter),
 * `closed` the closed predicate and `url` the `Y` copy, so they are required
 * and cannot be derived from the column set.
 *
 * This is the declared half of BB-294's fieldset rule: the fieldset is the
 * columns' union PLUS this list, and this list is an explicit declaration rather
 * than an unstated remainder.
 */
const TICKET_PREDICATE_ATTRIBUTES = [
  // The project Overview's workload counts read it.
  'derived_status',
  'workflow',
  'closed',
  'frozen',
  'url',
] as const;

/**
 * The ticket list's columns: the web lists' four (`placement.ts`
 * `TICKET_LIST_COLUMNS`), each with its width, cell value and fieldset entry
 * in ONE declaration (BB-294 AC 4). `Ctx` is `nowSeconds` for UPDATED.
 *
 * `satisfies` types `get`'s parameter without constraining `fields` to the union
 * derived from it below, which would be circular.
 */
export const TICKET_COLUMNS = [
  {
    // The web's Ticket cell: identifier and title. The only grower, so it
    // takes the row's surplus; no `min`, which 80 columns could not meet.
    key: TICKET_LIST_COLUMNS[0].key,
    label: TICKET_LIST_COLUMNS[0].label,
    width: 0,
    grow: 3,
    fields: ['identifier', 'title', 'labels'],
    get: (r: TicketRow) =>
      `${r.identifier}  ${r.title}${r.labels?.length ? `  [${r.labels.join(',')}]` : ''}`,
  },
  {
    // 13 is `qualification`, the longest state (BB-345 D3): fixed, because
    // `cellText` cuts against the declared width.
    key: TICKET_LIST_COLUMNS[1].key,
    label: TICKET_LIST_COLUMNS[1].label,
    width: 13,
    fields: ['state'],
    get: (r: TicketRow) => r.state,
  },
  {
    // Assignee and runner in one cell, as the web merges them.
    key: TICKET_LIST_COLUMNS[2].key,
    label: TICKET_LIST_COLUMNS[2].label,
    width: 20,
    fields: ['assignee_initials', 'conductor_id'],
    get: (r: TicketRow) =>
      [r.assigneeInitials || '—', ...(r.conductor ? [r.conductor] : [])].join(
        ' · ',
      ),
  },
  {
    // `just now` is the longest age label.
    key: TICKET_LIST_COLUMNS[3].key,
    label: TICKET_LIST_COLUMNS[3].label,
    width: 8,
    fields: ['changed'],
    get: (r: TicketRow, nowSeconds: number) => {
      const changed = Date.parse(r.changed ?? '');
      return humanizeAge(
        Number.isNaN(changed) ? null : changed / 1000,
        nowSeconds,
      );
    },
  },
] as const satisfies readonly ListColumn<TicketRow, number>[];

/**
 * The ticket list, declared once (BB-345 D2/D10): its columns, the noun every
 * one of its node ids is prefixed with and the footer counts in, and what it says
 * when it is empty.
 */
export const TICKET_TABLE = {
  noun: 'ticket',
  columns: TICKET_COLUMNS,
  emptyMessage: 'No tickets.',
} as const satisfies ListTable<TicketRow, number>;

/** The tickets assigned to one conductor (Assigned tab): the same four columns. */
export const CONDUCTOR_TICKET_TABLE = {
  noun: 'ticket',
  columns: TICKET_COLUMNS,
  emptyMessage: 'No ticket is assigned to this runner.',
} as const satisfies ListTable<TicketRow, number>;

/** Every field any column is built from. */
type TicketColumnField = (typeof TICKET_COLUMNS)[number]['fields'][number];

/**
 * The ATTRIBUTES a ticket row needs, in the order the query string states them.
 *
 * The MEMBERSHIP is owned by the columns — every entry here must be a
 * `TicketListAttribute`, i.e. a field some column declares or a predicate-only
 * one, and `AssertExhaustive` below refuses to compile if the columns declare a
 * field this list forgot. So a column still cannot exist outside the request
 * (BB-294 AC 4) and removing a field from a column still breaks the mapper
 * (AC 5).
 *
 * The ORDER is declared rather than derived, because
 * `tests/Entity/ticket/Data/query.test.ts` pins the emitted
 * `fields[bb_ticket--bb_ticket]=…` sequence, and BB-294 is behaviour-neutral
 * down to the bytes on the wire. Column order would emit `title` last (it rides
 * the trailing TITLE column) instead of second.
 */
export const TICKET_LIST_ATTRIBUTES = [
  'identifier',
  'title',
  'state',
  'assignee_initials',
  'changed',
  'derived_status',
  'workflow',
  'closed',
  'frozen',
  'url',
] as const satisfies readonly TicketListAttribute[];

/**
 * Compile-time proof that the request above covers every field the columns
 * declare — the half `satisfies` cannot check, since it only rejects entries that
 * are not attributes and would accept a list that is merely too short.
 */
type AssertExhaustive<T extends true> = T;
type _TicketRequestCoversEveryColumn = AssertExhaustive<
  Exclude<
    TicketListAttribute,
    (typeof TICKET_LIST_ATTRIBUTES)[number]
  > extends never
    ? true
    : false
>;

/** What `addFields('bb_ticket--bb_ticket', …)` takes. */
export const TICKET_LIST_FIELDS: string[] = [
  ...TICKET_LIST_ATTRIBUTES,
  ...TICKET_LIST_RELATIONSHIPS,
];

/** The sideloaded conductor renders one column: its label. */
export const TICKET_CONDUCTOR_INCLUDE_FIELDS: string[] = ['label'];

/**
 * A key the list read really requests. Reading anything else is a TYPE ERROR,
 * which is how "add a column, forget the fieldset" fails loudly (AC-5) — and since
 * BB-294 the union DERIVES from the columns, so removing a field from a column
 * stops the mapper below compiling.
 */
type TicketListAttribute =
  | Exclude<TicketColumnField, TicketListRelationship>
  | (typeof TICKET_PREDICATE_ATTRIBUTES)[number];

/** Map a RAW JSON:API `data[]` entry (from client.get) to a table row.
 *  `included` resolves the parent identifier + conductor label from the
 *  sideloaded relationships (AC-5); absent/unresolved → null (AC-2/4). */
export function mapTicketData(
  item: JsonApiResource,
  included?: IncludedIndex,
): TicketRow {
  const a = item.attributes ?? {};
  // Keyed on the fieldset, so `str('changed')` cannot compile until `changed` is
  // requested. The `??` fallbacks below still guard a genuinely ABSENT value —
  // a different thing from an unrequested one.
  const str = (key: TicketListAttribute): string | undefined =>
    typeof a[key] === 'string' ? (a[key] as string) : undefined;
  const raw = (key: TicketListAttribute): unknown => a[key];
  const rel = (key: TicketListRelationship): JsonApiRelationship | undefined =>
    item.relationships?.[key];

  const labelData = rel('labels')?.data;
  const labels = Array.isArray(labelData)
    ? labelData.map((l) => l.id).filter(Boolean)
    : labelData
      ? [labelData.id]
      : [];
  const index = included ?? new Map();
  const parentId = singleRelId(rel('parent_id'));
  const parent = parentId
    ? (asString(index.get(parentId)?.attributes?.identifier) ?? null)
    : null;
  const conductorId = singleRelId(rel('conductor_id'));
  const conductor = conductorId
    ? (asString(index.get(conductorId)?.attributes?.label) ?? null)
    : null;
  return {
    id: item.id ?? '',
    identifier: str('identifier') ?? item.id ?? '',
    title: str('title') ?? 'Untitled',
    state: str('state') ?? 'unknown',
    assigneeInitials: str('assignee_initials') ?? '',
    changed: str('changed') ?? null,
    derivedStatus: str('derived_status') ?? 'idle',
    labels,
    type: str('workflow') ?? null,
    parent,
    conductor,
    assigneeId: singleRelId(rel('assignee_user_id')),
    projectId: singleRelId(rel('project_id')),
    closed:
      typeof raw('closed') === 'boolean' ? (raw('closed') as boolean) : false,
    frozen:
      typeof raw('frozen') === 'boolean' ? (raw('frozen') as boolean) : false,
    url: str('url'),
  };
}

/**
 * Map a whole single-resource document (the shape `loadTicketDetail` returns)
 * to a table row — BB-252.
 *
 * The kernel needs this after an assignment save from the ticket list: the row
 * is rebuilt from the re-read the submit path already performs, so there is no
 * extra request, the selection cannot move, and there stays exactly ONE row
 * mapper. It takes a document rather than exposing `indexIncluded` and its
 * index type, which would leak this file's sideload mechanism into the caller;
 * the kernel says only *what* it wants, and how a row is built stays here.
 */
export function mapTicketDocument(document: {
  data?: JsonApiResource;
  included?: JsonApiResource[];
}): TicketRow {
  return mapTicketData(document.data ?? {}, indexIncluded(document.included));
}

/** One page of ticket rows plus whether another page exists — the shared
 *  {@link Page}, whose four members and their meaning are documented there
 *  (BB-294). */
export type TicketPage = Page<TicketRow>;

/**
 * How many tickets the criteria match once the `closed` criterion is DROPPED —
 * BB-370.
 *
 * The size of the COLLECTION, never of a page: it is the server's own
 * `meta.count` (BB-305), read off a one-row response, so an answer of 285 costs
 * the same single read as an answer of 1 and cannot be a recount of whatever the
 * screen happens to be holding. `null` when the server reports no count, which
 * `readTotal` already treats as the explicit unknown rather than as a zero.
 *
 * It builds the SAME query as {@link loadFilteredTickets} — the same `filter[search]` over
 * identifier/title, the same project/state/parent/who ANDs — with exactly one
 * criterion removed. That is what makes the number it returns an answer to "how
 * many is `closed` holding back" and not to some other question; a second,
 * hand-written query here could drift from the one the rows came from, and then
 * the count beside `No tickets.` would describe a different collection than the
 * emptiness it explains.
 *
 * `includes: false` and `page[limit]=1`: no row is mapped, so no sideload is worth
 * requesting.
 */
export async function countTicketsIgnoringClosed(
  client: DropshClient,
  projectId: string,
  criteria: TicketCriteria,
): Promise<number | null> {
  const params = buildTicketQueryParams(
    projectId,
    { ...criteria, closed: null },
    { page: { size: 1, index: 0 }, includes: false },
  );
  const page = await loadPage<never>(
    client,
    'bb_ticket/bb_ticket',
    params,
    () => [],
    0,
    { offset: 0, limit: 1 },
  );
  return page.total;
}

/** Server-side filtered/searched ticket list for a project — ONE page of it. The
 *  query sideloads `parent_id` + `conductor_id`; each row's parent/conductor is
 *  resolved from the document's `included` (AC-5). */
export async function loadFilteredTickets(
  client: DropshClient,
  projectId: string,
  criteria: TicketCriteria,
  page = 0,
): Promise<TicketPage> {
  // The window this read asks for, stated once and handed BOTH to the query
  // builder and to the page it produces, so the offset the screen positions with
  // is the offset the server was sent (BB-312 D3).
  const window: PageWindow = {
    offset: page * LIST_PAGE_SIZE,
    limit: LIST_PAGE_SIZE,
  };
  const params = buildTicketQueryParams(projectId, criteria, {
    page: { size: window.limit, index: page },
  });
  return loadPage(
    client,
    'bb_ticket/bb_ticket',
    params,
    (data, included) => {
      const index = indexIncluded(included);
      return data.map((item) => mapTicketData(item, index));
    },
    page,
    window,
  );
}

/**
 * BB-540 — the My work overload: `projectId === undefined && userId !== undefined`.
 *
 * The user ticket builder already pins `projectFromCriteria: true`, so
 * `criteria.project` becomes a filter when set (AC-2). When `projectId` is
 * undefined we pass that signal to the builder and it skips the project
 * filter (D1 of the original `buildUserTicketQueryParams`).
 */
export async function loadFilteredUserTickets(
  client: DropshClient,
  userId: string,
  criteria: TicketCriteria,
  page = 0,
): Promise<TicketPage> {
  const window: PageWindow = {
    offset: page * LIST_PAGE_SIZE,
    limit: LIST_PAGE_SIZE,
  };
  const params = buildUserTicketQueryParams(userId, criteria, {
    page: { size: window.limit, index: page },
  });
  return loadPage(
    client,
    'bb_ticket/bb_ticket',
    params,
    (data, included) => {
      const index = indexIncluded(included);
      return data.map((item) => mapTicketData(item, index));
    },
    page,
    window,
  );
}

/** One page of tickets assigned to a user (BB-377 D2). */
export async function loadUserTickets(
  client: DropshClient,
  userId: string,
  criteria: TicketCriteria,
  page = 0,
): Promise<TicketPage> {
  const window: PageWindow = {
    offset: page * LIST_PAGE_SIZE,
    limit: LIST_PAGE_SIZE,
  };
  const params = buildUserTicketQueryParams(userId, criteria, {
    page: { size: window.limit, index: page },
  });
  return loadPage(
    client,
    'bb_ticket/bb_ticket',
    params,
    (data, included) => {
      const index = indexIncluded(included);
      return data.map((item) => mapTicketData(item, index));
    },
    page,
    window,
  );
}

/** Every open ticket assigned to one user, or an error instead of a prefix. */
export async function loadAllUserTickets(
  client: DropshClient,
  userId: string,
  criteria: TicketCriteria,
): Promise<TicketPage> {
  const rows: TicketRow[] = [];
  let pageIndex = 0;
  while (true) {
    const page = await loadUserTickets(client, userId, criteria, pageIndex);
    if (page.withheld) {
      throw new Error('the control plane withheld assigned ticket rows');
    }
    rows.push(...page.rows);
    if (!page.hasNext) {
      return {
        rows,
        hasNext: false,
        page: 0,
        total: rows.length,
        window: null,
      };
    }
    pageIndex += 1;
  }
}

/** The stall reason as people read it: the API keeps its conductor values. */
export const stallLabel = (reason: string): string =>
  ({
    'no conductor': 'no runner',
    'conductor no access': 'no access',
  })[reason] ?? reason;
