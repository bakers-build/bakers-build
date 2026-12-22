import {
  type ConfigFileReport,
  type ConfigSourceProperty,
  inspectConfigSource,
} from '@bakers-build/core';
import type { ConfigDraft } from './config-draft.js';
import type { ConfigSourceEditor } from './config-source-edit.js';

/** Moves the retired agent settings of machine and project files into the machine's `agents`. */
export function migrateAgentPolicies(
  draft: ConfigDraft,
  files: ConfigFileReport[],
) {
  const { machine } = draft;
  if (machine.selected && !draft.isProtected(machine)) {
    nestMachineAgentsArray(draft);
    migratePolicies(draft, machine, 'enabled_agents');
  }
  for (const file of files.filter(
    (candidate) => candidate.selected && candidate.kind === 'project',
  )) {
    if (!draft.editors.has(file.path) || draft.isProtected(file)) continue;
    migratePolicies(draft, file, 'agents');
    migrateCatalog(draft, file);
  }
}

function rejectUnknown(
  draft: ConfigDraft,
  file: ConfigFileReport,
  key: string,
  expected: string,
  machineKey: string,
) {
  draft.problem(file, 'unknown_value', key, expected, [
    { path: draft.machine.path, key: machineKey },
  ]);
}

/** The key of the first part of a value that is not a literal, if any. */
function literalSubtreeIssue(
  source: ConfigSourceEditor,
  key: string,
): string | undefined {
  const expression = source.expression(key);
  if (expression === undefined) return key;
  const inspected = inspectConfigSource(
    `export default { value: ${expression} };`,
  );
  if (inspected.syntax !== 'valid' || inspected.shape !== 'object') return key;
  const computed = inspected.propertyOccurrences.find(
    (property) =>
      (property.key === 'value' ||
        property.key.startsWith('value.') ||
        property.key.startsWith('value[')) &&
      !property.staticallyDetermined,
  );
  if (computed) return `${key}${computed.key.slice('value'.length)}`;
  return inspected.unknownKeys ? key : undefined;
}

function directMembers(
  source: ConfigSourceEditor,
  parent: string,
): (readonly [string, ConfigSourceProperty])[] {
  return [...source.source.properties]
    .filter(([key]) => key.startsWith(`${parent}.`))
    .map(([key, property]) => [key.slice(parent.length + 1), property] as const)
    .filter(([member]) => !member.includes('.'));
}

function nestMachineAgentsArray(draft: ConfigDraft) {
  const { machine } = draft;
  const source = draft.editor(machine);
  if (source.property('agents')?.nodeType !== 'ArrayExpression') return;
  const expression = source.expression('agents');
  const issue = literalSubtreeIssue(source, 'agents');
  if (issue) {
    rejectUnknown(
      draft,
      machine,
      issue,
      'The retired agent policy must be a statically known literal.',
      'agents.enabled',
    );
  } else if (expression !== undefined) {
    source.remove('agents');
    source.set('agents.enabled', expression);
  }
}

function migratePolicies(
  draft: ConfigDraft,
  file: ConfigFileReport,
  enabledKey: string,
) {
  const source = draft.editor(file);
  for (const [sourceKey, targetKey] of [
    [enabledKey, 'agents.enabled'],
    ['disabled_agents', 'agents.disabled'],
  ] as const) {
    const expression = source.expression(sourceKey);
    if (expression !== undefined)
      moveToMachine(draft, file, sourceKey, targetKey, expression);
  }
  const routes = legacyRoutesExpression(draft, file, 'agent_routes');
  if (routes !== undefined)
    moveToMachine(draft, file, 'agent_routes', 'agents.routes', routes);
  migrateStateDefaults(draft, file);
}

function moveToMachine(
  draft: ConfigDraft,
  file: ConfigFileReport,
  sourceKey: string,
  targetKey: string,
  expression: string,
) {
  const source = draft.editor(file);
  const property = source.property(sourceKey);
  if (!property) return;
  const issue = literalSubtreeIssue(source, sourceKey);
  if (!property.staticallyDetermined || issue) {
    rejectUnknown(
      draft,
      file,
      issue ?? sourceKey,
      'The retired agent policy must be a statically known literal.',
      targetKey,
    );
    return;
  }
  const machineEditor = draft.editor(draft.machine);
  const existing = machineEditor.expression(targetKey);
  if (existing !== undefined && existing !== expression) {
    draft.problem(
      file,
      'conflicting_values',
      sourceKey,
      'The retired and nested machine agent policies agree.',
      [{ path: draft.machine.path, key: targetKey }],
    );
    return;
  }
  if (existing === undefined) machineEditor.set(targetKey, expression);
  source.remove(sourceKey);
}

