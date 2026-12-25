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
import { type AddressInfo, createServer } from 'node:net';
import { homedir } from 'node:os';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import {
  projectKitsOf,
  projectRootOf,
  ticketMemoryOf,
} from '@bakers-build/addon-runtime-vm';
import type { RuntimePlugin } from '@bakers-build/conductor/contract';
import { cliRootOf } from '@bakers-build/core';
import {
  type MicrosandboxDeps,
  type MicrosandboxOptions,
  microsandboxRuntime,
  shortHash,
} from './backend.js';
import { msbPortHooks } from './ports.js';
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
 * runtime-docker's package, found through the CLI that ships both runtimes: addons may not depend
 * on each other, and the run image starts from its image. `from`: files of that CLI, the first
 * that knows the package counts.
 */
export function dockerPackageDir(from: string[]): string {
  let cause: unknown;
  for (const file of from)
    try {
      return dirname(
        createRequire(file).resolve(
          '@bakers-build/addon-runtime-docker/options.schema.json',
        ),
      );
    } catch (err) {
      cause = err;
    }
  throw new Error(
    `runtime-microsandbox: the run image is built from @bakers-build/addon-runtime-docker, which this CLI does not provide (${String(cause)})`,
  );
}

const exec: MicrosandboxDeps['exec'] = (file, args, opts) =>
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

/** Port 0 asks for any free loopback port; the port listened on, or undefined when it is taken. */
const listenOnce = (port: number) =>
  new Promise<number | undefined>((done) => {
    const server = createServer();
    server.once('error', () => done(undefined));
    server.listen(port, '127.0.0.1', () => {
      const { port: got } = server.address() as AddressInfo;
      server.close(() => done(got));
    });
  });

/** Ticket directories and host-only VM records. */
const cachePath = () =>
  join(
    process.env.XDG_CACHE_HOME || join(realpathSync(homedir()), '.cache'),
    'bakers/runtime-microsandbox',
  );
const msbHomeOf = (options: MicrosandboxOptions) =>
  options.msbHome || process.env.MSB_HOME || undefined;

export const msbPortListener = (options: MicrosandboxOptions = {}) =>
  msbPortHooks({
    exec,
    cachePath: cachePath(),
    msbHome: msbHomeOf(options) ?? '',
  });

export function runtimeMicrosandbox(
  options: MicrosandboxOptions = {},
): RuntimePlugin {
  return {
    kind: 'runtime',
    id: 'microsandbox',
    isolates: true,
    boundary: 'microvm',
    environment: 'run',
    // Credentials go in as msb placeholders; the env file would hand them over in plain text.
    runtimeEnvFile: false,
    ...(options.shared !== undefined ? { shared: options.shared } : {}),
    ...(options.prompt !== undefined ? { prompt: options.prompt } : {}),
    requiredModules: [],
    ticketMemory: ticketMemoryOf(options),
    agentFailure: (agent) =>
      agent.installCommand
        ? undefined
        : `runtime-microsandbox: agent ${agent.id} has no installCommand`,
    createRuntime: async (config, { logger, warmProfile }) => {
      const msbHome = msbHomeOf(options);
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
      const dockerDir = dockerPackageDir([
        realpathSync(process.argv[1] ?? fileURLToPath(import.meta.url)),
        // A source checkout starts from `bin/`; only the host package depends on the runtimes.
        join(cliRoot, 'host/package.json'),
      ]);
      const { version } = JSON.parse(
        readFileSync(join(dockerDir, 'package.json'), 'utf8'),
      ) as { version: string };
      const imageDir = join(
        dirname(fileURLToPath(import.meta.url)),
        import.meta.url.includes('/dist/') ? '../../image' : '../image',
      );
      return microsandboxRuntime(options, {
        exec,
        logger,
        hostPath: process.env.PATH ?? '/usr/local/bin:/usr/bin:/bin',
        home,
        configDir: dirname(config.config_path),
        projectKits: await projectKitsOf(config),
        freePort: async () => (await listenOnce(0)) as number,
        portIsFree: async (port) => (await listenOnce(port)) !== undefined,
        project: config.project,
        provisionUp: config.hooks?.provision_up,
        warmProfile,
        projectRoot: options.warm
          ? projectRootOf(config.config_path)
          : undefined,
        cachePath: cachePath(),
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
