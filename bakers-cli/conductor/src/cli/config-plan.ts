import { execFileSync } from 'node:child_process';
import { createHash, randomUUID } from 'node:crypto';
import {
  chmodSync,
  existsSync,
  mkdirSync,
  readFileSync,
  renameSync,
  rmSync,
  statSync,
  writeFileSync,
} from 'node:fs';
import { createRequire } from 'node:module';
import { dirname } from 'node:path';
import {
  type AddonCapabilities,
  type ConfigFileReport,
  type ConfigFinding,
  type ConfigFindingCode,
  type ConfigInventoryOptions,
  type ConfigReport,
  configRecheckCommand,
  finalizeConfigReport,
  inventoryConfig,
  shellQuote,
} from '@bakers-build/core';
import { migrateAgentPolicies } from './config-agent-migration.js';
import { ConfigDraft } from './config-draft.js';
import { applyMigrations, BB_CONFIG_SCHEMA_VERSION } from './config-schema.js';
import {
  ConfigSourceEditor,
  redactConfigSource,
} from './config-source-edit.js';
import {
  type ConnectionAuthType,
  DEFAULT_SLOT_ADDON,
  ESSENTIALS_ADDON,
  renderCommittedConfig,
  renderGlobalConnection,
  renderHostMachine,
} from './config-templates.js';
import { oauthPrefix, validateConfigSources } from './config-validation.js';

// The host reads this addon's capabilities before a fresh project file exists.
export { DEFAULT_SLOT_ADDON } from './config-templates.js';

export interface ConfigPlanOptions extends ConfigInventoryOptions {
  capabilities?: AddonCapabilities;
  slots?: Partial<Record<'server' | 'executor' | 'worktree', string>>;
  inputs?: {
    /** Machine display label; the machine UUID is always generated. */
    label?: string;
    baseUrl?: string;
    clientId?: string;
    secret?: string;
    workspaceId?: string;
    workspace?: string;
    authType?: ConnectionAuthType;
    /** The operator's own answer for each lifecycle hook; bakers-cli names no provisioning tool. */
    hooks?: { after_create?: string; after_done?: string };
  };
}
export interface ConfigWrite {
  path: string;
  before: string | null;
  after: string | null;
  mode: number;
}
/** Only report is safe to serialize. Writes contain private source text. */
export interface ConfigPlan {
  report: ConfigReport;
  writes: ConfigWrite[];
  fingerprints: Map<string, string | null>;
}
// Every config file is at schema v1; no migration step exists yet.
const CURRENT = {
  machine: 1,
  project: 1,
  connection: 1,
  'project-connection': 1,
};
function fingerprint(text: string) {
  return `sha256:${createHash('sha256').update(text).digest('hex')}`;
}
function readFingerprint(path: string) {
  try {
    return fingerprint(readFileSync(path, 'utf8'));
  } catch (error) {
    if ((error as NodeJS.ErrnoException).code === 'ENOENT') return null;
    throw error;
  }
}

/** Inventory, transform in memory, validate the complete proposed installation. */
export function planConfig(options: ConfigPlanOptions = {}): ConfigPlan {
  assertSlotSelection(options);
  // `conductor` is a bakers.build-specific sub-scope of `project`: it selects the same
  // files but communicates to the planner that only conductor-config changes are
  // requested. We map it to `project` for the inventory, which uses a strict
  // ConfigScope union type that does not include `conductor`.
  // Use a spread to avoid passing an explicit `undefined` value (exactOptionalPropertyTypes).
  const requestedScope = options.scope;
  const inventoryScopeOverride =
    requestedScope === 'conductor'
      ? ({ scope: 'project' } as const)
      : requestedScope !== undefined
        ? { scope: requestedScope }
        : {};
  const inventoryOptions = {
    ...options,
    ...inventoryScopeOverride,
    operation: options.operation ?? 'upgrade',
    currentVersions: CURRENT,
  };
  const inventory = inventoryConfig(inventoryOptions);
  const report = inventory.report;
  const original = new Map(
    [...inventory.sources].map(([path, source]) => [path, source.text]),
  );
  const files = report.files;
  const fingerprints = new Map(
    files.map((file) => [file.path, file.fingerprint]),
  );
  if (options.operation === 'check') {
    const validated = validateConfigSources(
      inventoryOptions,
      new Map(original),
      files,
      options.capabilities,
    );
    return {
      report: finalizeConfigReport(validated),
      writes: [],
      fingerprints,
    };
  }
  const machine = files.find((f) => f.kind === 'machine');
  const connection = files.find((f) => f.kind === 'connection');
  if (!machine || !connection)
    return { report, writes: [], fingerprints: new Map() };

  const draft = new ConfigDraft(
    machine,
    new Map(
      [...original].map(([path, text]) => [path, new ConfigSourceEditor(text)]),
    ),
    blockingFindings(report.findings, machine),
    planRecheckCommand(options, report.roots.project),
  );
  renderMissingFiles(draft, connection, options.inputs);
  migrateAgentPolicies(draft, files);
  for (const file of files) planMachineOrProject(draft, file, options);
  for (const file of files.filter((f) => f.selected && f.kind === 'connection'))
    planConnection(draft, file, options.inputs);

  const overlay = new Map<string, string | null>(
    [...draft.editors].map(([path, e]) => [path, e.text]),
  );
  const proposed = validateConfigSources(
    inventoryOptions,
    overlay,
    files,
    options.capabilities,
  );
  report.findings = [
    ...draft.errors,
    ...proposed.findings.filter(
      (f) =>
        !draft.errors.some(
          (e) => e.path === f.path && e.code === f.code && e.key === f.key,
        ),
    ),
  ];
  if (proposed.slot_sources) report.slot_sources = proposed.slot_sources;
  report.verification.skipped = proposed.verification.skipped;
  const writes = collectWrites(report, original, overlay);
  finalizeConfigReport(report);
  return { report, writes, fingerprints };
}

