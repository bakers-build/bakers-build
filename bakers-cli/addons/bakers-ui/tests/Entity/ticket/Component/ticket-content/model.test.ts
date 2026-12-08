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
  it('places Description, Acceptance criteria, Runs, Documents in that order, with no Comments zone', () => {
    expect(model(document()).zones.map((item) => item.title)).toEqual([
      'Description',
      'Acceptance criteria',
      'Runs',
      'Documents',
    ]);
  });

  it('flattens the zones into selectable entries, then the Details card', () => {
    const doc = document({}, [
      comment({ id: 's', type: 'spec', created: TIED, body: 'spec' }),
      comment({ id: 'n', type: 'note', created: TIED, body: 'note' }),
    ]);
    expect(model(doc).selectableKeys).toEqual([
      'section:Description',
      'section:Acceptance criteria',
      'section:Runs',
      'document:spec',
      'document:note',
      DETAILS_KEY,
    ]);
  });

  it('renders each comment type exactly once, as its newest comment, except acceptance: zone and tab', () => {
    const doc = document({}, [
      comment({
        id: 'a1',
        type: 'acceptance',
        created: '2026-07-01T00:00:00Z',
        body: 'acc old',
      }),
      comment({
        id: 'a2',
        type: 'acceptance',
        created: '2026-07-02T00:00:00Z',
        body: 'acc new',
      }),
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
      comment({
        id: 'c1',
        type: 'coding',
        created: '2026-07-01T00:00:00Z',
        body: 'coding old',
      }),
      comment({
        id: 'c2',
        type: 'coding',
        created: '2026-07-03T00:00:00Z',
        body: 'coding new',
      }),
      comment({ id: 'q', type: 'qualification', created: TIED, body: 'ACs' }),
      comment({ id: 'n', type: 'note', created: TIED, body: 'a note' }),
    ]);
    const bodies = model(doc).entries.flatMap((entry) => texts(entry.expanded));
    expect(bodies.filter((line) => line === 'acc new')).toHaveLength(2);
    for (const body of ['plan new', 'coding new', 'ACs', 'a note'])
      expect(
        bodies.filter((line) => line === body),
        body,
      ).toHaveLength(1);
    for (const body of ['acc old', 'plan old', 'coding old'])
      expect(bodies).not.toContain(body);
  });

  it('appends the types without a web document tab after the web tabs, newest first', () => {
    const doc = document({}, [
      comment({
        id: 'q',
        type: 'qualification',
        created: '2026-07-01T00:00:00Z',
        body: 'the ACs',
      }),
      comment({
        id: 'c',
        type: 'coding',
        created: '2026-07-03T00:00:00Z',
        body: 'the handoff',
      }),
      comment({
        id: 'd',
        type: 'debug_diagnose',
        created: '2026-07-02T00:00:00Z',
        body: 'a diagnosis',
      }),
      comment({ id: 's', type: 'spec', created: TIED, body: 'spec' }),
    ]);
    expect(zone(doc, 'Documents').map((entry) => entry.title)).toEqual([
      'Spec',
      'Coding',
      'Debug diagnose',
      'Qualification',
    ]);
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
    const doc = document({ description: { value: body } }, [
      comment({ id: 'a', type: 'acceptance', created: TIED, body }),
      comment({ id: 'p', type: 'plan', created: TIED, body }),
      comment({ id: 'q', type: 'qualification', created: TIED, body }),
    ]);
    const entries = model(doc).entries.filter(
      (entry) => entry.key !== 'section:Runs',
    );
    expect(entries.map((entry) => entry.key)).toEqual([
      'section:Description',
      'section:Acceptance criteria',
      'document:plan',
      'document:acceptance',
      'document:qualification',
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

  it('names an empty description and empty acceptance criteria', () => {
    const doc = document({ description: { value: '  \n' } });
    expect(texts(zone(doc, 'Description')[0]?.expanded)).toEqual([
      'No description.',
    ]);
    expect(texts(zone(doc, 'Acceptance criteria')[0]?.expanded)).toEqual([
      'No acceptance criteria.',
    ]);
  });

  it('shows the newest acceptance comment as the acceptance criteria', () => {
    const doc = document({}, [
      comment({
        id: 'a1',
        type: 'acceptance',
        created: '2026-07-01T00:00:00Z',
        body: 'old',
      }),
      comment({
        id: 'a2',
        type: 'acceptance',
        created: '2026-07-02T00:00:00Z',
        body: 'AC-1 new',
      }),
    ]);
    expect(texts(zone(doc, 'Acceptance criteria')[0]?.expanded)).toEqual([
      'AC-1 new',
    ]);
  });

  it('summarizes the runs and lists the trail once expanded', () => {
    const run = (
      id: string,
      state: string,
      started: string,
    ): JsonApiResource => ({
      id,
      type: 'bb_run--bb_run',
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
  it('lists the kinds present in web order, each the newest of its kind', () => {
    const doc = document({}, [
      comment({ id: 'r', type: 'review', created: TIED, body: 'review' }),
      comment({ id: 'p', type: 'plan', created: TIED, body: 'plan' }),
      comment({
        id: 's1',
        type: 'summary',
        created: '2026-07-01T00:00:00Z',
        body: 'old',
      }),
      comment({
        id: 's2',
        type: 'summary',
        created: '2026-07-02T00:00:00Z',
        body: 'new',
      }),
      comment({ id: 't', type: 'test', created: TIED, body: 'test' }),
      comment({ id: 'x', type: 'summarys', created: TIED, body: 'typo' }),
    ]);
    const entries = zone(doc, 'Documents');
    expect(entries.map((entry) => entry.title)).toEqual([
      'Summary',
      'Plan',
      'Test plan',
      'Review',
      // A type without a web tab follows them, a typo included.
      'Summarys',
    ]);
    expect(texts(entries[0]?.expanded)).toEqual(['new']);
  });

  it('carries author and relative age as metadata', () => {
    const created = '2026-07-18T20:00:00Z';
    const doc = document({}, [
      comment({
        id: 's',
        type: 'spec',
        author: 'feat/a_b_c',
        created,
        body: 'x',
      }),
    ]);
    expect(zone(doc, 'Documents')[0]?.metadata).toBe(
      `feat/a_b_c · ${relativeCreated(created, NOW)}`,
    );
  });

  it('shows acceptance as a tab between Test plan and Review, and keeps its zone', () => {
    const doc = document({}, [
      comment({ id: 'a', type: 'acceptance', created: TIED, body: 'AC-1' }),
      comment({ id: 't', type: 'test', created: TIED, body: 'test' }),
      comment({ id: 'r', type: 'review', created: TIED, body: 'OK' }),
    ]);
    expect(zone(doc, 'Documents').map((entry) => entry.title)).toEqual([
      'Test plan',
      'Acceptance',
      'Review',
    ]);
    expect(texts(zone(doc, 'Acceptance criteria')[0]?.expanded)).toEqual([
      'AC-1',
    ]);
  });
});

describe('the sidebar follows the web inspector', () => {
  it('holds Reviews, Properties, Code, then the TUI-only Relations and Status', () => {
    expect(model(document()).sidebar.groups.map((item) => item.title)).toEqual([
      'Reviews',
      'Properties',
      'Code',
      'Relations',
      'Status',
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

  it('lists the ticket URL, then pull requests, then other links, then related tickets under Relations', () => {
    const doc = document({
      url: 'https://bakers.test/ticket/bb-1',
      links: [
        { title: 'docs', uri: 'https://docs.test' },
        { title: 'PR', uri: 'https://github.test/o/r/pull/7' },
      ],
    });
    expect(
      group(doc, 'Relations').map((item) => item.href ?? item.key),
    ).toEqual([
      'https://bakers.test/ticket/bb-1',
      'https://github.test/o/r/pull/7',
      'https://docs.test',
      'sub-ticket',
      'referenced',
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
    const after = model(document({}, [at('summary'), at('plan'), at('test')]));
    expect(resolveSelectedKey(after.selectableKeys, 'document:plan')).toBe(
      'document:plan',
    );
    expect([
      ...retainExpandedKeys(after.selectableKeys, new Set(['document:plan'])),
    ]).toEqual(['document:plan']);
  });

  it('drops removed keys and selects the first remaining key', () => {
    const after = model(document({}, [at('summary'), at('test')]));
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
