import { execFile, execFileSync } from 'node:child_process';
import {
  accessSync,
  constants,
  existsSync,
  readdirSync,
  readFileSync,
  realpathSync,
  statSync,
} from 'node:fs';
import { createRequire } from 'node:module';
import { homedir } from 'node:os';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { promisify } from 'node:util';
import type { RuntimePlugin } from '@bakers-build/conductor/contract';
import { cliRootOf } from '@bakers-build/core';
import {
  type MicrosandboxDeps,
  type MicrosandboxOptions,
  microsandboxRuntime,
  shortHash,
} from './backend.js';
import { preflight } from './preflight.js';

export {
  type MicrosandboxDeps,
  type MicrosandboxOptions,
  microsandboxRuntime,
} from './backend.js';
export { MSB_VERSION, preflight } from './preflight.js';

/** The nearest directory at or above `file` holding a package.json. */
function packageOf(file: string): string {
  let dir = dirname(realpathSync(file));
  while (!existsSync(join(dir, 'package.json')) && dirname(dir) !== dir)
    dir = dirname(dir);
  return dir;
}

/** Hash of a directory's files, as runtime-docker tags its image. */
const dirHash = (dir: string) =>
  shortHash(
    readdirSync(dir)
      .sort()
      .map((f) => f + readFileSync(join(dir, f), 'utf8'))
      .join('\0'),
  );

/**
 * runtime-docker's package, found through the installed CLI that ships both runtimes:
 * addons may not depend on each other, and the run image starts from its image.
 */
function dockerPackageDir(): string {
  const from = process.argv[1]
    ? realpathSync(process.argv[1])
    : fileURLToPath(import.meta.url);
  try {
    return dirname(
      createRequire(from).resolve(
        '@bakers-build/addon-runtime-docker/options.schema.json',
      ),
    );
  } catch (err) {
    throw new Error(
      `runtime-microsandbox: the run image is built from @bakers-build/addon-runtime-docker, which this CLI does not provide (${String(err)})`,
    );
  }
}

const run = promisify(execFile);
const exec: MicrosandboxDeps['exec'] = (file, args, opts) =>
  run(file, args, opts?.env ? { env: { ...process.env, ...opts.env } } : {});

export function runtimeMicrosandbox(
  options: MicrosandboxOptions = {},
): RuntimePlugin {
  return {
    kind: 'runtime',
    id: 'microsandbox',
    isolates: true,
    boundary: 'microvm',
    environment: 'host',
    ...(options.shared !== undefined ? { shared: options.shared } : {}),
    ...(options.prompt !== undefined ? { prompt: options.prompt } : {}),
    requiredModules: [],
    agentFailure: (agent) =>
      agent.installCommand
        ? undefined
        : `runtime-microsandbox: agent ${agent.id} has no installCommand`,
    createRuntime: async (_config, { logger }) => {
      const msbHome = options.msbHome || process.env.MSB_HOME || undefined;
      preflight({
        platform: process.platform,
        arch: process.arch,
        kvmAccess: () => {
          try {
            accessSync('/dev/kvm', constants.R_OK | constants.W_OK);
            return true;
          } catch {
            return false;
          }
        },
        msbVersion: () =>
          execFileSync('msb', ['--version'], {
            env: { ...process.env, MSB_HOME: msbHome },
            timeout: 15000,
            stdio: 'pipe',
          }).toString(),
        msbHome,
        mode: (path) => statSync(path).mode,
      });
      const dockerDir = dockerPackageDir();
      const { version } = JSON.parse(
        readFileSync(join(dockerDir, 'package.json'), 'utf8'),
      ) as { version: string };
      const home = realpathSync(homedir());
      const cliRoot = cliRootOf(
        packageOf(fileURLToPath(import.meta.url)),
        packageOf(
          fileURLToPath(
            import.meta.resolve('@bakers-build/conductor/contract'),
          ),
        ),
        home,
      );
      const imageDir = join(
        dirname(fileURLToPath(import.meta.url)),
        import.meta.url.includes('/dist/') ? '../../image' : '../image',
      );
      return microsandboxRuntime(options, {
        exec,
        env: process.env,
        logger,
        cachePath: join(
          process.env.XDG_CACHE_HOME || join(home, '.cache'),
          'bakers/runtime-microsandbox',
        ),
        cliRoot,
        msbHome: msbHome as string,
        // runtime-docker's own tag formula: its version plus a hash of its image/.
        version: `${version}-${dirHash(join(dockerDir, 'image'))}`,
        dockerImageDir: join(dockerDir, 'image'),
        imageDir,
        imageHash: dirHash(imageDir),
        uid: process.getuid?.() ?? 1000,
        gid: process.getgid?.() ?? 1000,
        ...(process.argv[1]
          ? { bakersEntry: realpathSync(process.argv[1]) }
          : {}),
      });
    },
  };
}
