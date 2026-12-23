import { hostname } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { createInterface } from 'node:readline';
import { pathToFileURL } from 'node:url';
import type {
  ConfigPlan,
  ConfigPlanOptions,
} from '@bakers-build/conductor/config';
import type {
  BbCommandHost,
  BbConnectionSelection,
  ConfigOperation,
  ConfigReport,
} from '@bakers-build/core';
import {
  addonInstallHint,
  finalizeConfigReport,
  homeBbDir,
  inventoryConfig,
  readAddonCapabilities,
  readRuntimeKinds,
  reportLoadedBbConfigFields,
  resolveBbConnectionSelection,
} from '@bakers-build/core';
import { type Command, Option } from 'commander';

export interface ConfigCommandDeps {
  cwd?: string;
  home?: string;
  isTTY?: boolean;
  env?: NodeJS.ProcessEnv;
  host?: BbCommandHost;
  stdout?: (text: string) => void;
  prompt?: (label: string, secret?: boolean) => Promise<string>;
  stateDir?: string;
}
interface ConfigOptions {
  scope?: string;
  format: 'text' | 'json';
  path?: string;
  project?: string;
  machinePath?: string;
  config?: string;
  connection?: string;
  yes?: boolean;
  online?: boolean;
  dryRun?: boolean;
  projectConnection?: string;
  label?: string;
  baseUrl?: string;
  clientId?: string;
  workspaceId?: string;
  workspace?: string;
  secretEnv?: string;
  authType?: 'client_credentials' | 'device';
  afterCreate?: string;
  afterDone?: string;
  server?: string;
  executor?: string;
  worktree?: string;
}

/** Terminal-only input. Secret characters are never echoed. */
async function promptInput(label: string, secret = false): Promise<string> {
  const rl = createInterface({
    input: process.stdin,
    output: process.stderr,
    terminal: true,
  });
  const terminal = rl as typeof rl & { _writeToOutput: (text: string) => void };
  let muted = false;
  terminal._writeToOutput = (text) => {
    if (!muted) process.stderr.write(text);
  };
  try {
    return await new Promise<string>((resolve, reject) => {
      rl.once('SIGINT', () => reject(new Error('cancelled')));
      rl.question(`${label}: `, (answer) => {
        if (secret) process.stderr.write('\n');
        resolve(answer.trim());
      });
      muted = secret;
    });
  } finally {
    rl.close();
  }
}

const SCOPE_FILE = {
  machine: '~/.bakers/machine.config.js',
  project: '.bakers/project.config.js',
} as const;

/** Check declared scopes without evaluating the user's configuration. */
function checkAddonScopes(
  report: ConfigReport,
  planning: ConfigPlanOptions,
): void {
  const inventory = inventoryConfig(planning);
  for (const file of report.files.filter(
    (f) => f.selected && (f.kind === 'machine' || f.kind === 'project'),
  )) {
    const source = inventory.sources.get(file.path);
    if (!source) continue;
    for (const [key, property] of source.properties) {
      if (
        !/^addons\[\d+\](?:\.use)?$/.test(key) ||
        typeof property.value !== 'string'
      )
        continue;
      const spec = property.value;
      const allowed = planning.capabilities?.[spec]?.scopes;
      const scope = file.kind === 'machine' ? 'machine' : 'project';
      if (!allowed || allowed.includes(scope)) continue;
      const target = allowed.map((s) => SCOPE_FILE[s]).join(' or ');
      report.findings.push({
        stage: 'schema',
        key: 'addons',
        related: [],
        statically_determined: true,
        recheck: 'bakers config check --scope all',
        code: 'addon_scope_not_allowed',
        severity: 'error',
        path: file.path,
        expected: `'${spec}' may be configured only in ${target}.`,
        observed: spec,
        owner: scope,
        remediation: `Move '${spec}' from addons[] of ${file.path} to addons[] of ${target}.`,
      });
      finalizeConfigReport(report);
    }
  }
}

