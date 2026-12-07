import { execFile, execFileSync } from 'node:child_process';
import { accessSync, constants, readFileSync } from 'node:fs';
import { homedir } from 'node:os';
import { join } from 'node:path';
import type { RuntimePlugin } from '@bakers-build/conductor/contract';
import { type SbxDeps, type SbxOptions, sbxRuntime } from './backend.js';

export { type SbxDeps, type SbxOptions, sbxRuntime } from './backend.js';

export interface PreflightDeps {
  platform: NodeJS.Platform;
  /** True when `/dev/kvm` is readable and writable for this user. */
  kvmAccess(): boolean;
  /** `sbx version` output; throws when sbx is missing. */
  sbxVersion(): string;
}

/** Refuses to start, with a named reason, on a host where every run would fail. */
export function preflight(deps: PreflightDeps): void {
  const fail = (why: string): never => {
    throw new Error(`runtime-sbx: ${why}`);
  };
  // shortcut: Linux only; macOS and Windows 11 run sbx too, add them once measured (decision follow-up 5).
  if (deps.platform !== 'linux')
    fail(`requires Linux with KVM (this host is ${deps.platform})`);
  if (!deps.kvmAccess())
    fail('/dev/kvm is not readable and writable; add this user to group kvm');
  try {
    deps.sbxVersion();
  } catch (err) {
    fail(
      `install sbx, run \`sbx login\` with a Docker account and \`sbx daemon start\` (${String(err)})`,
    );
  }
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
    ...(options.shared !== undefined ? { shared: options.shared } : {}),
    requiredModules: [],
    createRuntime: async (_config, { logger }) => {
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
        sbxVersion: () =>
          execFileSync('sbx', ['version'], {
            timeout: 15000,
            stdio: 'pipe',
          }).toString(),
      });
      return sbxRuntime(options, {
        exec,
        logger,
        cachePath: join(
          process.env.XDG_CACHE_HOME || join(homedir(), '.cache'),
          'bakers/runtime-sbx',
        ),
        bootstrap: readFileSync(
          new URL(
            import.meta.url.includes('/dist/')
              ? '../../bootstrap.sh'
              : '../bootstrap.sh',
            import.meta.url,
          ),
          'utf8',
        ),
      });
    },
  };
}
