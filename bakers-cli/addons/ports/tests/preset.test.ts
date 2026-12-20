import { describe, expect, it, vi } from 'vitest';
import { checkManaged, startManaged } from '../src/managed.js';
import { hooks, inbox, tools } from '../src/preset.js';
import { resolveLink } from '../src/resolve-link.js';

vi.mock('../src/managed.js', () => ({
  startManaged: vi.fn(async () => undefined),
  checkManaged: vi.fn(async () => []),
}));

vi.mock('../src/resolve-link.js', () => ({
  resolveLink: vi.fn(async () => undefined),
}));

describe('ports inbox', () => {
  it('shows on the Testing tab only, titled Test services', () => {
    expect(inbox?.label).toBe('Test services');
    expect(inbox?.slots).toEqual([{ slot: 'TICKET_TESTING_SIDEBAR' }]);
  });

  it('answers Share services through the ports_up tool', () => {
    expect(inbox?.messages.tunnel).toEqual({
      label: 'Share services',
      access: 'view',
    });
    expect(inbox?.bindings).toEqual({
      tunnel: { tool: 'ports_up', args: { access: true } },
    });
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

  it('starts and checks the managed transport with the addon options', async () => {
    const options = { services: [] };
    const [listener] = await (hooks?.([], options) ?? []);
    const ctx = {
      conductorId: 'c1',
      home: '/h',
      logger: { info() {}, warn() {}, error() {} },
    };
    await listener?.runner_started?.(ctx);
    await listener?.runner_check?.(ctx);
    expect(startManaged).toHaveBeenCalledWith(ctx, options);
    expect(checkManaged).toHaveBeenCalledWith(ctx, options);
  });
});
