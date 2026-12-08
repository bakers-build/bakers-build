// The ports addon's `resolve_link` listener: a project link that points at a
// service this worktree shares is rewritten to the running tunnel.

import { realpathSync } from 'node:fs';
import { homeBbDir } from '@bakers-build/core';
import { readMachineTunnelRecords, type TunnelDesiredRecord } from './core.js';
import { nodeTunnelOpsDeps } from './deps-node.js';

/** The link on the first applied tunnel whose service origin or host header is the link's origin. */
export function tunnelLink(
  url: string,
  records: readonly TunnelDesiredRecord[],
): { url: string; shared: true } | undefined {
  const link = new URL(url);
  const tunnel = records.find(
    (r) =>
      r.applied === 'applied' &&
      r.url &&
      (new URL(r.service).origin === link.origin || r.hostHeader === link.host),
  );
  if (!tunnel?.url) return undefined;
  const shared = new URL(tunnel.url);
  // Swap only scheme and host, so the path can never move the link elsewhere.
  link.protocol = shared.protocol;
  link.hostname = shared.hostname;
  link.port = shared.port;
  return { url: link.href, shared: true };
}

export async function resolveLink(ctx: {
  url: string;
  worktreePath: string;
}): Promise<{ url: string; shared: true } | undefined> {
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
