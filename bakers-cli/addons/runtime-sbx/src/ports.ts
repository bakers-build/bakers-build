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
 * The loopback host port `sbx ports <name> --json` (sbx 0.51:
 * `[{host_ip, host_port, sandbox_port, protocol}]`) binds for sandbox port `port`.
 */
export function hostPortIn(json: string, port: number): number | undefined {
  let rows: unknown;
  try {
    rows = JSON.parse(json);
  } catch {
    return undefined;
  }
  if (!Array.isArray(rows)) return undefined;
  const row = rows.find(
    (r) => r?.sandbox_port === port && r?.host_ip === '127.0.0.1',
  );
  return typeof row?.host_port === 'number' ? row.host_port : undefined;
}

export function sbxPortHooks(deps: SbxPortDeps): HookListener {
  const listed = async (name: string, port: number) =>
    hostPortIn(
      (await deps.exec('sbx', ['ports', name, '--json'])).stdout,
      port,
    );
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
        // sbx publishes on the host loopback; a second publish would add a second host port.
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
      // Ends every host port of that sandbox port (sbx 0.51, host check).
      await deps.exec('sbx', [
        'ports',
        found.name,
        '--unpublish',
        `${found.port}/tcp4`,
      ]);
    },
  };
}
