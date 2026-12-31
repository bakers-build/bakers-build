/**
 * A project's agent plugins: the `marketplaces` declaration of its committed
 * conductor config, and the per-harness agent home they are installed into.
 */

import { execFile } from 'node:child_process';
import { createHash } from 'node:crypto';
import {
  existsSync,
  mkdirSync,
  readFileSync,
  renameSync,
  rmSync,
  statSync,
  writeFileSync,
} from 'node:fs';
import { homedir } from 'node:os';
import { join } from 'node:path';
import { setTimeout as sleep } from 'node:timers/promises';
import { promisify } from 'node:util';
import { alive } from '@bakers-build/core';

const run = promisify(execFile);

/** One Git marketplace at a branch or tag, and the plugins to install from it. */
export interface MarketplaceDeclaration {
  url: string;
  ref: string;
  plugins: string[];
}

// Both harnesses fetch only remote Git sources (no file://, no local path).
const GIT_URL = /^(?:https?:\/\/|ssh:\/\/|git@[^:\s]+:)\S+$/;

const nonEmpty = (value: unknown): value is string =>
  typeof value === 'string' && value.trim() !== '';

/** Validate the `marketplaces` key of a project conductor config. */
export function validateMarketplaces(value: unknown): MarketplaceDeclaration[] {
  if (value === undefined) return [];
  if (!Array.isArray(value)) throw new Error('marketplaces must be an array');
  return value.map((entry: unknown, index) => {
    const at = `marketplaces[${index}]`;
    const raw = (entry ?? {}) as Record<string, unknown>;
    if (!nonEmpty(raw.url) || !GIT_URL.test(raw.url))
      throw new Error(
        `${at}.url must be a remote Git URL (https, ssh or git@)`,
      );
    if (!nonEmpty(raw.ref))
      throw new Error(`${at}.ref must name a branch or tag`);
    if (
      !Array.isArray(raw.plugins) ||
      raw.plugins.length === 0 ||
      !raw.plugins.every(nonEmpty)
    )
      throw new Error(`${at}.plugins must be a non-empty list of plugin names`);
    return {
      url: raw.url,
      ref: raw.ref,
      plugins: raw.plugins as string[],
    };
  });
}

/** The first 16 hex chars of the sha256 of the normalized declaration. */
export function homeKey(marketplaces: MarketplaceDeclaration[]): string {
  const canonical = marketplaces.map(({ url, ref, plugins }) => ({
    url,
    ref,
    plugins,
  }));
  return createHash('sha256')
    .update(JSON.stringify(canonical))
    .digest('hex')
    .slice(0, 16);
}

/** `~/.cache/bakers/agent-homes/<harness>/<key>`, outside the sandbox-hidden `~/.bakers`. */
export function homePath(harness: string, key: string): string {
  const cache = process.env.XDG_CACHE_HOME || join(homedir(), '.cache');
  return join(cache, 'bakers', 'agent-homes', harness, key);
}

const READY = '.bakers-ready';

// Far above the few file calls a takeover needs.
const TAKEOVER_MAX_AGE_MS = 10_000;

/** The content and age of a lock file; an empty, new one when it is gone. */
function readLock(file: string): { held: string; age: number } {
  try {
    return {
      held: readFileSync(file, 'utf8'),
      age: Date.now() - statSync(file).mtimeMs,
    };
  } catch {
    return { held: '', age: 0 };
  }
}

/**
 * Remove the stale lock `file` while it still names `held`. One process at a
 * time does this, so none removes the lock a faster one has taken since.
 */
function removeStale(file: string, held: string): void {
  const takeover = `${file}.takeover`;
  try {
    writeFileSync(takeover, '', { flag: 'wx' });
  } catch (error) {
    if ((error as NodeJS.ErrnoException).code !== 'EEXIST') throw error;
    // shortcut: two processes can both clear the marker of one that died in here; upgrade to an fcntl lock if that is ever seen.
    if (readLock(takeover).age > TAKEOVER_MAX_AGE_MS)
      rmSync(takeover, { force: true });
    return;
  }
  try {
    if (readLock(file).held === held) rmSync(file, { force: true });
  } finally {
    rmSync(takeover, { force: true });
  }
}

/**
 * Take `<path>.lock`; a lock whose owner process is gone, or that is older than
 * `maxAgeMs`, is taken over. An aborted `signal` ends the wait.
 */
export async function lock(
  path: string,
  maxAgeMs = Number.POSITIVE_INFINITY,
  signal?: AbortSignal,
): Promise<() => void> {
  const file = `${path}.lock`;
  const owner = `${process.pid}:${Math.random()}`;
  for (;;) {
    try {
      writeFileSync(file, owner, { flag: 'wx' });
      return () => {
        // Taken over by age: the lock is another process's now.
        if (readLock(file).held === owner) rmSync(file, { force: true });
      };
    } catch (error) {
      if ((error as NodeJS.ErrnoException).code !== 'EEXIST') throw error;
    }
    const { held, age } = readLock(file);
    const pid = Number.parseInt(held, 10);
    const stale = (Number.isInteger(pid) && !alive(pid)) || age > maxAgeMs;
    if (stale) removeStale(file, held);
    await sleep(stale ? 10 : 100, undefined, signal ? { signal } : {});
  }
}

