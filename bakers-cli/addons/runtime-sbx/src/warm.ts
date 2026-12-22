import { mkdirSync, rmSync, statSync } from 'node:fs';
import { join } from 'node:path';
import {
  lockWarm,
  unlockWarm,
  warmDir,
  writeWarm,
} from '@bakers-build/addon-runtime-vm';
import type { SbxDeps } from './backend.js';
import { placeholderOf } from './secrets.js';

export const templateOf = (name: string) => `bakers-warm/${name}`;
/** The image archive in the template's host directory. */
export const archiveOf = (cachePath: string, name: string) =>
  join(warmDir(cachePath, name), 'images.tar');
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
