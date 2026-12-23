import { createHash } from 'node:crypto';
import {
  existsSync,
  mkdirSync,
  readdirSync,
  readFileSync,
  statSync,
  symlinkSync,
} from 'node:fs';
import { basename, dirname, isAbsolute, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import type { KitCandidate } from '@bakers-build/conductor/contract';
import { deriveCheckoutRoot } from '@bakers-build/core';
import semver from 'semver';
import { parse } from 'yaml';
import { ddevVersion, rangeOf } from './kit-versions.js';

/** A bare name in `kits` names a kit of the project, of an addon or one of {@link BUNDLED_KITS}. */
const BARE_NAME = /^[a-z][a-z0-9-]*$/;
const bundled = (alias: string, description: string): KitCandidate => ({
  alias,
  description,
  kit: fileURLToPath(
    new URL(
      `${import.meta.url.includes('/dist/') ? '../../kits' : '../kits'}/${alias}`,
      import.meta.url,
    ),
  ),
});
/** The kits this package ships, offered as an addon offers its own. */
export const BUNDLED_KITS: KitCandidate[] = [
  bundled('ddev', 'DDEV and mkcert'),
  bundled('node', 'Node.js with npm and corepack'),
];
const LIFECYCLE = 'com.docker.sandbox/lifecycle@1';

/** Kits or arguments that do not work as configured; {@link kitGuard} keeps it to the runtime it concerns. */
export class KitError extends Error {}

export interface KitArg {
  default?: string;
  required?: boolean;
  enum?: string[];
  pattern?: string;
  buildArg?: string;
}

/** What bakers reads of a kit's descriptor, `<name>.yaml` in sbx's v3 format. */
export interface KitDescriptor {
  /** `<name>@<version>` each; a version may name an argument. */
  provides: string[];
  /** `<name>` or `<name> <comparator>, …` each. */
  requires: string[];
  args: Record<string, KitArg>;
  /** Run at every start of the VM, so each must bear repeating. */
  startup: { command: string[]; user?: string }[];
  /** What the kit uses beyond the above: only sbx can apply it. */
  unsupported: string[];
}

export interface Kit {
  name: string;
  /** What `sbx create --kit` takes: a link to a named kit, any other reference as given. */
  ref: string;
  /** Absent for an OCI or Git reference. */
  dir?: string;
  /** Absent when `dir` is, and for a machine's directory in another format. */
  descriptor?: KitDescriptor;
  /** Every declared argument that has a value. */
  args: Record<string, string>;
}

/** Arguments by kit, as the project's `runtime.kits` names them. */
export type ProjectKits = Record<string, Record<string, string>>;

export interface KitInput {
  /** Starts every message, e.g. `runtime-sbx`. */
  label: string;
  /** The machine's `kits` and `kitArgs` options. */
  kits?: string[] | undefined;
  kitArgs?: Record<string, string> | undefined;
  project?: ProjectKits | undefined;
  /** The project's own kits; a kit here wins over an offered one of the same name. */
  projectKits?: string | undefined;
  /** The project's `.ddev/config.yaml`. */
  ddevConfig?: string | undefined;
  /** Where named kits get their links. */
  linkRoot: string;
  /** What the runtime's own image provides, in any version. */
  base: string[];
  /** The image provides more than `base` names: a need nobody here names is left to the backend's own check. */
  openBase?: boolean;
  /** The kits a name may choose, the last of an alias winning; default: {@link BUNDLED_KITS}. */
  offered?: KitCandidate[];
}

/** The project's part of {@link KitInput}, read beside its loaded config: never from a ticket's worktree. */
export const projectKitsOf = async (config: {
  config_path: string;
  kits?: ProjectKits;
  addon_kits?: KitCandidate[];
}): Promise<
  Pick<KitInput, 'project' | 'projectKits' | 'ddevConfig' | 'offered'>
> => ({
  project: config.kits,
  offered: [...BUNDLED_KITS, ...(config.addon_kits ?? [])],
  projectKits: join(dirname(config.config_path), 'kits'),
  ddevConfig: join(
    await deriveCheckoutRoot(config.config_path),
    '.ddev/config.yaml',
  ),
});

const sha8 = (text: string) =>
  createHash('sha256').update(text).digest('hex').slice(0, 8);
const nameOfRef = (ref: string) =>
  isAbsolute(ref)
    ? basename(ref)
    : basename(ref.replace(/[#?].*$/, ''))
        .replace(/@.*$/, '')
        .replace(/(:[^:]*|\.git)$/, '');
const patternOf = (pattern: string) => {
  try {
    return new RegExp(`^(?:${pattern})$`);
  } catch {
    return undefined;
  }
};
const isTexts = (value: unknown) =>
  Array.isArray(value) && value.every((entry) => typeof entry === 'string');
const isDir = (path: string) =>
  statSync(path, { throwIfNoEntry: false })?.isDirectory() ?? false;
const kitsIn = (dir: string) => (isDir(dir) ? readdirSync(dir).sort() : []);

/** Reads `<dir>/<name>.yaml`, the name being the directory's. */
export function parseKit(dir: string): KitDescriptor {
  const name = basename(dir);
  const raw = parse(readFileSync(join(dir, `${name}.yaml`), 'utf8')) ?? {};
  if (String(raw.schemaVersion) !== '3' || raw.kind !== 'mixin')
    throw new KitError(`${name}.yaml is no mixin of schemaVersion "3"`);
  for (const key of ['provides', 'requires'])
    if (!isTexts(raw[key] ?? []))
      throw new KitError(`${key} is no list of texts`);
  const startup: KitDescriptor['startup'] = [];
  const unsupported = ['build', 'dockerfile', 'conflicts', 'integrates'].filter(
    (key) => raw[key] !== undefined,
  );
  if (!existsSync(join(dir, `${name}.dockerfile`)))
    unsupported.push(`no ${name}.dockerfile`);
  // Only the files of the final stage reach a microsandbox image.
  else if (
    /^\s*ENV\s/im.test(
      readFileSync(join(dir, `${name}.dockerfile`), 'utf8')
        .split(/^\s*FROM\s/im)
        .at(-1) ?? '',
    )
  )
    unsupported.push(`ENV in ${name}.dockerfile`);
  for (const [
    arg,
    { buildArg, pattern, enum: values },
  ] of Object.entries<KitArg>(raw.args ?? {})) {
    if (values !== undefined && !Array.isArray(values))
      throw new KitError(`enum of argument ${arg} is no list`);
    if (!buildArg) unsupported.push(`argument ${arg} without buildArg`);
    // sbx reads RE2, which has forms JavaScript lacks.
    if (pattern !== undefined && !patternOf(pattern))
      unsupported.push(`pattern of argument ${arg}`);
  }
  for (const { type, config } of raw.capabilities ?? []) {
    if (type !== LIFECYCLE) {
      unsupported.push(type);
      continue;
    }
    for (const key of Object.keys(config ?? {}))
      if (key !== 'startup') unsupported.push(`lifecycle ${key}`);
    for (const { command, user, background, env } of config?.startup ?? []) {
      startup.push({
        command: Array.isArray(command)
          ? command.map(String)
          : ['sh', '-c', String(command)],
        ...(user === undefined ? {} : { user: String(user) }),
      });
      if (background) unsupported.push('startup background');
      if (env?.length) unsupported.push('startup env');
    }
  }
  return {
    provides: raw.provides ?? [],
    requires: raw.requires ?? [],
    args: raw.args ?? {},
    startup,
    unsupported,
  };
}

/** The value of `arg` the machine sets for `kit`; the one for this kit alone goes first. */
const machineArg = (
  kitArgs: Record<string, string> | undefined,
  kit: string,
  arg: string,
) => kitArgs?.[`${kit}.${arg}`] ?? kitArgs?.[arg];

function argsOf(
  name: string,
  { args }: KitDescriptor,
  input: KitInput,
): Record<string, string> {
  const project = input.project?.[name] ?? {};
  const scoped = Object.keys(input.kitArgs ?? {}).flatMap((key) =>
    key.startsWith(`${name}.`) ? [key.slice(name.length + 1)] : [],
  );
  for (const arg of [...Object.keys(project), ...scoped])
    if (!Object.hasOwn(args, arg))
      throw new KitError(
        `${input.label}: kit ${name} declares no argument ${arg}; declared: ${Object.keys(args).join(', ') || 'none'}`,
      );
  const values: Record<string, string> = {};
  for (const [arg, spec] of Object.entries(args)) {
    let value = machineArg(input.kitArgs, name, arg) ?? project[arg];
    if (value === undefined && spec.default !== undefined) {
      value = String(spec.default);
      if (name === 'ddev' && arg === 'version' && input.ddevConfig)
        try {
          value = ddevVersion(input.ddevConfig, value);
        } catch (err) {
          throw new KitError(`${input.label}: ${(err as Error).message}`);
        }
    }
    if (value === undefined) {
      if (spec.required)
        throw new KitError(
          `${input.label}: kit ${name} needs the argument ${arg}; set runtime.kits.${name}.${arg} in the project config`,
        );
      continue;
    }
    const wanted = spec.enum
      ? spec.enum.map(String).includes(value) || spec.enum.join(', ')
      : spec.pattern === undefined ||
        (patternOf(spec.pattern)?.test(value) ?? true) ||
        spec.pattern;
    if (wanted !== true)
      throw new KitError(
        `${input.label}: kit ${name}: argument ${arg} ${JSON.stringify(value)} does not match ${wanted}`,
      );
    values[arg] = value;
  }
  return values;
}

/** Whether one of `provided` (`<name>@<version>`) meets `<name> <comparators>`. */
function meets(
  need: string,
  provided: string[],
  { base, openBase }: KitInput,
): boolean {
  const [, id = '', constraint = ''] =
    /^\s*([^\s<>=]+)\s*(.*)$/.exec(need) ?? [];
  const bare = (name: string) => name.replace(/^com\.docker\.kit\//, '');
  if (base.includes(bare(id))) return true;
  const providers = provided
    .map((entry) => entry.split('@'))
    .filter(([name = '']) => bare(name) === bare(id));
  if (!providers.length) return openBase ?? false;
  return providers.some(([, version]) => {
    if (!constraint) return true;
    const found = semver.coerce(version);
    const range = rangeOf(constraint);
    return !!found && range !== null && semver.satisfies(found, range);
  });
}

/** The folder a kit name means: the project's own, else the last one offered under it. */
function namedKit(
  name: string,
  { label, projectKits, offered = BUNDLED_KITS }: KitInput,
): { dir: string; title: string } {
  if (projectKits && isDir(join(projectKits, name)))
    return { dir: join(projectKits, name), title: `kit ${name}` };
  const found = offered.filter(({ alias }) => alias === name).at(-1);
  if (!found) {
    const lists = {
      bundled: offered.filter(({ addon }) => !addon).map(({ alias }) => alias),
      'of addons': offered
        .filter(
          ({ alias, addon }, i) =>
            addon && !offered.slice(i + 1).some((kit) => kit.alias === alias),
        )
        .map(({ alias, addon }) => `${alias} (${addon})`),
      [`in ${projectKits}`]: projectKits ? kitsIn(projectKits) : [],
    };
    throw new KitError(
      [
        `${label}: no kit ${name}`,
        ...Object.entries(lists)
          .filter(([, names]) => names.length)
          .map(([where, names]) => `${where}: ${names.join(', ')}`),
      ].join('; '),
    );
  }
  const { kit, addon } = found;
  const title = `kit ${name}${addon ? ` of addon ${addon}` : ''}`;
  // An addon in JavaScript may give anything.
  const problem =
    typeof kit !== 'string' || !isAbsolute(kit)
      ? `${kit} is no absolute path`
      : !isDir(kit)
        ? `no folder ${kit}`
        : basename(kit) !== name && `the folder ${kit} is not named ${name}`;
  if (problem) throw new KitError(`${label}: ${title}: ${problem}`);
  return { dir: kit, title };
}

/**
 * The kits of a runtime: the machine's, then the project's others in their order. A named kit is
 * handed out as a link below `linkRoot`: sbx cuts a path at `@` and names the kit after the segment
 * before it, so below npm's `node_modules/@bakers-build` every kit would be called `node_modules`.
 * Each folder of kits has its own links, so two CLI versions or projects never redirect each other.
 */
// shortcut: a `linkRoot` that itself contains `@` still gives wrong names; pick another folder once someone has one.
export function resolveKits(input: KitInput): Kit[] {
  const { label, project = {} } = input;
  const named = (name: string) => {
    const { dir, title } = namedKit(name, input);
    const links = join(input.linkRoot, sha8(dirname(dir)));
    const link = join(links, name);
    mkdirSync(links, { recursive: true, mode: 0o700 });
    try {
      symlinkSync(dir, link);
    } catch (err) {
      if ((err as NodeJS.ErrnoException).code !== 'EEXIST') throw err;
    }
    return { ref: link, title };
  };
  const machine = (input.kits ?? []).map((kit) => ({
    name: BARE_NAME.test(kit) ? kit : nameOfRef(kit),
    given: kit,
  }));
  const kits = [
    ...machine,
    ...Object.keys(project)
      .filter((name) => !machine.some((kit) => kit.name === name))
      .map((name) => ({ name, given: name })),
  ].map(({ name, given }): Kit => {
    const bare = BARE_NAME.test(given);
    const { ref, title } = bare ? named(given) : { ref: given, title: '' };
    if (!bare && !(isAbsolute(ref) && isDir(ref)))
      return { name, ref, args: { ...project[name] } };
    let descriptor: KitDescriptor;
    try {
      descriptor = parseKit(ref);
    } catch (err) {
      // sbx also takes formats this parser does not know.
      if (!bare) return { name, ref, dir: ref, args: { ...project[name] } };
      throw new KitError(`${label}: ${title}: ${(err as Error).message}`);
    }
    const args = argsOf(name, descriptor, input);
    const filled = (text: string) =>
      text.replace(
        /\$\{\{\s*kit\.args\.(\w+)\s*\}\}/g,
        (_, arg) => args[arg] ?? '',
      );
    descriptor.provides = descriptor.provides.map(filled);
    for (const entry of descriptor.startup)
      entry.command = entry.command.map(filled);
    return { name, ref, dir: ref, descriptor, args };
  });
  // What a kit without a descriptor provides is unknown here; sbx checks it.
  if (kits.every((kit) => kit.descriptor)) {
    const provided = kits.flatMap(
      ({ descriptor }) => descriptor?.provides ?? [],
    );
    for (const { name, descriptor } of kits)
      for (const need of descriptor?.requires ?? [])
        if (!meets(need, provided, input))
          throw new KitError(
            `${label}: kit ${name} requires ${need}, which no kit here provides`,
          );
  }
  return kits;
}

/** `name=value` for each `sbx create --kit-arg`: the machine's as given, then the project's others. */
export const kitArgFlags = (
  kitArgs: Record<string, string> | undefined,
  project: ProjectKits | undefined,
): string[] => [
  ...Object.entries(kitArgs ?? {}).map(([name, value]) => `${name}=${value}`),
  ...Object.entries(project ?? {}).flatMap(([kit, args]) =>
    Object.entries(args)
      .filter(([arg]) => machineArg(kitArgs, kit, arg) === undefined)
      .map(([arg, value]) => `${kit}.${arg}=${value}`),
  ),
];

const filesOf = (dir: string, prefix = ''): string[] =>
  readdirSync(dir, { withFileTypes: true })
    .sort((a, b) => (a.name < b.name ? -1 : 1))
    .flatMap((entry) => {
      const file = `${prefix}${entry.name}`;
      if (entry.isDirectory())
        return filesOf(join(dir, entry.name), `${file}/`);
      // A build would copy the link, the hash its target.
      if (!entry.isFile())
        throw new KitError(
          `${file} is ${entry.isSymbolicLink() ? 'a symlink' : 'no regular file'}; a kit holds plain files only`,
        );
      return entry.name === 'README.md' ? [] : [file];
    });

/**
 * What a sandbox records of its kits: a local directory as `<name>#<hash of its files and their executable bit, without README>`,
 * so an updated CLI (same installed path, new kit) is noticed and a moved install path (a Node
 * upgrade) is not; other references as given.
 */
export const kitIds = (kits: Kit[]) =>
  kits.map(({ name, ref, dir }) => {
    if (!dir) return ref;
    const hash = createHash('sha256');
    try {
      for (const file of filesOf(dir))
        hash
          .update(file)
          // Only for an executable file, so the ids of other kits stay as recorded.
          .update(statSync(join(dir, file)).mode & 0o100 ? '\0x\0' : '\0')
          .update(readFileSync(join(dir, file)));
    } catch (err) {
      throw new KitError(`kit ${name}: ${(err as Error).message}`);
    }
    return `${basename(ref)}#${hash.digest('hex').slice(0, 8)}`;
  });

/** Whether recorded kits match the configured ones; a record from before hashes matches by path. */
export const sameKits = (recorded: string[], ids: string[]) =>
  recorded.length === ids.length &&
  recorded.every(
    (kit, i) =>
      kit === ids[i] ||
      (!kit.includes('#') && ids[i]?.startsWith(`${basename(kit)}#`)),
  );

/** Refuses to build from other files than the ids, and so records and tags, were taken from. */
export function assertKitsUnchanged(label: string, kits: Kit[], ids: string[]) {
  if (kitIds(kits).join('\n') !== ids.join('\n'))
    throw new Error(
      `${label}: kit files changed since the runner read them; restart the runner`,
    );
}
