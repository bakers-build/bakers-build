// The ports addon's `resolve_link` listener: a project link that points at a
// service this worktree shares is rewritten to the running tunnel.

import { realpathSync } from 'node:fs';
import type { ToolRequest } from '@bakers-build/conductor/contract';
import { homeBbDir } from '@bakers-build/core';
import { readMachineTunnelRecords, type TunnelDesiredRecord } from './core.js';
import { nodeTunnelOpsDeps } from './deps-node.js';

/** The conductor's `resolve_link` context as ports reads it. */
type LinkRequest = {
  url: string;
  worktreePath: string;
  signal: AbortSignal;
} & Pick<ToolRequest, 'run' | 'exposePort' | 'unexposePort'>;

type SharedLink = {
  url: string;
  shared: true;
  access?: { user: string; password: string };
};

/** The port a URL connects to, its scheme's default included. */
const portOf = (u: URL) => u.port || (u.protocol === 'https:' ? '443' : '80');

/**
 * The link points at this service: its origin, or its host header, is the
 * link's. A host header without a port matches only the service on the link's
 * port, since web, mailpit and storybook share one host header.
 */
export function matchesLink(
  link: URL,
  target: {
    readonly service: string;
    readonly hostHeader?: string | undefined;
    readonly discovered?: string | undefined;
  },
): boolean {
  const service = new URL(target.discovered ?? target.service);
  return (
    service.origin === link.origin ||
    target.hostHeader === link.host ||
    (target.hostHeader === link.hostname && portOf(service) === portOf(link))
  );
}

/** The link on the first applied tunnel whose service origin or host header is the link's origin, with its credentials. */
export function tunnelLink(
  url: string,
  records: readonly TunnelDesiredRecord[],
): SharedLink | undefined {
  const link = new URL(url);
  const tunnel = records.find(
    (r) => r.applied === 'applied' && r.url && matchesLink(link, r),
  );
  if (!tunnel?.url) return undefined;
  const shared = new URL(tunnel.url);
  // Swap only scheme and host, so the path can never move the link elsewhere.
  link.protocol = shared.protocol;
  link.hostname = shared.hostname;
  link.port = shared.port;
  return {
    url: link.href,
    shared: true,
    ...(tunnel.access ? { access: tunnel.access } : {}),
  };
}

/** What `resolveLink` reads and starts; tests inject it. */
export interface ResolveLinkIo {
  records(worktree: string): Promise<readonly TunnelDesiredRecord[]>;
  /** Shares the worktree service the link points at; false when none matches. */
  share(link: LinkRequest): Promise<boolean>;
}

function liveIo(options: unknown): ResolveLinkIo {
  return {
    records: (worktree) =>
      readMachineTunnelRecords(worktree, homeBbDir(), nodeTunnelOpsDeps),
    // Loaded on first share only; tools.js also imports this module.
    // The link's placed run and expose hooks: discovered and exposed like `ports_up`.
    share: (link) =>
      import('./tools.js').then((m) =>
        m.shareLinkService(m.portsDeps(options), link, link),
      ),
  };
}

/**
 * The link on this worktree's running tunnel. With the machine's `tunnel`
 * opt-in and none running yet, the one service the link points at is shared
 * first; a failed share rejects and the conductor keeps the link local.
 */
export async function resolveLink(
  ctx: LinkRequest & { tunnel: boolean },
  options: unknown,
  io: ResolveLinkIo = liveIo(options),
): Promise<SharedLink | undefined> {
  let worktree = ctx.worktreePath;
  try {
    worktree = realpathSync(worktree);
  } catch {
    // Records keep the path as given when it cannot be resolved.
  }
  const running = tunnelLink(ctx.url, await io.records(worktree));
  if (running || !ctx.tunnel) return running;
  // bringUp holds the machine tunnel lock, so a racing request cannot start a second one.
  if (!(await io.share(ctx))) return undefined;
  return tunnelLink(ctx.url, await io.records(worktree));
}
