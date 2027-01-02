// The agent-tool contract on the conductor surface: an addon's preset may
// export `tools` — tool definitions plus LAZY handlers, shaped like the
// inbox contract. The conductor serves them to agent runs through its MCP
// server, and addons call each other's tools through the same registry.
// Every call is bound to one worktree by the caller, never by an argument.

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
import {
  type CommandRunner,
  type CommandRunOptions,
  commandRunner,
  type ShellResult,
} from './commands.js';
import type { ExposePort, UnexposePort } from './expose.js';
import type { Ticket } from './remote.js';
import type { RuntimeEnvironment } from './runtime.js';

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
  /**
   * `command`: the handler reaches processes only through `request.run`, which
   * the worktree's runtime places. Absent: a code tool, always on the host.
   */
  kind?: 'command';
  /**
   * A code tool that runs commands where a worktree's environment lives: it
   * gets `request.run` under this placement key, for its bound worktree or a
   * named one.
   */
  placement?: string;
  /** Offered only where the worktree's environment runs there (`RuntimePlugin.environment`); absent: everywhere. */
  environment?: RuntimeEnvironment;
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
  /** The project of a run without a ticket, which gets the bakers site tools only. */
  project?: {
    id: string;
    workspaceId?: string;
    /** The thread itself; absent in a grant from before it was recorded. */
    thread?: { uuid: string; isolated: boolean };
    /** The ticket a thread is about, whose state it may not change; an epic is the default parent of what it creates. */
    ticket?: { uuid: string; epic: boolean };
  };
  /** Reads the run's ticket from the server at call time; never persisted. */
  currentTicket?: () => Promise<RunTicket>;
  /** Adds links to the run's own ticket with the conductor's credentials; per call, never persisted. */
  addTicketLinks?: (links: { uri: string; title: string }[]) => Promise<void>;
  /** Measures the run's branch per code area, stores it on the run's own ticket and returns the report; per call, never persisted. */
  codeChanges?: () => Promise<string>;
}

export interface ToolRequest extends ToolBinding {
  args: Record<string, unknown>;
  signal: AbortSignal;
  logger: ConductorLogger;
  /** Call another registered tool on the same worktree. */
  callTool(name: string, args?: Record<string, unknown>): Promise<ToolResult>;
  /** Command tools only: runs `command` in `sh -c` for this worktree, where its runtime places it; `args` are `"$@"`. */
  run?(
    command: string,
    options?: Pick<CommandRunOptions, 'args' | 'timeoutMs'> & {
      /** Placed code tools only: another worktree than the bound one. */
      worktreePath?: string;
      /** Placed code tools only: the output tail kept, default 64 KiB. */
      maxBytes?: number;
      /** Placed code tools only: stdout alone, the runtime wrapper's stderr dropped. */
      stdoutOnly?: boolean;
    },
  ): Promise<ShellResult>;
  /** The addons' `expose_port` listeners combined; absent keeps every target. */
  exposePort?: ExposePort;
  /** The addons' `unexpose_port` listeners combined. */
  unexposePort?: UnexposePort;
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
  /** With a worktree: only the tools offered where its environment runs. */
  list(worktreePath?: string): ListedTool[];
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

export interface ProvisionOptions {
  /** `hooks.provision_exec`: commands by key. */
  exec?: Record<string, ProvisionExecCommand>;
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
  runner: CommandRunner = commandRunner(),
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
        await runner.run(
          'provision_up',
          req.worktreePath,
          commandFor(req.args.profile),
          { join: true },
        ),
      );
  }
  if (Object.keys(exec).length > 0) {
    const withArgs = Object.keys(exec).filter(
      (key) => typeof exec[key] === 'object' && exec[key].args === true,
    );
    tools.provision_exec = {
      // A host command: a run whose environment runs in the run uses that environment's own tools.
      environment: 'host',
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
      const plain = typeof entry === 'string' || entry.args !== true;
      if (plain && args.length > 0)
        throw new Error(`provision_exec: ${key} takes no arguments`);
      const command = typeof entry === 'string' ? entry : entry.command;
      return report(
        await runner.run(
          `provision_exec.${key}`,
          req.worktreePath,
          plain ? command : `${command} -- "$@"`,
          { args, signal: req.signal },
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

/** The core `code_changes()` tool: offered to every ticket run, without any configuration. */
export const codeChangesTools: DiscoveredTools[] = [
  {
    name: 'conductor',
    version: '1',
    tools: {
      contract: 1,
      tools: {
        code_changes: {
          description:
            "Count the files and lines this ticket's branch changes per code area against its base branch, and replace the ticket's `code_changes.` metrics with the numbers. Returns the measured commit and base and a finished Markdown table. In an isolated run it measures the commits of the last forge_push.",
        },
      },
      handlers: async () => ({
        code_changes: async (req) => {
          if (!req.codeChanges)
            throw new Error('code_changes needs a ticket to measure');
          return { text: await req.codeChanges() };
        },
      }),
    },
  },
];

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
  runner: CommandRunner = commandRunner(),
  hooks: Pick<ToolRequest, 'exposePort' | 'unexposePort'> = {},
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

  const offered = (def: ToolDefinition, worktreePath: string) =>
    !def.environment ||
    def.environment === runner.runtime(worktreePath).environment;
  const registry: ToolRegistry = {
    list: (worktreePath) =>
      [...entries]
        .filter(
          ([, { def }]) =>
            worktreePath === undefined || offered(def, worktreePath),
        )
        .map(([name, { addon, def }]) => ({
          name,
          addon,
          description: def.description,
          inputSchema: payloadSchema(def.input as MessageInput | undefined),
        })),
    call: async (name, args, binding, options = {}) => {
      const entry = entries.get(name);
      if (!entry) throw new Error(`unknown tool ${name}`);
      if (!offered(entry.def, binding.worktreePath))
        throw new Error(
          `${name} is not offered where this run's environment runs (${runner.runtime(binding.worktreePath).environment})`,
        );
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
        ...hooks,
        // The tool name is its placement key.
        ...(entry.def.kind === 'command'
          ? {
              // Picked, not spread: an addon must not reach env or join.
              run: (command: string, opts: CommandRunOptions = {}) =>
                runner.run(name, binding.worktreePath, command, {
                  args: opts.args,
                  timeoutMs: opts.timeoutMs,
                  signal,
                }),
            }
          : entry.def.placement
            ? {
                run: (
                  command: string,
                  opts: CommandRunOptions & { worktreePath?: string } = {},
                ) =>
                  runner.run(
                    entry.def.placement as string,
                    opts.worktreePath ?? binding.worktreePath,
                    command,
                    {
                      args: opts.args,
                      timeoutMs: opts.timeoutMs,
                      maxBytes: opts.maxBytes,
                      stdoutOnly: opts.stdoutOnly,
                      signal,
                    },
                  ),
              }
            : {}),
      });
    },
  };
  return registry;
}