/** Name each listed addon package that is missing; only the runner installs. */
function reportMissingAddons(
  report: ConfigReport,
  unresolved: ConfigRun['unresolvedAddons'],
): void {
  for (const { path, spec } of unresolved) {
    const file = report.files.find((f) => f.selected && f.path === path);
    const remediation = addonInstallHint(spec, path);
    if (!remediation || (file?.kind !== 'machine' && file?.kind !== 'project'))
      continue;
    report.findings.push({
      stage: 'schema',
      key: 'addons',
      related: [],
      statically_determined: true,
      recheck: 'bakers config check --scope all',
      code: 'addon_not_installed',
      severity: 'warning',
      path,
      expected: `'${spec}' is installed where ${path} can resolve it.`,
      observed: spec,
      owner: file.kind,
      remediation: `'${spec}': ${remediation}.`,
    });
  }
}

/** `, N values not checked`: a passing result never hides what it skipped. */
function notCheckedSummary(report: ConfigReport): string {
  const count = report.findings.filter(
    (f) => f.code === 'not_checked' || f.code === 'options_not_checked',
  ).length;
  return count ? `, ${count} value${count === 1 ? '' : 's'} not checked` : '';
}

function renderConfigReport(report: ConfigReport, dryRun = false): string {
  const lines = [
    `bakers config ${report.operation}: ${report.result}${notCheckedSummary(report)}${dryRun ? ' (dry run; no files written)' : ''}`,
    `Scope: ${report.resolved_scopes.join(', ')}`,
    `Machine root: ${report.roots.machine}`,
    `Connection root: ${report.roots.connection}`,
    `Project root: ${report.roots.project ?? 'not applicable'}`,
  ];
  for (const file of report.files.filter((file) => file.selected))
    lines.push(
      `${file.layer}: ${file.path} (${file.state}; schema ${file.version.effective ?? 'unversioned'} → ${file.version.current ?? 'unversioned'}; ${file.fingerprint ?? 'absent'})`,
    );
  if (report.machine_policy) {
    const { tunnel, source } = report.machine_policy;
    lines.push(
      `Machine tunnel: ${tunnel === null ? 'unresolved' : tunnel} (from ${source})`,
    );
  }
  for (const [slot, origin] of Object.entries(report.slot_sources ?? {}))
    lines.push(`${slot[0]?.toUpperCase()}${slot.slice(1)}: ${origin}`);
  if (report.executor_source)
    lines.push(`Executor: from ${report.executor_source}`);
  if (report.connection_resolution) {
    const selected = report.connection_resolution;
    lines.push(
      `Connection: ${selected.id} (${selected.selected_by}) — ${selected.path}`,
    );
    for (const field of selected.fields)
      lines.push(
        `  ${field.key}: ${String(field.value)} (from ${field.source})`,
      );
  }
  for (const change of report.changes)
    lines.push(
      `${change.path}: schema ${change.before_version ?? 'absent/unversioned'} → ${change.after_version ?? 'unversioned'}\n${change.diff}`,
    );
  for (const finding of report.findings)
    lines.push(
      `${finding.severity} ${finding.code}: ${finding.path}${finding.key ? ` [${finding.key}]` : ''}\n  ${finding.expected}\n  ${finding.remediation}\n  Recheck: ${finding.recheck}`,
    );
  lines.push(
    `Offline: ${report.verification.offline.status}. Online: ${report.verification.online.status} — ${report.verification.online.reason}`,
  );
  if (report.operation === 'init' && report.result !== 'ok')
    lines.push(
      'Setup incomplete. Prepared files remain available for repair; inspect the file states above.',
    );
  if (
    report.operation === 'upgrade' &&
    report.verification.readiness === 'unverified'
  )
    lines.push(
      'Connection readiness is unverified; successful migration does not verify server access.',
    );
  return `${lines.join('\n')}\n`;
}

const PROJECT_SLOTS = ['server', 'executor', 'worktree'] as const;

