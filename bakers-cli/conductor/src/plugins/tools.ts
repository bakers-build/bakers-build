// The agent-tool contract on the conductor surface: an addon's preset may
// export `tools` — tool definitions plus LAZY handlers, shaped like the
// inbox contract. The conductor serves them to agent runs through its MCP
// server, and addons call each other's tools through the same registry.
// Every call is bound to one worktree by the caller, never by an argument.

import { spawn } from 'node:child_process';
import {
  type AddonEnv,
  type ConductorLogger,
  envOptionNames,
} from '@bakers-build/core';
import {
  type MessageInput,
  payloadSchema,
  validateArgs,
} from '@bakers-build/message';
import type { ConductorEngineConfig, ProvisionExecCommand } from '../types.js';
import type { Ticket } from './remote.js';

export type AgentCatalog = Pick<
  ConductorEngineConfig,
  'agents' | 'enabled_agents' | 'disabled_agents' | 'default_agent' | 'routes'
>;

export interface ToolHost {
  agentCatalog(): AgentCatalog;
  /** Resolves `*_env` names from the shell and the env files; never writes `process.env`. */
  addonEnv?(names: readonly string[]): AddonEnv;
}

/** The host one addon's handlers get: `env()` resolves only the names its own options give. */
export interface AddonToolHost extends ToolHost {
  env(): AddonEnv;
}

/** A message input whose properties may also be lists of strings (argv). */
export type ToolInput = Omit<MessageInput, 'properties'> & {
  properties: Record<
    string,
    | MessageInput['properties'][string]
    | { type: 'array'; items: { type: 'string' }; description?: string }
    | { type: 'object'; description?: string }
  >;
};

export interface ToolDefinition {
  description: string;
  /** Absent means a parameterless tool. Unknown arguments are refused. */
  input?: ToolInput;
}

export interface ToolResult {
  text: string;
}

/** A ticket as a run knows it; an operator call may know only its identifier. */
export type RunTicket = Partial<Ticket> & { identifier: string };

/** The worktree a call acts on — fixed by the session, never by the tool. */
export interface ToolBinding {
  worktreePath: string;
  /** The run's ticket. */
  ticket?: RunTicket;
  /** Reads the run's ticket from the server at call time; never persisted. */
  currentTicket?: () => Promise<RunTicket>;
}

export interface ToolRequest extends ToolBinding {
  args: Record<string, unknown>;
  signal: AbortSignal;
  logger: ConductorLogger;
  /** Call another registered tool on the same worktree. */
  callTool(name: string, args?: Record<string, unknown>): Promise<ToolResult>;
}

/** Throw to report a tool error; the message reaches the caller. */
export type ToolHandler = (request: ToolRequest) => Promise<ToolResult>;

/** An addon preset's `tools` export. */
export interface AddonTools {
  contract: 1;
  tools: Record<string, ToolDefinition>;
  /** Lazy: imported only when the conductor loads the addon. */
  handlers: (
    options?: unknown,
    host?: AddonToolHost,
  ) => Promise<Record<string, ToolHandler>>;
}

/** One `tools` export as discovery found it. */
export interface DiscoveredTools {
  name: string;
  version: string;
  tools: AddonTools;
  /** The addon entry's `with` options, handed to `tools.handlers`. */
  options?: unknown;
}

export interface ListedTool {
  name: string;
  addon: string;
  description: string;
  /** JSON schema of the arguments. */
  inputSchema: object;
}

export interface ToolRegistry {
  list(): ListedTool[];
  call(
    name: string,
    args: Record<string, unknown> | undefined,
    binding: ToolBinding,
    options?: { signal?: AbortSignal; logger?: ConductorLogger },
  ): Promise<ToolResult>;
}

/** `hooks.provision_up`: one command, or a command per profile, optionally described for the agent. */
export type ProvisionHook =
  | string
  | Record<string, string | { command: string; description?: string }>;

export const PROVISION_TIMEOUT_MS = 30 * 60_000;
const OUTPUT_CAP = 64 * 1024;

