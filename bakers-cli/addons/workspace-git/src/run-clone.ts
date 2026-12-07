import { execFileSync } from 'node:child_process';
import { existsSync, rmSync } from 'node:fs';
import { join } from 'node:path';
import type { WorktreeTeardown } from '@bakers-build/conductor/contract';
import {
  createRunClone,
  loadRunClone,
  type RunClone,
  type RunCloneOptions,
  registerRunCloneWorktree,
  removeRunClone,
  type SetAside,
  saveRunClone,
  setAsideChanges,
  transferIsolatedCommit,
} from '@bakers-build/core';
import { restoreWritable } from './fs.js';

/**
 * {@link createRunClone}, once more after restoring owner-write when the first
 * refresh fails: a site may have hardened directories it must rewrite.
 */
export function ensureRunClone(options: RunCloneOptions): RunClone {
  try {
    return createRunClone(options);
  } catch (err) {
    if (!existsSync(options.workspace)) throw err;
    restoreWritable(options.workspace);
    return createRunClone(options);
  }
}

/** `origin/<branch>` → `<branch>`: the ref a run clone carries as its target. */
export const targetOf = (baseRef: string | undefined) =>
  baseRef?.replace(/^origin\//, '');

/**
 * Remove a run clone's directory and Git directory. `undefined` when
 * `worktreePath` is no run clone, so the caller tears down a linked worktree.
 */
export function removeRunCloneWorkspace(
  worktreePath: string | undefined,
): WorktreeTeardown | undefined {
  if (!worktreePath || !loadRunClone(worktreePath)) return undefined;
  restoreWritable(worktreePath);
  rmSync(worktreePath, { recursive: true, force: true });
  if (existsSync(worktreePath)) return 'unverified';
  removeRunClone(worktreePath);
  return 'removed';
}

/**
 * Leave a run clone for a run that does not isolate: bring its commits to the
 * ticket branch, set its uncommitted work aside in the conductor cache, then
 * remove the clone so the caller adds a linked worktree at the same path.
 * Returns what was set aside; `undefined` when nothing was, or `workspace` is no clone.
 */
export function leaveRunClone(workspace: string): SetAside | undefined {
  const record = loadRunClone(workspace);
  if (!record) return undefined;
  const tip = transferIsolatedCommit(record);
  saveRunClone({ ...record, expected: tip });
  // Registered, host Git reads the work tree with the host's overrides, never the run's config.
  registerRunCloneWorktree({ ...record, expected: tip });
  const gitArgs = ['--git-dir', join(workspace, '.git')];
  // The run wrote these files in the sandbox: they never go back into a host work tree.
  const setAside = setAsideChanges(
    workspace,
    gitArgs,
    record.gitDir,
    () =>
      !existsSync(workspace) ||
      !loadRunClone(workspace) ||
      !execFileSync('git', [...gitArgs, 'status', '--porcelain'], {
        cwd: workspace,
        encoding: 'utf8',
        stdio: ['ignore', 'pipe', 'pipe'],
      }).trim(),
  );
  const kept = setAside
    ? `; its uncommitted work is kept in ${setAside.dir}`
    : '';
  let removed: WorktreeTeardown | undefined;
  try {
    removed = removeRunCloneWorkspace(workspace);
  } catch (err) {
    throw new Error(
      `run clone: ${workspace} could not be removed (${(err as Error).message})${kept}`,
    );
  }
  if (removed !== 'removed')
    throw new Error(`run clone: ${workspace} could not be removed${kept}`);
  return setAside;
}
