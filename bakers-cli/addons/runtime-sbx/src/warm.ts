import { createHash } from 'node:crypto';
import { readFileSync, rmSync, statSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';

/** The `warm` option: build a per-project template from one `provision_up` profile. */
export interface WarmOptions {
  /** The `provision_up` profile the warm-up runs; omitted only when it is a single command. */
  profile?: string;
  /** A template older than this many days is rebuilt in the background; default 7. */
  maxAgeDays?: number;
}

/** What the host keeps per template. */
export interface WarmRecord {
  template: string;
  /** Epoch milliseconds of the `sbx template save`. */
  created: number;
}

/** `hooks.provision_up` as the conductor config holds it. */
export type ProvisionUp =
  | string
  | Record<string, string | { command: string; description?: string }>;

const DAY_MS = 86_400_000;
/** A lock this old belongs to a warm-up that died with its process. */
const LOCK_MS = 3 * 3_600_000;

/** `<slug>-<hash8>`; the hash covers project, image and kits, so neither projects nor variants share one. */
export function warmName(
  project: string,
  image: string | undefined,
  kits: string[],
): string {
  const slug =
    project
      .toLowerCase()
      .replace(/[^a-z0-9]+/g, '-')
      .replace(/^-+|-+$/g, '')
      .slice(0, 40) || 'project';
  const hash = createHash('sha256')
    .update(JSON.stringify([project, image ?? '', kits]))
    .digest('hex')
    .slice(0, 8);
  return `${slug}-${hash}`;
}

export const templateOf = (name: string) => `bakers-warm/${name}`;
/** Host directory of one template: the warm-up's clone (`src`) and the image archive. */
export const warmDir = (cachePath: string, name: string) =>
  join(cachePath, `warm-${name}`);
export const archiveOf = (cachePath: string, name: string) =>
  join(warmDir(cachePath, name), 'images.tar');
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

export const writeWarm = (cachePath: string, name: string, record: WarmRecord) =>
  writeFileSync(recordFile(cachePath, name), JSON.stringify(record), {
    mode: 0o600,
  });

export const dropWarm = (cachePath: string, name: string) =>
  rmSync(recordFile(cachePath, name), { force: true });

/** `listed`: sbx still has the template; `sbx template rm` makes it absent. */
export function warmState(
  record: WarmRecord | undefined,
  listed: boolean,
  maxAgeDays = 7,
  now = Date.now(),
): 'fresh' | 'stale' | 'absent' {
  if (!record || !listed) return 'absent';
  return now - record.created > maxAgeDays * DAY_MS ? 'stale' : 'fresh';
}

/** One warm-up per template on the host; false when another holds it. */
export function lockWarm(dir: string): boolean {
  const lock = `${dir}.lock`;
  try {
    writeFileSync(lock, String(process.pid), { flag: 'wx' });
    return true;
  } catch {
    try {
      if (Date.now() - statSync(lock).mtimeMs <= LOCK_MS) return false;
      rmSync(lock, { force: true });
      writeFileSync(lock, String(process.pid), { flag: 'wx' });
      return true;
    } catch {
      return false;
    }
  }
}

export const unlockWarm = (dir: string) =>
  rmSync(`${dir}.lock`, { force: true });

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
