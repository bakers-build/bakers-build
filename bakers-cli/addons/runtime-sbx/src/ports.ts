// The runtime's `expose_port`/`unexpose_port` listeners: DDEV runs inside the
// ticket's sandbox, so ports' discovered target (`https://127.0.0.1:443`) is
// a port inside the VM. sbx publishes it on the host loopback and the tunnel
// dials that. Only loopback http(s) ports of the worktree's own sandbox.
// The service container's own origin (DDEV web :80) is published the same
// way, so the tunnel can dial it without the router's Host rewrite.

import { holdRunning, sandboxFor } from '@bakers-build/addon-runtime-vm';
import type { HookListener } from '@bakers-build/conductor/contract';
import { type SbxDeps, sbxList } from './backend.js';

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

/** An `http://<host>:<port>` origin, as ports records `direct`. */
function originOf(direct: string | undefined) {
  if (!direct || !URL.canParse(direct)) return undefined;
  const url = new URL(direct);
  if (url.protocol !== 'http:') return undefined;
  return { host: url.hostname, port: Number(url.port || 80) };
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
  /** Publishing would start a stopped sandbox outside `maxSandboxes`; the command that starts the site claims a slot. */
  const hold = async (name: string) => {
    if (!(await holdRunning(deps.cachePath, sbxList(deps.exec), name)))
      throw new Error(
        `sandbox ${name} is not running; start its site first (provision_up)`,
      );
  };
  /** The host port of sandbox port `port`, published once: a second publish would add a second host port. */
  const published = async (name: string, port: number) => {
    const host = await listed(name, port);
    if (host !== undefined) return host;
    await deps.exec('sbx', ['ports', name, '--publish', `${port}/tcp4`]);
    return listed(name, port);
  };
  /**
   * The container origin published on the host, found again on every expose (a DDEV
   * restart moves the VM port). Not found: undefined, and the router path stays.
   */
  const directOf = async (name: string, direct: string | undefined) => {
    const origin = originOf(direct);
    if (!origin) return undefined;
    await hold(name);
    const vm = await deps
      .exec('sbx', ['exec', name, 'sh', '-c', 'docker inspect $(docker ps -q)'])
      .then(
        (r) => vmPortOf(r.stdout, origin.host, origin.port),
        () => undefined,
      );
    if (vm === undefined) return undefined;
    // shortcut: the VM port of a container restarted since stays published until unexpose; fine while sbx binds host loopback only.
    const host = await published(name, vm).catch(() => undefined);
    return host === undefined ? undefined : `http://127.0.0.1:${host}`;
  };
  return {
    id: 'runtime-sbx',
    async expose_port({ worktreePath, service, direct }) {
      const found = resolve(worktreePath, service);
      if (!found) return undefined;
      const { name, scheme, port } = found;
      await hold(name);
      const host = await published(name, port);
      if (host === undefined)
        throw new Error(`sbx reports no host port for ${name} port ${port}`);
      const exposed = await directOf(name, direct);
      return {
        service: `${scheme}//127.0.0.1:${host}`,
        ...(exposed ? { direct: exposed } : {}),
      };
    },
    async unexpose_port({ worktreePath, service, direct }) {
      const found = resolve(worktreePath, service);
      if (!found) return;
      const origin = originOf(direct);
      const vm =
        origin &&
        sandboxPortIn(
          (await deps.exec('sbx', ['ports', found.name, '--json'])).stdout,
          origin.port,
        );
      if (vm !== undefined)
        await deps.exec('sbx', [
          'ports',
          found.name,
          '--unpublish',
          `${vm}/tcp4`,
        ]);
      if ((await listed(found.name, found.port)) === undefined) return;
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
