// The conductor's side of the one layering rule for addon options (core
// `layerOptions`): the levels an addon instance reads, weakest first —
// project slot, addon, alias, then machine slot, addon, alias — from the
// `options` blocks, the `permissions` blocks (the agent slot's older
// notation) and the `with` of its entries; the checks of every `options`
// value against its target and schema; and the report `bakers conductor
// check` prints. An instance is an addon, or one alias of an agent or runtime
// addon; the `with` of an agent or runtime entry is alias level.

import {
  addonOptionKeys,
  addonOptionsSchemaProblems,
  layerOptions,
  type OptionLevel,
} from '@bakers-build/core';
import { type SharedSecurity, validateSharedSecurity } from './agent-args.js';

export type OptionScope = 'project' | 'machine';
export type OptionSlot = 'agent' | 'runtime';
type Values = Record<string, unknown>;

/** A config file's `options`, already checked against its file schema. */
export interface OptionsBlock {
  slots?: Partial<Record<OptionSlot, Values>>;
  addons?: Record<string, Values>;
  aliases?: Record<string, Values>;
}

export interface ScopeOptions {
  /** The config file, named in errors and warnings. */
  path: string;
  options?: OptionsBlock;
  /** The file's validated `permissions` block. */
  permissions?: SharedSecurity;
}

/** One instance's effective options, for `bakers conductor check`. */
export interface AddonOptionsReport {
  addon: string;
  /** `slot:alias` of an agent or runtime instance. */
  alias?: string;
  /** Each set key with its level; schema defaults no level sets as `default`. */
  values: { path: string; value: unknown; level: string }[];
  /** Project values a machine level overrode. */
  lost: { path: string; value: unknown; level: string; by: string }[];
}

/** An addon instance. */
export interface OptionTarget {
  spec: string;
  /** Where its options.schema.json resolves from. */
  bases: string[];
  slot?: OptionSlot;
  alias?: string;
  /** The `with` of its entries per scope, weakest first. */
  entries?: { scope: OptionScope; value: unknown }[];
}

/** The agent keys the shared `permissions` layers carry. */
const PERMISSION_KEYS = ['permissions', 'sandbox'];
/** Agent keys that would loosen a run from the repository; machine only. */
const MACHINE_ONLY_AGENT_KEYS = ['config', 'env_deny'];
/** The sandbox lists the shared layers carry; other sandbox keys are the agent's own. */
const SHARED_SANDBOX_KEYS = ['deny_read', 'allow_write', 'trusted_commands'];
const SCOPES: OptionScope[] = ['project', 'machine'];

const isValues = (value: unknown): value is Values =>
  typeof value === 'object' && value !== null && !Array.isArray(value);

const pick = (value: unknown, keep: (key: string) => boolean) =>
  isValues(value)
    ? Object.fromEntries(Object.entries(value).filter(([key]) => keep(key)))
    : undefined;

/** A level's part for the shared permission layers, or the agent's own rest. */
const permissionPart = (value: unknown, shared: boolean) => {
  if (!isValues(value)) return undefined;
  const part = pick(value, (k) => PERMISSION_KEYS.includes(k) === shared) ?? {};
  const sandbox = pick(
    value.sandbox,
    (k) => SHARED_SANDBOX_KEYS.includes(k) === shared,
  );
  if (sandbox && Object.keys(sandbox).length > 0) part.sandbox = sandbox;
  else if (shared) delete part.sandbox;
  return part;
};

const at = (value: unknown, path: string): unknown =>
  path
    .split('.')
    .reduce<unknown>(
      (node, key) => (isValues(node) ? node[key] : undefined),
      value,
    );

export class AddonOptions {
  readonly report: AddonOptionsReport[] = [];
  /** The schema keys per package, with their defaults. */
  private readonly keys = new Map<string, Map<string, unknown> | undefined>();
  private readonly blocks: Record<OptionScope, OptionsBlock>;

  constructor(private readonly scopes: Record<OptionScope, ScopeOptions>) {
    this.blocks = {
      project: { ...scopes.project.options },
      machine: { ...scopes.machine.options },
    };
  }