type ShellResult = { exitCode: number; output: string };

/** Provisioning runs the conductor owns, one per worktree and command. */
export interface ProvisionRuns {
  /** Joins the running command of this worktree, or starts it. */
  run(
    worktreePath: string,
    command: string,
    env?: Record<string, string>,
  ): Promise<ShellResult>;
  /** Kills the runs of one worktree, or all; resolves once they closed. */
  stop(worktreePath?: string): Promise<void>;
}

export function provisionRuns(timeoutMs = PROVISION_TIMEOUT_MS): ProvisionRuns {
  const running = new Map<
    string,
    { worktreePath: string; abort: AbortController; done: Promise<ShellResult> }
  >();
  return {
    run(worktreePath, command, env) {
      const key = JSON.stringify([worktreePath, command]);
      const current = running.get(key);
      if (current) return current.done;
      const abort = new AbortController();
      const done = shell(command, worktreePath, abort.signal, timeoutMs, env);
      running.set(key, { worktreePath, abort, done });
      const forget = () => running.delete(key);
      done.then(forget, forget);
      return done;
    },
    async stop(worktreePath) {
      const ending = [...running.values()].filter(
        (r) => worktreePath === undefined || r.worktreePath === worktreePath,
      );
      for (const r of ending) r.abort.abort();
      await Promise.allSettled(ending.map((r) => r.done));
    },
  };
}

export interface ProvisionOptions {
  /** `hooks.provision_exec`: commands by key. */
  exec?: Record<string, ProvisionExecCommand>;
  /** Whether the run's runtime isolates, or how to read it per worktree; exported to every host command. */
  isolates?: boolean | ((worktreePath: string) => boolean);
  /**
   * The worktree runtime's wrapper for a host command (`BbRuntime.hostCommand`), so it
   * runs where the run's environment lives; `undefined` runs it on the host unchanged.
   */
  hostCommand?: (worktreePath: string, command: string) => string | undefined;
}

/**
 * The core `provision_up(profile?)` and `provision_exec(key, args?)` tools,
 * each offered only when its hook is set. The agent picks when, which
 * configured profile or key, and the arguments, never the command. A
 * `provision_up` command outlives its caller: the call's signal is ignored on
 * purpose.
 */
