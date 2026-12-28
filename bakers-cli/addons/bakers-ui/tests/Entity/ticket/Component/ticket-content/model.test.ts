import { describe, expect, it } from 'vitest';
import { lineText } from '../../../../../src/Component/section-list/index.js';
import { relativeCreated } from '../../../../../src/Entity/ticket/Component/comment-item/index.js';
import {
  DETAILS_KEY,
  resolveSelectedKey,
  retainExpandedKeys,
  ticketContentModel,
  ticketContentRowId,
} from '../../../../../src/Entity/ticket/Component/ticket-content/model.js';
import type { AssignmentLabels } from '../../../../../src/Entity/ticket/Component/ticket-detail/index.js';
import type {
  JsonApiResource,
  TicketDetailDocument,
} from '../../../../../src/types.js';

const NOW = Math.floor(Date.parse('2026-07-18T20:03:00Z') / 1000);
const TIED = '2026-07-21T10:00:00+00:00';

const labels: AssignmentLabels = {
  users: [{ id: 'user-1', label: 'Pat' }],
  conductors: [{ id: 'cond-1', label: 'runner-1' }],
};

interface CommentFixture {
  id?: string;
  type?: string;
  author?: string;
  created?: string | null;
  internalId?: number;
  body?: string;
}

function comment(fixture: CommentFixture): JsonApiResource {
  const attributes: Record<string, unknown> = {
    bb_comment_type: fixture.type ?? 'comment',
    author_name: fixture.author ?? 'ann',
  };
  if (fixture.created !== undefined) attributes.created = fixture.created;
  if (fixture.internalId !== undefined) {
    attributes.drupal_internal__id = fixture.internalId;
  }
  if (fixture.body !== undefined) attributes.body = { value: fixture.body };
  return {
    type: 'bb_comment--bb_comment',
    ...(fixture.id === undefined ? {} : { id: fixture.id }),
    attributes,
  };
}

