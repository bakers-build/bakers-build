import { execFile } from 'node:child_process';
import {
  existsSync,
  mkdirSync,
  mkdtempSync,
  readFileSync,
  renameSync,
  rmSync,
  statSync,
  writeFileSync,
} from 'node:fs';
import { readdir, readFile, stat } from 'node:fs/promises';
import { homedir, tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { promisify } from 'node:util';
import {
  type AgentFootprint,
  type AgentPlugin,
  type AgentRunContext,
  type AgentRunIdentity,
  approvalMode,
  assertReadOnlyArgs,
  type BbAgent,
  CONDUCTOR_TOKEN_ENV,
  CONDUCTOR_TOOL_TIMEOUT_MS,
  CONDUCTOR_TOOLS_SERVER,
  ensurePlugins,
  homeKey,
  homePath,
  installCommand,
  isThreadSession,
  type KnownOptionSpec,
  lastLine,
  lock,
  type MarketplaceDeclaration,
  type PluginHarness,
  type PluginLaunch,
  type ResolvedSecurity,
  type RunEnvPolicy,
  remoteCommits,
  resolveAgentCliOptions,
  resolveSecurityOptions,
  type SandboxHost,
  type SandboxOptions,
  type SandboxPreflight,
  type SecurityMode,
  type SecurityOptions,
  sameRepo,
  systemSandboxHost,
  updatePlugins,
  validateOptionalBoolean,
} from '@bakers-build/conductor/contract';
import {
  DispatchBlocked,
  gitSandboxPaths,
  shellQuote,
  withoutGitDirs,
} from '@bakers-build/core';
import { shareLogin } from './credentials.js';
import { parseClaudeTranscript } from './footprint.js';
import {
  CLAUDE_SECRET_ENV,
  encodeClaudeProjectDir,
  prepareClaudeRun,
} from './run.js';
import { claudeInstallCommand, claudeModelApi } from './setup.js';

export { parseClaudeTranscript } from './footprint.js';
export { encodeClaudeProjectDir } from './run.js';
export { claudeInstallCommand, claudeModelApi } from './setup.js';

/** src/index.ts and dist/src/index.js both sit two levels below the package root. */
const MEASURE_WRAPPER = fileURLToPath(
  new URL(
    import.meta.url.includes('/dist/')
      ? '../../measure/claude-measure.mjs'
      : '../measure/claude-measure.mjs',
    import.meta.url,
  ),
);

const TRUST_WRAPPER = fileURLToPath(
  new URL(
    import.meta.url.includes('/dist/')
      ? '../../trust/claude-trust.mjs'
      : '../trust/claude-trust.mjs',
    import.meta.url,
  ),
);

/** Flag → value pairs; a flag the security mode already passes is skipped. */
const MEASURE_FLAGS: readonly (readonly string[])[] = [
  ['--setting-sources', 'project,local'],
  ['--settings', '.bakers/claude-measure.settings.json'],
  ['--strict-mcp-config'],
  ['--mcp-config', '{"mcpServers":{}}'],
];

const SANDBOX_DEFAULTS: Required<SandboxOptions> = {
  // No global tools: whatever a sandboxed run needs beyond its worktree comes through addon tools.
  trusted_commands: [],
  deny_read: ['~/.ssh', '~/.bakers'],
  allow_write: [],
  network: ['*'],
  mcp_servers: {},
};

/** The launch flags a security mode owns (`docs/addons/claude.md`). */
function securityFlags(
  { mode, sandbox, config }: ResolvedSecurity,
  workspacePath: string | undefined,
  pluginsOn = false,
  isolatedGit = false,
  configDir = '',
): string[] {
  if (mode === 'system') return [];
  if (mode === 'yolo') return ['--dangerously-skip-permissions'];
  if (mode === 'custom') return ['--settings', JSON.stringify(config)];
  // Git metadata only for a known workspace; the conductor always passes one.
  const git =
    workspacePath === undefined
      ? { write: [], protect: [] }
      : gitSandboxPaths(workspacePath, isolatedGit);
  const settings = {
    sandbox: {
      enabled: true,
      failIfUnavailable: true,
      allowUnsandboxedCommands: false,
      // Claude matches these like `Bash(...)` rules: a bare `git` is exact
      // and would leave `git status` sandboxed, so a name takes ` *`.
      excludedCommands: sandbox.trusted_commands.map((cmd) =>
        cmd.endsWith('*') ? cmd : `${cmd} *`,
      ),
      filesystem: {
        denyRead: sandbox.deny_read,
        allowWrite: [...sandbox.allow_write, ...git.write],
        denyWrite: git.protect,
      },
      network: { allowedDomains: sandbox.network },
    },
    disableClaudeAiConnectors: true,
    // What is allowed here runs without a prompt; anything else, such as a
    // write to the protected `.claude/`, asks the human watching the run's
    // terminal (dontAsk would deny it, and no allow rule lifts that). Every
    // Bash command is either sandboxed or a trusted command, and the Read
    // deny covers the Read tool, which the OS sandbox does not confine.
    permissions: {
      // The conductor's server binds every call to this run's worktree and project.
      allow: [
        'Bash',
        'Edit(./**)',
        'AskUserQuestion',
        `mcp__${CONDUCTOR_TOOLS_SERVER}`,
        // The plugins' skills live in the agent home, outside the worktree; `//` is absolute.
        ...(pluginsOn ? [`Read(/${join(configDir, 'plugins')}/**)`] : []),
      ],
      // Claude reads a single leading `/` as relative to the settings file;
      // the plain rule covers a file entry, `/**` a directory's contents.
      deny: sandbox.deny_read.flatMap((path) => {
        const rule = path.startsWith('/') ? `/${path}` : path;
        return [`Read(${rule})`, `Read(${rule}/**)`];
      }),
    },
  };
  return [
    '--permission-mode',
    'default',
    // The agent home's user settings enable its plugins; the person's own stay out.
    '--setting-sources',
    pluginsOn ? 'user,project,local' : 'project,local',
    '--settings',
    JSON.stringify(settings),
  ];
}

export interface ClaudeAgentOptions extends SecurityOptions {
  model?: string;
  effort?: string;
  args?: string[];
  /**
   * When true, the launch runs through `measure/claude-measure.mjs`, which
   * starts the logging proxy for the lifetime of this Claude process and
   * applies the state-group settings shipped with the addon.
   */
  measure?: boolean;
  /**
   * When true (and `measure` is not), the unchanged launch runs through
   * `claude-measure.mjs --capture`, which only logs every model request.
   */
  proxy?: boolean;
  /** False runs this agent in the user's own `~/.claude`, without the project's plugins. */
  plugins?: boolean;
  /**
   * Where the project's plugins live: `host`, the user's own `~/.claude` (the
   * default in `system` and `yolo` without an isolating runtime), or
   * `individual`, a per-marketplace agent home with pinned plugins.
   */
  home?: 'host' | 'individual';
}

const run = promisify(execFile);

/** Run `claude <args> --json` with `env`; a failure names `what` and the CLI's output. */
async function claudeJson<T = Record<string, unknown>>(
  env: NodeJS.ProcessEnv,
  what: string,
  args: string[],
  cwd?: string,
): Promise<T> {
  try {
    const { stdout } = await run('claude', [...args, '--json'], { env, cwd });
    // A list prints one multi-line document; other commands may print progress first.
    try {
      return JSON.parse(stdout);
    } catch {
      return JSON.parse(lastLine(stdout) || '{}');
    }
  } catch (error) {
    const { stderr, stdout, message } = error as {
      stderr?: string;
      stdout?: string;
      message: string;
    };
    throw new Error(
      `${what}: claude ${args.join(' ')} failed: ${(stderr || stdout || message).trim()}`,
    );
  }
}

const inConfigDir = (dir: string): NodeJS.ProcessEnv => ({
  ...process.env,
  CLAUDE_CONFIG_DIR: dir,
});

interface ListedMarketplace {
  name: string;
  url?: string;
  repo?: string;
  ref?: string;
}

interface ListedPlugin {
  id: string;
  scope: string;
  version?: string;
  enabled?: boolean;
  projectPath?: string;
}

const listMarketplaces = (env: NodeJS.ProcessEnv) =>
  claudeJson<ListedMarketplace[]>(env, 'marketplaces', [
    'plugin',
    'marketplace',
    'list',
  ]);

const listPlugins = (env: NodeJS.ProcessEnv) =>
  claudeJson<ListedPlugin[]>(env, 'plugins', ['plugin', 'list']);

const sourceOf = ({ url, repo }: ListedMarketplace) =>
  url ?? (repo && `https://github.com/${repo}`);

const isAt = (market: ListedMarketplace, url: string) => {
  const source = sourceOf(market);
  return source !== undefined && sameRepo(source) === sameRepo(url);
};

/** The run's workspace, its main checkout and that checkout's linked worktrees. */
async function projectRoots(workspacePath?: string): Promise<string[]> {
  if (workspacePath === undefined) return [];
  const listed = await run('git', [
    '-C',
    workspacePath,
    'worktree',
    'list',
    '--porcelain',
  ]).then(
    ({ stdout }) => [...stdout.matchAll(/^worktree (.+)$/gm)],
    () => [], // no Git checkout
  );
  return [workspacePath, ...listed.map((match) => match[1] as string)];
}

/**
 * Reload the files of a plugin whose marketplace moved without a new version:
 * `plugin update` compares versions only, an install elsewhere replaces the
 * shared version folder and leaves the person's own entry and options alone.
 */
async function refreshVersion(
  env: NodeJS.ProcessEnv,
  what: string,
  id: string,
): Promise<void> {
  const cwd = mkdtempSync(join(tmpdir(), 'bakers-plugin-refresh-'));
  const scoped = [id, '-s', 'project'];
  try {
    await claudeJson(env, what, ['plugin', 'install', ...scoped], cwd);
    await claudeJson(
      env,
      what,
      ['plugin', 'uninstall', ...scoped, '--keep-data'],
      cwd,
    );
  } finally {
    rmSync(cwd, { recursive: true, force: true });
  }
}

interface InstalledEntry {
  scope: string;
  projectPath?: string;
  version?: string;
  installPath?: string;
  gitCommitSha?: string;
}

/**
 * Point the project's own entries of `ids` at the version of the user entry.
 * Written here because `claude plugin update -s project` changes only the first
 * entry of the repository, which may be a removed worktree's; a run loads that
 * first entry too, so none may stay behind.
 */
function alignProjectEntries(
  configDir: string,
  ids: readonly string[],
  ofProject: (entry: InstalledEntry) => boolean,
): void {
  const file = join(configDir, 'plugins', 'installed_plugins.json');
  const state = JSON.parse(readFileSync(file, 'utf8')) as {
    plugins: Record<string, InstalledEntry[]>;
  };
  let changed = false;
  for (const id of ids) {
    const entries = state.plugins[id] ?? [];
    const user = entries.find((entry) => entry.scope === 'user');
    for (const entry of entries) {
      if (!user || !ofProject(entry) || entry.version === user.version)
        continue;
      const { version, installPath, gitCommitSha } = user;
      Object.assign(entry, { version, installPath, gitCommitSha });
      changed = true;
    }
  }
  if (!changed) return;
  const next = `${file}.${process.pid}.tmp`;
  writeFileSync(next, JSON.stringify(state, null, 2), {
    mode: statSync(file).mode,
  });
  renameSync(next, file);
}

const CLAUDE_RESERVED = [
  '--session-id',
  '--dangerously-skip-permissions',
  '--allow-dangerously-skip-permissions',
  '--permission-mode',
  '--settings',
  '--setting-sources',
  '--strict-mcp-config',
  '--mcp-config',
] as const;

/** All a read-only run gets: none of these writes a file or runs a command. */
const READ_ONLY_TOOLS =
  'Read,Glob,Grep,WebFetch,WebSearch,AskUserQuestion,Skill,TodoWrite,ToolSearch';
/** Denied too: a deny holds in subagents, and against settings that allow the tool. */
const WRITING_TOOLS = 'Bash,PowerShell,Edit,Write,NotebookEdit,Monitor';
const READ_ONLY_REFUSED = [
  '--tools',
  '--allowedTools',
  '--allowed-tools',
  '--disallowedTools',
  '--disallowed-tools',
  '--worktree',
  '-w',
] as const;

const CLAUDE_KNOWN: readonly KnownOptionSpec[] = [
  { kind: 'model', flags: ['--model'] },
  { kind: 'effort', flags: ['--effort'] },
];

export class ClaudeAgent implements BbAgent {
  readonly id = 'claude';
  readonly holdsConversation = true;
  readonly resumesConversation = true;
  readonly launchesReadOnly = true;
  readonly herdrAgent = 'claude';
  readonly secretEnv = CLAUDE_SECRET_ENV;
  readonly installCommand = claudeInstallCommand;
  readonly modelApi = claudeModelApi;
  /** The key a credential-injecting proxy can carry (Docker sbx's `anthropic` service). */
  readonly proxyServices = { ANTHROPIC_API_KEY: 'anthropic' };
  /** The launch runs claude-trust.mjs with `node` before claude. */
  readonly launchRequires = ['node'];
  private readonly args: string[];
  private readonly model: string | undefined;
  private readonly effort: string | undefined;
  readonly security: ResolvedSecurity;
  /** The sandbox's own MCP servers, strict; undefined outside the sandbox. */
  private readonly sandboxMcpServers: Record<string, unknown> | undefined;
  private readonly securityMode: SecurityMode;
  readonly runEnvPolicy: RunEnvPolicy;
  /** Set by the last launch: the conductor's server replaced the sandbox's own `bakers`. */
  private replacedBakersServer = false;
  private readonly measure: boolean;
  private readonly proxy: boolean;
  private readonly overrides: { model: boolean; effort: boolean };
  readonly pluginsDisabled: boolean;
  /** The Claude config dir runs read and write: the agent home while plugins are on. */
  configDir: string;
  private pluginsOn = false;
  private readonly homeOption: 'host' | 'individual' | undefined;
  /** Plugins go into the user's own `~/.claude` instead of an agent home. */
  private hostHome = false;

  constructor(
    options: ClaudeAgentOptions = {},
    private readonly home: string = homedir(),
  ) {
    const cli = resolveAgentCliOptions(options, CLAUDE_RESERVED, CLAUDE_KNOWN);
    this.args = cli.args;
    this.model = cli.model;
    this.effort = cli.effort;
    this.overrides = cli.overrides;
    const security = resolveSecurityOptions(options, SANDBOX_DEFAULTS);
    this.security = {
      ...security,
      sandbox: {
        ...security.sandbox,
        allow_write: withoutGitDirs(security.sandbox.allow_write),
      },
    };
    this.sandboxMcpServers =
      security.mode === 'sandbox' ? security.sandbox.mcp_servers : undefined;
    this.securityMode = security.mode;
    this.runEnvPolicy = security.runEnvPolicy;
    this.measure = validateOptionalBoolean(options.measure, 'measure') ?? false;
    this.proxy = validateOptionalBoolean(options.proxy, 'proxy') ?? false;
    this.pluginsDisabled =
      validateOptionalBoolean(options.plugins, 'plugins') === false;
    if (
      options.home !== undefined &&
      options.home !== 'host' &&
      options.home !== 'individual'
    )
      throw new Error(`home must be 'host' or 'individual'`);
    this.homeOption = options.home;
    this.configDir = join(home, '.claude');
  }

  /**
   * Choose where the project's declared marketplaces live: the user's own
   * `~/.claude` in `system`/`yolo` without an isolating runtime, else (or with
   * `home: 'individual'`) their agent home.
   */
  useMarketplaces(
    marketplaces: readonly MarketplaceDeclaration[],
    isolates = false,
  ): void {
    const hostable =
      (this.securityMode === 'system' || this.securityMode === 'yolo') &&
      !isolates;
    if (this.homeOption === 'host' && !hostable)
      throw new Error(
        `home: 'host' works only in system or yolo mode without an isolating runtime`,
      );
    if (this.pluginsDisabled || marketplaces.length === 0) return;
    if (hostable && this.homeOption !== 'individual') {
      this.hostHome = true;
      return;
    }
    this.pluginsOn = true;
    this.configDir = homePath(this.id, homeKey([...marketplaces]));
  }

  prepareRun(context: AgentRunContext) {
    return prepareClaudeRun(context, this.configDir);
  }

  async installPlugins(
    marketplaces: readonly MarketplaceDeclaration[],
    home: string,
    secrets: Readonly<Record<string, string | undefined>> = {},
    workspacePath?: string,
  ): Promise<PluginLaunch> {
    if (this.hostHome) return this.installIntoHost(marketplaces, workspacePath);
    const credentials = join(this.home, '.claude', '.credentials.json');
    const loginFile = existsSync(credentials);
    // The run gets the token through its env; the home then needs no credential file.
    // Env files and the shell are read once at start, so only a login file can heal this without a restart.
    if (!loginFile && !CLAUDE_SECRET_ENV.some((name) => secrets[name]))
      throw new DispatchBlocked(
        `claude: no login for the agent home: no credential file at ${credentials} (a keychain login cannot be shared with an agent home), and neither CLAUDE_CODE_OAUTH_TOKEN nor ANTHROPIC_API_KEY is set in the shell or a bakers env file`,
        () => existsSync(credentials),
      );
    const plugins = await ensurePlugins(
      home,
      marketplaces,
      await this.pluginHarness(inConfigDir(home), home, workspacePath),
    );
    // Every use: skip the first-run onboarding and approve the current API key;
    // the CLI wrote the rest of this file. Written only on a change, under the
    // home lock, so parallel run starts never interleave.
    const release = await lock(home);
    try {
      const state = join(home, '.claude.json');
      const seeded = existsSync(state)
        ? JSON.parse(readFileSync(state, 'utf8'))
        : {};
      const approved = secrets.ANTHROPIC_API_KEY?.slice(-20);
      if (
        seeded.hasCompletedOnboarding !== true ||
        (approved &&
          !seeded.customApiKeyResponses?.approved?.includes(approved))
      )
        writeFileSync(
          state,
          `${JSON.stringify(
            {
              ...seeded,
              hasCompletedOnboarding: true,
              ...(approved
                ? {
                    customApiKeyResponses: {
                      approved: [approved],
                      rejected: [],
                    },
                  }
                : {}),
            },
            null,
            2,
          )}\n`,
          { mode: 0o600 },
        );
    } finally {
      release();
    }
    // Every use: a token refresh inside the home replaced the link with a copy.
    if (loginFile) shareLogin(credentials, join(home, '.credentials.json'));
    return { env: { CLAUDE_CONFIG_DIR: home }, args: [], ...plugins };
  }

  /** How the shared update reads and changes the plugins of one Claude config dir. */
  private async pluginHarness(
    env: NodeJS.ProcessEnv,
    configDir: string,
    workspacePath: string | undefined,
  ): Promise<PluginHarness> {
    const roots = await projectRoots(workspacePath);
    const ofProject = ({ projectPath }: { projectPath?: string }) =>
      projectPath !== undefined &&
      roots.some(
        (root) => projectPath === root || projectPath.startsWith(`${root}/`),
      );
    const marketplaceNamed = async (url: string) =>
      (await listMarketplaces(env)).find((m) => isAt(m, url))?.name;
    return {
      installed: async () => {
        const markets = await listMarketplaces(env);
        const plugins = await listPlugins(env);
        return plugins.flatMap((plugin) => {
          const market = markets.find((m) => plugin.id.endsWith(`@${m.name}`));
          const url = market && sourceOf(market);
          return url && (plugin.scope === 'user' || ofProject(plugin))
            ? [{ url, id: plugin.id, version: plugin.version ?? 'unknown' }]
            : [];
        });
      },
      update: async ({ url, ref, plugins }, moved) => {
        let name = await marketplaceNamed(url);
        if (name)
          await claudeJson(env, url, ['plugin', 'marketplace', 'update', name]);
        else
          name = String(
            (
              await claudeJson(env, url, [
                'plugin',
                'marketplace',
                'add',
                `${url}#${ref}`,
              ])
            ).marketplace,
          );
        const listed = await listPlugins(env);
        const ids = plugins.map((plugin) => `${plugin}@${name}`);
        for (const [index, id] of ids.entries()) {
          const what = plugins[index] as string;
          if (!listed.some((p) => p.id === id && p.scope === 'user')) {
            await claudeJson(env, what, ['plugin', 'install', id]);
            continue;
          }
          const { updateOutcome } = await claudeJson(env, what, [
            'plugin',
            'update',
            id,
            '-s',
            'user',
          ]);
          if (moved && updateOutcome === 'up_to_date')
            await refreshVersion(env, what, id);
        }
        alignProjectEntries(configDir, ids, ofProject);
      },
    };
  }

  /**
   * Bring the declared plugins of the user's own `~/.claude` to the current
   * commit, adding what is missing. A marketplace at another ref and a
   * disabled plugin stay as they are, with a warning.
   */
  private async installIntoHost(
    marketplaces: readonly MarketplaceDeclaration[],
    workspacePath: string | undefined,
  ): Promise<PluginLaunch> {
    // Unset, not `~/.claude`: on macOS a set CLAUDE_CONFIG_DIR picks another keychain login.
    const { CLAUDE_CONFIG_DIR: _, ...rest } = process.env;
    const env = { ...rest, HOME: this.home };
    const harness = await this.pluginHarness(
      env,
      join(this.home, '.claude'),
      workspacePath,
    );
    const commits = await remoteCommits(marketplaces);
    // Never `ensureHome` here: it deletes an unready directory.
    const path = homePath(this.id, 'host');
    mkdirSync(dirname(path), { recursive: true });
    const release = await lock(path);
    try {
      const listed = await listMarketplaces(env);
      const installed = await listPlugins(env);
      const warnings: string[] = [];
      const unchanged = new Set<string>();
      const current: MarketplaceDeclaration[] = [];
      for (const declared of marketplaces) {
        const { url, ref, plugins } = declared;
        const found = listed.find((m) => isAt(m, url));
        const pinned = !found || found.ref === ref;
        if (!pinned)
          warnings.push(
            `marketplace ${found.name} (${url}): installed ref ${found.ref ?? 'default'}, pinned ${ref}; left unchanged (plugins: ${plugins.join(', ')})`,
          );
        const enabled: string[] = [];
        for (const plugin of plugins) {
          const id = `${plugin}@${found?.name}`;
          const own = installed.find((p) => p.id === id && p.scope === 'user');
          if (own?.enabled === false)
            warnings.push(
              `plugin ${id} is installed but disabled; left disabled`,
            );
          else if (pinned) {
            enabled.push(plugin);
            continue;
          } else if (!own)
            await claudeJson(env, plugin, ['plugin', 'install', id]);
          unchanged.add(id);
        }
        if (enabled.length) current.push({ ...declared, plugins: enabled });
      }
      const updated = await updatePlugins(
        `${path}.json`,
        current,
        commits,
        harness,
      );
      const versions = { ...updated.versions };
      if (unchanged.size)
        for (const { id, version } of await harness.installed())
          if (unchanged.has(id)) versions[id] ??= version;
      warnings.push(...(updated.warnings ?? []));
      return {
        env: {},
        args: [],
        home: 'host',
        versions,
        ...(warnings.length ? { warnings } : {}),
      };
    } finally {
      release();
    }
  }

  get launchWarnings(): readonly string[] {
    return this.replacedBakersServer
      ? [
          `sandbox.mcp_servers.${CONDUCTOR_TOOLS_SERVER} is replaced by the runner's ${CONDUCTOR_TOOLS_SERVER} server`,
        ]
      : [];
  }

  /** A measured run stays without the conductor's tools, MCP or bridge. */
  get withoutConductorTools(): boolean {
    return this.measure;
  }

  launchCommand(
    prompt: string,
    run?: AgentRunIdentity,
    workspacePath?: string,
    tools?: { url: string },
    _env?: Readonly<Record<string, string>>,
    pluginArgs: readonly string[] = [],
    isolatedGit = false,
    askApprovals = false,
    readOnly = false,
  ): string {
    if (prompt === '' && !run?.resume) {
      return 'claude';
    }
    if (readOnly) assertReadOnlyArgs(this.args, READ_ONLY_REFUSED);
    // Wait for project-declared plugins (extraKnownMarketplaces) to install
    // before the first turn; a fresh worktree otherwise starts without them.
    // A new worktree path would stop the run at Claude Code's trust dialog.
    // With plugins on, the agent home already holds the installed plugins.
    const parts = [
      // The plugins went into ~/.claude; a CLAUDE_CONFIG_DIR inherited from the conductor would hide them.
      ...(this.hostHome ? ['env', '-u', 'CLAUDE_CONFIG_DIR'] : []),
      ...(this.pluginsOn ? [] : ['CLAUDE_CODE_SYNC_PLUGIN_INSTALL=1']),
      ...(workspacePath
        ? ['node', shellQuote(TRUST_WRAPPER), shellQuote(workspacePath)]
        : []),
      ...(this.measure
        ? ['node', shellQuote(MEASURE_WRAPPER)]
        : this.proxy
          ? ['node', shellQuote(MEASURE_WRAPPER), '--capture']
          : []),
      'claude',
      ...(prompt === '' ? [] : [shellQuote(prompt)]),
    ];
    if (this.model !== undefined && !this.overrides.model) {
      parts.push('--model', shellQuote(this.model));
    }
    if (this.effort !== undefined && !this.overrides.effort) {
      parts.push('--effort', shellQuote(this.effort));
    }
    // The flags are constants; only their generated values need quoting.
    parts.push(
      ...[
        ...securityFlags(
          {
            ...this.security,
            mode: approvalMode(this.security.mode, askApprovals || readOnly),
          },
          workspacePath,
          this.pluginsOn,
          isolatedGit,
          this.configDir,
        ),
        ...this.mcpFlags(tools, readOnly),
        ...(readOnly
          ? [
              '--tools',
              READ_ONLY_TOOLS,
              '--disallowedTools',
              WRITING_TOOLS,
              '--allowedTools',
              `mcp__${CONDUCTOR_TOOLS_SERVER}`,
            ]
          : []),
      ].map((t) => (t.startsWith('--') ? t : shellQuote(t))),
    );
    // Pin the transcript's own session id to the run's UUID (BB-473), so
    // `getRunLog` can read that ONE file directly instead of scanning the
    // worktree-keyed directory by mtime — the scan is what let a
    // resumed/re-dispatched/reused worktree finalise a foreign transcript.
    if (run?.sessionId) {
      parts.push(run.resume ? '--resume' : '--session-id', run.sessionId);
    }
    parts.push(...pluginArgs.map(shellQuote), ...this.args.map(shellQuote));
    if (this.measure) {
      // The wrapper folds an inline --settings JSON into its profile file.
      for (const pair of MEASURE_FLAGS) {
        if (!parts.includes(pair[0] as string)) {
          parts.push(...pair.map(shellQuote));
        }
      }
    }
    return parts.join(' ');
  }

  /**
   * The sandbox's strict MCP config, plus the conductor's tool server when
   * the run has one. A measured run stays without MCP servers. The token is
   * referenced from the run env, which Claude expands, so it is never in argv.
   * A read-only run gets no other server, since its tools could write.
   */
  private mcpFlags(
    tools: { url: string } | undefined,
    readOnly: boolean,
  ): string[] {
    const conductor =
      tools && !this.measure
        ? {
            [CONDUCTOR_TOOLS_SERVER]: {
              type: 'http',
              url: tools.url,
              headers: { Authorization: `Bearer \${${CONDUCTOR_TOKEN_ENV}}` },
              timeout: CONDUCTOR_TOOL_TIMEOUT_MS,
            },
          }
        : {};
    this.replacedBakersServer =
      CONDUCTOR_TOOLS_SERVER in conductor &&
      Object.hasOwn(this.sandboxMcpServers ?? {}, CONDUCTOR_TOOLS_SERVER);
    const config = (servers: Record<string, unknown>) =>
      JSON.stringify({ mcpServers: servers });
    if (readOnly)
      return ['--strict-mcp-config', '--mcp-config', config(conductor)];
    if (this.sandboxMcpServers !== undefined)
      return [
        '--strict-mcp-config',
        '--mcp-config',
        config({ ...this.sandboxMcpServers, ...conductor }),
      ];
    return Object.keys(conductor).length > 0
      ? ['--mcp-config', config(conductor)]
      : [];
  }

  /**
   * `claude --session-id <uuid>` refuses to start when that session already
   * exists (BB-473 review round 2), so the conductor checks this before
   * pinning the run's own UUID — a re-dispatch of the same run would
   * otherwise mint the very id its first attempt already wrote and fail to
   * launch at all, silently (`claude` exits 0 on that error).
   */
  async sessionExists(
    worktreePath: string,
    sessionId: string,
  ): Promise<boolean> {
    const dir = join(
      this.configDir,
      'projects',
      encodeClaudeProjectDir(worktreePath),
    );
    try {
      await stat(join(dir, `${sessionId}.jsonl`));
      return true;
    } catch {
      return false;
    }
  }

  async getRunLog(
    worktreePath: string,
    run?: AgentRunIdentity,
  ): Promise<string> {
    const dir = join(
      this.configDir,
      'projects',
      encodeClaudeProjectDir(worktreePath),
    );
    const startedAtMs =
      run?.startedAt !== undefined ? new Date(run.startedAt).getTime() : null;
    // BB-473: when the run's own session id is known (pinned at launch via
    // `--session-id`), read that file directly — no directory scan, so a
    // foreign transcript (resumed run, re-dispatch, reused worktree) can
    // never be selected. AC-5: when the pinned file is missing (a run
    // dispatched before this change, or the agent never wrote it), fall
    // through to the scan below — bounded by `run.startedAt` where known —
    // instead of returning '' and turning a wrong log into no log at all.
    //
    // Round 4 (review round 3, Critical 1): the pinned file can also be
    // *stale* rather than missing — a re-dispatch omits `--session-id` (see
    // `sessionExists`) precisely because attempt 1's file already owns this
    // name, so a direct read here would silently keep returning attempt 1's
    // transcript forever. `startedAt` is re-stamped by the conductor on
    // every dispatch (`markRunning`), so a pinned file older than this
    // attempt's own start can only be a leftover from a prior attempt —
    // reject it and fall through to the scan, which is bounded by the same
    // timestamp and will find the fresh, unpinned file this attempt wrote.
    // BB-473 review round 4 (Critical 2): when the run's deterministic
    // attempt family is known, select the HIGHEST-numbered attempt whose
    // file actually exists — an IDENTITY, not the `startedAt` window below,
    // which a sibling session newer than the bound could still beat. Each
    // family member names a distinct attempt, so no staleness check is
    // needed: whichever member exists IS that attempt's own transcript.
    if (run?.attemptFamily?.length) {
      for (let i = run.attemptFamily.length - 1; i >= 0; i--) {
        try {
          return await readFile(
            join(dir, `${run.attemptFamily[i]}.jsonl`),
            'utf8',
          );
        } catch {
          // try the next, lower-numbered attempt.
        }
      }
      // AC-5: none of the family's files exist yet — a run dispatched before
      // this change, or the agent never wrote its pinned file — so fall
      // through to the scan below instead of returning ''.
    } else if (run?.sessionId) {
      try {
        const path = join(dir, `${run.sessionId}.jsonl`);
        const isStale =
          startedAtMs !== null &&
          Number.isFinite(startedAtMs) &&
          (await stat(path)).mtimeMs < startedAtMs;
        if (!isStale) {
          return await readFile(path, 'utf8');
        }
      } catch {
        // fall through to the scan.
      }
    }
    let entries: string[];
    try {
      entries = await readdir(dir);
    } catch {
      return '';
    }
    const candidates: { path: string; mtimeMs: number }[] = [];
    for (const name of entries) {
      if (!name.endsWith('.jsonl')) {
        continue;
      }
      const full = join(dir, name);
      try {
        const s = await stat(full);
        if (
          startedAtMs !== null &&
          Number.isFinite(startedAtMs) &&
          s.mtimeMs < startedAtMs
        ) {
          continue;
        }
        candidates.push({ path: full, mtimeMs: s.mtimeMs });
      } catch {
        // entry vanished between readdir and stat — skip.
      }
    }
    candidates.sort((a, b) => b.mtimeMs - a.mtimeMs);
    for (const { path } of candidates) {
      try {
        const log = await readFile(path, 'utf8');
        if (!isThreadSession(log)) return log;
      } catch {
        return '';
      }
    }
    return '';
  }

  parseFootprint(log: string): AgentFootprint {
    return parseClaudeTranscript(log);
  }

  /** Linux needs bwrap, socat and a user namespace; macOS ships Seatbelt. */
  async sandboxPreflight(
    host: SandboxHost = systemSandboxHost(),
  ): Promise<SandboxPreflight> {
    if (this.securityMode !== 'sandbox' || host.platform !== 'linux') {
      return { ok: true };
    }
    const missing = [
      ['bwrap', 'bubblewrap'],
      ['socat', 'socat'],
    ].filter(([bin]) => !host.onPath(bin as string));
    if (missing.length > 0) {
      const pkgs = missing.map(([, pkg]) => pkg as string);
      return {
        ok: false,
        cause: `${missing.map(([bin]) => bin).join(' and ')} not found`,
        // The running agent session only finds the new tools after a restart.
        fix: `install ${pkgs.join(' and ')} with ${installCommand(host, pkgs)}, then restart the agent session`,
      };
    }
    // The namespaces Claude's sandbox needs: user (unprivileged) and net.
    const probe = await host.run('bwrap', [
      '--unshare-user',
      '--unshare-net',
      '--die-with-parent',
      '--ro-bind',
      '/',
      '/',
      'true',
    ]);
    return probe.ok
      ? { ok: true }
      : {
          ok: false,
          cause: `bwrap cannot set up its sandbox: ${lastLine(probe.stderr)}`,
          fix: 'allow unprivileged user namespaces on this host, or run the runner where they are allowed',
        };
  }
}

/** Config-facing factory: `claudeAgent({ model: 'claude-opus-4-8' })`. */
export function claudeAgent(options: ClaudeAgentOptions = {}): AgentPlugin {
  const agent = new ClaudeAgent(options);
  return {
    kind: 'agent',
    id: 'claude',
    requiredModules: [],
    permissions: agent.security.report,
    secretEnv: agent.secretEnv,
    async createAgent(config) {
      agent.useMarketplaces(
        config.marketplaces ?? [],
        config.runtime?.isolates === true,
      );
      return agent;
    },
  };
}

// Default export: this module also exports the `ClaudeAgent` class, so the
// config resolver's auto-pick (no `export:`) sees 2 function exports and
// would otherwise throw "specify export" — see conductor/src/config.ts
// `loadNamedPlugin`. The default export makes the factory win.
export default claudeAgent;
