import { createHash } from 'node:crypto';
import { readdirSync, readFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { pathToFileURL } from 'node:url';
import { shellQuote } from '../core/shell.js';
import {
  findConfigProjectBbDir,
  homeBbDir,
  stemForConfigFile,
} from './bakers-dir.js';
import {
  protectedPathProblems,
  type RuntimeKinds,
} from './config-protected-paths.js';
import {
  type ConfigFileKind,
  type ConfigFileReport,
  type ConfigFinding,
  type ConfigFindingCode,
  type ConfigLayer,
  type ConfigOperation,
  type ConfigReport,
  type ConfigScope,
  configRecheckCommand,
  finalizeConfigReport,
} from './config-report.js';
import {
  type ConfigSourceInspection,
  type ConfigSourceProperty,
  inspectConfigSource,
} from './config-source.js';
import { type ConfigKind, checkConfigText } from './config-validate.js';

const SCHEMA_KIND: Record<ConfigFileKind, ConfigKind> = {
  machine: 'machine',
  connection: 'connection',
  'project-connection': 'connection',
  project: 'project',
};

export interface ConfigInventoryOptions {
  operation?: ConfigOperation;
  scope?: string;
  cwd?: string;
  path?: string;
  home?: string;
  machinePath?: string;
  connectionPath?: string;
  project?: string;
  /**
   * The `bakers init` shortcut's own scope resolution: `all` without ever
   * pulling the project layer in, even when a project root resolves. Never
   * set by `bakers config init --scope all`, which keeps today's behaviour of
   * including a resolved project root (BB-496 finding 1).
   */
  excludeProjectLayer?: boolean;
  /** Schema policy is supplied by the owning command/migration registry. */
  currentVersions?: Partial<Record<ConfigFileKind, number>>;
  /** Internal planner overlay: proposed modules are validated without filesystem writes. */
  sourceTexts?: ReadonlyMap<string, string | null>;
  /** Where addon packages resolve from (the CLI install), after the config's dir and cwd. */
  addonBases?: string[];
  /** The machine's runtime addons, read by `readRuntimeKinds`; absent ones count as on the host. */
  runtimeKinds?: RuntimeKinds;
}

export interface ConfigInventory {
  report: ConfigReport;
  /** Secret-bearing data for the planner, never part of the public report. */
  sources: Map<string, ConfigSourceInspection>;
}

const SCOPES: ConfigScope[] = ['machine', 'connection', 'project', 'all'];
const SECRET_KEY = /secret|token|password|credential|client_id|authorization/i;

/** Public observed values never include expressions, objects or credentials. */
function observed(
  property: ConfigSourceProperty | undefined,
  key: string,
): string | number | boolean | null {
  if (SECRET_KEY.test(key)) return '[REDACTED]';
  if (!property) return null;
  if (!property.staticallyDetermined) return '[COMPUTED]';
  // URL userinfo/query may contain credentials; expose only shape on errors.
  if (/url/i.test(key)) return '[URL REDACTED]';
  return property.value ?? `[${property.nodeType}]`;
}

/** What every inventory step reads, plus the report and sources it fills. */
interface InventoryContext {
  options: ConfigInventoryOptions;
  operation: ConfigOperation;
  scope: string;
  cwd: string;
  machinePath: string;
  connectionPath: string;
  projectRoot: string | null;
  recheck: string;
  report: ConfigReport;
  sources: Map<string, ConfigSourceInspection>;
}

function resolveLayers(
  scope: string,
  projectRoot: string | null,
  excludeProjectLayer: boolean | undefined,
): ConfigLayer[] {
  if (!SCOPES.includes(scope as ConfigScope)) return [];
  if (scope !== 'all') return [scope as ConfigLayer];
  return [
    'machine',
    'connection',
    ...(projectRoot && !excludeProjectLayer ? ['project' as const] : []),
  ];
}

function createInventoryContext(
  options: ConfigInventoryOptions,
): InventoryContext {
  const operation = options.operation ?? 'check';
  // The `.bakers` root is core's decision (BAKERS_HOME), not this function's; an
  // explicit options.home still pins it, which is what fixtures rely on.
  const bakersRoot = homeBbDir(options.home);
  const cwd = resolve(options.cwd ?? process.cwd());
  const machinePath = resolve(
    options.machinePath ?? join(bakersRoot, 'machine.config.js'),
  );
  const connectionPath = resolve(
    options.connectionPath ?? join(bakersRoot, 'connections', 'default.js'),
  );
  const discovered = findConfigProjectBbDir(
    options.path ? resolve(cwd, options.path) : cwd,
    options.home,
  );
  const projectRoot = options.path
    ? resolve(cwd, options.path)
    : discovered
      ? dirname(discovered)
      : null;
  const scope = options.scope ?? 'all';
  const report: ConfigReport = {
    report_version: 1,
    operation,
    requested_scope: options.scope ?? null,
    resolved_scopes: resolveLayers(
      scope,
      projectRoot,
      options.excludeProjectLayer,
    ),
    project: options.project ?? null,
    roots: {
      machine: dirname(machinePath),
      connection: dirname(connectionPath),
      project: projectRoot,
    },
    files: [],
    changes: [],
    findings: [],
    connection_resolution: null,
    result: 'ok',
    verification: {
      offline: { status: 'passed' },
      online:
        scope === 'machine'
          ? {
              status: 'not_applicable',
              reason: 'Machine scope has no connection validation.',
            }
          : {
              status: 'pending',
              reason:
                'Offline inspection does not authenticate or verify workspace access.',
            },
      readiness: scope === 'machine' ? 'not_applicable' : 'unverified',
      skipped: [],
    },
  };
  const recheck =
    configRecheckCommand(
      SCOPES.includes(scope as ConfigScope) ? (scope as ConfigScope) : 'all',
      projectRoot,
    ) +
    (options.machinePath ? ` --machine-path ${shellQuote(machinePath)}` : '') +
    (options.connectionPath ? ` --config ${shellQuote(connectionPath)}` : '');
  return {
    options,
    operation,
    scope,
    cwd,
    machinePath,
    connectionPath,
    projectRoot,
    recheck,
    report,
    sources: new Map(),
  };
}

/** Report a scope that cannot be inventoried; at most one finding. */
function checkScope(ctx: InventoryContext): void {
  const { options, operation, scope, projectRoot } = ctx;
  const scopeProblem = (
    code: ConfigFindingCode,
    expected: string,
    remediation: string,
  ) => {
    ctx.report.findings.push({
      code,
      severity: 'error',
      stage: 'scope',
      path: projectRoot ?? ctx.cwd,
      key: 'scope',
      expected,
      observed: options.scope ?? null,
      owner: 'project',
      related: [],
      statically_determined: true,
      remediation,
      recheck: ctx.recheck,
    });
  };
  if (!SCOPES.includes(scope as ConfigScope))
    scopeProblem(
      'invalid_scope',
      'Scope is machine, connection, project or all.',
      'bakers config check --scope all',
    );
  else if (operation === 'init' && options.scope === undefined)
    scopeProblem(
      'scope_required',
      'Initialization requires an explicit scope.',
      'Choose bakers config init --scope machine; bakers config init --scope connection; bakers config init --scope project --project <name>; or bakers config init --scope all --project <name>.',
    );
  else if (
    (scope === 'project' && !projectRoot) ||
    (operation === 'init' && scope === 'project' && !options.project) ||
    // `all` only pulls in the project layer when a project root actually
    // resolves (mirroring `resolveLayers`); outside a project it stays
    // machine + connection, and `bakers init` relies on exactly that to
    // initialize both without demanding an unrelated project name.
    // `excludeProjectLayer` (the `bakers init` shortcut) never pulls the
    // project layer in at all, so it never hits this gate either — it stays
    // machine + connection inside a project checkout too (BB-496 finding 1).
    (operation === 'init' &&
      scope === 'all' &&
      projectRoot &&
      !options.project &&
      !options.excludeProjectLayer)
  ) {
    scopeProblem(
      'project_required',
      'A resolved project root and explicit initialization project name are required.',
      'bakers config init --scope project --path <directory> --project <name>',
    );
  }
}

/** Findings are reported only for files of a selected layer. */
function addFinding(
  ctx: InventoryContext,
  file: ConfigFileReport,
  code: ConfigFindingCode,
  key: string | null,
  expected: string,
  remediation: string,
  stage: ConfigFinding['stage'] = 'schema',
  severity: ConfigFinding['severity'] = 'error',
  property?: ConfigSourceProperty,
  owner: ConfigLayer = file.layer,
): void {
  if (!file.selected) return;
  ctx.report.findings.push({
    code,
    severity,
    stage,
    path: file.path,
    key,
    expected,
    observed: observed(property, key ?? ''),
    owner,
    related: [],
    statically_determined: property?.staticallyDetermined ?? key === null,
    remediation,
    recheck: ctx.recheck,
    ...(property ? { line: property.line, column: property.column } : {}),
  });
}

function setTunnelPolicy(
  ctx: InventoryContext,
  file: ConfigFileReport,
  tunnel: boolean | null,
): void {
  if (file.kind !== 'machine' || !file.selected) return;
  ctx.report.machine_policy = { tunnel, source: file.path };
}

/** The proposed or on-disk text; undefined once its absence is reported. */
function readConfigText(
  ctx: InventoryContext,
  file: ConfigFileReport,
): string | undefined {
  const { options, projectRoot } = ctx;
  const { path, layer } = file;
  try {
    if (options.sourceTexts?.has(path)) {
      const proposed = options.sourceTexts.get(path);
      if (proposed === null)
        throw Object.assign(new Error('Absent'), { code: 'ENOENT' });
      return proposed as string;
    }
    return readFileSync(path, 'utf8');
  } catch (error) {
    if ((error as NodeJS.ErrnoException).code === 'ENOENT') {
      if (file.required)
        addFinding(
          ctx,
          file,
          'missing_required_file',
          null,
          'Required configuration file exists.',
          `bakers config init --scope ${layer}${layer === 'project' && projectRoot ? ` --path ${shellQuote(projectRoot)} --project ${options.project ? shellQuote(options.project) : '<name>'}` : ''}`,
          'inventory',
        );
      setTunnelPolicy(ctx, file, false);
    } else {
      file.state = 'unreadable';
      addFinding(
        ctx,
        file,
        'unreadable_file',
        null,
        'Configuration is a readable regular file.',
        `Restore read access to ${shellQuote(path)}, then run ${ctx.recheck}.`,
        'inventory',
      );
      setTunnelPolicy(ctx, file, null);
    }
    return undefined;
  }
}

/** Whether the module parses and exports an object the field checks can read. */
function checkSourceShape(
  ctx: InventoryContext,
  file: ConfigFileReport,
  source: ConfigSourceInspection,
): boolean {
  const { report } = ctx;
  const { path, selected } = file;
  if (source.syntax === 'invalid') {
    file.state = 'malformed';
    addFinding(
      ctx,
      file,
      'syntax_error',
      null,
      'Valid ECMAScript module syntax.',
      `Repair JavaScript syntax in ${shellQuote(path)}, then run ${ctx.recheck}.`,
      'syntax',
    );
    if (selected) {
      const finding = report.findings[report.findings.length - 1];
      if (finding) Object.assign(finding, source.syntaxError);
      report.verification.skipped.push({
        path,
        stage: 'schema',
        reason: 'Syntax validation failed.',
      });
    }
    setTunnelPolicy(ctx, file, null);
    return false;
  }
  if (source.shape !== 'object') {
    file.state = 'unsupported';
    addFinding(
      ctx,
      file,
      'unsupported_source_shape',
      null,
      'A directly exported object can be inspected offline.',
      `Expose a supported export default object in ${shellQuote(path)}, or validate this custom configuration online.`,
      'schema',
      'warning',
    );
    if (selected)
      report.verification.skipped.push({
        path,
        stage: 'schema',
        reason: 'Default export is not a statically inspectable object.',
      });
    setTunnelPolicy(ctx, file, null);
    return false;
  }
  return true;
}

function checkVersionMarkers(
  ctx: InventoryContext,
  file: ConfigFileReport,
  source: ConfigSourceInspection,
): void {
  const field = source.properties.get('schema_version');
  file.version.header = source.headerVersions[0] ?? null;
  file.version.field =
    field?.staticallyDetermined && typeof field.value === 'number'
      ? field.value
      : null;
  const markers = [
    ...source.headerVersions,
    ...(file.version.field !== null ? [file.version.field] : []),
  ];
  const disagree = new Set(markers).size > 1;
  file.version.effective = disagree ? null : (markers[0] ?? null);
  if (disagree)
    addFinding(
      ctx,
      file,
      'version_marker_disagreement',
      'schema_version',
      'Header and schema_version markers agree.',
      `Reconcile version markers in ${shellQuote(file.path)} with its actual schema before upgrading.`,
      'schema',
      'error',
      field,
    );
  const currentVersion = file.version.current;
  if (
    currentVersion !== null &&
    markers.some((version) => version !== currentVersion)
  ) {
    addFinding(
      ctx,
      file,
      'unsupported_schema_version',
      'schema_version',
      `Schema version is ${currentVersion}.`,
      file.kind === 'machine'
        ? 'Run bakers init to rewrite it at version 1.'
        : `Remove ${shellQuote(file.path)} and run bakers init to recreate it.`,
      'schema',
      'error',
      field,
    );
  }
}

function checkTunnelPolicy(
  ctx: InventoryContext,
  file: ConfigFileReport,
  source: ConfigSourceInspection,
): void {
  const tunnel = source.properties.get('tunnel');
  if (tunnel) {
    setTunnelPolicy(
      ctx,
      file,
      tunnel.staticallyDetermined && typeof tunnel.value === 'boolean'
        ? tunnel.value
        : null,
    );
  } else if (source.unknownKeys) {
    addFinding(
      ctx,
      file,
      'unknown_value',
      'tunnel',
      'A boolean tunnel sharing policy.',
      `Determine tunnel in ${shellQuote(file.path)}; set a literal value and run ${ctx.recheck}.`,
      'schema',
      'warning',
    );
    setTunnelPolicy(ctx, file, null);
  } else {
    setTunnelPolicy(ctx, file, false);
  }
}

/** A fragment carrying a secret-shaped key is never echoed. */
function sourceFragment(
  source: ConfigSourceInspection,
  property: ConfigSourceProperty,
): string {
  const text = source.text.slice(property.valueStart, property.valueEnd);
  return SECRET_KEY.test(text)
    ? `<the value at line ${property.line}>`
    : text.replace(/\s+/g, ' ');
}

/**
 * Addon settings live only in the addon's `addons[]` entry: the retired
 * machine keys fail at load, so name the exact replacement here.
 */
function checkRetiredMachineKeys(
  ctx: InventoryContext,
  file: ConfigFileReport,
  source: ConfigSourceInspection,
): void {
  const agentAddons = source.properties.get('agents.addons');
  if (agentAddons) {
    const items = sourceFragment(source, agentAddons).replace(
      /^\[\s*|\s*\]$/g,
      '',
    );
    addFinding(
      ctx,
      file,
      'retired_key',
      'agents.addons',
      'Agent harnesses are listed in the top-level addons[].',
      `Move agents.addons into the top-level addons[] of ${shellQuote(file.path)}: addons: [${items}].`,
      'schema',
      'error',
      agentAddons,
    );
  }
  const ports = source.properties.get('ports');
  if (ports)
    addFinding(
      ctx,
      file,
      'retired_key',
      'ports',
      // biome-ignore lint/plugin: tells the user where a retired key moved
      'The ports transport is set in the @bakers-build/addon-ports addons[] entry.',
      // biome-ignore lint/plugin: tells the user where a retired key moved
      `Move ports into the addons[] of ${shellQuote(file.path)}: addons: [{ use: '@bakers-build/addon-ports', with: ${sourceFragment(source, ports)} }].`,
      'schema',
      'error',
      ports,
    );
}

function checkMisplacedConnectionKeys(
  ctx: InventoryContext,
  file: ConfigFileReport,
  source: ConfigSourceInspection,
): void {
  for (const key of [
    'base_url',
    'client_id',
    'client_secret',
    'workspace_id',
  ]) {
    const property = source.properties.get(key);
    if (property)
      addFinding(
        ctx,
        file,
        'misplaced_key',
        key,
        `Connection-owned ${key} belongs in ${ctx.connectionPath}.`,
        `Move ${key} from ${shellQuote(file.path)} into ${shellQuote(ctx.connectionPath)}.`,
        'ownership',
        'error',
        property,
        'connection',
      );
  }
}

function checkMisplacedTunnel(
  ctx: InventoryContext,
  file: ConfigFileReport,
  source: ConfigSourceInspection,
): void {
  const property = source.properties.get('tunnel');
  if (property)
    addFinding(
      ctx,
      file,
      'misplaced_key',
      'tunnel',
      `Machine-owned tunnel belongs in ${ctx.machinePath}.`,
      `Move tunnel from ${shellQuote(file.path)} into ${shellQuote(ctx.machinePath)}.`,
      'ownership',
      'error',
      property,
      'machine',
    );
}

function requireOAuthCredential(
  ctx: InventoryContext,
  file: ConfigFileReport,
  source: ConfigSourceInspection,
  key: string,
): void {
  const { path } = file;
  const expected = 'A nonempty OAuth credential.';
  const property = source.properties.get(key);
  const parentKey = key.slice(0, key.lastIndexOf('.'));
  const parent = source.properties.get(parentKey);
  if (!property && parent && !parent.staticallyDetermined) {
    if (file.selected)
      ctx.report.verification.skipped.push({
        path,
        stage: `schema:${key}`,
        reason: `Parent ${parentKey} is computed.`,
      });
    return;
  }
  const unknown = property
    ? !property.staticallyDetermined
    : source.unknownKeys;
  if (unknown)
    addFinding(
      ctx,
      file,
      'unknown_value',
      key,
      expected,
      `Determine ${key} in ${shellQuote(path)}; ${ctx.scope === 'machine' ? `set a literal value and run ${ctx.recheck}` : `run ${ctx.recheck} --online to validate computed values`}.`,
      'schema',
      'warning',
      property,
    );
  else if (!property)
    addFinding(
      ctx,
      file,
      'missing_required_key',
      key,
      expected,
      `Set ${key} in ${shellQuote(path)}; expected ${expected}`,
      'schema',
    );
  else if (typeof property.value !== 'string' || property.value.trim() === '')
    addFinding(
      ctx,
      file,
      'invalid_value',
      key,
      expected,
      `Repair ${key} in ${shellQuote(path)}; expected ${expected}`,
      'schema',
      'error',
      property,
    );
}

/** The schema checks the shape; an OAuth provider also needs credentials. */
function checkOAuthCredentials(
  ctx: InventoryContext,
  file: ConfigFileReport,
  source: ConfigSourceInspection,
): void {
  const plugins = source.properties.get('plugins');
  if (plugins?.nodeType !== 'ArrayExpression') return;
  for (let index = 0; index < (plugins.arrayLength ?? 0); index++) {
    const entry = `plugins[${index}]`;
    if (
      source.properties.get(entry)?.nodeType !== 'ObjectExpression' ||
      source.properties.get(`${entry}.plugin`)?.value !==
        '@dropsh/plugin-oauth2'
    )
      continue;
    // A public client (device-code grant) declares no client_secret at all
    // (BB-496). A descriptor whose type is not statically determinable keeps
    // the stricter pair requirement.
    const publicClient =
      source.properties.get(`${entry}.with.type`)?.value ===
      'oauth2_device_code';
    for (const key of publicClient
      ? ['client_id']
      : ['client_id', 'client_secret'])
      requireOAuthCredential(ctx, file, source, `${entry}.with.${key}`);
  }
}

/** Field checks: the same schema the loader applies, on the literal values. */
function checkSchemaFields(
  ctx: InventoryContext,
  file: ConfigFileReport,
  source: ConfigSourceInspection,
  startFindings: number,
): void {
  const { report } = ctx;
  const { path } = file;
  const reported = new Set(
    report.findings.slice(startFindings).map((finding) => finding.key),
  );
  for (const problem of checkConfigText(SCHEMA_KIND[file.kind], source.text, {
    bases: [
      pathToFileURL(`${dirname(path)}/`).href,
      pathToFileURL(`${ctx.cwd}/`).href,
      ...(ctx.options.addonBases ?? []),
      import.meta.url,
    ],
  })) {
    // `checkVersionMarkers` judges these against the command's current version.
    if (problem.key === 'schema_version' || reported.has(problem.key)) continue;
    const key = problem.key || null;
    const at = key ? `${key} in ${shellQuote(path)}` : shellQuote(path);
    addFinding(
      ctx,
      file,
      problem.code,
      key,
      key ? `${key}: ${problem.message}` : problem.message,
      problem.code === 'not_checked' || problem.code === 'options_not_checked'
        ? `Nothing to repair offline; the loader checks ${at} when the runner starts.`
        : `Repair ${at}: ${problem.message.replace(/\.$/, '')}.`,
      'schema',
      problem.severity,
      key ? source.properties.get(key) : undefined,
    );
    if (problem.line !== undefined) {
      const finding = report.findings.at(-1);
      if (finding && finding.key === key)
        Object.assign(finding, {
          line: problem.line,
          column: problem.column,
        });
    }
  }
}

function checkProtectedPaths(
  ctx: InventoryContext,
  file: ConfigFileReport,
  source: ConfigSourceInspection,
  projectRoot: string,
  startFindings: number,
): void {
  const flagged = new Set(
    ctx.report.findings.slice(startFindings).map((finding) => finding.key),
  );
  for (const problem of protectedPathProblems(
    source,
    ctx.sources.get(ctx.machinePath),
    projectRoot,
    ctx.options.runtimeKinds,
  ))
    if (!flagged.has(problem.key))
      addFinding(
        ctx,
        file,
        problem.severity ? 'dead_key' : 'invalid_value',
        problem.key,
        problem.expected,
        problem.remediation,
        'schema',
        problem.severity ?? 'error',
        problem.property,
      );
}

function stateFromFindings(
  findings: ConfigFinding[],
): 'valid' | 'partial' | 'computed' {
  if (findings.some((finding) => finding.severity === 'error'))
    return 'partial';
  return findings.some(
    (finding) =>
      finding.code === 'unknown_value' || finding.code === 'not_checked',
  )
    ? 'computed'
    : 'valid';
}

function inspectFile(
  ctx: InventoryContext,
  path: string,
  kind: ConfigFileKind,
  layer: ConfigLayer,
  required: boolean,
): void {
  const { report } = ctx;
  const selected = report.resolved_scopes.includes(layer);
  const file: ConfigFileReport = {
    path,
    kind,
    layer,
    role: 'primary',
    selected,
    required,
    state: 'absent',
    fingerprint: null,
    version: {
      header: null,
      field: null,
      effective: null,
      current: ctx.options.currentVersions?.[kind] ?? null,
    },
  };
  report.files.push(file);
  const text = readConfigText(ctx, file);
  if (text === undefined) return;
  file.fingerprint = `sha256:${createHash('sha256').update(text).digest('hex')}`;
  const source = inspectConfigSource(text);
  ctx.sources.set(path, source);
  if (!checkSourceShape(ctx, file, source)) return;
  // An explicit executor slot: the machine's wins over the project's.
  if (
    selected &&
    source.properties.get('executor') &&
    (kind === 'machine' ||
      (kind === 'project' && report.executor_source === undefined))
  )
    report.executor_source = path;
  const startFindings = report.findings.length;
  checkVersionMarkers(ctx, file, source);
  if (kind === 'machine') {
    checkTunnelPolicy(ctx, file, source);
    checkRetiredMachineKeys(ctx, file, source);
    checkMisplacedConnectionKeys(ctx, file, source);
  } else {
    if (kind !== 'project') checkOAuthCredentials(ctx, file, source);
    checkMisplacedTunnel(ctx, file, source);
  }
  checkSchemaFields(ctx, file, source, startFindings);
  if (kind === 'project' && ctx.projectRoot)
    checkProtectedPaths(ctx, file, source, ctx.projectRoot, startFindings);
  file.state = stateFromFindings(report.findings.slice(startFindings));
}

function inspectProjectFiles(ctx: InventoryContext, projectRoot: string): void {
  const bakersDir = join(projectRoot, '.bakers');
  let names: string[] = [];
  try {
    names = readdirSync(bakersDir)
      .filter((name) => stemForConfigFile(name) !== undefined)
      .sort();
  } catch {
    /* Missing/partial roots still inventory their required default file. */
  }
  if (names.length === 0) names = ['project.config.js'];
  for (const name of names)
    inspectFile(ctx, join(bakersDir, name), 'project', 'project', true);
  inspectFile(
    ctx,
    join(bakersDir, 'connection.config.js'),
    'project-connection',
    'project',
    false,
  );
}

/** The file and key a misplaced key has to move to. */
function relocationTarget(
  ctx: InventoryContext,
  finding: ConfigFinding,
  key: string,
): { path: string; key: string } {
  const related = finding.related[0];
  if (related?.key) return { path: related.path, key: related.key };
  if (finding.owner === 'machine') return { path: ctx.machinePath, key };
  const path = ctx.connectionPath;
  if (key === 'base_url') return { path, key: 'site.base_url' };
  if (key !== 'client_id' && key !== 'client_secret') return { path, key };
  const auth = [...(ctx.sources.get(path)?.properties.values() ?? [])].find(
    (property) =>
      /^plugins\[\d+\]\.plugin$/.test(property.key) &&
      property.value === '@dropsh/plugin-oauth2',
  );
  return {
    path,
    key: auth
      ? auth.key.replace(/\.plugin$/, `.with.${key}`)
      : `plugins[oauth2].with.${key}`,
  };
}

/**
 * Cross-file ownership diagnostics use the same inspected values as callers.
 * Equal duplicates still need relocation, but are not conflicts.
 */
function relateMisplacedKeys(ctx: InventoryContext): void {
  const { report, sources } = ctx;
  for (const finding of [...report.findings]) {
    if (finding.code !== 'misplaced_key' || !finding.key) continue;
    const source = sources.get(finding.path)?.properties.get(finding.key);
    const target = relocationTarget(ctx, finding, finding.key);
    const destination = sources.get(target.path)?.properties.get(target.key);
    finding.related = [
      {
        ...target,
        ...(destination
          ? { line: destination.line, column: destination.column }
          : {}),
      },
    ];
    if (
      source?.staticallyDetermined &&
      destination?.staticallyDetermined &&
      source.value !== destination.value
    ) {
      report.findings.push({
        ...finding,
        code: 'conflicting_values',
        expected: 'Source and destination values agree before relocation.',
        remediation: `Choose the intended ${finding.key} value between ${shellQuote(finding.path)} and ${shellQuote(target.path)}, then keep it only in ${shellQuote(target.path)}.`,
      });
    }
    if (!report.resolved_scopes.includes(finding.owner)) {
      report.findings.push({
        ...finding,
        code: 'out_of_scope_write_required',
        expected: `Repair requires writing ${target.path}, outside selected scope ${ctx.scope}.`,
        remediation: `Move ${finding.key} into ${shellQuote(target.path)}.`,
      });
    }
  }
}

/** Collect selected files and prerequisite sources without importing any module. */
export function inventoryConfig(
  options: ConfigInventoryOptions = {},
): ConfigInventory {
  const ctx = createInventoryContext(options);
  const { report, sources, projectRoot } = ctx;
  checkScope(ctx);
  if (report.findings.length)
    return { report: finalizeConfigReport(report), sources };
  if (!projectRoot && ctx.scope === 'all')
    report.verification.skipped.push({
      path: ctx.cwd,
      stage: 'project',
      reason: 'Project scope is not applicable outside a project.',
    });
  inspectFile(ctx, ctx.machinePath, 'machine', 'machine', true);
  inspectFile(ctx, ctx.connectionPath, 'connection', 'connection', true);
  if (projectRoot) inspectProjectFiles(ctx, projectRoot);
  relateMisplacedKeys(ctx);
  return { report: finalizeConfigReport(report), sources };
}
