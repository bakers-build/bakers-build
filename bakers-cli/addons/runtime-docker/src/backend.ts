import { execFile } from 'node:child_process';
import { createHash } from 'node:crypto';
import {
  existsSync,
  mkdirSync,
  realpathSync,
  rmSync,
  writeFileSync,
} from 'node:fs';
import { homedir } from 'node:os';
import { dirname, isAbsolute, join, resolve, sep } from 'node:path';
import { promisify } from 'node:util';
import type {
  AgentModelApi,
  AgentRuntimeInfo,
  BbRuntime,
  RuntimeLaunch,
} from '@bakers-build/conductor/contract';
import {
  type ConductorLogger,
  DispatchBlocked,
  matchesHost,
  shellQuote,
} from '@bakers-build/core';
import {
  API_KEY_PLACEHOLDER,
  type DockerOptions,
  dockerArgs,
  PROXY_PORTS,
} from './args.js';

const EGRESS_NETWORK = 'bb-runtime-egress';

/** The addon's `with` options. */
export interface RuntimeDockerOptions {
  /** The container CLI; `podman` works too. */
  docker?: string;
  /** An operator image; never built. Default: the shipped image. */
  image?: string;
  /** Extra host paths mounted read-only. */
  mounts?: string[];
  /** `allowlist` routes the run through the proxy sidecar. Default `host`. */
  egress?: 'host' | 'allowlist';
  /** Runtime slot key: allowlist mode passes `allow`; a refused host outside `ignore` is logged once per run. */
  network?: { allow?: string[]; ignore?: string[] };
  /** Run clones borrow the parent's objects (`git clone --shared`). */
  shared?: boolean;
  /** Appended to every run's prompt on this runtime (runtime slot key). */
  prompt?: string;
}

export interface BackendDeps {
  /** `opts.env` is merged over the conductor's env for that one command. */
  exec(
    file: string,
    args: string[],
    opts?: { env?: Record<string, string> },
  ): Promise<{ stdout: string }>;
  /** The conductor's own environment; the credential source without `agent.secrets`. */
  env: Record<string, string | undefined>;
  logger: ConductorLogger;
  /** The bakers CLI build, mounted read-only at its host path. */
  cliRoot: string;
  /** This package's directory; its `image/` holds the Dockerfile. */
  packageDir: string;
  version: string;
  /** The running bakers entry script; the run calls it as `bakers`. Absent: no shim. */
  bakersEntry?: string;
  /** Names this conductor's proxy sidecar, so conductors on one host never share one. */
  conductorKey?: string;
}

/** The first 12 hex chars of the sha256 of `text`. */
export const shortHash = (text: string) =>
  createHash('sha256').update(text).digest('hex').slice(0, 12);

const run = promisify(execFile);
export const realExec: BackendDeps['exec'] = (file, args, opts) =>
  run(file, args, opts?.env ? { env: { ...process.env, ...opts.env } } : {});

