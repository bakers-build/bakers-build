import { createHash } from 'node:crypto';
import {
  existsSync,
  mkdirSync,
  readFileSync,
  realpathSync,
  rmSync,
  writeFileSync,
} from 'node:fs';
import { isAbsolute, join, resolve, sep } from 'node:path';
import { fileURLToPath } from 'node:url';
import type {
  BbRuntime,
  RuntimeLaunch,
  RuntimeRun,
} from '@bakers-build/conductor/contract';
import {
  type ConductorLogger,
  DispatchBlocked,
  shellQuote,
} from '@bakers-build/core';

export interface MicrosandboxOptions {
  /** Extra absolute host paths mounted read-only at the same path. */
  readPaths?: string[];
  /** Run clones borrow the parent's objects (`git clone --shared`). */
  shared?: boolean;
  /** Appended to every run's prompt on this runtime (runtime slot key). */
  prompt?: string;
  /** msb's state directory; default `$MSB_HOME`. */
  msbHome?: string;
  /** `msb create -m`; default `8g`. */
  memory?: string;
  /** `msb create -c`; default 4. */
  cpus?: number;
  /** Size of the ext4 root disk; default `30g`. */
  rootDisk?: string;
  /** The image new VMs are created from, instead of the addon's own. */
  image?: string;
  /** Hosts each VM may reach beyond the base list and the model API. */
  allowHosts?: string[];
  /** Per variable name: the real value and the hosts msb puts it in headers for. */
  secrets?: Record<string, { value: string; hosts: string[] }>;
  /** Runtime slot key: `allow` joins allowHosts; `ignore` has no effect. */
  network?: { allow?: string[]; ignore?: string[] };
  /** Start new VMs from a warm source per project; absent: cold. */
  warm?: { maxAgeDays?: number };
}

export interface MicrosandboxDeps {
  /** `opts.env` is merged over the conductor's env for that one command. */
  exec(
    file: string,
    args: string[],
    opts?: { env?: Record<string, string> },
  ): Promise<{ stdout: string }>;
  env: Readonly<Record<string, string | undefined>>;
  logger: ConductorLogger;
  /** Private run homes, launch plans and tool sockets live here. */
  cachePath: string;
  /** The bakers CLI build, mounted read-only at its host path. */
  cliRoot: string;
  msbHome: string;
  /** runtime-docker's image version (package version + hash of its `image/`). */
  version: string;
  /** runtime-docker's `image/`: the base every run image is built from. */
  dockerImageDir: string;
  /** This package's `image/`: adds the guest relay and setpriv on top. */
  imageDir: string;
  /** Hash of this package's `image/`, so a change reloads the msb image. */
  imageHash: string;
  uid: number;
  gid: number;
  /** The running bakers entry script; the run calls it as `bakers`. */
  bakersEntry?: string;
}

/** The image PATH (runtime-docker's), behind the run home's `bin` with the `bakers` shim. */
const RUN_PATH = '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin';

export const shortHash = (text: string) =>
  createHash('sha256').update(text).digest('hex').slice(0, 12);

const launcher = fileURLToPath(
  new URL(
    import.meta.url.includes('/dist/') ? '../../launch.mjs' : '../launch.mjs',
    import.meta.url,
  ),
);
const within = (path: string, root: string) =>
  path === root || path.startsWith(root + sep);
const canonical = (path: string) =>
  existsSync(path) ? realpathSync(path) : resolve(path);
/** Host values that mean nothing inside the VM. */
const HOST_ONLY = (key: string) =>
  key === 'PATH' ||
  key === 'HOME' ||
  key === 'TMPDIR' ||
  key.startsWith('XDG_');

