import { describe, expect, it, vi } from 'vitest';
import { exposePortWith, unexposePortWith } from '../../src/plugins/expose.js';

const ctx = {
  worktreePath: '/w',
  key: 'web',
  service: 'https://127.0.0.1:443',
  hostHeader: 'site.ddev.site',
  signal: new AbortController().signal,
};

describe('exposePortWith', () => {
  it('asks listeners in order, skips a failing one and returns the first result', async () => {
    const warn = vi.fn();
    const later = vi.fn();
    const expose = exposePortWith(
      [
        { id: 'none' },
        { id: 'local', expose_port: async () => undefined },
        {
          id: 'broken',
          expose_port: async () => {
            throw new Error('sbx down');
          },
        },
        {
          id: 'sbx',
          expose_port: async () => ({ service: 'https://127.0.0.1:32770' }),
        },
        { id: 'later', expose_port: later },
      ],
      warn,
    );
    expect(await expose(ctx)).toEqual({ service: 'https://127.0.0.1:32770' });
    expect(later).not.toHaveBeenCalled();
    expect(warn).toHaveBeenCalledWith(
      'expose_port listener broken failed: sbx down',
    );
  });

  it('keeps the discovered target when no listener exposes it', async () => {
    expect(await exposePortWith([], vi.fn())(ctx)).toBeUndefined();
  });
});

describe('unexposePortWith', () => {
  it('reaches every listener, a failing one logged', async () => {
    const warn = vi.fn();
    const after = vi.fn();
    const { hostHeader: _, ...down } = ctx;
    await unexposePortWith(
      [
        {
          id: 'broken',
          unexpose_port: async () => {
            throw new Error('gone');
          },
        },
        { id: 'after', unexpose_port: after },
      ],
      warn,
    )(down);
    expect(after).toHaveBeenCalledWith(down);
    expect(warn).toHaveBeenCalledWith(
      'unexpose_port listener broken failed: gone',
    );
  });
});

describe('exposePortWith for a worktree a runtime wraps', () => {
  const failing = {
    id: 'sbx',
    expose_port: async () => {
      throw new Error('no host port');
    },
  };

  it('refuses the discovered target when no listener exposed it, never dialling it on the host', async () => {
    const wraps = vi.fn(async () => true);
    const expose = exposePortWith([failing], () => {}, wraps);
    await expect(expose(ctx)).rejects.toThrow(
      /web .*not reachable from the host/,
    );
    expect(wraps).toHaveBeenCalledWith('/w');
  });

  it('keeps the discovered target of a worktree on the host', async () => {
    const expose = exposePortWith(
      [failing],
      () => {},
      async () => false,
    );
    expect(await expose(ctx)).toBeUndefined();
  });

  it('asks no runtime once a listener exposed the target', async () => {
    const wraps = vi.fn(async () => true);
    const expose = exposePortWith(
      [{ id: 'sbx', expose_port: async () => ({ service: 'h' }) }],
      () => {},
      wraps,
    );
    expect(await expose(ctx)).toEqual({ service: 'h' });
    expect(wraps).not.toHaveBeenCalled();
  });
});
