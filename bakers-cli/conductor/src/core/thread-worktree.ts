import { execFile } from 'node:child_process';
import { existsSync, lstatSync, realpathSync } from 'node:fs';
import { basename, dirname, join, resolve, sep } from 'node:path';
import { promisify } from 'node:util';
import { exec, loadRunClone } from '@bakers-build/core';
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

/** `path` without symlinks, as Git lists it and an agent in it files its conversation; it may be gone. */
export const realPath = (path: string): string =>
  existsSync(path)
    ? realpathSync(path)
    : join(realPath(dirname(path)), basename(path));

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
 * `onMayExist` hears true once the branch is the thread's own, and
 * false when the workspace gave a worktree that was there already.
 */
export async function createThreadWorktree(
  host: ThreadWorktreeHost,
  thread: Thread & { branchName: string },
  onMayExist: (mayExist: boolean) => void,
): Promise<EnsuredWorkspace> {
  const { checkoutRoot, workspace, logger } = host;
  const { branchName: branch, ticket } = thread;
  const base = threadBase(thread);
  if (await commitOf(checkoutRoot, `refs/heads/${branch}`))
    throw new Error(`the branch ${branch} already exists`);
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
  // Git refuses a branch that appeared meanwhile, and nobody else can make it while
  // the workspace fetches again: what is on it from here on is the thread's own.
  await git(checkoutRoot, 'branch', '--no-track', branch, `origin/${base}`);
  let ws: EnsuredWorkspace;
  onMayExist(true);
  try {
    ws = await workspace.ensure(thread.uuid, branch, `origin/${base}`, {
      clone: false,
    });
  } catch (err) {
    throw new Error(
      `the worktree could not be created: ${(err as Error).message}`,
    );
  }
  if (!ws.created) onMayExist(false);
  if (!ws.created || ws.path === checkoutRoot)
    throw new Error(`the workspace gave no new worktree, but ${ws.path}`);
  return ws;
}

/**
 * The worktree of a resumed thread at the `path` it had: as it was kept, else a
 * new one on the pushed branch. `path` is a real one. `onUse` tells that the thread's end may
 * remove it: for a new one before anything changes, for a kept one once it is open.
 */
export async function restoreThreadWorktree(
  { checkoutRoot, workspace }: ThreadWorktreeHost,
  thread: { uuid: string; branchName: string },
  path: string,
  onUse: () => Promise<void>,
): Promise<EnsuredWorkspace> {
  const { uuid, branchName: branch } = thread;
  const listed = await worktrees(checkoutRoot);
  const holder = listed.find((w) => w.branch === branch && w.path !== path);
  if (holder)
    throw new Error(
      `the branch ${branch} is checked out at ${holder.path}${existsSync(holder.path) ? '' : ', which is gone: if it was not moved, run `git worktree prune`'}`,
    );
  const registered = listed.some((w) => w.path === path);
  const local = `refs/heads/${branch}`;
  const hadBranch = await commitOf(checkoutRoot, local);
  const kept = existsSync(path);
  if (kept) {
    if (!registered || path === checkoutRoot || loadRunClone(path))
      throw new Error(`${path} is not the thread's worktree any more`);
  } else {
    if (registered)
      throw new Error(
        `the worktree ${path} is gone, but Git still knows it: if it was not moved, run \`git worktree prune\``,
      );
    const remote = `refs/remotes/origin/${branch}`;
    await git(
      checkoutRoot,
      'fetch',
      '--quiet',
      'origin',
      `+refs/heads/${branch}:${remote}`,
    ).catch((err: Error) => {
      throw new Error(
        `the branch ${branch} of the removed worktree could not be fetched from origin: ${err.message}`,
      );
    });
    if (
      hadBranch &&
      (await git(checkoutRoot, 'rev-list', '-1', remote, `^${local}`))
    )
      throw new Error(
        `the branch ${branch} on this machine lacks commits that are on origin`,
      );
  }
  if (!kept) await onUse();
  const ws = await workspace.ensure(uuid, branch, `origin/${branch}`, {
    clone: false,
  });
  if (realPath(ws.path) !== path) {
    // Made just now, so nothing is in it; left there, it would hold the branch.
    if (ws.created) {
      await workspace.remove(branch, ws.path).catch(() => undefined);
      if (!hadBranch)
        await git(checkoutRoot, 'branch', '-D', branch).catch(() => undefined);
    }
    throw new Error(
      `the workspace gave ${ws.path} instead of ${path}${ws.created && existsSync(ws.path) ? ', and it could not be removed again' : ''}`,
    );
  }
  if (kept) await onUse();
  return { ...ws, path };
}

