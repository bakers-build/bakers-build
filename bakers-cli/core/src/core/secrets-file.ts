// The machine's secrets file: `KEY=value` lines a conductor reads at start
// and hands to a run only for names an agent declares. Parsed, never sourced.

import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join } from 'node:path';
import { homeBbDir } from '../cli/bakers-dir.js';

export type Secrets = Readonly<Record<string, string>>;

/** `~/.bakers/.bakers.env`, beside `machine.config.js`; `BAKERS_HOME` applies. */
export function secretsFilePath(home?: string): string {
  return join(homeBbDir(home), '.bakers.env');
}

const LINE = /^\s*(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)=(.*)$/;

/** Throws naming each bad line by number, never its text: it may hold a value. */
export function parseSecretsFile(text: string): Record<string, string> {
  const values: Record<string, string> = {};
  const bad: number[] = [];
  text.split(/\r?\n/).forEach((line, index) => {
    if (line.trim() === '' || line.trimStart().startsWith('#')) return;
    const match = LINE.exec(line);
    if (!match) {
      bad.push(index + 1);
      return;
    }
    const raw = (match[2] as string).trim();
    const quoted =
      raw.length >= 2 &&
      (raw[0] === "'" || raw[0] === '"') &&
      raw.endsWith(raw[0] as string);
    values[match[1] as string] = quoted ? raw.slice(1, -1) : raw;
  });
  if (bad.length)
    throw new Error(bad.map((n) => `line ${n}: expected KEY=value`).join('; '));
  return values;
}

/** The file's values; `{}` when it does not exist. Refuses a file others can read. */
export function loadSecretsFile(
  path = secretsFilePath(),
): Record<string, string> {
  let mode: number;
  try {
    mode = statSync(path).mode;
  } catch (err) {
    if ((err as NodeJS.ErrnoException).code === 'ENOENT') return {};
    throw err;
  }
  if (mode & 0o077)
    throw new Error(
      `${path} is readable by group or others; not loaded. Fix it with: chmod 600 ${path}`,
    );
  try {
    return parseSecretsFile(readFileSync(path, 'utf8'));
  } catch (err) {
    throw new Error(`${path}: ${(err as Error).message}`);
  }
}

/** The declared `names` a run gets: a non-empty shell value wins over the file. */
export function pickSecrets(
  names: readonly string[],
  file: Secrets,
  env: Readonly<Record<string, string | undefined>> = process.env,
): Record<string, string> {
  const picked: Record<string, string> = {};
  for (const name of names) {
    const value = env[name] || file[name];
    if (value) picked[name] = value;
  }
  return picked;
}

/** A run's layer keys: its project name, runtime alias, agent harness id and agent alias. */
export interface EnvKey {
  project: string;
  runtime: string;
  harness: string;
  alias: string;
}

/** Every loaded env file's values, by path. */
export type EnvFiles = Readonly<Record<string, Secrets>>;

const LEVELS = ['project', 'runtime', 'agent'] as const;

/** `~/.bakers/envs`, home of the project, runtime and agent env files. */
export function envsDir(home?: string): string {
  return join(homeBbDir(home), 'envs');
}

/** The run's env files from general to specific; a later file wins per variable. */
export function envLayerPaths(key: EnvKey, home?: string): string[] {
  const dir = envsDir(home);
  const file = (level: string, name: string) =>
    name && !/[/\\]/.test(name)
      ? [join(dir, level, `.bakers-${name}.env`)]
      : [];
  const paths = [
    secretsFilePath(home),
    ...file('project', key.project),
    ...file('runtime', key.runtime),
    ...file('agent', key.harness),
    ...file('agent', key.alias),
  ];
  return [...new Set(paths)];
}

/** The machine file and every `.bakers-*.env` under `envs/`; throws on the first bad file. */
export function loadEnvFiles(home?: string): EnvFiles {
  const files: Record<string, Secrets> = {};
  const add = (path: string) => {
    const values = loadSecretsFile(path);
    if (Object.keys(values).length) files[path] = values;
  };
  add(secretsFilePath(home));
  for (const level of LEVELS) {
    const dir = join(envsDir(home), level);
    let names: string[];
    try {
      names = readdirSync(dir);
    } catch (err) {
      if ((err as NodeJS.ErrnoException).code === 'ENOENT') continue;
      throw err;
    }
    for (const name of names.sort())
      if (/^\.bakers-.+\.env$/.test(name)) add(join(dir, name));
  }
  return files;
}

/** A run's values over its layers, and per name the path of the file it came from. */
export function layeredEnv(
  key: EnvKey,
  files: EnvFiles,
  home?: string,
): { values: Record<string, string>; sources: Record<string, string> } {
  const values: Record<string, string> = {};
  const sources: Record<string, string> = {};
  for (const path of envLayerPaths(key, home))
    for (const [name, value] of Object.entries(files[path] ?? {})) {
      values[name] = value;
      sources[name] = path;
    }
  return { values, sources };
}

