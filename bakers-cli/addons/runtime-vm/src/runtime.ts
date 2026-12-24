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
  DispatchBlocked,
  isDispatchBlocked,
  loadRunClone,
  matchesHost,
  saveRunClone,
  shellQuote,
  validateMountPlan,
} from '@bakers-build/core';
import {
  DEFAULT_MEMORY,
  type TicketState,
  type VmAgent,
  type VmBackend,
  type VmDeps,
  type VmOptions,
  type VmSpec,
} from './backend.js';
import { KitError } from './kits.js';
import { lockWarm, unlockWarm } from './lock.js';
import { replacing } from './replace.js';
import { holdRunning, sandboxPrefix } from './sandboxes.js';
import { defaultMaxSandboxes, ensureSlot, releaseSlot } from './slots.js';
import {
  dropWarm,
  profileCommand,
  readWarm,
  warmDir,
  warmName,
  warmState,
} from './warm.js';

/** The host cannot reclaim a guest's page cache; dropping it returns the pages (as root, via the guest's sudo). */
const TRIM_SCRIPT = "sudo -n sh -c 'sync; echo 3 > /proc/sys/vm/drop_caches'";
/** A failed warm-up is not retried sooner. */
const WARM_RETRY_MS = 3_600_000;
/** How long a ticket whose sandbox could not be set up is held before it is claimed again. */
const HOLD_MS = 5 * 60_000;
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
/** Host values that mean nothing inside the sandbox; a client on the host needs its own. */
const HOST_ONLY = (key: string) =>
  key === 'PATH' ||
  key === 'HOME' ||
  key === 'TMPDIR' ||
  key.startsWith('XDG_');

/** A launch that runs `node` as a command word needs it inside the sandbox. */
export const NEEDS_NODE = /(^|\s)node\s/;
/** A warm-up's sandbox after the prefix, as {@link warmName} spells its template; a ticket of a project WARM has no hash. */
const WARM_SANDBOX = /^warm-(.+-[0-9a-f]{8})$/;

const within = (path: string, root: string) =>
  path === root || path.startsWith(root + sep);

/** The errors of one runtime: held, not reclaimed at once, as an immediate retry fails the same way. */
export const holds =
  (label: string) =>
  (
    err: unknown,
    cause?: string,
    ended?: () => Promise<boolean>,
    needsPerson?: boolean,
  ) => {
    if (isDispatchBlocked(err) && !cause) return err;
    const until = Date.now() + HOLD_MS;
    const message = err instanceof Error ? err.message : String(err);
    return new DispatchBlocked(
      `${cause ? `${label}: ${cause}: ` : ''}${message}`,
      () => Date.now() >= until || (ended?.() ?? false),
      needsPerson,
    );
  };

/**
 * `make`s the runtime; when its kits do not work, one that holds its runs with the reason. The
 * runner and its other runtimes go on, and so do the removal and sweep of this one's VMs.
 */
export function kitGuard<O extends VmOptions, D extends VmDeps>(
  label: string,
  options: O,
  deps: D,
  make: (options: O, deps: D) => BbRuntime,
): BbRuntime {
  try {
    return make(options, deps);
  } catch (err) {
    if (!(err instanceof KitError)) throw err;
    deps.logger.warn({}, `${err.message}; the runs of ${label} are held`);
    const { kits, kitArgs, warm, ...plain } = options;
    const { projectKits, ...bare } = deps;
    const runtime = make(plain as O, bare as D);
    return {
      ...runtime,
      async wrap() {
        throw holds(label)(err);
      },
      async envCommand(worktreePath, command, envNames, key) {
        // A probe and the tunnels' recheck start nothing.
        if (key !== undefined && key !== 'ports') throw err;
        return (runtime.envCommand as NonNullable<BbRuntime['envCommand']>)(
          worktreePath,
          command,
          envNames,
          key,
        );
      },
    };
  }
}

