import { describe, expect, it } from 'bun:test';
import type {
  Collection,
  DropshClient,
  RendererServices,
} from '../../src/types.js';
import { type BootedTui, bootTui, settle } from '../tui-harness.js';

// BAKERS-547 — OpenTUI delivers a bracketed paste as ONE `paste` event, never
// as keypresses. The kernel hands it to the open `/` search as text, so it
// fills the query like typing and a pasted letter can never act as a key.

function countingServices(counter: { ticketReads: number }): RendererServices {
  const collection = (): Collection => {
    const c: Collection = {
      where: () => c,
      sort: () => c,
      page: () => c,
      first: async () => null,
      list: async () => [],
    };
    return c;
  };
  const client: DropshClient = {
    collection,
    get: async (path: string) => {
      if (path === 'user/user') return { data: [{ id: 'u-cw' }] };
      if (path === 'bb_ticket/bb_ticket') counter.ticketReads++;
      return { data: [] };
    },
    update: async () => ({}),
  };
  return { client, baseUrl: 'https://bakers.example', currentUser: 'cw' };
}

async function bootMyWork() {
  const counter = { ticketReads: 0 };
  const tui = await bootTui({
    services: countingServices(counter),
    tui: {
      debounce: (fn: () => void) => {
        fn();
        return () => {};
      },
    },
  });
  let quit = false;
  void tui.running.then(() => {
    quit = true;
  });
  return { tui, counter, quit: () => quit };
}

async function paste(tui: BootedTui, text: string): Promise<void> {
  await tui.mockInput.pasteBracketedText(text);
  await settle();
  await tui.renderOnce();
}

describe('BAKERS-547 — a paste into the `/` search', () => {
  it('fills the open field and reloads the list', async () => {
    const { tui, counter } = await bootMyWork();
    await tui.press('/');
    const before = counter.ticketReads;
    await paste(tui, 'BAKERS-523');
    expect(tui.frame()).toContain('search: BAKERS-523');
    expect(counter.ticketReads).toBeGreaterThan(before);
    await tui.stop();
  });

  it('inserts a pasted `q` instead of quitting', async () => {
    const { tui, quit } = await bootMyWork();
    await tui.press('/');
    await paste(tui, 'q');
    expect(tui.frame()).toContain('search: q');
    expect(quit()).toBe(false);
    await tui.stop();
  });

  it('changes nothing while no field is open', async () => {
    const { tui, counter, quit } = await bootMyWork();
    await tui.renderOnce();
    const frame = tui.frame();
    const reads = counter.ticketReads;
    await paste(tui, 'qRW');
    expect(tui.frame()).toBe(frame);
    expect(counter.ticketReads).toBe(reads);
    expect(quit()).toBe(false);
    await tui.stop();
  });
});
