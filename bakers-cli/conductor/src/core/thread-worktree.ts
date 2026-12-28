import { execFile } from 'node:child_process';
import { existsSync, realpathSync } from 'node:fs';
import { join, resolve } from 'node:path';
import { promisify } from 'node:util';
import { exec } from '@bakers-build/core';
import type { KeptWorktree, Thread } from '../plugins/remote.js';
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
 * `onKept` learns what a creation that failed halfway leaves behind.
 */
export async function createThreadWorktree(
  host: ThreadWorktreeHost,
  thread: Thread & { branchName: string },
  onKept: (kept: KeptWorktree | undefined) => void,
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
  // The last known base may be outdated, so an unreachable origin ends the thread too.
  await git(
    checkoutRoot,
    'fetch',
    '--quiet',
    'origin',
    `+refs/heads/${base}:refs/remotes/origin/${base}`,
  ).catch((err: Error) => {
    throw new Error(
      `the base branch ${base} could not be fetched from origin: ${err.message}`,
    );
  });
  let ws: EnsuredWorkspace;
  try {
    ws = await workspace.ensure(thread.uuid, branch, `origin/${base}`, {
      clone: false,
    });
  } catch (err) {
    onKept(await removeThreadWorktree(host, branch));
    throw new Error(
      `the worktree could not be created: ${(err as Error).message}`,
    );
  }
  if (!ws.created || ws.path === checkoutRoot)
    throw new Error(`the workspace gave no new worktree, but ${ws.path}`);
  return ws;
}

/**
 * Removes a thread's worktree and branch when nothing in them could be lost:
 * no uncommitted or untracked file, no unfinished rebase or merge, no repository
 * inside it, and every commit that was made in it is on the remote now.
 * Returns where and why they stay otherwise, also when that could not be checked.
 */
export async function removeThreadWorktree(
  { checkoutRoot, workspace, transcriptDirs }: ThreadWorktreeHost,
  branch: string,
  recorded?: string,
): Promise<KeptWorktree | undefined> {
  let path = recorded;
  const keep = (reason: string) => ({ ...(path ? { path } : {}), reason });
  try {
    if (!path || !existsSync(path)) {
      const found = await worktreeOf(checkoutRoot, branch);
      if (
        path &&
        found &&
        existsSync(found) &&
        realpathSync(found) !== realpathSync(checkoutRoot)
      ) {
        path = found;
        return keep('It was moved, so it is left to whoever moved it.');
      }
      path ||= found;
    }
    const tip = await commitOf(checkoutRoot, `refs/heads/${branch}`);
    const tips = tip ? [tip] : [];
    if (path && existsSync(path)) {
      // Without its own `.git`, Git would answer for the checkout around it.
      const top = await git(path, 'rev-parse', '--show-toplevel');
      if (
        realpathSync(top) !== realpathSync(path) ||
        realpathSync(path) === realpathSync(checkoutRoot)
      )
        return keep(`${path} is not a worktree of its own.`);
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
      if (changes) return keep('It has uncommitted or untracked files.');
      const hidden = await hiddenWork(path);
      if (hidden) return keep(hidden);
      // Every commit it stood on: one made on no branch is in no other place.
      const stoodOn = await git(path, 'reflog', 'show', '--format=%H', 'HEAD');
      if (!stoodOn) throw new Error('Git keeps no history of its commits');
      tips.push(await git(path, 'rev-parse', 'HEAD'), ...stoodOn.split('\n'));
    }
    if (!(await onRemote(checkoutRoot, tips)))
      return keep(
        'It has commits that are not on the remote. An amended or dropped commit counts too.',
      );
    if (path) {
      const outcome = await workspace.remove(branch, path);
      if (outcome === 'unverified' || existsSync(path))
        return keep('It could not be removed.');
    }
    // Refused while it is checked out elsewhere; then it is someone's branch now.
    if (tip)
      await git(checkoutRoot, 'branch', '-D', branch).catch(() => undefined);
    return undefined;
  } catch (err) {
    return keep(
      `It could not be checked or removed: ${(err as Error).message}`,
    );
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
async function onRemote(root: string, tips: string[]): Promise<boolean> {
  await git(root, 'fetch', '--quiet', 'origin');
  // A tracking ref outlives its deleted branch, so only what the remote lists counts.
  const heads = new Set(
    (await git(root, 'ls-remote', '--heads', 'origin'))
      .split('\n')
      .map((line) => line.split('\t')[0]),
  );
  // Without `--ignore-missing` a head that was not fetched would be an error.
  const missing = await exec(
    'git',
    ['-C', root, 'rev-list', '--ignore-missing', '--max-count=1', '--stdin'],
    { input: [...tips, ...[...heads].map((sha) => `^${sha}`)].join('\n') },
  );
  return !missing.trim();
}

/** What `git status` does not show and a removal would delete. */
async function hiddenWork(path: string): Promise<string | undefined> {
  const { stdout } = await promisify(execFile)(
    'git',
    ['-C', path, 'ls-files', '-v', '--stage', '-z'],
    // One line per file of the project.
    { maxBuffer: Number.POSITIVE_INFINITY },
  );
  const files = stdout.split('\0').map((line) => ({
    tag: line.charAt(0),
    link: line.startsWith('160000', 2),
    path: join(path, line.slice(line.indexOf('\t') + 1)),
  }));
  const inGitDir = async (name: string) =>
    existsSync(resolve(path, await git(path, 'rev-parse', '--git-path', name)));
  // With `--autostash` only these name the changes that Git set aside.
  for (const name of ['rebase-merge', 'rebase-apply', 'MERGE_AUTOSTASH'])
    if (await inGitDir(name))
      return 'It has an unfinished rebase or merge, which may have set changes aside.';
  // A submodule's repository is deleted with the worktree, also one that is no longer checked out.
  if (
    (await inGitDir('modules')) ||
    files.some((file) => file.link && existsSync(join(file.path, '.git')))
  )
    return 'It has a submodule or another repository of its own in it, whose commits are not checked.';
  // `skip-worktree` is S, `assume-unchanged` is lower case.
  if (files.some(({ tag, path }) => /[Sa-z]/.test(tag) && existsSync(path)))
    return 'It has files that Git was told not to check for changes.';
  return undefined;
}
