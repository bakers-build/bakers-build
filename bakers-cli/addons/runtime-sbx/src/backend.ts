import { createHash } from 'node:crypto';
import {
  existsSync,
  mkdirSync,
  readdirSync,
  readFileSync,
  rmSync,
  writeFileSync,
} from 'node:fs';
import { totalmem } from 'node:os';
import { basename, join, resolve, sep } from 'node:path';
import type {
  AgentRuntimeInfo,
  BbRuntime,
  RuntimeLaunch,
  RuntimeLeftover,
  RuntimeRun,
} from '@bakers-build/conductor/contract';
import {
  type ConductorLogger,
  DispatchBlocked,
  loadRunClone,
  matchesHost,
  saveRunClone,
  shellQuote,
  validateMountPlan,
} from '@bakers-build/core';
import {
  DDEV_PROXY_SCRIPT,
  DDEV_ROUTER_BIND_SCRIPT,
  DDEV_WEB_BIND_SCRIPT,
  ddevProxyArgs,
} from './ddev-proxy.js';
import { kitIds, sameKits } from './kits.js';
import { placeholderOf, syncSecrets } from './secrets.js';
import {
  defaultMaxSandboxes,
  ensureSlot,
  holdSlot,
  releaseSlot,
} from './slots.js';
import {
  archiveOf,
  dropWarm,
  lockWarm,
  type ProvisionUp,
  profileCommand,
  readWarm,
  templateOf,
  unlockWarm,
  type WarmOptions,
  warmDir,
  warmName,
  warmState,
  warmUp,
} from './warm.js';

export interface SbxOptions {
  /** Hosts each sandbox may reach beyond the sbx policy preset. */
  allowHosts?: string[];
  /** `sbx create -m`, e.g. `16g`; default `8g`. */
  memory?: string;
  /** `sbx create --cpus`; default 4. */
  cpus?: number;
  /** Drop the guest page cache after each run and `provision_up`; default true. */
  trimPageCache?: boolean;
  /** `sbx create -t`: the template image; it brings what the project needs inside. */
  image?: string;
  /** `sbx create --kit`, in order: mixin kits (absolute local directory, Git or OCI reference; index.ts links bundled names). */
  kits?: string[];
  /** `sbx create --kit-arg name=value`, one per entry. */
  kitArgs?: Record<string, string>;
  /** Run clones borrow the parent's objects (`git clone --shared`). */
  shared?: boolean;
  /** Appended to every run's prompt on this runtime (runtime slot key). */
  prompt?: string;
  /** Per sandbox variable name: the real value and the hosts the sbx proxy puts it in headers for. */
  secrets?: Record<string, { value: string; hosts: string[] }>;
  /** Runtime slot key: `allow` joins allowHosts; a denied host outside `ignore` is logged once per run. */
  network?: { allow?: string[]; ignore?: string[] };
  /** Start new ticket sandboxes from a warm per-project template; absent: cold. */
  warm?: WarmOptions;
  /** Sandboxes running at once on this host, warm-ups included; default: what fits beside 8 GiB for the host. */
  maxSandboxes?: number;
}

/**
 * Blocked hosts and their request counts in `sbx policy log --json`.
 * unverified (sbx documents no fields): a `blocked` list, or entries whose
 * decision/action/status says blocked or denied; host from host/domain/hostname,
 * port dropped; count from count/requests, else 1.
 */
export function blockedCounts(json: string): Map<string, number> {
  const counts = new Map<string, number>();
  const verdict = /block|den/i;
  const visit = (node: unknown, blocked: boolean): void => {
    if (Array.isArray(node)) {
      for (const item of node) visit(item, blocked);
      return;
    }
    if (!node || typeof node !== 'object') return;
    const entry = node as Record<string, unknown>;
    const said = String(entry.decision ?? entry.action ?? entry.status ?? '');
    const host = entry.host ?? entry.domain ?? entry.hostname;
    if (typeof host === 'string') {
      if (said ? verdict.test(said) : blocked) {
        const key = host.toLowerCase().replace(/:\d+$/, '');
        const n = Number(entry.count ?? entry.requests ?? 1) || 1;
        counts.set(key, (counts.get(key) ?? 0) + n);
      }
      return;
    }
    for (const [key, value] of Object.entries(entry))
      visit(value, blocked || verdict.test(key));
  };
  visit(JSON.parse(json || 'null'), false);
  return counts;
}

export interface SbxDeps {
  /** `opts.env` is merged over the conductor's env; `opts.input` is written to stdin. */
  exec(
    file: string,
    args: string[],
    opts?: { env?: Record<string, string>; input?: string },
  ): Promise<{ stdout: string }>;
  logger: ConductorLogger;
  /** Ticket directories (mounted into their sandbox) and the host-only state files. */
  cachePath: string;
  /** The host CLI build the launch command runs from; mounted read-only. */
  cliRoot: string;
  /** The conductor's project name; names the warm template. */
  project?: string;
  /** The project's `hooks.provision_up`; the warm-up runs one profile of it. */
  provisionUp?: ProvisionUp | undefined;
  /** The profile the project names for it; needed unless `provisionUp` is one command. */
  warmProfile?: string | undefined;
  /** The project's Git work tree on the host; the warm-up clones it. */
  projectRoot?: string | undefined;
}

/** What the host keeps per ticket, outside the directory its sandbox mounts. */
interface TicketState {
  name: string;
  worktreePath: string;
  mounts: string[];
  /** The sbx workload (the agent's harness id) it was created with; absent in records made before workloads varied. */
  workload?: string;
  /** The `kits` it was created with; absent for sandboxes made before kits were recorded. */
  kits?: string[];
}