function assertSlotSelection(options: ConfigPlanOptions) {
  const selectedSlots = Object.entries(options.slots ?? {});
  if (
    selectedSlots.length &&
    (options.operation !== 'init' ||
      !['project', 'all'].includes(options.scope ?? ''))
  )
    throw new Error('Slot flags require config init --scope project (or all).');
  for (const [slot, spec] of selectedSlots) {
    const capability = options.capabilities?.[spec];
    if (!capability)
      throw new Error(`--${slot}: cannot resolve addon '${spec}'.`);
    if (!capability.scopes.includes('project'))
      throw new Error(`--${slot}: '${spec}' does not allow project scope.`);
    if (!capability.slots.includes(slot))
      throw new Error(`--${slot}: '${spec}' contributes no ${slot}.`);
  }
}

/** Inventory findings that planning cannot repair. */
function blockingFindings(
  findings: ConfigFinding[],
  machine: ConfigFileReport,
): ConfigFinding[] {
  return findings.filter(
    (f) =>
      (['scope', 'syntax', 'inventory'].includes(f.stage) &&
        f.code !== 'missing_required_file') ||
      // The plan rewrites an old machine file, keeping its machine_id.
      (f.code === 'unsupported_schema_version' && f.path !== machine.path) ||
      f.code === 'version_marker_disagreement',
  );
}

function planRecheckCommand(
  options: ConfigPlanOptions,
  projectRoot: ConfigReport['roots']['project'],
): string {
  return (
    configRecheckCommand((options.scope ?? 'all') as 'all', projectRoot) +
    (options.machinePath
      ? ` --machine-path ${shellQuote(options.machinePath)}`
      : '') +
    (options.connectionPath
      ? ` --config ${shellQuote(options.connectionPath)}`
      : '')
  );
}

function renderMissingFiles(
  draft: ConfigDraft,
  connection: ConfigFileReport,
  inputs: ConfigPlanOptions['inputs'],
) {
  const { machine, editors } = draft;
  if (machine.selected && !editors.has(machine.path))
    editors.set(
      machine.path,
      new ConfigSourceEditor(
        renderHostMachine({
          machineId: randomUUID(),
          ...(inputs?.label ? { label: inputs.label } : {}),
        }),
      ),
    );
  const authType: ConnectionAuthType =
    inputs?.authType ?? 'oauth2_client_credentials';
  if (
    connection.selected &&
    !editors.has(connection.path) &&
    inputs?.baseUrl &&
    inputs.clientId &&
    (authType === 'oauth2_device_code' || inputs.secret)
  )
    editors.set(
      connection.path,
      new ConfigSourceEditor(
        renderGlobalConnection({
          baseUrl: inputs.baseUrl,
          clientId: inputs.clientId,
          ...(inputs.secret !== undefined ? { secret: inputs.secret } : {}),
          ...(inputs.workspaceId ? { workspaceId: inputs.workspaceId } : {}),
          authType,
        }),
      ),
    );
  // An absent machine file outside the scope still takes part in validation, as an empty config.
  draft.editor(machine);
}

