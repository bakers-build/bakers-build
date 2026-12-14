import type { SandboxPreflight } from '@bakers-build/conductor/contract';
import { exec } from '@bakers-build/core';

/** Runs `herdr <args>` and returns stdout; throws on a non-zero exit. */
export type HerdrRun = (args: string[]) => Promise<string>;

const defaultRun: HerdrRun = (args) =>
  exec('herdr', args, { signal: AbortSignal.timeout(5_000) });

const FIX = 'start it with `herdr`';

/**
 * Whether a herdr server is up: without one every dispatch fails at its first
 * herdr call. `herdr status server` exits 0 either way, so only its
 * `status: running` line counts.
 */
export async function herdrServerPreflight(
  run: HerdrRun = defaultRun,
): Promise<SandboxPreflight> {
  let out: string;
  try {
    out = await run(['status', 'server']);
  } catch (err) {
    const message = err instanceof Error ? err.message : String(err);
    // The error, after any warnings: its last non-empty line.
    const last = message.trim().split('\n').pop()?.trim() || 'no error output';
    return {
      ok: false,
      cause: `herdr status server failed: ${last}`,
      fix: FIX,
    };
  }
  const lines = out.split('\n').map((line) => line.trim());
  if (lines.includes('status: running')) return { ok: true };
  if (lines.includes('status: not running'))
    return { ok: false, cause: 'herdr server is not running', fix: FIX };
  return {
    ok: false,
    cause: 'herdr status server printed no status',
    fix: FIX,
  };
}
