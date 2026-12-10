import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import {
  existsSync,
  mkdirSync,
  readdirSync,
  readFileSync,
  rmSync,
  writeFileSync,
} from 'node:fs';
import { basename, dirname, join, resolve, sep } from 'node:path';
import type {
  AgentRuntimeInfo,
  BbRuntime,
  RuntimeLaunch,
  RuntimeRun,
} from '@bakers-build/conductor/contract';
import {
  type ConductorLogger,
  DispatchBlocked,
  loadRunClone,
  saveRunClone,
  shellQuote,
} from '@bakers-build/core';
import { DDEV_PROXY_SCRIPT, ddevProxyArgs } from './ddev-proxy.js';
import { placeholderOf, syncSecrets } from './secrets.js';

export interface SbxOptions {
  /** Hosts each sandbox may reach beyond the sbx policy preset. */
  allowHosts?: string[];
  /** `sbx create -m`, e.g. `8g`. */
  memory?: string;
  /** `sbx create --cpus`. */
  cpus?: number;
  /** `sbx create -t`: the template image; it brings what the project needs inside. */
  image?: string;
  /** `sbx create --kit`, in order: mixin kits (absolute local directory, Git or OCI reference). */
  kits?: string[];
  /** `sbx create --kit-arg name=value`, one per entry. */
  kitArgs?: Record<string, string>;
  /** Run clones borrow the parent's objects (`git clone --shared`). */
  shared?: boolean;
  /** Per sandbox variable name: the real value and the hosts the sbx proxy puts it in headers for. */
  secrets?: Record<string, { value: string; hosts: string[] }>;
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
}

/** What the host keeps per ticket, outside the directory its sandbox mounts. */
interface TicketState {
  name: string;
  worktreePath: string;
  /** The parent checkout `sbx create --clone` cloned; the same path inside. */
  checkout: string;
  remote: string;
  mounts: string[];
  /** The sbx workload it was created with; absent for sandboxes made before workloads varied (claude). */
  workload?: string;
  /** The `kits` it was created with; absent for sandboxes made before kits were recorded. */
  kits?: string[];
}

// The gateway URL inside a `--static-mcp` sandbox (`MCP_GATEWAY_URL`, confirmed with sbx 0.51).
const GATEWAY_URL = 'http://mcp-gateway.docker.internal/mcp';
/** Where sbx mounts the parent repository read-only inside; the clone's `origin` stays the forge. */
const SOURCE = '/run/sandbox/source';
/**
 * The sbx workload each agent harness runs as; sbx picks it once, at `sbx create`.
 * unverified (sbx 0.51): the `codex` workload name, taken from `sbx run codex`.
 */
const WORKLOADS: Record<
  string,
  { workload: string; keys?: readonly string[] }
> = {
  claude: { workload: 'claude' },
  // Mirrors CODEX_SECRET_ENV in addon-codex, without depending on that package.
  codex: { workload: 'codex', keys: ['CODEX_API_KEY', 'OPENAI_API_KEY'] },
};
/**
 * Model API keys the sbx proxy sets as a built-in service secret; the sandbox gets DUMMY_KEY.
 * A subscription token (CLAUDE_CODE_OAUTH_TOKEN) is the exception: the proxy strips it
 * (docs/decisions/ddev-in-sbx.md, AC3), so it stays in the exec env.
 * unverified live (sbx 0.51, flags per --help): an agent authenticating through the service secret.
 */
const SERVICES: Record<string, string> = {
  ANTHROPIC_API_KEY: 'anthropic',
  OPENAI_API_KEY: 'openai',
  CODEX_API_KEY: 'openai',
};
const DUMMY_KEY = 'sk-bakers-sbx-proxy';
/** Claude asks before using a custom API key it has not approved by its last 20 characters. */
const approveDummyKey = (configDir: string, real: string) => {
  const file = join(configDir, '.claude.json');
  let state: { customApiKeyResponses?: { approved?: string[] } };
  try {
    state = JSON.parse(readFileSync(file, 'utf8'));
  } catch {
    return; // no agent state: nothing approved, nothing to swap
  }
  const responses = state.customApiKeyResponses ?? {};
  const approved = (responses.approved ?? []).filter(
    (k) => k !== real.slice(-20),
  );
  state.customApiKeyResponses = {
    ...responses,
    approved: [...new Set([...approved, DUMMY_KEY.slice(-20)])],
  };
  writeFileSync(file, JSON.stringify(state, null, 2), { mode: 0o600 });
};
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
/** Host values that mean nothing inside the sandbox; the sbx client on the host needs its own. */
const HOST_ONLY = (key: string) =>
  key === 'PATH' ||
  key === 'HOME' ||
  key === 'TMPDIR' ||
  key.startsWith('XDG_');

