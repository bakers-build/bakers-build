// BB-475 — the real seams behind discovery and transport, for the CLI.
//
// The I/O edge of the package: the `defaultSpawn` half of the conductor-host
// pattern. Everything here is substituted in tests; nothing here is unit-tested,
// exactly as `createConductorProcessHost`'s defaults are not — the seams exist so
// the LOGIC above them can be. `reap` and `discoverHostPorts` above carry the
// behaviour; this file only wires them to `child_process` and `/proc`.

import { execFile as execFileCallback } from 'node:child_process';
import { existsSync, readlinkSync } from 'node:fs';
import { readFile, readlink, stat } from 'node:fs/promises';
import { promisify } from 'node:util';
import { type ProcessIdentity, processIdentity } from '@bakers-build/core';
import type { HostDiscoveryDeps } from './discovery.js';
import { nodeLockDeps } from './lock.js';
import { readTunnelState, type StateDeps } from './state.js';
import { nodeTunnelStateDeps } from './tunnel-state.js';

// `execFile`, never `exec`: no shell, so a value that ends up in an argument —
// notably a tunnel `target` derived from a DISCOVERED service address — cannot
// be interpreted as a shell metacharacter. The argv array is the whole point.
const execFile = promisify(execFileCallback);

// G: a paused/hung container must not hang `list`/`reap` (which holds the
// machine lock) forever — `docker exec`/`inspect`/`ps` all get a bounded
// deadline; a timeout is reported as a failed probe (surfaced as a
// diagnostic upstream), never left to hang.
const EXEC_TIMEOUT_MS = 5_000;

/** The filesystem seams for the state file. */
export const nodeStateDeps: StateDeps = {
  readFile: async (path) => {
    try {
      return await readFile(path, 'utf8');
    } catch {
      return null;
    }
  },
};

/** A process's working directory and command line, for the cloudflared scan. */
async function processInfo(
  pid: number,
): ReturnType<HostDiscoveryDeps['processInfo']> {
  try {
    const link = await readlink(`/proc/${pid}/cwd`);
    // The kernel appends ` (deleted)` to the symlink TARGET when the working
    // directory has been removed — the orphan signal (spec C3). `stat` on the
    // magic link resolves the CURRENT directory, so it throws ENOENT for a
    // reaped worktree; the two agree, and the stat is the reliable one.
    const cmdlineRaw = await readFile(`/proc/${pid}/cmdline`, 'utf8').catch(
      () => '',
    );
    const cmdline = cmdlineRaw.replace(/\0/g, ' ').trim();
    const deleted =
      link.endsWith(' (deleted)') ||
      !(await stat(`/proc/${pid}/cwd`)
        .then(() => true)
        .catch(() => false));
    return {
      path: link.replace(/ \(deleted\)$/, ''),
      deleted,
      cmdline,
    };
  } catch {
    return null;
  }
}

/** Whether a process's working directory was removed; `undefined` when the
 *  process is gone or unreadable. */
export function cwdDeleted(pid: number): boolean | undefined {
  try {
    return (
      readlinkSync(`/proc/${pid}/cwd`).endsWith(' (deleted)') ||
      !existsSync(`/proc/${pid}/cwd`)
    );
  } catch {
    return undefined;
  }
}

/** A running `cloudflared` as listed, with what identifies it later. */
export interface CloudflaredProcess {
  readonly pid: number;
  readonly cwd: string;
  readonly deleted: boolean;
  readonly cmdline: string;
  readonly identity: ProcessIdentity;
}

/**
 * BB-681 Task 4 — a process whose cmdline carries ANY pluggable-transport
 * package's own ownership marker: `addon-ports-cloudflare-quick`'s private
 * per-route `--config <BAKERS_HOME>/ports/quick/<hash>/gen-<n>/config.yaml`,
 * or a Named Cloudflare connector's `tunnel run` invocation. This generic
 * legacy-reap scan predates per-route managed processes (BB-676) and its
 * only signal for "legacy" is `cmdline.includes('--url')` (see
 * `index.ts`'s reap handler) — which the new Quick package's OWN managed
 * processes also match, since they use the same `--url` flag. Without this
 * guard, generic reap would treat every quick-tunnel package process as an
 * orphan it's free to kill; the quick package owns its OWN revalidated
 * reap (`reconcileQuick`'s `desired: 'absent'` path) and this generic scan
 * must never duplicate or race it.
 */
export function isPluggableTransportManaged(cmdline: string): boolean {
  if (/\/ports\/quick\//.test(cmdline)) return true; // addon-ports-cloudflare-quick
  if (/\btunnel\s+run\b/.test(cmdline)) return true; // Named Cloudflare connector
  return false;
}

/**
 * BB-676 Task 4 — scans the process table for `cloudflared`, keeping
 * `cmdline` so a caller can tell a legacy `tunnel --url …` quick-tunnel
 * (reap's cleanup target) apart from the machine's named `tunnel run`
 * connector, which reap must never touch (plan review focus 4). BB-681
 * Task 4: also excludes anything `isPluggableTransportManaged` recognizes —
 * a pluggable transport's own managed process, never generic reap's to kill.
 */
export async function listCloudflaredProcesses(): Promise<
  CloudflaredProcess[]
> {
  const { stdout } = await execFile('ps', ['-eo', 'pid,comm'], {
    timeout: EXEC_TIMEOUT_MS,
  }).catch(() => ({
    stdout: '',
  }));
  const processes: CloudflaredProcess[] = [];
  for (const line of stdout.split('\n')) {
    if (!/cloudflared/.test(line)) continue;
    const pid = Number(line.trim().split(/\s+/)[0]);
    if (!Number.isInteger(pid) || pid <= 0) continue;
    const info = await processInfo(pid);
    if (!info || isPluggableTransportManaged(info.cmdline)) continue;
    let identity: ProcessIdentity | undefined;
    try {
      identity = processIdentity(pid);
    } catch {
      // Unreadable: never ours to stop.
    }
    if (identity)
      processes.push({
        pid,
        cwd: info.path,
        deleted: info.deleted,
        cmdline: info.cmdline,
        identity,
      });
  }
  return processes;
}

/**
 * AC6 — read a worktree's OLD pre-BB-676 per-port quick-tunnel state
 * (`.bakers/ports-tunnels.json`, written by the `transport.ts`/`state.ts` path
 * this feature replaced) purely as migration evidence: a legacy-process
 * candidate whose pid appears here is additional corroboration reap may use,
 * never a replacement for the existing argv/owner/cwd checks. Never written
 * or removed by this addon. Absent or malformed reads as "no evidence", not
 * an error — a half-written or already-cleaned-up legacy file must not block
 * reap.
 */
export async function readLegacyTunnelPids(
  worktree: string,
): Promise<ReadonlySet<number>> {
  const state = await readTunnelState(worktree, nodeStateDeps);
  return new Set(state.tunnels.map((t) => t.pid));
}

/** BB-681 Task 2 — everything `bringUpTunnel`/`takeDownTunnel`/`reapTunnels`
 *  need: state + lock I/O only. Provider I/O (e.g. Cloudflare's REST API)
 *  lives inside the configured transport package instead. */
export const nodeTunnelOpsDeps = {
  ...nodeTunnelStateDeps,
  ...nodeLockDeps,
};
