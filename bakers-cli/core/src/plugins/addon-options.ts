// One layering rule for addon options. The levels come weakest first (project
// before machine; slot before addon before alias within one file) and merge
// key by key:
// - plain objects merge recursively;
// - an object carrying `use` (a backend or transport descriptor) replaces the
//   lower one whole;
// - a list replaces the lower list, unless it contains `'$inherit'`, which
//   inserts the lower list there (duplicates dropped); with nothing below the
//   marker stays, so the addon fills in its own default;
// - a list of objects with a `key` merges by key, stronger entries first.
// Every value keeps the level it came from, and every value a stronger level
// overrode is reported with the level that beat it.

/** A list element that inserts the value of the level below. */
export const INHERIT = '$inherit';

/** One level's options, e.g. `{ level: 'machine addon', value: { image } }`. */
export interface OptionLevel {
  level: string;
  value: unknown;
}

/** A value a stronger level overrode. */
export interface LostOption {
  /** Key path, e.g. `image`, `sandbox.deny_read`, `services[docs]`. */
  path: string;
  value: unknown;
  level: string;
  /** The level that overrode it. */
  by: string;
}

export interface LayeredOptions {
  /** The merged value; undefined when no level sets one. */
  value: unknown;
  /** The level of each set key path. */
  sources: Record<string, string>;
  lost: LostOption[];
}

type Sources = Map<string, { level: string; value: unknown }>;

const isPlain = (value: unknown): value is Record<string, unknown> =>
  typeof value === 'object' &&
  value !== null &&
  !Array.isArray(value) &&
  Object.getPrototypeOf(value) === Object.prototype;

/** A plain object that merges per key; one carrying `use` is a value. */
const mergesPerKey = (value: unknown): value is Record<string, unknown> =>
  isPlain(value) && typeof value.use !== 'string';

const keyOf = (entry: unknown): string | undefined =>
  isPlain(entry) && typeof entry.key === 'string' ? entry.key : undefined;

const same = (a: unknown, b: unknown) =>
  a === b || JSON.stringify(a) === JSON.stringify(b);

const join = (path: string, key: string) => (path ? `${path}.${key}` : key);
const within = (path: string, parent: string) =>
  parent === '' ||
  path === parent ||
  path.startsWith(`${parent}.`) ||
  path.startsWith(`${parent}[`);

/** Merge `levels` (weakest first) into one value. */
export function layerOptions(levels: OptionLevel[]): LayeredOptions {
  const sources: Sources = new Map();
  const lost: LostOption[] = [];

  /** Forget every source at or under `path`; values that differ from `next` are lost. */
  const replaceAt = (path: string, next: unknown, level: string) => {
    for (const [at, source] of sources)
      if (within(at, path)) {
        sources.delete(at);
        if (at !== path || !same(source.value, next))
          lost.push({
            path: at,
            value: source.value,
            level: source.level,
            by: level,
          });
      }
    sources.set(path, { level, value: next });
  };

  const merge = (
    lower: unknown,
    higher: unknown,
    level: string,
    path: string,
  ): unknown => {
    if (mergesPerKey(higher)) {
      const base = mergesPerKey(lower) ? lower : {};
      if (lower !== undefined && !mergesPerKey(lower))
        replaceAt(path, higher, level);
      const result: Record<string, unknown> = { ...base };
      for (const [key, value] of Object.entries(higher))
        if (value !== undefined)
          result[key] = merge(base[key], value, level, join(path, key));
      return result;
    }
    if (Array.isArray(higher)) {
      const below = Array.isArray(lower) ? lower : undefined;
      if (higher.includes(INHERIT)) {
        const next = higher.flatMap((item) =>
          item === INHERIT ? (below ?? [INHERIT]) : [item],
        );
        const merged = next.filter(
          (item, i) => next.findIndex((other) => same(other, item)) === i,
        );
        if (below) sources.set(path, { level, value: merged });
        else replaceAt(path, merged, level);
        return merged;
      }
      if (below && higher.length > 0 && higher.every((e) => keyOf(e))) {
        const taken = new Set(higher.map(keyOf));
        const previous = sources.get(path)?.level ?? level;
        for (const entry of below) {
          const key = keyOf(entry);
          const replacement = higher.find((e) => keyOf(e) === key);
          if (key !== undefined && replacement && !same(entry, replacement))
            lost.push({
              path: `${path}[${key}]`,
              value: entry,
              level: previous,
              by: level,
            });
        }
        const merged = [
          ...higher,
          ...below.filter((e) => !taken.has(keyOf(e))),
        ];
        sources.set(path, { level, value: merged });
        return merged;
      }
    }
    replaceAt(path, higher, level);
    return higher;
  };

  let value: unknown;
  for (const { level, value: levelValue } of levels)
    if (levelValue !== undefined) value = merge(value, levelValue, level, '');
  return {
    value,
    sources: Object.fromEntries(
      [...sources].map(([path, { level }]) => [path, level]),
    ),
    lost,
  };
}
