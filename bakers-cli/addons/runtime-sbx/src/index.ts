import { execFile, execFileSync } from 'node:child_process';
import {
  accessSync,
  constants,
  existsSync,
  readdirSync,
  readFileSync,
  realpathSync,
} from 'node:fs';
import { homedir } from 'node:os';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import type {
  RuntimePlugin,
  SandboxPreflight,
} from '@bakers-build/conductor/contract';
import { cliRootOf } from '@bakers-build/core';
import {
  nodeProbe,
  noNodeCause,
  runningIn,
  type SbxDeps,
  type SbxOptions,
  sbxRuntime,
} from './backend.js';

export { type SbxDeps, type SbxOptions, sbxRuntime } from './backend.js';

import { resolveKits } from './kits.js';
import { sbxPortHooks } from './ports.js';

export interface PreflightDeps {
  platform: NodeJS.Platform;
  /** True when `/dev/kvm` is readable and writable for this user. */
  kvmAccess(): boolean;
  /** Runs `sbx <args>` and returns its output; throws when it fails. */
  sbx(args: string[]): string;
  /** Recorded sandboxes whose agent launch runs `node` (its `launchRequires`); only running ones are probed, `wrap` probes the others. */
  sandboxes?: () => string[];
}

/** Whether runs can start here: Linux with KVM, sbx installed, its daemon up and logged in. */
export function preflight(deps: PreflightDeps): SandboxPreflight {
  // shortcut: Linux only; macOS and Windows 11 run sbx too, add them once measured (decision follow-up 5).
  if (deps.platform !== 'linux')
    return {
      ok: false,
      cause: `requires Linux with KVM (this host is ${deps.platform})`,
      fix: 'run the runner on a Linux host with KVM, or choose another runtime',
    };
  if (!deps.kvmAccess())
    return {
      ok: false,
      cause: '/dev/kvm is not readable and writable',
      fix: 'add this user to group kvm',
    };
  try {
    deps.sbx(['version']);
  } catch (err) {
    return {
      ok: false,
      cause: `sbx version failed: ${errorText(err)}`,
      fix: 'install sbx (Docker Sandboxes)',
    };
  }
  let running: string[];
  try {
    running = runningIn(deps.sbx(['ls', '--json']));
  } catch (err) {
    return {
      ok: false,
      cause: `sbx ls failed: ${errorText(err)}`,
      fix: 'run `sbx login` with a Docker account and `sbx daemon start --detach`; on a headless Linux host unlock the GNOME keyring first: printf %s "$PASSWORD" | gnome-keyring-daemon --replace --unlock',
    };
  }
  for (const name of deps.sandboxes?.() ?? []) {
    if (!running.includes(name)) continue;
    try {
      deps.sbx(nodeProbe(name));
    } catch {
      return {
        ok: false,
        cause: noNodeCause(name),
        fix: `add a Node kit to the runtime-sbx kits, then run \`sbx rm ${name}\``,
      };
    }
  }
  return { ok: true };
}

const errorText = (err: unknown) =>
  err instanceof Error ? err.message : String(err);

/** `withSandboxes`: also probe recorded sandboxes (runner check); the runtime start holds per ticket instead. */
const hostPreflight = (withSandboxes: boolean) =>
  preflight({
    platform: process.platform,
    kvmAccess: () => {
      try {
        accessSync('/dev/kvm', constants.R_OK | constants.W_OK);
        return true;
      } catch {
        return false;
      }
    },
    sbx: (args) => {
      try {
        return execFileSync('sbx', args, {
          timeout: 15000,
          stdio: 'pipe',
        }).toString();
      } catch (err) {
        const stderr = String(
          (err as { stderr?: unknown }).stderr ?? '',
        ).trim();
        throw new Error(stderr.split('\n').pop() || errorText(err));
      }
    },
    sandboxes: () => {
      if (!withSandboxes) return [];
      const dir = cachePath();
      if (!existsSync(dir)) return [];
      return readdirSync(dir)
        .filter((f) => f.endsWith('.json'))
        .flatMap((f) => {
          try {
            const state = JSON.parse(readFileSync(join(dir, f), 'utf8'));
            // shortcut: a record from before launchRequires was kept is skipped here; wrap still probes it per run.
            return state.launchRequires?.includes('node') ? [state.name] : [];
          } catch {
            return [];
          }
        });
    },
  });

/** The main clone holding the config, linked worktrees included (as core's deriveCheckoutRoot); undefined outside Git (the warm-up then stays off). */
export const projectRootOf = (configPath: string) => {
  try {
    return dirname(
      execFileSync(
        'git',
        [
          '-C',
          dirname(configPath),
          'rev-parse',
          '--path-format=absolute',
          '--git-common-dir',
        ],
        { stdio: 'pipe', encoding: 'utf8' },
      ).trim(),
    );
  } catch {
    return undefined;
  }
};

/** Ticket directories and host-only sandbox records. */
const cachePath = () =>
  join(
    process.env.XDG_CACHE_HOME || join(homedir(), '.cache'),
    'bakers/runtime-sbx',
  );

/** The nearest directory at or above `file` holding a package.json. */
function packageOf(file: string): string {
  let dir = dirname(realpathSync(file));
  while (!existsSync(join(dir, 'package.json')) && dirname(dir) !== dir)
    dir = dirname(dir);
  return dir;
}

const exec: SbxDeps['exec'] = (file, args, opts) =>
  new Promise((done, fail) => {
    const child = execFile(
      file,
      args,
      {
        maxBuffer: 16 * 1024 * 1024,
        ...(opts?.env ? { env: { ...process.env, ...opts.env } } : {}),
      },
      (err, stdout, stderr) =>
        err
          ? fail(new Error(`${file} ${args[0]} failed: ${stderr || err}`))
          : done({ stdout }),
    );
    child.stdin?.end(opts?.input);
  });

export function runtimeSbx(options: SbxOptions = {}): RuntimePlugin {
  return {
    kind: 'runtime',
    id: 'sbx',
    isolates: true,
    boundary: 'microvm',
    environment: 'run',
    // Credentials go in as sbx secrets; .bakers-sbx.env would hand them over in plain text.
    runtimeEnvFile: false,
    ...(options.shared !== undefined ? { shared: options.shared } : {}),
    ...(options.prompt !== undefined ? { prompt: options.prompt } : {}),
    requiredModules: [],
    preflight: async () => hostPreflight(true),
    createRuntime: async (config, { logger }) => {
      const checked = hostPreflight(false);
      if (!checked.ok)
        throw new Error(`runtime-sbx: ${checked.cause} — ${checked.fix}`);
      const addonRoot = packageOf(fileURLToPath(import.meta.url));
      return sbxRuntime(
        options.kits
          ? {
              ...options,
              kits: resolveKits(options.kits, join(addonRoot, 'kits')),
            }
          : options,
        {
          exec,
          logger,
          cachePath: cachePath(),
          project: config.project,
          provisionUp: config.hooks?.provision_up,
          projectRoot: options.warm
            ? projectRootOf(config.config_path)
            : undefined,
          cliRoot: cliRootOf(
            addonRoot,
            packageOf(
              fileURLToPath(
                import.meta.resolve('@bakers-build/conductor/contract'),
              ),
            ),
            realpathSync(homedir()),
          ),
        },
      );
    },
  };
}

/** The `expose_port`/`unexpose_port` listeners over this host's sandbox records. */
export const sbxPortListener = () =>
  sbxPortHooks({ exec, cachePath: cachePath() });
