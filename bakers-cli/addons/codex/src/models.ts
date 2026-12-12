import { execFile } from 'node:child_process';
import { promisify } from 'node:util';

export const CODEX_FAMILIES = ['astra', 'sol', 'terra', 'luna'] as const;
export type CodexFamily = (typeof CODEX_FAMILIES)[number];

interface CodexModel {
  slug?: unknown;
  priority?: unknown;
  visibility?: unknown;
  upgrade?: unknown;
}

/** Newest usable slug per family from `codex debug models` output: listed, not upgraded, lowest priority. */
export function latestFamilyModels(
  json: string,
): Partial<Record<CodexFamily, string>> {
  const models = (JSON.parse(json) as { models?: unknown } | null)?.models;
  if (!Array.isArray(models)) throw new Error('no models array');
  const result: Partial<Record<CodexFamily, string>> = {};
  for (const family of CODEX_FAMILIES) {
    const pattern = new RegExp(`^gpt-\\d+(\\.\\d+)*-${family}$`);
    const best = (models as CodexModel[])
      .filter(
        (m) =>
          typeof m.slug === 'string' &&
          pattern.test(m.slug) &&
          m.visibility === 'list' &&
          m.upgrade == null,
      )
      .sort((a, b) => Number(a.priority) - Number(b.priority))[0];
    if (best) result[family] = best.slug as string;
  }
  return result;
}

/** Stdout of `codex debug models`; throws a one-line cause when it cannot run (it ends up in alias descriptions). */
export async function readCodexModels(): Promise<string> {
  try {
    // The list is about 1 MB and can outgrow execFile's 1 MiB default maxBuffer.
    const { stdout } = await promisify(execFile)('codex', ['debug', 'models'], {
      timeout: 10_000,
      maxBuffer: 64 * 1024 * 1024,
    });
    return stdout;
  } catch (error) {
    const e = error as NodeJS.ErrnoException & { killed?: boolean };
    if (e.killed) throw new Error('codex debug models timed out after 10 s');
    if (typeof e.code === 'number')
      throw new Error(`codex debug models exited with ${e.code}`);
    throw new Error(String(e.message).split('\n')[0]);
  }
}
