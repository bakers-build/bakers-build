import { existsSync } from 'node:fs';
import { join } from 'node:path';
import { unprotectedEntryPoints } from '../core/host-commands.js';
import { hostExecutes } from '../core/host-executes.js';
import { loadAddonPreset } from '../plugins/discover-addons.js';
import type {
  ConfigSourceInspection,
  ConfigSourceProperty,
} from './config-source.js';

const DOCS =
  'https://bakers.build/provision/add-lifecycle-hooks#protect-host-executed-files';

export interface ProtectedPathProblem {
  key: string;
  expected: string;
  remediation: string;
  property: ConfigSourceProperty;
  /** Absent: an error the conductor refuses; a warning names a key that has no effect. */
  severity?: 'warning';
}

const staticStrings = (
  source: ConfigSourceInspection | undefined,
  pattern: RegExp,
): ConfigSourceProperty[] =>
  [...(source?.properties.values() ?? [])].filter(
    (p) =>
      pattern.test(p.key) &&
      p.staticallyDetermined &&
      typeof p.value === 'string',
  );

/** A runtime addon's preset id and where its commands run, keyed by package spec. */
export type RuntimeKinds = Readonly<
  Record<string, { id: string; environment: 'run' | 'host' }>
>;

/**
 * Reads each runtime addon's preset for its id and environment. A spec that
 * does not load or contributes no runtime is left out, so it counts as running
 * commands on the host.
 */
export async function readRuntimeKinds(
  specs: readonly string[],
  bases: string[],
): Promise<RuntimeKinds> {
  const kinds: Record<string, { id: string; environment: 'run' | 'host' }> = {};
  for (const spec of new Set(specs)) {
    try {
      const { preset } = await loadAddonPreset(spec, bases, () => {});
      const runtime = (
        preset.runtimes?.([], undefined) as
          | { id: string; environment?: 'run' | 'host' }[]
          | undefined
      )?.at(-1);
      if (runtime)
        kinds[spec] = {
          id: runtime.id,
          environment: runtime.environment ?? 'host',
        };
    } catch {
      // Unknown kind: the host default below protects.
    }
  }
  return kinds;
}

type OfflineRuntime = {
  alias: string | undefined;
  isolates: boolean;
  environment: 'run' | 'host';
};

/**
 * The enabled runtimes from the statically visible settings: runtime addons
 * of the project and the machine, the machine catalog and `system`. An alias
 * or kind offline cannot tell counts as an enabled host runtime, so the check
 * never under-protects.
 */
function enabledRuntimes(
  project: ConfigSourceInspection,
  machine: ConfigSourceInspection | undefined,
  kinds: RuntimeKinds,
): OfflineRuntime[] {
  const kind = (use: unknown) => kinds[String(use)];
  const declared = [project, machine].flatMap((source) => [
    ...staticStrings(source, /^addons\[\d+\](\.use)?$/)
      .filter((p) => String(p.value).includes('addon-runtime-'))
      .map((p) => ({ alias: kind(p.value)?.id, use: p.value })),
    ...staticStrings(source, /^runtime\.catalog\[\d+\]\.use$/).map((p) => {
      const alias = source?.properties.get(
        p.key.replace(/\.use$/, '.alias'),
      )?.value;
      return {
        alias: alias === undefined ? undefined : String(alias),
        use: p.value,
      };
    }),
  ]);
  const enabled = project.properties.has('runtime.enabled')
    ? new Set(
        staticStrings(project, /^runtime\.enabled\[\d+\]$/).map((p) =>
          String(p.value),
        ),
      )
    : undefined;
  const on = (alias: string | undefined) =>
    !enabled || alias === undefined || enabled.has(alias);
  return [
    { alias: 'system', isolates: false, environment: 'host' as const },
    ...declared.map((r) => ({
      alias: r.alias,
      isolates: true,
      environment: kind(r.use)?.environment ?? ('host' as const),
    })),
  ].filter((r) => on(r.alias));
}

