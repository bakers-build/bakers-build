export interface WaitOptions {
  /** How often `check` runs at most; the first runs at once. */
  readonly attempts: number;
  /** The pause between two checks. */
  readonly intervalMs: number;
  /** Injected for tests; defaults to a real timer. */
  readonly sleep?: ((ms: number) => Promise<void>) | undefined;
  /** `false` ends the wait quietly, e.g. once the operator left the screen. */
  readonly stillWanted?: (() => boolean) | undefined;
}

/**
 * Wait until something that was started elsewhere becomes visible: `check`
 * runs at once, then every `intervalMs`, at most `attempts` times. Never
 * throws on its own; the caller words the outcome.
 */
export async function waitUntil(
  check: () => Promise<boolean>,
  {
    attempts,
    intervalMs,
    sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms)),
    stillWanted = () => true,
  }: WaitOptions,
): Promise<'reached' | 'timeout' | 'abandoned'> {
  for (let attempt = 0; attempt < attempts; attempt++) {
    if (attempt > 0) await sleep(intervalMs);
    if (!stillWanted()) return 'abandoned';
    if (await check()) return 'reached';
  }
  return 'timeout';
}
