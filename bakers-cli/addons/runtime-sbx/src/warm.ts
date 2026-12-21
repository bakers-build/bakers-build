import { createHash } from 'node:crypto';
import {
  mkdirSync,
  readFileSync,
  rmSync,
  statSync,
  writeFileSync,
} from 'node:fs';
import { join } from 'node:path';
import type { SbxDeps } from './backend.js';
import { placeholderOf } from './secrets.js';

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
/** A takeover takes milliseconds; a marker this old belongs to a process that died in it. */
const TAKEOVER_MS = 60_000;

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

export const pidRuns = (pid: number) => {
  try {
    process.kill(pid, 0);
    return true;
  } catch (err) {
    return (err as NodeJS.ErrnoException).code !== 'ESRCH';
  }
};

/** Whether the process that wrote `lock` still runs; unreadable counts as running. */
const holderRuns = (lock: string) => {
  const pid = Number(readFileSync(lock, 'utf8'));
  return !Number.isInteger(pid) || pid <= 0 || pidRuns(pid);
};

/** Whether `lock` was left behind: its process is gone, or its age says so (the backstop for reused pids). */
const abandoned = (lock: string) =>
  Date.now() - statSync(lock).mtimeMs > LOCK_MS || !holderRuns(lock);

/** `<dir>.lock` for this process: a template's warm-up, or the sandbox slots; false when another holds it. */
export function lockWarm(dir: string): boolean {
  const lock = `${dir}.lock`;
  const takeover = `${lock}.takeover`;
  try {
    writeFileSync(lock, String(process.pid), { flag: 'wx' });
    return true;
  } catch {
    // Held, or left by a runner that died holding it.
  }
  try {
    if (!abandoned(lock)) return false;
    try {
      writeFileSync(takeover, '', { flag: 'wx' });
    } catch {
      // shortcut: two claims clearing a leftover marker at once can still both take over; use flock if Node gets it.
      if (Date.now() - statSync(takeover).mtimeMs > TAKEOVER_MS)
        rmSync(takeover, { force: true });
      return false;
    }
    try {
      // Again, now alone: another claim may have taken the lock over since the first look.
      if (!abandoned(lock)) return false;
      rmSync(lock, { force: true });
      writeFileSync(lock, String(process.pid), { flag: 'wx' });
      return true;
    } finally {
      rmSync(takeover, { force: true });
    }
  } catch {
    return false;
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

/** Every tagged image of the sandbox's Docker into one archive ($1), replaced only once complete. */
const SAVE_SCRIPT = [
  'set -e',
  `images=$(docker image ls --format '{{.Repository}}:{{.Tag}}' | grep -v '<none>' || true)`,
  'if [ -z "$images" ]; then rm -f "$1"; exit 0; fi',
  'docker save -o "$1.tmp" $images && mv "$1.tmp" "$1"',
].join('\n');
/** Containers stop before the snapshot; volumes and stopped containers stay for the ticket's own provision_up. */
const STOP_SCRIPT = 'docker ps -q | xargs -r docker stop >/dev/null';

export interface WarmUp extends Pick<SbxDeps, 'exec' | 'logger' | 'cachePath'> {
  /** The template's `warmName`. */
  name: string;
  /** The warm-up sandbox, in this conductor's sandbox scope. */
  sandbox: string;
  /** The host project the warm-up clones; never a ticket's worktree. */
  projectRoot: string;
  /** The `provision_up` profile's command. */
  command: string;
  /** `sbx create` flags shared with ticket sandboxes: `-m`, `--cpus`, `-t`, `--kit`, `--kit-arg`. */
  createFlags: string[];
  /** What a ticket sandbox may reach. */
  allowHosts: string[];
  /** Secret names; the warm-up gets their placeholders and nothing else of the host's env. */
  secretNames: string[];
  /** Claims the host-wide slot of `sandbox`; false when every slot is busy. */
  claim(): Promise<boolean>;
  /** Frees that slot; never rejects. */
  release(): Promise<void>;
}

/**
 * Builds the project's template in a clean sandbox: clone, `provision_up`, image archive,
 * `sbx template save`. A failure only warns: tickets keep the previous template or start cold.
 */
export async function warmUp(
  w: WarmUp,
): Promise<'saved' | 'locked' | 'full' | 'failed'> {
  const dir = warmDir(w.cachePath, w.name);
  const src = join(dir, 'src');
  const template = templateOf(w.name);
  const sbx = (args: string[], env?: Record<string, string>) =>
    w.exec('sbx', args, env ? { env } : undefined);
  try {
    mkdirSync(dir, { recursive: true, mode: 0o700 });
  } catch (err) {
    w.logger.warn(
      { template, err: String(err) },
      `runtime-sbx: warm-up of ${template} failed`,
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
    await sbx(['rm', '-f', w.sandbox]).catch(() => {});
    rmSync(src, { recursive: true, force: true });
    await w.exec('git', [
      'clone',
      '-q',
      '--depth',
      '1',
      `file://${w.projectRoot}`,
      src,
    ]);
    // Only the warm directory: no agent home, run clone, credentials or CLI build go in.
    await sbx([
      'create',
      '--static-mcp',
      'none',
      '--name',
      w.sandbox,
      ...w.createFlags,
      'claude',
      dir,
    ]);
    for (const host of w.allowHosts)
      await sbx(['policy', 'allow', 'network', '--sandbox', w.sandbox, host]);
    await sbx(
      [
        'exec',
        '-w',
        src,
        ...w.secretNames.flatMap((n) => ['-e', n]),
        w.sandbox,
        'sh',
        '-c',
        w.command,
      ],
      Object.fromEntries(w.secretNames.map((n) => [n, placeholderOf(n)])),
    );
    const archive = archiveOf(w.cachePath, w.name);
    await sbx(['exec', w.sandbox, 'sh', '-c', SAVE_SCRIPT, 'sh', archive]);
    await sbx(['exec', w.sandbox, 'sh', '-c', STOP_SCRIPT]);
    rmSync(src, { recursive: true, force: true });
    const saving = Date.now();
    // sbx 0.51 refuses to save a running sandbox (it prompts, and fails without a terminal).
    await sbx(['stop', w.sandbox]);
    await sbx(['template', 'save', w.sandbox, template]);
    writeWarm(w.cachePath, w.name, { template, created: Date.now() });
    let bytes = 0;
    try {
      bytes = statSync(archive).size;
    } catch {
      // No images: no archive.
    }
    w.logger.info(
      {
        template,
        seconds: Math.round((Date.now() - started) / 1000),
        saveSeconds: Math.round((Date.now() - saving) / 1000),
        archiveBytes: bytes,
      },
      'runtime-sbx: warm template saved',
    );
    return 'saved';
  } catch (err) {
    w.logger.warn(
      { template, err: String(err) },
      `runtime-sbx: warm-up of ${template} failed; ticket sandboxes keep the previous template or start cold`,
    );
    return 'failed';
  } finally {
    // Cleanup never rejects: this runs in the background, where a rejection would end the runner.
    if (claimed) {
      await sbx(['rm', '-f', w.sandbox]).catch(() => {});
      try {
        rmSync(src, { recursive: true, force: true });
      } catch (err) {
        w.logger.warn(
          { template, err: String(err) },
          `runtime-sbx: could not remove the warm-up clone ${src}`,
        );
      }
      await w.release();
    }
    unlockWarm(dir);
  }
}