// The gateway URL inside a `--static-mcp` sandbox (`MCP_GATEWAY_URL`, confirmed with sbx 0.51).
const GATEWAY_URL = 'http://mcp-gateway.docker.internal/mcp';
/** What a sandbox gets for a key the sbx proxy carries (the harness's `proxyServices`). */
const DUMMY_KEY = 'sk-bakers-sbx-proxy';
/** Without them sbx gives a sandbox half the host's RAM (up to 32 GiB) and every CPU. */
const DEFAULT_MEMORY = '8g';
const DEFAULT_CPUS = 4;
/** The host cannot reclaim a guest's page cache; dropping it returns the pages (as root, via the guest's sudo). */
const TRIM_SCRIPT = "sudo -n sh -c 'sync; echo 3 > /proc/sys/vm/drop_caches'";
/** Loads the warm template's image archive ($1) into the sandbox's Docker. */
const LOAD_SCRIPT = 'docker load -q -i "$1" >/dev/null';
/** A failed warm-up is not retried sooner. */
const WARM_RETRY_MS = 3_600_000;
const trimFailed = (name: string) =>
  `runtime-sbx: page cache trim failed in ${name}`;
/** How long a ticket whose sandbox could not be set up is held before it is claimed again. */
const HOLD_MS = 5 * 60_000;
/** Held, not reclaimed at once: an immediate retry fails the same way. */
const held = (err: unknown, cause?: string) => {
  const until = Date.now() + HOLD_MS;
  const message = err instanceof Error ? err.message : String(err);
  return new DispatchBlocked(
    `${cause ? `runtime-sbx: ${cause}: ` : ''}${message}`,
    () => Date.now() >= until,
  );
};
/** Fails when the sandbox's mount of the Git directory ($1) does not show branch $2 at $3. */
const MOUNT_PROBE =
  'test "$(git --git-dir "$1" rev-parse --verify -q "refs/heads/$2")" = "$3"';
/** The work tree $1 on the VM's disk, at the tip of the mounted Git directory $2; ignored files stay. */
const CHECKOUT_SCRIPT = [
  'set -e',
  // The workspace's parents inside belong to root.
  'mkdir -p "$1" 2>/dev/null || sudo -n install -d -o "$(id -u)" -g "$(id -g)" "$1"',
  'rm -rf "$1/.git"',
  'printf "gitdir: %s\\n" "$2" > "$1/.git"',
  'git -C "$1" reset -q --hard',
  'git -C "$1" clean -ffdq',
].join('\n');
/** Host values that mean nothing inside the sandbox; the sbx client on the host needs its own. */
const HOST_ONLY = (key: string) =>
  key === 'PATH' ||
  key === 'HOME' ||
  key === 'TMPDIR' ||
  key.startsWith('XDG_');

/** A launch that runs `node` as a command word needs it inside the sandbox. */
export const NEEDS_NODE = /(^|\s)node\s/;
/** `sbx exec` arguments that fail when the sandbox has no `node`. */
const nodeProbe = (name: string) => [
  'exec',
  name,
  'sh',
  '-c',
  'command -v node',
];
const noNodeCause = (name: string) =>
  `sandbox ${name} has no node, which the agent launch needs; add a Node kit to kits and remove it with \`sbx rm ${name}\``;

/** Where a sandbox made with `sbx create --clone` mounts the checkout; its commits live in a clone inside. */
const CLONE_SOURCE = /^(.+):\/run\/sandbox\/source(:ro)?$/;
/** A warm-up's sandbox after the prefix, as {@link warmName} spells its template; a ticket of a project WARM has no hash. */
const WARM_SANDBOX = /^warm-(.+-[0-9a-f]{8})$/;

const shortHash = (text: string) =>
  createHash('sha256').update(text).digest('hex').slice(0, 8);
const within = (path: string, root: string) =>
  path === root || path.startsWith(root + sep);

const listedIn = (stdout: string) =>
  (JSON.parse(stdout || '[]') ?? []) as Array<{
    name: string;
    status: string;
    /** `<host path>:<path inside>[:ro]` each. */
    mounts?: string[];
  }>;

/** The sandboxes `sbx ls --json` (`stdout`) reports as running; `sbx exec` and `sbx ports --publish` would start any other. */
export const runningIn = (stdout: string): string[] =>
  listedIn(stdout)
    .filter((s) => s.status !== 'stopped')
    .map((s) => s.name);

/**
 * Whether `name` runs. If so, no claim stops it before the next sbx command, which would start it
 * again outside `maxSandboxes`; with a runner's `pid`, until its release.
 */
export const holdRunning = (
  deps: Pick<SbxDeps, 'exec' | 'cachePath'>,
  name: string,
  pid?: number,
) =>
  holdSlot(deps.cachePath, name, {
    runs: async () =>
      runningIn((await deps.exec('sbx', ['ls', '--json'])).stdout).includes(
        name,
      ),
    pid,
    now: Date.now,
  });

/** One sbx daemon can serve several conductors: names carry this conductor's scope. */
export const sandboxPrefix = (cachePath: string) =>
  `bb-${shortHash(resolve(cachePath))}-`;

