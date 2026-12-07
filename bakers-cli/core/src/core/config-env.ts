// A machine or project config may export `({ env }) => ({ … })`; `env('NAME')`
// reads the env files like a `*_env` name. Values it returned stay out of output.

import { existsSync, readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { findConfigProjectBbDir } from '../cli/bakers-dir.js';
import { inspectConfigSource } from '../cli/config-source.js';
import { addonEnv, loadEnvFiles } from './secrets-file.js';

/** Each value `env()` returned, with its name; process-wide so every output can hide it. */
const returned = new Map<string, string>();

// shortcut: values under 4 characters are not hidden (hiding `1` mangles logs); widen when a short secret appears.
const MIN_HIDDEN = 4;

/** `raw` unchanged, or the result of calling it with `{ env }`; env files are read only on a call. */
export async function configExport(
  raw: unknown,
  opts: {
    /** Picks the project env file; default `BAKERS_PROJECT`, else the nearest project config's name. */
    project?: string;
    /** Collects each name read, for `addon_env`. */
    read?: Set<string>;
    home?: string;
    shell?: Readonly<Record<string, string | undefined>>;
  },
): Promise<unknown> {
  if (typeof raw !== 'function') return raw;
  const shell = opts.shell ?? process.env;
  const project = opts.project ?? defaultProject(shell);
  const env = (name: string): string => {
    const found = addonEnv(
      [name],
      project,
      loadEnvFiles(opts.home),
      shell,
      opts.home,
    );
    const value = found.values[name];
    if (value === undefined)
      throw new Error(
        `env('${name}') is set in none of: ${found.searched.join(', ')}`,
      );
    opts.read?.add(name);
    if (value.length >= MIN_HIDDEN) returned.set(value, name);
    return value;
  };
  return await (raw as (ctx: { env: typeof env }) => unknown)({ env });
}

/** `BAKERS_PROJECT`, else `project.name` of the project config above the working directory, else none. */
function defaultProject(
  shell: Readonly<Record<string, string | undefined>>,
): string {
  const named = shell.BAKERS_PROJECT?.trim();
  if (named) return named;
  const bakersDir = findConfigProjectBbDir(process.cwd());
  const path =
    bakersDir && join(dirname(bakersDir), '.bakers', 'project.config.js');
  if (!path || !existsSync(path)) return '';
  const name = inspectConfigSource(readFileSync(path, 'utf8')).properties.get(
    'project.name',
  )?.value;
  return typeof name === 'string' ? name : '';
}

/** `error` with values hidden in its message and stack, for rethrowing. */
export function hideInError(error: unknown): unknown {
  if (!(error instanceof Error)) return error;
  error.message = hideEnvValues(error.message);
  if (error.stack) error.stack = hideEnvValues(error.stack);
  return error;
}

/** `text` with each value `env()` returned, raw or JSON-escaped, replaced by `env('NAME')`. */
export function hideEnvValues(text: string): string {
  let out = text;
  // Longest first, so a value that starts with another is hidden whole.
  const byLength = [...returned].sort(([a], [b]) => b.length - a.length);
  for (const [value, name] of byLength)
    for (const form of [value, JSON.stringify(value).slice(1, -1)])
      out = out.split(form).join(`env('${name}')`);
  return out;
}