/** One invocation: its fixed surroundings and the plan input the steps fill. */
interface ConfigRun {
  operation: ConfigOperation;
  options: ConfigOptions;
  deps: ConfigCommandDeps;
  conductor: typeof import('@bakers-build/conductor/config');
  cwd: string;
  env: NodeJS.ProcessEnv;
  /** An aborted prompt; the run then only reports. */
  cancelled: boolean;
  /** The same object as `planning.inputs`. */
  inputs: NonNullable<ConfigPlanOptions['inputs']>;
  planning: ConfigPlanOptions;
  /** Listed addons that do not resolve from the config file naming them. */
  unresolvedAddons: Array<{ path: string; spec: string }>;
}

function defaultMachineLabel(): string | undefined {
  return hostname().split('.')[0];
}

function inputsFromOptions(
  options: ConfigOptions,
  env: NodeJS.ProcessEnv,
  interactive: boolean,
): ConfigRun['inputs'] {
  const inputs: ConfigRun['inputs'] = {};
  for (const key of [
    'label',
    'baseUrl',
    'clientId',
    'workspaceId',
    'workspace',
  ] as const) {
    const value = options[key];
    if (value !== undefined) inputs[key] = value;
  }
  // Without a terminal to ask, the machine label is the short hostname.
  const defaultLabel = defaultMachineLabel();
  if (!interactive && inputs.label === undefined && defaultLabel)
    inputs.label = defaultLabel;
  const secret = options.secretEnv ? env[options.secretEnv] : undefined;
  if (secret !== undefined) inputs.secret = secret;
  if (options.authType)
    inputs.authType =
      options.authType === 'client_credentials'
        ? 'oauth2_client_credentials'
        : 'oauth2_device_code';
  if (options.afterCreate !== undefined || options.afterDone !== undefined)
    inputs.hooks = {
      ...(options.afterCreate ? { after_create: options.afterCreate } : {}),
      ...(options.afterDone ? { after_done: options.afterDone } : {}),
    };
  return inputs;
}

function planningFromOptions(
  operation: ConfigOperation,
  options: ConfigOptions,
  deps: ConfigCommandDeps,
  cwd: string,
  inputs: ConfigRun['inputs'],
  hiddenScope: string | undefined,
): ConfigPlanOptions {
  const planning: ConfigPlanOptions = {
    operation,
    cwd,
    // Only forward an explicitly injected home; absent, core resolves the
    // `.bakers` root itself and honours BAKERS_HOME.
    ...(deps.home !== undefined ? { home: deps.home } : {}),
    inputs,
    // Addon option schemas resolve from this CLI install, as the loader's do.
    addonBases: [import.meta.url],
    // `bakers init` (hiddenScope !== undefined) never pulls the project
    // layer in, even inside a project checkout (BB-496 finding 1).
    ...(hiddenScope !== undefined ? { excludeProjectLayer: true } : {}),
  };
  for (const key of ['scope', 'path', 'project', 'machinePath'] as const) {
    const value = options[key];
    if (value !== undefined) planning[key] = value;
  }
  if (options.config !== undefined) planning.connectionPath = options.config;
  else if (options.connection !== undefined) {
    if (!/^[A-Za-z0-9][A-Za-z0-9._-]*$/.test(options.connection))
      throw new Error(
        '--connection must be an identifier containing letters, numbers, dot, underscore or hyphen.',
      );
    planning.connectionPath = join(
      homeBbDir(deps.home),
      'connections',
      `${options.connection}.js`,
    );
  }
  return planning;
}

