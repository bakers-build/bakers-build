import { statSync } from 'node:fs';
import { join } from 'node:path';
import {
  buildWarm,
  type WarmBuild,
  warmDir,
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

export interface WarmUp
  extends Pick<SbxDeps, 'exec' | 'logger' | 'cachePath'>,
    Omit<WarmBuild, 'hosts'> {
  /** `sbx create` flags shared with ticket sandboxes: `-m`, `--cpus`, `-t`, `--kit`, `--kit-arg`. */
  createFlags: string[];
  /** What a ticket sandbox may reach. */
  allowHosts: string[];
  /** Secret names; the warm-up gets their placeholders and nothing else of the host's env. */
  secretNames: string[];
}

/** Builds the project's template with `sbx template save`, its images in an archive beside it. */
export function warmUp(w: WarmUp) {
  const template = templateOf(w.name);
  const archive = archiveOf(w.cachePath, w.name);
  const sbx = (args: string[], env?: Record<string, string>) =>
    w.exec('sbx', args, env ? { env } : undefined);
  return buildWarm(w, {
    label: 'runtime-sbx',
    template,
    async create(dir) {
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
    },
    async provision(src) {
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
    },
    async pack() {
      await sbx(['exec', w.sandbox, 'sh', '-c', SAVE_SCRIPT, 'sh', archive]);
      await sbx(['exec', w.sandbox, 'sh', '-c', STOP_SCRIPT]);
    },
    async save() {
      // sbx 0.51 refuses to save a running sandbox (it prompts, and fails without a terminal).
      await sbx(['stop', w.sandbox]);
      await sbx(['template', 'save', w.sandbox, template]);
    },
    saved: () => ({
      // No images: no archive.
      archiveBytes: statSync(archive, { throwIfNoEntry: false })?.size ?? 0,
    }),
    async remove() {
      await sbx(['rm', '-f', w.sandbox]);
    },
  });
}
