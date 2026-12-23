// Installs the addon packages a `package.json` beside the machine or project
// config lists. Only the runner calls this, before it loads the config.

import { execFile } from 'node:child_process';
import { createHash } from 'node:crypto';
import {
  copyFileSync,
  existsSync,
  mkdirSync,
  mkdtempSync,
  readdirSync,
  readFileSync,
  realpathSync,
  renameSync,
  rmSync,
  writeFileSync,
} from 'node:fs';
import { dirname, join, resolve, sep } from 'node:path';
import { promisify } from 'node:util';
import {
  defaultRootGitExec,
  homeBbDir,
  runnerInstallsInto,
} from '@bakers-build/core';
import { lock } from '../plugins/agent-home.js';

const NPM_TIMEOUT_MS = 10 * 60_000;
// Above the npm timeout: a pid can be reused after a reboot, so age counts too.
const LOCK_MAX_AGE_MS = 15 * 60_000;
/** Inside `node_modules`: the hash of the list and lock file it was installed from. */
const INSTALLED = '.bakers-installed';
const STAGING = 'node_modules.new-';
const CREATE_LOCK_FILE =
  'run `npm install --package-lock-only --ignore-scripts` there and commit package-lock.json';

function readIfExists(path: string): string | undefined {
  return existsSync(path) ? readFileSync(path, 'utf8') : undefined;
}

/** The list and lock file of `dir`, or undefined when it lists no packages. */
function readPackageList(dir: string) {
  const manifest = readIfExists(join(dir, 'package.json'));
  if (manifest === undefined) return undefined;
  // A file that only sets `"type": "module"` lists nothing.
  if (!Object.keys(JSON.parse(manifest).dependencies ?? {}).length)
    return undefined;
  const lockFile = readIfExists(join(dir, 'package-lock.json'));
  if (lockFile === undefined)
    throw new Error(`package-lock.json is missing; ${CREATE_LOCK_FILE}`);
  const hash = createHash('sha256')
    .update(JSON.stringify([manifest, lockFile]))
    .digest('hex');
  return { manifest, lockFile, hash };
}

const isInstalled = (dir: string, hash: string): boolean =>
  readIfExists(join(dir, 'node_modules', INSTALLED)) === hash;

/** Whether an installation into `dir` would do anything, or fail. */
function isPending(dir: string): boolean {
  try {
    const list = readPackageList(dir);
    return list !== undefined && !isInstalled(dir, list.hash);
  } catch {
    return true;
  }
}

type Specs = Record<string, string>;
type Dependencies = Partial<
  Record<
    | 'dependencies'
    | 'devDependencies'
    | 'optionalDependencies'
    | 'peerDependencies',
    Specs
  >
>;

/** The groups `npm ci` installs; npm locks a package in the first two only as optional. */
const specsOf = (root: Dependencies = {}): Specs[] => [
  { ...root.dependencies, ...root.optionalDependencies },
  root.devDependencies ?? {},
  root.peerDependencies ?? {},
];

/** Refuse a lock file `npm ci` would accept but not install as pinned. */
function checkLockFile(manifest: string, lockFile: string): void {
  const packages: Record<
    string,
    Dependencies & { link?: boolean; resolved?: string }
  > = JSON.parse(lockFile).packages ?? {};
  // `npm ci` compares versions only: a new Git tag with the same version would install unpinned.
  const locked = specsOf(packages['']);
  const changed = specsOf(JSON.parse(manifest)).flatMap((listed, i) =>
    Object.keys({ ...locked[i], ...listed }).filter(
      (name) => locked[i]?.[name] !== listed[name],
    ),
  );
  if (changed.length)
    throw new Error(
      `package-lock.json does not match package.json (${changed.join(', ')}); ${CREATE_LOCK_FILE}`,
    );
  // Local packages are linked relative to the folder npm runs in, which is not `dir`.
  for (const [path, { link, resolved }] of Object.entries(packages))
    if (link || resolved?.startsWith('file:'))
      throw new Error(
        `${path.replace(/^node_modules\//, '')} is a local package; list its path in addons[] instead of package.json`,
      );
}

