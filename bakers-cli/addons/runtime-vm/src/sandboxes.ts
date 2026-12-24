import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { existsSync, readdirSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import type { VmBackend } from './backend.js';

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

/** Whether `name` runs: the next command in a stopped one would start it. */
export const isRunning = async (list: VmBackend['list'], name: string) =>
  (await list()).some((vm) => vm.running && vm.name === name);

/** How long a command let in may take until its own process shows. */
const START_MS = 10_000;
const commandFile = (cachePath: string, name: string) =>
  join(cachePath, `${name}.command`);

/** Notes that a command is let into `name` now. */
export const markCommand = (cachePath: string, name: string) =>
  writeFileSync(commandFile(cachePath, name), String(Date.now()), {
    mode: 0o600,
  });

/** Whether a command was let into `name` just now, by any runner of the host. */
export const commandStarts = (cachePath: string, name: string) => {
  const file = commandFile(cachePath, name);
  return (
    existsSync(file) &&
    Date.now() - Number(readFileSync(file, 'utf8')) < START_MS
  );
};

/** The main clone holding the config, linked worktrees included (as core's deriveCheckoutRoot); undefined outside Git (the warm-up then stays off). */
export const projectRootOf = (configPath: string) => {
  try {
    return dirname(
      execFileSync(
        'git',
        [
          '-C',
          dirname(configPath),
          'rev-parse',
          '--path-format=absolute',
          '--git-common-dir',
        ],
        { stdio: 'pipe', encoding: 'utf8' },
      ).trim(),
    );
  } catch {
    return undefined;
  }
};