  /**
   * `options.addons` against the active addons (`active`: package → bases):
   * an unknown package is skipped with a warning for the project and fails
   * the machine; a known one is checked against its options schema.
   */
  checkAddons(active: Map<string, string[]>): void {
    for (const scope of SCOPES) {
      const { path } = this.scopes[scope];
      const addons = { ...this.blocks[scope].addons };
      for (const [spec, value] of Object.entries(addons)) {
        const label = `options.addons['${spec}']`;
        const bases = active.get(spec);
        if (bases) this.checkKeys(scope, label, spec, bases, value);
        else if (scope === 'machine')
          throw new Error(`${path}: ${label} names no active addon`);
        else {
          console.warn(
            `warning: ${path}: ${label} is skipped — it names no active addon; options configure only, list the addon in addons[]`,
          );
          delete addons[spec];
        }
      }
      this.blocks[scope].addons = addons;
    }
  }

  /**
   * `options.aliases` against the aliases present (`present`: `slot:alias` →
   * its addon); the same rule as `checkAddons`.
   */
  checkAliases(present: Map<string, { spec: string; bases: string[] }>): void {
    for (const scope of SCOPES) {
      const { path } = this.scopes[scope];
      for (const [key, value] of Object.entries(
        this.blocks[scope].aliases ?? {},
      )) {
        const label = `options.aliases['${key}']`;
        const target = present.get(key);
        if (target)
          this.checkKeys(scope, label, target.spec, target.bases, value);
        else if (scope === 'machine')
          throw new Error(`${path}: ${label} names no alias`);
        else
          console.warn(
            `warning: ${path}: ${label} is skipped — it names no alias of an active addon`,
          );
      }
    }
  }

  private checkKeys(
    scope: OptionScope,
    label: string,
    spec: string,
    bases: string[],
    value: unknown,
  ): void {
    const { path } = this.scopes[scope];
    const problems = addonOptionsSchemaProblems(spec, value, bases);
    if (!problems)
      throw new Error(
        `${path}: ${label}: ${spec} ships no options.schema.json, so it takes no options here`,
      );
    if (problems.length)
      throw new Error(
        `${path}: ${problems
          .map((p) => `${label}${p.key ? `.${p.key}` : ''} ${p.message}`)
          .join('; ')}`,
      );
  }

  /** Whether either file sets options for `slot:alias`. */
  hasAlias(slot: OptionSlot, alias: string): boolean {
    return SCOPES.some(
      (scope) => this.blocks[scope].aliases?.[`${slot}:${alias}`] !== undefined,
    );
  }

  private keysOf(target: OptionTarget): Map<string, unknown> | undefined {
    if (!this.keys.has(target.spec))
      this.keys.set(target.spec, addonOptionKeys(target.spec, target.bases));
    return this.keys.get(target.spec);
  }

  /** The instance's levels, weakest first. */
  levels(target: OptionTarget): OptionLevel[] {
    const keys = this.keysOf(target);
    const levels: OptionLevel[] = [];
    for (const scope of SCOPES) {
      const block = this.blocks[scope];
      if (target.slot) {
        const { permissions } = this.scopes[scope];
        const older =
          target.slot === 'agent' && permissions
            ? { permissions: permissions.mode, sandbox: permissions.sandbox }
            : undefined;
        const slot = layerOptions([
          { level: '', value: older },
          { level: '', value: block.slots?.[target.slot] },
        ]).value;
        // A slot key reaches the addons whose schema has it; the shared
        // permissions reach every agent, as their own block always did.
        const reaching = pick(
          slot,
          (key) =>
            keys?.has(key) === true ||
            (target.slot === 'agent' && PERMISSION_KEYS.includes(key)),
        );
        if (reaching && Object.keys(reaching).length > 0)
          levels.push({ level: `${scope} slot`, value: reaching });
      }
      const entries = (target.entries ?? [])
        .filter((entry) => entry.scope === scope)
        .map((entry) => ({
          level: `${scope} ${target.slot ? 'alias' : 'addon'}`,
          value: entry.value,
        }));
      if (!target.slot) levels.push(...entries);
      levels.push({
        level: `${scope} addon`,
        value: block.addons?.[target.spec],
      });
      if (target.slot) levels.push(...entries);
      if (target.slot && target.alias !== undefined)
        levels.push({
          level: `${scope} alias`,
          value: block.aliases?.[`${target.slot}:${target.alias}`],
        });
    }
    return levels.filter((level) => level.value !== undefined);
  }