/** The connection this run reads; undefined when it creates one or needs none. */
async function selectConnection(
  run: ConfigRun,
): Promise<BbConnectionSelection | undefined> {
  const { operation, options, deps } = run;
  const initializesNamedConnection =
    operation === 'init' &&
    options.connection !== undefined &&
    ['connection', 'all'].includes(options.scope ?? '');
  if (initializesNamedConnection || options.scope === 'machine')
    return undefined;
  const selected = await resolveBbConnectionSelection({
    cwd: run.cwd,
    // Only forward an explicitly injected home; absent, core resolves
    // the `.bakers` root itself and honours BAKERS_HOME (same rule as the
    // `planningFromOptions` above — a stray `?? homedir()` here would
    // resolve this command's connection selection under `~/.bakers` while
    // the rest of it honours the override).
    ...(deps.home !== undefined ? { home: deps.home } : {}),
    env: run.env,
    ...(options.config ? { explicit: options.config } : {}),
    ...(options.connection ? { connection: options.connection } : {}),
  });
  run.planning.connectionPath = selected.path;
  return selected;
}

/** Static inventory supplies package names; only preset modules are imported. */
async function loadAddonFacts(run: ConfigRun): Promise<void> {
  const { options, planning } = run;
  const slots: NonNullable<ConfigPlanOptions['slots']> = {};
  for (const slot of PROJECT_SLOTS)
    if (options[slot] !== undefined) slots[slot] = options[slot];
  planning.slots = slots;
  const sources = inventoryConfig(planning).sources;
  const projectBases = [
    pathToFileURL(`${resolve(run.cwd, options.path ?? '.')}/`).href,
    import.meta.url,
  ];
  const capabilities: NonNullable<ConfigPlanOptions['capabilities']> = {};
  planning.capabilities = capabilities;
  const runtimeKinds = {};
  for (const [path, source] of sources) {
    const specs = [...source.properties]
      .filter(
        ([key, property]) =>
          /^addons\[\d+\](?:\.use)?$/.test(key) &&
          typeof property.value === 'string',
      )
      .map(([, property]) => property.value as string);
    const bases = [pathToFileURL(`${dirname(path)}/`).href, ...projectBases];
    const found = await readAddonCapabilities(specs, bases);
    Object.assign(capabilities, found);
    for (const spec of new Set(specs))
      if (!found[spec]) run.unresolvedAddons.push({ path, spec });
    // The protected-path check needs to know where each runtime runs commands.
    const runtimeSpecs = [...source.properties]
      .filter(
        ([key, property]) =>
          /^runtime\.catalog\[\d+\]\.use$/.test(key) &&
          typeof property.value === 'string',
      )
      .map(([, property]) => property.value as string);
    Object.assign(
      runtimeKinds,
      await readRuntimeKinds(
        [
          ...specs.filter((spec) => spec.includes('addon-runtime-')),
          ...runtimeSpecs,
        ],
        bases,
      ),
    );
  }
  planning.runtimeKinds = runtimeKinds;
  Object.assign(
    capabilities,
    await readAddonCapabilities(
      [...Object.values(slots), run.conductor.DEFAULT_SLOT_ADDON],
      projectBases,
    ),
  );
}

/** Plan with the values nobody has to be asked for. */
function planWithDefaults(run: ConfigRun): {
  plan: ConfigPlan;
  freshConnection: boolean;
} {
  const { operation, options, inputs, planning } = run;
  const { planConfig } = run.conductor;
  let plan = planConfig(planning);
  if (
    operation === 'init' &&
    options.project &&
    !options.path &&
    ['project', 'all'].includes(options.scope ?? '') &&
    !plan.report.roots.project
  ) {
    planning.path = run.cwd;
    plan = planConfig(planning);
  }
  const freshConnection =
    operation === 'init' &&
    plan.report.resolved_scopes.includes('connection') &&
    plan.report.files.some(
      (file) =>
        file.kind === 'connection' && file.selected && file.state === 'absent',
    );
  // No sign-in question: device code is the only way `bakers config init`
  // offers (BB-496). `--auth-type client_credentials` remains for the
  // internal/CI path but is never interviewed for or invented outside
  // it — this default applies whether or not a terminal is attached, so
  // a non-interactive `bakers init --yes` gets the same secret-free
  // connection an interactive run does. A caller who already supplied a
  // secret (`--secret-env`) evidently wants client_credentials and is
  // left alone rather than silently switched to device code.
  if (
    freshConnection &&
    inputs.authType === undefined &&
    inputs.secret === undefined
  ) {
    inputs.authType = 'oauth2_device_code';
    plan = planConfig(planning);
  }
  return { plan, freshConnection };
}