function planMachineOrProject(
  draft: ConfigDraft,
  file: ConfigFileReport,
  options: ConfigPlanOptions,
) {
  if (draft.isProtected(file) || !file.selected) return;
  const e = draft.editors.get(file.path);
  if (e && e.source.shape !== 'object') {
    draft.problem(
      file,
      'unsupported_source_shape',
      null,
      'A supported object source is required for migration.',
    );
    return;
  }
  try {
    if (file.kind === 'machine') planMachine(draft, file, options.inputs);
    if (file.kind === 'project') planProject(draft, file, options);
  } catch {
    draft.problem(
      file,
      'unsupported_source_shape',
      null,
      'The required source spans can be safely rewritten.',
    );
  }
}

function planMachine(
  draft: ConfigDraft,
  file: ConfigFileReport,
  inputs: ConfigPlanOptions['inputs'],
) {
  const e = draft.editor(file);
  e.remove('user_id');
  draft.fill(file, 'machine_id', randomUUID());
  draft.fill(file, 'label', inputs?.label);
  e.stamp(1);
}

function planProject(
  draft: ConfigDraft,
  file: ConfigFileReport,
  options: ConfigPlanOptions,
) {
  const existing = draft.editors.get(file.path);
  const fresh = !existing || existing.text.trim() === 'export default {};';
  if (fresh && file.required && options.project)
    draft.editors.set(file.path, renderFreshProject(options.project, options));
  const e = draft.editors.get(file.path);
  if (!e) return;
  draft.fill(file, 'project.name', options.project);
  addSlotProviders(draft, file, options);
  if (
    options.operation === 'init' &&
    options.inputs?.workspace &&
    !e.property('project.workspace')
  )
    e.set('project.workspace', JSON.stringify(options.inputs.workspace));
  e.stamp(1);
}

/** The committed template without the defaults that the selected slots replace. */
function renderFreshProject(
  project: string,
  options: ConfigPlanOptions,
): ConfigSourceEditor {
  const e = new ConfigSourceEditor(
    renderCommittedConfig({
      project,
      ...(options.inputs?.hooks ? { hooks: options.inputs.hooks } : {}),
      ...(options.inputs?.workspace
        ? { bakersWorkspace: options.inputs.workspace }
        : {}),
    }),
  );
  if (options.slots?.executor) {
    const entries = Array.from(
      { length: e.property('addons')?.arrayLength ?? 0 },
      (_, index) => `addons[${index}]`,
    );
    e.set(
      'addons',
      `[${entries
        .filter(
          (key) =>
            (e.property(`${key}.use`)?.value ?? e.property(key)?.value) !==
            DEFAULT_SLOT_ADDON,
        )
        .map((key) => e.expression(key))
        .join(', ')}]`,
    );
  }
  const contributed = new Set(
    Object.values(options.slots ?? {}).flatMap(
      (spec) => options.capabilities?.[spec]?.slots ?? [],
    ),
  );
  for (const slot of contributed) e.remove(slot);
  return e;
}

/** Adds the selected slot providers, then the default for an executor or worktree still missing. */
function addSlotProviders(
  draft: ConfigDraft,
  file: ConfigFileReport,
  options: ConfigPlanOptions,
) {
  const e = draft.editor(file);
  const capabilities = options.capabilities ?? {};
  const addonPackages = new Set(
    [...e.source.properties]
      .filter(([key]) => /^addons\[\d+\](?:\.use)?$/.test(key))
      .map(([, property]) => property.value)
      .filter((value): value is string => typeof value === 'string'),
  );
  const existingPackages = [...addonPackages];
  for (const [slot, spec] of Object.entries(options.slots ?? {})) {
    if (
      e.property(slot) ||
      existingPackages.some((pkg) => capabilities[pkg]?.slots.includes(slot))
    )
      continue;
    if (!hasLiteralAddons(draft, file)) continue;
    if (!addonPackages.has(spec)) {
      appendAddon(e, `{ use: ${JSON.stringify(spec)} }`);
      addonPackages.add(spec);
    }
  }
  const supplied = (slot: string) =>
    e.property(slot) ||
    [...addonPackages].some(
      (pkg) =>
        capabilities[pkg]?.slots.includes(slot) ?? pkg === DEFAULT_SLOT_ADDON,
    );
  if (options.slots?.executor && !supplied('worktree'))
    draft.problem(
      file,
      'missing_required_key',
      'worktree',
      'The selected executor supplies no worktree; pass --worktree <package>.',
    );
  // The server comes from the connection; herdr fills a missing executor or worktree.
  for (const slot of ['executor', 'worktree']) {
    if (supplied(slot)) continue;
    if (slot === 'worktree' && options.slots?.executor) continue;
    if (!hasLiteralAddons(draft, file)) break;
    appendAddon(e, `'${DEFAULT_SLOT_ADDON}'`);
    addonPackages.add(DEFAULT_SLOT_ADDON);
  }
}

