// The machine's secrets file: `KEY=value` lines a conductor reads at start
// and hands to a run only for names an agent declares. Parsed, never sourced.

import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join } from 'node:path';
import { homeBbDir } from '../cli/bakers-dir.js';

export type Secrets = Readonly<Record<string, string>>;

/** `~/.bakers/.bakers.env`, beside `machine.config.js`; `BAKERS_HOME` applies. */
export function secretsFilePath(home?: string): string {
  return machineFileIn(homeBbDir(home));
}

/** Both take the `.bakers` folder itself. */
const machineFileIn = (root: string) => join(root, '.bakers.env');
const envsDirIn = (root: string) => join(root, 'envs');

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
  return envsDirIn(homeBbDir(home));
}

/** The run's env files below `root`, the `.bakers` folder, from general to specific; a later file wins per variable. */
export function envLayerPaths(key: EnvKey, root: string): string[] {
  const dir = envsDirIn(root);
  const file = (level: string, name: string) =>
    name && !/[/\\]/.test(name)
      ? [join(dir, level, `.bakers-${name}.env`)]
      : [];
  const paths = [
    machineFileIn(root),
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

/** A run's values over its layers below `root`, and per name the path of the file it came from. */
export function layeredEnv(
  key: EnvKey,
  files: EnvFiles,
  root: string,
): { values: Record<string, string>; sources: Record<string, string> } {
  const values: Record<string, string> = {};
  const sources: Record<string, string> = {};
  for (const path of envLayerPaths(key, root))
    for (const [name, value] of Object.entries(files[path] ?? {})) {
      values[name] = value;
      sources[name] = path;
    }
  return { values, sources };
}

/** What decides a run's env layers; `own` is the run's env so far. */
export interface RunEnvInput {
  key: EnvKey;
  /** The `.bakers` folder `files` were loaded from. */
  root: string;
  files: EnvFiles;
  shell: Readonly<Record<string, string | undefined>>;
  /** The names the agent declares; they go through `secrets`. */
  declared: readonly string[];
  /** The runtime's env file then yields only `modelAuthNames`. */
  runtimeOptsOutOfEnvFile: boolean;
  modelAuthNames: readonly string[];
  /** The run does not inherit the shell. */
  isolated?: boolean;
  own?: Readonly<Record<string, string>>;
}

/**
 * A run's env layers: the declared `secrets`, the additions to its `env`, and
 * per name its source (`shell`, a file path or `unset`), never a value.
 * Undeclared machine-file names never reach a run.
 */
export function resolveRunEnv({
  key,
  root,
  files,
  shell,
  declared,
  runtimeOptsOutOfEnvFile,
  modelAuthNames,
  isolated = false,
  own = {},
}: RunEnvInput): {
  secrets: Record<string, string>;
  env: Record<string, string>;
  sources: Record<string, string>;
} {
  const full = layeredEnv(key, files, root);
  const layered = runtimeOptsOutOfEnvFile
    ? layeredEnv({ ...key, runtime: '' }, files, root)
    : full;
  if (runtimeOptsOutOfEnvFile)
    for (const name of modelAuthNames)
      if (full.values[name] !== undefined) {
        layered.values[name] = full.values[name];
        layered.sources[name] = full.sources[name] as string;
      }
  const secrets = pickSecrets(declared, layered.values, shell);
  const env: Record<string, string> = {};
  const sources: Record<string, string> = {};
  for (const name of declared)
    sources[name] = shell[name] ? 'shell' : (layered.sources[name] ?? 'unset');
  // A host run inherits the shell's values; it lacks only the files'.
  if (!isolated)
    for (const [name, value] of Object.entries(secrets))
      if (!shell[name]) env[name] = value;
  const machineFile = machineFileIn(root);
  for (const [name, source] of Object.entries(layered.sources)) {
    if (source === machineFile || declared.includes(name) || name in own)
      continue;
    const fromShell = shell[name];
    sources[name] = fromShell ? 'shell' : source;
    if (!fromShell) env[name] = layered.values[name] as string;
    else if (isolated) env[name] = fromShell;
  }
  return { secrets, env, sources };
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
  const root = homeBbDir(home);
  const layered = layeredEnv(key, files, root);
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
    searched: ['shell', ...envLayerPaths(key, root).reverse()],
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