/** Ask for each required value the plan still misses, replanning per answer. */
async function promptMissingInputs(
  run: ConfigRun,
  initialPlan: ConfigPlan,
  freshConnection: boolean,
): Promise<ConfigPlan> {
  const { inputs } = run;
  const prompt = run.deps.prompt ?? promptInput;
  let plan = initialPlan;
  const deviceCode = inputs.authType === 'oauth2_device_code';
  const fields = (
    [
      ['label', 'label', 'Machine label'],
      ['baseUrl', 'site.base_url', 'Server base URL'],
      ['clientId', 'client_id', 'OAuth client identifier'],
      ['secret', 'client_secret', 'OAuth client secret'],
      ['workspaceId', 'workspace_id', 'Workspace UUID'],
      ['workspace', 'project.workspace', 'Workspace name'],
    ] as const
  ).filter(([input]) => !(deviceCode && input === 'secret'));
  for (const [input, key, label] of fields) {
    const requiredForFreshConnection =
      freshConnection &&
      (deviceCode
        ? ['baseUrl', 'clientId']
        : ['baseUrl', 'clientId', 'secret']
      ).includes(input);
    if (
      inputs[input] !== undefined ||
      (!requiredForFreshConnection &&
        !plan.report.findings.some(
          (f) =>
            plan.report.resolved_scopes.includes(f.owner) &&
            f.code === 'missing_required_key' &&
            (f.key === key || f.key?.endsWith(`.${key}`)),
        ))
    )
      continue;
    try {
      const suggested =
        input === 'label'
          ? defaultMachineLabel()
          : input === 'baseUrl'
            ? // Suggests keytec's own fleet instance so pressing Enter
              // reaches a working setup with no site to look up first;
              // it is a default, not a requirement — any base URL
              // typed over it is used verbatim (BB-496).
              'https://app.bakers.build'
            : deviceCode && input === 'clientId'
              ? 'bakers-cli'
              : undefined;
      const answer =
        (await prompt(
          `${label}${suggested ? ` [${suggested}]` : ''}`,
          input === 'secret',
        )) || suggested;
      if (answer !== undefined) inputs[input] = answer;
    } catch {
      run.cancelled = true;
      break;
    }
    plan = run.conductor.planConfig(run.planning);
  }
  return plan;
}

function reportCancelled(report: ConfigReport, cwd: string): void {
  report.findings.push({
    code: 'cancelled_selection',
    severity: 'error',
    stage: 'scope',
    path: cwd,
    key: null,
    expected: 'Explicit setup input is required.',
    observed: null,
    owner: 'project',
    related: [],
    statically_determined: false,
    remediation:
      'Rerun bakers config init with an explicit --scope and required input flags.',
    recheck: 'bakers config check --scope all',
  });
  report.result = 'blocked';
}

/** Write the plan, then report the state a fresh check finds on disk. */
function applyPlan(run: ConfigRun, plan: ConfigPlan): ConfigReport {
  const report = run.conductor.applyConfigPlan(plan);
  if (!report.findings.some((f) => f.severity === 'error')) {
    const current = run.conductor.planConfig({
      ...run.planning,
      operation: 'check',
      slots: {},
    }).report;
    report.files = current.files;
    report.findings = current.findings;
    report.result = current.result;
    report.verification = current.verification;
    if (current.slot_sources) report.slot_sources = current.slot_sources;
  }
  return report;
}

