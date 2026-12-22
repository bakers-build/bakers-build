import { describe, expect, it, vi } from 'vitest';
import { EditAssignmentFormScreen } from '../../src/Entity/ticket/Screen/edit-assignment-form.js';
import type { ScreenContext } from '../../src/Screen/screen.js';
import { renderTree } from '../render-tree.js';
import { fakeClient, toResource } from '../test-support.js';

const tick = () => new Promise((resolve) => setTimeout(resolve, 0));

function context(overrides: Partial<ScreenContext> = {}): ScreenContext {
  const value: ScreenContext = {
    sessionGeneration: 1,
    requestDraw: vi.fn(),
    isActive: () => true,
    ...overrides,
  };
  return value;
}

describe('form screens own their complete interaction', () => {
  it('loads current assignment, owns write errors, and retries submission', async () => {
    const read = fakeClient({
      rows: {
        'user--user': [
          toResource({
            id: 'u1',
            type: 'user--user',
            attributes: { name: 'Ada', drupal_internal__uid: 1 },
          }),
        ],
        bb_conductor: [],
      },
    });
    vi.spyOn(read, 'get').mockResolvedValue({
      data: {
        id: 't1',
        relationships: {
          assignee_user_id: { data: { id: 'u1' } },
          project_id: { data: { id: 'p1' } },
        },
      },
    });
    const write = {
      ...read,
      update: vi
        .fn()
        .mockRejectedValueOnce(new Error('forbidden'))
        .mockResolvedValueOnce({}),
    };
    const screen = new EditAssignmentFormScreen();
    const ctx = context({
      params: { ticketId: 't1' },
      services: { client: read, writeClient: write },
    });

    screen.enter(ctx);
    await tick();
    expect(screen.options?.users[0]?.id).toBe('u1');
    expect(screen.handleInput('ctrl+s', ctx)).toBe(true);
    await tick();
    // BB-340 Task 9 — the popup hands over a TREE, so the server's own
    // refusal is read back off the nodes it is drawn as rather than off an
    // array of rows. The claim is unchanged: what the write was refused with
    // reaches the screen the writer is looking at.
    expect(renderTree(screen.present(ctx).body)).toContain('forbidden');
    expect(screen.handleInput('ctrl+s', ctx)).toBe(true);
    await tick();
    expect(write.update).toHaveBeenCalledTimes(2);
    expect(screen.takeAction()).toEqual({
      type: 'back',
      result: {
        type: 'ticket-assignment-updated',
        ticketId: 't1',
        assigneeId: 'u1',
      },
    });
  });
});

describe('the Assignee bag is the ticket workspace', () => {
  it('an assignee outside the offered set stays selected and survives a save', async () => {
    const read = fakeClient({ rows: { bb_conductor: [] } });
    vi.spyOn(read, 'get').mockResolvedValue({
      data: {
        id: 't1',
        relationships: {
          assignee_user_id: { data: { id: 'former' } },
          project_id: { data: { id: 'p1' } },
        },
      },
      included: [
        { id: 'former', type: 'user--user', attributes: { name: 'gone' } },
      ],
    });
    const calls: Array<Record<string, unknown>> = [];
    const write = {
      ...read,
      update: vi.fn().mockResolvedValue({}),
      callTool: async (_name: string, args: Record<string, unknown>) => {
        calls.push(args);
        return { options: [{ uuid: 'north', label: 'north-dev' }] };
      },
    };
    const screen = new EditAssignmentFormScreen();
    const ctx = context({
      params: { ticketId: 't1' },
      services: { client: read, writeClient: write },
    });

    screen.enter(ctx);
    await tick();
    expect(calls[0]).toMatchObject({ ticket: 't1', field: 'assignee_user_id' });
    expect(screen.options?.users).toEqual([
      { id: 'north', label: 'north-dev' },
      { id: 'former', label: 'gone' },
    ]);
    expect(screen.handleInput('ctrl+s', ctx)).toBe(true);
    await tick();
    const payload = write.update.mock.calls[0]?.[2] as {
      relationships: { assignee_user_id: { data: { id: string } | null } };
    };
    expect(payload.relationships.assignee_user_id.data?.id).toBe('former');
  });

  it('a refused Assignee load says so in the popup', async () => {
    const read = fakeClient({ rows: { bb_conductor: [] } });
    vi.spyOn(read, 'get').mockResolvedValue({
      data: { id: 't1', relationships: {} },
    });
    const write = {
      ...read,
      callTool: async () => {
        throw new Error('Ticket t1 does not exist or is not readable.');
      },
    };
    const screen = new EditAssignmentFormScreen();
    const ctx = context({
      params: { ticketId: 't1' },
      services: { client: read, writeClient: write },
    });
    screen.enter(ctx);
    await tick();
    expect(screen.options?.users).toEqual([]);
    expect(renderTree(screen.present(ctx).body).join(' ')).toContain(
      'Assignee options could not be loaded: Ticket t1 does not exist or is not readable.',
    );
  });
});

describe("a closed ticket's edit popup", () => {
  it('is read-only: no Save, no value changes, and Ctrl+S writes nothing', async () => {
    const read = fakeClient({
      rows: {
        'user--user': [
          toResource({
            id: 'u1',
            type: 'user--user',
            attributes: { name: 'Ada' },
          }),
        ],
        bb_conductor: [],
      },
    });
    vi.spyOn(read, 'get').mockResolvedValue({
      data: { id: 't1', attributes: { state: 'done', closed: true } },
    });
    const write = { ...read, update: vi.fn().mockResolvedValue({}) };
    const screen = new EditAssignmentFormScreen();
    const ctx = context({
      params: { ticketId: 't1' },
      services: { client: read, writeClient: write },
    });

    screen.enter(ctx);
    await tick();
    const lines = renderTree(screen.present(ctx).body).join('\n');
    expect(screen.handleInput('right', ctx)).toBe(true); // Assignee → Ada
    expect(renderTree(screen.present(ctx).body).join('\n')).toBe(lines);
    expect(lines).not.toContain('←→');
    expect(lines).not.toContain('[ Save ]');
    expect(lines).not.toContain('[ Cancel ticket ]');
    expect(screen.handleInput('ctrl+s', ctx)).toBe(true);
    await tick();
    expect(write.update).not.toHaveBeenCalled();
    expect(renderTree(screen.present(ctx).body).join('\n')).toContain(
      'closed and read-only',
    );
  });
});
