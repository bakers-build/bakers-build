// BB-224 (Finding 6): the CONDUCTOR-SURFACE CONTRACT, exposed as the
// runtime-light subpath `@bakers-build/conductor/contract`.
//
// This is the module a conductor-surface addon (`addons/remote-drupal`,
// `addons/workspace-git`, `addons/herdr`, `addons/claude`, …) imports. It carries
// ONLY the surface interfaces, the config contract, the preset view, and small
// runtime helpers (such as `stageHome` and the `select*` slot selectors) — it
// imports NO engine, NO commander, NO dropsh runtime. Importing it therefore
// costs an addon nothing at boot, unlike the package main (`@bakers-build/conductor`),
// which pulls the whole run engine + the `conductor` command plugin.
//
// The package main re-exports everything here too, so `import type { BbRemote }
// from '@bakers-build/conductor'` keeps working for type-only consumers.

export {
  AmbiguousProjectNameError,
  type ResolvedBbProjectContext,
  resolveBbProjectContext,
} from './bakers-project-context.js';
export { callRunTool } from './commands/oven-tools.js';
export { THREAD_BRANCH_PREFIX } from './core/base-branch.js';
export {
  type AgentFootprint,
  type AgentModelApi,
  type AgentRunContext,
  type AgentRunIdentity,
  type AgentRunPreparation,
  type AgentRuntimeInfo,
  type BbAgent,
  CONDUCTOR_TOKEN_ENV,
  CONDUCTOR_TOOL_TIMEOUT_MS,
  CONDUCTOR_TOOLS_SERVER,
  CONDUCTOR_URL_ENV,
  DEFAULT_ENV_DENY,
  emptyAgentFootprint,
  matchesEnvDeny,
  type PluginLaunch,
  type RunBind,
  type RunEnvPolicy,
} from './plugins/agent.js';
export {
  approvalMode,
  assertReadOnlyArgs,
  detectKnownOverrides,
  type KnownOptionSpec,
  type KnownOverrides,
  type KnownScalarKind,
  type ResolvedSecurity,
  resolveAgentCliOptions,
  resolveSecurityOptions,
  type SandboxOptions,
  SECURITY_MODES,
  type SecurityMode,
  type SecurityOptions,
  type SecurityReport,
  SHARED_SECURITY_KEY,
  type SharedListKey,
  type SharedSecurity,
  validateAgentArgs,
  validateOptionalBoolean,
  validateOptionalString,
  validateSharedSecurity,
} from './plugins/agent-args.js';
export {
  ensureHome,
  ensurePlugins,
  homeKey,
  homePath,
  type InstalledPlugin,
  lock,
  type MarketplaceDeclaration,
  type PluginHarness,
  pluginCommand,
  remoteCommits,
  sameRepo,
  updatePlugins,
  validateMarketplaces,
} from './plugins/agent-home.js';
export type { CommandRunOptions, EnvCommand } from './plugins/commands.js';
export type {
  BbExecutor,
  ConductorStartContext,
  DaemonContext,
  ExecutorCapabilities,
  HookContext,
  HookListener,
  HookListenerContext,
  HookListenerFn,
  HookName,
  HookResult,
  MachineRegistrationData,
  OpenWorkspaceContext,
  PreviewAccess,
  PreviewSession,
  RunnerCheckRow,
  RunnerContext,
  SpawnedSession,
  SpawnRunInput,
  SpawnRunInputBase,
  SpawnThreadInput,
  VpnAccess,
  VpnSession,
  WorktreeTeardown,
} from './plugins/executor.js';
export type {
  ExposePort,
  ExposePortContext,
  UnexposePort,
} from './plugins/expose.js';
export type {
  DiscoveredInbox,
  InboxBinding,
  InboxMessageHandler,
  InboxMessageRequest,
  InboxMessages,
  LoadedInbox,
} from './plugins/message.js';
export {
  loadInbox,
  validateRequestPayload,
} from './plugins/message.js';
export type {
  AgentCandidate,
  AgentPlugin,
  ExecutorDeps,
  ExecutorPlugin,
  RemotePlugin,
  ResolvedAgent,
  WorkspacePlugin,
} from './plugins/plugins.js';
export {
  resolveAgent,
  selectAgent,
  selectAgents,
  selectExecutor,
  selectRemote,
  selectThreadExecutor,
  selectWorkspace,
} from './plugins/plugins.js';
export {
  type ConductorAddonEntry,
  type ConductorContributions,
  type KitCandidate,
  narrowConductorContributions,
  type Preset,
} from './plugins/preset.js';
export type {
  ActiveRun,
  AddonDefinitionV2,
  AddonRegistration,
  BbRemote,
  ClaimEmpty,
  ClaimedRun,
  ClaimedRunBase,
  ClaimedThreadRun,
  ClaimOptions,
  ClaimWithheld,
  ConductorRegistration,
  ConductorStatus,
  EarlierThreadRun,
  FinalizableRun,
  FrozenTicket,
  InboxMessage,
  InboxSnapshot,
  KeptWorktree,
  LeftoverTicket,
  OpenThreadRun,
  RunMetrics,
  RunPlugins,
  RunWriteAttributes,
  SiteToolClient,
  Thread,
  ThreadPlace,
  ThreadRemote,
  Ticket,
  TicketMetric,
  UncleanTicket,
} from './plugins/remote.js';
export { ConductorTakeoverRequired } from './plugins/remote.js';
export { type RunHomeLayout, stageHome } from './plugins/run-home.js';
export {
  type BbRuntime,
  hostRuntime,
  type RuntimeBoundary,
  type RuntimeEnvironment,
  type RuntimeLaunch,
  type RuntimeLeftover,
  type RuntimePlugin,
  type RuntimeRun,
  type RuntimeTraits,
  runtimeTraits,
} from './plugins/runtime.js';
export {
  installCommand,
  lastLine,
  type SandboxHost,
  type SandboxPreflight,
  sandboxFailures,
  systemSandboxHost,
} from './plugins/sandbox-preflight.js';
export {
  isThreadSession,
  THREAD_PROMPT_START,
} from './plugins/thread-prompt.js';
export type {
  AddonToolHost,
  AddonTools,
  AgentCatalog,
  ToolBinding,
  ToolDefinition,
  ToolHandler,
  ToolHost,
  ToolRequest,
  ToolResult,
} from './plugins/tools.js';
export type {
  BbWorkspace,
  EnsuredWorkspace,
} from './plugins/workspace.js';
export type {
  ConductorEngineConfig,
  ConductorFileConfig,
  ConductorSettings,
} from './types.js';
