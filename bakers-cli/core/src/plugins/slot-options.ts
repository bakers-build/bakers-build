// Slot keys: the machine's `runtime`/`agents` block sets them for every addon
// of that slot that reads them (its options schema declares the key). Per
// addon instance, weakest first: machine slot keys → the instance's own `with`
// → the project's slot keys the machine lists in that slot's `allow`. Plain
// objects merge per key; lists and scalars replace, except the `network`
// key's lists, which union so a project adds hosts but never removes any.

export type SlotValues = Record<string, unknown>;
export type SlotSource = 'machine' | 'entry' | 'project';

export interface SlotOptionsInput {
  /** The keys the addon reads. */
  keys: readonly string[];
  machine?: SlotValues | undefined;
  /** The instance's own `with` (machine `addons[]` or catalog entry). */
  entry?: unknown;
  project?: SlotValues | undefined;
  /** The machine's `allow` for this slot; absent: no project key applies. */
  allow?: readonly string[];
}

export interface SlotOptions {
  /** The instance's `with`; undefined when nothing is set. */
  value: SlotValues | undefined;
  /** Where each slot key the instance reads came from. */
  sources: Record<string, SlotSource>;
  /** Project keys the machine's `allow` does not list. */
  rejected: { key: string; value: unknown }[];
}

const isPlain = (value: unknown): value is SlotValues =>
  typeof value === 'object' &&
  value !== null &&
  !Array.isArray(value) &&
  Object.getPrototypeOf(value) === Object.prototype;

const merge = (lower: unknown, higher: unknown): unknown =>
  isPlain(lower) && isPlain(higher)
    ? Object.fromEntries(
        [...new Set([...Object.keys(lower), ...Object.keys(higher)])].map(
          (key) => [
            key,
            higher[key] === undefined
              ? lower[key]
              : merge(lower[key], higher[key]),
          ],
        ),
      )
    : higher;

const mergeKey = (key: string, lower: unknown, higher: unknown): unknown =>
  key === 'network' && isPlain(lower) && isPlain(higher)
    ? Object.fromEntries(
        Object.entries(merge(lower, higher) as SlotValues).map(([k, v]) => [
          k,
          Array.isArray(lower[k]) && Array.isArray(v)
            ? [...new Set([...lower[k], ...v])]
            : v,
        ]),
      )
    : merge(lower, higher);

export function slotOptions(input: SlotOptionsInput): SlotOptions {
  const allow = new Set(input.allow ?? []);
  const reads = new Set(input.keys);
  const value: SlotValues = isPlain(input.entry) ? { ...input.entry } : {};
  const sources: Record<string, SlotSource> = {};
  for (const [key, given] of Object.entries(input.machine ?? {}))
    if (reads.has(key) && given !== undefined) {
      const own = value[key];
      value[key] = own === undefined ? given : mergeKey(key, given, own);
      sources[key] = own === undefined ? 'machine' : 'entry';
    }
  const rejected: SlotOptions['rejected'] = [];
  for (const [key, given] of Object.entries(input.project ?? {})) {
    if (given === undefined) continue;
    if (!allow.has(key)) rejected.push({ key, value: given });
    else if (reads.has(key)) {
      value[key] = mergeKey(key, value[key], given);
      sources[key] = 'project';
    }
  }
  return {
    value: Object.keys(value).length > 0 ? value : undefined,
    sources,
    rejected,
  };
}

/** A `network.allow`/`network.ignore` match: exact host or `*.suffix`, case-insensitive. */
export const matchesHost = (host: string, patterns: readonly string[]) => {
  const h = host.toLowerCase();
  return patterns.some((p) => {
    const q = p.toLowerCase();
    return q.startsWith('*.') ? h.endsWith(q.slice(1)) : h === q;
  });
};
