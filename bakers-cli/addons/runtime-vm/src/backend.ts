import type {
  AgentRuntimeInfo,
  RuntimeLaunch,
} from '@bakers-build/conductor/contract';
import type { ConductorLogger, RunClone } from '@bakers-build/core';
import type { KitInput } from './kits.js';
import type { ProvisionUp, WarmOptions } from './warm.js';

/** What every VM runtime takes; a backend's options extend it. */
export interface VmOptions {
  /** Hosts each sandbox may reach beyond the backend's own base. */
  allowHosts?: string[];
  /** RAM per sandbox, e.g. `16g`; default `8g`. */
  memory?: string;
  /** CPUs per sandbox; default 4. */
  cpus?: number;
  /** Drop the guest page cache after each run and `provision_up`; default true. */
  trimPageCache?: boolean;
  /** The image a sandbox starts from; it brings what the project needs inside. */
  image?: string;
  /** Kits added to it, in order: bundled or project names, absolute local directories; a backend may take more. */
  kits?: string[];
  /** Values for the kits' arguments, `name` for every kit or `kit.name` for one; they win over the project's. */
  kitArgs?: Record<string, string>;
  /** Per sandbox variable name: the real value and the hosts it is put in for. */
  secrets?: Record<string, { value: string; hosts: string[] }>;
  /** Runtime slot key: `allow` joins allowHosts; a denied host outside `ignore` is logged once per run. */
  network?: { allow?: string[]; ignore?: string[] };
  /** Start new ticket sandboxes from a warm per-project template; absent: cold. */
  warm?: WarmOptions;
  /** @deprecated No effect: `max_parallel` of the machine bounds its tickets, and with them the sandboxes. */
  maxSandboxes?: number;
}

const UNITS: Record<string, number> = {
  '': 1,
  k: 1024,
  m: 1024 ** 2,
  g: 1024 ** 3,
};

/** What one ticket's sandbox may use, for the runner's check against the host's RAM ({@link RuntimePlugin.ticketMemory}). */
export const ticketMemoryOf = (options: Pick<VmOptions, 'memory' | 'warm'>) => {
  const memory = options.memory ?? DEFAULT_MEMORY;
  const [, size, unit = ''] = /^(\d+)([kmg]?)$/i.exec(memory) ?? [];
  if (!size) throw new Error(`invalid memory ${memory}`);
  return {
    bytes: Number(size) * (UNITS[unit.toLowerCase()] as number),
    warm: options.warm !== undefined,
  };
};

/** Without them a sandbox could take half the host's RAM and every CPU. */
export const DEFAULT_MEMORY = '8g';
export const DEFAULT_CPUS = 4;

export interface VmDeps {
  /** `opts.env` is merged over the conductor's env; `opts.input` is written to stdin. */
  exec(
    file: string,
    args: string[],
    opts?: { env?: Record<string, string>; input?: string },
  ): Promise<{ stdout: string }>;
  logger: ConductorLogger;
  /** Ticket directories (mounted into their sandbox) and the host-only state files; named after the runtime. */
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
  /** What the project says about kits ({@link projectKitsOf}). */
  projectKits?: Pick<
    KitInput,
    'project' | 'projectKits' | 'ddevConfig' | 'offered'
  >;
  /** The operator's home, which no mount may hold; default: this process's. */
  home?: string;
}

/** What the host keeps per ticket, outside the directory its sandbox mounts. */
export interface TicketState {
  name: string;
  worktreePath: string;
  mounts: string[];
  /** The agent's harness id it was created for; absent in records made before that was kept. */
  workload?: string;
  /** What {@link VmBackend.record} added. */
  [key: string]: unknown;
}

export interface VmInfo {
  name: string;
  running: boolean;
  /** It ended without a stop. */
  crashed?: boolean;
  /** `<host path>:<path inside>[:ro]` each; absent when the listing shows none. */
  mounts?: string[] | undefined;
}

/** A sandbox must stay as it is while something works in it: the hold ends once it is free. */
export class SandboxInUse extends Error {}

/** The agent a sandbox is made or started for. */
export interface VmAgent
  extends Pick<AgentRuntimeInfo, 'installCommand' | 'modelApi'> {
  /** The model credentials by variable name; the values never go into argv or a record. */
  credentials: Record<string, string>;
}

/** The whole wanted sandbox, so a backend may fix all of it at create. */
export interface VmSpec {
  name: string;
  /** The agent's harness id. */
  workload: string;
  /** Host paths mounted at the same path inside, `:ro` appended when read-only. */
  mounts: string[];
  /** Every host it may reach beyond the backend's own base. */
  hosts: string[];
  agent: VmAgent;
  /** Start from this warm template (its `warmName`); absent: cold. */
  warm?: string | undefined;
}

/** A warm-up as the core orders it; `build` answers like {@link buildWarm}. */
export interface WarmBuild {
  name: string;
  sandbox: string;
  projectRoot: string;
  command: string;
  hosts: string[];
  /** The agent of the run that asked for it. */
  agent: VmAgent;
}

