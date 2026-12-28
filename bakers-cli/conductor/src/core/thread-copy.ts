import { rmSync } from 'node:fs';
import { homedir } from 'node:os';
import { join } from 'node:path';
import {
  createRunClone,
  type RunClone,
  removeRunClone,
  restoreWritable,
} from '@bakers-build/core';

/** Where a thread in an isolating runtime works, and what that runtime calls it in place of a ticket. */
export function threadCopy(threadUuid: string): { id: string; path: string } {
  const cache = process.env.XDG_CACHE_HOME || join(homedir(), '.cache');
  const id = `thread-${threadUuid.slice(0, 8)}`;
  return { id, path: join(cache, 'bakers/threads', id) };
}

/** Copies the checkout's current commit; the checkout gets no branch, worktree entry or other trace of it. */
export function createThreadCopy(
  checkoutRoot: string,
  threadUuid: string,
): RunClone {
  const { id, path } = threadCopy(threadUuid);
  // An old copy would be refreshed, which brings its commits to the checkout.
  removeThreadCopy(threadUuid);
  try {
    return createRunClone({
      parent: checkoutRoot,
      workspace: path,
      branch: id,
      commit: 'HEAD',
    });
  } catch (err) {
    removeThreadCopy(threadUuid);
    throw err;
  }
}

/** The record goes last: with it a retry still finds the runtime. */
export function removeThreadCopy(threadUuid: string): void {
  const { path } = threadCopy(threadUuid);
  restoreWritable(path);
  rmSync(path, { recursive: true, force: true });
  removeRunClone(path);
}