/**
 * Make `path` a complete agent home: `reused` when a previous build finished,
 * else `build(path)` runs under the lock and the home is `built`. A failed
 * build leaves no home behind.
 */
export async function ensureHome(
  path: string,
  build: (path: string) => Promise<void>,
): Promise<'built' | 'reused'> {
  if (existsSync(join(path, READY))) return 'reused';
  mkdirSync(join(path, '..'), { recursive: true });
  const release = await lock(path);
  try {
    if (existsSync(join(path, READY))) return 'reused';
    rmSync(path, { recursive: true, force: true });
    mkdirSync(path);
    try {
      await build(path);
    } catch (error) {
      rmSync(path, { recursive: true, force: true });
      throw error;
    }
    writeFileSync(join(path, READY), new Date().toISOString());
    return 'built';
  } finally {
    release();
  }
}

/** A Git URL without a trailing `/` or `.git`, so both spellings match. */
export const sameRepo = (url: string) =>
  url
    .replace(/^git@([^:]+):/, 'https://$1/')
    .replace(/\/+$/, '')
    .replace(/\.git$/, '');

// Far above a slow clone; a hanging command would hold the home's lock for every other start.
const COMMAND_TIMEOUT_MS = 10 * 60_000;

/** The output of a harness's plugin command; a failure names `what` and the CLI's output. */
export async function pluginCommand(
  command: string,
  args: string[],
  what: string,
  options: { env?: NodeJS.ProcessEnv; cwd?: string | undefined },
  timeout = COMMAND_TIMEOUT_MS,
): Promise<string> {
  try {
    // SIGKILL: a command may ignore SIGTERM.
    return (
      await run(command, args, { ...options, timeout, killSignal: 'SIGKILL' })
    ).stdout;
  } catch (error) {
    const { stderr, stdout, message, killed } = error as {
      stderr?: string;
      stdout?: string;
      message: string;
      killed?: boolean;
    };
    const cause = killed
      ? `no end after ${timeout / 1000} s`
      : (stderr || stdout || message).trim();
    throw new Error(`${what}: ${command} ${args.join(' ')} failed: ${cause}`);
  }
}

/** One installed plugin entry a run can load; a plugin may have several. */
export interface InstalledPlugin {
  /** The source of its marketplace, as the harness lists it. */
  url: string;
  /** `<plugin>@<marketplace>`. */
  id: string;
  version: string;
}

/** What {@link updatePlugins} needs from a harness, for one config dir. */
export interface PluginHarness {
  installed(): Promise<InstalledPlugin[]>;
  /**
   * Bring the marketplace and its plugins to the current commit of `ref`,
   * adding what is missing. `moved` is false when only an entry is behind.
   * Returns the error of each plugin that failed while others went on.
   */
  update(
    declared: MarketplaceDeclaration,
    moved: boolean,
  ): Promise<Map<string, Error>>;
}

/** What the last updates of a config dir left, by plugin id: projects may share it. */
interface PluginRecord {
  commits: Record<string, string>;
  versions: Record<string, string>;
}

const refKey = ({ url, ref }: MarketplaceDeclaration) => `${url}#${ref}`;

const REMOTE_TIMEOUT_MS = 30_000;

/** The commit the branch, else the tag, `ref` names at the remote now. */
async function remoteCommit({
  url,
  ref,
}: MarketplaceDeclaration): Promise<string> {
  const branch = `refs/heads/${ref}`;
  const tag = `refs/tags/${ref}`;
  const { stdout } = await run(
    'git',
    ['ls-remote', '--', url, branch, tag, `${tag}^{}`],
    {
      timeout: REMOTE_TIMEOUT_MS,
      // Nobody answers a password or host key prompt at a run start.
      // GIT_ASKPASS stays: it may be what supplies the token.
      env: {
        ...process.env,
        SSH_ASKPASS: 'false',
        SSH_ASKPASS_REQUIRE: 'force',
        GIT_TERMINAL_PROMPT: '0',
      },
    },
  );
  // ls-remote matches path ends, so take the exact names only.
  const commits = new Map(
    stdout.split('\n').map((line) => {
      const [commit = '', name = ''] = line.split('\t');
      return [name, commit];
    }),
  );
  const commit =
    commits.get(branch) ?? commits.get(`${tag}^{}`) ?? commits.get(tag);
  if (!commit) throw new Error(`${url} has no branch or tag ${ref}`);
  return commit;
}

/** The current commit of each declaration by `url#ref`; an `Error` where the source gave none. */
export async function remoteCommits(
  marketplaces: readonly MarketplaceDeclaration[],
): Promise<Map<string, string | Error>> {
  return new Map(
    await Promise.all(
      marketplaces.map(
        async (declared) =>
          [
            refKey(declared),
            await remoteCommit(declared).catch((error: Error) => error),
          ] as const,
      ),
    ),
  );
}

