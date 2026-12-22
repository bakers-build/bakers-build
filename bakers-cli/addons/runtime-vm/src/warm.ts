import { createHash } from 'node:crypto';
import { mkdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import type { VmDeps, WarmBuild } from './backend.js';
import { lockWarm, unlockWarm } from './lock.js';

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

/** How a backend carries out the steps of {@link buildWarm}. */
export interface WarmSteps {
  /** Starts every message. */
  label: string;
  /** The template's name in the backend's store. */
  template: string;
  /** A clean sandbox that mounts `dir` alone: no agent home, run clone, credentials or CLI build. */
  create(dir: string): Promise<void>;
  /** The profile's command in the clone `src`, secrets as placeholders. */
  provision(src: string): Promise<void>;
  /** Readies the running sandbox for {@link save}: containers stopped, images packed if the store lacks them. */
  pack(): Promise<void>;
  /** Stops the sandbox and saves it as the template. */
  save(): Promise<void>;
  /** Extra fields of the success log. */
  saved?(): Record<string, unknown>;
  remove(): Promise<void>;
}

/**
 * Builds the project's template in a clean sandbox: clone, `provision_up`, save. A failure only warns: tickets keep the previous template or start cold.
 */
export async function buildWarm(
  w: Pick<VmDeps, 'exec' | 'logger' | 'cachePath'> &
    Pick<WarmBuild, 'name' | 'projectRoot' | 'claim' | 'release'>,
  steps: WarmSteps,
): Promise<'saved' | 'locked' | 'full' | 'failed'> {
  const dir = warmDir(w.cachePath, w.name);
  const src = join(dir, 'src');
  const { label, template } = steps;
  try {
    mkdirSync(dir, { recursive: true, mode: 0o700 });
  } catch (err) {
    w.logger.warn(
      { template, err: String(err) },
      `${label}: warm-up of ${template} failed`,
    );
    return 'failed';
  }
  if (!lockWarm(dir)) return 'locked';
  const started = Date.now();
  let claimed = false;
  try {
    // Under the lock: another runner's warm-up of this template uses the same sandbox name, so the same slot.
    claimed = await w.claim();
    if (!claimed) return 'full';
    // A warm sandbox left by a runner that died mid-warm-up.
    await steps.remove().catch(() => {});
    rmSync(src, { recursive: true, force: true });
    await w.exec('git', [
      'clone',
      '-q',
      '--depth',
      '1',
      `file://${w.projectRoot}`,
      src,
    ]);
    await steps.create(dir);
    await steps.provision(src);
    await steps.pack();
    rmSync(src, { recursive: true, force: true });
    const saving = Date.now();
    await steps.save();
    writeWarm(w.cachePath, w.name, { template, created: Date.now() });
    w.logger.info(
      {
        template,
        seconds: Math.round((Date.now() - started) / 1000),
        saveSeconds: Math.round((Date.now() - saving) / 1000),
        ...steps.saved?.(),
      },
      `${label}: warm template saved`,
    );
    return 'saved';
  } catch (err) {
    w.logger.warn(
      { template, err: String(err) },
      `${label}: warm-up of ${template} failed; ticket sandboxes keep the previous template or start cold`,
    );
    return 'failed';
  } finally {
    // Cleanup never rejects: this runs in the background, where a rejection would end the runner.
    if (claimed) {
      await steps.remove().catch(() => {});
      try {
        rmSync(src, { recursive: true, force: true });
      } catch (err) {
        w.logger.warn(
          { template, err: String(err) },
          `${label}: could not remove the warm-up clone ${src}`,
        );
      }
      await w.release();
    }
    unlockWarm(dir);
  }
}