/**
 * One kind of VM. The core decides when something happens and what must hold; a backend knows how.
 * Its VMs give the run's user passwordless `sudo`. Optional members say what a backend cannot do.
 */
export interface VmBackend {
  /** The runtime id (`BbRuntime.id`). */
  id: string;
  /** Starts every message, e.g. `runtime-<id>`. */
  label: string;
  /** The client whose `<cli> exec … <name>` processes on the host mark a sandbox as in use. */
  cli: string;

  list(): Promise<VmInfo[]>;
  exists(name: string): Promise<boolean>;
  /** What {@link create} needs and may fail to get (an image); awaited before a sandbox is removed to replace it. */
  prepare?(agent: VmAgent): Promise<unknown>;
  create(spec: VmSpec): Promise<void>;
  /**
   * Readies a sandbox for the run of `agent`, or for a command (no `agent`), when `exec` alone
   * cannot: what a stop ended, a changed credential.
   */
  start?(name: string, agent?: VmAgent): Promise<void>;
  stop(name: string): Promise<void>;
  /** Also when it does not exist. */
  remove(name: string): Promise<void>;
  /** Runs `sh -c script sh …args` as the run's user; starts a stopped sandbox. */
  exec(
    name: string,
    script: string,
    ...args: string[]
  ): Promise<{ stdout: string }>;

  /** Host command line that runs the agent on the terminal; `env` holds what it sees, values never go in argv. */
  agentLine(
    name: string,
    launch: { cwd: string; home: string; command: string },
    env: Record<string, string>,
  ): string;
  /** Host command line for a tool of the worktree: forwards `"$@"` and the named variables; starts a stopped sandbox. */
  toolLine(
    name: string,
    cwd: string,
    envNames: readonly string[],
    command: string,
  ): string;
  /** Host command line for {@link exec} of `script` without arguments. */
  scriptLine(name: string, script: string): string;

  /** What an operator types to remove a sandbox. */
  removeCommand(name: string, force?: boolean): string;
  /** After a failed remove: what to run, as a sentence. */
  removeHelp(name: string): string;
  /** How `node` gets into a sandbox, continued with "and remove it with …". */
  nodeHelp: string;
  /** Options this backend cannot honour: configured ones are refused at start, never ignored. */
  unsupported?: (keyof VmOptions)[];

  /** Host state the sandboxes need (secrets); runs at start and again after a failure. */
  ready?(): Promise<void>;
  /** Opens `hosts` for a sandbox that exists; absent: they are fixed at create. */
  allow?(name: string, hosts: string[]): Promise<void>;
  /** Kept in the ticket's state, for {@link mismatch}. */
  record?(spec: VmSpec): Record<string, unknown>;
  /**
   * Whether a command tool still works in the running sandbox; rejects when that cannot be told.
   * Its presence lets the core replace an unused sandbox that crashed or no longer fits.
   */
  commandRuns?(name: string): Promise<boolean>;
  /** Why a recorded sandbox must be neither used nor replaced, checked before anything else; says how to go on. */
  refuse?(state: TicketState, clone: RunClone): string | undefined;
  /** Why a recorded sandbox no longer fits the options; the core replaces it or says how to. */
  mismatch?(state: TicketState, spec: VmSpec): string | undefined;
  /** Why a closed ticket's sandbox must stay; the full message after the label. */
  keep?(vm: VmInfo): string | undefined;

  /** URL of the tool server inside, given the host's; absent: unchanged. */
  toolsUrl?(hostUrl: string): string;
  /** What the agent prepares with instead of its real credentials. */
  agentEnv?(
    agent: AgentRuntimeInfo,
    credentials: Record<string, string>,
  ): Record<string, string>;
  /** Everything a run needs in its sandbox before the launch; returns the env of {@link agentLine}. */
  prepareLaunch(
    name: string,
    launch: RuntimeLaunch,
    env: Record<string, string>,
    credentials: Record<string, string>,
  ): Promise<Record<string, string>>;
  /** Undoes {@link prepareLaunch}; never rejects. */
  cleanupRun?(uuid: string): Promise<void>;

  /** Cumulative counts of refused hosts; absent: the runtime reports none. */
  blocked?: {
    /** What is read, for the warning when it cannot be. */
    source: string;
    counts(name: string): Promise<Map<string, number>>;
  };
  /** Absent: the `warm` option is refused. */
  warm?: {
    /** Parts of the template's identity beside project, image and profile. */
    variant: string[];
    supports(workload: string): boolean;
    /** The template's name in the backend's store. */
    templateOf(name: string): string;
    listed(name: string): Promise<boolean>;
    build(w: WarmBuild): Promise<'saved' | 'locked' | 'failed'>;
    /** Finishes a sandbox created from a template; never rejects. */
    restored?(vm: string, name: string): Promise<void>;
  };
}
