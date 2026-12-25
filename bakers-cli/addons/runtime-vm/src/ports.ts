// The `expose_port`/`unexpose_port` rules of every backend: DDEV runs inside the ticket's sandbox,
// so ports' discovered target (`https://127.0.0.1:443`) is a port inside the VM. The backend makes
// it reachable on the host loopback and the tunnel dials that. Only loopback http(s) ports of the
// worktree's own sandbox. The service container's own origin (DDEV web :80) goes the same way, so
// the tunnel can dial it without the router's Host rewrite.

import type { HookListener } from '@bakers-build/conductor/contract';
import type { VmBackend } from './backend.js';
import { isRunning, markCommand, sandboxFor } from './sandboxes.js';

/** How a backend publishes on the host loopback. A target is its own notation; a plain number is a port of the sandbox. */
export interface VmPorts {
  /** The listener's id. */
  id: string;
  cli: string;
  cachePath: string;
  list: VmBackend['list'];
  /** The host port `target` is published on. */
  hostPort(name: string, target: string): Promise<number | undefined>;
  publish(name: string, target: string): Promise<void>;
  unpublish(name: string, target: string): Promise<void>;
  /** The target published on loopback host port `host`. */
  targetOf(name: string, host: number): Promise<string | undefined>;
  /** The target for a container's own origin; undefined keeps the router path alone. */
  direct(
    name: string,
    origin: { host: string; port: number },
  ): Promise<string | undefined>;
}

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

/** An `http://<host>:<port>` origin, as ports records `direct`. */
function originOf(direct: string | undefined) {
  if (!direct || !URL.canParse(direct)) return undefined;
  const url = new URL(direct);
  if (url.protocol !== 'http:') return undefined;
  return { host: url.hostname, port: Number(url.port || 80) };
}

export function vmPortHooks(ports: VmPorts): HookListener {
  const resolve = (worktreePath: string, service: string) => {
    const name = sandboxFor(ports.cachePath, worktreePath);
    const target = sandboxPort(service);
    return name && target ? { name, ...target } : undefined;
  };
  /** Publishing would start a stopped sandbox: a frozen ticket's, for one. */
  const requireRunning = async (name: string) => {
    if (!(await isRunning(ports.list, name)))
      throw new Error(
        `sandbox ${name} is not running; start its site first (provision_up)`,
      );
    markCommand(ports.cachePath, name);
  };
  /** The host port of `target`, published once: a second publish would add a second host port. */
  const published = async (name: string, target: string) => {
    const host = await ports.hostPort(name, target);
    if (host !== undefined) return host;
    await ports.publish(name, target);
    return ports.hostPort(name, target);
  };
  /**
   * The container origin published on the host, found again on every expose (a DDEV
   * restart moves it). Not found: undefined, and the router path stays.
   */
  const directOf = async (name: string, direct: string | undefined) => {
    const origin = originOf(direct);
    if (!origin) return undefined;
    await requireRunning(name);
    const target = await ports.direct(name, origin);
    if (target === undefined) return undefined;
    // shortcut: the target of a container restarted since stays published until unexpose; fine while backends bind host loopback only.
    const host = await published(name, target).catch(() => undefined);
    return host === undefined ? undefined : `http://127.0.0.1:${host}`;
  };
  return {
    id: ports.id,
    async expose_port({ worktreePath, service, direct }) {
      const found = resolve(worktreePath, service);
      if (!found) return undefined;
      const { name, scheme, port } = found;
      await requireRunning(name);
      const host = await published(name, String(port));
      if (host === undefined)
        throw new Error(
          `${ports.cli} reports no host port for ${name} port ${port}`,
        );
      const exposed = await directOf(name, direct);
      return {
        service: `${scheme}//127.0.0.1:${host}`,
        ...(exposed ? { direct: exposed } : {}),
      };
    },
    async unexpose_port({ worktreePath, service, direct }) {
      const found = resolve(worktreePath, service);
      if (!found) return;
      const { name, port } = found;
      const origin = originOf(direct);
      const target = origin && (await ports.targetOf(name, origin.port));
      if (target !== undefined) await ports.unpublish(name, target);
      if ((await ports.hostPort(name, String(port))) === undefined) return;
      await ports.unpublish(name, String(port));
    },
  };
}
