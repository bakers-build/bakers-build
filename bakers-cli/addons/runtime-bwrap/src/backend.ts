import {
  accessSync,
  constants,
  existsSync,
  lstatSync,
  mkdirSync,
  readdirSync,
  readFileSync,
  realpathSync,
  rmSync,
  statSync,
  writeFileSync,
} from 'node:fs';
import { dirname, isAbsolute, join, resolve, sep } from 'node:path';
import { fileURLToPath } from 'node:url';
import type {
  BbRuntime,
  RuntimeLaunch,
  RuntimeRun,
} from '@bakers-build/conductor/contract';
import { shellQuote, stopOwned, validateMountPlan } from '@bakers-build/core';

export interface BwrapOptions {
  readPaths?: string[];
  /** Run clones borrow the parent's objects (`git clone --shared`). */
  shared?: boolean;
  /** Appended to every run's prompt on this runtime (runtime slot key). */
  prompt?: string;
}
export interface BwrapDeps {
  cachePath: string;
  bwrapPath?: string;
  cliRoot: string;
  env: Readonly<Record<string, string | undefined>>;
  /** Reads `/proc/sys/dev/tty/legacy_tiocsti`; injected by tests. */
  readTiocsti?: () => string;
}

const SYSTEM = [
  '/usr',
  '/bin',
  '/sbin',
  '/lib',
  '/lib64',
  '/etc/ssl/certs',
  '/etc/ssl/openssl.cnf',
  '/etc/resolv.conf',
  '/etc/hosts',
  '/etc/passwd',
  '/etc/group',
  '/etc/nsswitch.conf',
  '/etc/localtime',
  // Debian alternatives: /usr/bin/awk and friends are links into it.
  '/etc/alternatives',
];
const launcher = fileURLToPath(
  new URL(
    import.meta.url.includes('/dist/') ? '../../launch.mjs' : '../launch.mjs',
    import.meta.url,
  ),
);

function softwarePaths(env: BwrapDeps['env']): string[] {
  const paths = [dirname(process.execPath)];
  for (const path of (env.PATH ?? '').split(':')) {
    if (!isAbsolute(path) || !existsSync(path) || !statSync(path).isDirectory())
      continue;
    paths.push(path);
    for (const name of readdirSync(path)) {
      const entry = join(path, name);
      try {
        if (lstatSync(entry).isSymbolicLink()) {
          const target = realpathSync(entry);
          if (lstatSync(target).isFile()) {
            accessSync(target, constants.X_OK);
            // A Node program such as npm loads its own modules: mount its package, not one file.
            const pkg = /^(.*\/node_modules\/(?:@[^/]+\/)?[^/]+)\//.exec(
              target,
            );
            paths.push(pkg?.[1] ?? target);
          }
        }
      } catch {
        /* An unavailable optional program is not a mount. */
      }
    }
  }
  return paths;
}

/** True only when the host reads `legacy_tiocsti` as 0; unreadable keeps `--new-session`. */
function tiocstiBlocked(deps: BwrapDeps): boolean {
  try {
    const read =
      deps.readTiocsti ??
      (() => readFileSync('/proc/sys/dev/tty/legacy_tiocsti', 'utf8'));
    return read().trim() === '0';
  } catch {
    return false;
  }
}