/** The sorted, unique non-empty string values of `*_env` keys at any depth of an addon's options. */
export function envOptionNames(options: unknown): string[] {
  const names = new Set<string>();
  const walk = (value: unknown): void => {
    if (Array.isArray(value)) value.forEach(walk);
    else if (value && typeof value === 'object')
      for (const [key, child] of Object.entries(value)) {
        if (/_env$/.test(key) && typeof child === 'string' && child)
          names.add(child);
        else walk(child);
      }
  };
  walk(options);
  return [...names].sort();
}

/** An addon's resolved `*_env` names: values, per name `shell` or a file path, and every source searched. */
export interface AddonEnv {
  values: Record<string, string>;
  sources: Record<string, string>;
  searched: string[];
}

/** An addon's `names` from a non-empty shell value, else the project file, else the machine file. */
export function addonEnv(
  names: readonly string[],
  project: string,
  files: EnvFiles,
  shell: Readonly<Record<string, string | undefined>> = process.env,
  home?: string,
): AddonEnv {
  const key = { project, runtime: '', harness: '', alias: '' };
  const layered = layeredEnv(key, files, home);
  const values: Record<string, string> = {};
  const sources: Record<string, string> = {};
  for (const name of names) {
    const fromShell = shell[name];
    const value = fromShell || layered.values[name];
    if (!value) continue;
    values[name] = value;
    sources[name] = fromShell ? 'shell' : (layered.sources[name] as string);
  }
  return {
    values,
    sources,
    searched: ['shell', ...envLayerPaths(key, home).reverse()],
  };
}

/** Per addon, each named variable's source (`shell`, a file path or `unset`); never a value. */
export function addonEnvSources(
  addonNames: Readonly<Record<string, readonly string[]>>,
  project: string,
  files: EnvFiles,
  shell: Readonly<Record<string, string | undefined>> = process.env,
  home?: string,
): Record<string, Record<string, string>> {
  return Object.fromEntries(
    Object.entries(addonNames).map(([addon, names]) => {
      const { sources } = addonEnv(names, project, files, shell, home);
      return [
        addon,
        Object.fromEntries(names.map((n) => [n, sources[n] ?? 'unset'])),
      ];
    }),
  );
}

// An option value that is exactly `$env.NAME` names a variable; `$$env.` escapes a literal.
const ENV_REF = /^\$env\.([A-Za-z_][A-Za-z0-9_]*)$/;
const ESCAPED_REF = /^\$\$env\./;

const isPlainObject = (value: unknown): value is Record<string, unknown> =>
  value !== null &&
  typeof value === 'object' &&
  [Object.prototype, null].includes(Object.getPrototypeOf(value));

/** Rebuilds only the arrays and plain objects that hold a changed string. */
function mapStrings(
  value: unknown,
  path: string,
  map: (text: string, path: string) => string,
): unknown {
  if (typeof value === 'string') return map(value, path);
  if (Array.isArray(value)) {
    const out = value.map((v, i) => mapStrings(v, `${path}[${i}]`, map));
    return out.some((v, i) => v !== value[i]) ? out : value;
  }
  if (!isPlainObject(value)) return value;
  const entries = Object.entries(value);
  const out = entries.map(([k, v]) => [k, mapStrings(v, `${path}.${k}`, map)]);
  return out.some(([, v], i) => v !== entries[i]?.[1])
    ? Object.fromEntries(out)
    : value;
}

/** The sorted, unique names of `$env.NAME` values at any depth of an addon's options. */
export function envRefNames(options: unknown): string[] {
  const names = new Set<string>();
  mapStrings(options, '', (text) => {
    const name = ENV_REF.exec(text)?.[1];
    if (name) names.add(name);
    return text;
  });
  return [...names].sort();
}

/**
 * `options` with each `$env.NAME` replaced by its value and `$$env.` unescaped; errors name paths, never values.
 * `env` runs only when a ref exists, so a config without refs reads no env file.
 */
export function resolveEnvRefs<T>(
  options: T,
  env: (names: readonly string[]) => AddonEnv,
  where: string,
): T {
  const names = envRefNames(options);
  const found = names.length ? env(names) : undefined;
  return mapStrings(options, where, (text, path) => {
    if (ESCAPED_REF.test(text)) return text.slice(1);
    const name = ENV_REF.exec(text)?.[1];
    if (!name || !found) return text;
    const value = found.values[name];
    if (value === undefined)
      throw new Error(
        `${path}: $env.${name} is set in none of: ${found.searched.join(', ')}`,
      );
    return value;
  }) as T;
}