export function microsandboxRuntime(
  options: MicrosandboxOptions,
  deps: MicrosandboxDeps,
): BbRuntime {
  const msbEnv = { MSB_HOME: deps.msbHome };
  const msb = (args: string[]) => deps.exec('msb', args, { env: msbEnv });
  const plainName = (uuid: string) => /^[A-Za-z0-9-]+$/.test(uuid);
  const homeOf = (run: RuntimeRun) => {
    if (!plainName(run.uuid))
      throw new Error(
        `runtime-microsandbox: invalid run uuid ${JSON.stringify(run.uuid)}`,
      );
    return join(deps.cachePath, run.uuid);
  };
  // One MSB_HOME can serve several conductors: names carry this conductor's scope.
  const prefix = `bb-run-${shortHash(resolve(deps.cachePath)).slice(0, 8)}-`;
  let toolsPort: number | undefined;
  const imagesReady = new Map<string, Promise<string>>();

  /** The runtime-docker image plus this package's layer, loaded into msb without a registry. */
  const ensureImage = async (install: string) => {
    const base = `bakers-runtime:${deps.version}-${shortHash(install)}`;
    const tag = `${deps.version}-${shortHash(install)}-${deps.imageHash}`;
    const image = `bakers-runtime-msb:${tag}`;
    // shortcut: matches the tag anywhere in `msb image ls`; its format is undocumented.
    if ((await msb(['image', 'ls'])).stdout.includes(tag)) return image;
    try {
      await deps.exec('docker', ['image', 'inspect', base]);
    } catch {
      deps.logger.info({ image: base }, 'building the run image');
      await deps.exec('docker', [
        'build',
        '-t',
        base,
        '--build-arg',
        `AGENT_INSTALL=${install}`,
        deps.dockerImageDir,
      ]);
    }
    await deps.exec('docker', [
      'build',
      '-t',
      image,
      '--build-arg',
      `BASE=${base}`,
      deps.imageDir,
    ]);
    mkdirSync(deps.cachePath, { recursive: true, mode: 0o700 });
    const tar = join(deps.cachePath, `image-${tag}.tar`);
    try {
      await deps.exec('docker', ['save', '-o', tar, image]);
      // unverified (msb 0.8.4, no KVM run yet): `msb load -i` imports a `docker save` tarball.
      await msb(['load', '-i', tar]);
    } finally {
      rmSync(tar, { force: true });
    }
    return image;
  };

  /** The `msb run` argv; every path is checked like runtime-bwrap does. */
  const msbArgs = (
    input: RuntimeLaunch,
    home: string,
    image: string,
    secrets: string[],
    guestScript: string,
  ) => {
    const check = (path: string) => {
      if (!isAbsolute(path) || path.includes(':') || !existsSync(path))
        throw new Error(`runtime-microsandbox: invalid path ${path}`);
      const actual = realpathSync(path);
      if (
        actual === '/' ||
        (deps.env.HOME && within(canonical(deps.env.HOME), actual))
      )
        throw new Error(`runtime-microsandbox: refusing broad path ${path}`);
    };
    const ws = resolve(input.workspacePath);
    const gitDir = input.gitDir;
    check(ws);
    if (gitDir) check(gitDir);
    if (gitDir && within(realpathSync(gitDir), realpathSync(ws)))
      throw new Error(
        'runtime-microsandbox: the run Git directory must stay outside the workspace',
      );
    if (within(canonical(deps.cachePath), realpathSync(ws)))
      throw new Error(
        'runtime-microsandbox: private state must stay outside the worktree',
      );
    const readOnly = [
      deps.cliRoot,
      ...(input.sharedObjects ? [input.sharedObjects] : []),
      ...(options.readPaths ?? []),
      ...(input.readPaths ?? []),
    ];
    const binds = input.bindPaths ?? [];
    for (const { target } of binds)
      if (target.includes(':') || !within(resolve(target), resolve(home)))
        throw new Error(
          `runtime-microsandbox: shared file target outside the run home ${target}`,
        );
    const protectedPaths = [
      canonical(deps.cachePath),
      ...(gitDir ? [gitDir] : []),
      join(ws, '.git'),
      ...readOnly,
    ].map(canonical);
    for (const path of [
      ...(input.writePaths ?? []),
      ...binds.map(({ source }) => source),
    ]) {
      check(path);
      const actual = realpathSync(path);
      if (
        protectedPaths.some(
          (root) => within(actual, root) || within(root, actual),
        )
      )
        throw new Error(`runtime-microsandbox: protected write path ${path}`);
    }
    for (const path of readOnly) check(path);
    const v = (from: string, to = from, ro = false) => [
      '-v',
      `${from}:${to}${ro ? ':ro' : ''}`,
    ];
    return [
      'run',
      '--name',
      `${prefix}${input.run.uuid}`,
      '-t',
      // unverified (msb 0.8.4, no KVM run yet): `--net public` blocks host loopback; `--vsock` maps a guest port to a host socket; `--secret KEY@host` substitutes on egress.
      // Public egress only: host loopback services stay unreachable (no `host` profile).
      '--net',
      'public',
      ...(toolsPort ? ['--vsock', `${home}.tools.sock:${toolsPort}`] : []),
      ...secrets.flatMap((s) => ['--secret', s]),
      // Parents before what is laid over them, as runtime-bwrap sorts its binds.
      ...[
        ...readOnly.map((path) => [path, true] as const),
        ...[ws, home, ...(input.writePaths ?? [])].map(
          (path) => [path, false] as const,
        ),
      ]
        .sort(
          ([a], [b]) =>
            a.split(sep).length - b.split(sep).length || a.localeCompare(b),
        )
        .flatMap(([path, ro]) => v(path, path, ro)),
      // unverified (msb 0.8.4, no KVM run yet): nested `-v` mounts lay over their parents.
      // The only Git the run sees, over the worktree's `.git`; shared files over the home.
      ...(gitDir ? v(gitDir, join(ws, '.git')) : []),
      ...binds.flatMap(({ source, target }) => v(source, target)),
      '-w',
      ws,
      image,
      '--',
      'sh',
      '-c',
      guestScript,
    ];
  };

  const runtime: BbRuntime = {
    id: 'microsandbox',
    async prepareRun(run) {
      const homePath = homeOf(run);
      mkdirSync(homePath, { recursive: true, mode: 0o700 });
      return { homePath };
    },
    toolsUrl(hostUrl) {
      const u = new URL(hostUrl);
      toolsPort = Number(u.port);
      // The guest relay listens on the same port and forwards over vsock to the host socket.
      return `http://127.0.0.1:${u.port}${u.pathname === '/' ? '' : u.pathname}${u.search}`;
    },
    async wrap(input) {
      const home = homeOf(input.run);
      if (input.homePath !== home)
        throw new Error(
          'runtime-microsandbox: private run home was not prepared',
        );
      const api = input.modelApi;
      const credentials: Record<string, string> = {};
      for (const key of Object.keys(api?.auth ?? {})) {
        const value = input.secrets?.[key] ?? input.env[key];
        if (value) credentials[key] = value;
      }
      if (api && Object.keys(credentials).length === 0)
        // Env files are read at start: only a restart, which drops every hold, heals this.
        throw new DispatchBlocked(
          `runtime-microsandbox: ${api.credentialHint}`,
          () => false,
        );
      const apiHost = api ? new URL(api.target).hostname : '';
      // unverified (msb 0.8.4, no KVM run yet): msb injects a placeholder in the guest and the real value only toward this host.
      const secrets = Object.keys(credentials).map((k) => `${k}@${apiHost}`);
      if (!input.installCommand)
        throw new Error(
          `runtime-microsandbox: agent ${input.harness} has no installCommand`,
        );
      const install = input.installCommand;
      if (!imagesReady.has(install))
        imagesReady.set(
          install,
          ensureImage(install).catch((err) => {
            imagesReady.delete(install);
            throw err;
          }),
        );
      const image = (await imagesReady.get(install)) as string;
      if (deps.bakersEntry) {
        mkdirSync(join(home, 'bin'), { recursive: true });
        writeFileSync(
          join(home, 'bin/bakers'),
          `#!/bin/sh\nexec node ${shellQuote(deps.bakersEntry)} "$@"\n`,
          { mode: 0o755 },
        );
      }
      const guestEnv: Record<string, string> = {};
      for (const [k, value] of Object.entries(input.env))
        if (!HOST_ONLY(k) && !(k in credentials)) guestEnv[k] = value;
      Object.assign(guestEnv, {
        HOME: home,
        PATH: `${home}/bin:${RUN_PATH}`,
        TMPDIR: '/tmp',
        XDG_CACHE_HOME: join(home, '.cache'),
        XDG_CONFIG_HOME: join(home, '.config'),
        XDG_DATA_HOME: join(home, '.local/share'),
      });
      const envFile = join(home, '.bb-run.env');
      const guestScript = [
        // Root reads the run env the launcher wrote, then removes it.
        `set -a; . ${shellQuote(envFile)}; set +a; rm -f ${shellQuote(envFile)}`,
        ...(toolsPort
          ? [
              // unverified (msb 0.8.4, no KVM run yet): the guest reaches the host vsock as CID 2.
              `socat TCP-LISTEN:${toolsPort},bind=127.0.0.1,fork,reuseaddr VSOCK-CONNECT:2:${toolsPort} &`,
            ]
          : []),
        // unverified (msb 0.8.4, no KVM run yet): setpriv ownership on msb mounts.
        // msb has no user flag: drop to the host user, so files land owned by them.
        `exec setpriv --reuid=${deps.uid} --regid=${deps.gid} --clear-groups --no-new-privs --inh-caps=-all --bounding-set=-all -- sh -c ${shellQuote(input.command)}`,
      ].join('\n');
      const argv = msbArgs(input, home, image, secrets, guestScript);
      const planPath = `${home}.launch.json`;
      writeFileSync(
        planPath,
        JSON.stringify({
          argv,
          image,
          guestScript,
          envFile,
          hostPath: deps.env.PATH ?? '/usr/local/bin:/usr/bin:/bin',
          // Names only: values travel in the launcher's env, never in a file on disk.
          guestKeys: Object.keys(guestEnv),
          clientKeys: ['MSB_HOME', ...Object.keys(credentials)],
          ...(toolsPort
            ? { tools: { socket: `${home}.tools.sock`, port: toolsPort } }
            : {}),
        }),
        { mode: 0o600 },
      );
      return {
        command: [process.execPath, launcher, planPath]
          .map(shellQuote)
          .join(' '),
        env: { ...guestEnv, ...credentials, ...msbEnv },
      };
    },
    async cleanup(run) {
      if (!plainName(run.uuid)) {
        deps.logger.warn(
          { run: run.uuid },
          'runtime cleanup skipped: invalid run uuid',
        );
        return;
      }
      await stopLauncher(`${homeOf(run)}.launch.json`);
      let names: string[];
      try {
        names = [
          ...new Set(
            // unverified (msb 0.8.4, no KVM run yet): `msb ls` prints sandbox names.
            (await msb(['ls'])).stdout.match(/\bbb-run-[A-Za-z0-9-]+/g),
          ),
        ].filter((name) => name.startsWith(prefix));
      } catch (err) {
        deps.logger.warn(
          { run: run.uuid, err: String(err) },
          'runtime sandbox cleanup failed',
        );
        return;
      }
      for (const name of names) {
        const uuid = name.slice(prefix.length);
        if (uuid !== run.uuid && launcherAlive(uuid)) continue;
        try {
          await msb(['rm', '-f', name]);
        } catch (err) {
          deps.logger.warn(
            { run: uuid, err: String(err) },
            'runtime sandbox cleanup failed',
          );
          if (uuid === run.uuid) return;
        }
      }
      // Only this run's files: an ended run's own cleanup removes its files.
      removeRunFiles(run.uuid);
    },
  };

  const pidOf = (uuid: string) => {
    try {
      return Number(
        readFileSync(join(deps.cachePath, `${uuid}.launch.json.pid`), 'utf8'),
      );
    } catch {
      return undefined;
    }
  };
  const launcherAlive = (uuid: string) => {
    const pid = pidOf(uuid);
    if (!pid || !Number.isSafeInteger(pid) || pid < 2) return false;
    try {
      process.kill(pid, 0);
      return true;
    } catch {
      return false;
    }
  };
  const removeRunFiles = (uuid: string) => {
    const home = join(deps.cachePath, uuid);
    for (const path of [
      `${home}.launch.json`,
      `${home}.launch.json.pid`,
      `${home}.tools.sock`,
    ])
      rmSync(path, { force: true });
    rmSync(home, { recursive: true, force: true });
  };
  /** Stops this run's launcher (and with it the msb client), as runtime-bwrap does. */
  const stopLauncher = async (planPath: string) => {
    const pidPath = `${planPath}.pid`;
    if (!existsSync(pidPath)) return;
    const pid = Number(readFileSync(pidPath, 'utf8'));
    if (!Number.isSafeInteger(pid) || pid < 2)
      throw new Error('runtime-microsandbox: invalid launcher pid');
    let owned = false;
    try {
      const command = readFileSync(`/proc/${pid}/cmdline`, 'utf8').split('\0');
      owned = command[1] === launcher && command[2] === planPath;
    } catch (err) {
      if ((err as NodeJS.ErrnoException).code !== 'ENOENT') throw err;
    }
    if (!owned) return;
    process.kill(pid, 'SIGTERM');
    for (let i = 0; i < 40 && existsSync(`/proc/${pid}`); i++)
      await new Promise((done) => setTimeout(done, 50));
    if (existsSync(`/proc/${pid}`)) process.kill(pid, 'SIGKILL');
  };
  return runtime;
}
