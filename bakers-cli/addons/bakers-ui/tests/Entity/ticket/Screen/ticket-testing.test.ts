import { describe, expect, it, vi } from 'vitest';
import type { TicketAddon } from '../../../../src/Entity/ticket/Data/addons.js';
import { ticketDetailInputContext } from '../../../../src/Entity/ticket/Screen/ticket-detail.js';
import { TicketTestingScreen } from '../../../../src/Entity/ticket/Screen/ticket-testing.js';
import { ContextBag } from '../../../../src/Routing/context.js';
import { buildRoutes } from '../../../../src/Routing/routes.js';
import type { ScreenContext } from '../../../../src/Screen/screen.js';
import type { TicketDetailDocument } from '../../../../src/types.js';
import { renderTree } from '../../../render-tree.js';

const comment = (
  id: string,
  type: string,
  created: string,
  body: string,
  internal = 1,
) => ({
  type: 'bb_comment--bb_comment',
  id,
  attributes: {
    bb_comment_type: type,
    created,
    body: { value: body },
    drupal_internal__id: internal,
  },
});

const documentOf = (
  comments: ReturnType<typeof comment>[],
): TicketDetailDocument => ({
  data: {
    type: 'bb_ticket--bb_ticket',
    id: 'ticket-1',
    attributes: { identifier: 'BB-1', title: 'T', state: 'coding' },
    relationships: { comments: { data: comments.map(({ id }) => ({ id })) } },
  },
  included: comments,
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

const bodyOf = async (
  comments: ReturnType<typeof comment>[],
  addons: TicketAddon[] = [],
): Promise<string> => {
  const context: ScreenContext = {
    sessionGeneration: 1,
    requestDraw: vi.fn(),
    isActive: () => true,
    params: { ticketId: 'ticket-1' },
    contexts: ContextBag.empty().set(ticketDetailInputContext, {
      document: documentOf(comments),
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
    ]);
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
});