/** Build an explicit filesystem view; no blanket bind of the host root or home. */
function argv(
  input: RuntimeLaunch,
  options: BwrapOptions,
  deps: BwrapDeps,
): string[] {
  const ws = resolve(input.workspacePath);
  const gitDir = input.gitDir;
  const { ro, rw, binds } = validateMountPlan({
    workspace: ws,
    home: input.homePath as string,
    privateState: deps.cachePath,
    cliRoot: deps.cliRoot,
    gitDir,
    sharedObjects: input.sharedObjects,
    mounts: options.readPaths,
    readPaths: input.readPaths,
    writePaths: input.writePaths,
    binds: input.bindPaths,
    toolPaths: [...SYSTEM.filter(existsSync), ...softwarePaths(deps.env)],
    hostHome: deps.env.HOME,
  });
  // A path named twice is writable, but the CLI build never is.
  const mounts = new Map<string, boolean>([
    ...ro.map((path) => [path, false] as const),
    ...rw.map((path) => [path, true] as const),
    [deps.cliRoot, false],
  ]);
  const bindings = [...mounts].sort(
    ([a], [b]) =>
      a.split(sep).length - b.split(sep).length || a.localeCompare(b),
  );
  return [
    '--unshare-user',
    '--unshare-pid',
    '--unshare-ipc',
    '--unshare-uts',
    // TIOCSTI already blocked: stay in the pane's foreground group so herdr sees the agent.
    ...(tiocstiBlocked(deps) ? [] : ['--new-session']),
    '--die-with-parent',
    '--cap-drop',
    'ALL',
    '--proc',
    '/proc',
    '--dev',
    '/dev',
    '--tmpfs',
    '/tmp',
    '--dir',
    '/tmp/run',
    ...bindings.flatMap(([path, write]) => [
      write ? '--bind' : '--ro-bind',
      path,
      path,
    ]),
    // The only Git the run sees; bwrap creates the empty mount point on the host.
    ...(gitDir ? ['--bind', gitDir, join(ws, '.git')] : []),
    // Shared host files over their placeholders, after the run home is mounted.
    ...binds.flatMap(({ source, target }) => ['--bind', source, target]),
    '--chdir',
    ws,
    '--',
    '/bin/sh',
    '-c',
    input.command,
  ];
}

export function bwrapRuntime(
  options: BwrapOptions,
  deps: BwrapDeps,
): BbRuntime {
  const pathOf = (run: RuntimeRun) => {
    if (!/^[A-Za-z0-9-]+$/.test(run.uuid))
      throw new Error('runtime-bwrap: invalid run uuid');
    return join(deps.cachePath, run.uuid);
  };
  return {
    id: 'bwrap',
    async prepareRun(run) {
      const homePath = pathOf(run);
      mkdirSync(homePath, { recursive: true, mode: 0o700 });
      return { homePath };
    },
    async wrap(input) {
      const homePath = pathOf(input.run);
      if (input.homePath !== homePath)
        throw new Error('runtime-bwrap: private run home was not prepared');
      const env = {
        ...input.env,
        HOME: homePath,
        PATH: deps.env.PATH ?? '/usr/local/bin:/usr/bin:/bin',
        TMPDIR: '/tmp',
        XDG_RUNTIME_DIR: '/tmp/run',
        XDG_CACHE_HOME: join(homePath, '.cache'),
        XDG_CONFIG_HOME: join(homePath, '.config'),
        XDG_DATA_HOME: join(homePath, '.local/share'),
      };
      const planPath = `${homePath}.launch.json`;
      writeFileSync(
        planPath,
        JSON.stringify({
          bwrap: deps.bwrapPath ?? '/usr/bin/bwrap',
          argv: argv(input, options, deps),
          envKeys: Object.keys(env),
          workspacePath: input.workspacePath,
        }),
        { mode: 0o600 },
      );
      return {
        command: [process.execPath, launcher, planPath]
          .map(shellQuote)
          .join(' '),
        env,
      };
    },
    async cleanup(run) {
      const homePath = pathOf(run);
      const planPath = `${homePath}.launch.json`;
      const pidPath = `${planPath}.pid`;
      if (existsSync(pidPath)) {
        const pid = Number(readFileSync(pidPath, 'utf8'));
        if (!Number.isSafeInteger(pid) || pid < 2)
          throw new Error('runtime-bwrap: invalid launcher pid');
        const stopped = await stopOwned(
          pid,
          ({ argv }) => argv[1] === launcher && argv[2] === planPath,
          { graceMs: 1000, killMs: 1000 },
        );
        if (stopped === 'running')
          throw new Error(
            'runtime-bwrap: launcher did not stop; retaining the home',
          );
      }
      rmSync(planPath, { force: true });
      rmSync(homePath, { recursive: true, force: true });
      rmSync(pidPath, { force: true });
    },
  };
}