function legacyRoutesExpression(
  draft: ConfigDraft,
  file: ConfigFileReport,
  key: string,
): string | undefined {
  const source = draft.editor(file);
  const routes = source.property(key);
  if (!routes) return undefined;
  if (routes.nodeType !== 'ObjectExpression') {
    rejectUnknown(
      draft,
      file,
      key,
      'The retired route policy must be a statically known object.',
      'agents.routes',
    );
    return undefined;
  }
  const subtreeIssue = literalSubtreeIssue(source, key);
  if (subtreeIssue) {
    rejectUnknown(
      draft,
      file,
      subtreeIssue,
      'Every retired route must be a statically known state-to-alias map.',
      'agents.routes',
    );
    return undefined;
  }
  const direct = directMembers(source, key);
  const invalid = invalidRouteMember(source, key, direct);
  if (invalid !== undefined) {
    rejectUnknown(
      draft,
      file,
      `${key}.${invalid}`,
      'Every retired route must be a statically known state-to-alias map.',
      `agents.routes.${invalid}`,
    );
    return undefined;
  }
  const named = direct.filter(
    ([name, property]) =>
      name !== 'default' && property.nodeType === 'ObjectExpression',
  );
  const oldDefault = direct.find(([name]) => name === 'default')?.[1];
  let defaultExpression: string | undefined;
  if (oldDefault?.nodeType === 'ObjectExpression')
    defaultExpression = source.expression(`${key}.default`);
  else if (
    oldDefault?.staticallyDetermined &&
    typeof oldDefault.value === 'string'
  )
    defaultExpression = source.expression(`${key}.${oldDefault.value}`);
  const entries = [
    ...(defaultExpression ? [`default: ${defaultExpression}`] : []),
    ...named.map(
      ([name]) =>
        `${JSON.stringify(name)}: ${source.expression(`${key}.${name}`)}`,
    ),
  ];
  return `{ ${entries.join(', ')} }`;
}

/** The first route, or state in a route, that is no state-to-alias map. */
function invalidRouteMember(
  source: ConfigSourceEditor,
  key: string,
  routes: (readonly [string, ConfigSourceProperty])[],
): string | undefined {
  for (const [name, property] of routes) {
    if (name === 'default' && property.nodeType !== 'ObjectExpression') {
      if (
        !property.staticallyDetermined ||
        typeof property.value !== 'string' ||
        !routes.some(([routeName]) => routeName === property.value)
      )
        return name;
      continue;
    }
    if (
      !property.staticallyDetermined ||
      property.nodeType !== 'ObjectExpression'
    )
      return name;
    const states = directMembers(source, `${key}.${name}`);
    const invalid = states.find(
      ([, state]) =>
        !state.staticallyDetermined || typeof state.value !== 'string',
    );
    if (invalid) return `${name}.${invalid[0]}`;
    if (states.length === 0) return name;
  }
  return undefined;
}

function migrateStateDefaults(draft: ConfigDraft, file: ConfigFileReport) {
  const source = draft.editor(file);
  const defaults = source.property('default_agent');
  if (!defaults) return;
  const expression = source.expression('default_agent');
  const subtreeIssue = literalSubtreeIssue(source, 'default_agent');
  if (
    !defaults.staticallyDetermined ||
    defaults.nodeType !== 'ObjectExpression' ||
    expression === undefined ||
    subtreeIssue
  ) {
    rejectUnknown(
      draft,
      file,
      subtreeIssue ?? 'default_agent',
      'The retired state default must be a statically known object.',
      'agents.routes.default',
    );
    return;
  }
  const machineEditor = draft.editor(draft.machine);
  const currentRoute = machineEditor.expression('agents.routes.default');
  if (currentRoute !== undefined && currentRoute !== expression) {
    draft.problem(
      file,
      'conflicting_values',
      'default_agent',
      'The retired state default and reserved default route agree.',
      [{ path: draft.machine.path, key: 'agents.routes.default' }],
    );
    return;
  }
  if (currentRoute === undefined)
    machineEditor.set('agents.routes.default', expression);
  source.remove('default_agent');
}

/** Moves agent descriptors into the machine catalog and their packages into `addons`. */
function migrateCatalog(draft: ConfigDraft, file: ConfigFileReport) {
  const source = draft.editor(file);
  const agent = source.property('agent');
  if (!agent) return;
  if (
    !agent.staticallyDetermined ||
    !['ArrayExpression', 'ObjectExpression'].includes(agent.nodeType)
  ) {
    rejectUnknown(
      draft,
      file,
      'agent',
      'The retired agent descriptors must be statically known.',
      'agents.catalog',
    );
    return;
  }
  const prefixes =
    agent.nodeType === 'ArrayExpression'
      ? Array.from(
          { length: agent.arrayLength ?? 0 },
          (_, index) => `agent[${index}]`,
        )
      : ['agent'];
  const catalog: string[] = [];
  const packages = new Set<string>();
  for (const prefix of prefixes) {
    const retired = readRetiredAgent(draft, file, prefix);
    if (!retired) return;
    packages.add(retired.harness);
    if (retired.catalogEntry) catalog.push(retired.catalogEntry);
  }
  if (catalog.length) {
    const expression = `[${catalog.join(', ')}]`;
    const machineEditor = draft.editor(draft.machine);
    const existing = machineEditor.expression('agents.catalog');
    if (existing !== undefined && existing !== expression) {
      draft.problem(
        file,
        'conflicting_values',
        'agent',
        'Retired custom variants agree with agents.catalog.',
        [{ path: draft.machine.path, key: 'agents.catalog' }],
      );
      return;
    }
    if (existing === undefined) machineEditor.set('agents.catalog', expression);
  }
  if (mergeAddonPackages(draft, file, [...packages])) source.remove('agent');
}

