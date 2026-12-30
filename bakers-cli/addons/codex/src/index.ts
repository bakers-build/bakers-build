import { execFile } from 'node:child_process';
import {
  cpSync,
  existsSync,
  mkdirSync,
  readdirSync,
  readFileSync,
  renameSync,
  rmSync,
  statSync,
  symlinkSync,
} from 'node:fs';
import { readdir, readFile, stat } from 'node:fs/promises';
import { homedir } from 'node:os';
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
  isThreadSession,
  type KnownOptionSpec,
  lastLine,
  type MarketplaceDeclaration,
  type PluginHarness,
  type PluginLaunch,
  type ResolvedSecurity,
  type RunEnvPolicy,
  resolveAgentCliOptions,
  resolveSecurityOptions,
  type SandboxHost,
  type SandboxOptions,
  type SandboxPreflight,
  type SecurityOptions,
  sameRepo,
  systemSandboxHost,
  validateOptionalBoolean,
} from '@bakers-build/conductor/contract';
import {
  compareVersions,
  gitSandboxPaths,
  shellQuote,
  withoutGitDirs,
} from '@bakers-build/core';
import { parseCodexTranscript } from './footprint.js';
import { CODEX_SECRET_ENV, prepareCodexRun } from './run.js';

export { parseCodexTranscript } from './footprint.js';

export interface CodexAgentOptions extends SecurityOptions {
  model?: string;
  effort?: string;
  args?: string[];
  /** False runs this agent in the user's own Codex home, without the project's plugins. */
  plugins?: boolean;
}

const run = promisify(execFile);

/** Run `codex <args>` in `codexHome`; a failure names `what` and the CLI's output. */
async function codex(
  codexHome: string,
  what: string,
  args: string[],
): Promise<string> {
  try {
    const { stdout } = await run('codex', args, {
      env: { ...process.env, CODEX_HOME: codexHome },
    });
    return stdout;
  } catch (error) {
    const { stderr, stdout, message } = error as {
      stderr?: string;
      stdout?: string;
      message: string;
    };
    throw new Error(
      `${what}: codex ${args.join(' ')} failed: ${(stderr || stdout || message).trim()}`,
    );
  }
}

/** The version folders Codex keeps of one marketplace's plugins, by plugin. */
const versionFolders = (cache: string, plugin: string) =>
  existsSync(join(cache, plugin)) ? readdirSync(join(cache, plugin)) : [];

/**
 * Put the version folders in `kept` back into `cache`, except one above the
 * installed version: Codex loads the highest. Removes `kept`.
 */
function putBack(kept: string, cache: string): void {
  if (!existsSync(kept)) return;
  for (const plugin of readdirSync(kept)) {
    const [installed] = versionFolders(cache, plugin)
      .sort(compareVersions)
      .slice(-1);
    for (const version of readdirSync(join(kept, plugin))) {
      const target = join(cache, plugin, version);
      if (
        existsSync(target) ||
        (installed && compareVersions(version, installed) > 0)
      )
        continue;
      mkdirSync(dirname(target), { recursive: true });
      renameSync(join(kept, plugin, version), target);
    }
  }
  rmSync(kept, { recursive: true, force: true });
}

/**
 * Upgrade marketplace `name` and its plugins. Codex deletes the version folder
 * it replaces, which running runs still read, so it is copied aside and put back.
 */
async function upgrade(home: string, url: string, name: string): Promise<void> {
  const cache = join(home, 'plugins', 'cache', name);
  const kept = join(home, '.bakers-keep', name);
  // Left by a runner that died during an upgrade.
  putBack(kept, cache);
  if (existsSync(cache)) cpSync(cache, kept, { recursive: true });
  try {
    await codex(home, url, ['plugin', 'marketplace', 'upgrade', name]);
  } finally {
    putBack(kept, cache);
  }
}

interface CodexMarketplaceSource {
  marketplaceSource?: { source?: string };
}

