// Discovery placed where the worktree's services run: `ss`, `/proc`, the HTTP
// probe and the claimers' `docker`/`ddev` calls and file reads go through the
// conductor's placed run (`request.run`, placement key `ports`), so a worktree
// in a VM is discovered inside it and a host worktree on the host, by one path.

import type { ToolRequest } from '@bakers-build/conductor/contract';
import type { ConfigFileDeps } from './claims.js';
import type { HostDiscoveryDeps } from './discovery.js';
import type { HttpProbe } from './types.js';

export type PlacedRun = NonNullable<ToolRequest['run']>;

/** What one discovery command may print. */
const MAX_BYTES = 8 * 1024 * 1024;
const TIMEOUT_MS = 30_000;

// The working directory, whether it still exists, then one argument per line. An argument with a
// line break is left out: an agent's prompt may name any service, and must not get its port shared.
const PROCESS_SCRIPT = `cwd=$(readlink "/proc/$1/cwd") || exit 1
printf '%s\\n' "$cwd"
[ -d "/proc/$1/cwd/" ] && echo live || echo deleted
tr '\\n\\000' '\\001\\n' < "/proc/$1/cmdline" | sed "/$(printf '\\001')/d"`;

// Node, as every runtime image and every runner has it; a redirect is no answer.
const PROBE_SCRIPT = `const [url, ms] = process.argv.slice(1);
fetch(url, { redirect: 'manual', signal: AbortSignal.timeout(Number(ms)) })
  .then(async (r) => r.status >= 300 && r.status < 400 ? null : { ok: r.ok, status: r.status, body: await r.text() })
  .catch(() => null)
  .then((r) => process.stdout.write(JSON.stringify(r), () => process.exit()));`;

export function placedDeps(
  run: PlacedRun,
  worktree: string,
): HostDiscoveryDeps & ConfigFileDeps & { probe: HttpProbe } {
  const exec = async (cmd: string, args: string[], cwd?: string) => {
    // argv travels as "$@"; stderr, the runtime wrapper's too, stays out of the output that is parsed.
    const { exitCode, output } = await run('cd "$1" && shift && exec "$@"', {
      args: [cwd ?? worktree, cmd, ...args],
      maxBytes: MAX_BYTES,
      timeoutMs: TIMEOUT_MS,
      stdoutOnly: true,
    });
    return { stdout: output, ok: exitCode === 0, exitCode };
  };
  return {
    run: exec,
    processInfo: async (pid) => {
      const { stdout, ok } = await exec('sh', [
        '-c',
        PROCESS_SCRIPT,
        'sh',
        String(pid),
      ]);
      const [cwd = '', state, ...args] = stdout.split('\n');
      if (!ok || !cwd) return null;
      return {
        path: cwd.replace(/ \(deleted\)$/, ''),
        deleted: state !== 'live',
        cmdline: args.join(' ').trim(),
      };
    },
    probe: async (url, { timeoutMs }) => {
      const { stdout, ok } = await exec('node', [
        '-e',
        PROBE_SCRIPT,
        url,
        String(timeoutMs),
      ]);
      if (!ok) return null;
      try {
        return JSON.parse(stdout) as Awaited<ReturnType<HttpProbe>>;
      } catch {
        return null;
      }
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
