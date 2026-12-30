// BB-201: the `bakers` plugin-host contract + the split-config helpers.

export type {
  BbConfigResolution,
  BbConfigSource,
} from './cli/bakers-dir.js';
export {
  findBbConfig,
  findBbDir,
  findConfigProjectBbDir,
  findProjectBbDir,
  homeBbDir,
  resolveBbConfigPath,
  resolveConfigPath,
  stemForConfigFile,
} from './cli/bakers-dir.js';
export type { BbCommandHost, BbCommandPlugin } from './cli/commands.js';
export {
  type ConfigInventory,
  type ConfigInventoryOptions,
  inventoryConfig,
} from './cli/config-inventory.js';
export {
  type ConfigOnlineOptions,
  createBbConnectionClient,
  createBbConnectionContext,
  hasStoredBbSession,
  verifyConfigConnections,
  withBakersClientHeader,
} from './cli/config-online.js';
export {
  type RuntimeKinds,
  readRuntimeKinds,
} from './cli/config-protected-paths.js';
export type {
  ConfigChange,
  ConfigFileKind,
  ConfigFileReport,
  ConfigFinding,
  ConfigFindingCode,
  ConfigLayer,
  ConfigLocation,
  ConfigOperation,
  ConfigReport,
  ConfigScope,
} from './cli/config-report.js';
export {
  configRecheckCommand,
  finalizeConfigReport,
} from './cli/config-report.js';
// BB-230: the comment-aware config-SOURCE scanner. Owned by the kernel so the
// content-gated legacy connection read (`findBbConfig`) and the conductor's
// BB-218 strip pass share one answer to "which top-level properties does this
// config source declare?" — core is layer 0 and cannot import the conductor's copy.
export {
  type ConfigSourceInspection,
  type ConfigSourceProperty,
  declaresTopLevelKey,
  findDefaultExportObject,
  inspectConfigSource,
  matchDelimiter,
  type PropEntry,
  readKey,
  scanTopLevelProperties,
  scanToTopLevelComma,
  skipBlockComment,
  skipLineComment,
  skipString,
  skipTrivia,
} from './cli/config-source.js';
export {
  addonOptionKeys,
  addonOptionProblems,
  assertValidConfig,
  type ConfigKind,
  checkConfigText,
  configAjv,
  coreSchemaPath,
  type SchemaProblem,
  type StaticConfig,
  slotKeys,
  staticConfig,
  validateConfig,
} from './cli/config-validate.js';
export {
  HOME_IMPORT_EXPRESSION_PATTERN,
  importConfig,
} from './cli/import-config.js';
export {
  type LayeredUiEntryLayer,
  machineUiConfigPath,
  projectConductorConfigPath,
  readUiEntryLayers,
} from './cli/layered-ui-entries.js';
export {
  type BbConnectionConfig,
  BbConnectionConfigError,
  type BbConnectionGlobals,
  type BbConnectionLoadOptions,
  type BbConnectionSelection,
  type EffectiveConnectionField,
  loadBbConfig,
  loadBbConnectionBootstrap,
  reportLoadedBbConfigFields,
  resolveBbConnectionSelection,
} from './cli/load-bakers-config.js';
export { isValidMachineConnectionUrl } from './cli/machine-connection.js';
export {
  type AgentRoutes,
  assertSchemaVersion,
  CONFIG_SCHEMA_VERSION,
  type MachineContext,
  machineContextPath,
  readMachineContext,
  resolveMachineContextPath,
} from './cli/machine-context.js';
export { corePackageRoot } from './cli/paths.js';
export { resolveModuleEslintStyle } from './cli/resolve-module.js';
export {
  BB_PACKAGE,
  checkForUpdate,
  compareVersions,
  declineUpdate,
  defaultUpdateCachePath,
  fetchLatestVersion,
  fetchUpdateNotice,
  printVersionLine,
  REGISTRY_LATEST_URL,
  readCliVersion,
  resolveCliVersion,
  UNKNOWN_VERSION,
  UPDATE_CHECK_TTL_MS,
  type UpdateCheckOptions,
  type UpdateCheckResult,
  updateNotice,
} from './cli/version-check.js';
export {
  discoverBbWorkspaces,
  loadReadyBbConnection,
  resolveWorkspaceSelector,
  type WorkspaceChoice,
  type WorkspaceRecoveryOptions,
  workspaceSearchCommand,
} from './cli/workspace-recovery.js';
export type {
  ConnectionConfig,
  MachineConfig,
  ProjectConfig,
} from './config-types.generated.js';
export {
  configHomeOf,
  defaultRootGitExec,
  deriveCheckoutRoot,
  type RootGitExec,
  stopMarkerOf,
} from './core/checkout-root.js';
export { configExport, hideEnvValues, hideInError } from './core/config-env.js';
export {
  DispatchBlocked,
  isDispatchBlocked,
} from './core/dispatch-blocked.js';
export {
  CommandRunner,
  ExecError,
  exec,
  setDefaultCommandRunner,
} from './core/exec.js';
export {
  type GitSandboxPaths,
  gitSandboxPaths,
  withoutGitDirs,
} from './core/git-sandbox.js';
export {
  hostCommandEntry,
  unprotectedEntryPoints,
} from './core/host-commands.js';
export { hostExecutes, lockedPaths } from './core/host-executes.js';
export {
  type AllowRewrite,
  backupRunClone,
  importRunBranch,
  RewrittenCommitsError,
  refreshRunTarget,
  runCloneTip,
  transferIsolatedCommit,
  undoTransfer,
} from './core/isolated-git.js';
export {
  type ConductorLiveness,
  type ConductorLivenessInput,
  deriveConductorLiveness,
  toUnixSeconds,
} from './core/liveness.js';
export { type ConductorLogger, createLogger } from './core/logger.js';
export {
  type MountBind,
  type MountPlan,
  MountPlanError,
  validateMountPlan,
} from './core/mount-plan.js';
export {
  alive,
  defaultProcProbe,
  defaultRunProcessProbe,
  findRunProcesses,
  killRunProcesses,
  type ProcessIdentity,
  type ProcessProbe,
  type ProcProbe,
  processIdentity,
  type RunProcessProbe,
  type SignalFailureReason,
  type SignalOutcome,
  type SignalVerifiedInput,
  type StopWaits,
  signalVerifiedProcess,
  stopOwned,
  type VerifyOutcome,
  type VerifyProcessInput,
  verifyConductorProcess,
} from './core/proc.js';
export { protectedProjectPaths } from './core/protected-project-paths.js';
export { normalizeRepoUrl } from './core/repo-url.js';
export { restoreWritable } from './core/restore-writable.js';
export {
  createRunClone,
  loadRunClone,
  type RunClone,
  type RunCloneOptions,
  registerRunCloneWorktree,
  removeRunClone,
  runCloneGitDir,
  type SetAside,
  saveRunClone,
  setAsideChanges,
} from './core/run-clone.js';
export { cliRootOf } from './core/runtime-paths.js';
export {
  type AddonEnv,
  addonEnv,
  addonEnvSources,
  type EnvFiles,
  type EnvKey,
  envLayerPaths,
  envOptionNames,
  envsDir,
  layeredEnv,
  loadEnvFiles,
  loadSecretsFile,
  parseSecretsFile,
  pickSecrets,
  type RunEnvInput,
  resolveRunEnv,
  type Secrets,
  secretsFilePath,
} from './core/secrets-file.js';
export { shellQuote } from './core/shell.js';
export { DEFAULT_SLUG_MAX_LENGTH, slugify } from './core/slug.js';
export { bumpUiRefresh, UI_REFRESH_FILE } from './core/ui-refresh.js';
// BB-215: the Storybook-style preset contract + the shared addon discovery.
// BB-224 (Finding 6): SURFACE-AGNOSTIC only. The conductor-surface interfaces
// (`BbRemote`/`BbExecutor`/`BbWorkspace`/`BbAgent`, the four `*Plugin`
// interfaces, `ExecutorDeps`, `AgentCandidate`/`ResolvedAgent`, the `select*`
// selectors), the config contract (`ConductorSettings`/`ConductorFileConfig`/
// `ConductorEngineConfig`) and every built-in IMPLEMENTATION have moved out of
// this kernel — the contract to `@bakers-build/conductor` (subpath
// `@bakers-build/conductor/contract`), the impls to their own addons
// (`@bakers-build/addon-remote-drupal`, `@bakers-build/addon-workspace-git`,
// `@bakers-build/addon-auth-basic`, `@bakers-build/addon-fake`). `loadInstructions` moved to
// `@bakers-build/addon-workspace-git`. Core ships NO plugin implementations.
export {
  AddonUnresolvedError,
  discoverAddons,
  loadAddonPreset,
  normalizeEntry,
  type ResolvedConductorSlots,
  resolveConductorSlots,
} from './plugins/discover-addons.js';
export {
  type AddonEntry,
  type AddonScope,
  type BbPreset,
  type BbSurface,
  type CommandDescriptor,
  type DiscoveredContributions,
  emptyContributions,
  type OpaqueAccumulator,
  PRESET_FUNCTION_KEYS,
  SURFACE_KEYS,
} from './plugins/preset.js';
export {
  type AddonCapabilities,
  type AddonCapability,
  type AddonScopeFinding,
  type AddonScopeInput,
  addonInstallHint,
  discoverScoped,
  type EffectiveAddon,
  readAddonCapabilities,
  readConfigAddons,
  readEffectiveAddon,
  runnerInstallsInto,
  scopeAddons,
} from './plugins/scoped-addons.js';
export {
  matchesHost,
  type SlotOptions,
  type SlotOptionsInput,
  type SlotSource,
  type SlotValues,
  slotOptions,
} from './plugins/slot-options.js';
// BB-194 AC-2: there is no agent-host contract here; `bakers ui` no longer
// hosts agents.
export { type TestAccount, testAccountErrors } from './test-accounts.js';