async function npmCi(cwd: string, signal?: AbortSignal): Promise<void> {
  try {
    await promisify(execFile)(
      'npm',
      [
        'ci',
        '--ignore-scripts',
        // npm 10 runs a Git package's `prepare` despite --ignore-scripts; `true` does nothing.
        '--script-shell=true',
        '--allow-git=all',
        '--no-audit',
        '--no-fund',
      ],
      {
        cwd,
        timeout: NPM_TIMEOUT_MS,
        maxBuffer: 64 * 1024 * 1024,
        ...(signal ? { signal } : {}),
      },
    );
  } catch (error) {
    const { code, killed, message, stderr } = error as {
      code?: unknown;
      killed?: boolean;
      message: string;
      stderr?: string;
    };
    if (signal?.aborted) throw new Error('stopped');
    if (code === 'ENOENT') throw new Error('npm is not on the PATH');
    if (killed) throw new Error('npm ci timed out after 10 minutes');
    const reason = stderr?.trim().split('\n').slice(-20).join('\n') || message;
    throw new Error(
      reason.includes('EUSAGE') ? `${reason}\n${CREATE_LOCK_FILE}` : reason,
    );
  }
}

/**
 * Install the packages `<dir>/package.json` lists into `<dir>/node_modules`,
 * at the versions its lock file pins. npm runs in a folder beside it and the
 * result is swapped in, so a failure keeps the old packages.
 */
export async function installAddons(
  dir: string,
  opts: { signal?: AbortSignal } = {},
): Promise<'none' | 'unchanged' | 'installed'> {
  const target = join(dir, 'node_modules');
  try {
    const before = readPackageList(dir);
    if (!before) return 'none';
    if (isInstalled(dir, before.hash)) return 'unchanged';
    // Before the lock: another runner's installation can take minutes too.
    console.error(`installing addon packages in ${dir}`);
    const release = await lock(target, LOCK_MAX_AGE_MS, opts.signal);
    try {
      // The list may have changed, or another runner installed it, meanwhile.
      const list = readPackageList(dir);
      if (!list) return 'none';
      if (isInstalled(dir, list.hash)) return 'unchanged';
      checkLockFile(list.manifest, list.lockFile);
      for (const name of readdirSync(dir))
        if (name.startsWith(STAGING))
          rmSync(join(dir, name), { recursive: true, force: true });
      const staging = mkdtempSync(join(dir, STAGING));
      try {
        writeFileSync(join(staging, 'package.json'), list.manifest);
        writeFileSync(join(staging, 'package-lock.json'), list.lockFile);
        const npmrc = join(dir, '.npmrc');
        if (existsSync(npmrc)) copyFileSync(npmrc, join(staging, '.npmrc'));
        await npmCi(staging, opts.signal);
        const fresh = join(staging, 'node_modules');
        // npm creates none when no listed package fits this platform.
        mkdirSync(fresh, { recursive: true });
        writeFileSync(join(fresh, INSTALLED), list.hash);
        if (existsSync(target)) renameSync(target, join(staging, 'old'));
        renameSync(fresh, target);
      } finally {
        rmSync(staging, { recursive: true, force: true });
      }
      return 'installed';
    } finally {
      release();
    }
  } catch (error) {
    throw new Error(
      `addon packages in ${dir} were not installed: ${(error as Error).message}`,
    );
  }
}

/** Whether `dir` is in a run's checkout, or in a linked worktree of any repository. */
async function inTicketWorktree(dir: string): Promise<boolean> {
  const run = process.env.BAKERS_WORKTREE_PATH;
  if (
    run &&
    existsSync(run) &&
    `${realpathSync(dir)}${sep}`.startsWith(`${realpathSync(run)}${sep}`)
  )
    return true;
  try {
    const [gitDir, commonDir] = (
      await defaultRootGitExec(
        [
          'rev-parse',
          '--path-format=absolute',
          '--git-dir',
          '--git-common-dir',
        ],
        dir,
      )
    )
      .trim()
      .split('\n');
    return gitDir !== commonDir;
  } catch {
    return false; // Not a repository.
  }
}

/**
 * Install for the machine config, then for the project config at `configPath`.
 * A ticket's worktree installs neither: a changed list applies once merged.
 * Resolves the failure messages, or undefined.
 */
export async function installConfiguredAddons(
  configPath: string,
  opts: { signal?: AbortSignal } = {},
): Promise<string | undefined> {
  const project = dirname(resolve(configPath));
  const dirs = new Set([homeBbDir(), project].filter(runnerInstallsInto));
  for (const place of [project, process.cwd()])
    if (existsSync(place) && (await inTicketWorktree(place))) {
      const pending = [...dirs].filter(isPending);
      if (pending.length)
        console.error(
          `not installing addon packages in ${pending.join(' or ')}: ${place} is in a linked Git worktree or a run's checkout; start the runner from the project checkout`,
        );
      return undefined;
    }
  const failures: string[] = [];
  for (const dir of dirs)
    await installAddons(dir, opts).catch((error: Error) => {
      failures.push(error.message);
    });
  return failures.length ? failures.join('\n') : undefined;
}
