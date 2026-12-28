import type { VNode } from '@opentui/core';
import { describe, expect, it, vi } from 'vitest';
import type { TicketAddon } from '../../../../src/Entity/ticket/Data/addons.js';
import { ticketDetailInputContext } from '../../../../src/Entity/ticket/Screen/ticket-detail.js';
import { TicketTestingScreen } from '../../../../src/Entity/ticket/Screen/ticket-testing.js';
import { ContextBag } from '../../../../src/Routing/context.js';
import { buildRoutes } from '../../../../src/Routing/routes.js';
import type { ScreenContext } from '../../../../src/Screen/screen.js';
import type { TicketDetailDocument } from '../../../../src/types.js';
import { childrenOf, renderTree } from '../../../render-tree.js';

const comment = (
  id: string,
  type: string,
  created: string,
  body: string,
  internal = 1,
  status?: boolean,
) => ({
  type: 'bb_comment--bb_comment',
  id,
  attributes: {
    bb_comment_type: type,
    created,
    body: { value: body },
    drupal_internal__id: internal,
    ...(status === undefined ? {} : { status }),
  },
});

const READY = {
  type: 'bb_term--label',
  id: 'label-ready',
  attributes: { name: 'ready-to-test' },
};

const documentOf = (
  comments: ReturnType<typeof comment>[],
  links: unknown[] = [],
  ready = true,
): TicketDetailDocument => ({
  data: {
    type: 'bb_ticket--bb_ticket',
    id: 'ticket-1',
    attributes: { identifier: 'BB-1', title: 'T', state: 'coding', links },
    relationships: {
      comments: { data: comments.map(({ id }) => ({ id })) },
      labels: { data: ready ? [{ id: READY.id }] : [] },
    },
  },
  included: [...comments, ...(ready ? [READY] : [])],
});

const addon = (name: string, slot: string): TicketAddon => ({
  id: name,
  name,
  version: '1',
  contract: 2,
  label: name,
  messages: [
    {
      key: 'go',
      label: `Send ${name}`,
      input: null,
      access: 'view',
      access_ok: true,
    },
  ],
  latest: null,
  slots: [{ slot, weight: 0 }],
});

const open = async (
  comments: ReturnType<typeof comment>[],
  addons: TicketAddon[] = [],
  links: unknown[] = [],
  ready = true,
) => {
  const context: ScreenContext = {
    sessionGeneration: 1,
    requestDraw: vi.fn(),
    isActive: () => true,
    params: { ticketId: 'ticket-1' },
    contexts: ContextBag.empty().set(ticketDetailInputContext, {
      document: documentOf(comments, links, ready),
    }),
    nowSeconds: () => 0,
    services: {
      client: {
        get: vi.fn(async () => ({
          data: { attributes: { conductor: null, addons } },
        })),
        collection: vi.fn(),
      },
    },
  } as unknown as ScreenContext;
  const screen = new TicketTestingScreen();
  screen.enter(context);
  await new Promise((resolve) => setTimeout(resolve, 0));
  return { screen, context };
};

const bodyOf = async (
  comments: ReturnType<typeof comment>[],
  addons: TicketAddon[] = [],
): Promise<string> => {
  const { screen, context } = await open(comments, addons);
  return renderTree(screen.present(context).body).join('\n');
};

