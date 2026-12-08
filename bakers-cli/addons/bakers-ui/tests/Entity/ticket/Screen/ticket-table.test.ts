// The TICKET list's table: its columns, their order and the values they carry.
//
// BB-340 Task 7 — it was `ticketTableRows`, a component wrapping
// `lib/table.ts`. Both are gone: the list screen builds the table itself from
// `TICKET_COLUMNS` through `listTableTree`, so this drives that pair directly and
// reads the CELLS rather than a padded line. The one case that cannot be made
// here any more is the fixed-column offset — the columns are placed by Yoga now,
// so it is asserted against a real renderer in
// `tests-bun/Screen/list-table.test.ts`.
import { expect, it } from 'vitest';
import { listTableTree } from '../../../../src/Entity/collection.js';
import {
  TICKET_TABLE,
  type TicketRow,
} from '../../../../src/Entity/ticket/Data/tickets.js';
import { cellValues, nodeById } from '../../../render-tree.js';

const NOW = Date.parse('2026-12-07T12:00:00Z') / 1000;

const table = (
  tickets: TicketRow[],
  emptyMessage?: string,
): ReturnType<typeof listTableTree> =>
  listTableTree(
    emptyMessage === undefined
      ? TICKET_TABLE
      : { ...TICKET_TABLE, emptyMessage },
    tickets,
    NOW,
    { selectedIndex: -1 },
  );

/** The cell texts of one node, in column order. */
const cells = (
  tree: ReturnType<typeof listTableTree>,
  id: string,
): string[] => {
  const node = nodeById(tree, id);
  if (node === undefined) throw new Error(`no node ${id}`);
  return cellValues(node);
};

/** A node's props, by id — the layout a cell DECLARES. */
const propsOf = (
  tree: ReturnType<typeof listTableTree>,
  id: string,
): Record<string, unknown> => {
  const node = nodeById(tree, id);
  if (node === undefined) throw new Error(`no node ${id}`);
  return node.props as Record<string, unknown>;
};

const TICKET: TicketRow = {
  id: 't1',
  identifier: 'BB-1',
  title: 'A title',
  state: 'spec',
  assigneeInitials: 'CW',
  changed: '2026-12-07T11:00:00Z',
  derivedStatus: 'running',
  labels: ['bug'],
  parent: 'BB-175',
  conductor: 'cw-framework',
} as TicketRow;

it('renders the web columns: Ticket, State, Assignee, Updated', () => {
  expect(cells(table([]), 'ticket-header')).toEqual([
    'TICKET',
    ' STATE',
    ' ASSIGNEE',
    ' UPDATED',
  ]);
});

it('renders one row per ticket, cell by cell', () => {
  expect(cells(table([TICKET]), 'ticket-row-t1')).toEqual([
    // The blank leading every cell but the first is the column separator.
    'BB-1  A title  [bug]',
    ' spec',
    ' CW · cw-framework',
    ' 1h ago',
  ]);
});

it('an unassigned ticket without a runner shows the sentinel alone', () => {
  const row = cells(
    table([{ ...TICKET, assigneeInitials: '', conductor: null }]),
    'ticket-row-t1',
  );
  expect(row[2]).toBe(' —');
});

it('a ticket without a change time shows the sentinel as its age', () => {
  const row = cells(table([{ ...TICKET, changed: null }]), 'ticket-row-t1');
  expect(row[3]).toBe(' —');
});

it('an over-long runner label is cut at the column WITH AN ELLIPSIS', () => {
  const row = cells(
    table([
      { ...TICKET, conductor: 'a-really-long-conductor-name-way-over-14' },
    ]),
    'ticket-row-t1',
  );
  expect(row[2]).toBe(' CW · a-really-long-…');
});

it('an empty project renders the header and the empty message, and no row', () => {
  const tree = table([]);
  expect(cellValues(tree).at(-1)).toBe('No tickets.');
  expect(nodeById(tree, 'ticket-row-t1')).toBeUndefined();
});

it('a custom emptyMessage overrides the default when there are no rows', () => {
  expect(
    cellValues(table([], 'No tasks match the current search/filters.')).at(-1),
  ).toBe('No tasks match the current search/filters.');
});

it('a long project prefix keeps its ticket number: the Ticket cell is the grower', () => {
  const tree = table([
    { ...TICKET, id: 't1', identifier: 'ANERKENNUNGSPORTAL-123' },
  ]);
  const ticket = propsOf(tree, 'ticket-cell-t1-title');
  expect(String(ticket.content).trimEnd()).toBe(
    'ANERKENNUNGSPORTAL-123  A title  [bug]',
  );
  expect(ticket.width).toBeUndefined();
});
