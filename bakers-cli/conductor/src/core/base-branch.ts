import { ExecError, exec } from '@bakers-build/core';
import type { Ticket } from '../plugins/remote.js';

/** Whether `origin` has `branch`; undefined when the remote cannot be asked. */
async function onOrigin(
  root: string,
  branch: string,
): Promise<boolean | undefined> {
  try {
    await exec('git', [
      '-C',
      root,
      'ls-remote',
      '--exit-code',
      '--heads',
      'origin',
      `refs/heads/${branch}`,
    ]);
    return true;
  } catch (err) {
    // `--exit-code` exits 2 when the remote answered without a matching ref.
    if (err instanceof ExecError && err.exitCode === 2) return false;
    return undefined;
  }
}

/** What the server starts the branch of every thread worktree with. */
export const THREAD_BRANCH_PREFIX = 'thread/';

/**
 * A ticket created from a thread goes on with the thread's commits. They may
 * exist on origin only, and a branch started from the base would drop them.
 */
export async function pickUpThreadBranch(
  root: string,
  branch: string,
): Promise<void> {
  if (!branch.startsWith(THREAD_BRANCH_PREFIX)) return;
  const git = (...args: string[]) => exec('git', ['-C', root, ...args]);
  const local = await git(
    'rev-parse',
    '--verify',
    '--quiet',
    `refs/heads/${branch}`,
  ).catch(() => undefined);
  if (local) return;
  const found = await onOrigin(root, branch);
  if (found === undefined)
    throw new Error(
      `could not ask origin for the thread's branch '${branch}'; the run stops`,
    );
  if (!found) return;
  await git(
    'fetch',
    '--quiet',
    'origin',
    `+refs/heads/${branch}:refs/remotes/origin/${branch}`,
  );
  await git('branch', '--no-track', branch, `refs/remotes/origin/${branch}`);
}

/**
 * Makes sure the ticket's base branch exists on the checkout root's `origin`
 * before its workspace is built. A missing base that is the parent ticket's
 * branch is pushed from the parent's own base; any other missing base throws,
 * naming the branch. An unreachable remote only warns: the run keeps working offline.
 */
export async function ensureBaseBranch(
  root: string,
  ticket: Pick<Ticket, 'baseBranch' | 'parent'>,
  logger: { warn(obj: object, msg: string): void },
): Promise<void> {
  const base = ticket.baseBranch;
  if (!base) return;
  const found = await onOrigin(root, base);
  if (found) return;
  if (found === undefined) {
    logger.warn(
      { base },
      `could not check base branch '${base}' on origin; continuing`,
    );
    return;
  }
  const from =
    ticket.parent?.branchName === base ? ticket.parent.baseBranch : undefined;
  if (!from)
    throw new Error(
      `base branch '${base}' does not exist on origin and is not the parent ticket's branch; the run stops`,
    );
  if (!(await onOrigin(root, from)))
    throw new Error(
      `base branch '${base}' does not exist on origin, and neither does its parent's base '${from}'; the run stops`,
    );
  try {
    await exec('git', [
      '-C',
      root,
      'fetch',
      '--quiet',
      'origin',
      `+refs/heads/${from}:refs/remotes/origin/${from}`,
    ]);
    await exec('git', [
      '-C',
      root,
      'push',
      '--quiet',
      'origin',
      `refs/remotes/origin/${from}:refs/heads/${base}`,
    ]);
  } catch (err) {
    throw new Error(
      `could not create the parent branch '${base}' on origin from '${from}'; the run stops: ${(err as Error).message}`,
    );
  }
}
