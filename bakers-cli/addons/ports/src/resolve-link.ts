// The ports addon's `resolve_link` listener: a project link that points at a
// service this worktree shares is rewritten to the running tunnel.

import { realpathSync } from 'node:fs';
import { homeBbDir } from '@bakers-build/core';
import { readMachineTunnelRecords, type TunnelDesiredRecord } from './core.js';
import { nodeTunnelOpsDeps } from './deps-node.js';

type SharedLink = {
  url: string;
  shared: true;
  access?: { user: string; password: string };
};

/** The link points at this service: its origin, or its host header, is the link's. */
export function matchesLink(
  link: URL,
  target: {
    readonly service: string;
    readonly hostHeader?: string | undefined;
  },
): boolean {
  return (
    new URL(target.service).origin === link.origin ||
    target.hostHeader === link.host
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

export async function resolveLink(ctx: {
  url: string;
  worktreePath: string;
}): Promise<SharedLink | undefined> {
  let worktree = ctx.worktreePath;
  try {
    worktree = realpathSync(worktree);
  } catch {
    // Records keep the path as given when it cannot be resolved.
  }
  return tunnelLink(
    ctx.url,
    await readMachineTunnelRecords(worktree, homeBbDir(), nodeTunnelOpsDeps),
  );
}
