import { createHash } from 'node:crypto';
import { existsSync, readdirSync, readFileSync } from 'node:fs';
import { join, resolve } from 'node:path';
import type { VmBackend } from './backend.js';
import { holdSlot } from './slots.js';

const shortHash = (text: string) =>
  createHash('sha256').update(text).digest('hex').slice(0, 8);

/** One host can serve several conductors: names carry this conductor's scope. */
export const sandboxPrefix = (cachePath: string) =>
  `bb-${shortHash(resolve(cachePath))}-`;

/** The sandbox recorded for `worktreePath` (its state file), if any. */
export function sandboxFor(
  cachePath: string,
  worktreePath: string,
): string | undefined {
  const prefix = sandboxPrefix(cachePath);
  if (!existsSync(cachePath)) return undefined;
  for (const file of readdirSync(cachePath)) {
    if (!file.startsWith(prefix) || !file.endsWith('.json')) continue;
    try {
      const state = JSON.parse(readFileSync(join(cachePath, file), 'utf8'));
      if (state.worktreePath === worktreePath && typeof state.name === 'string')
        return state.name;
    } catch {
      // A half-written record names no sandbox.
    }
  }
  return undefined;
}

/**
 * Whether `name` runs. If so, no claim stops it before the next command in it, which would start it
 * again outside `maxSandboxes`; with a runner's `pid`, until its release.
 */
export const holdRunning = (
  cachePath: string,
  list: VmBackend['list'],
  name: string,
  pid?: number,
) =>
  holdSlot(cachePath, name, {
    runs: async () =>
      (await list()).some((vm) => vm.running && vm.name === name),
    pid,
    now: Date.now,
  });
