import { readdir, readFile } from 'node:fs/promises';
import { homedir } from 'node:os';
import { dirname, join } from 'node:path';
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
  isThreadSession,
  type KnownOptionSpec,
  type ResolvedSecurity,
  type RunEnvPolicy,
  resolveAgentCliOptions,
  resolveSecurityOptions,
  type SandboxOptions,
  type SecurityOptions,
} from '@bakers-build/conductor/contract';
import { shellQuote } from '@bakers-build/core';
import { parseOpencodeTranscript } from './footprint.js';
import { OPENCODE_SECRET_ENV, prepareOpencodeRun } from './run.js';

export { parseOpencodeTranscript } from './footprint.js';

export interface OpencodeAgentOptions extends SecurityOptions {
  model?: string;
  effort?: string;
  args?: string[];
}

const OPENCODE_RESERVED = ['--prompt', '--auto'] as const;

const READ_ONLY_AGENT = 'bakers-read-only';

/**
 * The config of a read-only run. A permission of its own agent is the one that
 * neither the user's nor the project's config outranks, and its `*` also denies
 * tools of other MCP servers. The agents that write are off, so nothing switches back.
 */
function readOnlyConfig(tools: { url: string } | undefined): string {
  return JSON.stringify({
    agent: {
      [READ_ONLY_AGENT]: {
        mode: 'primary',
        permission: {
          '*': 'deny',
          read: 'allow',
          glob: 'allow',
          grep: 'allow',
          list: 'allow',
          skill: 'allow',
          question: 'allow',
          webfetch: 'allow',
          websearch: 'allow',
          [`${CONDUCTOR_TOOLS_SERVER}_*`]: 'allow',
        },
      },
      build: { disable: true },
      plan: { disable: true },
    },
    ...(tools
      ? {
          mcp: {
            [CONDUCTOR_TOOLS_SERVER]: {
              type: 'remote',
              url: tools.url,
              headers: { Authorization: `Bearer {env:${CONDUCTOR_TOKEN_ENV}}` },
              oauth: false,
              timeout: CONDUCTOR_TOOL_TIMEOUT_MS,
            },
          },
        }
      : {}),
  });
}

/** Only satisfies the shared resolver: sandbox mode is rejected before any key is used. */
const SANDBOX_DEFAULTS: Required<SandboxOptions> = {
  trusted_commands: [],
  deny_read: [],
  allow_write: [],
  network: ['*'],
  mcp_servers: {},
};

const OPENCODE_KNOWN: readonly KnownOptionSpec[] = [
  { kind: 'model', flags: ['--model', '-m'] },
];

/**
 * opencode's local storage root: `${XDG_DATA_HOME:-~/.local/share}/opencode/storage`
 * (AC-1). Injected into `OpencodeAgent` so unit tests can point at a fixture tree.
 */
export function defaultOpencodeStorageRoot(): string {
  const dataHome =
    process.env.XDG_DATA_HOME || join(homedir(), '.local', 'share');
  return join(dataHome, 'opencode', 'storage');
}

/** opencode's config dir: `${XDG_CONFIG_HOME:-~/.config}/opencode`. */
export function defaultOpencodeConfigDir(): string {
  const configHome = process.env.XDG_CONFIG_HOME || join(homedir(), '.config');
  return join(configHome, 'opencode');
}

function isObject(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null;
}

/** Read + JSON.parse a file, swallowing every error → `null`. */
async function readJson(path: string): Promise<unknown> {
  try {
    return JSON.parse(await readFile(path, 'utf8')) as unknown;
  } catch {
    return null;
  }
}

/** Entries of `dir` starting with `prefix` and ending `.json`, or `[]`. */
async function listJson(dir: string, prefix: string): Promise<string[]> {
  try {
    return (await readdir(dir)).filter(
      (name) => name.startsWith(prefix) && name.endsWith('.json'),
    );
  } catch {
    return [];
  }
}

/** Installs the CLI as `opencode` in an isolated run image (runtime-docker, runtime-microsandbox). */
export const opencodeInstallCommand = 'npm install -g opencode-ai@latest';

export class OpencodeAgent implements BbAgent {
  readonly id = 'opencode';
  readonly holdsConversation = true;
  readonly launchesReadOnly = true;
  readonly installCommand = opencodeInstallCommand;
  readonly herdrAgent = 'opencode';
  readonly secretEnv = OPENCODE_SECRET_ENV;
  readonly launchWarnings?: readonly string[];
  private readonly args: string[];
  private readonly model: string | undefined;
  private readonly overrides: { model: boolean; effort: boolean };
  readonly security: ResolvedSecurity;
  readonly runEnvPolicy: RunEnvPolicy;

  constructor(
    options: OpencodeAgentOptions = {},
    private readonly storageRoot: string = defaultOpencodeStorageRoot(),
    private readonly configDir: string = defaultOpencodeConfigDir(),
  ) {
    // OpenCode has no OS sandbox, so its default is system, not the shared sandbox.
    this.security = resolveSecurityOptions(
      { ...options, permissions: options.permissions ?? 'system' },
      SANDBOX_DEFAULTS,
    );
    this.runEnvPolicy = this.security.runEnvPolicy;
    if (this.security.mode === 'sandbox') {
      throw new Error(
        "OpenCode has no OS sandbox, so permissions: 'sandbox' cannot be enforced; leave permissions unset or set 'system' (your own OpenCode configuration) or 'yolo'",
      );
    }
    if (this.security.mode === 'custom') {
      throw new Error(
        "OpenCode has no config hand-off for permissions: 'custom'; use permissions: 'system' with your own OpenCode configuration",
      );
    }
    const cli = resolveAgentCliOptions(
      options,
      OPENCODE_RESERVED,
      OPENCODE_KNOWN,
    );
    this.args = cli.args;
    this.model = cli.model;
    this.overrides = cli.overrides;
    if (cli.effort !== undefined) {
      this.launchWarnings = ['effort is unsupported and ignored'];
    }
  }

