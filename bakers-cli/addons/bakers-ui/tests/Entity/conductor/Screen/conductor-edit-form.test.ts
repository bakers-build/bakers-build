import { describe, expect, it, vi } from 'vitest';
import { createSessionStore } from '../../../../src/Data/session-store.js';
import { readConductorDetail } from '../../../../src/Entity/conductor/Data/detail.js';
import { ConductorEditFormScreen } from '../../../../src/Entity/conductor/Screen/conductor-edit-form.js';
import type { ScreenContext } from '../../../../src/Screen/screen.js';
import type { DropshClient } from '../../../../src/types.js';
import { renderTree } from '../../../render-tree.js';

const tick = () => new Promise((resolve) => setTimeout(resolve, 0));

function harness(
  autostart: boolean,
  callTool = vi.fn().mockResolvedValue({ uuid: 'c-1', autostart: !autostart }),
) {
  const client = {
    get: async () => ({
      data: {
        id: 'c-1',
        type: 'bb_conductor--bb_conductor',
        attributes: { label: 'cw-framework', autostart },
        relationships: { owner_user_id: { data: { id: 'user-cw' } } },
      },
    }),
    callTool,
  } as unknown as DropshClient;
  const back = vi.fn();
  const context: ScreenContext = {
    sessionGeneration: 1,
    params: { conductorId: 'c-1' },
    services: { client },
    requestDraw: () => {},
    isActive: () => true,
    back,
  };
  return { context, callTool, back };
}

const open = async (
  autostart: boolean,
  callTool?: ReturnType<typeof vi.fn>,
) => {
  const h = harness(autostart, callTool);
  const screen = new ConductorEditFormScreen();
  screen.enter(h.context);
  await tick();
  await tick();
  return { ...h, screen };
};

describe('the conductor edit form', () => {
  it('shows the server value, not a cached read, on open', async () => {
    const h = harness(true);
    const store = createSessionStore();
    const context = { ...h.context, store };
    await readConductorDetail(context, 'c-1'); // cached: autostart on
    const screen = new ConductorEditFormScreen();
    screen.enter({ ...context, services: harness(false).context.services });
    await tick();
    await tick();
    const row = renderTree(screen.present(context).body).find((line) =>
      line.includes('Autostart'),
    );
    expect(row).toMatch(/Autostart\W+off\b/);
    screen.leave();
  });

  it('shows the current autostart value', async () => {
    for (const [value, shown] of [
      [true, 'on'],
      [false, 'off'],
    ] as const) {
      const { screen, context } = await open(value);
      const row = renderTree(screen.present(context).body).find((line) =>
        line.includes('Autostart'),
      );
      expect(row).toMatch(new RegExp(`Autostart\\W+${shown}\\b`));
      screen.leave();
    }
  });

  it('saves exactly {conductor, autostart} with the new value, then closes', async () => {
    const { screen, context, callTool, back } = await open(true);
    screen.handleInput('right', context);
    screen.handleInput('ctrl+s', context);
    await tick();
    await tick();
    expect(callTool).toHaveBeenCalledTimes(1);
    expect(callTool).toHaveBeenCalledWith('bakers_conductor_update', {
      conductor: 'c-1',
      autostart: false,
    });
    expect(back).toHaveBeenCalledWith({ type: 'conductor-updated' });
    screen.leave();
  });

  it('cancel sends nothing', async () => {
    const { screen, context, callTool } = await open(true);
    screen.handleInput('right', context);
    screen.handleInput('escape', context);
    expect(screen.takeAction()).toEqual({ type: 'back' });
    expect(callTool).not.toHaveBeenCalled();
    screen.leave();
  });

  it("shows the site's refusal in the form", async () => {
    const callTool = vi
      .fn()
      .mockRejectedValue(
        new Error('Only the conductor owner may change autostart.'),
      );
    const { screen, context, back } = await open(false, callTool);
    screen.handleInput('ctrl+s', context);
    await tick();
    await tick();
    expect(back).not.toHaveBeenCalled();
    expect(renderTree(screen.present(context).body).join(' ')).toContain(
      'Only the conductor owner may change autostart.',
    );
    screen.leave();
  });
});
