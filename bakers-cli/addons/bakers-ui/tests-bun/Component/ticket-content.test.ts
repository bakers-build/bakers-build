import { describe, expect, it } from 'bun:test';
import { BoxRenderable, h, type VNode } from '@opentui/core';
import {
  MarkdownLines,
  markdownLines,
} from '../../src/Component/markdown/index.js';
import {
  TicketContent,
  type TicketContentProps,
} from '../../src/Entity/ticket/Component/ticket-content/index.js';
import { ticketContentModel } from '../../src/Entity/ticket/Component/ticket-content/model.js';
import type { AssignmentLabels } from '../../src/Entity/ticket/Component/ticket-detail/index.js';
import type { TicketAddons } from '../../src/Entity/ticket/Data/addons.js';
import { UNDERLINE } from '../../src/lib/vnode.js';
import type { JsonApiResource, TicketDetailDocument } from '../../src/types.js';
import { type PaintedSpan, paintTree } from '../paint-tree.js';

const BOLD_BIT = 1;
const ITALIC_BIT = 4;
const NOW = Math.floor(Date.parse('2026-07-18T20:03:00Z') / 1000);

const labels: AssignmentLabels = {
  users: [{ id: 'user-1', label: 'Pat' }],
  conductors: [{ id: 'cond-1', label: 'runner-1' }],
};

type Span = PaintedSpan;

const paint = (build: () => VNode, width: number, height = 32) =>
  paintTree(build, width, height);

function comment(fixture: {
  id: string;
  type?: string;
  author?: string;
  created?: string;
  internalId?: number;
  body?: string;
}): JsonApiResource {
  return {
    type: 'bb_comment--bb_comment',
    id: fixture.id,
    attributes: {
      bb_comment_type: fixture.type ?? 'comment',
      author_name: fixture.author ?? 'ann',
      created: fixture.created ?? '2026-07-18T20:00:00Z',
      drupal_internal__id: fixture.internalId ?? 1,
      body: { value: fixture.body ?? '' },
    },
  };
}

function document(
  attributes: Record<string, unknown> = {},
  included: JsonApiResource[] = [],
  // The ticket's computed `documents` field: the comments the server picked.
  documents: string[] = [],
): TicketDetailDocument {
  return {
    data: {
      id: 'ticket-1',
      attributes: {
        title: 'content render',
        description: { value: 'Short description body.' },
        branch_name: 'feat/a_b_c',
        base_branch: 'develop',
        links: [{ title: 'Result', uri: 'https://example.test/result' }],
        time_estimate: 14_400,
        ...attributes,
      },
      relationships: {
        assignee_user_id: { data: { id: 'user-1' } },
        conductor_id: { data: { id: 'cond-1' } },
        environments: { data: [] },
        documents: {
          data: documents.map((id) => ({ type: 'bb_comment--bb_comment', id })),
        },
      },
    },
    included: [
      {
        id: 'user-1',
        type: 'user--user',
        attributes: { display_name: 'Pat' },
      },
      {
        id: 'cond-1',
        type: 'bb_conductor--bb_conductor',
        attributes: { label: 'runner-1' },
      },
      ...included,
    ],
  };
}

const noop = () => {
  // Selection and toggle are supplied by the screen; these cases inspect paint.
};

/** The content tree with the screen-owned inputs these cases do not vary. */
const content = (
  props: Omit<TicketContentProps, 'id' | 'terminalColumns' | 'onDocumentTab'>,
  terminalColumns = 80,
): VNode =>
  TicketContent({
    id: 'ticket-content',
    terminalColumns,
    onDocumentTab: noop,
    ...props,
  });

/** The ticket page; `expandedKeys` defaults to a fresh visit's. */
const paintPage = (
  doc: TicketDetailDocument,
  expandedKeys?: ReadonlySet<string>,
  width = 80,
  height = 32,
  selectedKey?: string,
) => {
  const model = ticketContentModel(doc, labels, NOW);
  return paint(
    () =>
      content(
        {
          model,
          expandedKeys: expandedKeys ?? new Set<string>(),
          select: noop,
          toggle: noop,
          ...(selectedKey === undefined ? {} : { selectedKey }),
        },
        width,
      ),
    width,
    height,
  );
};

