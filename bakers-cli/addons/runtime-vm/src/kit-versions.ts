import { readFileSync } from 'node:fs';
import semver from 'semver';
import { parse } from 'yaml';

/** A constraint as `semver` reads it: DDEV (Masterminds/semver) joins comparators with a comma. */
export const rangeOf = (constraint: string) =>
  semver.validRange(constraint.replaceAll(',', ' '));

/**
 * The DDEV version of a project that sets none: `fallback` (the kit's default) when it satisfies
 * `ddev_version_constraint` of the `.ddev/config.yaml` at `configFile`, else an error asking for one.
 */
export function ddevVersion(configFile: string, fallback: string): string {
  let config: { ddev_version_constraint?: unknown } | null;
  try {
    config = parse(readFileSync(configFile, 'utf8'));
  } catch (err) {
    if ((err as NodeJS.ErrnoException).code === 'ENOENT') return fallback;
    throw new Error(`cannot read ${configFile}: ${(err as Error).message}`);
  }
  const constraint = String(config?.ddev_version_constraint ?? '');
  if (!constraint.trim()) return fallback;
  const of = `ddev_version_constraint "${constraint}" of ${configFile}`;
  const ask = 'set runtime.kits.ddev.version in the project config';
  const range = rangeOf(constraint);
  if (range === null) throw new Error(`cannot read ${of}; ${ask}`);
  if (!semver.satisfies(fallback, range))
    throw new Error(
      `the ddev kit's default version ${fallback} does not satisfy ${of}; ${ask}`,
    );
  return fallback;
}
