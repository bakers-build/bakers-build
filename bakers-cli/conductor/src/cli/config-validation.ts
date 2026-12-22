import {
  type AddonCapabilities,
  type ConfigFileReport,
  type ConfigFinding,
  type ConfigInventoryOptions,
  type ConfigReport,
  configRecheckCommand,
  inventoryConfig,
  shellQuote,
} from '@bakers-build/core';
import { ConfigSourceEditor } from './config-source-edit.js';

/** The slots the listed addons fill; opaque when an entry's slots cannot be known. */
function readAddonSlots(
  editor: ConfigSourceEditor,
  capabilities: AddonCapabilities,
) {
  const slots = new Set<string>();
  const origins: Record<string, string> = {};
  const addon = editor.property('addons');
  let opaque = Boolean(addon && addon.nodeType !== 'ArrayExpression');
  const length = opaque ? 0 : (addon?.arrayLength ?? 0);
  for (let index = 0; index < length; index++) {
    const entry = `addons[${index}]`;
    const specifier =
      editor.property(entry)?.value ?? editor.property(`${entry}.use`)?.value;
    const capability =
      typeof specifier === 'string' ? capabilities[specifier] : undefined;
    if (!capability?.slots) {
      opaque = true;
      continue;
    }
    for (const slot of capability.slots) slots.add(slot);
    for (const contribution of capability.contributions ?? [])
      origins[contribution.slot] =
        `${contribution.spec}${contribution.via ? ` (via ${contribution.via})` : ''}`;
  }
  return { slots, origins, opaque };
}

function validateConductorSources(
  options: ConfigInventoryOptions,
  editors: Map<string, ConfigSourceEditor>,
  report: ConfigReport,
  capabilities: AddonCapabilities,
) {
  const recheck = configRecheckCommand(
    (options.scope ?? 'all') as 'all',
    report.roots.project,
  );
  for (const file of report.files.filter(
    (candidate) => candidate.selected && candidate.kind === 'project',
  )) {
    const editor = editors.get(file.path);
    if (editor?.source.shape !== 'object') continue;
    const start = report.findings.length;
    // Field shapes are the schema's; only what a schema cannot know is here:
    // which slots the listed addons fill.
    const add = (
      code: ConfigFinding['code'],
      key: string,
      expected: string,
      property = editor.property(key),
    ) => {
      const unknown = code === 'unknown_value';
      report.findings.push({
        code,
        severity: unknown ? 'warning' : 'error',
        stage: 'schema',
        path: file.path,
        key,
        expected,
        observed: unknown ? '[COMPUTED]' : (property?.value ?? null),
        owner: 'project',
        related: [],
        statically_determined: property?.staticallyDetermined ?? false,
        remediation: `${unknown ? 'Determine' : 'Set'} ${key} in ${shellQuote(file.path)}, then run ${recheck}.`,
        recheck,
        ...(property ? { line: property.line, column: property.column } : {}),
      });
    };
    const { slots, origins, opaque } = readAddonSlots(editor, capabilities);
    report.slot_sources = origins;
    for (const slot of ['server', 'executor', 'worktree']) {
      const explicit = editor.property(`${slot}.use`)?.value;
      if (typeof explicit === 'string') origins[slot] = explicit;
      // Without one here, the conductor takes the connection's server or the default.
      if (slot === 'server') continue;
      if (editor.property(slot) || slots.has(slot)) continue;
      add(
        opaque ? 'unknown_value' : 'missing_required_key',
        slot,
        `A ${slot} supplied by an explicit slot or a listed addon.`,
      );
    }
    const findings = report.findings.slice(start);
    if (findings.some((finding) => finding.severity === 'error'))
      file.state = 'partial';
    else if (findings.some((finding) => finding.code === 'unknown_value'))
      file.state = 'computed';
  }
}

export function oauthPrefix(e: ConfigSourceEditor): string | undefined {
  return [...e.source.properties]
    .find(
      ([key, p]) =>
        /^plugins\[\d+\]\.plugin$/.test(key) &&
        p.value === '@dropsh/plugin-oauth2',
    )?.[0]
    .replace(/\.plugin$/, '');
}

function primitive(
  e: ConfigSourceEditor | undefined,
  key: string,
): string | undefined {
  const p = e?.property(key);
  return p?.staticallyDetermined && p.value !== undefined
    ? JSON.stringify(p.value)
    : undefined;
}

/** The generated wiring's `const` bindings that hold a primitive literal. */
function primitiveDeclarations(text: string): Map<string, string> {
  const declarations = new Map<string, string>();
  for (const name of ['baseUrl', 'clientId', 'clientSecret', 'workspaceId']) {
    const match = new RegExp(`const ${name} = ([^;]+);`).exec(text);
    if (!match) continue;
    const value = primitive(
      new ConfigSourceEditor(`export default {value:${match[1]}};`),
      'value',
    );
    if (value !== undefined) declarations.set(name, value);
  }
  return declarations;
}

function inheritsConnection(file: ConfigFileReport, text: string): boolean {
  return (
    file.kind === 'project-connection' &&
    (text.includes('const connection = (await import(') ||
      text.includes('const connection = await loadConnection();'))
  );
}