/** A launch that runs `node` as a command word needs it inside the sandbox. */
export const NEEDS_NODE = /(^|\s)node\s/;
/** `sbx exec` arguments that fail when the sandbox has no `node`. */
export const nodeProbe = (name: string) => [
  'exec',
  name,
  'sh',
  '-c',
  'command -v node',
];
export const noNodeCause = (name: string) =>
  `sandbox ${name} has no node, which the agent launch needs; add a Node kit to kits and remove it with \`sbx rm ${name}\``;

const shortHash = (text: string) =>
  createHash('sha256').update(text).digest('hex').slice(0, 8);
const within = (path: string, root: string) =>
  path === root || path.startsWith(root + sep);

export function sbxRuntime(options: SbxOptions, deps: SbxDeps): BbRuntime {
  const sbx = (args: string[], input?: string) =>
    deps.exec('sbx', args, input === undefined ? undefined : { input });
  // One sbx daemon can serve several conductors: names carry this conductor's scope.
  const prefix = `bb-${shortHash(resolve(deps.cachePath))}-`;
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
  /** The parent ref the sandbox fetches the ticket branch from; nothing is pushed into it. */
  const syncRef = (name: string) => `refs/bakers/sync/${name}`;
  let tools: URL | undefined;
  const secretNames = Object.keys(options.secrets ?? {});
  /** Hosts the sbx proxy fills a secret in for; each sandbox must reach them. */
  const secretHosts = [
    ...new Set(Object.values(options.secrets ?? {}).flatMap((s) => s.hosts)),
  ];
  const allow = async (name: string, hosts: string[]) => {
    for (const host of hosts)
      await sbx(['policy', 'allow', 'network', '--sandbox', name, host]);
  };
  // Config and env-file changes restart the runner, so one sync per runtime keeps sbx in line.
  let synced: Promise<void> | undefined = syncSecrets(options.secrets, deps);
  synced.catch(() => {}); // wrap reports it; never an unhandled rejection
  const ready = new Map<string, Promise<TicketState>>();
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
      `${deps.cliRoot}:ro`,
      ...(launch.writePaths ?? []),
      ...(launch.readPaths ?? [])
        .filter((path) => !within(resolve(path), resolve(ws)))
        .map((path) => `${path}:ro`),
    ];
    // unverified (sbx 0.51): `sbx ls` prints one sandbox name per row.
    const listed = (await sbx(['ls'])).stdout.split(/\s+/).includes(name);
    const known = readState(name);
    if (known && listed) {
      // Another agent's mounts differ too: let wrap name the workload, the real reason.
      if ((known.workload ?? 'claude') !== workload) return known;
      const missing = mounts.filter((m) => !known.mounts.includes(m));
      if (missing.length)
        throw new Error(
          `runtime-sbx: sandbox ${name} lacks ${missing.join(', ')}; remove it with \`sbx rm ${name}\` to recreate it`,
        );
      const kits = JSON.stringify(options.kits ?? []);
      if (JSON.stringify(known.kits ?? []) !== kits)
        throw new Error(
          `runtime-sbx: sandbox ${name} was created with kits ${JSON.stringify(known.kits ?? [])}, configured ${kits}; remove it with \`sbx rm ${name}\` to recreate it`,
        );
      // Once per runner process (`ready`): secrets may be configured after the sandbox was made.
      await allow(name, secretHosts);
      return known;
    }
    // A half-made sandbox (a failed policy or remote step) starts over.
    if (listed) await sbx(['rm', '-f', name]);
    if (basename(clone.parentGitDir) !== '.git')
      throw new Error('runtime-sbx: the parent repository has no work tree');
    const checkout = dirname(clone.parentGitDir);
    mkdirSync(join(ticketDir(name), 'runs'), { recursive: true, mode: 0o700 });
    deps.logger.info({ sandbox: name }, 'creating the ticket sandbox');
    // sbx 0.51: extra workspaces mount at their host path, `:ro` read-only; the clone inside sits at the host path, its origin is the parent's forge remote.
    await sbx([
      'create',
      '--clone',
      '--static-mcp',
      'none',
      '--name',
      name,
      ...(options.memory ? ['-m', options.memory] : []),
      ...(options.cpus ? ['--cpus', String(options.cpus)] : []),
      ...(options.image ? ['-t', options.image] : []),
      ...(options.kits ?? []).flatMap((kit) => ['--kit', kit]),
      ...Object.entries(options.kitArgs ?? {}).flatMap(([n, v]) => [
        '--kit-arg',
        `${n}=${v}`,
      ]),
      workload,
      checkout,
      ...mounts,
    ]);
    await allow(name, [
      ...new Set([...(options.allowHosts ?? []), ...secretHosts]),
    ]);
    // `--clone` registers the sandbox's Git daemon as a remote of the parent.
    const remote = (
      await deps.exec('git', [
        '--git-dir',
        clone.parentGitDir,
        'config',
        '--get',
        `remote.sandbox-${name}.url`,
      ])
    ).stdout.trim();
    if (!remote)
      throw new Error(`runtime-sbx: sbx registered no Git remote for ${name}`);
    const state = {
      name,
      worktreePath: ws,
      checkout,
      remote,
      mounts,
      workload,
      kits: options.kits ?? [],
    };
    writeFileSync(stateFile(name), JSON.stringify(state), { mode: 0o600 });
    return state;
  };

  /** The ticket branch at the host's tip inside the sandbox, as a fresh run clone has it. */
  const syncBranch = async (state: TicketState, ws: string) => {
    const record = loadRunClone(ws);
    if (!record)
      throw new Error('runtime-sbx: the workspace provides no run clone');
    const synced = {
      ...record,
      sandboxRemote: state.remote,
      sandboxSyncRef: syncRef(state.name),
      syncSource: SOURCE,
    };
    saveRunClone(synced);
    // The `--clone` daemon refuses pushes: the sandbox fetches the tip from the parent's read-only mount.
    execFileSync(
      'git',
      [
        '--git-dir',
        record.parentGitDir,
        'update-ref',
        syncRef(state.name),
        record.expected,
      ],
      { stdio: 'pipe' },
    );
    await sbx([
      'exec',
      state.name,
      'sh',
      '-c',
      [
        'set -e',
        'git -C "$3" fetch -q --no-tags "$5" "+$4:refs/bakers/sync/head"',
        'if git -C "$3" worktree list --porcelain | grep -qxF "worktree $1"; then',
        '  git -C "$1" checkout -q -f -B "$2" refs/bakers/sync/head && git -C "$1" clean -ffdq',
        'else',
        '  rm -rf "$1" && git -C "$3" worktree add -q -f -B "$2" "$1" refs/bakers/sync/head',
        'fi',
      ].join('\n'),
      'sh',
      ws,
      record.branch,
      state.checkout,
      syncRef(state.name),
      SOURCE,
    ]);
  };

  return {
    id: 'sbx',
    async prepareRun(run, agent) {
      const homePath = homeOf(run);
      mkdirSync(homePath, { recursive: true, mode: 0o700 });
      return { homePath, env: credentialsFor(agent) };
    },
    toolsUrl(hostUrl) {
      tools = new URL(hostUrl);
      return GATEWAY_URL;
    },
    async wrap(launch) {
      const agent = WORKLOADS[launch.harness];
      if (!agent)
        throw new Error(
          `runtime-sbx: agent ${launch.harness} has no sbx workload; supported: ${Object.keys(WORKLOADS).join(', ')}`,
        );
      const name = nameOf(launch.run);
      const home = homeOf(launch.run);
      if (launch.homePath !== home)
        throw new Error('runtime-sbx: private run home was not prepared');
      if (agent.keys && !agent.keys.some((k) => launch.env[k]))
        // Env files are read at start: like a missing Claude credential, never released.
        throw new DispatchBlocked(
          `runtime-sbx: set ${agent.keys.join(' or ')} in the runner environment; a ChatGPT login (auth.json) cannot reach a sandbox`,
          () => false,
        );
      if (launch.bindPaths?.length)
        throw new Error(
          `runtime-sbx: the run needs ${launch.bindPaths.map((b) => b.target).join(', ')} bound from the host; a sandbox takes its credential from the env`,
        );
      const credentials = credentialsFor(launch);
      try {
        synced ??= syncSecrets(options.secrets, deps);
        await synced;
      } catch (err) {
        synced = undefined; // the claim after the hold syncs again
        throw held(err);
      }
      if (!ready.has(name))
        ready.set(
          name,
          ensureSandbox(name, launch, agent.workload).catch((err) => {
            ready.delete(name);
            throw held(err);
          }),
        );
      const state = await ready.get(name);
      if (!state) throw new Error(`runtime-sbx: sandbox ${name} is not ready`);
      const created = state.workload ?? 'claude';
      if (created !== agent.workload) {
        // sbx picks the workload only at create; removing the sandbox would lose its state.
        // Re-check on retry: the operator may have run `sbx rm` meanwhile.
        ready.delete(name);
        const until = Date.now() + HOLD_MS;
        throw new DispatchBlocked(
          `runtime-sbx: sandbox ${name} runs the ${created} workload, this run needs ${agent.workload}; remove it with \`sbx rm ${name}\` to recreate it`,
          () => Date.now() >= until,
        );
      }
      // The image and kits bring the tools; addon-claude's launch runs its wrappers with `node`.
      // Only claude: the regex also matches a prompt that names node (as preflight decides by workload).
      if (
        agent.workload === 'claude' &&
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
      await syncBranch(state, launch.workspacePath);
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
      for (const [k, service] of Object.entries(SERVICES)) {
        const value = env[k];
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
        if (k === 'ANTHROPIC_API_KEY')
          approveDummyKey(
            env.CLAUDE_CONFIG_DIR ?? join(home, '.claude'),
            value,
          );
        env[k] = DUMMY_KEY;
      }
      // With the API key behind the proxy the token is not needed and must not enter in plain text.
      if (env.ANTHROPIC_API_KEY === DUMMY_KEY)
        delete env.CLAUDE_CODE_OAUTH_TOKEN;
      else if (env.CLAUDE_CODE_OAUTH_TOKEN)
        // A stale API-key secret would make the proxy replace the token's header.
        await sbx([
          'secret',
          'rm',
          '--force',
          '--sandbox',
          name,
          'anthropic',
        ]).catch((err: unknown) =>
          deps.logger.warn(
            { sandbox: name, err: String(err) },
            `runtime-sbx: could not remove the anthropic secret of sandbox ${name}; a stale API key there makes the proxy replace the subscription token`,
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
    },
    async cleanup(run) {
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
      for (const { name } of states())
        rmSync(join(ticketDir(name), 'runs', run.uuid), {
          recursive: true,
          force: true,
        });
    },
    async removeTicket({ worktreePath }) {
      for (const state of states()) {
        if (state.worktreePath !== worktreePath) continue;
        ready.delete(state.name);
        await sbx(['rm', '-f', state.name]);
        try {
          execFileSync(
            'git',
            [
              '--git-dir',
              join(state.checkout, '.git'),
              'update-ref',
              '-d',
              syncRef(state.name),
            ],
            { stdio: 'pipe' },
          );
        } catch (err) {
          // A parent checkout that is gone has no ref left to remove.
          deps.logger.warn(
            { sandbox: state.name, err: String(err) },
            'runtime-sbx: could not remove the sync ref',
          );
        }
        rmSync(ticketDir(state.name), { recursive: true, force: true });
        rmSync(stateFile(state.name), { force: true });
      }
    },
    envCommand(worktreePath, command, envNames) {
      const state = states().find((s) => s.worktreePath === worktreePath);
      // Never a silent host fallback: the sandbox comes with the first dispatch's wrap.
      if (!state)
        throw new Error(`runtime-sbx: no sandbox for ${worktreePath} yet`);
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
      return `${placeholders}sbx exec -w ${shellQuote(worktreePath)}${names.map((n) => ` -e ${n}`).join('')} ${shellQuote(state.name)} sh -c ${shellQuote(command)} sh "$@"`;
    },
  };
}
