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

// The working directory, then one argument per line; nothing for a process that is gone. An argument with a
// line break is left out: an agent's prompt may name any service, and must not get its port shared.
const PROCESS_SCRIPT = `cwd=$(readlink "/proc/$1/cwd") || exit 0
printf '%s\\n' "$cwd"
tr '\\n\\000' '\\001\\n' < "/proc/$1/cmdline" | sed "/$(printf '\\001')/d"`;

// Node, as every runtime image and every runner has it; a redirect is no answer, a timeout is no result.
const PROBE_SCRIPT = `const [url, ms] = process.argv.slice(1);
fetch(url, { redirect: 'manual', signal: AbortSignal.timeout(Number(ms)) })
  .then(async (r) => r.status >= 300 && r.status < 400 ? null : { ok: r.ok, status: r.status, body: await r.text() })
  .catch((e) => e.name === 'TimeoutError' ? process.exit(124) : null)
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
      // Not "gone": reap would drop a live tunnel.
      if (!ok) throw new Error(`process ${pid} could not be looked up`);
      const [cwd = '', ...args] = stdout.split('\n');
      if (!cwd) return null;
      return {
        path: cwd.replace(/ \(deleted\)$/, ''),
        deleted: cwd.endsWith(' (deleted)'),
        cmdline: args.join(' ').trim(),
      };
    },
    probe: async (url, { timeoutMs }) => {
      // From `/`: a version manager may pick a broken `node` inside the worktree.
      const { stdout, ok, exitCode } = await exec(
        'node',
        ['-e', PROBE_SCRIPT, url, String(timeoutMs)],
        '/',
      );
      if (exitCode === 124)
        throw new DOMException(`${url} did not answer in time`, 'TimeoutError');
      if (!ok) throw new Error('`node` could not run the HTTP check');
      return JSON.parse(stdout) as Awaited<ReturnType<HttpProbe>>;
    },
    readFile: async (path) => {
      const { stdout, ok } = await exec('cat', ['--', path]);
      return ok ? stdout : null;
    },
  };
}