/** Replaces generated references to the global connection with its values. */
function resolveInheritedConnection(
  e: ConfigSourceEditor,
  globalEditor: ConfigSourceEditor | undefined,
  declarations: Map<string, string>,
  markResolved: (key: string) => void,
) {
  const auth = globalEditor && oauthPrefix(globalEditor);
  const values: Record<string, string | undefined> = {
    baseUrl: primitive(globalEditor, 'site.base_url'),
    workspaceId: primitive(globalEditor, 'workspace_id'),
    clientId: auth
      ? primitive(globalEditor, `${auth}.with.client_id`)
      : undefined,
    clientSecret: auth
      ? primitive(globalEditor, `${auth}.with.client_secret`)
      : undefined,
  };
  for (const [name, value] of Object.entries(values))
    if (value !== undefined) declarations.set(name, value);
  for (const [key, name, inherited] of [
    ['site.base_url', 'baseUrl', 'local.base_url ?? connection.site.base_url'],
    [
      'workspace_id',
      'workspaceId',
      'local.workspace_id ?? connection.workspace_id',
    ],
  ] as const) {
    const expr = e.expression(key);
    const value = values[name];
    if ((expr === name || expr === inherited) && value !== undefined) {
      e.set(key, value);
      markResolved(key);
    }
  }
  if (
    !e.expression('plugins')?.includes('connection.plugins.map(') ||
    globalEditor?.property('plugins')?.nodeType !== 'ArrayExpression'
  )
    return;
  e.set('plugins', globalEditor.expression('plugins') as string);
  markResolved('plugins');
  if (!auth) return;
  for (const [name, value] of [
    ['client_id', values.clientId],
    ['client_secret', values.clientSecret],
  ] as const) {
    const key = `${auth}.with.${name}`;
    e.set(key, value ?? 'unknownLocalValue');
    markResolved(key);
  }
}

/** Preserve real locations; offsets in the validation-only rendering are not source locations. */
function restoreSourceLocations(
  findings: ConfigFinding[],
  texts: Map<string, string | null>,
) {
  for (const f of findings) {
    const raw = texts.get(f.path);
    const p =
      raw && f.key ? new ConfigSourceEditor(raw).property(f.key) : undefined;
    if (p) {
      f.line = p.line;
      f.column = p.column;
    } else {
      delete f.line;
      delete f.column;
    }
  }
}

/** Resolve only documented generated wiring and primitive const bindings. Never execute code. */
export function validateConfigSources(
  options: ConfigInventoryOptions,
  texts: Map<string, string | null>,
  files: ConfigFileReport[],
  capabilities: AddonCapabilities = {},
): ConfigReport {
  const editors = new Map(
    [...texts]
      .filter((entry): entry is [string, string] => entry[1] !== null)
      .map(([path, text]) => [path, new ConfigSourceEditor(text)]),
  );
  const resolved = new Set<string>();
  const global = files.find((f) => f.kind === 'connection');
  const globalEditor = global ? editors.get(global.path) : undefined;
  let inherits = false;
  for (const file of files) {
    const e = editors.get(file.path);
    if (!e) continue;
    const markResolved = (key: string) => resolved.add(`${file.path}:${key}`);
    const declarations = primitiveDeclarations(e.text);
    if (inheritsConnection(file, e.text)) {
      inherits ||= file.selected;
      resolveInheritedConnection(e, globalEditor, declarations, markResolved);
    }
    for (const key of [...e.source.properties.keys()]) {
      const expression = e.expression(key);
      const value = expression ? declarations.get(expression) : undefined;
      if (value !== undefined) {
        e.set(key, value);
        markResolved(key);
      }
    }
  }
  const overlay = new Map(texts);
  for (const [path, e] of editors) overlay.set(path, e.text);
  const report = inventoryConfig({ ...options, sourceTexts: overlay }).report;
  validateConductorSources(options, editors, report, capabilities);
  // Literal values resolved from generated wiring are not secrets stored in the committed file.
  report.findings = report.findings.filter(
    (f) =>
      !(
        f.code === 'misplaced_key' &&
        f.key?.endsWith('client_secret') &&
        resolved.has(`${f.path}:${f.key}`)
      ),
  );
  // Project operations validate selected prerequisites, attributing defects to the real owner.
  if (report.resolved_scopes.includes('project')) {
    const hasProject = files.some(
      (f) => f.kind === 'project-connection' && editors.has(f.path),
    );
    for (const layer of ['machine', 'connection'] as const) {
      if (layer === 'connection' && hasProject && !inherits) continue;
      const prerequisites = inventoryConfig({
        ...options,
        scope: layer,
        sourceTexts: overlay,
      }).report;
      report.findings.push(
        ...prerequisites.findings.filter(
          (f) =>
            !report.findings.some(
              (p) => p.path === f.path && p.key === f.key && p.code === f.code,
            ),
        ),
      );
    }
  }
  restoreSourceLocations(report.findings, texts);
  return report;
}