/** How the shared update reads and changes the plugins of one Codex home. */
function pluginHarness(home: string): PluginHarness {
  const list = async <T>(...args: string[]): Promise<T> =>
    JSON.parse(await codex(home, 'plugins', [...args, '--json']));
  const installed = async () => {
    const { installed } = await list<{
      installed: ({
        pluginId: string;
        version?: string;
      } & CodexMarketplaceSource)[];
    }>('plugin', 'list');
    return installed.map(({ pluginId, version, marketplaceSource }) => ({
      url: marketplaceSource?.source ?? '',
      id: pluginId,
      version: version ?? 'unknown',
    }));
  };
  return {
    installed,
    update: async ({ url, ref, plugins }) => {
      const { marketplaces } = await list<{
        marketplaces: ({ name: string } & CodexMarketplaceSource)[];
      }>('plugin', 'marketplace', 'list');
      let name = marketplaces.find(
        (m) => sameRepo(m.marketplaceSource?.source ?? '') === sameRepo(url),
      )?.name;
      if (name) await upgrade(home, url, name);
      else {
        const added = await codex(home, url, [
          'plugin',
          'marketplace',
          'add',
          url,
          '--ref',
          ref,
        ]);
        name = /Added marketplace `([^`]+)`/.exec(added)?.[1];
        if (!name)
          throw new Error(
            `${url}: codex named no marketplace: ${added.trim()}`,
          );
      }
      const present = await installed();
      for (const plugin of plugins) {
        const id = `${plugin}@${name}`;
        if (!present.some((entry) => entry.id === id))
          await codex(home, plugin, ['plugin', 'add', id]);
      }
    },
  };
}

const HOOK_TRUST = '--dangerously-bypass-hook-trust';

const CODEX_RESERVED = [
  '--sandbox',
  '-s',
  '--dangerously-bypass-approvals-and-sandbox',
  '--dangerously-bypass-hook-trust',
  '-a',
  '--ask-for-approval',
] as const;

/** What a read-only run refuses in `args`; of the `-c` keys it takes only the model's. */
const READ_ONLY_REFUSED = [
  '--add-dir',
  '--profile',
  '-p',
  '--enable',
  '--yolo',
  '--full-auto',
] as const;

/**
 * Whether Codex would load rules, hooks or servers of the project at `path`.
 * A linked worktree also takes hooks from its main checkout, so it counts as one that has some.
 */
function hasProjectConfig(path: string): boolean {
  for (let dir = path; ; dir = dirname(dir)) {
    if (existsSync(join(dir, '.codex'))) return true;
    const git = statSync(join(dir, '.git'), { throwIfNoEntry: false });
    if (git) return !git.isDirectory();
    if (dir === dirname(dir)) return false;
  }
}

function assertReadOnlyCodexArgs(args: readonly string[]): void {
  assertReadOnlyArgs(args, READ_ONLY_REFUSED);
  args.forEach((arg, i) => {
    const [, inline] = /^(?:--config=|-c=?)(.*)$/s.exec(arg) ?? [];
    if (inline === undefined && arg !== '--config') return;
    const assignment = inline || args[i + 1] || '';
    if (!assignment.startsWith('model'))
      throw new Error(
        `a read-only run cannot start with the configured option -c ${assignment.split('=')[0]}`,
      );
  });
}

const SANDBOX_DEFAULTS: Required<SandboxOptions> = {
  trusted_commands: [],
  deny_read: [],
  allow_write: [],
  network: ['*'],
  mcp_servers: {},
};

/** One dotted-key segment: bare, "basic" or 'literal'. */
const KEY_SEGMENT = /\s*(?:([A-Za-z0-9_-]+)|"([^"\\]*)"|'([^']*)')\s*/y;

function keyPath(text: string): string[] | null {
  const path: string[] = [];
  KEY_SEGMENT.lastIndex = 0;
  for (;;) {
    const m = KEY_SEGMENT.exec(text);
    if (!m) return null;
    path.push((m[1] ?? m[2] ?? m[3]) as string);
    if (KEY_SEGMENT.lastIndex === text.length) return path;
    if (text[KEY_SEGMENT.lastIndex] !== '.') return null;
    KEY_SEGMENT.lastIndex += 1;
  }
}

/**
 * The server ids a Codex `config.toml` declares under `mcp_servers`, in table,
 * dotted-key and inline-table form. Throws on a declaration it cannot read or
 * that `-c mcp_servers.<id>.enabled=false` cannot address (Codex splits `-c`
 * keys on every dot), so a server never stays enabled unnoticed.
 * shortcut: line-based, so a multi-line string holding a header-like line is
 * read as one; switch to a TOML parser if that ever matters.
 */
export function codexMcpServerIds(toml: string): string[] {
  const ids = new Set<string>();
  const unreadable = (line: string) =>
    new Error(`Codex config: cannot read the mcp_servers declaration ${line}`);
  let table: string[] = [];
  for (const raw of toml.split('\n')) {
    const line = raw.trim();
    if (line === '' || line.startsWith('#')) continue;
    const header = /^\[(\[?)(.*?)\]\]?\s*(?:#.*)?$/.exec(line);
    const key = header
      ? header[2]
      : line.slice(0, Math.max(line.indexOf('='), 0));
    if (!header && key === '') continue; // a value continued from an earlier line
    const path = keyPath(key as string);
    if (path === null || (header && header[1] !== '')) {
      // Only keys directly in `[mcp_servers]` are server ids; deeper ones
      // belong to a server already found.
      const inRoot =
        !header && table.length === 1 && table[0] === 'mcp_servers';
      if (key?.includes('mcp_servers') || inRoot) {
        throw unreadable(line);
      }
      table = header ? ['<unread>'] : table;
      continue;
    }
    const full = header ? path : [...table, ...path];
    if (header) table = path;
    if (full[0] !== 'mcp_servers') continue;
    if (full.length === 1) {
      if (header) continue;
      throw unreadable(line);
    }
    const id = full[1] as string;
    if (!/^[A-Za-z0-9_-]+$/.test(id)) {
      throw new Error(
        `Codex config: mcp_servers id "${id}" cannot be disabled with -c`,
      );
    }
    ids.add(id);
  }
  return [...ids];
}

/** One literal argv token: no quoting, globbing, expansion or operator. */
const COMMAND_TOKEN = /^[A-Za-z0-9_./@%+=:,-]+$/;

/**
 * Codex `prefix_rule`s allowing each entry, a literal command prefix of
 * whitespace-separated argv tokens (`'ddev'`, `'git push'`, or `'ddev *'` as
 * written for Claude). Throws on any entry Codex would not match literally,
 * so none silently widens.
 */
export function trustedCommandRules(entries: readonly string[]): string {
  return entries
    .map((entry) => {
      const tokens = entry.trim().split(/\s+/);
      // A Claude-style trailing ` *` means the same prefix; no other wildcard.
      if (tokens.length > 1 && tokens.at(-1) === '*') tokens.pop();
      if (entry.trim() === '' || !tokens.every((t) => COMMAND_TOKEN.test(t)))
        throw new Error(
          `sandbox.trusted_commands: ${JSON.stringify(entry)} is not a literal command prefix such as 'ddev' or 'git push'; Codex has no wildcards, quoting or shell syntax`,
        );
      return `prefix_rule(pattern=${JSON.stringify(tokens)}, decision="allow", justification="bakers.build sandbox.trusted_commands")\n`;
    })
    .join('');
}

const CODEX_KNOWN: readonly KnownOptionSpec[] = [
  { kind: 'model', flags: ['--model', '-m'], configKeys: ['model'] },
  { kind: 'effort', flags: [], configKeys: ['model_reasoning_effort'] },
];

/** Installs the CLI as `codex` in an isolated run image (runtime-docker, runtime-microsandbox). */
export const codexInstallCommand = 'npm install -g @openai/codex@latest';

export class CodexAgent implements BbAgent {
  readonly id = 'codex';
  readonly holdsConversation = true;
  readonly launchesReadOnly = true;
  readonly installCommand = codexInstallCommand;
  readonly herdrAgent = 'codex';
  readonly secretEnv = CODEX_SECRET_ENV;
  /** Both keys a credential-injecting proxy can carry (Docker sbx's `openai` service). */
  readonly proxyServices = {
    CODEX_API_KEY: 'openai',
    OPENAI_API_KEY: 'openai',
  };
  private readonly args: string[];
  private readonly model: string | undefined;
  private readonly effort: string | undefined;
  private readonly overrides: { model: boolean; effort: boolean };
  readonly security: ResolvedSecurity;
  private readonly allowWrite: string[];
  /** This launch's `.rules` text, empty without trusted commands. */
  private readonly trustedRules: string;
  readonly runEnvPolicy: RunEnvPolicy;
  readonly pluginsDisabled: boolean;
  /** The Codex home runs read and write: the agent home while plugins are on. */
  configDir: string;
  private pluginsOn = false;

  constructor(
    options: CodexAgentOptions = {},
    private readonly home: string = homedir(),
  ) {
    const cli = resolveAgentCliOptions(options, CODEX_RESERVED, CODEX_KNOWN);
    this.args = cli.args;
    this.model = cli.model;
    this.effort = cli.effort;
    this.overrides = cli.overrides;
    // A shared deny_read has nothing to map onto here.
    this.security = resolveSecurityOptions(options, SANDBOX_DEFAULTS, {
      unsupported: ['deny_read'],
    });
    this.runEnvPolicy = this.security.runEnvPolicy;
    this.allowWrite = withoutGitDirs(this.security.sandbox.allow_write);
    this.pluginsDisabled =
      validateOptionalBoolean(options.plugins, 'plugins') === false;
    this.configDir = this.userCodexHome();
    // Codex has no read deny to map this onto.
    if (this.security.sandbox.deny_read.length > 0) {
      throw new Error('Codex does not support sandbox.deny_read');
    }
    this.trustedRules =
      this.security.mode === 'sandbox'
        ? trustedCommandRules(this.security.sandbox.trusted_commands)
        : '';
    // `-c` takes a TOML value; a JSON object is not one.
    for (const [key, value] of Object.entries(this.security.config ?? {})) {
      if (
        value !== null &&
        typeof value === 'object' &&
        !Array.isArray(value)
      ) {
        throw new Error(
          `Codex config.${key} is an object; use one dotted key per value`,
        );
      }
    }
  }

  private userCodexHome(): string {
    return process.env.CODEX_HOME || join(this.home, '.codex');
  }

  /** Point this agent at the agent home of the project's declared marketplaces. */
  useMarketplaces(marketplaces: readonly MarketplaceDeclaration[]): void {
    if (this.pluginsDisabled || marketplaces.length === 0) return;
    this.pluginsOn = true;
    this.configDir = homePath(this.id, homeKey([...marketplaces]));
  }

  async installPlugins(
    marketplaces: readonly MarketplaceDeclaration[],
    home: string,
  ): Promise<PluginLaunch> {
    const plugins = await ensurePlugins(
      home,
      marketplaces,
      pluginHarness(home),
      (dir) => {
        const auth = join(this.userCodexHome(), 'auth.json');
        if (!existsSync(auth))
          throw new Error(
            `codex: no credential file at ${auth}; log in with codex login`,
          );
        symlinkSync(auth, join(dir, 'auth.json'));
      },
    );
    return {
      env: { CODEX_HOME: home },
      args: [HOOK_TRUST],
      ...plugins,
      trust_bypass: ['hook trust'],
    };
  }

  prepareRun(context: AgentRunContext) {
    return prepareCodexRun(context, this.configDir);
  }

  /** A `config.toml` server the runner's own replaces, named once per dispatch. */
  get launchWarnings(): readonly string[] {
    return this.userMcpServers().includes(CONDUCTOR_TOOLS_SERVER)
      ? [
          `~/.codex/config.toml mcp_servers.${CONDUCTOR_TOOLS_SERVER} is replaced by the conductor's ${CONDUCTOR_TOOLS_SERVER} server`,
        ]
      : [];
  }

  /** The launch flags a security mode owns (`docs/addons/codex.md`). */
  private securityFlags(
    workspacePath: string,
    withTools: boolean,
    isolatedGit: boolean,
    askApprovals: boolean,
  ): string[] {
    const { sandbox, config } = this.security;
    const mode = approvalMode(this.security.mode, askApprovals);
    if (mode === 'system') return [];
    if (mode === 'yolo') {
      return [
        '--sandbox',
        'danger-full-access',
        '--dangerously-bypass-approvals-and-sandbox',
        '--dangerously-bypass-hook-trust',
      ];
    }
    const pairs = (entries: [string, unknown][]) =>
      entries.flatMap(([key, value]) => [
        '-c',
        `${key}=${typeof value === 'string' ? value : JSON.stringify(value)}`,
      ]);
    if (mode === 'custom') return pairs(Object.entries(config ?? {}));
    const git = gitSandboxPaths(workspacePath, isolatedGit);
    const roots = this.allowWrite.map(
      (dir) =>
        `${JSON.stringify(dir.startsWith('~/') ? join(this.home, dir.slice(2)) : dir)} = true`,
    );
    // Filesystem overrides replace inherited entries, so retain workspace protections explicitly.
    const filesystem = [
      '":workspace_roots" = { ".git" = "read", ".agents" = "read", ".codex" = "read", ".aws" = "read" }',
      // Codex mounts a read-only `.git`, `.agents`, `.codex` and `.aws` into every
      // writable entry and creates each missing one; inside Git metadata, grant them.
      ...git.write.flatMap((path) =>
        ['', '/.git', '/.agents', '/.codex', '/.aws'].map(
          (name) => `${JSON.stringify(path + name)} = "write"`,
        ),
      ),
      ...git.protect.map((path) => `${JSON.stringify(path)} = "read"`),
    ];
    const profile = `{ extends = ":workspace", filesystem = { ${filesystem.join(', ')} }, workspace_roots = { ${roots.join(', ')} }, network = { enabled = ${sandbox.network.length > 0} } }`;
    const flags = [
      '-a',
      'never',
      '-c',
      'default_permissions="bakers"',
      '-c',
      `permissions.bakers=${profile}`,
    ];
    return [
      ...flags,
      ...this.withoutServers(withTools, Object.keys(sandbox.mcp_servers)),
    ];
  }

  /** Switches off the user's own MCP servers except `keep`. */
  private withoutServers(withTools: boolean, keep: string[] = []): string[] {
    return (
      this.userMcpServers()
        // A launch with the conductor's server replaces that id whole below.
        .filter(
          (id) =>
            !keep.includes(id) && !(withTools && id === CONDUCTOR_TOOLS_SERVER),
        )
        .flatMap((id) => ['-c', `mcp_servers.${id}.enabled=false`])
    );
  }

  /**
   * Codex's read-only sandbox confines commands and patches, but neither MCP
   * servers nor a command that a rule allows: so no plugin, no server of the
   * user or of the project, and a home without rules ({@link launchCommand}).
   * Codex asks once before it opens an untrusted folder, so only a project with
   * a configuration of its own is one.
   */
  private readOnlyFlags(workspacePath: string, withTools: boolean): string[] {
    const trust = hasProjectConfig(workspacePath) ? 'untrusted' : 'trusted';
    return [
      '--sandbox',
      'read-only',
      '-a',
      'never',
      '--disable',
      'plugins',
      '-c',
      `projects={${JSON.stringify(workspacePath)}={trust_level="${trust}"}}`,
      ...this.withoutServers(withTools),
    ];
  }

  private userMcpServers(): string[] {
    const codexHome = this.userCodexHome();
    let toml: string;
    try {
      toml = readFileSync(join(codexHome, 'config.toml'), 'utf8');
    } catch {
      return [];
    }
    return codexMcpServerIds(toml);
  }

  launchCommand(
    prompt: string,
    _run?: AgentRunIdentity,
    workspacePath = process.cwd(),
    tools?: { url: string },
    env: Readonly<Record<string, string>> = {},
    pluginArgs: readonly string[] = [],
    isolatedGit = false,
    askApprovals = false,
    readOnly = false,
  ): string {
    if (readOnly) assertReadOnlyCodexArgs(this.args);
    // Its rules, or that it has none.
    const privateHome = readOnly || this.trustedRules !== '';
    // Quote at assembly; a plain word has nothing for the shell to expand.
    const word = (t: string) => (/^[\w./=-]+$/.test(t) ? t : shellQuote(t));
    const parts = [
      'codex',
      // A shared daemon would serve another home's rules.
      ...(privateHome ? ['--no-daemon'] : []),
      ...(readOnly
        ? this.readOnlyFlags(workspacePath, tools !== undefined)
        : this.securityFlags(
            workspacePath,
            tools !== undefined,
            isolatedGit,
            askApprovals,
          )
      ).map(word),
    ];
    for (const arg of readOnly ? [] : pluginArgs)
      if (!parts.includes(arg)) parts.push(word(arg));
    // The agent home starts with no trusted project; trust this run's worktree only.
    if (this.pluginsOn && !readOnly)
      parts.push(
        '-c',
        word(`projects.${JSON.stringify(workspacePath)}.trust_level="trusted"`),
      );
    // Codex's default shell env filter drops `*KEY*` names; without its key a
    // `GIT_CONFIG_COUNT` entry makes every git call fail.
    for (const [name, value] of Object.entries(env)) {
      if (/^GIT_CONFIG_KEY_\d+$/.test(name)) {
        parts.push(
          '-c',
          word(`shell_environment_policy.set.${name}=${JSON.stringify(value)}`),
        );
      }
    }
    if (tools) {
      // A whole inline table replaces any config.toml entry of that id. Codex
      // reads the token from the run env, so it never enters argv.
      parts.push(
        '-c',
        word(
          `mcp_servers.${CONDUCTOR_TOOLS_SERVER}={url=${JSON.stringify(tools.url)},bearer_token_env_var=${JSON.stringify(CONDUCTOR_TOKEN_ENV)},default_tools_approval_mode="approve",tool_timeout_sec=${CONDUCTOR_TOOL_TIMEOUT_MS / 1000}}`,
        ),
      );
    }
    if (this.model !== undefined && !this.overrides.model) {
      parts.push('--model', shellQuote(this.model));
    }
    if (this.effort !== undefined && !this.overrides.effort) {
      parts.push(
        '-c',
        shellQuote(`model_reasoning_effort=${JSON.stringify(this.effort)}`),
      );
    }
    if (prompt !== '') {
      parts.push(shellQuote(prompt));
      parts.push(...this.args.map(shellQuote));
    }
    if (privateHome) {
      const launcher = fileURLToPath(
        new URL(
          import.meta.url.endsWith('.ts')
            ? './trusted-launch.ts'
            : './trusted-launch.js',
          import.meta.url,
        ),
      );
      parts.unshift(
        shellQuote(process.execPath),
        shellQuote(launcher),
        shellQuote(readOnly ? '' : this.trustedRules),
      );
    }
    return parts.join(' ');
  }

  async getRunLog(
    worktreePath: string,
    run?: AgentRunIdentity,
  ): Promise<string> {
    const sessionsDir = join(this.configDir, 'sessions');
    let entries: string[];
    try {
      entries = await readdir(sessionsDir, { recursive: true });
    } catch {
      return '';
    }
    // Codex has no session-id pin (BB-473): the lower bound below is the
    // only available defence, so a transcript from a PRIOR run left in the
    // same (reused) worktree can never be selected for THIS run even when it
    // is the only/newest cwd-matching transcript around.
    const startedAtMs =
      run?.startedAt !== undefined ? new Date(run.startedAt).getTime() : null;

    let latest: { log: string; mtimeMs: number } | null = null;
    for (const name of entries) {
      if (!name.endsWith('.jsonl')) continue;
      const path = join(sessionsDir, name);
      try {
        const [metadata, log] = await Promise.all([
          stat(path),
          readFile(path, 'utf8'),
        ]);
        let matches = false;
        // The session's own start, per the `session_meta` line's `timestamp`
        // field — preferred over the file's mtime (BB-473 finding 3), since
        // a still-open or appended-to session's mtime keeps advancing past
        // its own start and would otherwise survive the lower-bound filter.
        // Falls back to the file mtime when the line carries no timestamp.
        let sessionStartMs: number | null = null;
        for (const raw of log.split('\n')) {
          try {
            const entry = JSON.parse(raw) as {
              type?: string;
              timestamp?: string;
              payload?: { cwd?: string };
            };
            if (entry.type === 'session_meta') {
              matches = entry.payload?.cwd === worktreePath;
              if (typeof entry.timestamp === 'string') {
                const ts = Date.parse(entry.timestamp);
                if (Number.isFinite(ts)) {
                  sessionStartMs = ts;
                }
              }
              break;
            }
          } catch {
            // malformed line — skip.
          }
        }
        const comparisonMs = sessionStartMs ?? metadata.mtimeMs;
        if (
          startedAtMs !== null &&
          Number.isFinite(startedAtMs) &&
          comparisonMs < startedAtMs
        ) {
          continue;
        }
        if (
          matches &&
          (!latest || metadata.mtimeMs > latest.mtimeMs) &&
          !isThreadSession(log)
        ) {
          latest = { log, mtimeMs: metadata.mtimeMs };
        }
      } catch {
        // A session may disappear or be unreadable while Codex rotates logs.
      }
    }
    return latest?.log ?? '';
  }

  parseFootprint(log: string): AgentFootprint {
    return parseCodexTranscript(log);
  }

  /** Codex brings its own sandbox runner; a missing binary fails at launch as before. */
  async sandboxPreflight(
    host: SandboxHost = systemSandboxHost(),
  ): Promise<SandboxPreflight> {
    if (this.security.mode !== 'sandbox' || !host.onPath('codex')) {
      return { ok: true };
    }
    const probe = await host.run('codex', ['sandbox', 'true']);
    // A release without this probe form is not proof the sandbox fails; launch decides.
    return probe.ok || /unrecognized subcommand/.test(probe.stderr)
      ? { ok: true }
      : {
          ok: false,
          cause: `codex sandbox cannot start: ${lastLine(probe.stderr)}`,
          fix:
            host.platform === 'linux'
              ? 'allow unprivileged user namespaces on this host, or run the runner where they are allowed'
              : 'make `codex sandbox true` succeed on this host',
        };
  }
}

/** Config-facing factory: `codexAgent({ model: 'gpt-5' })`. */
export function codexAgent(options: CodexAgentOptions = {}): AgentPlugin {
  const agent = new CodexAgent(options);
  return {
    kind: 'agent',
    id: 'codex',
    requiredModules: [],
    permissions: agent.security.report,
    secretEnv: agent.secretEnv,
    async createAgent(config) {
      agent.useMarketplaces(config.marketplaces ?? []);
      return agent;
    },
  };
}

// Default export: this module also exports the `CodexAgent` class, so the
// config resolver's auto-pick (no `export:`) sees 2 function exports and
// would otherwise throw "specify export" — see conductor/src/config.ts
// `loadNamedPlugin`. The default export makes the factory win.
export default codexAgent;
