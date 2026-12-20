import type { TicketDetailDocument } from '../types.js';
import { plainRun, type StyledRun } from './vnode.js';

/** `* <label>`, the href by default; only http(s) gets an OSC 8 target, as in `hyperlink.ts`. */
export const linkRuns = (href: string, label = href): StyledRun[] => [
  plainRun('* '),
  /^https?:\/\//.test(href)
    ? { ...plainRun(label), link: href }
    : plainRun(label),
];

/** One link shown at the top of the ticket and run detail. */
export interface TopLink {
  readonly key: string;
  readonly href: string;
  readonly pullRequest: boolean;
}

const PR_URL = /\/pull\/\d+(?:[/?#]|$)/;
const MR_URL = /\/merge_requests\/\d+(?:[/?#]|$)/;

export function isPullRequest(title: string, url: string): boolean {
  return (
    PR_URL.test(url) ||
    MR_URL.test(url) ||
    /^(PR|MR)\b|pull request|merge request/i.test(title)
  );
}

/** The served ticket URL first (when present), then PR/MR links, then the rest in stored order. */
export function ticketTopLinks(document: TicketDetailDocument): TopLink[] {
  const attributes = document.data?.attributes ?? {};
  const stored: unknown[] = Array.isArray(attributes.links)
    ? attributes.links
    : [];
  const links: TopLink[] = stored.flatMap((item) => {
    const link = item as { title?: unknown; uri?: unknown; url?: unknown };
    const href = link.uri ?? link.url;
    if (typeof href !== 'string' || href === '') return [];
    const title = typeof link.title === 'string' ? link.title.trim() : '';
    return [
      {
        // Untitled, a link is named by its type.
        key:
          title !== ''
            ? title
            : isPullRequest(title, href)
              ? 'pull request'
              : 'link',
        href,
        pullRequest: isPullRequest(title, href),
      },
    ];
  });
  const ordered = [
    ...links.filter((link) => link.pullRequest),
    ...links.filter((link) => !link.pullRequest),
  ];
  const href = attributes.url;
  if (typeof href !== 'string' || href === '') return ordered;
  return [
    {
      key: 'ticket',
      href,
      pullRequest: false,
    },
    ...ordered,
  ];
}

/** The web's link kinds (`bb_core` `LinkKind::KINDS`). */
const KINDS = [
  'mr',
  'ci',
  'branch',
  'doc',
  'report',
  'design',
  'ddev',
  'chat',
  'entry',
] as const;
export type LinkKind = (typeof KINDS)[number];

const has = (uri: string, ...parts: string[]): boolean =>
  parts.some((part) => uri.includes(part));

/** Port of `LinkKind::fromUri`; a stored kind wins unless it is `doc` or unknown. */
export function linkKind(uri: string, stored?: unknown): LinkKind {
  if (stored !== 'doc' && KINDS.includes(stored as LinkKind))
    return stored as LinkKind;
  // First: its query (`path=/checks`) must not match a later arm.
  if (/\/ticket\/[^/?]+\/link\/[a-z]/.test(uri)) return 'entry';
  if (has(uri, '/-/merge_requests/', '/pull/')) return 'mr';
  // Report before CI: a report artifact URL also contains '/-/jobs/'.
  if (has(uri, '/artifacts/', 'playwright-report')) return 'report';
  if (has(uri, 'designbook')) return 'design';
  if (has(uri, '/-/pipelines/', '/-/jobs/', '/actions/runs/', '/checks'))
    return 'ci';
  if (has(uri, '/-/tree/', '/-/commits/', '/-/branches', '/tree/', '/commit/'))
    return 'branch';
  if (has(uri, '.slack.com/archives/')) return 'chat';
  if (has(uri, '.ddev.site')) return 'ddev';
  return 'doc';
}

/** One row of `TicketLinkGroups`: an untitled link is named by its host. */
export interface KindedLink {
  readonly title: string;
  readonly href: string;
  readonly kind: LinkKind;
}

export interface LinkGroup {
  readonly label: 'Code' | 'Context';
  readonly links: readonly KindedLink[];
}

const kindedLinks = (document: TicketDetailDocument): KindedLink[] => {
  const stored: unknown = document.data?.attributes?.links;
  return (Array.isArray(stored) ? stored : []).map((item) => {
    const link = item as {
      title?: unknown;
      uri?: unknown;
      url?: unknown;
      options?: { bakers?: { kind?: unknown } };
    };
    const href = String(link.uri ?? link.url ?? '');
    let host = '';
    try {
      host = new URL(href).host;
    } catch {}
    const title = typeof link.title === 'string' ? link.title : '';
    return {
      title: title || host || href,
      href,
      kind: linkKind(href, link.options?.bakers?.kind),
    };
  });
};

const STRIP: Record<LinkGroup['label'], readonly LinkKind[]> = {
  Code: ['mr', 'branch', 'ci'],
  Context: ['design', 'doc', 'chat'],
};

/** Port of `TicketLinkGroups::strip`: Code, then Context with the origin last. */
export function ticketLinkStrip(document: TicketDetailDocument): LinkGroup[] {
  const rows = kindedLinks(document);
  const origin = document.data?.attributes?.origin;
  return (['Code', 'Context'] as const).flatMap((label) => {
    const links = rows.filter((row) => STRIP[label].includes(row.kind));
    if (
      label === 'Context' &&
      typeof origin === 'string' &&
      origin.startsWith('http')
    )
      links.push({ title: 'Origin', href: origin, kind: 'doc' });
    return links.length > 0 ? [{ label, links }] : [];
  });
}

const TEST: readonly LinkKind[] = ['report', 'ddev', 'entry'];

/** Port of `TicketLinkGroups::testLinks`: the report, ddev and entry links. */
export function ticketTestLinks(document: TicketDetailDocument): KindedLink[] {
  return kindedLinks(document).filter((row) => TEST.includes(row.kind));
}
