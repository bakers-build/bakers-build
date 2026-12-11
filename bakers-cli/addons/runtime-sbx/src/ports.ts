// The runtime's `expose_port`/`unexpose_port` listeners: DDEV runs inside the
// ticket's sandbox, so ports' discovered target (`https://127.0.0.1:443`) is
// a port inside the VM. sbx publishes it on the host loopback and the tunnel
// dials that. Only loopback http(s) ports of the worktree's own sandbox.

import type { HookListener } from '@bakers-build/conductor/contract';
import { type SbxDeps, sandboxFor } from './backend.js';

export type SbxPortDeps = Pick<SbxDeps, 'exec' | 'cachePath'>;

/** A sandbox-loopback http(s) port, the only targets this listener exposes. */
function sandboxPort(
  service: string,
): { scheme: string; port: number } | undefined {
  let url: URL;
  try {
    url = new URL(service);
  } catch {
    return undefined;
  }
  if (url.protocol !== 'http:' && url.protocol !== 'https:') return undefined;
  if (url.hostname !== '127.0.0.1') return undefined;
  // `URL` drops a default port: DDEV's router target is `https://127.0.0.1:443`.
  const port = Number(url.port || (url.protocol === 'https:' ? 443 : 80));
  return { scheme: url.protocol, port };
}

/**
 * The host port a `sbx ports` listing binds for sandbox port `port`: a line
 * naming a loopback `host:port` and, besides it, the sandbox port.
 * unverified (sbx 0.51): the listing's exact layout; any `127.0.0.1:<host>`
 * with the sandbox port elsewhere on its line counts.
 */
export function hostPortIn(listing: string, port: number): number | undefined {
  for (const line of listing.split('\n')) {
    const host = /(?:127\.0\.0\.1|localhost):(\d+)/.exec(line);
    if (!host) continue;
    const rest = line.replace(host[0], ' ');
    if (new RegExp(`(^|\\D)${port}(\\D|$)`).test(rest)) return Number(host[1]);
  }
  return undefined;
}

export function sbxPortHooks(deps: SbxPortDeps): HookListener {
  const listed = async (name: string, port: number) =>
    hostPortIn((await deps.exec('sbx', ['ports', name])).stdout, port);
  const resolve = (worktreePath: string, service: string) => {
    const name = sandboxFor(deps.cachePath, worktreePath);
    const target = sandboxPort(service);
    return name && target ? { name, ...target } : undefined;
  };
  return {
    id: 'runtime-sbx',
    async expose_port({ worktreePath, service }) {
      const found = resolve(worktreePath, service);
      if (!found) return undefined;
      const { name, scheme, port } = found;
      // An existing publication of the port is reused: one per sandbox port.
      let host = await listed(name, port);
      if (host === undefined) {
        // sbx publishes on the host loopback (ticket observation, sbx 0.51).
        await deps.exec('sbx', ['ports', name, '--publish', `${port}/tcp4`]);
        host = await listed(name, port);
      }
      if (host === undefined)
        throw new Error(`sbx reports no host port for ${name} port ${port}`);
      return { service: `${scheme}//127.0.0.1:${host}` };
    },
    async unexpose_port({ worktreePath, service }) {
      const found = resolve(worktreePath, service);
      if (!found || (await listed(found.name, found.port)) === undefined)
        return;
      // unverified (sbx 0.51): `--unpublish` mirrors `--publish`.
      await deps.exec('sbx', [
        'ports',
        found.name,
        '--unpublish',
        `${found.port}/tcp4`,
      ]);
    },
  };
}