describe('TicketTestingScreen', () => {
  it('testing tab sits between overview and runs', () => {
    expect(
      buildRoutes()
        .tabs('ticket')
        .map((tab) => [tab.id, tab.weight]),
    ).toEqual([
      ['overview', 10],
      ['testing', 20],
      ['runs', 40],
      ['threads', 45],
    ]);
  });

  it('without ready-to-test: no Testing tab, no instruction, no test links', async () => {
    const steps = comment(
      'a',
      'testing_instruction',
      '2026-01-01T00:00:00+00:00',
      'the steps',
    );
    const report = {
      title: 'Report',
      uri: 'https://x.test/playwright-report/index.html',
    };
    const { screen, context } = await open([steps], [], [report], false);
    const text = renderTree(screen.present(context).body).join('\n');
    expect(text).toContain('Not ready to test.');
    expect(text).not.toContain('the steps');
    expect(text).not.toContain('Test links');
    const tabs = (ctx: ScreenContext) =>
      buildRoutes()
        .tabLocation('ticket.detail', { ticketId: 'ticket-1' }, ctx)
        ?.tabs.map((tab) => tab.id);
    expect(tabs(context)).not.toContain('testing');

    const ready = await open([steps], [], [report]);
    expect(tabs(ready.context)).toContain('testing');
    const shown = renderTree(ready.screen.present(ready.context).body);
    expect(shown).toContain('the steps');
    expect(shown).toContain('Test links');
  });

  it('keeps the Testing tab in the bar while it is the open tab', async () => {
    const { context } = await open([], [], [], false);
    expect(
      buildRoutes()
        .tabLocation('ticket.testing', { ticketId: 'ticket-1' }, context)
        ?.tabs.map((tab) => tab.id),
    ).toContain('testing');
  });

  it('shows the newest testing_instruction', async () => {
    const text = await bodyOf([
      comment(
        'a',
        'testing_instruction',
        '2026-01-01T00:00:00+00:00',
        'old steps',
        1,
      ),
      comment(
        'b',
        'testing_instruction',
        '2026-02-01T00:00:00+00:00',
        'new steps',
        2,
      ),
    ]);
    expect(text).toContain('new steps');
    expect(text).not.toContain('old steps');
  });

  it('ignores other comment types', async () => {
    const text = await bodyOf([
      comment(
        'a',
        'testing_instruction',
        '2026-01-01T00:00:00+00:00',
        'the steps',
      ),
      comment('b', 'comment', '2026-02-01T00:00:00+00:00', 'chatter', 2),
    ]);
    expect(text).toContain('the steps');
    expect(text).not.toContain('chatter');
  });

  it('lists the report, ddev and entry links under Test links, beside the instruction', async () => {
    const { screen, context } = await open(
      [
        comment(
          'a',
          'testing_instruction',
          '2026-01-01T00:00:00+00:00',
          'the steps',
        ),
      ],
      [],
      [
        { title: 'MR', uri: 'https://github.com/o/r/pull/1' },
        { title: 'Report', uri: 'https://x.test/playwright-report/index.html' },
        { title: '', uri: 'https://bb-1.ddev.site/board' },
        {
          title: 'Log in as Northside lead',
          uri: 'https://app.example.com/bakers/ticket/bb-1/link/login?user=north-lead',
        },
      ],
    );
    const byId = (node: VNode, id: string): VNode | undefined =>
      node.props?.id === id
        ? node
        : childrenOf(node)
            .map((child) => byId(child, id))
            .find(Boolean);
    const body = screen.present(context).body;
    expect(renderTree(byId(body, 'ticket-testing-main')!)).toEqual([
      'the steps',
    ]);
    const rows = renderTree(byId(body, 'ticket-testing-aside')!);
    const at = rows.indexOf('Test links');
    expect(at).toBe(0);
    expect(rows.slice(at, at + 4)).toEqual([
      'Test links',
      '* Report',
      '* bb-1.ddev.site',
      '* Log in as Northside lead',
    ]);
    expect(rows.join('\n')).not.toContain('* MR');
  });

  it('shows no Test links heading without such links', async () => {
    expect(await bodyOf([])).not.toContain('Test links');
  });

  it('says Nothing to test yet. without one', async () => {
    const text = await bodyOf([
      comment('b', 'comment', '2026-02-01T00:00:00+00:00', 'chatter'),
    ]);
    expect(text).toContain('Nothing to test yet.');
  });

  it('shows the testing sidebar card', async () => {
    const text = await bodyOf(
      [],
      [
        addon('tester', 'TICKET_TESTING_SIDEBAR'),
        addon('ports', 'TICKET_OVERVIEW_SIDEBAR'),
      ],
    );
    expect(text).toContain('Send tester');
    expect(text).not.toContain('Send ports');
  });

  it('skips an unpublished instruction', async () => {
    const text = await bodyOf([
      comment(
        'a',
        'testing_instruction',
        '2026-01-01T00:00:00+00:00',
        'published steps',
        1,
        true,
      ),
      comment(
        'b',
        'testing_instruction',
        '2026-02-01T00:00:00+00:00',
        'draft steps',
        2,
        false,
      ),
    ]);
    expect(text).toContain('published steps');
    expect(text).not.toContain('draft steps');
  });

  it('the higher drupal_internal__id wins a created tie', async () => {
    const at = '2026-01-01T00:00:00+00:00';
    const text = await bodyOf([
      comment('a', 'testing_instruction', at, 'lower id', 1),
      comment('b', 'testing_instruction', at, 'higher id', 2),
    ]);
    expect(text).toContain('higher id');
    expect(text).not.toContain('lower id');
  });

  it('a opens the add-ons, and the footer says so, only with card content', async () => {
    const withCard = await open(
      [],
      [addon('tester', 'TICKET_TESTING_SIDEBAR')],
    );
    expect(withCard.screen.commandForInput('a')).toBe('open-addons');
    expect(withCard.screen.actionForInput('a', withCard.context)).toEqual({
      type: 'navigate',
      routeId: 'ticket.addons',
      params: { ticketId: 'ticket-1' },
    });
    expect(
      JSON.stringify(withCard.screen.present(withCard.context).actions),
    ).toContain('detail-addons');
    const without = await open([], [addon('ports', 'TICKET_OVERVIEW_SIDEBAR')]);
    expect(without.screen.commandForInput('a')).toBeUndefined();
    expect(
      JSON.stringify(without.screen.present(without.context).actions),
    ).not.toContain('detail-addons');
  });
});
