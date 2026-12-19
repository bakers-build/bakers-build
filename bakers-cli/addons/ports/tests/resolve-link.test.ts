import { describe, expect, it } from 'vitest';
import type { TunnelDesiredRecord } from '../src/core.js';
import {
  matchesLink,
  type ResolveLinkIo,
  resolveLink,
  tunnelLink,
} from '../src/resolve-link.js';

const record = (
  over: Partial<TunnelDesiredRecord> = {},
): TunnelDesiredRecord => ({
  worktree: '/w',
  ticket: 'T-1',
  key: 'web',
  service: 'https://127.0.0.1:32768',
  hostHeader: 'site.ddev.site',
  url: 'https://web-t-1.example.com',
  desired: 'present',
  applied: 'applied',
  ...over,
});

describe('tunnelLink', () => {
  it('matches an applied tunnel by its service origin', () => {
    expect(
      tunnelLink('https://127.0.0.1:32768/user/reset/1?a=b#c', [record()]),
    ).toEqual({
      url: 'https://web-t-1.example.com/user/reset/1?a=b#c',
      shared: true,
    });
  });

  it('matches an applied tunnel by its host header', () => {
    expect(
      tunnelLink('http://site.ddev.site/node/1?x=1', [
        record({
          key: 'other',
          service: 'http://127.0.0.1:1',
          hostHeader: 'other.ddev.site',
        }),
        record(),
      ]),
    ).toEqual({ url: 'https://web-t-1.example.com/node/1?x=1', shared: true });
  });

  it('matches an exposed tunnel by its discovered origin, not the exposed one', () => {
    const exposed = record({
      service: 'https://127.0.0.1:32770',
      discovered: 'https://127.0.0.1:443',
      hostHeader: 'other.ddev.site',
    });
    expect(tunnelLink('https://127.0.0.1:443/x', [exposed])?.url).toBe(
      'https://web-t-1.example.com/x',
    );
    expect(tunnelLink('https://127.0.0.1:32770/x', [exposed])).toBeUndefined();
  });

  it('carries the credentials of a protected tunnel', () => {
    const access = { user: 'preview', password: 'pw-example' };
    expect(
      tunnelLink('https://127.0.0.1:32768/x', [record({ access })]),
    ).toEqual({ url: 'https://web-t-1.example.com/x', shared: true, access });
  });

  it('keeps a protocol-relative looking path on the tunnel host', () => {
    expect(
      tunnelLink('https://site.ddev.site//evil.test/x', [record()])?.url,
    ).toBe('https://web-t-1.example.com//evil.test/x');
  });

  it('matches a service on its own port by host header and port', () => {
    const storybook = record({
      key: 'storybook',
      service: 'https://127.0.0.1:6007',
      discovered: 'https://127.0.0.1:6007',
      url: 'https://storybook-t-1.example.com',
    });
    expect(
      tunnelLink('https://site.ddev.site:6007/?path=/x', [storybook])?.url,
    ).toBe('https://storybook-t-1.example.com/?path=/x');
  });

  it('picks the tunnel whose port is the link port under a shared host header', () => {
    const records = [
      record({ service: 'https://127.0.0.1:443' }),
      record({
        key: 'storybook',
        service: 'https://127.0.0.1:6007',
        url: 'https://storybook-t-1.example.com',
      }),
    ];
    expect(tunnelLink('https://site.ddev.site:6007/x', records)?.url).toBe(
      'https://storybook-t-1.example.com/x',
    );
    expect(tunnelLink('https://site.ddev.site/x', records)?.url).toBe(
      'https://web-t-1.example.com/x',
    );
  });

  it('resolves a link without port to web when storybook comes first', () => {
    const records = [
      record({
        key: 'storybook',
        service: 'https://127.0.0.1:6007',
        url: 'https://storybook-t-1.example.com',
      }),
      record({ service: 'https://127.0.0.1:443' }),
    ];
    expect(tunnelLink('https://site.ddev.site/x', records)?.url).toBe(
      'https://web-t-1.example.com/x',
    );
    expect(tunnelLink('https://site.ddev.site:443/x', records)?.url).toBe(
      'https://web-t-1.example.com/x',
    );
  });

  it.each([
    ['a pending tunnel', [record({ applied: 'pending' })]],
    ['a tunnel without url', [record({ url: undefined })]],
    ['another origin', [record({ hostHeader: 'other.ddev.site' })]],
    ['no tunnel', []],
  ])('keeps the link local for %s', (_, records) => {
    expect(tunnelLink('https://site.ddev.site/x', records)).toBeUndefined();
  });
});

describe('matchesLink', () => {
  const link = new URL('https://site.ddev.site:8443/x');
  it.each([
    [{ service: 'https://site.ddev.site:8443' }, true],
    [
      { service: 'http://127.0.0.1:1', hostHeader: 'site.ddev.site:8443' },
      true,
    ],
    [{ service: 'https://site.ddev.site' }, false],
    [{ service: 'http://127.0.0.1:1', hostHeader: 'site.ddev.site' }, false],
    [{ service: 'https://127.0.0.1:8443', hostHeader: 'site.ddev.site' }, true],
    [{ service: 'https://127.0.0.1:443', hostHeader: 'site.ddev.site' }, false],
  ])('%j → %s', (target, expected) => {
    expect(matchesLink(link, target)).toBe(expected);
  });
});

