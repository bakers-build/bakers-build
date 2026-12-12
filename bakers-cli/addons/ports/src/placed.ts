// Claimer discovery placed where the worktree's services run: the claimers'
// `docker`/`ddev` calls and file reads go through the conductor's placed run
// (`request.run`, placement key `ports`), so a sandboxed worktree is
// discovered inside its sandbox and a host worktree on the host, by one path.
// Host listeners (`ss`, `/proc`) stay on the host.

import type { ToolRequest } from '@bakers-build/conductor/contract';
import type { ClaimerDeps } from './claims.js';

export type PlacedRun = NonNullable<ToolRequest['run']>;

/** What `nodeDeps` allowed a discovery command to print (`maxBuffer`). */
const MAX_BYTES = 8 * 1024 * 1024;
const TIMEOUT_MS = 30_000;

export function placedClaimerDeps(
  run: PlacedRun,
  worktree: string,
): ClaimerDeps {
  return {
    run: async (cmd, args, cwd) => {
      // argv travels as "$@"; stderr, the runtime wrapper's too, stays out of the output a claimer parses.
      const { exitCode, output } = await run('cd "$1" && shift && exec "$@"', {
        args: [cwd ?? worktree, cmd, ...args],
        maxBytes: MAX_BYTES,
        timeoutMs: TIMEOUT_MS,
        stdoutOnly: true,
      });
      return { stdout: output, ok: exitCode === 0, exitCode };
    },
    readFile: async (path) => {
      const { exitCode, output } = await run('cat -- "$1"', {
        args: [path],
        maxBytes: MAX_BYTES,
        timeoutMs: TIMEOUT_MS,
        stdoutOnly: true,
      });
      return exitCode === 0 ? output : null;
    },
  };
}