/** The grant type the OAuth plugin of a connection file declares. */
async function readConnectionGrant(path: string): Promise<unknown> {
  try {
    const fields = await reportLoadedBbConfigFields(path);
    // Locate the OAuth plugin by identity. Its grant is the only one
    // that says anything about signing in, and any plugin may carry a
    // `with.type` of its own, so matching on field shape alone reads
    // whichever happens to come first.
    const prefix = fields
      .find(
        (field) =>
          /^plugins\[\d+\]\.plugin$/.test(field.key) &&
          field.value === '@dropsh/plugin-oauth2',
      )
      ?.key.replace(/\.plugin$/, '');
    if (prefix === undefined) return undefined;
    return fields.find((field) => field.key === `${prefix}.with.type`)?.value;
  } catch {
    // Inventory findings already describe an unreadable or malformed file.
    return undefined;
  }
}

/**
 * A device-code connection authenticates from a session that sign-in
 * creates, and nothing has signed in yet when `init` has only just
 * written the file. Verifying here therefore reports
 * `authentication_failure` on a perfectly correct machine — a symptom
 * named in place of its cause, and the reason `bakers init` used to end
 * `failed` on every fresh setup. Writing the connection and signing in
 * are two steps, so `init` reports the second as outstanding instead.
 * An explicit `--online` still verifies, so the deferral is gated on
 * the whole predicate rather than on the file read alone — otherwise
 * `--auth-type device` defers the very check the operator asked for.
 * Read the grant off the connection that is about to be verified, not
 * off `--auth-type`: a repeat `bakers init` supplies no flag and writes
 * nothing, and keying on the input would leave exactly that run — the
 * one an operator uses as a diagnostic — reporting a failure again. A
 * read that fails falls through to the check, so a broken file is
 * reported rather than quietly skipped.
 */
async function awaitsSignIn(run: ConfigRun): Promise<boolean> {
  const { operation, options, inputs, planning } = run;
  const connectionGrant =
    operation === 'init' && planning.connectionPath
      ? await readConnectionGrant(planning.connectionPath)
      : undefined;
  return (
    !options.online &&
    (inputs.authType === 'oauth2_device_code' ||
      connectionGrant === 'oauth2_device_code')
  );
}

function commandHost(run: ConfigRun): BbCommandHost {
  return (
    run.deps.host ?? {
      resolveBases: [import.meta.url, pathToFileURL(`${run.cwd}/`).href],
    }
  );
}

/** Verify online access, or say in the report why that did not happen. */
async function verifyOnline(
  run: ConfigRun,
  report: ConfigReport,
  freshConnection: boolean,
): Promise<ConfigReport> {
  const { operation, options, deps, cwd, inputs } = run;
  const signInPending = await awaitsSignIn(run);
  if (options.dryRun || (operation !== 'init' && !options.online))
    return report;
  if (
    !run.cancelled &&
    !signInPending &&
    !report.findings.some((f) => f.severity === 'error')
  ) {
    const { verifyConfigConnections } = await import('@bakers-build/core');
    return verifyConfigConnections(report, {
      cwd,
      host: commandHost(run),
      ...(deps.stateDir ? { stateDir: deps.stateDir } : {}),
      // A fresh device-code connection cannot be verified without a
      // human confirming the code, so it is left to the ordinary
      // session-based check (which fails fast rather than polling
      // forever for a confirmation that never arrives).
      ...(freshConnection && inputs.authType !== 'oauth2_device_code'
        ? { ephemeralClientCredentials: true }
        : {}),
    });
  }
  if (report.verification.online.status === 'not_applicable') return report;
  const reason = signInPending
    ? await signInReason(run)
    : 'Online validation skipped because offline errors require repair or input was cancelled.';
  report.verification.online.reason = reason;
  report.verification.skipped.push({
    path: report.roots.connection,
    stage: 'online',
    reason,
  });
  return report;
}

/**
 * `bakers init` is also the diagnostic an operator re-runs on a finished
 * setup. Naming sign-in as the next step there is the one instruction
 * that is certainly wrong, so say which of the two situations this is.
 */