function document(
  attributes: Record<string, unknown> = {},
  included: JsonApiResource[] = [],
  relationships: Record<string, unknown> = {},
): TicketDetailDocument {
  return {
    data: {
      id: 'ticket-1',
      type: 'bb_ticket--bb_ticket',
      attributes: {
        title: 'content model',
        description: { value: 'Short description body.' },
        branch_name: 'feat/a_b_c',
        base_branch: 'develop',
        links: [],
        ...attributes,
      },
      relationships: {
        assignee_user_id: { data: { id: 'user-1' } },
        conductor_id: { data: { id: 'cond-1' } },
        labels: { data: [] },
        parent_id: { data: null },
        sub_tickets: { data: [] },
        referenced_tickets: { data: [] },
        runs: { data: [] },
        environments: { data: [] },
        ...relationships,
      },
    },
    included: [
      {
        id: 'user-1',
        type: 'user--user',
        attributes: { display_name: 'Pat', name: 'pat' },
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

/** The ticket's computed `documents` field: the comments the server picked. */
const docs = (...ids: string[]) => ({
  documents: {
    data: ids.map((id) => ({ type: 'bb_comment--bb_comment', id })),
  },
});

const texts = (
  lines: readonly { toString?: unknown }[] | undefined,
): string[] =>
  (lines ?? []).map((line) => lineText(line as Parameters<typeof lineText>[0]));

const model = (doc: TicketDetailDocument) =>
  ticketContentModel(doc, labels, NOW);

const zone = (doc: TicketDetailDocument, title: string) =>
  model(doc).zones.find((item) => item.title === title)?.entries ?? [];

const group = (doc: TicketDetailDocument, title: string) =>
  model(doc).sidebar.groups.find((item) => item.title === title)?.items ?? [];

const value = (
  items: readonly { key: string; value: string }[],
  key: string,
): string | undefined => items.find((item) => item.key === key)?.value;

describe('the main area follows the web canvas', () => {
  it('places Description, Sub-tickets, Threads, Acceptance criteria, Runs, Documents in that order, with no Comments zone', () => {
    expect(model(document()).zones.map((item) => item.title)).toEqual([
      'Description',
      'Sub-tickets',
      'Threads',
      'Acceptance criteria',
      'Runs',
      'Documents',
    ]);
  });

  it('flattens the zones into selectable entries, then the Details card', () => {
    const doc = document(
      {},
      [
        comment({ id: 's', type: 'spec', created: TIED, body: 'spec' }),
        comment({ id: 'n', type: 'note', created: TIED, body: 'note' }),
      ],
      docs('s'),
    );
    expect(model(doc).selectableKeys).toEqual([
      'section:Description',
      'section:Runs',
      'document:spec',
      DETAILS_KEY,
    ]);
  });

  it('shows exactly the comments the documents field names, in its order', () => {
    const doc = document(
      {},
      [
        comment({ id: 'a', type: 'acceptance', created: TIED, body: 'AC-1' }),
        comment({
          id: 'p1',
          type: 'plan',
          created: '2026-07-01T00:00:00Z',
          body: 'plan old',
        }),
        comment({
          id: 'p2',
          type: 'plan',
          created: '2026-07-02T00:00:00Z',
          body: 'plan new',
        }),
        comment({ id: 's', type: 'spec', created: TIED, body: 'sum' }),
        comment({ id: 'r', type: 'review', created: TIED, body: 'OK' }),
      ],
      // The server decides; the older plan proves the TUI does not re-pick.
      docs('s', 'r', 'p1'),
    );
    const entries = zone(doc, 'Documents');
    expect(entries.map((entry) => entry.title)).toEqual([
      'Spec',
      'Review',
      'Plan',
    ]);
    expect(texts(entries[2]?.expanded)).toEqual(['plan old']);
  });

  it('shows no document without the documents field', () => {
    const doc = document({}, [
      comment({ id: 's', type: 'spec', created: TIED, body: 'spec' }),
    ]);
    expect(zone(doc, 'Documents')).toEqual([]);
  });

  it('truncates every text body to an extract with a more row', () => {
    const body = [
      '## Context',
      '',
      'one',
      'two',
      'three',
      'four',
      'five',
      'six',
    ].join('\n');
    const doc = document(
      { description: { value: body } },
      [
        comment({ id: 'a', type: 'acceptance', created: TIED, body }),
        comment({ id: 'p', type: 'plan', created: TIED, body }),
        comment({ id: 'q', type: 'qualification', created: TIED, body }),
      ],
      docs('a', 'p'),
    );
    const entries = model(doc).entries.filter(
      (entry) => entry.key !== 'section:Runs',
    );
    expect(entries.map((entry) => entry.key)).toEqual([
      'section:Description',
      'section:Acceptance criteria',
      'document:acceptance',
      'document:plan',
    ]);
    for (const entry of entries) {
      expect(texts(entry.expanded), entry.key).toContain('six');
      expect(texts(entry.collapsed), entry.key).toEqual([
        'one',
        'two',
        'three',
        'four',
        'five',
      ]);
      // Heading, blank and `six` stay hidden: three more lines.
      expect(entry.more, entry.key).toBe('… +3 more lines');
      expect(entry.expandable, entry.key).toBe(true);
    }
  });

  it('gives a body that fits its extract no more row and nothing to expand', () => {
    const [entry] = zone(document(), 'Description');
    expect(texts(entry?.collapsed)).toEqual(['Short description body.']);
    expect(entry?.more).toBeUndefined();
    expect(entry?.expandable).toBe(false);
  });

  it('names an empty description', () => {
    const doc = document({ description: { value: '  \n' } });
    expect(texts(zone(doc, 'Description')[0]?.expanded)).toEqual([
      'No description.',
    ]);
  });

  it('summarizes the runs and lists the trail once expanded', () => {
    const run = (
      id: string,
      state: string,
      started: string,
    ): JsonApiResource => ({
      id,
      type: 'bb_run--ticket',
      attributes: {
        state,
        state_at_start: 'working',
        agent: 'claude',
        started_at: started,
      },
      relationships: { ticket_id: { data: { id: 'ticket-1' } } },
    });
    const doc = document({}, [
      run('r1', 'done', '2026-07-18T19:00:00Z'),
      run('r2', 'running', '2026-07-18T20:00:00Z'),
    ]);
    const [entry] = zone(doc, 'Runs');
    expect(texts(entry?.collapsed)).toEqual([
      '2 runs · newest running (working), 3m ago',
    ]);
    expect(entry?.expanded.length).toBe(4);
  });

  it('says so when the ticket has no runs, with nothing to expand', () => {
    const [entry] = zone(document(), 'Runs');
    expect(entry?.expandable).toBe(false);
    expect(texts(entry?.collapsed)).toEqual(['No runs for this ticket.']);
  });
});

describe('the Documents zone follows the web document tabs', () => {
  it('carries author and relative age as metadata', () => {
    const created = '2026-07-18T20:00:00Z';
    const doc = document(
      {},
      [
        comment({
          id: 's',
          type: 'spec',
          author: 'feat/a_b_c',
          created,
          body: 'x',
        }),
      ],
      docs('s'),
    );
    expect(zone(doc, 'Documents')[0]?.metadata).toBe(
      `feat/a_b_c · ${relativeCreated(created, NOW)}`,
    );
  });
});

describe('the sidebar follows the web inspector', () => {
  it('holds Reviews, Properties, Code, then the TUI-only Status', () => {
    expect(model(document()).sidebar.groups.map((item) => item.title)).toEqual([
      'Reviews',
      'Properties',
      'Code',
      'Status',
    ]);
  });

  // BAKERS-527 — the ticket links leave the header: a Links group below
  // Properties, one line per link by its title, Code then Context.
  it('puts the links in a Links group below Properties, one line each', () => {
    const doc = document({
      origin: 'https://acme.slack.com/archives/C1/p1',
      links: [
        { title: 'MR', uri: 'https://github.com/o/r/pull/1' },
        { title: 'B1', uri: 'https://github.com/o/r/tree/a' },
        { title: 'B2', uri: 'https://github.com/o/r/tree/b' },
        { title: 'B3', uri: 'https://github.com/o/r/tree/c' },
        { title: 'B4', uri: 'https://github.com/o/r/tree/d' },
        { title: 'Spec', uri: 'https://example.com/spec' },
        { title: 'Report', uri: 'https://x.test/playwright-report/i.html' },
      ],
    });
    expect(model(doc).sidebar.groups.map((item) => item.title)).toEqual([
      'Reviews',
      'Properties',
      'Links',
      'Code',
      'Status',
    ]);
    expect(
      group(doc, 'Links').map((item) => [item.key, item.value, item.href]),
    ).toEqual([
      ['Code', 'MR', 'https://github.com/o/r/pull/1'],
      ['', 'B1', 'https://github.com/o/r/tree/a'],
      ['', 'B2', 'https://github.com/o/r/tree/b'],
      ['', 'B3', 'https://github.com/o/r/tree/c'],
      ['', 'B4', 'https://github.com/o/r/tree/d'],
      ['Context', 'Spec', 'https://example.com/spec'],
      ['', 'Origin', 'https://acme.slack.com/archives/C1/p1'],
    ]);
  });

  it('lists the properties in the web property form order', () => {
    expect(group(document(), 'Properties').map((item) => item.key)).toEqual([
      'assignee',
      'reviewers',
      'runner',
      'priority',
      'estimate',
      'labels',
      'recipe',
      'type',
      'parent',
      'blocked by',
      'origin',
    ]);
  });

  it('resolves assignee and runner names and writes empty values as none', () => {
    const items = group(document({ priority: 1 }), 'Properties');
    expect(value(items, 'assignee')).toBe('Pat');
    expect(value(items, 'runner')).toBe('runner-1');
    expect(value(items, 'priority')).toBe('high');
    expect(value(items, 'reviewers')).toBe('none');
    expect(value(items, 'estimate')).toBe('none');
    expect(value(items, 'labels')).toBe('none');
    expect(value(items, 'parent')).toBe('none');
    expect(value(items, 'origin')).toBe('none');
  });

  it('links parent, blockers and an http origin', () => {
    const doc = document(
      { origin: 'https://github.test/o/r/issues/1' },
      [
        {
          id: 'p',
          type: 'bb_ticket--bb_ticket',
          attributes: { identifier: 'BB-1', title: 'Parent' },
        },
      ],
      {
        parent_id: { data: { id: 'p' } },
        blocked_by: { data: [{ id: 'p' }] },
      },
    );
    const items = group(doc, 'Properties');
    expect(items.find((item) => item.key === 'parent')).toEqual({
      key: 'parent',
      value: 'BB-1 · Parent',
      ticketId: 'p',
    });
    expect(items.find((item) => item.key === 'blocked by')?.ticketId).toBe('p');
    expect(items.find((item) => item.key === 'origin')?.href).toBe(
      'https://github.test/o/r/issues/1',
    );
  });

  it('shows branch, base branch and environments under Code', () => {
    expect(group(document(), 'Code')).toEqual([
      { key: 'branch', value: 'feat/a_b_c' },
      { key: 'base', value: 'develop' },
      { key: 'environments', value: 'none' },
    ]);
  });

  it('puts the page-header facts under Status, frozen and stall included', () => {
    const items = group(
      document({ frozen: true, stall_reason: 'no conductor', created: TIED }),
      'Status',
    );
    expect(value(items, 'closed')).toBe('no');
    expect(value(items, 'frozen')).toBe('yes');
    expect(value(items, 'stall')).toBe('no runner');
    expect(value(items, 'created at')).toBe(TIED);
    expect(value(items, 'created by')).toBe('unknown');
  });

  it('names when a failing ticket is tried again under Status', () => {
    const items = group(
      document({ stall_reason: 'failing', retry_at: TIED }),
      'Status',
    );
    expect(value(items, 'stall')).toBe('failing');
    expect(value(items, 'retry at')).toBe(TIED);
  });

  it('names no retry time when the ticket stalls for another reason', () => {
    const items = group(
      document({ stall_reason: 'frozen', retry_at: TIED }),
      'Status',
    );
    expect(value(items, 'stall')).toBe('frozen');
    expect(value(items, 'retry at')).toBeUndefined();
  });

  it('lists submitted reviews and the assignee pending ones under Reviews', () => {
    const doc = document(
      { url: 'https://bakers.example.test/bakers/ticket/bb-1' },
      [
        comment({
          id: 'c',
          type: 'review',
          author: 'Ada',
          created: TIED,
          body: 'Looks good.',
        }),
        {
          id: 'rev-1',
          type: 'bb_comment--review',
          attributes: {
            author_name: 'Ada',
            review_state: 'submitted',
            body: { value: 'pending body' },
            created: TIED,
          },
        },
      ],
      {
        pending_reviews: {
          data: [{ type: 'bb_comment--review', id: 'rev-1' }],
        },
      },
    );
    const items = group(doc, 'Reviews');
    expect(items[0]?.value).toBe('Looks good.');
    expect(items.some((item) => item.key === 'pending')).toBe(true);
    expect(items.map((item) => item.value).join('\n')).toContain(
      'https://bakers.example.test/bakers/ticket/bb-1',
    );
  });

  it('says none when there is no review', () => {
    expect(group(document(), 'Reviews')).toEqual([
      { key: 'reviews', value: 'none' },
    ]);
  });
});

describe('ticket content identity', () => {
  const at = (type: string) =>
    comment({ id: type, type, created: TIED, body: type });

  it('keeps the selected and expanded keys across an insertion', () => {
    const after = model(
      document(
        {},
        [at('summary'), at('plan'), at('test')],
        docs('summary', 'plan', 'test'),
      ),
    );
    expect(resolveSelectedKey(after.selectableKeys, 'document:plan')).toBe(
      'document:plan',
    );
    expect([
      ...retainExpandedKeys(after.selectableKeys, new Set(['document:plan'])),
    ]).toEqual(['document:plan']);
  });

  it('drops removed keys and selects the first remaining key', () => {
    const after = model(
      document({}, [at('summary'), at('test')], docs('summary', 'test')),
    );
    expect(resolveSelectedKey(after.selectableKeys, 'document:plan')).toBe(
      'section:Description',
    );
    expect([
      ...retainExpandedKeys(
        after.selectableKeys,
        new Set(['document:plan', 'document:test']),
      ),
    ]).toEqual(['document:test']);
  });

  it('encodes row ids injectively under a ticket-content prefix', () => {
    const keys = [
      'section:Description',
      'document:spec',
      'comment:id',
      'comment:id-x',
      DETAILS_KEY,
    ];
    const ids = keys.map(ticketContentRowId);
    expect(new Set(ids).size).toBe(keys.length);
    for (const id of ids) expect(id.startsWith('ticket-content-')).toBe(true);
  });
});

describe('the Sub-tickets zone follows the web child row', () => {
  const child = (
    id: string,
    identifier: string,
    state: string,
    assignee?: string,
  ): JsonApiResource => ({
    id,
    type: 'bb_ticket--bb_ticket',
    attributes: {
      identifier,
      title: `Child ${identifier}`,
      state,
      ...(assignee === undefined ? {} : { assignee_name: assignee }),
    },
  });
  const shipType: JsonApiResource = {
    id: 'type-ship',
    type: 'bb_term--type',
    attributes: { name: 'ship' },
  };

  it('lists the readable sub-tickets, one selectable entry each, under N of M done', () => {
    const doc = document(
      {},
      [child('a', 'BB-2', 'done', 'cw'), child('b', 'BB-3', 'coding')],
      { sub_tickets: { data: [{ id: 'a' }, { id: 'hidden' }, { id: 'b' }] } },
    );
    const subTickets = model(doc).zones.find(
      (item) => item.title === 'Sub-tickets',
    );
    expect(subTickets?.heading).toBe('Sub-tickets · 1 of 2 done');
    expect(
      subTickets?.entries.map((entry) => [entry.title, entry.ticketId]),
    ).toEqual([
      ['BB-2 · Child BB-2 · done · cw', 'a'],
      ['BB-3 · Child BB-3 · coding · —', 'b'],
    ]);
    expect(model(doc).selectableKeys.slice(0, 3)).toEqual([
      'section:Description',
      'ticket:a',
      'ticket:b',
    ]);
  });

  it('lists the referenced tickets of a ship ticket, without a done count', () => {
    const doc = document({}, [shipType, child('a', 'BB-2', 'done')], {
      ticket_type: { data: { id: 'type-ship' } },
      sub_tickets: { data: [] },
      referenced_tickets: { data: [{ id: 'a' }] },
    });
    const subTickets = model(doc).zones.find(
      (item) => item.title === 'Sub-tickets',
    );
    expect(subTickets?.heading).toBe('Tickets in this shipment');
    expect(subTickets?.entries.map((entry) => entry.ticketId)).toEqual(['a']);
  });

  it('holds nothing without readable children', () => {
    expect(
      zone(
        document({}, [], { sub_tickets: { data: [{ id: 'x' }] } }),
        'Sub-tickets',
      ),
    ).toEqual([]);
  });
});