export function provisionTools(
  hook: ProvisionHook | undefined,
  runs: ProvisionRuns = provisionRuns(),
  options: ProvisionOptions = {},
): DiscoveredTools[] {
  const exec = options.exec ?? {};
  if (hook === undefined && Object.keys(exec).length === 0) return [];
  const profiles = typeof hook === 'string' ? undefined : hook;
  if (
    hook !== undefined &&
    typeof hook !== 'string' &&
    (typeof hook !== 'object' ||
      hook === null ||
      Object.values(hook).some(
        (cmd) =>
          typeof cmd !== 'string' &&
          (typeof cmd !== 'object' ||
            cmd === null ||
            typeof cmd.command !== 'string'),
      ))
  )
    throw new Error(
      'hooks.provision_up must be a command or a { profile: command | { command, description? } } map',
    );
  const keys = profiles ? Object.keys(profiles).join(', ') : '';
  const commandFor = (profile: unknown): string => {
    if (!profiles) return hook as string;
    if (profile === undefined)
      throw new Error(`provision_up: profile required, one of ${keys}`);
    // The input schema's enum has already refused an unknown profile.
    const entry = profiles[String(profile)] as string | { command: string };
    return typeof entry === 'string' ? entry : entry.command;
  };
  // One `- name: description` line per described entry, after the tool's sentence.
  const described = (
    entries: Record<string, string | { description?: string }>,
  ) =>
    Object.entries(entries)
      .flatMap(([name, entry]) =>
        typeof entry === 'object' && entry.description
          ? [`\n- ${name}: ${entry.description}`]
          : [],
      )
      .join('');
  const where = (worktreePath: string, command: string) =>
    options.hostCommand?.(worktreePath, command) ?? command;
  const report = ({ exitCode, output }: ShellResult) => {
    const text = `exit ${exitCode}\n${output}`;
    if (exitCode !== 0) throw new Error(text);
    return { text };
  };
  const tools: Record<string, ToolDefinition> = {};
  const handlers: Record<string, ToolHandler> = {};
  if (hook !== undefined) {
    tools.provision_up = {
      description: `Bring this worktree's environment up${profiles ? ` with a configured profile (${keys})` : ''}; the project's command reuses a ready environment. Returns the command's output, including the base URL. The first call on a new worktree can take minutes; the call waits until the command ends, for up to 30 minutes. On a client timeout the command keeps running: call again with the same profile to join it and receive its result, without starting a second one.${profiles ? described(profiles) : ''}`,
      input: {
        type: 'object',
        properties: {
          profile: profiles
            ? { type: 'string', enum: Object.keys(profiles) }
            : { type: 'string' },
        },
      },
    };
    // shortcut: inherits the conductor's env, not the run's BAKERS_* env; pass it through the binding once a hook needs it.
    handlers.provision_up = async (req) =>
      report(
        await runs.run(
          req.worktreePath,
          where(req.worktreePath, commandFor(req.args.profile)),
          envFor(req.worktreePath, options.isolates),
        ),
      );
  }
  if (Object.keys(exec).length > 0) {
    const withArgs = Object.keys(exec).filter(
      (key) => typeof exec[key] === 'object' && exec[key].args === true,
    );
    tools.provision_exec = {
      description: `Run one of the project's configured commands (${Object.keys(exec).join(', ')}) for this worktree, such as a command in its site container. Each key is a fixed command; only ${withArgs.length ? withArgs.join(', ') : 'none'} also take \`args\`, passed as separate arguments after \`--\`, never through a shell. Returns the exit code and the output tail.${described(exec)}`,
      input: {
        type: 'object',
        required: ['key'],
        properties: {
          key: { type: 'string', enum: Object.keys(exec) },
          args: { type: 'array', items: { type: 'string' } },
        },
      },
    };
    handlers.provision_exec = async (req) => {
      const key = String(req.args.key);
      const entry = exec[key] as ProvisionExecCommand;
      const args = (req.args.args as string[] | undefined) ?? [];
      // A plain key is the whole command: the run cannot widen it.
      if (typeof entry === 'string' || entry.args !== true) {
        if (args.length > 0)
          throw new Error(`provision_exec: ${key} takes no arguments`);
        const command = typeof entry === 'string' ? entry : entry.command;
        return report(
          await shell(
            where(req.worktreePath, command),
            req.worktreePath,
            req.signal,
            PROVISION_TIMEOUT_MS,
            envFor(req.worktreePath, options.isolates),
            [],
          ),
        );
      }
      return report(
        await shell(
          where(req.worktreePath, `${entry.command} -- "$@"`),
          req.worktreePath,
          req.signal,
          PROVISION_TIMEOUT_MS,
          envFor(req.worktreePath, options.isolates),
          args,
        ),
      );
    };
  }
  return [
    {
      name: 'conductor',
      version: '1',
      tools: { contract: 1, tools, handlers: async () => handlers },
    },
  ];
}

/** What a host script needs instead of asking Git in a workspace without one. */
export function envFor(
  worktreePath: string,
  isolates: ProvisionOptions['isolates'],
): Record<string, string> {
  return {
    BAKERS_WORKTREE_PATH: worktreePath,
    BAKERS_RUNTIME_ISOLATES: (
      typeof isolates === 'function'
        ? isolates(worktreePath)
        : isolates
    )
      ? '1'
      : '0',
  };
}

/**
 * `sh -c` with stdout and stderr interleaved, the tail kept. Its own process
 * group, killed whole at the timeout or abort, so no child outlives it.
 */