/**
 * Removes a thread's worktree and branch when nothing in them could be lost:
 * no uncommitted or untracked file, no unfinished rebase or merge, no other
 * worktree inside it and no repository outside its ignored folders, no lock, and
 * every commit that was made in it is on the remote now.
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
    // Nothing is left to lose, so the remote need not answer.
    if (
      !(path && existsSync(path)) &&
      !(await worktreeOf(checkoutRoot, branch)) &&
      !(await commitOf(checkoutRoot, `refs/heads/${branch}`))
    )
      return undefined;
    // Before the checks, because it takes long: what is saved meanwhile has to be seen below.
    const remote = remoteHeads(checkoutRoot);
    await remote.catch(() => undefined);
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
      if (
        path &&
        !existsSync(path) &&
        (await commitOf(checkoutRoot, `refs/heads/${branch}`))
      )
        return keep('It is no longer there, so its branch was left alone.');
    }
    const tips: string[] = [];
    if (path && existsSync(path)) {
      // Without its own `.git`, Git would answer for the checkout around it.
      const top = await git(path, 'rev-parse', '--show-toplevel');
      if (
        realpathSync(top) !== realpathSync(path) ||
        realpathSync(path) === realpathSync(checkoutRoot)
      )
        return keep(`${path} is not a worktree of its own.`);
      const hidden = await hiddenWork(path);
      if (hidden) return keep(hidden);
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
      tips.push(...(await stoodOn(path)));
    }
    const tip = await commitOf(checkoutRoot, `refs/heads/${branch}`);
    if (tip) tips.push(tip);
    if (!(await reachable(checkoutRoot, tips, await remote)))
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

/**
 * Throws when a run clone in place of the thread's kept worktree would lose
 * work: the clone takes over the files that `git status` shows and the branch,
 * and deletes the rest of what Git knows about the worktree.
 */
export async function assertClonable(
  root: string,
  branch: string,
): Promise<void> {
  // By path, where the clone is made: during a rebase Git lists no branch.
  // shortcut: misses a symlinked `thread` folder, compare real paths if anyone sets one up.
  for (const { path } of await worktrees(root)) {
    if (!path.endsWith(`/${branch}`)) continue;
    // A clone has a directory there.
    if (!lstatSync(join(path, '.git'), { throwIfNoEntry: false })?.isFile())
      continue;
    const reason = await lostInClone(root, branch, path).catch(
      (err: Error) => `It could not be checked: ${err.message}.`,
    );
    if (reason)
      throw new Error(
        `the thread's worktree ${path} cannot move into a sandbox without losing work: ${reason} Save that work and remove the worktree, or run the ticket on the host.`,
      );
  }
}

const STAGED_ONLY = 'It has staged content that differs from the file on disk.';

/** What a run clone in place of the worktree at `path` would lose. */
async function lostInClone(
  root: string,
  branch: string,
  path: string,
): Promise<string | undefined> {
  const hidden = await hiddenWork(path);
  if (hidden) return hidden;
  // Staged, then edited or deleted: the clone copies files from disk only.
  if (/^[MARCT][MDT] /m.test(await git(path, 'status', '--porcelain')))
    return STAGED_ONLY;
  // `git status` does not show it for a file it was told not to check.
  const staged = await git(
    path,
    ...['diff', '--cached', '--name-only', '--diff-filter=d', '-z'],
  );
  if (
    staged
      .split('\0')
      .some((name) => !lstatSync(join(path, name), { throwIfNoEntry: false }))
  )
    return STAGED_ONLY;
  return (await reachable(root, await stoodOn(path), await kept(root, branch)))
    ? undefined
    : 'It has commits that are on no branch.';
}

/** The commits that outlive a worktree on `branch`: every branch, and what `branch` once pointed to. */
async function kept(root: string, branch: string): Promise<string[]> {
  const lists = await Promise.all([
    git(
      root,
      'for-each-ref',
      '--format=%(objectname)',
      'refs/heads',
      'refs/remotes',
    ),
    git(root, 'reflog', 'show', '--format=%H', `refs/heads/${branch}`),
  ]);
  return lists.flatMap((list) => list.split('\n')).filter(Boolean);
}

