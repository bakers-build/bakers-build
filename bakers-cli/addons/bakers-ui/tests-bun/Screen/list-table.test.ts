import { afterEach, describe, expect, it } from 'bun:test';
import { listTableTree } from '../../src/Entity/collection.js';
import {
  TICKET_TABLE,
  type TicketRow,
} from '../../src/Entity/ticket/Data/tickets.js';
import { mountTree } from '../../src/Kernel/mount.js';
import { type BareHarness, createHarness } from '../tui-harness.js';

/**
 * BB-340 Task 7 — the ticket table's LAYOUT, against real Yoga.
 *
 * `lib/table.ts` padded every column with `pad()` (which measured display
 * columns through `lib/width.ts`) and truncated an over-wide value with an
 * ellipsis, so the fixed-column layout was a property of a string and could be
 * asserted on one. It is a property of the renderer now: each cell declares its
 * column's `width` and `truncate: true`, and Yoga places them. The vitest suite
 * may not measure columns (D8) — this is where the same facts are checked, in the
 * one place they became true.
 */
const live: BareHarness[] = [];
const newHarness = async (columns: number): Promise<BareHarness> => {
  const harness = await createHarness({ columns, rows: 8 });
  live.push(harness);
  return harness;
};
afterEach(() => {
  for (const harness of live.splice(0)) harness.renderer.destroy();
});

const ticket = (over: Partial<TicketRow>): TicketRow =>
  ({
    id: 't1',
    identifier: 'BB-1',
    title: 'TITLE-MARK',
    state: 'todo',
    priority: null,
    assigneeInitials: 'CW',
    derivedStatus: 'idle',
    parent: 'BB-175',
    conductor: 'x',
    ...over,
  }) as TicketRow;

const paint = async (
  harness: BareHarness,
  tickets: TicketRow[],
): Promise<string[]> => {
  mountTree(
    harness.renderer,
    harness.root,
    listTableTree(TICKET_TABLE, tickets, undefined, { selectedIndex: -1 }),
  );
  await harness.renderOnce();
  // The render buffer is a GRID, so every row is `width` cells wide; the composed
  // rows these are compared against were not. Trimming the right edge is what
  // makes the two comparable, exactly as `tui-harness.ts` does for the kernel.
  return harness
    .captureCharFrame()
    .split('\n')
    .map((row) => row.replace(/\s+$/, ''));
};

describe('the ticket table is laid out in fixed columns', () => {
  it('keeps STATE at the same offset however long the title is', async () => {
    // The Ticket cell is the grower and the three web columns after it are
    // fixed, so STATE starts in the same terminal column either way.
    const short = (await paint(await newHarness(120), [ticket({})]))[1] ?? '';
    const long =
      (
        await paint(await newHarness(120), [
          ticket({
            title: 'A title far longer than the cell could ever show '.repeat(
              4,
            ),
          }),
        ])
      )[1] ?? '';
    expect(short.indexOf(' todo ')).toBeGreaterThan(0);
    expect(long.indexOf(' todo ')).toBe(short.indexOf(' todo '));
  });

  it('clips an over-wide runner inside its own column, ELLIPSIS AND ALL', async () => {
    const row =
      (
        await paint(await newHarness(120), [
          ticket({ conductor: 'a-really-long-conductor-name-way-over-14' }),
        ])
      )[1] ?? '';
    expect(row).not.toContain('a-really-long-conductor-name-way-over-14');
    // 19 columns of `CW · <runner>` plus the `…`: the 20 of the column, then
    // the one-column gap and UPDATED right behind them.
    const cut = row.indexOf('CW · a-really-long-…');
    expect(cut).toBeGreaterThan(0);
    expect(row.indexOf('—', cut + 20)).toBe(cut + 21);
  });

  it('paints the header and a row BYTE-IDENTICALLY to the row surface', async () => {
    // The web lists' four columns (placement.ts): Ticket grows, STATE is
    // `qualification` wide, ASSIGNEE fits initials and a runner, UPDATED an age.
    const painted = await paint(await newHarness(100), [
      ticket({
        id: 'uuid-1',
        identifier: 'BB-294',
        title: 'Centralize the TUI list logic',
        state: 'spec',
        labels: ['work:code'],
        conductor: 'cw-framework',
      }),
    ]);
    expect(painted[0]).toBe(
      'TICKET                                                   STATE         ASSIGNEE             UPDATED',
    );
    expect(painted[1]).toBe(
      'BB-294  Centralize the TUI list logic  [work:code]       spec          CW · cw-framework    —',
    );
  });
});