/** The sandbox recorded for `worktreePath` (its state file), if any. */
export function sandboxFor(
  cachePath: string,
  worktreePath: string,
): string | undefined {
  const prefix = sandboxPrefix(cachePath);
  if (!existsSync(cachePath)) return undefined;
  for (const file of readdirSync(cachePath)) {
    if (!file.startsWith(prefix) || !file.endsWith('.json')) continue;
    try {
      const state = JSON.parse(readFileSync(join(cachePath, file), 'utf8'));
      if (state.worktreePath === worktreePath && typeof state.name === 'string')
        return state.name;
    } catch {
      // A half-written record names no sandbox.
    }
  }
  return undefined;
}

export function sbxRuntime(options: SbxOptions, deps: SbxDeps): BbRuntime {
  const sbx = (args: string[], input?: string) =>
    deps.exec('sbx', args, input === undefined ? undefined : { input });
  const prefix = sandboxPrefix(deps.cachePath);
  const stateFile = (name: string) => join(deps.cachePath, `${name}.json`);
  const ticketDir = (name: string) => join(deps.cachePath, name);
  const nameOf = (run: RuntimeRun) => {
    if (!run.ticket) throw new Error('runtime-sbx: the run names no ticket');
    const name = `${prefix}${run.ticket.identifier.toLowerCase()}`;
    if (!/^[a-z0-9-]+$/.test(name) || !/^[A-Za-z0-9-]+$/.test(run.uuid))
      throw new Error(
        `runtime-sbx: invalid ticket ${JSON.stringify(run.ticket.identifier)} or run ${JSON.stringify(run.uuid)}`,
      );
    return name;
  };
  const homeOf = (run: RuntimeRun) =>
    join(ticketDir(nameOf(run)), 'runs', run.uuid);
  const readState = (name: string): TicketState | undefined => {
    try {
      return JSON.parse(readFileSync(stateFile(name), 'utf8'));
    } catch {
      return undefined;
    }
  };
  const states = () =>
    existsSync(deps.cachePath)
      ? readdirSync(deps.cachePath)
          .filter((f) => f.startsWith(prefix) && f.endsWith('.json'))
          .flatMap((f) => readState(basename(f, '.json')) ?? [])
      : [];
  const serverOf = (uuid: string) => `${prefix}run-${uuid}`;
  /** Host-only: the sandbox a run's server is loaded in; cleanup gets no ticket from the conductor. */
  const loadedFile = (server: string) =>
    join(deps.cachePath, `${server}.loaded`);
  let tools: URL | undefined;
  const secretNames = Object.keys(options.secrets ?? {});
  /** Hosts the sbx proxy fills a secret in for; each sandbox must reach them. */
  const secretHosts = [
    ...new Set(Object.values(options.secrets ?? {}).flatMap((s) => s.hosts)),
  ];
  const networkAllow = options.network?.allow ?? [];
  /** Per run: the sandbox's cumulative blocked counts at its start. */
  const baselines = new Map<
    string,
    { name: string; counts: Map<string, number> }
  >();
  const policyLog = async (name: string) =>
    blockedCounts(
      (await sbx(['policy', 'log', name, '--type', 'network', '--json']))
        .stdout,
    );
  const allow = async (name: string, hosts: string[]) => {
    for (const host of hosts)
      await sbx(['policy', 'allow', 'network', '--sandbox', name, host]);
  };
  /** What a new sandbox may reach: a ticket's, and the warm-up's alike. */
  const createHosts = [
    ...new Set([
      ...(options.allowHosts ?? []),
      ...networkAllow,
      ...secretHosts,
    ]),
  ];
  /** `sbx create` flags; from a warm template its image replaces `image`. */
  const createFlags = (template?: string | false) => [
    '-m',
    options.memory ?? DEFAULT_MEMORY,
    '--cpus',
    String(options.cpus ?? DEFAULT_CPUS),
    ...(template
      ? ['--pull', 'never', '-t', template]
      : options.image
        ? ['-t', options.image]
        : []),
    ...(options.kits ?? []).flatMap((kit) => ['--kit', kit]),
    ...Object.entries(options.kitArgs ?? {}).flatMap(([n, v]) => [
      '--kit-arg',
      `${n}=${v}`,
    ]),
  ];
  /** Recorded per sandbox and hashed into the warm template's name: a changed local kit is noticed. */
  const kits = kitIds(options.kits ?? []);
  const limit =
    options.maxSandboxes ??
    defaultMaxSandboxes(totalmem(), options.memory ?? DEFAULT_MEMORY);
  /**
   * Every running bakers sandbox of the host, other runners' included; true while an `sbx exec` works in it,
   * also one still booting for that command, which sbx ls may call stopped.
   */
  const running = async () => {
    const { stdout } = await sbx(['ls', '--json']);
    const execs = (await deps.exec('ps', ['-Awwo', 'args='])).stdout
      .split('\n')
      .map((line) => line.trim().split(/\s+/))
      .filter(
        ([file, verb]) => basename(file ?? '') === 'sbx' && verb === 'exec',
      );
    const up = runningIn(stdout);
    return new Map(
      listedIn(stdout)
        .filter(({ name }) => name.startsWith('bb-'))
        .map(({ name }): [string, boolean] => [
          name,
          execs.some((args) => args.includes(name)),
        ])
        .filter(([name, busy]) => busy || up.includes(name)),
    );
  };
  /** Claims a host-wide slot for `name`, busy with this runner for a run; false when every slot is busy. */
  const claim = async (name: string, pid?: number) => {
    const result = await ensureSlot(deps.cachePath, name, limit, {
      running,
      stop: async (other) => {
        await sbx(['stop', other]);
      },
      pid,
      now: Date.now,
    });
    if (typeof result === 'object')
      deps.logger.info(
        { sandbox: name, stopped: result.evicted },
        `runtime-sbx: stopped the idle ${result.evicted.join(', ')} to stay within maxSandboxes (${limit})`,
      );
    return result !== 'full';
  };
  const noRoom = `runtime-sbx: ${limit} of ${limit} sandboxes run on this host (maxSandboxes)`;
  const release = (name: string, drop = false) =>
    releaseSlot(deps.cachePath, name, drop).catch((err: unknown) =>
      deps.logger.warn(
        { sandbox: name, err: String(err) },
        `runtime-sbx: could not release the slot of ${name}`,
      ),
    );
  const warmCommand = options.warm
    ? profileCommand(deps.provisionUp, deps.warmProfile)
    : undefined;
  /** The project's template name, when `warm` is configured and usable. */
  const warm =
    warmCommand && deps.project && deps.projectRoot
      ? warmName(
          deps.project,
          options.image,
          kits,
          deps.projectRoot,
          deps.warmProfile,
        )
      : undefined;
  // `warm` is on for every project of the machine: one that names no profile just starts cold.
  if (options.warm && !warm && (warmCommand || deps.warmProfile))
    deps.logger.warn(
      { profile: deps.warmProfile },
      !warmCommand
        ? `runtime-sbx: the project's warm profile ${deps.warmProfile} is no provision_up profile; ticket sandboxes start cold`
        : 'runtime-sbx: warm needs the project name and its Git work tree; ticket sandboxes start cold',
    );
  let warming: Promise<void> | undefined;
  let warmFailedAt = Number.NEGATIVE_INFINITY;
  /** After a failed warm create, tickets start cold for an hour instead of failing and rebuilding each time. */
  let warmCreateFailedAt = Number.NEGATIVE_INFINITY;
  /** At most one warm-up per runtime (and per host, by its lock); never awaited by a run. */
  const startWarmUp = (name: string) => {
    if (warming || Date.now() - warmFailedAt < WARM_RETRY_MS) return;
    const sandbox = `${prefix}warm-${name}`;
    // No room on the host: skipped like a locked warm-up, tried again with the next cold create.
    warming = warmUp({
      exec: deps.exec,
      logger: deps.logger,
      cachePath: deps.cachePath,
      name,
      sandbox,
      projectRoot: deps.projectRoot as string,
      command: warmCommand as string,
      createFlags: createFlags(),
      allowHosts: createHosts,
      secretNames,
      claim: () => claim(sandbox, process.pid),
      release: () => release(sandbox, true),
    })
      .then((result) => {
        if (result === 'failed') warmFailedAt = Date.now();
      })
      .catch((err: unknown) => {
        warmFailedAt = Date.now();
        deps.logger.warn({ err: String(err) }, 'runtime-sbx: warm-up failed');
      })
      .finally(() => {
        warming = undefined;
      });
  };
  /** The template a new `workload` sandbox starts from, and whether it needs a rebuild. */
  const warmFor = async (workload: string) => {
    // shortcut: claude only, the workload the template is saved from; widen once a codex sandbox is shown to start from it.
    if (
      !warm ||
      workload !== 'claude' ||
      Date.now() - warmCreateFailedAt < WARM_RETRY_MS
    )
      return undefined;
    const template = templateOf(warm);
    // sbx 0.51 lists `docker.io/<template>` with the tag in its own column.
    const listed = await sbx(['template', 'ls']).then(
      ({ stdout }) =>
        stdout
          .split(/\s+/)
          .some((t) => t.replace(/^docker\.io\//, '') === template),
      () => false,
    );
    return {
      name: warm,
      state: warmState(
        readWarm(deps.cachePath, warm),
        listed,
        options.warm?.maxAgeDays,
      ),
    };
  };
  // Config and env-file changes restart the runner, so one sync per runtime keeps sbx in line.
  let synced: Promise<void> | undefined = syncSecrets(options.secrets, deps);
  synced.catch(() => {}); // wrap reports it; never an unhandled rejection
  /** Leftover warm-up sandboxes already reported as not removable. */
  const stuckWarm = new Set<string>();
  /** Sandboxes found to have `node`; a missing one is probed again on the next claim. */
  const withNode = new Set<string>();

  const credentialsFor = (agent: AgentRuntimeInfo) => {
    const source = agent.secrets ?? {};
    const credentials: Record<string, string> = {};
    for (const k of Object.keys(agent.modelApi?.auth ?? {}))
      if (source[k]) credentials[k] = source[k] as string;
    if (agent.modelApi && Object.keys(credentials).length === 0)
      // As runtime-docker outside allowlist mode: no login file can follow the run inside.
      throw new DispatchBlocked(
        `runtime-sbx: ${agent.modelApi.credentialHint}`,
        () => false,
      );
    return credentials;
  };
  /** What the agent prepares with: a key the proxy carries becomes the dummy, and the other credentials stay out. */
  const sandboxCredentials = (agent: AgentRuntimeInfo) => {
    const credentials = credentialsFor(agent);
    const proxied = Object.keys(agent.proxyServices ?? {}).filter(
      (k) => credentials[k],
    );
    return proxied.length
      ? Object.fromEntries(proxied.map((k) => [k, DUMMY_KEY]))
      : credentials;
  };

  /** The ticket's sandbox: created and recorded once, then reused. */
  const ensureSandbox = async (
    name: string,
    launch: RuntimeLaunch,
    workload: string,
  ): Promise<TicketState> => {
    const ws = launch.workspacePath;
    const clone = loadRunClone(ws);
    if (!clone)
      throw new Error('runtime-sbx: the workspace provides no run clone');
    // Everything the run home links to: the agent's transcripts (rw) and plugins (ro).
    const mounts = [
      ticketDir(name),
      // The run's own Git directory, never its parent: that holds other tickets' clones.
      clone.gitDir,
      ...(launch.sharedObjects ? [`${launch.sharedObjects}:ro`] : []),
      `${deps.cliRoot}:ro`,
      ...(launch.writePaths ?? []),
      ...(launch.readPaths ?? [])
        .filter((path) => !within(resolve(path), resolve(ws)))
        .map((path) => `${path}:ro`),
    ];
    // sbx 0.51 prints a sandbox's name first in its row (checked on the host).
    const listed = (await sbx(['ls'])).stdout.split(/\s+/).includes(name);
    const known = readState(name);
    if (known && listed) {
      // First: every other hold below advises a bare `sbx rm`, which would lose these commits.
      if (!known.mounts.includes(clone.gitDir))
        throw new Error(
          `runtime-sbx: sandbox ${name} keeps its commits in a clone of its own, made by an older version. Save them to the ticket branch and recreate it: \`sbx exec ${name} true && git --git-dir ${shellQuote(clone.parentGitDir)} fetch --update-head-ok sandbox-${name} ${shellQuote(`${clone.branch}:${clone.branch}`)} && sbx rm ${name}\`; uncommitted files and DDEV data inside are lost`,
        );
      if (!known.workload) {
        // shortcut: a record from before workloads varied adopts the first agent that reuses it; a wrong guess fails at launch, then recreate it with `sbx rm`.
        known.workload = workload;
        writeFileSync(stateFile(name), JSON.stringify(known), { mode: 0o600 });
      }
      // Another agent's mounts differ too: let wrap name the workload, the real reason.
      if (known.workload !== workload) return known;
      const missing = mounts.filter((m) => !known.mounts.includes(m));
      if (missing.length)
        throw new Error(
          `runtime-sbx: sandbox ${name} lacks ${missing.join(', ')}; remove it with \`sbx rm ${name}\` to recreate it`,
        );
      if (!sameKits(known.kits ?? [], kits))
        throw new Error(
          `runtime-sbx: sandbox ${name} was created with kits ${JSON.stringify(known.kits ?? [])}, configured ${JSON.stringify(kits)}; remove it with \`sbx rm ${name}\` to recreate it`,
        );
      // Secrets may be configured after the sandbox was made.
      await allow(name, [...new Set([...networkAllow, ...secretHosts])]);
      return known;
    }
    // A half-made sandbox (a failed policy step) starts over.
    if (listed) await sbx(['rm', '-f', name]);
    withNode.delete(name);
    mkdirSync(join(ticketDir(name), 'runs'), { recursive: true, mode: 0o700 });
    deps.logger.info({ sandbox: name }, 'creating the ticket sandbox');
    // sbx 0.51: extra workspaces mount at their host path, `:ro` read-only.
    const create = (template?: string) =>
      sbx([
        'create',
        '--static-mcp',
        'none',
        '--name',
        name,
        ...createFlags(template && templateOf(template)),
        workload,
        ...mounts,
        // Not recorded in `mounts`: a sandbox made cold must keep passing the mount check.
        ...(template ? [`${warmDir(deps.cachePath, template)}:ro`] : []),
      ]);
    const fromWarm = await warmFor(workload);
    let warmed = false;
    if (fromWarm && fromWarm.state !== 'absent') {
      const started = Date.now();
      try {
        await create(fromWarm.name);
        warmed = true;
        deps.logger.info(
          {
            sandbox: name,
            template: templateOf(fromWarm.name),
            seconds: Math.round((Date.now() - started) / 1000),
          },
          'runtime-sbx: ticket sandbox created from the warm template',
        );
      } catch (err) {
        // A broken template never fails the run: drop it, start cold, rebuild it.
        await sbx(['rm', '-f', name]).catch(() => {});
        dropWarm(deps.cachePath, fromWarm.name);
        warmCreateFailedAt = Date.now();
        deps.logger.warn(
          { sandbox: name, err: String(err) },
          `runtime-sbx: warm create of ${name} from ${templateOf(fromWarm.name)} failed; creating it cold`,
        );
      }
    }
    if (!warmed) await create();
    if (fromWarm && (fromWarm.state !== 'fresh' || !warmed))
      startWarmUp(fromWarm.name);
    await allow(name, createHosts);
    if (warmed && fromWarm) {
      const archive = archiveOf(deps.cachePath, fromWarm.name);
      if (existsSync(archive))
        await sbx(['exec', name, 'sh', '-c', LOAD_SCRIPT, 'sh', archive]).catch(
          (err: unknown) =>
            deps.logger.warn(
              { sandbox: name, err: String(err) },
              `runtime-sbx: could not load the warm image archive into ${name}; its provision_up pulls the images`,
            ),
        );
      if (options.trimPageCache !== false)
        await sbx(['exec', name, 'sh', '-c', TRIM_SCRIPT]).catch(
          (err: unknown) =>
            deps.logger.warn(
              { sandbox: name, err: String(err) },
              trimFailed(name),
            ),
        );
    }
    const state = {
      name,
      worktreePath: ws,
      mounts,
      workload,
      kits,
    };
    writeFileSync(stateFile(name), JSON.stringify(state), { mode: 0o600 });
    return state;
  };

  /** The ticket branch at the host's tip in the sandbox's work tree, as a fresh run clone has it. */
  const syncBranch = async (name: string, ws: string) => {
    const record = loadRunClone(ws);
    if (!record)
      throw new Error('runtime-sbx: the workspace provides no run clone');
    saveRunClone({ ...record, hostWorkspace: false });
    const { gitDir, branch, expected } = record;
    const inside = (script: string, ...args: string[]) =>
      sbx(['exec', name, 'sh', '-c', script, 'sh', ...args]);
    const probe = () => inside(MOUNT_PROBE, gitDir, branch, expected);
    // A directory replaced on the host (a run on another runtime in between) stays stale until a restart.
    await probe().catch(async () => {
      try {
        await sbx(['stop', name]);
        await probe();
      } catch (err) {
        throw held(
          err,
          `sandbox ${name} cannot read the run's Git directory ${gitDir}`,
        );
      }
    });
    await inside(CHECKOUT_SCRIPT, ws, gitDir);
  };

  return {
    id: 'sbx',
    async prepareRun(run, agent) {
      const homePath = homeOf(run);
      mkdirSync(homePath, { recursive: true, mode: 0o700 });
      return { homePath, env: sandboxCredentials(agent) };
    },
    toolsUrl(hostUrl) {
      tools = new URL(hostUrl);
      return GATEWAY_URL;
    },
    async wrap(launch) {
      // sbx names its agent workloads like the harness ids; an unknown one fails at `sbx create`.
      const workload = launch.harness;
      const name = nameOf(launch.run);
      const home = homeOf(launch.run);
      if (launch.homePath !== home)
        throw new Error('runtime-sbx: private run home was not prepared');
      if (launch.bindPaths?.length)
        // A login file cannot follow the run inside; env files are read at start, so never released.
        throw new DispatchBlocked(
          `runtime-sbx: the run needs ${launch.bindPaths.map((b) => b.target).join(', ')} bound from the host; a sandbox takes its credential from the env, so set the agent's API key in the runner environment`,
          () => false,
        );
      // Before a slot is claimed or a sandbox made or reused.
      validateMountPlan({
        workspace: launch.workspacePath,
        home,
        privateState: deps.cachePath,
        cliRoot: deps.cliRoot,
        gitDir: loadRunClone(launch.workspacePath)?.gitDir,
        sharedObjects: launch.sharedObjects,
        readPaths: launch.readPaths,
        writePaths: launch.writePaths,
      });
      const credentials = credentialsFor(launch);
      try {
        synced ??= syncSecrets(options.secrets, deps);
        await synced;
      } catch (err) {
        synced = undefined; // the claim after the hold syncs again
        throw held(err);
      }
      const room = await claim(name, process.pid).catch((err) => {
        throw held(err);
      });
      if (!room) throw held(`${noRoom}; held`);
      try {
        // Every run: the sandbox may have been removed since the last one.
        const state = await ensureSandbox(name, launch, workload).catch(
          (err) => {
            throw held(err);
          },
        );
        // A baseline that cannot be read leaves the run unwatched, never failed.
        await policyLog(name).then(
          (counts) => baselines.set(launch.run.uuid, { name, counts }),
          (err: unknown) =>
            deps.logger.warn(
              { sandbox: name, err: String(err) },
              'runtime-sbx: sbx policy log unreadable; blocked hosts of this run are not reported',
            ),
        );
        const created = state.workload ?? workload;
        if (created !== workload) {
          // sbx picks the workload only at create; removing the sandbox would lose its state.
          // Re-check on retry: the operator may have run `sbx rm` meanwhile.
          const until = Date.now() + HOLD_MS;
          throw new DispatchBlocked(
            `runtime-sbx: sandbox ${name} runs the ${created} workload, this run needs ${workload}; remove it with \`sbx rm ${name}\` to recreate it`,
            () => Date.now() >= until,
          );
        }
        // The image and kits bring the tools; an agent declares what its launch runs besides itself.
        // The declaration gates the regex, which also matches a prompt that names node.
        if (
          launch.launchRequires?.includes('node') &&
          NEEDS_NODE.test(launch.command) &&
          !withNode.has(name)
        ) {
          const found = await sbx(nodeProbe(name)).then(
            () => true,
            () => false,
          );
          if (!found) {
            const until = Date.now() + HOLD_MS;
            throw new DispatchBlocked(
              `runtime-sbx: ${noNodeCause(name)}`,
              () => Date.now() >= until,
            );
          }
          withNode.add(name);
        }
        await syncBranch(name, launch.workspacePath);
        // `ports up` reaches DDEV through `sbx ports`; a sandbox without DDEV only gets an unused setting.
        await sbx(['exec', name, 'sh', '-c', DDEV_ROUTER_BIND_SCRIPT]).catch(
          (err: unknown) =>
            deps.logger.warn(
              { sandbox: name, err: String(err) },
              `runtime-sbx: could not bind the DDEV router to all interfaces in sandbox ${name}; its tunnel links will not answer`,
            ),
        );
        // A direct tunnel origin to DDEV web :80 keeps the public Host; without it links go through the router.
        await sbx([
          'exec',
          name,
          'sh',
          '-c',
          DDEV_WEB_BIND_SCRIPT,
          'sh',
          launch.workspacePath,
        ]).catch((err: unknown) =>
          deps.logger.warn(
            { sandbox: name, err: String(err) },
            `runtime-sbx: could not bind the DDEV web container to all interfaces in sandbox ${name}; its tunnel links keep the DDEV host`,
          ),
        );
        // Only with secrets: forcing the proxy on DDEV could break hosts that work by direct egress.
        if (secretNames.length)
          await sbx([
            'exec',
            name,
            'sh',
            '-c',
            DDEV_PROXY_SCRIPT,
            'sh',
            ...ddevProxyArgs(secretNames),
          ]).catch((err) => {
            throw held(err, `the DDEV proxy setup in sandbox ${name} failed`);
          });
        const token = launch.env.BAKERS_CONDUCTOR_TOKEN;
        if (tools && token) {
          const server = serverOf(launch.run.uuid);
          // Header secrets are global per host: one gateway server per run, removed at cleanup.
          await sbx(['secret', 'set', `mcp:${server}:token`], token);
          await sbx([
            'mcp',
            'add',
            server,
            '--url',
            tools.href,
            '--skip-ssrf-check',
            '--skip-auth',
            '--header',
            'Authorization: Bearer ${token}',
          ]);
          await sbx(['mcp', 'load', server, '--sandbox', name]);
          writeFileSync(loadedFile(server), name, { mode: 0o600 });
        }
        const env: Record<string, string> = {};
        for (const [k, value] of Object.entries(launch.env))
          if (!HOST_ONLY(k)) env[k] = value;
        Object.assign(env, credentials);
        // The gateway sets the real header; the agent's config still expands the name.
        if (token) env.BAKERS_CONDUCTOR_TOKEN = 'sbx-gateway';
        // A key the proxy carries goes in as the sandbox's service secret; the agent gets the dummy.
        const services = launch.proxyServices ?? {};
        const used = new Set<string>();
        for (const [k, service] of Object.entries(services)) {
          const value = credentials[k] ?? env[k];
          if (!value || value === DUMMY_KEY) continue;
          await sbx(
            ['secret', 'set', '--force', '--sandbox', name, service],
            value,
          ).catch((err) => {
            throw held(
              err,
              `sbx secret set ${service} for sandbox ${name} failed`,
            );
          });
          env[k] = DUMMY_KEY;
          used.add(service);
        }
        // With a key behind the proxy the model API's other credentials are not needed and stay out.
        if (used.size)
          for (const k of Object.keys(launch.modelApi?.auth ?? {}))
            if (env[k] !== DUMMY_KEY) delete env[k];
        // A stale service secret would make the proxy replace this run's own credential header.
        for (const service of new Set(Object.values(services)))
          if (!used.has(service))
            await sbx([
              'secret',
              'rm',
              '--force',
              '--sandbox',
              name,
              service,
            ]).catch((err: unknown) =>
              deps.logger.warn(
                { sandbox: name, err: String(err) },
                `runtime-sbx: could not remove the ${service} secret of sandbox ${name}; a stale key there makes the proxy replace this run's credential`,
              ),
            );
        // Last: a real value handed out from an env file never reaches the sandbox.
        for (const k of secretNames) env[k] = placeholderOf(k);
        // sbx 0.51: `exec -e KEY` takes the value from the client's env, so values never reach argv.
        const command = [
          'sbx',
          'exec',
          '-it',
          '-w',
          launch.workspacePath,
          '-e',
          `HOME=${home}`,
          ...Object.keys(env).flatMap((k) => ['-e', k]),
          name,
          'sh',
          '-c',
          launch.command,
        ];
        return {
          command: command
            .map((part) =>
              /^[A-Za-z0-9_-]+$/.test(part) && part !== name
                ? part
                : shellQuote(part),
            )
            .join(' '),
          env,
        };
      } catch (err) {
        // The conductor runs no cleanup for a failed wrap: its slot would stay busy.
        await release(name);
        throw err;
      }
    },

    async blockedHosts(run) {
      const base = baselines.get(run.uuid);
      if (!base) return [];
      const ignore = options.network?.ignore ?? [];
      return [...(await policyLog(base.name))]
        .filter(
          ([host, n]) =>
            n > (base.counts.get(host) ?? 0) && !matchesHost(host, ignore),
        )
        .map(([host]) => host);
    },
    async cleanup(run) {
      baselines.delete(run.uuid);
      if (!/^[A-Za-z0-9-]+$/.test(run.uuid)) return;
      const server = serverOf(run.uuid);
      // A removed server stays loaded in a running gateway; the next run's tools would collide.
      let loadedIn: string | undefined;
      try {
        loadedIn = readFileSync(loadedFile(server), 'utf8');
      } catch {
        // Never loaded: nothing to unload, nothing to warn about.
      }
      rmSync(loadedFile(server), { force: true });
      const unload = loadedIn
        ? [['mcp', 'unload', server, '--sandbox', loadedIn]]
        : [];
      for (const args of [
        ...unload,
        ['mcp', 'rm', '--force', server],
        ['secret', 'rm', '--force', `mcp:${server}:token`],
      ])
        await sbx(args).catch((err: unknown) =>
          deps.logger.warn(
            { server, err: String(err) },
            `runtime-sbx: sbx ${args.slice(0, 2).join(' ')} failed`,
          ),
        );
      for (const { name } of states()) {
        const runDir = join(ticketDir(name), 'runs', run.uuid);
        if (options.trimPageCache !== false && existsSync(runDir))
          await holdRunning(deps, name, process.pid)
            .then(async (runs) => {
              // A stopped sandbox has no page cache, and the trim would start it.
              if (runs) await sbx(['exec', name, 'sh', '-c', TRIM_SCRIPT]);
            })
            .catch((err: unknown) =>
              deps.logger.warn(
                { sandbox: name, err: String(err) },
                trimFailed(name),
              ),
            );
        // It keeps running, so its links stay up until another sandbox needs the room.
        if (existsSync(runDir)) await release(name);
        rmSync(runDir, { recursive: true, force: true });
      }
    },
    async removeTicket({ identifier, worktreePath }) {
      const names = states()
        .filter((s) => worktreePath && s.worktreePath === worktreePath)
        .map((s) => s.name);
      // A record of another worktree is another project's ticket of the same key.
      const own = `${prefix}${identifier.toLowerCase()}`;
      if (identifier && !readState(own)) names.push(own);
      if (!names.length) return;
      const listed = listedIn((await sbx(['ls', '--json'])).stdout);
      for (const name of names) {
        const sandbox = listed.find((s) => s.name === name);
        const source = sandbox?.mounts
          ?.map((mount) => CLONE_SOURCE.exec(mount)?.[1])
          .find((path) => path !== undefined);
        if (source)
          throw new Error(
            `runtime-sbx: sandbox ${name} keeps its commits in a clone of its own, made by an older version, so it stays. Save them as local branches and remove it: \`sbx exec ${name} true && git -C ${shellQuote(source)} fetch sandbox-${name} ${shellQuote(`refs/heads/*:refs/heads/backup/${name}/*`)} && sbx rm -f ${name}\``,
          );
        if (sandbox && !sandbox.mounts)
          throw new Error(
            `runtime-sbx: \`sbx ls --json\` does not show the mounts of sandbox ${name}, so it may hold commits of its own and stays. Save them if there are any, then run \`sbx rm -f ${name}\``,
          );
        if (sandbox)
          await sbx(['rm', '-f', name]).catch((err: unknown) => {
            throw new Error(
              `runtime-sbx: could not remove sandbox ${name}: ${err instanceof Error ? err.message : String(err)}. Run \`sbx rm -f ${name}\`; if that fails too, run \`sbx daemon restart\` while no sandbox is in use and repeat it`,
            );
          });
        else if (!readState(name) && !existsSync(ticketDir(name))) continue;
        await release(name, true);
        rmSync(ticketDir(name), { recursive: true, force: true });
        rmSync(stateFile(name), { force: true });
      }
    },
    async sweepLeftovers() {
      const busy = await running();
      const own = listedIn((await sbx(['ls', '--json'])).stdout)
        .map((s) => s.name)
        .filter((name) => name.startsWith(prefix));
      const left: RuntimeLeftover[] = [];
      for (const name of own) {
        const key = name.slice(prefix.length);
        const template = WARM_SANDBOX.exec(key)?.[1];
        if (!template) {
          const worktreePath = readState(name)?.worktreePath;
          // An `sbx exec` works in it: an agent, or a person.
          if (busy.get(name) !== true)
            left.push({
              identifier: key,
              ...(worktreePath ? { worktreePath } : {}),
            });
          continue;
        }
        const dir = warmDir(deps.cachePath, template);
        mkdirSync(deps.cachePath, { recursive: true, mode: 0o700 });
        // Held: a warm-up works in it.
        if (!lockWarm(dir)) continue;
        try {
          await sbx(['rm', '-f', name]);
          await release(name, true);
        } catch (err) {
          if (!stuckWarm.has(name))
            deps.logger.warn(
              { sandbox: name, err: String(err) },
              `runtime-sbx: could not remove the leftover warm-up sandbox ${name}; run \`sbx rm -f ${name}\``,
            );
          stuckWarm.add(name);
        } finally {
          unlockWarm(dir);
        }
      }
      return left;
    },
    async envCommand(worktreePath, command, envNames, key) {
      const state = states().find((s) => s.worktreePath === worktreePath);
      // Never a silent host fallback: the sandbox comes with the first dispatch's wrap.
      if (!state)
        throw new Error(`runtime-sbx: no sandbox for ${worktreePath} yet`);
      // `sbx exec` starts a stopped sandbox; a probe (no key) runs nothing.
      if (key === 'ports') {
        // Every `ports_up` rechecks the tunnels of all worktrees: that must neither start their sandboxes nor stop others for them.
        const runs = await holdRunning(deps, state.name).catch(
          (err: unknown) => {
            // Unknown is not stopped: the recheck keeps the tunnels.
            throw held(err);
          },
        );
        if (!runs)
          throw new Error(
            `sandbox ${state.name} is not running; start its site first (provision_up)`,
          );
      } else if (key !== undefined && !(await claim(state.name)))
        throw new Error(`${noRoom}, all busy; try again when a run has ended`);
      // sbx 0.51: `exec -e KEY` takes the value from the client's env, so values never reach argv.
      const names = [
        ...envNames.filter((name) => !secretNames.includes(name)),
        ...secretNames,
      ].map((name) =>
        /^[A-Za-z_][A-Za-z0-9_]*$/.test(name) ? name : shellQuote(name),
      );
      // Placeholders set for sbx exec alone; the host's own value of a name never crosses.
      const placeholders = secretNames
        .map((name) => `${name}=${shellQuote(placeholderOf(name))} `)
        .join('');
      const wrapped = `${placeholders}sbx exec -w ${shellQuote(worktreePath)}${names.map((n) => ` -e ${n}`).join('')} ${shellQuote(state.name)} sh -c ${shellQuote(command)} sh "$@"`;
      // Only after provision_up: after every command it would drop the cache each phpunit or link call refills.
      if (key !== 'provision_up' || options.trimPageCache === false)
        return wrapped;
      return `${wrapped}; rc=$?; sbx exec ${shellQuote(state.name)} sh -c ${shellQuote(TRIM_SCRIPT)} >/dev/null 2>&1 || echo ${shellQuote(trimFailed(state.name))} >&2; exit $rc`;
    },
  };
}