  prepareRun(context: AgentRunContext) {
    return prepareOpencodeRun(
      context,
      dirname(this.storageRoot),
      this.configDir,
    );
  }

  launchCommand(
    prompt: string,
    _run?: AgentRunIdentity,
    _workspacePath?: string,
    tools?: { url: string },
    _env?: Readonly<Record<string, string>>,
    _args?: readonly string[],
    _isolatedGit?: boolean,
    askApprovals = false,
    readOnly = false,
  ): string {
    if (prompt === '') {
      return 'opencode';
    }
    if (readOnly) assertReadOnlyArgs(this.args, ['--agent']);

    // Interactive TUI with the initial prompt — mirrors the claude plugin
    // (`claude '<prompt>' … --dangerously-skip-permissions`). `opencode run`
    // would be the non-interactive print mode, which leaves the herdr pane
    // without an attachable session.
    const parts = ['opencode', '--prompt', shellQuote(prompt)];
    if (this.model !== undefined && !this.overrides.model) {
      parts.push('--model', shellQuote(this.model));
    }
    // Auto-approval is not protection: only yolo gets it.
    if (readOnly) {
      parts.unshift(
        `OPENCODE_CONFIG_CONTENT=${shellQuote(readOnlyConfig(tools))}`,
      );
      parts.push('--agent', READ_ONLY_AGENT);
    } else if (approvalMode(this.security.mode, askApprovals) === 'yolo') {
      parts.push('--auto');
    }
    parts.push(...this.args.map(shellQuote));
    return parts.join(' ');
  }

  /**
   * Resolve the run's opencode session deterministically and return its raw
   * records serialised (BB-221). opencode has no `--session-dir`-style pin, so
   * the session is discovered by matching `session.directory` against the run's
   * worktree path (the worktree is per-run-unique) and picking the newest by
   * `time.created`. Returns a `{ session, messages, parts }` JSON bundle, or `''`
   * when no session matches. Every fs/JSON step is guarded — never throws.
   */
  async getRunLog(
    worktreePath: string,
    run?: AgentRunIdentity,
  ): Promise<string> {
    const sessionRoot = join(this.storageRoot, 'session');
    let projectDirs: string[];
    try {
      projectDirs = await readdir(sessionRoot);
    } catch {
      return '';
    }
    // opencode has no session-id pin (BB-473): the lower bound below is the
    // only available defence, so a session from a PRIOR run left in the same
    // (reused) worktree can never be selected for THIS run even when it is
    // the only/newest directory-matching session around.
    const startedAtMs =
      run?.startedAt !== undefined ? new Date(run.startedAt).getTime() : null;

    const sessions: { session: Record<string, unknown>; created: number }[] =
      [];
    for (const projectDir of projectDirs) {
      const dir = join(sessionRoot, projectDir);
      for (const name of await listJson(dir, 'ses_')) {
        const record = await readJson(join(dir, name));
        if (!isObject(record) || record.directory !== worktreePath) {
          continue;
        }
        const time = isObject(record.time) ? record.time : undefined;
        const created =
          typeof time?.created === 'number'
            ? time.created
            : Number.NEGATIVE_INFINITY;
        if (
          startedAtMs !== null &&
          Number.isFinite(startedAtMs) &&
          created < startedAtMs
        ) {
          continue;
        }
        sessions.push({ session: record, created });
      }
    }
    sessions.sort((a, b) => b.created - a.created);
    for (const { session } of sessions) {
      const log = await this.sessionLog(session);
      if (!isThreadSession(log)) return log;
    }
    return '';
  }

  /** The session with its messages and their parts. */
  private async sessionLog(session: Record<string, unknown>): Promise<string> {
    const sessionId = session.id;
    const messages: unknown[] = [];
    const parts: unknown[] = [];
    if (typeof sessionId === 'string') {
      const messageDir = join(this.storageRoot, 'message', sessionId);
      for (const name of await listJson(messageDir, 'msg_')) {
        const message = await readJson(join(messageDir, name));
        if (message === null) {
          continue;
        }
        messages.push(message);
        const messageId = isObject(message) ? message.id : undefined;
        if (typeof messageId === 'string') {
          const partDir = join(this.storageRoot, 'part', messageId);
          for (const partName of await listJson(partDir, 'prt_')) {
            const part = await readJson(join(partDir, partName));
            if (part !== null) {
              parts.push(part);
            }
          }
        }
      }
    }

    return JSON.stringify({ session, messages, parts });
  }

  parseFootprint(log: string): AgentFootprint {
    return parseOpencodeTranscript(log);
  }
}

/** Config-facing factory: `opencodeAgent({ model: 'provider/model' })`. */
export function opencodeAgent(options: OpencodeAgentOptions = {}): AgentPlugin {
  const agent = new OpencodeAgent(options);
  return {
    kind: 'agent',
    id: 'opencode',
    requiredModules: [],
    secretEnv: agent.secretEnv,
    permissions: agent.security.report,
    async createAgent() {
      return agent;
    },
  };
}

export default opencodeAgent;
