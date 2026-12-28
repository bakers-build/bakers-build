// Where `bakers ui` places ticket content: the web ticket page
// (`bb_ticket.full`'s Display Builder layout) and the web ticket lists
// (`views.view.tickets`), mirrored in one declaration. The renderers read it;
// `tests/Entity/ticket/placement.test.ts` compares it with the web config and
// accepts only the differences `README.md` › *Terminal deviations* names.
import { LIST_PAGE_SIZE } from '../cycle.js';
import type { AddonSlot } from './addon-slots.js';

/** Region → its items, in display order. */
export type Placement = Readonly<Record<string, readonly string[]>>;

/** The main area: the web canvas zones, in order, with the TUI-only Threads. */
export const TICKET_CANVAS = [
  'Description',
  'Sub-tickets',
  'Threads',
  'Acceptance criteria',
  'Runs',
  'Documents',
] as const;
export type CanvasZone = (typeof TICKET_CANVAS)[number];

/**
 * The Documents zone's tab label per comment type. Which comments are documents,
 * and their order, come from the ticket's computed `documents` field; this list
 * only names them, and the contract test keeps it equal to `TicketDocuments::labels()`.
 */
export const TICKET_DOCUMENTS = [
  { type: 'spec', label: 'Spec' },
  { type: 'plan', label: 'Plan' },
  { type: 'test', label: 'Test plan' },
  { type: 'review', label: 'Review' },
] as const;

/**
 * The sidebar: the web inspector's groups and add-on slot, with the TUI-only
 * groups. The slot is an extension point name; its add-ons draw a card there.
 * Links is the web header's link strip, which has no room in the terminal's.
 */
export const TICKET_INSPECTOR = [
  'Reviews',
  'TICKET_OVERVIEW_SIDEBAR',
  'Properties',
  'Links',
  'Code',
  'Status',
] as const;
export type InspectorGroup = Exclude<
  (typeof TICKET_INSPECTOR)[number],
  AddonSlot
>;

/** The Properties group: the web property form's fields, with the TUI label. */
export const TICKET_PROPERTIES = [
  { field: 'assignee_user_id', label: 'assignee' },
  { field: 'reviewers', label: 'reviewers' },
  { field: 'conductor_id', label: 'runner' },
  { field: 'priority', label: 'priority' },
  { field: 'time_estimate', label: 'estimate' },
  { field: 'labels', label: 'labels' },
  { field: 'recipe', label: 'recipe' },
  { field: 'ticket_type', label: 'type' },
  { field: 'parent_id', label: 'parent' },
  { field: 'blocked_by', label: 'blocked by' },
  { field: 'origin', label: 'origin' },
] as const;
export type TicketPropertyField = (typeof TICKET_PROPERTIES)[number]['field'];

/** The Code group's rows. */
export const TICKET_CODE = [
  { field: 'branch_name', label: 'branch' },
  { field: 'base_branch', label: 'base' },
  { field: 'environments', label: 'environments' },
] as const;

/** The ticket list columns; `merges` are web columns drawn in the same cell. */
export const TICKET_LIST_COLUMNS = [
  { key: 'title', label: 'TICKET', merges: [] },
  { key: 'state', label: 'STATE', merges: [] },
  { key: 'assignee', label: 'ASSIGNEE', merges: ['conductor'] },
  { key: 'changed', label: 'UPDATED', merges: [] },
] as const;

/** Per web list display: its exposed filter identifier → the TUI key. */
const TICKET_LIST_FILTERS = {
  my_work: { title: '/', state: 's', parent: 'p', project: 'r', closed: 'x' },
  project_tickets: {
    title: '/',
    state: 's',
    assignee: 'w',
    owner: 'o',
    parent: 'p',
    closed: 'x',
  },
} as const;

const listPlacement = (
  display: keyof typeof TICKET_LIST_FILTERS,
): Placement => ({
  [`${display}.columns`]: TICKET_LIST_COLUMNS.map((column) =>
    [column.key, ...column.merges].join(' + '),
  ),
  [`${display}.pager`]: ['full', `${LIST_PAGE_SIZE} per page`],
  [`${display}.filters`]: Object.keys(TICKET_LIST_FILTERS[display]).sort(),
});

/** Everything above as regions, keyed like the web side of the contract test. */
export const TICKET_PLACEMENT: Placement = {
  // The ticket's own tabs beside its single page; the web page has none.
  tabs: ['Runs', 'Threads', 'Addons'],
  canvas: TICKET_CANVAS,
  documents: TICKET_DOCUMENTS.map((document) => document.label),
  inspector: TICKET_INSPECTOR,
  reviews: ['List'],
  properties: TICKET_PROPERTIES.map((property) => property.field),
  code: TICKET_CODE.map((row) => row.field),
  ...listPlacement('my_work'),
  ...listPlacement('project_tickets'),
};

const slug = (item: string): string =>
  item
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-|-$/g, '');

/**
 * Every difference between the web and the TUI that `deviations` does not
 * name, plus every named deviation that no longer is one (`stale <id>`).
 *
 * A missing or added item is `<region>:<item>` and may be named. The shared
 * items in another order (`<region>:order`) or an unnamed TUI-only item before
 * a shared one (`<region>:interleaved`) never may: the web order is kept, and
 * only a named TUI-only item may sit between web items.
 */
export function placementDrift(
  web: Placement,
  tui: Placement,
  deviations: readonly string[],
): string[] {
  const named: string[] = [];
  const always: string[] = [];
  for (const region of new Set([...Object.keys(web), ...Object.keys(tui)])) {
    const ours = tui[region] ?? [];
    const theirs = web[region] ?? [];
    const shared = ours.filter((item) => theirs.includes(item));
    for (const item of [...theirs, ...ours])
      if (!shared.includes(item)) named.push(`${region}:${slug(item)}`);
    if (
      shared.join('\n') !==
      theirs.filter((item) => ours.includes(item)).join('\n')
    )
      always.push(`${region}:order`);
    const placed = ours.filter(
      (item) =>
        shared.includes(item) ||
        !deviations.includes(`${region}:${slug(item)}`),
    );
    if (placed.slice(0, shared.length).some((item) => !shared.includes(item)))
      always.push(`${region}:interleaved`);
  }
  return [
    ...named.filter((id) => !deviations.includes(id)),
    ...always,
    ...deviations
      .filter((id) => !named.includes(id))
      .map((id) => `stale ${id}`),
  ];
}
