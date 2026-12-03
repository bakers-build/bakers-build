import { execFile, execFileSync } from 'node:child_process';
import {
  accessSync,
  constants,
  readdirSync,
  readFileSync,
  realpathSync,
  statSync,
} from 'node:fs';
import { homedir } from 'node:os';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { promisify } from 'node:util';
import { imageVersion, pluginPaths } from '@bakers-build/addon-runtime-docker';
import type { RuntimePlugin } from '@bakers-build/conductor/contract';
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
    ...(options.shared !== undefined ? { shared: options.shared } : {}),
    requiredModules: [],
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
      // The run image starts from runtime-docker's image; its package supplies the Dockerfile.
      const docker = pluginPaths();
      const { version } = JSON.parse(
        readFileSync(join(docker.packageDir, 'package.json'), 'utf8'),
      ) as { version: string };
      const imageDir = join(
        dirname(fileURLToPath(import.meta.url)),
        import.meta.url.includes('/dist/') ? '../../image' : '../image',
      );
      const home = realpathSync(homedir());
      return microsandboxRuntime(options, {
        exec,
        env: process.env,
        logger,
        cachePath: join(
          process.env.XDG_CACHE_HOME || join(home, '.cache'),
          'bakers/runtime-microsandbox',
        ),
        cliRoot: docker.cliRoot,
        msbHome: msbHome as string,
        version: imageVersion(docker.packageDir, version),
        dockerImageDir: join(docker.packageDir, 'image'),
        imageDir,
        imageHash: shortHash(
          readdirSync(imageDir)
            .sort()
            .map((f) => f + readFileSync(join(imageDir, f), 'utf8'))
            .join('\0'),
        ),
        uid: process.getuid?.() ?? 1000,
        gid: process.getgid?.() ?? 1000,
        ...(process.argv[1]
          ? { bakersEntry: realpathSync(process.argv[1]) }
          : {}),
      });
    },
  };
}