async function signInReason(run: ConfigRun): Promise<string> {
  const { deps, planning } = run;
  const { hasStoredBbSession } = await import('@bakers-build/core');
  return (await hasStoredBbSession(commandHost(run), {
    cwd: run.cwd,
    ...(planning.connectionPath ? { explicit: planning.connectionPath } : {}),
    ...(deps.stateDir ? { stateDir: deps.stateDir } : {}),
  }))
    ? 'A session for this connection already exists; verify it with bakers config check --scope connection --online.'
    : 'Sign-in is the next step: run bakers auth login, then bakers config check --scope connection --online.';
}

async function reportConnectionResolution(
  { options, planning }: ConfigRun,
  report: ConfigReport,
  selectedConnection: BbConnectionSelection | undefined,
): Promise<void> {
  const resolution =
    selectedConnection ??
    (planning.connectionPath
      ? {
          path: planning.connectionPath,
          connectionId: options.connection ?? 'default',
          selectionSource: options.connection
            ? 'flag-connection'
            : 'flag-config',
        }
      : undefined);
  if (!resolution) return;
  let fields: NonNullable<ConfigReport['connection_resolution']>['fields'] = [];
  try {
    fields = await reportLoadedBbConfigFields(resolution.path);
  } catch {
    // Inventory findings already describe an unreadable or malformed file.
  }
  report.connection_resolution = {
    id: resolution.connectionId ?? 'default',
    selected_by: resolution.selectionSource,
    path: resolution.path,
    fields,
  };
}

async function runConfigCommand(
  operation: ConfigOperation,
  options: ConfigOptions,
  deps: ConfigCommandDeps,
  hiddenScope: string | undefined,
): Promise<void> {
  if (hiddenScope !== undefined && options.scope === undefined)
    options.scope = hiddenScope;
  const conductor = await import('@bakers-build/conductor/config');
  if (options.projectConnection !== undefined)
    throw new Error(
      '--project-connection is retired; use --connection <id> or BAKERS_CONNECTION.',
    );
  const cwd = deps.cwd ?? process.cwd();
  const env = deps.env ?? process.env;
  const interactive =
    (deps.isTTY ?? Boolean(process.stdin.isTTY && process.stdout.isTTY)) &&
    !options.yes &&
    !options.dryRun &&
    !env.CI &&
    options.format !== 'json';
  let cancelled = false;
  if (operation === 'init' && !options.scope && interactive) {
    try {
      options.scope = await (deps.prompt ?? promptInput)(
        'Configuration scope (machine, connection, project, all)',
      );
    } catch {
      cancelled = true;
    }
  }
  const inputs = inputsFromOptions(options, env, interactive);
  const run: ConfigRun = {
    operation,
    options,
    deps,
    conductor,
    cwd,
    env,
    cancelled,
    inputs,
    unresolvedAddons: [],
    planning: planningFromOptions(
      operation,
      options,
      deps,
      cwd,
      inputs,
      hiddenScope,
    ),
  };
  const selectedConnection = await selectConnection(run);
  await loadAddonFacts(run);
  const { plan: defaultPlan, freshConnection } = planWithDefaults(run);
  const plan =
    interactive &&
    operation !== 'check' &&
    !run.cancelled &&
    !defaultPlan.report.findings.some((f) => f.stage === 'scope')
      ? await promptMissingInputs(run, defaultPlan, freshConnection)
      : defaultPlan;
  let report = plan.report;
  if (run.cancelled) reportCancelled(report, cwd);
  else if (operation === 'check') {
    checkAddonScopes(report, run.planning);
    reportMissingAddons(report, run.unresolvedAddons);
  } else if (!options.dryRun) report = applyPlan(run, plan);
  report = await verifyOnline(run, report, freshConnection);
  await reportConnectionResolution(run, report, selectedConnection);
  (deps.stdout ?? ((text) => process.stdout.write(text)))(
    options.format === 'json'
      ? `${JSON.stringify(report)}\n`
      : renderConfigReport(report, options.dryRun),
  );
  if (report.result !== 'ok') process.exitCode = 1;
}

