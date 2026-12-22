// How sbx publishes a sandbox port on the host loopback; the rules are the base addon's.

import { vmPortHooks } from '@bakers-build/addon-runtime-vm';
import type { HookListener } from '@bakers-build/conductor/contract';
import { type SbxDeps, sbxList } from './backend.js';

export type SbxPortDeps = Pick<SbxDeps, 'exec' | 'cachePath'>;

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

/** The sandbox port `sbx ports <name> --json` publishes on loopback host port `host`. */
function sandboxPortIn(json: string, host: number): number | undefined {
  let rows: unknown;
  try {
    rows = JSON.parse(json);
  } catch {
    return undefined;
  }
  if (!Array.isArray(rows)) return undefined;
  const row = rows.find(
    (r) => r?.host_port === host && r?.host_ip === '127.0.0.1',
  );
  return typeof row?.sandbox_port === 'number' ? row.sandbox_port : undefined;
}

/**
 * The VM port `docker inspect` (`json`) shows bound on every VM interface for
 * `port`/tcp of the container at `ip`. A loopback-only binding does not count:
 * sbx forwards to the VM's eth0 (DDEV needs `bind_all_interfaces`).
 */
export function vmPortOf(
  json: string,
  ip: string,
  port: number,
): number | undefined {
  let containers: unknown;
  try {
    containers = JSON.parse(json);
  } catch {
    return undefined;
  }
  if (!Array.isArray(containers)) return undefined;
  const container = containers.find((c) =>
    Object.values(c?.NetworkSettings?.Networks ?? {}).some(
      (n) => (n as { IPAddress?: unknown })?.IPAddress === ip,
    ),
  );
  const bindings: unknown = container?.NetworkSettings?.Ports?.[`${port}/tcp`];
  if (!Array.isArray(bindings)) return undefined;
  const all = bindings.find((b) =>
    ['0.0.0.0', '::', ''].includes(b?.HostIp ?? ''),
  );
  const vm = Number(all?.HostPort);
  return Number.isInteger(vm) && vm > 0 ? vm : undefined;
}

export function sbxPortHooks({ exec, cachePath }: SbxPortDeps): HookListener {
  const json = async (name: string) =>
    (await exec('sbx', ['ports', name, '--json'])).stdout;
  return vmPortHooks({
    id: 'runtime-sbx',
    cli: 'sbx',
    cachePath,
    list: sbxList(exec),
    hostPort: async (name, port) => hostPortIn(await json(name), Number(port)),
    async publish(name, port) {
      await exec('sbx', ['ports', name, '--publish', `${port}/tcp4`]);
    },
    // Ends every host port of that sandbox port (sbx 0.51, host check).
    async unpublish(name, port) {
      await exec('sbx', ['ports', name, '--unpublish', `${port}/tcp4`]);
    },
    targetOf: async (name, host) =>
      sandboxPortIn(await json(name), host)?.toString(),
    direct: (name, origin) =>
      exec('sbx', [
        'exec',
        name,
        'sh',
        '-c',
        'docker inspect $(docker ps -q)',
      ]).then(
        (r) => vmPortOf(r.stdout, origin.host, origin.port)?.toString(),
        () => undefined,
      ),
  });
}
