import { existsSync, realpathSync } from 'node:fs';
import { exec } from '@bakers-build/core';
import type { Thread } from '../plugins/remote.js';
import type { BbWorkspace, EnsuredWorkspace } from '../plugins/workspace.js';
import { ensureBaseBranch } from './base-branch.js';

export interface ThreadWorktreeHost {
  checkoutRoot: string;
  workspace: BbWorkspace;
  /** Directories in a workspace that harnesses write for themselves. */
  transcriptDirs: string[];
  logger: { warn(obj: object, msg: string): void };
}

const git = (cwd: string, ...args: string[]) =>
  exec('git', ['-C', cwd, ...args]).then((out) => out.trim());

/** The commit `ref` names, or undefined. */
const commitOf = (root: string, ref: string) =>
  git(root, 'rev-parse', '--verify', '--quiet', `${ref}^{commit}`).catch(
    () => undefined,
  );

/** The branch a thread's worktree starts from. */
export function threadBase(thread: Thread): string {
  const base = thread.ticket ? thread.ticket.branchName : thread.defaultBranch;
  if (!base)
    throw new Error(
      thread.ticket
        ? `ticket ${thread.ticket.identifier} has no branch to start from`
        : 'the project has no default branch to start from',
    );
  return base;
}

/**
 * A new worktree on the thread's new branch. Unlike a ticket's, it is never
 * reused and never falls back to another base: whatever is in the way ends the thread.
 */
export async function createThreadWorktree(
  host: ThreadWorktreeHost,
  thread: Thread & { branchName: string },
): Promise<EnsuredWorkspace> {
  const { checkoutRoot, workspace, logger } = host;
  const { branchName: branch, ticket } = thread;
  const base = threadBase(thread);
  if (await commitOf(checkoutRoot, `refs/heads/${branch}`))
    throw new Error(`the branch ${branch} exists already`);
  // A ticket that never ran has no branch on origin yet: it starts at the ticket's base.
  await ensureBaseBranch(
    checkoutRoot,
    {
      baseBranch: base,
      ...(ticket?.baseBranch
        ? { parent: { branchName: base, baseBranch: ticket.baseBranch } }
        : {}),
    },
    logger,
  );
  await git(
    checkoutRoot,
    'fetch',
    '--quiet',
    'origin',
    `+refs/heads/${base}:refs/remotes/origin/${base}`,
  ).catch(() => undefined);
  // The workspace would start at the checkout's HEAD instead.
  if (!(await commitOf(checkoutRoot, `refs/remotes/origin/${base}`)))
    throw new Error(`the base branch ${base} is not available from origin`);
  let ws: EnsuredWorkspace;
  try {
    ws = await workspace.ensure(thread.uuid, branch, `origin/${base}`, {
      clone: false,
    });
  } catch (err) {
    const kept = await removeThreadWorktree(host, branch);
    throw new Error(
      `the worktree could not be created: ${(err as Error).message}${kept ? `; what exists of it stays: ${kept}` : ''}`,
    );
  }
  if (!ws.created || ws.path === checkoutRoot)
    throw new Error(`the workspace gave no new worktree, but ${ws.path}`);
  return ws;
}

/**
 * Removes a thread's worktree and branch when nothing in them could be lost:
 * no uncommitted or untracked file, and every commit is on the remote now.
 * Returns why they stay otherwise, also when that could not be checked.
 */
export async function removeThreadWorktree(
  { checkoutRoot, workspace, transcriptDirs }: ThreadWorktreeHost,
  branch: string,
  recorded?: string,
): Promise<string | undefined> {
  try {
    const path = recorded || (await worktreeOf(checkoutRoot, branch));
    const tips = [await commitOf(checkoutRoot, `refs/heads/${branch}`)];
    if (path && existsSync(path)) {
      // Without its own `.git`, Git would answer for the checkout around it.
      const top = await git(path, 'rev-parse', '--show-toplevel');
      if (
        realpathSync(top) !== realpathSync(path) ||
        realpathSync(path) === realpathSync(checkoutRoot)
      )
        return `${path} is not a worktree of its own.`;
      const changes = await git(
        path,
        'status',
        '--porcelain',
        '--untracked-files=all',
        '--ignore-submodules=none',
        '--',
        '.',
        ...transcriptDirs.map((dir) => `:(exclude)${dir}`),
      );
      if (changes) return 'It has uncommitted or untracked files.';
      tips.push(await git(path, 'rev-parse', 'HEAD'));
    }
    if (!(await onRemote(checkoutRoot, tips)))
      return 'It has commits that are not on the remote.';
    if (path) {
      const outcome = await workspace.remove(branch, path);
      if (outcome === 'unverified' || existsSync(path))
        return 'It could not be removed.';
    }
    // Refused while it is checked out elsewhere; then it is someone's branch now.
    if (tips[0])
      await git(checkoutRoot, 'branch', '-D', branch).catch(() => undefined);
    return undefined;
  } catch (err) {
    return `It could not be checked or removed: ${(err as Error).message}`;
  }
}

/** Where `branch` is checked out, for a start that ended before its path was recorded. */
async function worktreeOf(
  root: string,
  branch: string,
): Promise<string | undefined> {
  const list = await git(root, 'worktree', 'list', '--porcelain');
  return list
    .split('\n\n')
    .find((entry) => entry.split('\n').includes(`branch refs/heads/${branch}`))
    ?.match(/^worktree (.+)$/m)?.[1];
}

/** Whether a branch the remote has right now contains each commit. */
async function onRemote(
  root: string,
  tips: (string | undefined)[],
): Promise<boolean> {
  await git(root, 'fetch', '--quiet', 'origin');
  // A tracking ref outlives its deleted branch, so only what the remote lists counts.
  const heads = new Set(
    (await git(root, 'ls-remote', '--heads', 'origin'))
      .split('\n')
      .map((line) => line.split('\t')[0]),
  );
  for (const tip of new Set(tips)) {
    if (!tip || heads.has(tip)) continue;
    const containing = await git(
      root,
      'for-each-ref',
      '--contains',
      tip,
      '--format=%(objectname)',
      'refs/remotes/origin',
    );
    if (!containing.split('\n').some((sha) => heads.has(sha))) return false;
  }
  return true;
}
