// The managed tunnel's state for `bakers runner check`, read from frpc's pid
// file and log. No second login: a login at frps resets the runner's routes.

import { readFile } from 'node:fs/promises';
import { join } from 'node:path';

export type TunnelStatus =
  | { readonly kind: 'ok' | 'starting' | 'dead' | 'stopped' }
  | { readonly kind: 'refused' | 'unreachable'; readonly reason: string };

/** A failed connection, as opposed to frps refusing the login. */
const UNREACHABLE =
  /^dial |i\/o timeout|no such host|connection refused|network is unreachable|bad handshake|^tls:|x509:|EOF$/;

function alive(pid: number): boolean {
  try {
    process.kill(pid, 0);
    return true;
  } catch (err) {
    return (err as NodeJS.ErrnoException).code === 'EPERM';
  }
}

async function read(path: string): Promise<string | undefined> {
  try {
    return await readFile(path, 'utf8');
  } catch {
    return undefined;
  }
}

export async function tunnelStatus(
  dir: string,
  isAlive: (pid: number) => boolean = alive,
): Promise<TunnelStatus> {
  // The supervisor removes it when the runner stops.
  const pid = Number(await read(join(dir, 'frpc.pid')));
  if (!(pid > 0)) return { kind: 'stopped' };
  if (!isAlive(pid)) return { kind: 'dead' };
  const lines = (await read(join(dir, 'frpc.log')))?.split('\n') ?? [];
  for (const line of lines.reverse()) {
    if (line.includes('login to server success')) return { kind: 'ok' };
    const error = /connect to server error: (.*)$/.exec(line)?.[1];
    if (error !== undefined)
      return UNREACHABLE.test(error)
        ? { kind: 'unreachable', reason: error }
        : { kind: 'refused', reason: error };
  }
  return { kind: 'starting' };
}