/** One VM per ticket, reused by its runs and removed with it; `backend` brings the VM commands. */
export function vmRuntime(
  backend: VmBackend,
  options: VmOptions,
  deps: VmDeps,
): BbRuntime {
  const { label } = backend;
  for (const key of [
    ...(backend.unsupported ?? []),
    ...(backend.warm ? [] : ['warm' as const]),
  ])
    if (options[key] !== undefined)
      throw new Error(`${label}: the option ${key} is not supported here`);
  const held = holds(label);
  const trimFailed = (name: string) =>
    `${label}: page cache trim failed in ${name}`;
  const prefix = sandboxPrefix(deps.cachePath);
  const stateFile = (name: string) => join(deps.cachePath, `${name}.json`);
  const ticketDir = (name: string) => join(deps.cachePath, name);
  const nameOf = (run: RuntimeRun) => {
    if (!run.ticket) throw new Error(`${label}: the run names no ticket`);
    const name = `${prefix}${run.ticket.identifier.toLowerCase()}`;
    if (!/^[a-z0-9-]+$/.test(name) || !/^[A-Za-z0-9-]+$/.test(run.uuid))
      throw new Error(
        `${label}: invalid ticket ${JSON.stringify(run.ticket.identifier)} or run ${JSON.stringify(run.uuid)}`,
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
          // A backend's own files may stand beside the records.
          .filter((state) => typeof state.name === 'string')
      : [];
  /** What a reused sandbox may lack: both can be configured after it was made. */
  const lateHosts = [
    ...new Set([
      ...(options.network?.allow ?? []),
      ...Object.values(options.secrets ?? {}).flatMap((s) => s.hosts),
    ]),
  ];
  /** What a sandbox may reach: a ticket's, and the warm-up's alike. */
  const hosts = [...new Set([...(options.allowHosts ?? []), ...lateHosts])];
  /** Per run: the sandbox's cumulative blocked counts at its start. */
  const baselines = new Map<
    string,
    { name: string; counts: Map<string, number> }
  >();
  const limit =
    options.maxSandboxes ??
    defaultMaxSandboxes(totalmem(), options.memory ?? DEFAULT_MEMORY, label);
  /**
   * Every running bakers sandbox of the host, other runners' included; true while a client's `exec` works in
   * it, also one still booting for that command, which the listing may call stopped.
   */
  const running = async () => {
    const vms = await backend.list();
    const execs = (await deps.exec('ps', ['-Awwo', 'args='])).stdout
      .split('\n')
      .map((line) => line.trim().split(/\s+/))
      .filter(
        ([file, verb]) =>
          basename(file ?? '') === backend.cli && verb === 'exec',
      );
    return new Map(
      vms
        .filter(({ name }) => name.startsWith('bb-'))
        .map((vm) => ({
          ...vm,
          busy: execs.some((args) => args.includes(vm.name)),
        }))
        .filter((vm) => vm.busy || vm.running)
        .map((vm): [string, boolean] => [vm.name, vm.busy]),
    );
  };
  /** Claims a host-wide slot for `name`, busy with this runner for a run; false when every slot is busy. */
  const claim = async (name: string, pid?: number) => {
    const result = await ensureSlot(deps.cachePath, name, limit, {
      running,
      stop: async (other) => {
        await backend.stop(other);
      },
      pid,
      now: Date.now,
    });
    if (typeof result === 'object')
      deps.logger.info(
        { sandbox: name, stopped: result.evicted },
        `${label}: stopped the idle ${result.evicted.join(', ')} to stay within maxSandboxes (${limit})`,
      );
    return result !== 'full';
  };
  const noRoom = `${label}: ${limit} of ${limit} sandboxes run on this host (maxSandboxes)`;
  const release = (name: string, drop = false) =>
    releaseSlot(deps.cachePath, name, drop).catch((err: unknown) =>
      deps.logger.warn(
        { sandbox: name, err: String(err) },
        `${label}: could not release the slot of ${name}`,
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
          backend.warm?.variant ?? [],
          deps.projectRoot,
          deps.warmProfile,
        )
      : undefined;
  // `warm` is on for every project of the machine: one that names no profile just starts cold.
  if (options.warm && !warm && (warmCommand || deps.warmProfile))
    deps.logger.warn(
      { profile: deps.warmProfile },
      !warmCommand
        ? `${label}: the project's warm profile ${deps.warmProfile} is no provision_up profile; ticket sandboxes start cold`
        : `${label}: warm needs the project name and its Git work tree; ticket sandboxes start cold`,
    );
  let warming: Promise<void> | undefined;
  let warmFailedAt = Number.NEGATIVE_INFINITY;
  /** After a failed warm create, tickets start cold for an hour instead of failing and rebuilding each time. */
  let warmCreateFailedAt = Number.NEGATIVE_INFINITY;
  /** At most one warm-up per runtime (and per host, by its lock); never awaited by a run. */
  const startWarmUp = (name: string, agent: VmAgent) => {
    if (warming || Date.now() - warmFailedAt < WARM_RETRY_MS) return;
    const sandbox = `${prefix}warm-${name}`;
    // No room on the host: skipped like a locked warm-up, tried again with the next cold create.
    warming = (backend.warm as NonNullable<VmBackend['warm']>)
      .build({
        name,
        sandbox,
        projectRoot: deps.projectRoot as string,
        command: warmCommand as string,
        hosts,
        agent,
        claim: () => claim(sandbox, process.pid),
        release: () => release(sandbox, true),
      })
      .then((result) => {
        if (result === 'failed') warmFailedAt = Date.now();
      })
      .catch((err: unknown) => {
        warmFailedAt = Date.now();
        deps.logger.warn({ err: String(err) }, `${label}: warm-up failed`);
      })
      .finally(() => {
        warming = undefined;
      });
  };
  /** The template a new `workload` sandbox starts from, and whether it needs a rebuild. */
  const warmFor = async (workload: string) => {
    if (
      !warm ||
      !backend.warm?.supports(workload) ||
      Date.now() - warmCreateFailedAt < WARM_RETRY_MS
    )
      return undefined;
    const listed = await backend.warm.listed(warm).catch(() => false);
    return {
      name: warm,
      state: warmState(
        readWarm(deps.cachePath, warm),
        listed,
        options.warm?.maxAgeDays,
      ),
    };
  };
  // Config and env-file changes restart the runner, so one call per runtime keeps the host state in line.
  let ready = backend.ready?.();
  ready?.catch(() => {}); // wrap reports it; never an unhandled rejection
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
        `${label}: ${agent.modelApi.credentialHint}`,
        () => false,
      );
    return credentials;
  };
  const { heldBy, discard } = replacing(backend, deps, held, running);
  /** The ticket's sandbox: created and recorded once, then reused. */
  const ensureSandbox = async (
    name: string,
    launch: RuntimeLaunch,
    workload: string,
    agent: VmAgent,
  ): Promise<TicketState> => {
    const ws = launch.workspacePath;
    const clone = loadRunClone(ws);
    if (!clone)
      throw new Error(`${label}: the workspace provides no run clone`);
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
    const spec: VmSpec = { name, workload, mounts, hosts, agent };
    const listed = await backend.exists(name);
    const known = readState(name);
    if (known && listed) {
      // First: every other hold below advises a bare remove.
      const refused = backend.refuse?.(known, clone);
      if (refused)
        throw heldBy(name, `${label}: ${refused}`, { needsPerson: true });
      if (!known.workload) {
        // shortcut: a record from before workloads varied adopts the first agent that reuses it; a wrong guess fails at launch, then recreate it.
        known.workload = workload;
        writeFileSync(stateFile(name), JSON.stringify(known), { mode: 0o600 });
      }
      // Another agent's mounts differ too: let wrap name the workload, the real reason.
      if (known.workload !== workload) return known;
      const missing = mounts.filter((m) => !known.mounts.includes(m));
      const crashed = async () =>
        backend.commandRuns &&
        (await backend.list()).some((vm) => vm.name === name && vm.crashed);
      const reason = missing.length
        ? `lacks ${missing.join(', ')}`
        : (backend.mismatch?.(known, spec) ??
          ((await crashed()) ? 'has crashed' : undefined));
      if (!reason) {
        // Secrets may be configured after the sandbox was made.
        await backend.allow?.(name, lateHosts);
        return known;
      }
      if (!backend.commandRuns)
        throw heldBy(
          name,
          `${label}: sandbox ${name} ${reason}; remove it with \`${backend.removeCommand(name)}\` to recreate it`,
          { needsPerson: true },
        );
      // First: a failure here must not cost the ticket its data.
      await backend.prepare?.(agent);
      await discard(name, reason);
      rmSync(stateFile(name), { force: true });
    } else if (listed) {
      // A half-made sandbox (a failed policy step) starts over.
      await backend.remove(name);
    }
    withNode.delete(name);
    mkdirSync(join(ticketDir(name), 'runs'), { recursive: true, mode: 0o700 });
    deps.logger.info({ sandbox: name }, 'creating the ticket sandbox');
    const fromWarm = await warmFor(workload);
    let warmed = false;
    if (fromWarm && fromWarm.state !== 'absent') {
      const started = Date.now();
      try {
        await backend.create({ ...spec, warm: fromWarm.name });
        warmed = true;
        deps.logger.info(
          {
            sandbox: name,
            template: backend.warm?.templateOf(fromWarm.name),
            seconds: Math.round((Date.now() - started) / 1000),
          },
          `${label}: ticket sandbox created from the warm template`,
        );
      } catch (err) {
        // A broken template never fails the run: drop it, start cold, rebuild it.
        await backend.remove(name).catch(() => {});
        dropWarm(deps.cachePath, fromWarm.name);
        warmCreateFailedAt = Date.now();
        deps.logger.warn(
          { sandbox: name, err: String(err) },
          `${label}: warm create of ${name} from ${backend.warm?.templateOf(fromWarm.name)} failed; creating it cold`,
        );
      }
    }
    if (!warmed) await backend.create(spec);
    if (fromWarm && (fromWarm.state !== 'fresh' || !warmed))
      startWarmUp(fromWarm.name, agent);
    await backend.allow?.(name, hosts);
    if (warmed && fromWarm) {
      await backend.warm?.restored?.(name, fromWarm.name);
      if (options.trimPageCache !== false)
        await backend
          .exec(name, TRIM_SCRIPT)
          .catch((err: unknown) =>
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
      ...backend.record?.(spec),
    };
    writeFileSync(stateFile(name), JSON.stringify(state), { mode: 0o600 });
    return state;
  };

  /** The ticket branch at the host's tip in the sandbox's work tree, as a fresh run clone has it. */
  const syncBranch = async (name: string, ws: string, agent: VmAgent) => {
    const record = loadRunClone(ws);
    if (!record)
      throw new Error(`${label}: the workspace provides no run clone`);
    saveRunClone({ ...record, hostWorkspace: false });
    const { gitDir, branch, expected } = record;
    const probe = () =>
      backend.exec(name, MOUNT_PROBE, gitDir, branch, expected);
    // A directory replaced on the host (a run on another runtime in between) stays stale until a restart.
    await probe().catch(async () => {
      try {
        await backend.stop(name);
        await backend.start?.(name, agent);
        await probe();
      } catch (err) {
        throw heldBy(name, err, {
          cause: `sandbox ${name} cannot read the run's Git directory ${gitDir}`,
        });
      }
    });
    await backend.exec(name, CHECKOUT_SCRIPT, ws, gitDir);
  };

  return {
    id: backend.id,
    async prepareRun(run, agent) {
      const homePath = homeOf(run);
      mkdirSync(homePath, { recursive: true, mode: 0o700 });
      const credentials = credentialsFor(agent);
      return {
        homePath,
        env: backend.agentEnv?.(agent, credentials) ?? credentials,
      };
    },
    toolsUrl: (hostUrl) => backend.toolsUrl?.(hostUrl) ?? hostUrl,
    async wrap(launch) {
      const workload = launch.harness;
      const name = nameOf(launch.run);
      const home = homeOf(launch.run);
      if (launch.homePath !== home)
        throw new Error(`${label}: private run home was not prepared`);
      if (launch.bindPaths?.length)
        // A login file cannot follow the run inside; env files are read at start, so never released.
        throw new DispatchBlocked(
          `${label}: the run needs ${launch.bindPaths.map((b) => b.target).join(', ')} bound from the host; a sandbox takes its credential from the env, so set the agent's API key in the runner environment`,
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
        hostHome: deps.home,
      });
      const credentials = credentialsFor(launch);
      const agent: VmAgent = { ...launch, credentials };
      try {
        ready ??= backend.ready?.();
        await ready;
      } catch (err) {
        ready = undefined; // the claim after the hold tries again
        throw held(err);
      }
      const room = await claim(name, process.pid).catch((err) => {
        throw held(err);
      });
      if (!room) throw held(`${noRoom}; held`);
      try {
        // Every run: the sandbox may have been removed since the last one.
        const state = await ensureSandbox(name, launch, workload, agent).catch(
          (err) => {
            throw held(err);
          },
        );
        // A baseline that cannot be read leaves the run unwatched, never failed.
        const { blocked } = backend;
        await blocked?.counts(name).then(
          (counts) => baselines.set(launch.run.uuid, { name, counts }),
          (err: unknown) =>
            deps.logger.warn(
              { sandbox: name, err: String(err) },
              `${label}: ${blocked.source} unreadable; blocked hosts of this run are not reported`,
            ),
        );
        const created = state.workload ?? workload;
        if (created !== workload) {
          // The workload is fixed at create; removing the sandbox would lose its state.
          // Re-check on retry: the operator may have removed it meanwhile.
          throw heldBy(
            name,
            `${label}: sandbox ${name} runs the ${created} workload, this run needs ${workload}; remove it with \`${backend.removeCommand(name)}\` to recreate it`,
            { needsPerson: true },
          );
        }
        await backend.start?.(name, agent).catch((err) => {
          throw heldBy(name, err);
        });
        // The image brings the tools; an agent declares what its launch runs besides itself.
        // The declaration gates the regex, which also matches a prompt that names node.
        if (
          launch.launchRequires?.includes('node') &&
          NEEDS_NODE.test(launch.command) &&
          !withNode.has(name)
        ) {
          const found = await backend.exec(name, 'command -v node').then(
            () => true,
            () => false,
          );
          if (!found)
            throw heldBy(
              name,
              `${label}: sandbox ${name} has no node, which the agent launch needs; ${backend.nodeHelp} and remove it with \`${backend.removeCommand(name)}\``,
              { needsPerson: true },
            );
          withNode.add(name);
        }
        await syncBranch(name, launch.workspacePath, agent);
        const env: Record<string, string> = {};
        for (const [k, value] of Object.entries(launch.env))
          if (!HOST_ONLY(k)) env[k] = value;
        Object.assign(env, credentials);
        const inside = await backend.prepareLaunch(
          name,
          launch,
          env,
          credentials,
        );
        return {
          command: backend.agentLine(
            name,
            { cwd: launch.workspacePath, home, command: launch.command },
            inside,
          ),
          env: inside,
        };
      } catch (err) {
        // The conductor runs no cleanup for a failed wrap: its slot would stay busy.
        await release(name);
        throw err;
      }
    },

    ...(backend.blocked
      ? {
          async blockedHosts(run: RuntimeRun) {
            const base = baselines.get(run.uuid);
            if (!base) return [];
            const ignore = options.network?.ignore ?? [];
            return [...((await backend.blocked?.counts(base.name)) ?? [])]
              .filter(
                ([host, n]) =>
                  n > (base.counts.get(host) ?? 0) &&
                  !matchesHost(host, ignore),
              )
              .map(([host]) => host);
          },
        }
      : {}),
    async cleanup(run) {
      baselines.delete(run.uuid);
      if (!/^[A-Za-z0-9-]+$/.test(run.uuid)) return;
      await backend.cleanupRun?.(run.uuid);
      for (const { name } of states()) {
        const runDir = join(ticketDir(name), 'runs', run.uuid);
        if (options.trimPageCache !== false && existsSync(runDir))
          await holdRunning(deps.cachePath, backend.list, name, process.pid)
            .then(async (runs) => {
              // A stopped sandbox has no page cache, and the trim would start it.
              if (runs) await backend.exec(name, TRIM_SCRIPT);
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
      const listed = await backend.list();
      for (const name of names) {
        const sandbox = listed.find((s) => s.name === name);
        const kept = sandbox && backend.keep?.(sandbox);
        if (kept) throw new Error(`${label}: ${kept}`);
        if (sandbox)
          await backend.remove(name).catch((err: unknown) => {
            throw new Error(
              `${label}: could not remove sandbox ${name}: ${err instanceof Error ? err.message : String(err)}. ${backend.removeHelp(name)}`,
            );
          });
        else if (!readState(name) && !existsSync(ticketDir(name))) continue;
        await release(name, true);
        rmSync(ticketDir(name), { recursive: true, force: true });
        // The backend's records too: one removed by hand never reached its `remove`.
        if (existsSync(deps.cachePath))
          for (const left of readdirSync(deps.cachePath))
            if (left.startsWith(`${name}.`))
              rmSync(join(deps.cachePath, left), { force: true });
      }
    },
    async sweepLeftovers() {
      const busy = await running();
      const own = (await backend.list())
        .map((s) => s.name)
        .filter((name) => name.startsWith(prefix));
      const left: RuntimeLeftover[] = [];
      for (const name of own) {
        const key = name.slice(prefix.length);
        const template = WARM_SANDBOX.exec(key)?.[1];
        if (!template) {
          const worktreePath = readState(name)?.worktreePath;
          // A command works in it: an agent, or a person.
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
          await backend.remove(name);
          await release(name, true);
        } catch (err) {
          if (!stuckWarm.has(name))
            deps.logger.warn(
              { sandbox: name, err: String(err) },
              `${label}: could not remove the leftover warm-up sandbox ${name}; run \`${backend.removeCommand(name, true)}\``,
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
        throw new Error(`${label}: no sandbox for ${worktreePath} yet`);
      // A command starts a stopped sandbox; a probe (no key) runs nothing.
      if (key === 'ports') {
        // Every `ports_up` rechecks the tunnels of all worktrees: that must neither start their sandboxes nor stop others for them.
        const runs = await holdRunning(
          deps.cachePath,
          backend.list,
          state.name,
        ).catch((err: unknown) => {
          // Unknown is not stopped: the recheck keeps the tunnels.
          throw held(err);
        });
        if (!runs)
          throw new Error(
            `sandbox ${state.name} is not running; start its site first (provision_up)`,
          );
      } else if (key !== undefined && !(await claim(state.name)))
        throw new Error(`${noRoom}, all busy; try again when a run has ended`);
      else if (key !== undefined) await backend.start?.(state.name);
      const wrapped = backend.toolLine(
        state.name,
        worktreePath,
        envNames,
        command,
      );
      // Only after provision_up: after every command it would drop the cache each phpunit or link call refills.
      if (key !== 'provision_up' || options.trimPageCache === false)
        return wrapped;
      return `${wrapped}; rc=$?; ${backend.scriptLine(state.name, TRIM_SCRIPT)} >/dev/null 2>&1 || echo ${shellQuote(trimFailed(state.name))} >&2; exit $rc`;
    },
  };
}
