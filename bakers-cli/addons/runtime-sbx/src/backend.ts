import { existsSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import {
  assertKitsUnchanged,
  DEFAULT_CPUS,
  DEFAULT_MEMORY,
  holds,
  kitArgFlags,
  kitGuard,
  kitIds,
  resolveKits,
  sameKits,
  sandboxPrefix,
  type VmAgent,
  type VmBackend,
  type VmDeps,
  type VmInfo,
  type VmOptions,
  vmRuntime,
  warmDir,
} from '@bakers-build/addon-runtime-vm';
import type { BbRuntime } from '@bakers-build/conductor/contract';
import { shellQuote } from '@bakers-build/core';
import {
  DDEV_PROXY_SCRIPT,
  DDEV_ROUTER_BIND_SCRIPT,
  DDEV_WEB_BIND_SCRIPT,
  ddevProxyArgs,
} from './ddev-proxy.js';
import { placeholderOf, syncSecrets } from './secrets.js';
import { archiveOf, templateOf, warmUp } from './warm.js';

export interface SbxOptions extends VmOptions {
  /** Run clones borrow the parent's objects (`git clone --shared`). */
  shared?: boolean;
  /** Appended to every run's prompt on this runtime (runtime slot key). */
  prompt?: string;
}

export type SbxDeps = VmDeps;

/**
 * Blocked hosts and their request counts in `sbx policy log --json`.
 * unverified (sbx documents no fields): a `blocked` list, or entries whose
 * decision/action/status says blocked or denied; host from host/domain/hostname,
 * port dropped; count from count/requests, else 1.
 */
function blockedCounts(json: string): Map<string, number> {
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

// The gateway URL inside a `--static-mcp` sandbox (`MCP_GATEWAY_URL`, confirmed with sbx 0.51).
const GATEWAY_URL = 'http://mcp-gateway.docker.internal/mcp';
/** What a sandbox gets for a key the sbx proxy carries (the harness's `proxyServices`). */
const DUMMY_KEY = 'sk-bakers-sbx-proxy';
/** Loads the warm template's image archive ($1) into the sandbox's Docker. */
const LOAD_SCRIPT = 'docker load -q -i "$1" >/dev/null';
/** Where a sandbox made with `sbx create --clone` mounts the checkout; its commits live in a clone inside. */
const CLONE_SOURCE = /^(.+):\/run\/sandbox\/source(:ro)?$/;
const listedIn = (stdout: string) =>
  (JSON.parse(stdout || '[]') ?? []) as Array<{
    name: string;
    status: string;
    /** `<host path>:<path inside>[:ro]` each. */
    mounts?: string[];
  }>;

/** The sandboxes sbx knows; `sbx exec` and `sbx ports --publish` would start a stopped one. */
export const sbxList = (exec: SbxDeps['exec']) => async (): Promise<VmInfo[]> =>
  listedIn((await exec('sbx', ['ls', '--json'])).stdout).map(
    ({ name, status, mounts }) => ({
      name,
      running: status !== 'stopped',
      mounts,
    }),
  );

/** sbx's record of the kits' startup commands at each boot. */
export const STARTUP_LOG = '/var/log/sbx-kit-startup.log';
/** The failed commands of the last boot, one line each with what it said last; sbx 0.51 itself only warns. */
export const STARTUP_FAILURE_SCRIPT = `[ -f ${STARTUP_LOG} ] || exit 0; awk '/^=== dispatcher run/ { failed = "" } /^fail / { failed = failed $0 ": " last "\\n" } { last = $0 } END { printf "%s", failed }' ${STARTUP_LOG}`;

function sbxBackend(options: SbxOptions, deps: SbxDeps): VmBackend {
  const label = 'runtime-sbx';
  const held = holds(label);
  const sbx = (args: string[], input?: string) =>
    deps.exec('sbx', args, input === undefined ? undefined : { input });
  const prefix = sandboxPrefix(deps.cachePath);
  const serverOf = (uuid: string) => `${prefix}run-${uuid}`;
  /** Host-only: the sandbox a run's server is loaded in; cleanup gets no ticket from the conductor. */
  const loadedFile = (server: string) =>
    join(deps.cachePath, `${server}.loaded`);
  let tools: URL | undefined;
  const secretNames = Object.keys(options.secrets ?? {});
  const resolved = resolveKits({
    label,
    kits: options.kits,
    kitArgs: options.kitArgs,
    ...deps.projectKits,
    linkRoot: join(deps.cachePath, 'kits'),
    // The claude kit brings Docker, and more that only sbx knows.
    base: ['docker'],
    openBase: true,
  });
  const kitArgs = kitArgFlags(options.kitArgs, deps.projectKits?.project);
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
    ...resolved.flatMap(({ ref }) => ['--kit', ref]),
    ...kitArgs.flatMap((arg) => ['--kit-arg', arg]),
  ];
  /** The values the kits get, defaults included; as given for a kit whose descriptor only sbx reads. */
  const argValues = [
    ...(resolved.every(({ descriptor }) => descriptor)
      ? []
      : kitArgs.filter(
          (flag) =>
            !resolved.some(
              ({ name, descriptor }) =>
                descriptor && flag.startsWith(`${name}.`),
            ),
        )),
    ...resolved.flatMap(({ name, descriptor, args }) =>
      descriptor
        ? Object.entries(args).map(([arg, value]) => `${name}.${arg}=${value}`)
        : [],
    ),
  ];
  const withStartup = resolved
    .filter(({ descriptor }) => descriptor?.startup.length)
    .map(({ name }) => name);
  /** Recorded per sandbox and hashed into the warm template's name: a changed local kit is noticed. */
  const kits = kitIds(resolved);
  return {
    id: 'sbx',
    label,
    cli: 'sbx',
    nodeHelp: 'add a Node kit to kits',
    list: sbxList(deps.exec),
    // sbx 0.51 prints a sandbox's name first in its row (checked on the host).
    exists: async (name) =>
      (await sbx(['ls'])).stdout.split(/\s+/).includes(name),
    async create({ name, workload, mounts, warm }) {
      assertKitsUnchanged(label, resolved, kits);
      // sbx names its agent workloads like the harness ids; an unknown one fails here.
      // sbx 0.51: extra workspaces mount at their host path, `:ro` read-only.
      await sbx([
        'create',
        '--static-mcp',
        'none',
        '--name',
        name,
        ...createFlags(warm && templateOf(warm)),
        workload,
        ...mounts,
        // Not recorded in `mounts`: a sandbox made cold must keep passing the mount check.
        ...(warm ? [`${warmDir(deps.cachePath, warm)}:ro`] : []),
      ]);
    },
    ...(withStartup.length
      ? {
          async start(name: string, agent?: VmAgent) {
            // Starts a stopped sandbox; its startup commands have ended by then.
            const { stdout } = await sbx([
              'exec',
              name,
              'sh',
              '-c',
              STARTUP_FAILURE_SCRIPT,
            ]);
            // sbx's own claude kit logs there too; its failure stays sbx's warning.
            const [failed, kit] =
              stdout
                .split('\n')
                .map((line) => [
                  line,
                  /^fail \S*?\/\d+-startup-([^/]+)\//.exec(line)?.[1] ?? '',
                ])
                .find(([, by = '']) => withStartup.includes(by)) ?? [];
            if (!failed) return;
            // The next run boots it again and so repeats the command; a command leaves it to an agent that may work in it.
            if (agent) await sbx(['stop', name]).catch(() => {});
            throw new Error(
              `${label}: kit ${kit}: its startup command failed in sandbox ${name} (${STARTUP_LOG}): ${failed}`,
            );
          },
        }
      : {}),
    async stop(name) {
      await sbx(['stop', name]);
    },
    async remove(name) {
      await sbx(['rm', '-f', name]);
    },
    exec: (name, script, ...args) =>
      sbx([
        'exec',
        name,
        'sh',
        '-c',
        script,
        ...(args.length ? ['sh', ...args] : []),
      ]),
    removeCommand: (name, force) => `sbx rm ${force ? '-f ' : ''}${name}`,
    removeHelp: (name) =>
      `Run \`sbx rm -f ${name}\`; if that fails too, run \`sbx daemon restart\` while no sandbox is in use and repeat it`,

    ready: () => syncSecrets(options.secrets, deps),
    async allow(name, hosts) {
      for (const host of hosts)
        await sbx(['policy', 'allow', 'network', '--sandbox', name, host]);
    },
    record: () => ({ kits, kitArgs: argValues }),
    refuse: ({ name, mounts }, clone) =>
      mounts.includes(clone.gitDir)
        ? undefined
        : `sandbox ${name} keeps its commits in a clone of its own, made by an older version. Save them to the ticket branch and recreate it: \`sbx exec ${name} true && git --git-dir ${shellQuote(clone.parentGitDir)} fetch --update-head-ok sandbox-${name} ${shellQuote(`${clone.branch}:${clone.branch}`)} && sbx rm ${name}\`; uncommitted files and DDEV data inside are lost`,
    mismatch(state) {
      // Absent for sandboxes made before kits were recorded.
      const recorded = (state.kits as string[] | undefined) ?? [];
      if (!sameKits(recorded, kits))
        return `was created with kits ${JSON.stringify(recorded)}, configured ${JSON.stringify(kits)}`;
      // Absent for sandboxes made before arguments were recorded: those are not held for it.
      return !state.kitArgs ||
        JSON.stringify(state.kitArgs) === JSON.stringify(argValues)
        ? undefined
        : `was created with kit arguments ${JSON.stringify(state.kitArgs)}, configured ${JSON.stringify(argValues)}`;
    },
    keep({ name, mounts }) {
      if (!mounts)
        return `\`sbx ls --json\` does not show the mounts of sandbox ${name}, so it may hold commits of its own and stays. Save them if there are any, then run \`sbx rm -f ${name}\``;
      const source = mounts
        .map((mount) => CLONE_SOURCE.exec(mount)?.[1])
        .find((path) => path !== undefined);
      return source
        ? `sandbox ${name} keeps its commits in a clone of its own, made by an older version, so it stays. Save them as local branches and remove it: \`sbx exec ${name} true && git -C ${shellQuote(source)} fetch sandbox-${name} ${shellQuote(`refs/heads/*:refs/heads/backup/${name}/*`)} && sbx rm -f ${name}\``
        : undefined;
    },

    toolsUrl(hostUrl) {
      tools = new URL(hostUrl);
      return GATEWAY_URL;
    },
    agentEnv(agent, credentials) {
      // A key the proxy carries becomes the dummy, and the other credentials stay out.
      const proxied = Object.keys(agent.proxyServices ?? {}).filter(
        (k) => credentials[k],
      );
      return proxied.length
        ? Object.fromEntries(proxied.map((k) => [k, DUMMY_KEY]))
        : credentials;
    },
    async prepareLaunch(name, launch, env, credentials) {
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
      return env;
    },
    agentLine(name, launch, env) {
      // sbx 0.51: `exec -e KEY` takes the value from the client's env, so values never reach argv.
      const command = [
        'sbx',
        'exec',
        '-it',
        '-w',
        launch.cwd,
        '-e',
        `HOME=${launch.home}`,
        ...Object.keys(env).flatMap((k) => ['-e', k]),
        name,
        'sh',
        '-c',
        launch.command,
      ];
      return command
        .map((part) =>
          /^[A-Za-z0-9_-]+$/.test(part) && part !== name
            ? part
            : shellQuote(part),
        )
        .join(' ');
    },
    toolLine(name, cwd, envNames, command) {
      // sbx 0.51: `exec -e KEY` takes the value from the client's env, so values never reach argv.
      const names = [
        ...envNames.filter((n) => !secretNames.includes(n)),
        ...secretNames,
      ].map((n) => (/^[A-Za-z_][A-Za-z0-9_]*$/.test(n) ? n : shellQuote(n)));
      // Placeholders set for sbx exec alone; the host's own value of a name never crosses.
      const placeholders = secretNames
        .map((n) => `${n}=${shellQuote(placeholderOf(n))} `)
        .join('');
      return `${placeholders}sbx exec -w ${shellQuote(cwd)}${names.map((n) => ` -e ${n}`).join('')} ${shellQuote(name)} sh -c ${shellQuote(command)} sh "$@"`;
    },
    scriptLine: (name, script) =>
      `sbx exec ${shellQuote(name)} sh -c ${shellQuote(script)}`,
    async cleanupRun(uuid) {
      const server = serverOf(uuid);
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
    },

    blocked: {
      source: 'sbx policy log',
      counts: async (name) =>
        blockedCounts(
          (await sbx(['policy', 'log', name, '--type', 'network', '--json']))
            .stdout,
        ),
    },
    warm: {
      variant: [...kits, ...argValues],
      // shortcut: claude only, the workload the template is saved from; widen once a codex sandbox is shown to start from it.
      supports: (workload) => workload === 'claude',
      templateOf,
      // sbx 0.51 lists `docker.io/<template>` with the tag in its own column.
      listed: async (name) =>
        (await sbx(['template', 'ls'])).stdout
          .split(/\s+/)
          .some((t) => t.replace(/^docker\.io\//, '') === templateOf(name)),
      build: ({ hosts, ...w }) =>
        warmUp({
          ...w,
          exec: deps.exec,
          logger: deps.logger,
          cachePath: deps.cachePath,
          createFlags: createFlags(),
          allowHosts: hosts,
          secretNames,
        }),
      async restored(vm, name) {
        const archive = archiveOf(deps.cachePath, name);
        if (existsSync(archive))
          await sbx(['exec', vm, 'sh', '-c', LOAD_SCRIPT, 'sh', archive]).catch(
            (err: unknown) =>
              deps.logger.warn(
                { sandbox: vm, err: String(err) },
                `runtime-sbx: could not load the warm image archive into ${vm}; its provision_up pulls the images`,
              ),
          );
      },
    },
  };
}

export const sbxRuntime = (options: SbxOptions, deps: SbxDeps): BbRuntime =>
  kitGuard('runtime-sbx', options, deps, (o, d) =>
    vmRuntime(sbxBackend(o, d), o, d),
  );
