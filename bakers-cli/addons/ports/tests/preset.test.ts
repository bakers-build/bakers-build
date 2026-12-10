import { describe, expect, it, vi } from 'vitest';
import { hooks, inbox, tools } from '../src/preset.js';
import { resolveLink } from '../src/resolve-link.js';

vi.mock('../src/resolve-link.js', () => ({
  resolveLink: vi.fn(async () => undefined),
}));

describe('ports inbox', () => {
  it('declares the overview and testing sidebars', () => {
    expect(inbox?.slots).toEqual([
      { slot: 'TICKET_OVERVIEW_SIDEBAR' },
      { slot: 'TICKET_TESTING_SIDEBAR' },
    ]);
  });

  it('answers Share tunnels through the ports_up tool', () => {
    expect(inbox?.messages.tunnel).toEqual({
      label: 'Share tunnels',
      access: 'view',
    });
    expect(inbox?.bindings).toEqual({ tunnel: { tool: 'ports_up', args: {} } });
    expect(inbox?.handlers).toBeUndefined();
    expect(tools?.tools).toHaveProperty('ports_up');
  });
});

describe('ports hooks', () => {
  it('contributes a resolve_link listener', async () => {
    const [listener] = await (hooks?.([], {}) ?? []);
    expect(listener?.id).toBe('ports');
    expect(listener?.resolve_link).toBeTypeOf('function');
  });

  it('hands the addon options to resolveLink', async () => {
    const options = { transport: { use: 'frp' } };
    const [listener] = await (hooks?.([], options) ?? []);
    const ctx = {
      url: 'https://site.ddev.site/',
      worktreePath: '/w',
      tunnel: true,
      signal: new AbortController().signal,
    };
    await listener?.resolve_link?.(ctx);
    expect(resolveLink).toHaveBeenCalledWith(ctx, options);
  });
});
