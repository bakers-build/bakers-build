import { describe, expect, it } from 'vitest';
import {
  isPullRequest,
  linkKind,
  ticketLinkStrip,
  ticketTestLinks,
  ticketTopLinks,
} from '../../src/lib/ticket-links.js';
import type { TicketDetailDocument } from '../../src/types.js';

const ticket = (
  attributes: Record<string, unknown>,
  id = 'uuid-1',
): TicketDetailDocument => ({
  data: { id, type: 'bb_ticket--bb_ticket', attributes },
});

describe('isPullRequest', () => {
  it('recognises PR and MR URLs and titles', () => {
    expect(isPullRequest('', 'https://github.com/o/r/pull/1')).toBe(true);
    expect(isPullRequest('', 'https://g.test/-/merge_requests/2')).toBe(true);
    expect(isPullRequest('PR', 'https://ci.test/x')).toBe(true);
    expect(isPullRequest('Merge request', 'https://ci.test/x')).toBe(true);
    expect(isPullRequest('Result', 'https://example.test/r')).toBe(false);
    expect(isPullRequest('Preview', 'https://example.test/r')).toBe(false);
  });
});

describe('ticketTopLinks', () => {
  const doc = ticket({
    identifier: 'BAKERS-332',
    url: 'https://b.test/bakers/ticket/bakers-332',
    links: [
      { title: 'Result', uri: 'https://example.test/a/b/result' },
      { title: 'PR', uri: 'https://github.com/o/r/pull/229' },
    ],
  });

  it('orders the served ticket URL first, then pull requests, then other links', () => {
    const links = ticketTopLinks(doc);
    expect(links.map((link) => link.key)).toEqual(['ticket', 'PR', 'Result']);
    expect(links[0]?.href).toBe('https://b.test/bakers/ticket/bakers-332');
    expect(links[1]?.href).toBe('https://github.com/o/r/pull/229');
  });

  it('keeps several pull requests first in stored order', () => {
    const links = ticketTopLinks(
      ticket({
        links: [
          { title: 'Docs', url: 'https://example.test/docs' },
          { title: 'PR', uri: 'https://github.com/o/r/pull/1' },
          { title: 'MR', uri: 'https://g.test/-/merge_requests/2' },
        ],
      }),
    );
    expect(links.map((link) => link.href)).toEqual([
      'https://github.com/o/r/pull/1',
      'https://g.test/-/merge_requests/2',
      'https://example.test/docs',
    ]);
  });

  it('leaves the ticket row out when the server sent no URL', () => {
    const { url: _served, ...attributes } = doc.data?.attributes ?? {};
    expect(ticketTopLinks(ticket(attributes)).map((link) => link.key)).toEqual([
      'PR',
      'Result',
    ]);
  });

  it('returns only the ticket row for a linkless ticket', () => {
    const links = ticketTopLinks(
      ticket({
        identifier: 'BAKERS-1',
        url: 'https://b.test/bakers/ticket/bakers-1',
        links: [],
      }),
    );
    expect(links).toEqual([
      {
        key: 'ticket',
        href: 'https://b.test/bakers/ticket/bakers-1',
        pullRequest: false,
      },
    ]);
  });

  it('keys an untitled link as link and keeps its href', () => {
    const links = ticketTopLinks(
      ticket({ links: [{ uri: 'https://example.test/x' }] }),
    );
    expect(links).toEqual([
      {
        key: 'link',
        href: 'https://example.test/x',
        pullRequest: false,
      },
    ]);
  });
});