describe('resolveLink', () => {
  const request = (tunnel: boolean) => ({
    url: 'https://site.ddev.site/user/reset/1?a=b',
    worktreePath: '/nonexistent/w',
    tunnel,
    signal: new AbortController().signal,
  });

  /** Records start as given; a successful share applies the `web` tunnel. */
  function io(
    initial: TunnelDesiredRecord[],
    share: (c: { url: string }) => Promise<boolean> = async () => true,
    applies = record({
      service: 'https://127.0.0.1:443',
      access: { user: 'preview', password: 'pw-example' },
    }),
  ) {
    let records = initial;
    const calls: string[] = [];
    const deps: ResolveLinkIo = {
      records: async () => records,
      share: async (c) => {
        calls.push(`share:${c.url}`);
        const ok = await share(c);
        if (ok) records = [applies];
        return ok;
      },
    };
    return { deps, calls };
  }

  it('tunnel true, no tunnel: shares once and returns the tunnel URL with path and query', async () => {
    const { deps, calls } = io([]);
    expect(await resolveLink(request(true), {}, deps)).toEqual({
      url: 'https://web-t-1.example.com/user/reset/1?a=b',
      shared: true,
      access: { user: 'preview', password: 'pw-example' },
    });
    expect(calls).toEqual(['share:https://site.ddev.site/user/reset/1?a=b']);
  });

  it('tunnel false: never shares, stays local', async () => {
    const { deps, calls } = io([]);
    expect(await resolveLink(request(false), {}, deps)).toBeUndefined();
    expect(calls).toEqual([]);
  });

  it('an applied tunnel is reused without sharing', async () => {
    const { deps, calls } = io([record({ service: 'https://127.0.0.1:443' })]);
    const first = await resolveLink(request(true), {}, deps);
    const second = await resolveLink(request(true), {}, deps);
    expect(first?.url).toBe('https://web-t-1.example.com/user/reset/1?a=b');
    expect(second).toEqual(first);
    expect(calls).toEqual([]);
  });

  it('a link without port shares web while only storybook runs', async () => {
    const storybook = record({
      key: 'storybook',
      service: 'https://127.0.0.1:6007',
      url: 'https://storybook-t-1.example.com',
    });
    const web = record({ service: 'https://127.0.0.1:443' });
    const { deps, calls } = io([storybook], async () => true, web);
    expect((await resolveLink(request(true), {}, deps))?.url).toBe(
      'https://web-t-1.example.com/user/reset/1?a=b',
    );
    expect(calls).toHaveLength(1);
  });

  it('a bare host header match stays the link when sharing finds nothing', async () => {
    const { deps, calls } = io([record()], async () => false);
    expect((await resolveLink(request(true), {}, deps))?.url).toBe(
      'https://web-t-1.example.com/user/reset/1?a=b',
    );
    expect(calls).toHaveLength(1);
  });

  it('a second request reuses the tunnel the first one started', async () => {
    const { deps, calls } = io([]);
    await resolveLink(request(true), {}, deps);
    await resolveLink(request(true), {}, deps);
    expect(calls).toHaveLength(1);
  });

  it('no matching service: stays local without error', async () => {
    const { deps } = io([], async () => false);
    expect(await resolveLink(request(true), {}, deps)).toBeUndefined();
  });

  it('a failing share rejects, so the conductor warns and keeps the link local', async () => {
    const { deps } = io([], async () => {
      throw new Error('no transport');
    });
    await expect(resolveLink(request(true), {}, deps)).rejects.toThrow(
      'no transport',
    );
  });

  it('a share that reports ok without an applied record stays local', async () => {
    const { deps, calls } = io(
      [],
      async () => true,
      record({ applied: 'pending' }),
    );
    expect(await resolveLink(request(true), {}, deps)).toBeUndefined();
    expect(calls).toHaveLength(1);
  });
});

describe('resolveLink on a managed runner', () => {
  it("reads the managed runner's own tunnel records", async () => {
    const { mkdtempSync, writeFileSync } = await import('node:fs');
    const { tmpdir } = await import('node:os');
    const { join } = await import('node:path');
    const { setManagedRunner } = await import('../src/managed.js');
    const home = mkdtempSync(join(tmpdir(), 'managed-home-'));
    const worktree = mkdtempSync(join(tmpdir(), 'managed-wt-'));
    writeFileSync(
      join(home, 'tunnels.json'),
      JSON.stringify({
        schemaVersion: 2,
        transport: 'frp',
        identity: 'managed/r1',
        records: [record({ worktree })],
      }),
    );
    setManagedRunner({ transport: {} as never, stateHome: home });
    try {
      expect(
        await resolveLink(
          {
            url: 'https://127.0.0.1:32768/x',
            worktreePath: worktree,
            tunnel: false,
          } as never,
          {},
        ),
      ).toEqual({ url: 'https://web-t-1.example.com/x', shared: true });
    } finally {
      setManagedRunner(undefined);
    }
  });
});