function addConfigOptions(command: Command, operation: ConfigOperation): void {
  command
    .option(
      '--scope <scope>',
      'machine | connection | project | all; init requires a scope',
    )
    .addOption(
      new Option('--format <format>', 'report format; JSON disables prompts')
        .choices(['text', 'json'])
        .default('text'),
    )
    .option('--path <directory>', 'project root only')
    .option('--project <name>', 'explicit project name for initialization')
    .option('--machine-path <file>', 'override machine configuration path')
    .option('--config <file>', 'override global connection configuration path')
    .option('--connection <id>', 'named connection from ~/.bakers/connections')
    .option('--yes', 'disable prompts and automatic selections')
    .option(
      '--online',
      'authenticate and verify each selected workspace (project scopes); resolve addons[] entries to check their scopes',
    );
  if (operation === 'init')
    for (const slot of PROJECT_SLOTS)
      command.option(`--${slot} <package>`, `project ${slot} addon`);
  if (operation !== 'check')
    command
      .option(
        '--dry-run',
        'report planned changes without config evaluation, network or writes',
      )
      .addOption(
        new Option(
          '--project-connection <choice>',
          'retired; use --connection',
        ),
      )
      .option(
        '--label <name>',
        'machine display label (default: the short hostname)',
      )
      .option('--base-url <url>', 'connection server URL')
      .option('--client-id <id>', 'OAuth client identifier')
      .option('--workspace-id <uuid>', 'explicit workspace UUID')
      .option('--workspace <name>', 'committed project workspace name')
      .option(
        '--secret-env <name>',
        'environment variable containing the OAuth secret',
      )
      .option(
        '--after-create <command>',
        "committed runner config's after_create hook; empty means none, bakers-cli names no provisioning tool",
      )
      .option(
        '--after-done <command>',
        "committed runner config's after_done hook; empty means none, bakers-cli names no provisioning tool",
      )
      .addOption(
        new Option(
          '--auth-type <type>',
          'sign in with device code (default, no secret) or a client secret (internal/CI)',
        ).choices(['client_credentials', 'device']),
      );
}

/**
 * Attaches one `config <operation>` command to `parent` (either the `config`
 * group or, for the `bakers init` shortcut, `program` itself). `hiddenScope`
 * exists only for that shortcut: `bakers init` resolves to machine + connection
 * without ever showing `--scope` or its value anywhere (not in `--help`, not
 * in a default), since a human running `bakers init` never chooses or sees a
 * scope at all — while `bakers config init` keeps asking for one (or requiring
 * `--scope` explicitly) exactly as before.
 */
function buildConfigCommand(
  parent: Command,
  operation: ConfigOperation,
  deps: ConfigCommandDeps,
  hiddenScope?: string,
  description?: string,
): void {
  const command = parent
    .command(operation)
    .description(
      description ??
        (operation === 'init'
          ? 'initialize or repair selected configuration and verify readiness'
          : operation === 'upgrade'
            ? 'migrate selected configuration without changing existing values'
            : 'validate configuration offline; optionally verify online access'),
    );
  addConfigOptions(command, operation);
  command.action((options: ConfigOptions) =>
    runConfigCommand(operation, options, deps, hiddenScope),
  );
}

export function registerConfig(
  program: Command,
  deps: ConfigCommandDeps = {},
): void {
  const group = program
    .command('config')
    .description(
      'initialize, migrate and validate scoped bakers.build configuration',
    );
  for (const operation of ['init', 'upgrade', 'check'] as ConfigOperation[])
    buildConfigCommand(group, operation, deps);

  // `bakers init` is the user-facing shortcut that sets up machine identity AND
  // the sign-in connection — the two things a human actually needs before
  // running anything else. There is no `--scope` for it at all: it silently
  // resolves both layers (via the same `all` inventory scope `bakers config
  // init --scope all` uses outside a project — config-inventory.ts — but
  // that value is never shown, defaulted, or documented here). The project
  // scope stays reachable only through the full `bakers config init --scope
  // project` command.
  buildConfigCommand(
    program,
    'init',
    deps,
    'all',
    'sign in: sets up machine identity and the connection (not project)',
  );
}