/** Text is spliced into addons, so only a literal array can take it. */
function hasLiteralAddons(draft: ConfigDraft, file: ConfigFileReport) {
  const addons = draft.editor(file).property('addons');
  if (!addons || addons.nodeType === 'ArrayExpression') return true;
  draft.problem(
    file,
    'unsupported_source_shape',
    'addons',
    'A literal addons array is required to add a slot provider.',
  );
  return false;
}

function appendAddon(e: ConfigSourceEditor, entry: string) {
  const before = (e.expression('addons') ?? '[]').slice(0, -1).trimEnd();
  e.set(
    'addons',
    `${before}${before.endsWith('[') || before.endsWith(',') ? '' : ','} ${entry}]`,
  );
}

/** Connection files share one real schema chain. Missing fields use explicit inputs only. */
function planConnection(
  draft: ConfigDraft,
  file: ConfigFileReport,
  inputs: ConfigPlanOptions['inputs'],
) {
  if (draft.isProtected(file)) return;
  const e = draft.editors.get(file.path);
  // renderMissingFiles renders an absent connection wholesale once the grant's full
  // precondition is met; without it, per-field filling would write an
  // incomplete file (BB-496).
  if (!e) return;
  if (e.source.shape !== 'object') {
    draft.problem(
      file,
      'unsupported_source_shape',
      null,
      'A supported connection object can be migrated.',
    );
    return;
  }
  try {
    fillConnection(draft, file, inputs);
    const version = file.version.effective ?? 1;
    if (version < BB_CONFIG_SCHEMA_VERSION)
      e.text = applyMigrations(e.text, version, BB_CONFIG_SCHEMA_VERSION);
    e.stamp(BB_CONFIG_SCHEMA_VERSION);
  } catch {
    draft.problem(
      file,
      'unsupported_source_shape',
      null,
      'The supported connection migration chain completes safely.',
    );
  }
}

function fillConnection(
  draft: ConfigDraft,
  file: ConfigFileReport,
  inputs: ConfigPlanOptions['inputs'],
) {
  const e = draft.editor(file);
  draft.fill(file, 'site.base_url', inputs?.baseUrl);
  draft.fill(file, 'workspace_id', inputs?.workspaceId);
  if (!e.property('plugins') && (inputs?.clientId || inputs?.secret))
    e.set(
      'plugins',
      `[{ plugin: '${ESSENTIALS_ADDON}' }, { plugin: '@dropsh/plugin-oauth2', export: 'oauth2Plugin', with: { id: 'bakers', default: true, type: 'oauth2_client_credentials', scope: 'bb:session' } }]`,
    );
  const prefix = oauthPrefix(e);
  if (!prefix) return;
  draft.fill(file, `${prefix}.with.client_id`, inputs?.clientId);
  draft.fill(file, `${prefix}.with.client_secret`, inputs?.secret);
  const url = e.property('site.base_url')?.value;
  if (typeof url === 'string' && !e.property(`${prefix}.with.token_url`))
    e.set(
      `${prefix}.with.token_url`,
      JSON.stringify(`${url.replace(/\/$/, '')}/oauth/token`),
    );
}

/** The writes for every changed selected file; records each change in the report. */
function collectWrites(
  report: ConfigReport,
  original: Map<string, string>,
  overlay: Map<string, string | null>,
): ConfigWrite[] {
  const writes: ConfigWrite[] = [];
  for (const file of report.files.filter((f) => f.selected)) {
    const before = original.get(file.path) ?? null;
    const after = overlay.get(file.path) ?? null;
    if (before === after) continue;
    writes.push({
      path: file.path,
      before,
      after,
      mode:
        before !== null
          ? statSync(file.path).mode & 0o777
          : file.kind === 'project'
            ? 0o644
            : 0o600,
    });
    report.changes.push({
      path: file.path,
      layer: file.layer,
      before_version: file.version.effective,
      after_version: after === null ? null : CURRENT[file.kind],
      diff: `--- ${file.path}\n+++ ${file.path}\n${diffLines('-', before)}\n${diffLines('+', after)}`,
    });
  }
  return writes;
}

function diffLines(sign: '-' | '+', text: string | null): string {
  if (text === null) return '';
  return redactConfigSource(text)
    .split('\n')
    .map((l) => `${sign} ${l}`)
    .join('\n');
}