const allSpans = (spans: Span[][]): Span[] => spans.flat();

const runOf = (spans: Span[][], text: string): Span | undefined =>
  allSpans(spans).find((span) => span.text === text) ??
  allSpans(spans).find((span) => span.text.includes(text));

/** A painted row without the Card's side borders. */
const bare = (row: string | undefined): string =>
  (row ?? '').replace(/[│]/g, '').trim();

describe('TicketContent', () => {
  it('shows the description extract while collapsed and the Summary document while expanded', async () => {
    const summaryBody = Array.from(
      { length: 8 },
      (_line, index) => `status line ${index}`,
    ).join('\n');
    const doc = document(
      {
        description: {
          value:
            '## Context\n\nVisible description paragraph.\n\nDESCRIPTION-TAIL',
        },
      },
      [
        comment({
          id: 'sum-1',
          type: 'summary',
          body: summaryBody,
          internalId: 4,
        }),
      ],
      ['sum-1'],
    );
    const painted = await paintPage(doc, new Set(['document:summary']), 80, 60);
    expect(painted.frame).toContain('* Description');
    expect(painted.frame).toContain('Documents');
    expect(painted.frame).toContain('Summary');
    expect(painted.frame).not.toContain('[Description]');
    // The canvas order: Description above the Documents zone.
    expect(painted.frame.indexOf('* Description')).toBeLessThan(
      painted.frame.indexOf('Documents'),
    );
    expect(painted.frame).toContain('status line 7');
    expect(painted.frame).toContain('Visible description paragraph.');
    expect(painted.frame).not.toContain('DESCRIPTION-TAIL');
  });

  it('paints the addons card empty state and an empty answer like the web card', async () => {
    const doc = document();
    const model = ticketContentModel(doc, labels, NOW);
    const message = {
      key: 'tunnel',
      label: 'Share tunnels',
      input: null,
      access: 'view',
      access_ok: true,
    };
    const addon = (latest: TicketAddons['addons'][number]['latest']) => ({
      id: 'a1',
      name: 'ports',
      version: '0.1.0',
      contract: 2,
      label: 'Ports',
      messages: [message],
      latest,
      // In the Overview slot: an add-on there with no answer still draws its card.
      slots: [{ slot: 'TICKET_OVERVIEW_SIDEBAR', weight: 0 }],
    });
    const paintWith = (preview: TicketAddons) =>
      paint(
        () =>
          content({
            model,
            expandedKeys: new Set<string>(),
            select: noop,
            toggle: noop,
            addonsPreview: preview,
          }),
        80,
        80,
      );
    const empty = await paintWith({
      conductor: { status: 'online' },
      addons: [addon(null)],
    });
    expect(empty.frame).toContain('Share tunnels');
    expect(empty.frame).toContain('You have not sent a message to this addon.');
    const blank = await paintWith({
      conductor: { status: 'online' },
      addons: [
        addon({
          action: 'ports.tunnel',
          label: 'Share tunnels',
          status: 'done',
          result: { markdown: '' },
          changed: 0,
        }),
      ],
    });
    expect(blank.frame).toContain('Completed without a response.');
    expect(blank.frame).not.toContain('You have not sent a message');
  });

  it('paints every Details group and property without collapsing', async () => {
    const painted = await paintPage(document(), undefined, 80, 80);
    for (const group of [
      'Details',
      'Reviews',
      'Properties',
      'Code',
      'Relations',
      'Status',
    ])
      expect(painted.frame, group).toContain(group);
    expect(painted.frame).toContain('feat/a_b_c');
    expect(painted.frame).toContain('runner-1');
    expect(painted.frame).toContain('4h');
    expect(painted.frame).toMatch(/environments\s+:\s+none/);
    expect(painted.frame).not.toContain('No environments.');
    expect(painted.frame).not.toContain('No runner.');
    expect(painted.frame).toContain('Pat');
    expect(painted.frame).toContain('unknown');
    expect(painted.frame).not.toMatch(/… \+\d+ more lines/);
  });

  it('shows a done ticket one Details card, no sidebar tabs and no Stats', async () => {
    const painted = await paintPage(
      document({
        state: 'done',
        metrics: [
          { name: 'job_rating.score', value: '4.0000' },
          { name: 'ac_pass_rate', value: '0.8000', unit: 'ratio' },
        ],
      }),
      new Set(['section:Description']),
      80,
      80,
    );
    expect(painted.frame).toContain('Details');
    expect(painted.frame).not.toContain('[Details]');
    expect(painted.frame).not.toContain('Related');
    expect(painted.frame).not.toContain('Stats');
    expect(painted.frame).not.toMatch(/score\s+:\s+4/);
    expect(painted.frame).not.toContain('ac_pass_rate');
  });

  it('paints the Details card below the main area when narrow, on the right when wide', async () => {
    const doc = document();
    const stacked = await paintPage(doc, undefined, 80, 80);
    const stackedDescription = stacked.rows.findIndex((row) =>
      row.includes('* Description'),
    );
    const stackedDetails = stacked.rows.findIndex((row) =>
      row.includes('Details'),
    );
    expect(stackedDetails).toBeGreaterThan(stackedDescription);
    expect(stacked.frame).toContain('runner-1');
    expect(stacked.frame).toMatch(/╭/);

    const wide = await paintPage(doc, undefined, 120, 60);
    const descriptionRow = wide.rows.find((row) =>
      row.includes('* Description'),
    );
    const descriptionCol = descriptionRow?.indexOf('* Description');
    const detailsCol = wide.rows
      .find((row) => row.includes('Details'))
      ?.indexOf('Details');
    expect(descriptionCol, 'Description headline is painted').toBeDefined();
    expect(detailsCol, 'Details sits in the right column').toBeDefined();
    expect(
      detailsCol,
      'the Card sits to the right of Description',
    ).toBeGreaterThan(descriptionCol ?? 0);
    expect(wide.frame).toMatch(/╭/);
    expect(wide.frame).not.toContain('[Links]');
    expect(wide.frame).not.toContain(' links');
    expect(wide.frame).toContain('feat/a_b_c');
    // One `* <title>` row under Relations; the URL is its hyperlink.
    expect(wide.frame).toContain('* Result');
    expect(wide.frame).not.toContain('https://example.test/result');
    expect(wide.frame.indexOf('* Result')).toBeGreaterThan(
      wide.frame.indexOf('Relations'),
    );
    expect(wide.frame).toContain('runner-1');
    expect(wide.frame).not.toMatch(/… \+\d+ more lines/);
  });

  /** The `* <title>` rows of the Relations group (zone headlines also start `* `). */
  const linkRows = (rows: readonly string[]): string[] =>
    rows
      .slice(rows.findIndex((row) => row.includes('Relations')))
      .map(bare)
      .filter((row) => row.startsWith('* '));

  // The links sit in the Relations group at both widths, once, as one-line
  // `* <title>` rows: ticket, PR, then the other links; no URL text.
  for (const width of [80, 120]) {
    it(`paints the ticket URL, the PR and the other links under Relations at ${width} columns`, async () => {
      const painted = await paintPage(
        document({
          identifier: 'BAKERS-332',
          url: 'https://b.test/bakers/ticket/bakers-332',
          origin: 'https://tracker.test/16',
          links: [
            { title: 'Result', uri: 'https://example.test/result' },
            { title: 'PR', uri: 'https://github.com/o/r/pull/229' },
          ],
        }),
        undefined,
        width,
        80,
      );
      const relations = painted.rows.findIndex((row) =>
        row.includes('Relations'),
      );
      expect(relations).toBeGreaterThan(0);
      expect(linkRows(painted.rows)).toEqual(['* ticket', '* PR', '* Result']);
      // No URL text, no key, no underline on the link rows.
      expect(painted.frame).not.toContain('example.test/result');
      expect(painted.frame).not.toContain('github.com/o/r');
      expect(painted.frame).not.toContain('PR #229');
      expect(painted.frame).not.toContain('Result:');
      for (const [index, row] of painted.spans.entries())
        if (index >= relations && bare(painted.rows[index]).startsWith('* '))
          for (const span of row)
            expect(span.attributes & UNDERLINE, span.text).toBe(0);
      // The origin is a property, not a link row.
      // Wrapped where the sidebar is narrow, so only its start is matched.
      expect(painted.frame).toMatch(/origin\s+:\s+https:\/\/tracker\./);
    });
  }

  it('keeps a long URL to one `* <title>` row at 60 columns', async () => {
    const url = `https://example.test/${'segment/'.repeat(12)}end`;
    expect(url.length).toBeGreaterThan(100);
    const painted = await paintPage(
      document({ links: [{ title: 'Docs', uri: url }] }),
      undefined,
      60,
      80,
    );
    expect(linkRows(painted.rows)).toEqual(['* Docs']);
    expect(painted.frame).not.toContain('segment/');
  });

  it('gives a non-web origin one property line', async () => {
    const painted = await paintPage(
      document({ origin: 'legacy-tracker#16', links: [] }),
      undefined,
      80,
      80,
    );
    const at = painted.rows.findIndex((row) => /origin\s+:/.test(row));
    expect(bare(painted.rows[at])).toMatch(/^origin\s+:\s+legacy-tracker#16$/);
    expect(linkRows(painted.rows)).toEqual([]);
  });

  // AC-3: only the ticket row, no `none` placeholder for links.
  it('paints only the ticket row for a linkless ticket', async () => {
    const painted = await paintPage(
      document({
        identifier: 'BAKERS-1',
        url: 'https://b.test/bakers/ticket/bakers-1',
        links: [],
      }),
      undefined,
      80,
      80,
    );
    expect(linkRows(painted.rows)).toEqual(['* ticket']);
  });

  it('keeps feat/a_b_c literal in the Code group and document metadata', async () => {
    const doc = document(
      {},
      [
        comment({
          id: 'c-1',
          type: 'spec',
          author: 'feat/a_b_c',
          body: 'Looks good.',
        }),
      ],
      ['c-1'],
    );
    const painted = await paintPage(doc, new Set(['document:spec']), 80, 100);
    expect(painted.frame).toContain('feat/a_b_c');
    expect(painted.frame).not.toContain('feat/a c');
    expect(painted.frame).toContain('Looks good.');
    for (const span of allSpans(painted.spans).filter((s) =>
      s.text.includes('feat/a_b_c'),
    ))
      expect(span.attributes & ITALIC_BIT, span.text).toBe(0);
    expect(runOf(painted.spans, 'feat/a_b_c')).toBeDefined();
  });

  it('paints existing emphasis runs without demo copy', async () => {
    const doc = document({
      description: { value: 'The change is **shipped** today.' },
    });
    const painted = await paintPage(doc, new Set(['section:Description']));
    expect(painted.frame).toContain('shipped');
    expect(painted.frame).not.toContain('**');
    expect(runOf(painted.spans, 'shipped')?.attributes).toBe(BOLD_BIT);
    expect(painted.frame).not.toContain('Example document');
    expect(painted.frame).not.toContain('Example data');
    expect(painted.frame).not.toContain('Local interaction');
    expect(painted.frame).not.toContain('Click to count');
    expect(painted.frame).not.toContain('Tickets by state');
  });

  it('paints styled description runs through MarkdownLines', async () => {
    const source = await Bun.file(
      new URL(
        '../../src/Entity/ticket/Component/ticket-content/index.ts',
        import.meta.url,
      ),
    ).text();
    expect(source).toContain('MarkdownLines');
    expect(source).not.toContain('run.attributes');

    const body = [
      'The change is **shipped** and *also* uses `code` and ~~gone~~.',
      '',
      '## Outcome',
    ].join('\n');
    const content = await paintPage(
      document({ description: { value: body } }),
      new Set(['section:Description']),
    );
    const painter = await paint(
      () =>
        MarkdownLines({
          id: 'painter',
          lines: markdownLines(body),
          emphasis: true,
        }),
      80,
    );
    for (const token of ['shipped', 'also', 'code', 'gone', 'Outcome']) {
      const fromContent = runOf(content.spans, token);
      const fromPainter = runOf(painter.spans, token);
      expect(fromContent, token).toBeDefined();
      expect(fromPainter, token).toBeDefined();
      expect(fromContent?.attributes, token).toBe(fromPainter?.attributes);
      expect(fromContent?.fg.equals(fromPainter?.fg) ?? false, token).toBe(
        true,
      );
    }
  });

  it('shows the empty description and blank-document copy, and no Comments zone', async () => {
    const emptyDescription = await paintPage(
      document({ description: { value: '' } }),
      new Set(['section:Description']),
    );
    expect(emptyDescription.frame).toContain('No description.');

    // A type without a web document tab is not shown, as on the web.
    const page = await paintPage(
      document({}, [comment({ id: 'n', type: 'note', body: 'A NOTE' })]),
      new Set(['document:note']),
      80,
      60,
    );
    expect(page.frame).not.toContain('Comments');
    expect(page.frame).not.toContain('Note');
    expect(page.frame).not.toContain('A NOTE');

    const blank = await paintPage(
      document(
        {},
        [comment({ id: 'blank', type: 'plan', body: '   \n' })],
        ['blank'],
      ),
      new Set(['document:plan']),
      80,
      60,
    );
    expect(blank.frame).toContain('No content.');
  });

  it('omits the Documents zone when the ticket has no document', async () => {
    const painted = await paintPage(document(), undefined, 80, 60);
    expect(painted.frame).not.toContain('Documents');
    expect(painted.frame).not.toContain('No spec comment.');
  });

  it('paints zone headlines, Documents as tabs and one Details Card', async () => {
    const source = await Bun.file(
      new URL(
        '../../src/Entity/ticket/Component/ticket-content/index.ts',
        import.meta.url,
      ),
    ).text();
    expect(source).toContain('headlineContent(');
    expect(source).toContain('HeadlineMarkdown(');
    expect(source).not.toContain('HeatMap(');
    expect(source).toContain('sidebarCard(');
    expect(source).toContain('entry.title');
    expect(source).toContain('Card(');
    expect(source).not.toContain('Badge');

    const overview = await paintPage(
      document(),
      new Set(['section:Description']),
    );
    expect(overview.frame).not.toContain('Latest summary');
    expect(overview.frame).toContain('* Description');
    expect(overview.frame).not.toContain('[Description]');
    expect(overview.frame).not.toContain('Stats');
    expect(overview.frame).toContain('Short description body.');

    const planned = await paintPage(
      document(
        {},
        [
          comment({ id: 's', type: 'spec', body: 'SPEC-BODY', internalId: 2 }),
          comment({ id: 'p', type: 'plan', body: 'PLAN-BODY', internalId: 1 }),
        ],
        ['s', 'p'],
      ),
      new Set(['document:spec']),
      80,
      60,
    );
    expect(planned.frame).toContain('[Spec]');
    expect(planned.frame).toContain(' Plan ');
    expect(planned.frame).toContain('SPEC-BODY');
  });

  it('wraps to the parent width rather than the terminal', async () => {
    const token = 'W'.repeat(48);
    const doc = document({ description: { value: token } });
    const model = ticketContentModel(doc, labels, NOW);
    const expanded = new Set(['section:Description']);
    const tree = () =>
      content({
        model,
        expandedKeys: expanded,
        select: noop,
        toggle: noop,
      });
    const nested = await paint(
      () =>
        h(
          BoxRenderable,
          { id: 'wrapper', width: 40, flexDirection: 'column' },
          tree(),
        ),
      80,
      24,
    );
    const wide = await paint(
      () =>
        h(
          BoxRenderable,
          { id: 'wrapper', width: 80, flexDirection: 'column' },
          tree(),
        ),
      80,
      24,
    );
    const nestedHits = nested.rows.filter((row) => row.includes('W')).length;
    const wideHits = wide.rows.filter((row) => row.includes('W')).length;
    expect(nestedHits).toBeGreaterThan(1);
    expect(wideHits).toBe(1);
    const nestedWs = nested.frame.split('').filter((ch) => ch === 'W').length;
    expect(nestedWs).toBe(token.length);
  });
});