export function dockerRuntime(
  options: RuntimeDockerOptions,
  deps: BackendDeps,
): BbRuntime {
  const former = options as { network?: unknown; allow?: unknown };
  if (typeof former.network === 'string' || former.allow !== undefined)
    throw new Error(
      'runtime-docker: with.network (host|allowlist) is now with.egress, and with.allow is now network.allow (runtime.network.allow in the machine config)',
    );
  const docker = options.docker ?? 'docker';
  const allowHosts = options.network?.allow ?? [];
  const ignoreHosts = options.network?.ignore ?? [];
  const startedAt = new Map<string, string>();
  const opts: Omit<DockerOptions, 'image'> = {
    docker,
    mounts: options.mounts ?? [],
    network: options.egress ?? 'host',
    runNetwork: `bb-runtime-${deps.conductorKey ?? 'default'}`,
  };
  const allowlist = opts.network === 'allowlist';
  const proxyName = `bb-runtime-proxy-${deps.conductorKey ?? 'default'}`;
  if (allowlist) opts.proxy = proxyName;
  let gateway: string | undefined;
  let toolsPort: string | undefined;
  let proxyReady: { hash: string; ready: Promise<void> } | undefined;
  const cacheHome =
    deps.env.XDG_CACHE_HOME || join(deps.env.HOME || homedir(), '.cache');
  // The uuid names a container filter and a directory removed recursively.
  const plainName = (uuid: string) => /^[A-Za-z0-9-]+$/.test(uuid);
  const runHomeOf = (uuid: string) => {
    if (!plainName(uuid))
      throw new Error(
        `runtime-docker: invalid run uuid ${JSON.stringify(uuid)}`,
      );
    return join(cacheHome, 'bakers/runtime', uuid);
  };
  // One image per agent install; built once each.
  const imagesReady = new Map<string, Promise<void>>();

  const ensureImage = async (image: string, install: string) => {
    try {
      await deps.exec(docker, ['image', 'inspect', image]);
    } catch (err) {
      if (options.image !== undefined)
        throw new Error(
          `runtime-docker: image ${image} is not available (${String(err)}); pull or build it first`,
        );
      deps.logger.info({ image }, 'building the run image');
      await deps.exec(docker, [
        'build',
        '-t',
        image,
        '--build-arg',
        `AGENT_INSTALL=${install}`,
        join(deps.packageDir, 'image'),
      ]);
    }
  };

  // A read-only mount over the image's install dirs hides the agent; fail here, not at launch.
  const probeAgent = async (image: string, command: string) => {
    const mounts = [deps.cliRoot, ...opts.mounts];
    try {
      await deps.exec(docker, [
        'run',
        '--rm',
        '--user',
        `${process.getuid?.() ?? 1000}:${process.getgid?.() ?? 1000}`,
        ...mounts.flatMap((m) => ['-v', `${m}:${m}:ro`]),
        '--entrypoint',
        'sh',
        image,
        '-c',
        `command -v ${shellQuote(command)}`,
      ]);
    } catch (err) {
      throw new Error(
        `runtime-docker: ${command} is not found in ${image} with the run's mounts (${mounts.join(', ')}); a mount shadows the image's install (${String(err)})`,
      );
    }
  };

  const ensureNetwork = async (name: string, internal: boolean) => {
    try {
      await deps.exec(docker, ['network', 'inspect', name]);
    } catch {
      await deps.exec(docker, [
        'network',
        'create',
        ...(internal ? ['--internal'] : []),
        name,
      ]);
    }
  };

  // One sidecar per conductor; recreated only when what it relays changed.
  // shortcut: one model API per sidecar; agents of different APIs on one conductor recreate it, give each its own when that is needed.
  const startProxy = async (
    hash: string,
    credentials: Record<string, string>,
    api: AgentModelApi,
    image: string,
  ) => {
    const current = await deps
      .exec(docker, [
        'inspect',
        '-f',
        '{{index .Config.Labels "build.bakers.proxy"}}',
        proxyName,
      ])
      .then(
        (r) => r.stdout.trim(),
        () => undefined,
      );
    if (current === hash) return;
    if (current !== undefined) await deps.exec(docker, ['rm', '-f', proxyName]);
    // Names in argv, values in the docker CLI's env: argv is visible in ps.
    await deps.exec(
      docker,
      [
        'run',
        '-d',
        '--restart',
        'unless-stopped',
        '--name',
        proxyName,
        '--label',
        `build.bakers.proxy=${hash}`,
        '--network',
        EGRESS_NETWORK,
        ...Object.keys(credentials).flatMap((k) => ['-e', k]),
        '-e',
        `BB_ALLOW=${allowHosts.join(',')}`,
        '-e',
        `BB_TOOLS=${gateway}:${toolsPort}`,
        '-e',
        `BB_API_TARGET=${api.target}`,
        '-e',
        `BB_API_AUTH=${JSON.stringify(api.auth)}`,
        image,
        'node',
        '/opt/bb-runtime/proxy.mjs',
      ],
      { env: credentials },
    );
    await deps.exec(docker, ['network', 'connect', opts.runNetwork, proxyName]);
  };

  const credentialsFor = (agent: AgentRuntimeInfo) => {
    const api = agent.modelApi;
    if (allowlist && !api)
      throw new Error(
        'runtime-docker: allowlist mode requires model API metadata',
      );
    const source = agent.secrets ?? {};
    const credentials: Record<string, string> = {};
    for (const k of Object.keys(api?.auth ?? {}))
      if (source[k]) credentials[k] = source[k] as string;
    if (api && Object.keys(credentials).length === 0)
      // Env files are read at start: only a restart, which drops every hold, heals this.
      throw new DispatchBlocked(
        `runtime-docker: ${api.credentialHint}`,
        () => false,
      );
    return credentials;
  };

  const runtime: BbRuntime = {
    id: 'docker',
    async prepareRun(run, agent) {
      const credentials = credentialsFor(agent);
      const homePath = runHomeOf(run.uuid);
      mkdirSync(homePath, { recursive: true, mode: 0o700 });
      const env = allowlist
        ? { [(agent.modelApi as AgentModelApi).keyEnv]: API_KEY_PLACEHOLDER }
        : credentials;
      return { homePath, env };
    },
    async wrap(launch: RuntimeLaunch) {
      const runHome = runHomeOf(launch.run.uuid);
      if (launch.homePath !== runHome)
        throw new Error('runtime-docker: private run home was not prepared');
      const api = launch.modelApi;
      const credentials = credentialsFor(launch);
      if (!options.image && !launch.installCommand)
        throw new Error(
          `runtime-docker: agent ${launch.harness} has no installCommand; configure an image`,
        );
      const image =
        options.image ??
        `bakers-runtime:${deps.version}-${shortHash(launch.installCommand ?? '')}`;
      // An agent with an installCommand is installed in the image as its harness id.
      const probe = launch.installCommand ? launch.harness : undefined;
      const ready = `${image}\0${probe ?? ''}`;
      if (!imagesReady.has(ready))
        imagesReady.set(
          ready,
          ensureImage(image, launch.installCommand ?? '')
            .then(() => (probe ? probeAgent(image, probe) : undefined))
            .catch((err) => {
              imagesReady.delete(ready);
              throw err;
            }),
        );
      await imagesReady.get(ready);
      if (allowlist) {
        if (!gateway || !toolsPort)
          throw new Error(
            'runtime-docker: allowlist mode needs the runner tool server; it was not started',
          );
        const hash = shortHash(
          JSON.stringify([
            gateway,
            toolsPort,
            allowHosts,
            image,
            api,
            opts.runNetwork,
          ]),
        );
        if (proxyReady?.hash !== hash)
          proxyReady = {
            hash,
            ready: startProxy(
              hash,
              credentials,
              api as AgentModelApi,
              image,
            ).catch((err) => {
              proxyReady = undefined;
              throw err;
            }),
          };
        await proxyReady.ready;
      }
      // Second precision: docker logs --since takes RFC 3339.
      startedAt.set(
        launch.run.uuid,
        new Date(Math.floor(Date.now() / 1000) * 1000).toISOString(),
      );
      const ws = launch.workspacePath;
      const runGitDir = launch.gitDir;
      const within = (path: string, root: string) =>
        path === root || path.startsWith(root + sep);
      if (within(realpathSync(dirname(runHome)), realpathSync(ws)))
        throw new Error(
          'runtime-docker: private state must stay outside the worktree',
        );
      if (runGitDir && within(realpathSync(runGitDir), realpathSync(ws)))
        throw new Error(
          'runtime-docker: the run Git directory must stay outside the workspace',
        );
      const canonical = (path: string) =>
        existsSync(path) ? realpathSync(path) : resolve(path);
      const binds = launch.bindPaths ?? [];
      for (const { target } of binds)
        if (target.includes(':') || !within(resolve(target), resolve(runHome)))
          throw new Error(
            `runtime-docker: shared file target outside the run home ${target}`,
          );
      for (const [paths, write] of [
        [launch.readPaths ?? [], false],
        [launch.writePaths ?? [], true],
        [binds.map(({ source }) => source), true],
      ] as const) {
        for (const path of paths) {
          if (!isAbsolute(path) || path.includes(':') || !existsSync(path))
            throw new Error(`runtime-docker: invalid prepared path ${path}`);
          const actual = canonical(path);
          if (
            actual === '/' ||
            (deps.env.HOME && within(canonical(deps.env.HOME), actual))
          )
            throw new Error(`runtime-docker: refusing broad path ${path}`);
          if (
            write &&
            [
              ...(runGitDir ? [runGitDir] : []),
              ...(launch.sharedObjects ? [launch.sharedObjects] : []),
              dirname(runHome),
              join(ws, '.git'),
              deps.cliRoot,
              ...(launch.readPaths ?? []),
              ...opts.mounts,
            ].some(
              (root) =>
                within(actual, canonical(root)) ||
                within(canonical(root), actual),
            )
          )
            throw new Error(`runtime-docker: protected write path ${path}`);
        }
      }

      // The CLI build is mounted read-only; this puts the conductor's own CLI on PATH.
      if (deps.bakersEntry) {
        mkdirSync(join(runHome, 'bin'), { recursive: true });
        writeFileSync(
          join(runHome, 'bin/bakers'),
          `#!/bin/sh\nexec node ${shellQuote(deps.bakersEntry)} "$@"\n`,
          { mode: 0o755 },
        );
      }
      const env = { ...launch.env };
      // Allowlist mode: the credential stays with the proxy sidecar.
      if (!allowlist) Object.assign(env, credentials);
      const { argv, env: runEnv } = dockerArgs(
        { ...launch, env },
        { ...opts, image },
        {
          ...(runGitDir ? { runGitDir } : {}),
          ...(launch.sharedObjects
            ? { sharedObjects: launch.sharedObjects }
            : {}),
          runHome,
          cliRoot: deps.cliRoot,
          uid: process.getuid?.() ?? 1000,
          gid: process.getgid?.() ?? 1000,
        },
      );
      return { command: argv.map(shellQuote).join(' '), env: runEnv };
    },
    async cleanup(r) {
      if (!plainName(r.uuid)) {
        deps.logger.warn(
          { run: r.uuid },
          'runtime cleanup skipped: invalid run uuid',
        );
        return;
      }
      try {
        const { stdout } = await deps.exec(docker, [
          'ps',
          '-aq',
          '--filter',
          `name=^bb-run-${r.uuid}$`,
          '--filter',
          `label=build.bakers.run=${r.uuid}`,
        ]);
        const ids = stdout.split('\n').filter(Boolean);
        if (ids.length > 0) await deps.exec(docker, ['rm', '-f', ...ids]);
      } catch (err) {
        deps.logger.warn(
          { run: r.uuid, err: String(err) },
          'runtime container cleanup failed',
        );
        return;
      }
      startedAt.delete(r.uuid);
      rmSync(runHomeOf(r.uuid), { recursive: true, force: true });
    },
  };
  if (allowlist) {
    runtime.toolsUrl = (hostUrl) => {
      const u = new URL(hostUrl);
      toolsPort = u.port;
      const path = u.pathname === '/' ? '' : u.pathname;
      return `http://${proxyName}:${PROXY_PORTS.tools}${path}${u.search}`;
    };
    runtime.toolServerHosts = async () => {
      await ensureNetwork(opts.runNetwork, true);
      await ensureNetwork(EGRESS_NETWORK, false);
      const { stdout } = await deps.exec(docker, [
        'network',
        'inspect',
        '-f',
        '{{range .IPAM.Config}}{{.Gateway}}{{end}}',
        EGRESS_NETWORK,
      ]);
      gateway = stdout.trim();
      return [gateway];
    };
    // The proxy prints one JSON line per refused CONNECT; the run's IP on the run network picks its own.
    runtime.blockedHosts = async (r) => {
      const since = startedAt.get(r.uuid);
      if (!since || !plainName(r.uuid)) return [];
      const ip = (
        await deps.exec(docker, [
          'inspect',
          '-f',
          `{{(index .NetworkSettings.Networks "${opts.runNetwork}").IPAddress}}`,
          `bb-run-${r.uuid}`,
        ])
      ).stdout.trim();
      const { stdout } = await deps.exec(docker, [
        'logs',
        '--since',
        since,
        proxyName,
      ]);
      const hosts = new Set<string>();
      for (const line of stdout.split('\n')) {
        if (!line.startsWith('{"denied"')) continue;
        const { denied, from } = JSON.parse(line) as {
          denied: string;
          from: string;
        };
        if (ip && from === ip && !matchesHost(denied, ignoreHosts))
          hosts.add(denied);
      }
      return [...hosts];
    };
  }
  return runtime;
}
