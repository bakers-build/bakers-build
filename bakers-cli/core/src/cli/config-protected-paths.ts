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

/** The conductor's rule (`hostExecutes`) on the statically visible runtime settings. */
function protectsHost(
  project: ConfigSourceInspection,
  machine: ConfigSourceInspection | undefined,
  kinds: RuntimeKinds,
): boolean {
  const kind = (use: unknown) => kinds[String(use)];
  const presets = staticStrings(machine, /^addons\[\d+\](\.use)?$/)
    .filter((p) => String(p.value).includes('addon-runtime-'))
    .map((p) => ({ alias: kind(p.value)?.id, use: p.value }));
  const catalog = staticStrings(machine, /^runtime\.catalog\[\d+\]\.use$/).map(
    (p) => ({
      alias: machine?.properties.get(p.key.replace(/\.use$/, '.alias'))?.value,
      use: p.value,
    }),
  );
  const enabled = project.properties.has('runtime.enabled')
    ? new Set(
        staticStrings(project, /^runtime\.enabled\[\d+\]$/).map((p) =>
          String(p.value),
        ),
      )
    : undefined;
  // An alias offline cannot tell stays in, so the check never under-protects.
  const on = (alias: unknown) =>
    !enabled || alias === undefined || enabled.has(String(alias));
  const runtimes = [
    ...(on('system')
      ? [{ isolates: false, environment: 'host' as const }]
      : []),
    ...[...presets, ...catalog]
      .filter((r) => on(r.alias))
      .map((r) => ({
        isolates: true,
        environment: kind(r.use)?.environment ?? 'host',
      })),
  ];
  const placement = Object.fromEntries(
    staticStrings(machine, /^runtime\.placement\./).map((p) => [
      p.key,
      String(p.value),
    ]),
  );
  return hostExecutes(runtimes, placement);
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
  for (const property of readOnly) {
    if (!existsSync(join(projectRoot, String(property.value))))
      problems.push({
        key: property.key,
        expected: `runtime.read_only path ${property.value} exists in ${projectRoot}`,
        remediation: `Create ${property.value} in ${projectRoot} or remove it from runtime.read_only.`,
        property,
      });
  }
  // A computed runtime block hides read_only or enabled: judge no hook against a guess.
  const runtimeComputed =
    project.unknownKeys ||
    [...project.properties.values()].some(
      (p) =>
        (p.key === 'runtime' ||
          p.key.startsWith('runtime.read_only') ||
          p.key.startsWith('runtime.enabled')) &&
        !p.staticallyDetermined,
    );
  if (runtimeComputed || !protectsHost(project, machine, runtimeKinds))
    return problems;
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
  for (const { key, roots } of unprotectedEntryPoints(
    [...commands].map(([key, p]) => [key, String(p.value)] as const),
    readOnly.map((p) => String(p.value)),
  ))
    problems.push({
      key,
      expected: `${key}: under an isolating runtime a host command starts with a script in a protected path (${roots.join(', ')})`,
      remediation: `Move the command into a script under .bakers (or a runtime.read_only path) and call it with bash; see ${DOCS}.`,
      property: commands.get(key) as ConfigSourceProperty,
    });
  return problems;
}
