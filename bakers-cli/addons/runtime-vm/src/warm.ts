import { createHash } from 'node:crypto';
import { readFileSync, rmSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';

/** The machine's `warm` option: build a template per project from the `provision_up` profile it names (`runtime.<alias>.warm`). */
export interface WarmOptions {
  /** A template older than this many days is rebuilt in the background; default 7. */
  maxAgeDays?: number;
}

/** What the host keeps per template. */
export interface WarmRecord {
  template: string;
  /** Epoch milliseconds of its save. */
  created: number;
}

/** `hooks.provision_up` as the conductor config holds it. */
export type ProvisionUp =
  | string
  | Record<string, string | { command: string; description?: string }>;

const DAY_MS = 86_400_000;

/**
 * `<slug>-<hash8>`; the hash covers project name and Git root (names are unique per workspace
 * only, the host's template store is shared), image, kits and profile, so neither projects nor
 * variants share one.
 */
export function warmName(
  project: string,
  image: string | undefined,
  kits: string[],
  root: string,
  profile?: string,
): string {
  const slug =
    project
      .toLowerCase()
      .replace(/[^a-z0-9]+/g, '-')
      .replace(/^-+|-+$/g, '')
      .slice(0, 40) || 'project';
  const hash = createHash('sha256')
    .update(JSON.stringify([project, image ?? '', kits, root, profile ?? '']))
    .digest('hex')
    .slice(0, 8);
  return `${slug}-${hash}`;
}

/** Host directory of one template: the warm-up's clone (`src`) and the image archive. */
export const warmDir = (cachePath: string, name: string) =>
  join(cachePath, `warm-${name}`);
const recordFile = (cachePath: string, name: string) =>
  `${warmDir(cachePath, name)}.json`;

export function readWarm(
  cachePath: string,
  name: string,
): WarmRecord | undefined {
  try {
    return JSON.parse(readFileSync(recordFile(cachePath, name), 'utf8'));
  } catch {
    return undefined;
  }
}

export const writeWarm = (
  cachePath: string,
  name: string,
  record: WarmRecord,
) =>
  writeFileSync(recordFile(cachePath, name), JSON.stringify(record), {
    mode: 0o600,
  });

export const dropWarm = (cachePath: string, name: string) =>
  rmSync(recordFile(cachePath, name), { force: true });

/** `listed`: the backend still has the template; one removed by hand is absent. */
export function warmState(
  record: WarmRecord | undefined,
  listed: boolean,
  maxAgeDays = 7,
  now = Date.now(),
): 'fresh' | 'stale' | 'absent' {
  if (!record || !listed) return 'absent';
  return now - record.created > maxAgeDays * DAY_MS ? 'stale' : 'fresh';
}

/** The command the warm-up runs, or undefined when `provision_up` names none for `profile`. */
export function profileCommand(
  hook: ProvisionUp | undefined,
  profile: string | undefined,
): string | undefined {
  if (typeof hook === 'string') return hook;
  if (!hook || profile === undefined || !Object.hasOwn(hook, profile))
    return undefined;
  const entry = hook[profile];
  return typeof entry === 'string' ? entry : entry?.command;
}
