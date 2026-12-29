import { execFileSync } from 'node:child_process';
import { existsSync, rmSync } from 'node:fs';
import { join } from 'node:path';
import type { WorktreeTeardown } from '@bakers-build/conductor/contract';
import {
  backupRunClone,
  type ConductorLogger,
  createRunClone,
  loadRunClone,
  RewrittenCommitsError,
  type RunClone,
  type RunCloneOptions,
  registerRunCloneWorktree,
  removeRunClone,
  restoreWritable,
  runCloneTip,
  saveRunClone,
  setAsideChanges,
  transferIsolatedCommit,
} from '@bakers-build/core';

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
 * Bring the clone's commits to the ticket branch; rewritten ones, which no lease
 * allows to replace it, to a backup branch instead. Returns the run's tip.
 */
function keepCommits(
  record: RunClone,
  identifier: string,
  logger?: ConductorLogger,
): string {
  const { workspace: path, branch, gitDir } = record;
  try {
    const tip = runCloneTip(record);
    try {
      saveRunClone({
        ...record,
        expected: transferIsolatedCommit(record, tip),
      });
    } catch (err) {
      if (!(err instanceof RewrittenCommitsError)) throw err;
      const backups = backupRunClone(record, identifier);
      logger?.warn(
        { path, branch, tip, backups },
        `run clone: the run rewrote commits of ${branch}, which stays as it is; the rewritten commits are on ${backups.join(', ') || 'a remote or an earlier backup branch'}`,
      );
    }
    return tip;
  } catch (err) {
    throw new Error(
      `run clone: the commits in ${path} could not be brought to ${branch} (${(err as Error).message}); nothing was removed, they are in ${gitDir}. Fix the cause and dispatch again, or dispatch on an isolating runtime, which starts without them and sets that directory aside`,
    );
  }
}

/**
 * Leave a run clone for a run that does not isolate: keep its commits on the
 * ticket branch or a backup branch, set its uncommitted work aside in the
 * conductor cache, then remove the clone so the caller adds a linked worktree
 * at the same path. Logs what went elsewhere. No-op when `workspace` is no clone.
 */
export function leaveRunClone(
  workspace: string,
  identifier: string,
  logger?: ConductorLogger,
): void {
  const record = loadRunClone(workspace);
  if (!record) return;
  const tip = keepCommits(record, identifier, logger);
  // Registered, host Git reads the work tree with the host's overrides, never the run's config.
  registerRunCloneWorktree(record);
  const gitArgs = ['--git-dir', join(workspace, '.git')];
  // Compared with the run's tip: its committed work is no uncommitted change.
  for (const args of [
    ['update-ref', '--no-deref', 'HEAD', tip],
    ['read-tree', 'HEAD'],
  ])
    execFileSync('git', [...gitArgs, ...args], {
      cwd: workspace,
      stdio: ['ignore', 'pipe', 'pipe'],
    });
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
  if (setAside)
    logger?.warn(
      { path: workspace, setAside: setAside.dir, files: setAside.paths },
      'run clone: uncommitted work set aside',
    );
}