/** Every commit the worktree stood on: one made on no branch is in no other place. */
async function stoodOn(path: string): Promise<string[]> {
  const history = await git(path, 'reflog', 'show', '--format=%H', 'HEAD');
  if (!history) throw new Error('Git keeps no history of its commits');
  return [await git(path, 'rev-parse', 'HEAD'), ...history.split('\n')];
}

/** The worktree on this machine that has the ticket's branch checked out; the checkout itself is none. */
export async function ticketWorktree(
  root: string,
  branch: string,
): Promise<string | undefined> {
  const path = await worktreeOf(root, branch);
  return path && existsSync(path) && realpathSync(path) !== realpathSync(root)
    ? path
    : undefined;
}

/** Where `branch` is checked out, for a start that ended before its path was recorded. */
async function worktreeOf(
  root: string,
  branch: string,
): Promise<string | undefined> {
  return (await worktrees(root)).find((w) => w.branch === branch)?.path;
}

/** The checkout and every worktree of its repository. */
async function worktrees(root: string) {
  const list = await git(root, 'worktree', 'list', '--porcelain');
  return list.split('\n\n').map((entry) => ({
    path: entry.match(/^worktree (.+)$/m)?.[1] ?? '',
    branch: entry.match(/^branch refs\/heads\/(.+)$/m)?.[1],
  }));
}

/** The commit of each branch the remote has right now, fetched as well. */
async function remoteHeads(root: string): Promise<string[]> {
  await git(root, 'fetch', '--quiet', 'origin');
  // A tracking ref outlives its deleted branch, so only what the remote lists counts.
  const heads = await git(root, 'ls-remote', '--heads', 'origin');
  return heads
    .split('\n')
    .filter(Boolean)
    .map((line) => line.replace(/\t.*/, ''));
}

/** Whether one of `heads` contains each commit. */
async function reachable(
  root: string,
  tips: string[],
  heads: string[],
): Promise<boolean> {
  // Without `--ignore-missing` a head that was not fetched would be an error.
  const missing = await exec(
    'git',
    ['-C', root, 'rev-list', '--ignore-missing', '--max-count=1', '--stdin'],
    { input: [...tips, ...heads.map((sha) => `^${sha}`)].join('\n') },
  );
  return !missing.trim();
}

/** What `git status` does not show and speaks against a removal or a run clone. */
async function hiddenWork(path: string): Promise<string | undefined> {
  const { stdout } = await promisify(execFile)(
    'git',
    ['-C', path, 'ls-files', '-v', '--stage', '-z'],
    // One line per file of the project.
    { maxBuffer: Number.POSITIVE_INFINITY },
  );
  const files = stdout
    .split('\0')
    .filter(Boolean)
    .map((line) => ({
      tag: line.charAt(0),
      link: line.startsWith('160000', 2),
      name: line.slice(line.indexOf('\t') + 1),
    }));
  const inGitDir = async (name: string) =>
    existsSync(resolve(path, await git(path, 'rev-parse', '--git-path', name)));
  if (await inGitDir('locked')) return 'It is locked with `git worktree lock`.';
  // With `--autostash` only these name the changes that Git set aside.
  // `MERGE_AUTOSTASH` is a ref, so not always a file; a squash merge has no `MERGE_HEAD`.
  for (const name of [
    'rebase-merge',
    'rebase-apply',
    'MERGE_AUTOSTASH',
    'MERGE_HEAD',
  ])
    if (await inGitDir(name))
      return 'It has an unfinished rebase or merge, which may have set changes aside.';
  // Also in an ignored folder, where agents put worktrees of their own.
  const below = realpathSync(path) + sep;
  if (
    (await worktrees(path)).some(
      (w) => existsSync(w.path) && realpathSync(w.path).startsWith(below),
    )
  )
    return 'It has another worktree in it, whose files and commits are not checked.';
  const folders = new Set<string>();
  for (const { link, name } of files)
    for (
      let dir = link ? name : dirname(name);
      dir !== '.' && !folders.has(dir);
      dir = dirname(dir)
    )
      folders.add(dir);
  // A submodule's repository is deleted with the worktree, also one that is no longer checked out.
  if (
    (await inGitDir('modules')) ||
    [...folders].some((dir) => existsSync(join(path, dir, '.git')))
  )
    return 'It has a submodule or another repository of its own in it, whose commits are not checked.';
  // `skip-worktree` is S, `assume-unchanged` is lower case.
  if (
    files.some(
      ({ tag, name }) => /[Sa-z]/.test(tag) && existsSync(join(path, name)),
    )
  )
    return 'It has files that Git was told not to check for changes.';
  return undefined;
}
