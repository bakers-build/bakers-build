import { describe, expect, it } from 'vitest';
import type { TunnelDesiredRecord } from '../src/core.js';
import { matchesLink, tunnelLink } from '../src/resolve-link.js';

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
  ])('%j → %s', (target, expected) => {
    expect(matchesLink(link, target)).toBe(expected);
  });
});