  /** The instance's merged options: its `with`. */
  resolve(target: OptionTarget): unknown {
    return layerOptions(this.levels(target)).value;
  }

  /**
   * An agent instance's `with` and shared permission layers: the project
   * levels' and the machine slot's `permissions` and `sandbox` keep their
   * shared-layer rules (`resolveSecurityOptions`); the machine addon and
   * alias levels are the agent's own.
   */
  agent(target: OptionTarget): {
    options: unknown;
    shared: {
      project: SharedSecurity | undefined;
      machine: SharedSecurity | undefined;
    };
  } {
    const levels = this.levels(target);
    const project = levels.filter((l) => l.level.startsWith('project '));
    for (const { value } of project) {
      const own = permissionPart(value, false);
      const keys = [
        ...MACHINE_ONLY_AGENT_KEYS.filter((key) => own?.[key] !== undefined),
        ...Object.keys(pick(own?.sandbox, () => true) ?? {}).map(
          (key) => `sandbox.${key}`,
        ),
      ];
      if (keys.length > 0)
        throw new Error(
          `${this.scopes.project.path}: options for ${target.spec}: ${keys[0]} may be set only in ~/.bakers/machine.config.js`,
        );
    }
    const machineSlot = levels.filter((l) => l.level === 'machine slot');
    const shared = (scope: OptionScope, scoped: OptionLevel[]) => {
      const value = layerOptions(
        scoped.map((l) => ({
          ...l,
          value: permissionPart(l.value, true),
        })),
      ).value;
      if (!isValues(value) || Object.keys(value).length === 0) return undefined;
      try {
        return validateSharedSecurity(
          {
            ...(value.permissions !== undefined
              ? { mode: value.permissions }
              : {}),
            ...(value.sandbox !== undefined ? { sandbox: value.sandbox } : {}),
          },
          scope,
        );
      } catch (error) {
        throw new Error(
          `${this.scopes[scope].path}: ${(error as Error).message}`,
        );
      }
    };
    const own = (l: OptionLevel) => ({
      ...l,
      value: permissionPart(l.value, false),
    });
    return {
      options: layerOptions([
        ...project.map(own),
        ...machineSlot.map(own),
        ...levels.filter((l) => /^machine (addon|alias)$/.test(l.level)),
      ]).value,
      shared: {
        project: shared('project', project),
        machine: shared('machine', machineSlot),
      },
    };
  }

  /** Record the instance's options for `bakers conductor check`. */
  record(target: OptionTarget): void {
    const { value, sources, lost } = layerOptions(this.levels(target));
    const values = Object.entries(sources).map(([path, level]) => ({
      path,
      value: at(value, path),
      level,
    }));
    for (const [key, fallback] of this.keysOf(target) ?? [])
      if (fallback !== undefined && at(value, key) === undefined)
        values.push({ path: key, value: fallback, level: 'default' });
    const entry: AddonOptionsReport = {
      addon: target.spec,
      ...(target.slot && target.alias !== undefined
        ? { alias: `${target.slot}:${target.alias}` }
        : {}),
      values: values.sort((a, b) => a.path.localeCompare(b.path)),
      lost: lost.filter(
        (l) => l.level.startsWith('project ') && l.by.startsWith('machine '),
      ),
    };
    const same = this.report.findIndex(
      (r) => r.addon === entry.addon && r.alias === entry.alias,
    );
    if (same >= 0) this.report[same] = entry;
    else this.report.push(entry);
  }
}
