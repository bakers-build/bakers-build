// The effective addon list: `~/.bakers/machine.config.js` and the project's
// `.bakers/project.config.js` each carry one `addons[]`, read the same way.
// The addon decides where it may be listed (its preset's `scopes`, default
// both); an entry in a scope it does not declare is reported and not loaded.
// The same addon (resolved module + alias) in both scopes becomes one entry
// at the machine position; its `with` merges key by key, the machine winning
// (`layerOptions`). Machine entries come first, so the
// broadest scope keeps its position (the `bakers ui` tab order).

import { existsSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { pathToFileURL } from 'node:url';
import { findConfigProjectBbDir, homeBbDir } from '../cli/bakers-dir.js';
import type { ConductorLogger } from '../core/logger.js';
import { layerOptions, type OptionLevel } from './addon-options.js';
import {
  AddonUnresolvedError,
  discoverAddons,
  isRetiredAddon,
  loadAddonPreset,
  normalizeEntry,
} from './discover-addons.js';
import type {
  AddonEntry,
  AddonScope,
  BbPreset,
  BbSurface,
  DiscoveredContributions,
} from './preset.js';

/** One scope's `addons[]` with the bases its entries resolve against. */
export interface AddonScopeInput {
  scope: AddonScope;
  /** The config file the entries came from. */
  path: string;
  entries: AddonEntry[];
  bases: string[];
}

/** One entry of the effective list. A merged entry keeps the machine side. */
export interface EffectiveAddon {
  entry: AddonEntry;
  scope: AddonScope;
  path: string;
  bases: string[];
  /** The resolved preset module path. */
  key: string;
  /** The preset that brought this addon into the scope. */
  via?: string;
  /** Each scope's own `with`, weakest first, when both scopes list it. */
  layers?: { scope: AddonScope; value: unknown }[];
}

/** An entry listed in a scope its addon does not declare. */
export type AddonScopeFinding = {
  code: 'addon_scope_not_allowed';
  spec: string;
  path: string;
  scope: AddonScope;
  allowed: AddonScope[];
};

const ALL_SCOPES: AddonScope[] = ['machine', 'project'];
const SCOPE_FILE: Record<AddonScope, string> = {
  machine: '~/.bakers/machine.config.js',
  project: '.bakers/project.config.js',
};

/** The `with` an entry carries. */
function entryWith(entry: AddonEntry): unknown {
  return normalizeEntry(entry).opts;
}

/** `entry` as a descriptor carrying `with` (or none when undefined). */
function withReplaced(entry: AddonEntry, value: unknown): AddonEntry {
  const { with: _with, ...rest } =
    typeof entry === 'string' ? { use: entry } : entry;
  return value === undefined ? rest : { ...rest, with: value };
}

/**
 * Build the effective addon list from the machine and project scopes. An
 * unresolvable machine entry is skipped with a warning; an unresolvable
 * project entry throws, unless `unresolved: 'skip'` makes every scope soft
 * (an optional reader such as `bakers ui`).
 */
export async function scopeAddons(
  inputs: AddonScopeInput[],
  opts: { logger?: ConductorLogger; unresolved?: 'skip' } = {},
): Promise<{ addons: EffectiveAddon[]; findings: AddonScopeFinding[] }> {
  const warn = (msg: string) => {
    if (opts.logger) opts.logger.warn({}, msg);
    else console.warn(msg);
  };
  const addons: EffectiveAddon[] = [];
  const findings: AddonScopeFinding[] = [];
  const effectiveAt = new Map<string, number>();
  const ordered = [
    ...inputs.filter((i) => i.scope === 'machine'),
    ...inputs.filter((i) => i.scope !== 'machine'),
  ];
  const walk = async (
    input: AddonScopeInput,
    entry: AddonEntry,
    chain: Array<{ key: string; spec: string }> = [],
  ): Promise<void> => {
    const { spec, alias } = normalizeEntry(entry);
    if (isRetiredAddon(spec)) {
      // discoverAddons warns once and skips it.
      addons.push({
        entry,
        scope: input.scope,
        path: input.path,
        bases: input.bases,
        key: spec,
      });
      return;
    }
    let loaded: { preset: BbPreset; key: string };
    try {
      loaded = await loadAddonPreset(spec, input.bases, warn);
    } catch (error) {
      const parent = chain.at(-1)?.spec;
      if (parent && error instanceof AddonUnresolvedError)
        error.message += ` (via ${parent})`;
      const soft = input.scope === 'machine' || opts.unresolved === 'skip';
      if (soft && error instanceof AddonUnresolvedError) {
        warn(
          `addons[] in ${input.path}: cannot resolve addon '${spec}'${parent ? ` (via ${parent})` : ''} — it is ` +
            'skipped; install it where that config can resolve it.',
        );
        return;
      }
      throw error;
    }
    if (chain.some((parent) => parent.key === loaded.key))
      throw new Error(
        `Addon cycle: ${[...chain.map((p) => p.spec), spec].join(' -> ')}`,
      );
    const via = chain.at(-1)?.spec;
    const allowed = loaded.preset.scopes ?? ALL_SCOPES;
    if (!allowed.includes(input.scope)) {
      if (via) return;
      findings.push({
        code: 'addon_scope_not_allowed',
        spec,
        path: input.path,
        scope: input.scope,
        allowed,
      });
      warn(
        `addons[] in ${input.path}: addon '${spec}' is not loaded — it may ` +
          `be configured only in ${allowed.map((s) => SCOPE_FILE[s]).join(' or ')}.`,
      );
      return;
    }
    for (const child of loaded.preset.addons ?? [])
      await walk(
        {
          ...input,
          bases: [
            pathToFileURL(`${dirname(loaded.key)}/`).href,
            ...input.bases,
          ],
        },
        child,
        [...chain, { key: loaded.key, spec }],
      );
    const match = `${loaded.key}\0${alias ?? ''}`;
    const at = effectiveAt.get(match);
    if (at !== undefined) {
      const winner = addons[at] as EffectiveAddon;
      if (winner.scope === input.scope) {
        if (winner.via && !via) {
          const { via: _via, ...explicit } = winner;
          addons[at] = { ...explicit, entry };
        } else if (
          !winner.via &&
          !via &&
          alias === undefined &&
          typeof loaded.preset.agents === 'function'
        ) {
          // Legacy priority-only variants share a package but have separate options.
          addons.push({ ...winner, entry });
        }
        return;
      }
      const layers = [
        { scope: input.scope, value: entryWith(entry) },
        { scope: winner.scope, value: entryWith(winner.entry) },
      ];
      const { value } = layerOptions(
        layers.map((l) => ({ level: l.scope, value: l.value })),
      );
      addons[at] = {
        ...winner,
        entry: withReplaced(winner.entry, value),
        layers,
      };
      return;
    }
    effectiveAt.set(match, addons.length);
    addons.push({
      entry,
      scope: input.scope,
      path: input.path,
      bases: input.bases,
      key: loaded.key,
      ...(via ? { via } : {}),
    });
  };
  for (const input of ordered)
    for (const entry of input.entries) await walk(input, entry);
  return { addons, findings };
}

/** Run `surface` over the effective list, each entry against its own bases. */
export function discoverScoped(
  addons: EffectiveAddon[],
  surface: BbSurface,
  opts: Omit<
    NonNullable<Parameters<typeof discoverAddons>[3]>,
    'entryBases'
  > = {},
): Promise<DiscoveredContributions> {
  return discoverAddons(
    addons.map((a) => a.entry),
    surface,
    addons[0]?.bases ?? [],
    { ...opts, expandNested: false, entryBases: addons.map((a) => a.bases) },
  );
}

/**
 * `<BAKERS_HOME or ~/.bakers>/machine.config.js`. `home` stays optional and, when
 * given, still wins (a fixture that pins an explicit home) — but an absent one
 * must reach `homeBbDir()`'s resolver rather than collapsing to the OS home
 * first, or `BAKERS_HOME` never relocates this file.
 */
export function machineUiConfigPath(home?: string): string {
  return join(homeBbDir(home), 'machine.config.js');
}

/** The nearest project `.bakers/project.config.js` above `cwd`, or undefined. */
export function projectConductorConfigPath(
  cwd: string,
  home?: string,
): string | undefined {
  const bakersDir = findConfigProjectBbDir(cwd, home);
  if (bakersDir === undefined) return undefined;
  const path = join(dirname(bakersDir), '.bakers', 'project.config.js');
  return existsSync(path) ? path : undefined;
}

/** A config file's default export, or `{}` when the file is absent or broken. */
async function readConfigFile(path: string): Promise<Record<string, unknown>> {
  if (!existsSync(path)) return {};
  try {
    // Cache-bust so a re-read within one process sees an edited file.
    const mod = await import(`${pathToFileURL(path).href}?t=${Date.now()}`);
    return typeof mod.default === 'object' && mod.default !== null
      ? (mod.default as Record<string, unknown>)
      : {};
  } catch {
    return {};
  }
}

/** A config file's `addons[]`, or `[]` when the file is absent or broken. */
export async function readConfigAddons(path: string): Promise<AddonEntry[]> {
  const { addons } = await readConfigFile(path);
  return Array.isArray(addons) ? (addons as AddonEntry[]) : [];
}

/** A config file's `options.addons[spec]`, if any. */
async function readAddonOptions(path: string, spec: string): Promise<unknown> {
  const { options } = await readConfigFile(path);
  const addons = (options as { addons?: Record<string, unknown> } | undefined)
    ?.addons;
  return addons?.[spec];
}

/**
 * The effective entry for one addon package from `machine.config.js` and the
 * nearest project `.bakers/project.config.js` above `cwd` (or `projectPath`),
 * its `with` layered with each file's `options.addons` value (project entry,
 * project options, machine entry, machine options). The options block alone
 * activates nothing. `bases` are appended to each scope's own (e.g. the caller's install).
 */
export async function readEffectiveAddon(
  spec: string,
  opts: { cwd: string; home?: string; projectPath?: string; bases?: string[] },
): Promise<EffectiveAddon | undefined> {
  const extra = opts.bases ?? [];
  const machinePath = machineUiConfigPath(opts.home);
  const projectPath =
    opts.projectPath ?? projectConductorConfigPath(opts.cwd, opts.home);
  const inputs: AddonScopeInput[] = [
    {
      scope: 'machine',
      path: machinePath,
      entries: await readConfigAddons(machinePath),
      bases: [pathToFileURL(`${dirname(machinePath)}/`).href, ...extra],
    },
  ];
  if (projectPath !== undefined)
    inputs.push({
      scope: 'project',
      path: projectPath,
      entries: await readConfigAddons(projectPath),
      bases: [
        pathToFileURL(`${dirname(projectPath)}/`).href,
        pathToFileURL(`${opts.cwd}/`).href,
        ...extra,
      ],
    });
  // Only this addon's entries: an unrelated broken entry must not block it.
  for (const input of inputs)
    input.entries = input.entries.filter(
      (e) => (typeof e === 'string' ? e : e?.use) === spec,
    );
  const { addons } = await scopeAddons(inputs, { unresolved: 'skip' });
  const found = addons.find((a) => normalizeEntry(a.entry).spec === spec);
  if (!found) return undefined;
  const levels: OptionLevel[] = [];
  for (const input of [...inputs].reverse()) {
    const own = found.layers
      ? found.layers.find((l) => l.scope === input.scope)?.value
      : found.scope === input.scope
        ? entryWith(found.entry)
        : undefined;
    levels.push(
      { level: input.scope, value: own },
      { level: input.scope, value: await readAddonOptions(input.path, spec) },
    );
  }
  const { value } = layerOptions(levels);
  return { ...found, entry: withReplaced(found.entry, value) };
}

/** Preset declarations used by synchronous config planning; no accumulators run. */
export interface AddonCapability {
  scopes: AddonScope[];
  slots: string[];
  contributions: Array<{ slot: string; spec: string; via?: string }>;
}
export type AddonCapabilities = Record<string, AddonCapability | undefined>;

export async function readAddonCapabilities(
  specs: string[],
  bases: string[],
  scope: AddonScope = 'project',
): Promise<AddonCapabilities> {
  const result: AddonCapabilities = {};
  for (const spec of new Set(specs)) {
    try {
      const { preset } = await loadAddonPreset(spec, bases);
      const scopes = preset.scopes ?? ALL_SCOPES;
      const { addons } = await scopeAddons(
        scopes.includes(scope)
          ? [{ scope, path: '<capabilities>', entries: [spec], bases }]
          : [],
      );
      const contributions: AddonCapability['contributions'] = [];
      for (const addon of addons) {
        const name = normalizeEntry(addon.entry).spec;
        const { preset: child } = await loadAddonPreset(name, addon.bases);
        for (const [slot, key] of Object.entries({
          server: 'servers',
          executor: 'executors',
          worktree: 'worktrees',
          agent: 'agents',
          runtime: 'runtimes',
        } as const))
          if (typeof child[key] === 'function')
            contributions.push({
              slot,
              spec: name,
              ...(addon.via ? { via: addon.via } : {}),
            });
      }
      result[spec] = {
        scopes,
        slots: [...new Set(contributions.map((c) => c.slot))],
        contributions,
      };
    } catch (error) {
      if (!(error instanceof AddonUnresolvedError)) throw error;
      result[spec] = undefined;
    }
  }
  return result;
}