/** One descriptor's package and, when it is customized, its catalog entry. */
function readRetiredAgent(
  draft: ConfigDraft,
  file: ConfigFileReport,
  prefix: string,
): { harness: string; catalogEntry?: string } | undefined {
  const source = draft.editor(file);
  const reject = (key: string, expected: string) => {
    rejectUnknown(draft, file, key, expected, 'agents.catalog');
    return undefined;
  };
  const wrapped = Boolean(source.property(`${prefix}.agent`));
  const descriptor = wrapped ? `${prefix}.agent` : prefix;
  const unsupported = wrapped
    ? (unsupportedMember(source, prefix, ['agent', 'alias']) ??
      unsupportedMember(source, descriptor, ['plugin', 'with']))
    : unsupportedMember(source, descriptor, ['plugin', 'with', 'alias']);
  if (unsupported)
    return reject(
      unsupported,
      'Legacy candidate metadata without a lossless machine-catalog destination must be resolved manually.',
    );
  const harness = source.property(`${descriptor}.plugin`);
  if (!harness?.staticallyDetermined || typeof harness.value !== 'string')
    return reject(
      'agent',
      'Every retired agent descriptor names a literal addon package.',
    );
  const alias = source.property(`${prefix}.alias`);
  if (alias && (!alias.staticallyDetermined || typeof alias.value !== 'string'))
    return reject(
      `${prefix}.alias`,
      'A migrated custom agent alias is a literal string.',
    );
  const withKey = `${descriptor}.with`;
  const withExpression = source.expression(withKey);
  if (withExpression !== undefined) {
    const computedKey = literalSubtreeIssue(source, withKey);
    if (computedKey)
      return reject(
        computedKey,
        'Custom agent options must be statically known literals.',
      );
  }
  if (!alias && withExpression === undefined) return { harness: harness.value };
  return {
    harness: harness.value,
    catalogEntry: `{ harness: ${JSON.stringify(harness.value)}${alias ? `, alias: ${JSON.stringify(alias.value)}` : ''}${withExpression !== undefined ? `, with: ${withExpression}` : ''} }`,
  };
}

function unsupportedMember(
  source: ConfigSourceEditor,
  parent: string,
  allowed: string[],
): string | undefined {
  const member = directMembers(source, parent).find(
    ([name]) => !name.includes('[') && !allowed.includes(name),
  )?.[0];
  return member === undefined ? undefined : `${parent}.${member}`;
}

/** Adds the packages missing from `addons`; false when the array cannot take them. */
function mergeAddonPackages(
  draft: ConfigDraft,
  file: ConfigFileReport,
  packages: string[],
): boolean {
  const source = draft.editor(file);
  const reject = (key: string, expected: string) => {
    draft.problem(file, 'unknown_value', key, expected, [
      { path: file.path, key: 'addons' },
    ]);
    return false;
  };
  const useEntry = (use: string) => `{ use: ${JSON.stringify(use)} }`;
  const addons = source.property('addons');
  if (!addons) {
    source.set('addons', `[${packages.map(useEntry).join(', ')}]`);
    return true;
  }
  if (!addons.staticallyDetermined || addons.nodeType !== 'ArrayExpression')
    return reject(
      'addons',
      'Agent harnesses can only be merged into a literal addons array.',
    );
  const installed = new Set<string>();
  const authored: string[] = [];
  for (let index = 0; index < (addons.arrayLength ?? 0); index++) {
    const entryKey = `addons[${index}]`;
    const expression = source.expression(entryKey);
    const installedPackage = literalAddonPackage(source, entryKey);
    if (expression === undefined || installedPackage === undefined)
      return reject(
        entryKey,
        'Every existing addon entry must have a statically known package.',
      );
    authored.push(expression);
    installed.add(installedPackage);
  }
  const missing = packages.filter((use) => !installed.has(use));
  if (missing.length > 0)
    source.set(
      'addons',
      `[${[...authored, ...missing.map(useEntry)].join(', ')}]`,
    );
  return true;
}

function literalAddonPackage(
  source: ConfigSourceEditor,
  entryKey: string,
): string | undefined {
  const entry = source.property(entryKey);
  if (entry?.staticallyDetermined && typeof entry.value === 'string')
    return entry.value;
  if (entry?.nodeType !== 'ObjectExpression') return undefined;
  const named =
    source.property(`${entryKey}.use`) ?? source.property(`${entryKey}.name`);
  return named?.staticallyDetermined && typeof named.value === 'string'
    ? named.value
    : undefined;
}