// The rows of `bb_core/tests/src/Unit/LinkKindTest.php` › `provideUris()`.
describe('linkKind', () => {
  it.each([
    ['merge request', 'https://git.key-tec.de/g/p/-/merge_requests/42', 'mr'],
    ['pipeline', 'https://git.key-tec.de/g/p/-/pipelines/99', 'ci'],
    ['job', 'https://git.key-tec.de/g/p/-/jobs/7', 'ci'],
    ['tree/branch', 'https://git.key-tec.de/g/p/-/tree/main', 'branch'],
    ['commits', 'https://git.key-tec.de/g/p/-/commits/main', 'branch'],
    ['branches', 'https://git.key-tec.de/g/p/-/branches', 'branch'],
    ['arbitrary doc', 'https://example.com/spec.pdf', 'doc'],
    ['gitlab project root', 'https://git.key-tec.de/g/p', 'doc'],
    ['empty', '', 'doc'],
    [
      'bdd report artifact',
      'https://git.key-tec.de/g/p/-/jobs/7/artifacts/file/playwright-report/index.html',
      'report',
    ],
    [
      'pages report',
      'https://g.pages.key-tec.de/p/playwright-report/index.html',
      'report',
    ],
    ['designbook', 'https://example.com/designbook/board-card', 'design'],
    ['ddev board', 'https://bb-131.ddev.site/board', 'ddev'],
    [
      'ddev ticket surface',
      'https://bb-131.ddev.site/admin/bakers/ticket/abc',
      'ddev',
    ],
    [
      'ddev-hosted merge request stays mr',
      'https://bb-131.ddev.site/g/p/-/merge_requests/42',
      'mr',
    ],
    [
      'slack thread permalink',
      'https://acme.slack.com/archives/C0123ABCD/p1700000000000100',
      'chat',
    ],
    [
      'slack permalink with thread query',
      'https://acme.slack.com/archives/C0123ABCD/p1700000000000200?thread_ts=1700000000.000100&cid=C0123ABCD',
      'chat',
    ],
    [
      'slack non-archive page stays doc',
      'https://acme.slack.com/team/U0123ABCD',
      'doc',
    ],
    ['github pull', 'https://github.com/o/r/pull/485', 'mr'],
    ['github actions run', 'https://github.com/o/r/actions/runs/123', 'ci'],
    ['github checks', 'https://github.com/o/r/commit/abc/checks', 'ci'],
    ['github tree', 'https://github.com/o/r/tree/feat/x', 'branch'],
    ['github commit', 'https://github.com/o/r/commit/abc123', 'branch'],
    ['github repo root stays doc', 'https://github.com/o/r', 'doc'],
    [
      'ticket entry point',
      'https://app.example.com/bakers/ticket/bakers-1/link/login?user=north-lead&path=/',
      'entry',
    ],
    [
      'ddev ticket entry point',
      'https://bb-131.ddev.site/bakers/ticket/bakers-1/link/login?user=north-lead',
      'entry',
    ],
    [
      'entry point path stays entry',
      'https://app.example.com/bakers/ticket/bakers-1/link/login?path=/checks',
      'entry',
    ],
  ])('%s', (_name, uri, kind) => {
    expect(linkKind(uri)).toBe(kind);
  });

  it('keeps a specific stored kind and derives a stored doc or unknown again', () => {
    expect(linkKind('https://example.com/x', 'ci')).toBe('ci');
    expect(linkKind('https://github.com/o/r/pull/1', 'doc')).toBe('mr');
    expect(linkKind('https://github.com/o/r/pull/1', 'bogus')).toBe('mr');
  });
});

describe('ticketLinkStrip and ticketTestLinks', () => {
  const doc = ticket({
    origin: 'https://acme.slack.com/archives/C1/p1',
    links: [
      { title: 'Spec', uri: 'https://example.com/spec' },
      { title: 'MR', uri: 'https://github.com/o/r/pull/1' },
      { title: '', url: 'https://ci.example.com/o/r/actions/runs/9' },
      { title: 'Report', uri: 'https://x.test/playwright-report/index.html' },
      { title: 'Board', uri: 'https://bb-1.ddev.site/board' },
      {
        title: 'Log in as Northside lead',
        uri: 'https://app.example.com/bakers/ticket/bakers-1/link/login?user=north-lead',
      },
      {
        title: 'Pinned',
        uri: 'https://example.com/y',
        options: { bakers: { kind: 'branch' } },
      },
    ],
  });

  it('groups Code and Context in field order, the origin last', () => {
    expect(ticketLinkStrip(doc)).toEqual([
      {
        label: 'Code',
        links: [
          { title: 'MR', href: 'https://github.com/o/r/pull/1', kind: 'mr' },
          {
            title: 'ci.example.com',
            href: 'https://ci.example.com/o/r/actions/runs/9',
            kind: 'ci',
          },
          { title: 'Pinned', href: 'https://example.com/y', kind: 'branch' },
        ],
      },
      {
        label: 'Context',
        links: [
          { title: 'Spec', href: 'https://example.com/spec', kind: 'doc' },
          {
            title: 'Origin',
            href: 'https://acme.slack.com/archives/C1/p1',
            kind: 'doc',
          },
        ],
      },
    ]);
  });

  it('leaves out empty groups and a non-http origin', () => {
    expect(
      ticketLinkStrip(
        ticket({
          origin: 'slack:C1',
          links: [{ title: 'MR', uri: 'https://github.com/o/r/pull/1' }],
        }),
      ).map((group) => group.label),
    ).toEqual(['Code']);
    expect(ticketLinkStrip(ticket({}))).toEqual([]);
  });

  it('lists the report, ddev and entry links for the Testing tab', () => {
    expect(ticketTestLinks(doc)).toEqual([
      {
        title: 'Report',
        href: 'https://x.test/playwright-report/index.html',
        kind: 'report',
      },
      { title: 'Board', href: 'https://bb-1.ddev.site/board', kind: 'ddev' },
      {
        title: 'Log in as Northside lead',
        href: 'https://app.example.com/bakers/ticket/bakers-1/link/login?user=north-lead',
        kind: 'entry',
      },
    ]);
    expect(ticketTestLinks(ticket({}))).toEqual([]);
  });
});