/** Statically visible faults the conductor would refuse at start or dispatch. */
export function protectedPathProblems(
  project: ConfigSourceInspection,
  machine: ConfigSourceInspection | undefined,
  projectRoot: string,
  runtimeKinds: RuntimeKinds = {},
): ProtectedPathProblem[] {
  const problems: ProtectedPathProblem[] = [];
  const readOnly = staticStrings(project, /^runtime\.read_only\[\d+\]$/);
  const locked = staticStrings(project, /^runtime\.[^.[\]]+\.locked\[\d+\]$/);
  for (const property of [...readOnly, ...locked]) {
    const list = property.key.replace(/\[\d+\]$/, '');
    if (!existsSync(join(projectRoot, String(property.value))))
      problems.push({
        key: property.key,
        expected: `${list} path ${property.value} exists in ${projectRoot}`,
        remediation: `Create ${property.value} in ${projectRoot} or remove it from ${list}.`,
        property,
      });
  }
  const readOnlyKey = project.properties.get('runtime.read_only');
  if (readOnlyKey && locked[0])
    problems.push({
      key: 'runtime.read_only',
      expected: `runtime.read_only is not combined with ${locked[0].key.replace(/\[\d+\]$/, '')}`,
      remediation:
        "Move the runtime.read_only paths into each runtime's runtime.<alias>.locked list and remove runtime.read_only.",
      property: readOnlyKey,
    });
  // A computed runtime block hides a locked list or enabled: judge no hook against a guess.
  const runtimeComputed =
    project.unknownKeys ||
    [...project.properties.values()].some(
      (p) =>
        (p.key === 'runtime' || p.key.startsWith('runtime.')) &&
        !p.staticallyDetermined,
    );
  if (runtimeComputed) return problems;
  const runtimes = enabledRuntimes(project, machine, runtimeKinds);
  const execKey = 'hooks.provision_exec';
  const exec = project.properties.get(execKey);
  if (exec && !runtimes.some((r) => r.environment === 'host'))
    problems.push({
      key: execKey,
      expected: `${execKey}: an enabled runtime offers provision_exec (one that runs commands on the host)`,
      remediation: `provision_exec is offered only where commands run on the host; enable such a runtime, or remove ${execKey} and use the environment's own tool.`,
      property: exec,
      severity: 'warning',
    });
  const hostAliases = runtimes
    .filter((r) => hostExecutes([r]))
    .map((r) => r.alias);
  if (hostAliases.length === 0) return problems;
  // Only a path every host runtime locks: another host runtime's run could rewrite it.
  const [first = [], ...rest] = hostAliases.map((alias) =>
    locked
      .filter((p) => p.key.split('.')[1] === alias)
      .map((p) => String(p.value)),
  );
  const roots = [
    ...readOnly.map((p) => String(p.value)),
    ...first.filter((path) => rest.every((list) => list.includes(path))),
  ];
  const commands = new Map<string, ConfigSourceProperty>();
  for (const property of staticStrings(
    project,
    /^hooks\.[^.[\]]+(\.[^.[\]]+)?(\.command)?$/,
  )) {
    // Only `hooks.<name>.<key>.command` is an entry's field; `hooks.<name>.command` is an entry.
    const key =
      property.key.split('.').length === 4
        ? property.key.replace(/\.command$/, '')
        : property.key;
    commands.set(key, property);
  }
  for (const { key, roots: checked } of unprotectedEntryPoints(
    [...commands].map(([key, p]) => [key, String(p.value)] as const),
    roots,
  ))
    problems.push({
      key,
      expected: `${key}: with a host runtime enabled a host command starts with a script in a protected path (${checked.join(', ')})`,
      remediation: `Move the command into a script under .bakers (or a host runtime's runtime.<alias>.locked path) and call it with bash; see ${DOCS}.`,
      property: commands.get(key) as ConfigSourceProperty,
    });
  return problems;
}