export function shell(
  command: string,
  cwd: string,
  signal: AbortSignal,
  timeoutMs: number,
  env: Record<string, string> = {},
  args: readonly string[] = [],
): Promise<ShellResult> {
  return new Promise((done, fail) => {
    // `args` become "$@": positional parameters, never shell text.
    const child = spawn('sh', ['-c', command, 'sh', ...args], {
      cwd,
      env: { ...process.env, ...env },
      detached: true,
      stdio: ['ignore', 'pipe', 'pipe'],
    });
    let killed = false;
    const kill = () => {
      try {
        if (child.pid) process.kill(-child.pid, 'SIGTERM');
        killed = true;
      } catch {
        // The group is already gone.
      }
    };
    // Armed until 'close', not 'exit': a child of sh can hold the output open after sh exits.
    const timer = setTimeout(kill, timeoutMs);
    signal.addEventListener('abort', kill, { once: true });
    let output = '';
    const collect = (chunk: Buffer) => {
      output = (output + chunk.toString('utf8')).slice(-OUTPUT_CAP);
    };
    child.stdout.on('data', collect);
    child.stderr.on('data', collect);
    child.on('error', (err) => {
      clearTimeout(timer);
      fail(err);
    });
    child.on('close', (code, sig) => {
      clearTimeout(timer);
      const by = sig ?? (killed ? 'SIGTERM' : null);
      done({
        exitCode: by ? 124 : (code ?? 124),
        output: by ? `${output}\n(killed: ${by})` : output,
      });
    });
  });
}

const silent: ConductorLogger = {
  debug: () => {},
  info: () => {},
  warn: () => {},
  error: () => {},
};

/**
 * Resolves every addon's handlers and checks that handlers and declared tools
 * match one to one. A tool name declared by two addons is an error, so the
 * conductor never starts with an ambiguous tool.
 */
export async function loadTools(
  found: readonly DiscoveredTools[],
  host?: ToolHost,
): Promise<ToolRegistry> {
  const entries = new Map<
    string,
    { addon: string; def: ToolDefinition; handler: ToolHandler }
  >();
  for (const addon of found) {
    const fail = (msg: string) => new Error(`addon ${addon.name}: ${msg}`);
    if (addon.tools.contract !== 1)
      throw fail(`unsupported tools contract ${addon.tools.contract}`);
    const names = envOptionNames(addon.options);
    // The addon gets no resolver of its own: it can never ask for another name.
    const { addonEnv: resolveEnv, ...shared } = host ?? {};
    const handlers = await addon.tools.handlers(
      addon.options,
      host && {
        ...(shared as ToolHost),
        // No names, no file read: a bad env file must not break an addon that names none.
        env: () =>
          (names.length ? resolveEnv?.(names) : undefined) ?? {
            values: {},
            sources: {},
            searched: [],
          },
      },
    );
    for (const [name, def] of Object.entries(addon.tools.tools)) {
      const handler = handlers[name];
      if (typeof handler !== 'function')
        throw fail(`no handler for tool ${name}`);
      const taken = entries.get(name);
      if (taken)
        throw new Error(
          `tool ${name} is declared by both ${taken.addon} and ${addon.name}`,
        );
      entries.set(name, { addon: addon.name, def, handler });
    }
    for (const name of Object.keys(handlers))
      if (!(name in addon.tools.tools))
        throw fail(`handler ${name} is not declared`);
  }

  const registry: ToolRegistry = {
    list: () =>
      [...entries].map(([name, { addon, def }]) => ({
        name,
        addon,
        description: def.description,
        inputSchema: payloadSchema(def.input as MessageInput | undefined),
      })),
    call: async (name, args, binding, options = {}) => {
      const entry = entries.get(name);
      if (!entry) throw new Error(`unknown tool ${name}`);
      const valid = validateArgs(
        entry.def.input as MessageInput | undefined,
        args,
      );
      if (!valid.ok)
        throw new Error(
          `${name}: invalid arguments: ${valid.errors.join('; ')}`,
        );
      const signal = options.signal ?? new AbortController().signal;
      return entry.handler({
        ...binding,
        args: args ?? {},
        signal,
        logger: options.logger ?? silent,
        callTool: (next, nextArgs) =>
          registry.call(next, nextArgs, binding, { ...options, signal }),
      });
    },
  };
  return registry;
}
