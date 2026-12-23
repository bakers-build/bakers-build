/**
 * A project's agent plugins: the `marketplaces` declaration of its committed
 * conductor config, and the per-harness agent home they are installed into.
 */

import { createHash } from 'node:crypto';
import {
  existsSync,
  mkdirSync,
  readFileSync,
  rmSync,
  statSync,
  writeFileSync,
} from 'node:fs';
import { homedir } from 'node:os';
import { join } from 'node:path';
import { setTimeout as sleep } from 'node:timers/promises';
import { alive } from '@bakers-build/core';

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
