// BB-681 review R4 (I2 remainder / R4-M1): `listOwnedProcesses`'s real
// `/proc` wiring must not adopt (or kill) a process just because its argv
// happens to carry the route's `--config <dir>/…` marker — that string is
// spoofable by any process. It must also match our own uid and an
// executable that is actually `cloudflared`.
import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { createNodeDeps } from '../src/index.js';

describe('listOwnedProcesses ownership filtering (real /proc)', () => {
  let dir: string;
  let child: ReturnType<typeof spawn> | undefined;

  afterEach(async () => {
    if (child?.pid) {
      try {
        process.kill(child.pid, 'SIGKILL');
      } catch {
        // already gone
      }
    }
    if (dir) await rm(dir, { recursive: true, force: true });
  });

  it('does not adopt a non-cloudflared process carrying the --config marker', async () => {
    dir = await mkdtemp(join(tmpdir(), 'bakers-quick-ownership-'));
    // A real, long-lived, non-cloudflared process whose argv contains this
    // route's exact marker — the spoofing scenario R4 flags.
    child = spawn(
      process.execPath,
      ['-e', 'setTimeout(() => {}, 30000)', '--config', `${dir}/gen-1`],
      { stdio: 'ignore' },
    );
    await new Promise((resolve) => setTimeout(resolve, 150));

    const deps = createNodeDeps();
    const owned = await deps.listOwnedProcesses(dir);

    expect(owned).toEqual([]);
  });
});

describe('stop (real process)', () => {
  let child: ReturnType<typeof spawn> | undefined;

  afterEach(() => {
    vi.restoreAllMocks();
    child?.kill('SIGKILL');
  });

  it('only asks a process that ignores SIGTERM to end, and an abort ends the wait', async () => {
    child = spawn(
      process.execPath,
      [
        '-e',
        "process.on('SIGTERM', () => {}); console.log('ready'); setInterval(() => {}, 1000)",
      ],
      { stdio: ['ignore', 'pipe', 'ignore'] },
    );
    if (!child.stdout) throw new Error('no stdout');
    await once(child.stdout, 'data');
    const pid = child.pid as number;
    const deps = createNodeDeps();
    const identity = await deps.getProcessIdentity(pid);
    if (!identity) throw new Error('child has no identity');
    const kill = vi.spyOn(process, 'kill');

    // Without the abort this waits out the grace and exceeds the test timeout.
    expect(await deps.stop(identity, AbortSignal.abort())).toBe('running');
    // Each look at the clock is a minute later, so the grace ends at once.
    let now = Date.now();
    vi.spyOn(Date, 'now').mockImplementation(() => (now += 60_000));
    expect(await deps.stop(identity, new AbortController().signal)).toBe(
      'running',
    );

    expect(kill.mock.calls).toEqual([
      [pid, 'SIGTERM'],
      [pid, 'SIGTERM'],
    ]);
    expect(child.exitCode ?? child.signalCode).toBeNull();
  });
});
