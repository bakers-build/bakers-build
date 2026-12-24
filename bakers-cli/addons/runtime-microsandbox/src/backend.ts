import { createHash } from 'node:crypto';
import {
  existsSync,
  mkdirSync,
  readdirSync,
  readFileSync,
  rmSync,
  writeFileSync,
} from 'node:fs';
import { basename, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import {
  assertKitsUnchanged,
  buildWarm,
  DEFAULT_CPUS,
  DEFAULT_MEMORY,
  KitError,
  kitGuard,
  kitIds,
  resolveKits,
  SandboxInUse,
  type VmAgent,
  type VmBackend,
  type VmDeps,
  type VmOptions,
  type VmSpec,
  vmRuntime,
} from '@bakers-build/addon-runtime-vm';
import type { BbRuntime } from '@bakers-build/conductor/contract';
import { shellQuote } from '@bakers-build/core';
import { netArgs, sameNet } from './network.js';

export interface MicrosandboxOptions extends VmOptions {
  /** Extra absolute host paths mounted read-only at the same path. */
  readPaths?: string[];
  /** Run clones borrow the parent's objects (`git clone --shared`). */
  shared?: boolean;
  /** Appended to every run's prompt on this runtime (runtime slot key). */
  prompt?: string;
  /** msb's state directory; default `$MSB_HOME`. */
  msbHome?: string;
  /** Size of the ext4 root disk; default `30g`. */
  rootDisk?: string;
}

export interface MicrosandboxDeps extends VmDeps {
  msbHome: string;
  /** runtime-docker's image version (package version + hash of its `image/`). */
  version: string;
  /** runtime-docker's `image/`: the base every VM image is built from. */
  dockerImageDir: string;
  /** This package's `image/`: adds Docker and the relay on top. */
  imageDir: string;
  /** Hash of this package's `image/`, so a change builds another image. */
  imageHash: string;
  uid: number;
  gid: number;
  /** The runner's PATH and home. */
  hostPath: string;
  home: string;
  /** The project's config directory on the host; the Git config that applies there names the author of a run's commits. */
  configDir: string;
  /** A free loopback port of the host. */
  freePort(): Promise<number>;
  portIsFree(port: number): Promise<boolean>;
  /** The running bakers entry script; the run calls it as `bakers`. */
  bakersEntry?: string;
}

/** Guest port of the tool server; the relay carries it over vsock to the host socket. */
const TOOLS_PORT = 7777;
/** Guest ports published at create, as msb adds none to a running VM; a relay inside connects them. */
export const PORT_SLOTS = Array.from({ length: 8 }, (_, i) => 47001 + i);
const DEFAULT_ROOT_DISK = '30g';
/** Held shared by every command tool while it runs, so a restart can tell the VM is in use. */
const COMMAND_LOCK = '/tmp/.bakers-commands';
/** `bakers` ($2 is its entry script) in the run home $1. */
const BAKERS_SCRIPT = `mkdir -p "$1/bin" && rm -f "$1/bin/bakers" && printf '#!/bin/sh\\nexec node "%s" "$@"\\n' "$2" > "$1/bin/bakers" && chmod 755 "$1/bin/bakers"`;
/** The value of a credential nobody has brought yet: msb refuses to start with an unset one. */
const UNSET = 'unset';
const RUN_PATH = '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin';
/** msb sets a HOME of its own. */
const GUEST_HOME =
  'export HOME="$(getent passwd "$(id -u)" | cut -d: -f6)" PATH=' +
  shellQuote(RUN_PATH);
/** `/run` is on the VM's disk: a pid file left by a stop can name a live process, and dockerd refuses. */
const DOCKER_SCRIPT =
  'pgrep -x dockerd >/dev/null || { rm -f /var/run/docker.pid /var/run/docker/containerd/containerd.pid; exec dockerd >/var/log/dockerd.log 2>&1; }';
const RELAY_SCRIPT = `exec socat TCP-LISTEN:${TOOLS_PORT},bind=127.0.0.1,fork,reuseaddr VSOCK-CONNECT:2:${TOOLS_PORT}`;
const DOCKER_READY =
  "command -v dockerd >/dev/null && timeout 30 sh -c 'until docker info >/dev/null 2>&1; do sleep .1; done'";
/** What the image of a VM recorded without kits brought. */
const BEFORE_KITS = ['ddev', 'node'];
/** Nothing may write to the disk when it is saved. */
const QUIET_SCRIPT =
  'docker ps -q | xargs -r docker stop >/dev/null; sudo -n pkill -x dockerd; while pgrep -x dockerd >/dev/null; do sleep .2; done; sync';

export const shortHash = (text: string) =>
  createHash('sha256').update(text).digest('hex').slice(0, 12);

const launcher = fileURLToPath(
  new URL(
    import.meta.url.includes('/dist/') ? '../../launch.mjs' : '../launch.mjs',
    import.meta.url,
  ),
);
const modelOf = ({ modelApi, credentials }: VmAgent) =>
  modelApi
    ? {
        host: new URL(modelApi.target).hostname,
        names: Object.keys(credentials),
      }
    : undefined;

export const msbList =
  (msb: (args: string[]) => Promise<{ stdout: string }>): VmBackend['list'] =>
  async () =>
    (
      JSON.parse(
        (await msb(['ls', '--format', 'json'])).stdout || '[]',
      ) as Array<{ name: string; status: string }>
    ).map(({ name, status }) => ({
      name,
      running: status === 'Running',
      crashed: status === 'Crashed',
    }));

/** The kits of machine and project, refusing what an image cannot hold. */
function imageKits(
  label: string,
  options: MicrosandboxOptions,
  deps: MicrosandboxDeps,
) {
  const kits = resolveKits({
    label,
    kits: options.kits,
    kitArgs: options.kitArgs,
    ...deps.projectKits,
    linkRoot: join(deps.cachePath, 'kits'),
    // Of the image: Docker Engine, and Node from runtime-docker's.
    base: ['docker', 'node'],
  }).map(({ descriptor, dir, ...kit }) => {
    if (!descriptor || !dir)
      throw new KitError(
        `${label}: kit ${kit.ref} is no kit of the project, an addon or bakers and no local directory with a v3 mixin`,
      );
    if (descriptor.unsupported.length)
      throw new KitError(
        `${label}: kit ${kit.name} uses ${descriptor.unsupported.join(', ')}, which only sbx can apply`,
      );
    return { ...kit, descriptor, dir };
  });
  // `ddev.version` may be meant for other projects; a typo looks the same.
  const known = kits.flatMap(({ name, args }) =>
    Object.keys(args).flatMap((arg) => [arg, `${name}.${arg}`]),
  );
  for (const arg of Object.keys(options.kitArgs ?? {}))
    if (kits.length && !known.includes(arg))
      deps.logger.warn(
        {},
        `${label}: kitArgs ${arg} is an argument of no kit of this project`,
      );
  const ids = kitIds(kits);
  /** `<name>#<hash>` and its arguments each: what the image, the record and the snapshot depend on. */
  const kitKeys = ids.map((id, i) => {
    const args = Object.entries(kits[i]?.args ?? {}).map((arg) =>
      arg.join('='),
    );
    return [id, ...args].join(' ');
  });
  return { kits, ids, kitKeys };
}

/** Builds and loads each agent's VM image once; answers with its name. */
function vmImages(
  label: string,
  options: MicrosandboxOptions,
  deps: MicrosandboxDeps,
  msb: (args: string[]) => Promise<{ stdout: string }>,
  { kits, ids, kitKeys }: ReturnType<typeof imageKits>,
) {
  const images = new Map<string, Promise<string>>();
  const loadImage = async (image: string) => {
    mkdirSync(deps.cachePath, { recursive: true, mode: 0o700 });
    const tar = join(deps.cachePath, `image-${shortHash(image)}.tar`);
    try {
      await deps.exec('docker', ['save', '-o', tar, image]);
      // Without `flat` msb calls the image "not cached" for an ext4 root disk.
      await msb([
        'load',
        '-q',
        '-i',
        tar,
        '--tag',
        image,
        '--materialize',
        'flat',
      ]);
    } finally {
      rmSync(tar, { force: true });
    }
  };
  /** `image`: `base` plus the files of every kit, each built from its own recipe. */
  const layerKits = async (base: string, image: string) => {
    deps.logger.info({ image, kits: kitKeys }, `${label}: adding the kits`);
    // Without it the build would ask a registry for a base this host lacks.
    await deps.exec('docker', ['image', 'inspect', base]);
    const tags = await Promise.all(
      kits.map(async ({ name, dir, args, descriptor }, i) => {
        const tag = `bakers-kit:${shortHash(kitKeys[i] as string)}`;
        await deps.exec('docker', [
          'build',
          '-t',
          tag,
          '-f',
          join(dir, `${name}.dockerfile`),
          ...Object.entries(args).flatMap(([arg, value]) => [
            '--build-arg',
            `${descriptor.args[arg]?.buildArg}=${value}`,
          ]),
          dir,
        ]);
        return tag;
      }),
    );
    await deps.exec('docker', ['build', '-t', image, '-'], {
      input: `FROM ${base}\n${tags.map((tag) => `COPY --from=${tag} / /\n`).join('')}`,
    });
  };
  /** The configured image, or runtime-docker's for this agent plus Docker, with the kits on top; loaded without a registry. */
  const ensureImage = async (install: string | undefined) => {
    if (!options.image && !install)
      throw new Error(`${label}: the agent has no installCommand`);
    const base = `bakers-runtime:${deps.version}-${shortHash(install ?? '')}`;
    const own = `bakers-runtime-msb:${deps.version}-${shortHash(install ?? '')}-${deps.imageHash}-${deps.uid}`;
    const plain = options.image ?? own;
    const image = kits.length
      ? `${options.image ? `bakers-runtime-msb:${shortHash(options.image)}` : own}-${shortHash(kitKeys.join('\n'))}`
      : plain;
    const loaded = (
      JSON.parse(
        (await msb(['image', 'ls', '--format', 'json'])).stdout || '[]',
      ) as Array<{ reference: string }>
    ).some(({ reference }) => reference === image);
    if (loaded) return image;
    if (!options.image) {
      deps.logger.info({ image }, `${label}: building the VM image`);
      await deps
        .exec('docker', ['image', 'inspect', base])
        .catch(() =>
          deps.exec('docker', [
            'build',
            '-t',
            base,
            '--build-arg',
            `AGENT_INSTALL=${install}`,
            deps.dockerImageDir,
          ]),
        );
      await deps.exec('docker', [
        'build',
        '-t',
        plain,
        '--build-arg',
        `BASE=${base}`,
        '--build-arg',
        `RUN_UID=${deps.uid}`,
        '--build-arg',
        `RUN_GID=${deps.gid}`,
        deps.imageDir,
      ]);
    }
    if (kits.length) {
      await layerKits(plain, image);
      // Before it gets loaded under a name that says otherwise.
      assertKitsUnchanged(label, kits, ids);
    }
    await loadImage(image);
    return image;
  };
  return (install: string | undefined) => {
    const key = options.image ?? install ?? '';
    const found = images.get(key);
    if (found) return found;
    const made = ensureImage(install);
    images.set(key, made);
    made.catch(() => images.delete(key));
    return made;
  };
}

function microsandboxBackend(
  options: MicrosandboxOptions,
  deps: MicrosandboxDeps,
): VmBackend {
  const label = 'runtime-microsandbox';
  const msb = (
    args: string[],
    env: Record<string, string> = {},
    input?: string,
  ) =>
    deps.exec('msb', args, {
      env: { MSB_HOME: deps.msbHome, ...env },
      ...(input === undefined ? {} : { input }),
    });
  const resolved = imageKits(label, options, deps);
  const { kits, kitKeys } = resolved;
  const user = `${deps.uid}:${deps.gid}`;
  const file = (name: string, kind: string) =>
    join(deps.cachePath, `${name}.${kind}`);
  // In msb's own directory: a socket path has room for 108 bytes, and the cache may lie deep.
  const socketDir = join(deps.msbHome, 'bakers');
  const socketOf = (name: string) => join(socketDir, `${name}.sock`);
  const readRecord = <T>(path: string): T | undefined => {
    try {
      return JSON.parse(readFileSync(path, 'utf8'));
    } catch {
      return undefined;
    }
  };
  const writeRecord = (path: string, value: unknown) =>
    writeFileSync(path, JSON.stringify(value), { mode: 0o600 });
  /** This runner's tool server; a launch takes it along, as other runners share the cache directory. */
  let toolsPort: number | undefined;
  const secretValues = Object.fromEntries(
    Object.entries(options.secrets ?? {}).map(([k, { value }]) => [k, value]),
  );
  /** The model credentials this runner started a VM with; a restarted runner learns them from the next run. */
  const credentialsOf = new Map<string, Record<string, string>>();
  /** VMs whose dockerd and tool relay this runner brought up. */
  const booted = new Set<string>();

  const list = msbList(msb);

  const imageFor = vmImages(label, options, deps, msb, resolved);

  /** `msb create`, for a ticket's VM and the warm-up's alike. */
  const createVm = async (
    name: string,
    mounts: string[],
    agent: VmAgent,
    net: string[],
    extra: string[],
    template?: string,
  ) => {
    const source = template
      ? // It remembers the warm-up's own mount, which no ticket gets.
        ['--from-snapshot', template, '--allow-missing-resources']
      : [
          '--pull',
          'never',
          '--root-disk',
          `flat:${options.rootDisk ?? DEFAULT_ROOT_DISK}`,
          await imageFor(agent.installCommand),
        ];
    await msb(
      [
        'create',
        '-q',
        '-n',
        name,
        '-m',
        options.memory ?? DEFAULT_MEMORY,
        '-c',
        String(options.cpus ?? DEFAULT_CPUS),
        ...net,
        ...extra,
        // Without an owner a mount belongs to root inside.
        ...mounts.flatMap((mount) => {
          const path = mount.replace(/:ro$/, '');
          const ro = mount.endsWith(':ro') ? 'ro,' : '';
          return ['-v', `${path}:${path}:${ro}uid=${deps.uid},gid=${deps.gid}`];
        }),
        ...source,
      ],
      envOf(name),
    );
    // Its own kits', as others may be configured when it starts again.
    writeRecord(
      file(name, 'startup'),
      kits.flatMap(({ name: kit, descriptor }) =>
        descriptor.startup.map((entry) => ({ kit, ...entry })),
      ),
    );
  };

  /** What msb reads its secrets' values from, at create and at every start. */
  const envOf = (name: string): Record<string, string> => {
    const { names = [] } =
      readRecord<{ names: string[] }>(file(name, 'started')) ?? {};
    return {
      ...Object.fromEntries(names.map((n) => [n, UNSET])),
      ...credentialsOf.get(name),
      ...secretValues,
    };
  };
  const digestOf = (name: string) => shortHash(JSON.stringify(envOf(name)));
  const recordStart = (name: string) =>
    writeRecord(file(name, 'started'), {
      names: Object.keys(credentialsOf.get(name) ?? {}).concat(
        credentialsOf.has(name)
          ? []
          : (readRecord<{ names: string[] }>(file(name, 'started'))?.names ??
              []),
      ),
      digest: digestOf(name),
    });

  const isRunning = async (name: string) =>
    (await list()).some((vm) => vm.name === name && vm.running);
  const starting = new Map<string, Promise<void>>();
  /** Running, with dockerd and the tool relay up; callers at the same time share one start. */
  const up = (name: string) => {
    const found = starting.get(name);
    if (found) return found;
    const made = bringUp(name).finally(() => starting.delete(name));
    starting.set(name, made);
    return made;
  };
  const bringUp = async (name: string) => {
    const running = await isRunning(name);
    if (running && booted.has(name)) return;
    if (!running) {
      booted.delete(name);
      const ports = readRecord<Record<string, number>>(file(name, 'ports'));
      for (const [guest, host] of Object.entries(ports ?? {})) {
        if (await deps.portIsFree(host)) continue;
        // A taken port would keep the VM from starting.
        const next = await deps.freePort();
        await msb([
          'modify',
          name,
          '--port-rm',
          `127.0.0.1:${host}`,
          '-p',
          `127.0.0.1:${next}:${guest}`,
        ]);
        writeRecord(file(name, 'ports'), { ...ports, [guest]: next });
        (ports as Record<string, number>)[guest] = next;
      }
      try {
        await msb(['start', name], envOf(name));
        recordStart(name);
      } catch (err) {
        // Another process of this host may have started it since the listing.
        if (!(await isRunning(name))) throw err;
      }
    }
    // Detached: what `msb exec` puts in the background ends with it.
    for (const script of [DOCKER_SCRIPT, RELAY_SCRIPT])
      await msb(['exec', '-d', name, '--', 'sh', '-c', script]);
    await msb([
      'exec',
      '--no-stdin',
      name,
      '--',
      'sh',
      '-c',
      DOCKER_READY,
    ]).catch((err: unknown) =>
      deps.logger.warn(
        { sandbox: name, err: String(err) },
        `${label}: Docker does not answer in sandbox ${name}; provision_up will fail there`,
      ),
    );
    // Absent for a VM made before kits.
    const startup =
      readRecord<Array<{ kit: string; command: string[]; user?: string }>>(
        file(name, 'startup'),
      ) ?? [];
    for (const { kit, command, user: as = user } of startup)
      await msb([
        'exec',
        '--no-stdin',
        '-u',
        as,
        name,
        '--',
        'sh',
        '-c',
        `${GUEST_HOME}\nexec "$@"`,
        'sh',
        ...command,
      ]).catch((err: unknown) => {
        throw new Error(
          `${label}: kit ${kit}: its startup command failed in sandbox ${name}: ${err instanceof Error ? err.message : String(err)}`,
        );
      });
    booted.add(name);
  };

  const stop = async (name: string) => {
    booted.delete(name);
    await msb(['stop', name]);
  };
  const remove = async (name: string) => {
    booted.delete(name);
    await msb(['rm', '-f', name]);
    credentialsOf.delete(name);
    rmSync(socketOf(name), { force: true });
    if (!existsSync(deps.cachePath)) return;
    // The state file and the ticket directory are the core's.
    for (const left of readdirSync(deps.cachePath))
      if (left.startsWith(`${name}.`) && left !== `${name}.json`)
        rmSync(join(deps.cachePath, left), { force: true });
  };
  const exec: VmBackend['exec'] = async (name, script, ...args) => {
    await up(name);
    return msb([
      'exec',
      '--no-stdin',
      '-u',
      user,
      name,
      '--',
      'sh',
      '-c',
      `${GUEST_HOME}\n${script}`,
      ...(args.length ? ['sh', ...args] : []),
    ]);
  };
  /** Not through `exec`, which would bring the VM up first. */
  const commandRuns = async (name: string) =>
    (
      await msb([
        'exec',
        '--no-stdin',
        '-u',
        user,
        name,
        '--',
        'sh',
        '-c',
        // Only a held lock exits 75; any other failure is msb's or the VM's.
        `flock -xn -E 75 ${COMMAND_LOCK} true || { [ $? = 75 ] && echo held; }`,
      ])
    ).stdout.trim() === 'held';
  const netOf = (agent: VmAgent) => netArgs(options, modelOf(agent));
  /** The VM has no Git user, and an uncommitted change is gone at the next run. */
  const gitIdentity = async (): Promise<Record<string, string>> => {
    const read = async (key: string) =>
      (
        await deps
          .exec('git', ['-C', deps.configDir, 'config', key])
          .catch(() => ({ stdout: '' }))
      ).stdout.trim();
    const name = await read('user.name');
    const email = await read('user.email');
    if (!name || !email)
      deps.logger.warn(
        {},
        `${label}: the host's Git has no user.name and user.email, so \`git commit\` fails in the run; set both with \`git config --global\``,
      );
    return {
      ...(name ? { GIT_AUTHOR_NAME: name, GIT_COMMITTER_NAME: name } : {}),
      ...(email ? { GIT_AUTHOR_EMAIL: email, GIT_COMMITTER_EMAIL: email } : {}),
    };
  };
  const templateOf = (name: string) => `bakers-warm-${name}`;
  const removeCommand = (name: string) =>
    `MSB_HOME=${deps.msbHome} msb rm -f ${name}`;
  /** Whether the VM's recorded kits fit; `first`: it was made without any. */
  const kitsOf = (recorded: string[] | undefined) => {
    if (
      recorded
        ? JSON.stringify(recorded) === JSON.stringify(kitKeys)
        : kits.every(({ name }) => BEFORE_KITS.includes(name))
    )
      return 'fits';
    return recorded?.length ? 'differs' : 'first';
  };
  const client = `MSB_HOME=${shellQuote(deps.msbHome)} msb`;

  return {
    id: 'microsandbox',
    label,
    cli: 'msb',
    nodeHelp: 'put Node into the image',
    list,
    exists: async (name) => (await list()).some((vm) => vm.name === name),
    prepare: (agent) => imageFor(agent.installCommand),
    async create({ name, mounts, agent, warm }: VmSpec) {
      booted.delete(name);
      credentialsOf.set(name, agent.credentials);
      const ports: Record<string, number> = {};
      for (const slot of PORT_SLOTS) {
        let port = await deps.freePort();
        // Nothing holds a port between two calls, so the system may offer it again.
        while (Object.values(ports).includes(port))
          port = await deps.freePort();
        ports[slot] = port;
      }
      mkdirSync(socketDir, { recursive: true, mode: 0o700 });
      await createVm(
        name,
        mounts,
        agent,
        netOf(agent),
        [
          '--vsock',
          `${socketOf(name)}:${TOOLS_PORT}`,
          ...Object.entries(ports).flatMap(([guest, host]) => [
            '-p',
            `127.0.0.1:${host}:${guest}`,
          ]),
        ],
        warm && templateOf(warm),
      );
      writeRecord(file(name, 'ports'), ports);
      recordStart(name);
    },
    async start(name, agent) {
      if (agent) {
        credentialsOf.set(name, agent.credentials);
        const started = readRecord<{ digest: string }>(file(name, 'started'));
        // msb takes a secret's value only at a start.
        if (started?.digest !== digestOf(name) && (await isRunning(name))) {
          if (await commandRuns(name))
            throw new SandboxInUse(
              `a command still runs in sandbox ${name}, which needs a restart for the new model credential`,
            );
          await stop(name);
        }
      }
      await up(name);
    },
    stop,
    remove,
    exec,
    commandRuns,
    removeCommand,
    removeHelp: (name) => `Run \`${removeCommand(name)}\` once nothing uses it`,

    // This runtime changes no network rule or secret of an existing VM.
    record: ({ agent }) => ({ net: netOf(agent), kits: kitKeys }),
    // Held, not replaced: a mistyped version would cost the ticket its data. First kits replace a VM only once their image is built.
    refuse(state) {
      const recorded = state.kits as string[] | undefined;
      return kitsOf(recorded) !== 'differs'
        ? undefined
        : `sandbox ${state.name} was created with kits ${JSON.stringify(recorded)}, configured ${JSON.stringify(kitKeys)}; restore them, or remove it with \`${removeCommand(state.name)}\` to recreate it, which loses its database and uncommitted work`;
    },
    mismatch(state, { agent }) {
      if (kitsOf(state.kits as string[] | undefined) === 'first')
        return `was created without kits, configured ${JSON.stringify(kitKeys)}`;
      return sameNet(state.net as string[] | undefined, netOf(agent))
        ? undefined
        : 'was created for other hosts or secrets';
    },

    toolsUrl(hostUrl) {
      const url = new URL(hostUrl);
      toolsPort = Number(url.port);
      return `http://127.0.0.1:${TOOLS_PORT}${url.pathname === '/' ? '' : url.pathname}${url.search}`;
    },
    // msb swaps the placeholder for the value on its way to the model host.
    agentEnv: (_agent, credentials) =>
      Object.fromEntries(Object.keys(credentials).map((k) => [k, `$MSB_${k}`])),
    async prepareLaunch(name, launch, env, credentials) {
      const home = launch.homePath as string;
      // From inside: the VM can change this directory, so the host would follow a link left there.
      if (deps.bakersEntry)
        await exec(name, BAKERS_SCRIPT, home, deps.bakersEntry);
      const inside = { ...(await gitIdentity()), ...env };
      // msb sets their placeholders in every process of the VM.
      for (const k of [
        ...Object.keys(credentials),
        ...Object.keys(secretValues),
      ])
        delete inside[k];
      return {
        ...inside,
        HOME: home,
        PATH: `${home}/bin:${RUN_PATH}`,
        TMPDIR: '/tmp',
        XDG_CACHE_HOME: join(home, '.cache'),
        XDG_CONFIG_HOME: join(home, '.config'),
        XDG_DATA_HOME: join(home, '.local/share'),
      };
    },
    agentLine(name, { cwd, home, command }, env) {
      const uuid = basename(home);
      // On the VM's own disk; the launcher sends it in on stdin.
      const envFile = `/tmp/.bb-run-${uuid}.env`;
      // Beside the ticket directory, never in it: the VM must not change what the host runs.
      const plan = file(name, `${uuid}.launch`);
      writeRecord(plan, {
        putEnv: [
          'exec',
          '--stream',
          '-u',
          user,
          name,
          '--',
          'sh',
          '-c',
          'umask 077; rm -f "$1"; cat > "$1"',
          'sh',
          envFile,
        ],
        argv: [
          'exec',
          '-t',
          '-u',
          user,
          '-w',
          cwd,
          name,
          '--',
          'sh',
          '-c',
          `set -a; . ${shellQuote(envFile)}; set +a; rm -f ${shellQuote(envFile)}\nexec sh -c ${shellQuote(command)}`,
        ],
        msbHome: deps.msbHome,
        hostPath: deps.hostPath,
        // Names only: values travel in the launcher's env.
        guestKeys: Object.keys(env),
        ...(toolsPort
          ? { tools: { socket: socketOf(name), port: toolsPort } }
          : {}),
      });
      return [process.execPath, launcher, plan].map(shellQuote).join(' ');
    },
    toolLine(name, cwd, envNames, command) {
      const names = envNames.filter(
        (n) => /^[A-Za-z_][A-Za-z0-9_]*$/.test(n) && !(n in secretValues),
      );
      // Values go in on stdin: `msb exec -e` would show them in the host's process list.
      const send = names
        .map(
          (n) =>
            `[ -z "\${${n}+x}" ] || printf "${n}='%s'\\n" "$(printf %s "$${n}" | sed "s/'/'\\\\\\\\''/g")"; `,
        )
        .join('');
      const inside = `${GUEST_HOME}\nset -a; eval "$(cat)"; set +a\nexec flock -s -o ${COMMAND_LOCK} sh -c ${shellQuote(command)} sh "$@"`;
      return `{ ${send}:; } | ${client} exec --stream -u ${user} -w ${shellQuote(cwd)} ${name} -- sh -c ${shellQuote(inside)} sh "$@"`;
    },
    scriptLine: (name, script) =>
      `${client} exec --no-stdin -u ${user} ${name} -- sh -c ${shellQuote(script)}`,
    async cleanupRun(uuid) {
      if (!existsSync(deps.cachePath)) return;
      // Left by a launch that never started; the launcher removes its own.
      for (const left of readdirSync(deps.cachePath))
        if (left.endsWith(`.${uuid}.launch`))
          rmSync(join(deps.cachePath, left), { force: true });
    },

    warm: {
      // A snapshot fixes the disk and what the image brought.
      variant: [
        options.rootDisk ?? DEFAULT_ROOT_DISK,
        ...(options.image
          ? []
          : [deps.version, deps.imageHash, String(deps.uid)]),
        ...kitKeys,
      ],
      // shortcut: claude only, and its version is as old as the template; widen with one template per agent.
      supports: (workload) => workload === 'claude',
      templateOf,
      listed: async (name) =>
        (
          JSON.parse(
            (await msb(['snapshot', 'list', '--format', 'json'])).stdout ||
              '[]',
          ) as Array<{ name: string }>
        ).some((group) => group.name === templateOf(name)),
      build: ({ sandbox, name, command, agent, ...w }) => {
        const template = templateOf(name);
        return buildWarm(
          {
            ...w,
            name,
            exec: deps.exec,
            logger: deps.logger,
            cachePath: deps.cachePath,
          },
          {
            label,
            template,
            create: (dir) =>
              createVm(
                sandbox,
                [dir],
                agent,
                // Without the model's credential: it runs no agent.
                netArgs(options),
                [],
              ),
            async provision(src) {
              await exec(sandbox, 'cd "$1" && exec sh -c "$2"', src, command);
            },
            async pack() {
              await exec(sandbox, QUIET_SCRIPT);
            },
            async save() {
              await stop(sandbox);
              // VMs made from the old one keep their disk (checked with msb 0.8.7).
              // shortcut: a failed create leaves no template, and tickets start cold until the next build; use a new name per build once that hurts.
              await msb(['snapshot', 'remove', template, '--all', '-q']).catch(
                () => {},
              );
              await msb([
                'snapshot',
                'create',
                template,
                '--sandbox',
                sandbox,
                '-q',
              ]);
            },
            remove: () => remove(sandbox),
          },
        );
      },
    },
  };
}

export const microsandboxRuntime = (
  options: MicrosandboxOptions,
  deps: MicrosandboxDeps,
): BbRuntime => {
  const runtime = kitGuard('runtime-microsandbox', options, deps, (o, d) =>
    vmRuntime(microsandboxBackend(o, d), o, d),
  );
  const { readPaths } = options;
  return readPaths
    ? {
        ...runtime,
        wrap: (launch) =>
          runtime.wrap({
            ...launch,
            readPaths: [...(launch.readPaths ?? []), ...readPaths],
          }),
      }
    : runtime;
};
