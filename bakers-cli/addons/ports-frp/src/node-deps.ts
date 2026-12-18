// Real Node I/O for `reconcileFrp`, shared by the explicit and the managed transport.

import { chmod, mkdir, readFile, rename, writeFile } from 'node:fs/promises';
import { createConnection } from 'node:net';
import type { FrpDeps } from './reconcile.js';

export const nodeFrpDeps: Omit<FrpDeps, 'previewSecret'> = {
  readFile: (path) => readFile(path, 'utf8'),
  writeFile: async (path, data, mode) => {
    await writeFile(path, data, { encoding: 'utf8', mode });
    await chmod(path, mode);
  },
  rename: (from, to) => rename(from, to),
  mkdir: async (path) => {
    await mkdir(path, { recursive: true });
  },
  fetch: async (url, init) => {
    const res = await fetch(url, init);
    return { ok: res.ok, status: res.status, json: () => res.json() };
  },
  now: () => Date.now(),
  delay: (ms) => new Promise((resolve) => setTimeout(resolve, ms)),
  canConnect: (host, port, timeoutMs) =>
    new Promise((resolve) => {
      const socket = createConnection({ host, port, timeout: timeoutMs });
      const done = (reachable: boolean) => {
        socket.destroy();
        resolve(reachable);
      };
      socket.once('connect', () => done(true));
      socket.once('timeout', () => done(false));
      socket.once('error', () => done(false));
    }),
};

/** Allowlisted provider state for this transport: only the generation
 *  fingerprint `reconcileFrp` uses for crash-recovery/foreign-file checks. */
export function validateData(data: unknown): void {
  if (typeof data !== 'object' || data === null) {
    throw new Error('frp transport data must be an object');
  }
  const obj = data as Record<string, unknown>;
  const keys = Object.keys(obj);
  if (keys.some((k) => k !== 'generation')) {
    throw new Error(
      `frp transport data has unknown field(s): ${keys.filter((k) => k !== 'generation').join(', ')}`,
    );
  }
  if (obj.generation !== undefined && typeof obj.generation !== 'string') {
    throw new Error('frp transport data.generation must be a string');
  }
}