function readRecord(file: string): PluginRecord {
  try {
    const { commits, versions } = JSON.parse(readFileSync(file, 'utf8'));
    return { commits: { ...commits }, versions: { ...versions } };
  } catch {
    // Missing or damaged: the next update writes it anew.
    return { commits: {}, versions: {} };
  }
}

/** Both harnesses keep one ref per marketplace, so a second one would get the first one's files. */
function assertOneRef(marketplaces: readonly MarketplaceDeclaration[]): void {
  const refs = new Map<string, string>();
  for (const { url, ref } of marketplaces) {
    const other = refs.get(sameRepo(url)) ?? ref;
    if (other !== ref)
      throw new Error(
        `marketplace ${url} is declared at two refs, ${other} and ${ref}; declare one`,
      );
    refs.set(sameRepo(url), ref);
  }
}

/**
 * Bring the declared plugins of one config dir to `commits` and report the
 * version of each. Runs no install or update when `file` records that commit
 * and those versions. A failed update is a warning while every declared plugin
 * is installed, else it throws. The caller holds the config dir's lock.
 */
export async function updatePlugins(
  file: string,
  marketplaces: readonly MarketplaceDeclaration[],
  commits: ReadonlyMap<string, string | Error>,
  harness: PluginHarness,
): Promise<{ versions: Record<string, string>; warnings?: string[] }> {
  assertOneRef(marketplaces);
  const record = readRecord(file);
  const versions: Record<string, string> = {};
  const warnings: string[] = [];
  let entries = await harness.installed();
  for (const declared of marketplaces) {
    const { url, ref, plugins } = declared;
    const own = () =>
      entries.filter(
        (entry) =>
          sameRepo(entry.url) === sameRepo(url) &&
          plugins.some((plugin) => entry.id.startsWith(`${plugin}@`)),
      );
    const of = (plugin: string) =>
      own().filter(({ id }) => id.startsWith(`${plugin}@`));
    const missing = () => plugins.filter((plugin) => of(plugin).length === 0);
    const commit = commits.get(refKey(declared));
    const known = typeof commit === 'string';
    const behind = (plugin: string) =>
      known && !of(plugin).some(({ id }) => record.commits[id] === commit);
    const stale = plugins.filter(
      (plugin) =>
        of(plugin).length === 0 ||
        behind(plugin) ||
        (known && of(plugin).some((e) => e.version !== record.versions[e.id])),
    );
    let failure = known ? undefined : commit;
    if (stale.length > 0) {
      try {
        const failed = await harness.update(
          { ...declared, plugins: stale },
          stale.some(behind),
        );
        if (failed.size > 0)
          failure = new Error(
            [...failed.values()].map((error) => error.message).join('; '),
          );
        entries = await harness.installed();
        if (missing().length > 0)
          throw (
            failure ??
            new Error(`${url}: not installed: ${missing().join(', ')}`)
          );
        const done = stale.filter((plugin) => !failed.has(plugin));
        for (const { id, version } of done.flatMap(of)) {
          if (known) record.commits[id] = commit;
          else delete record.commits[id];
          record.versions[id] = version;
        }
        const next = `${file}.${process.pid}.tmp`;
        writeFileSync(next, JSON.stringify(record));
        renameSync(next, file);
      } catch (error) {
        entries = await harness.installed();
        if (missing().length > 0) throw error;
        failure = error as Error;
      }
    }
    if (failure)
      warnings.push(
        `marketplace ${url}: not updated to the current ${ref}, the run uses the installed plugins: ${failure.message.trim()}`,
      );
    for (const id of new Set(own().map((entry) => entry.id))) {
      const at = record.commits[id]?.slice(0, 8);
      const found = own().filter((entry) => entry.id === id);
      const version = [...new Set(found.map((e) => e.version))].join(', ');
      versions[id] = at ? `${version} (${at})` : version;
    }
  }
  return { versions, ...(warnings.length ? { warnings } : {}) };
}

/**
 * Make `home` an agent home holding the declared plugins at the current commit
 * of each `ref`: built when missing, else updated in place, because an existing
 * VM mounts this very path. `prepare` fills a new home before the install.
 */
export async function ensurePlugins(
  home: string,
  marketplaces: readonly MarketplaceDeclaration[],
  harness: PluginHarness,
  prepare: (home: string) => void = () => {},
): Promise<{
  home: 'built' | 'reused';
  versions: Record<string, string>;
  warnings?: string[];
}> {
  const commits = await remoteCommits(marketplaces);
  const update = () =>
    updatePlugins(
      join(home, '.bakers-plugins.json'),
      marketplaces,
      commits,
      harness,
    );
  let result: Awaited<ReturnType<typeof update>> | undefined;
  const outcome = await ensureHome(home, async (dir) => {
    prepare(dir);
    result = await update();
  });
  if (!result) {
    const release = await lock(home);
    try {
      result = await update();
    } finally {
      release();
    }
  }
  return { home: outcome, ...result };
}