/** Fingerprints are checked for the whole inventory before creating any backup. */
/**
 * Best-effort pretty-print of a written `.js` config through biome. The planner
 * builds config text with surgical `ConfigSourceEditor` inserts (to preserve
 * operator edits, comments and exact values), which can leave a freshly inserted
 * line mis-indented; a format pass normalizes the whole file. Explicit options
 * (space/2/single) make the result deterministic regardless of any biome.json
 * discovered near the target — a user's `~/.bakers/` has none, and biome's built-in
 * defaults (tabs, double quotes) would clash with the bakers.build config style.
 *
 * NEVER fails the upgrade: biome is a dev/monorepo dependency, absent on a global
 * install. If it cannot be resolved or errors, the (already-correct) file stands.
 */
function formatConfigFileBestEffort(path: string): void {
  if (!path.endsWith('.js')) return;
  try {
    const require = createRequire(import.meta.url);
    const biomeBin = require.resolve('@biomejs/biome/bin/biome');
    execFileSync(
      process.execPath,
      [
        biomeBin,
        'format',
        '--write',
        '--indent-style=space',
        '--indent-width=2',
        '--javascript-formatter-quote-style=single',
        path,
      ],
      { stdio: 'ignore' },
    );
  } catch {
    // biome unavailable or non-zero exit — leave the surgically-edited file as is.
  }
}

export function applyConfigPlan(plan: ConfigPlan): ConfigReport {
  const report = plan.report;
  if (report.findings.some((f) => f.severity === 'error')) return report;
  const add = (
    code: ConfigFindingCode,
    path: string,
    expected: string,
    remediation: string,
  ) => {
    const file = report.files.find((f) => f.path === path);
    report.findings.push({
      code,
      severity: 'error',
      stage: 'write',
      path,
      key: null,
      expected,
      observed: null,
      owner: file?.layer ?? 'project',
      related: [],
      statically_determined: true,
      remediation,
      recheck: configRecheckCommand(
        (report.requested_scope ?? 'all') as 'all',
        report.roots.project,
      ),
    });
  };
  for (const [path, expected] of plan.fingerprints) {
    try {
      if (readFingerprint(path) !== expected)
        add(
          'changed_since_planning',
          path,
          'Source is unchanged since planning.',
          'Re-run bakers config upgrade with the selected scope.',
        );
    } catch {
      add(
        'changed_since_planning',
        path,
        'Source remains readable.',
        'Restore access and re-run the planner.',
      );
    }
  }
  if (report.findings.some((f) => f.severity === 'error'))
    return finalizeConfigReport(report);
  const applied: ConfigWrite[] = [];
  const temps: string[] = [];
  try {
    for (const write of plan.writes) {
      mkdirSync(dirname(write.path), { recursive: true, mode: 0o700 });
      if (write.before !== null) {
        let backup = `${write.path}.bakers.bak`;
        while (existsSync(backup))
          backup = `${write.path}.${randomUUID()}.bakers.bak`;
        writeFileSync(backup, write.before, { mode: 0o600, flag: 'wx' });
      }
      if (write.after === null) {
        rmSync(write.path);
        applied.push(write);
        continue;
      }
      const temp = `${write.path}.${randomUUID()}.tmp`;
      temps.push(temp);
      writeFileSync(temp, write.after, { mode: write.mode, flag: 'wx' });
      renameSync(temp, write.path);
      applied.push(write);
      // Pretty-print the surgically-edited file (best-effort), then re-assert mode.
      formatConfigFileBestEffort(write.path);
      chmodSync(write.path, write.mode);
    }
  } catch {
    const remaining: string[] = [];
    for (const write of applied.reverse()) {
      try {
        if (write.before === null) rmSync(write.path, { force: true });
        else {
          const temp = `${write.path}.${randomUUID()}.restore`;
          temps.push(temp);
          writeFileSync(temp, write.before, { mode: 0o600, flag: 'wx' });
          renameSync(temp, write.path);
        }
      } catch {
        remaining.push(write.path);
      }
    }
    for (const temp of temps)
      try {
        rmSync(temp, { force: true });
      } catch {
        /* The failure report names the affected target. */
      }
    add(
      'write_failure',
      remaining[0] ?? plan.writes[applied.length]?.path ?? report.roots.machine,
      'All planned writes complete.',
      remaining.length
        ? `Restore remaining changed files from private backups: ${remaining.join(', ')}.`
        : 'Caught write failure; changed configuration files were restored. Recheck permissions and retry.',
    );
  }
  return finalizeConfigReport(report);
}
