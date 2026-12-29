import { execFileSync } from 'node:child_process';
import {
  closeSync,
  constants,
  type Dirent,
  existsSync,
  fstatSync,
  lstatSync,
  mkdirSync,
  mkdtempSync,
  openSync,
  readdirSync,
  readFileSync,
  realpathSync,
  rmSync,
  writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { join, posix, sep } from 'node:path';
import type { RunClone } from './run-clone.js';

const git = (cwd: string, ...args: string[]) =>
  execFileSync('git', args, {
    cwd,
    encoding: 'utf8',
    stdio: ['ignore', 'pipe', 'pipe'],
    // Node's 1 MiB default overflows on a large tree listing (ENOBUFS).
    maxBuffer: Infinity,
  }).trim();

/**
 * Set a registered run clone's host index to its branch tip, so host Git there
 * shows no changes. Best effort: the index only feeds host status, and a host
 * Git holding its lock must not fail a run start or a transfer.
 */
export function refreshRunCloneIndex({ workspace }: RunClone): void {
  const stub = join(workspace, '.git');
  // Only a registered stub links to the parent; a plain one has no HEAD commit.
  if (!existsSync(join(stub, 'commondir'))) return;
  try {
    git(workspace, '--git-dir', stub, 'read-tree', 'HEAD');
  } catch {
    // Stale index, see above.
  }
}

function rejectGitlinks(entries: string): void {
  if (entries.split('\0').some((entry) => entry.startsWith('160000 ')))
    throw new Error('isolated Git: submodules are not supported');
}

/** Read object bytes without following a run-planted symlink, including raced ancestors. */
function copyObjects(source: string, target: string): void {
  if (!lstatSync(source).isDirectory() || realpathSync(source) !== source)
    throw new Error('isolated Git: invalid object store');
  const root = source;
  const copy = (from: string, to: string) => {
    // O_NONBLOCK: a FIFO the run planted must fail the isFile check, not block the open.
    const fd = openSync(
      from,
      constants.O_RDONLY | constants.O_NOFOLLOW | constants.O_NONBLOCK,
    );
    try {
      const actual = realpathSync(`/proc/self/fd/${fd}`);
      if (!actual.startsWith(root + sep) || !fstatSync(fd).isFile())
        throw new Error('isolated Git: object escaped its private store');
      writeFileSync(to, readFileSync(fd), { flag: 'wx' });
    } finally {
      closeSync(fd);
    }
  };
  for (const name of readdirSync(source)) {
    if (name === 'info') continue; // Never import alternates or source-side configuration.
    if (name !== 'pack' && !/^[a-f0-9]{2}$/.test(name)) continue;
    const from = join(source, name);
    if (!lstatSync(from).isDirectory())
      throw new Error('isolated Git: invalid object directory');
    mkdirSync(join(target, name), { recursive: true });
    for (const file of readdirSync(from)) {
      const valid =
        name === 'pack'
          ? /^pack-[a-f0-9]{40,64}\.(pack|idx|rev)$/.test(file)
          : /^[a-f0-9]{38}$|^[a-f0-9]{62}$/.test(file);
      if (!valid) continue; // Auxiliary indexes and retention markers are not objects.
      copy(join(from, file), join(target, name, file));
    }
  }
}

// shortcut: /proc/self/fd pins directories against swapped symlinks, Linux only; use openat when another host OS runs isolating runtimes.
/** Open `rel` below `root` one component at a time, never through a link the run planted. */
function pinDir(root: string, rel: string, create = false): number {
  const flags =
    constants.O_RDONLY | constants.O_DIRECTORY | constants.O_NOFOLLOW;
  let fd = openSync(root, flags);
  for (const part of rel.split('/').filter(Boolean)) {
    const next = `/proc/self/fd/${fd}/${part}`;
    try {
      if (part === '..') throw new Error('isolated Git: invalid path');
      if (create && !existsSync(next)) mkdirSync(next);
      const child = openSync(next, flags);
      closeSync(fd);
      fd = child;
    } catch (err) {
      closeSync(fd);
      throw err;
    }
  }
  return fd;
}

/** A small file below the run's Git directory; `undefined` when it does not exist. */
function readRunFile(root: string, path: string): string | undefined {
  let dir: number;
  try {
    dir = pinDir(root, posix.dirname(path));
  } catch (err) {
    if ((err as NodeJS.ErrnoException).code === 'ENOENT') return undefined;
    throw err;
  }
  try {
    const fd = openSync(
      `/proc/self/fd/${dir}/${posix.basename(path)}`,
      constants.O_RDONLY | constants.O_NOFOLLOW | constants.O_NONBLOCK,
    );
    try {
      if (!fstatSync(fd).isFile())
        throw new Error(`isolated Git: ${path} is not a file`);
      return readFileSync(fd, 'utf8');
    } finally {
      closeSync(fd);
    }
  } catch (err) {
    if ((err as NodeJS.ErrnoException).code === 'ENOENT') return undefined;
    throw err;
  } finally {
    closeSync(dir);
  }
}

const HASH = /^(?:[a-f0-9]{40}|[a-f0-9]{64})$/;

/** What a ref of the run holds, read as plain files: Git never runs under the run's config. */
function readRunRef(record: RunClone, ref: string): string | undefined {
  return (
    readRunFile(record.gitDir, ref)?.trim() ??
    readRunFile(record.gitDir, 'packed-refs')
      ?.split('\n')
      .find((line) => line.endsWith(` ${ref}`))
      ?.split(' ')[0]
  );
}

/** The run's ticket branch tip; refused while HEAD is on another branch. */
export function runCloneTip(record: RunClone): string {
  const ref = `refs/heads/${record.branch}`;
  if (readRunFile(record.gitDir, 'HEAD')?.trim() !== `ref: ${ref}`)
    throw new Error('isolated Git: the run left its ticket branch');
  const tip = readRunRef(record, ref);
  if (!tip || !HASH.test(tip))
    throw new Error('isolated Git: the run ticket branch has no readable tip');
  return tip;
}

/** The parent's tip of a branch as the run sees it under `origin/`. */
function parentOrigin(
  record: RunClone,
  branch: string,
): { ref: string; tip: string } | undefined {
  for (const ref of [`refs/remotes/origin/${branch}`, `refs/heads/${branch}`]) {
    try {
      const tip = git(
        record.parentGitDir,
        `--git-dir=${record.parentGitDir}`,
        'rev-parse',
        '--verify',
        '--quiet',
        `${ref}^{commit}`,
      );
      return { ref, tip };
    } catch {
      // Try the next spelling.
    }
  }
  return undefined;
}

/** One ref of the run's clone, written as a plain file below pinned directories. */
function writeRunRef(record: RunClone, ref: string, tip: string): void {
  const dir = pinDir(record.gitDir, posix.dirname(ref), true);
  try {
    const fd = openSync(
      `/proc/self/fd/${dir}/${posix.basename(ref)}`,
      constants.O_WRONLY |
        constants.O_CREAT |
        constants.O_TRUNC |
        constants.O_NOFOLLOW,
      0o644,
    );
    try {
      writeFileSync(fd, `${tip}\n`);
    } finally {
      closeSync(fd);
    }
  } finally {
    closeSync(dir);
  }
}

/**
 * Give the run the parent's current `origin/<branch>` refs (default: its
 * target) and the objects of `commits`, which get no ref: objects as one new
 * pack, each ref as a plain file. Nothing here runs Git inside the run's directory.
 */
export function refreshRunTarget(
  record: RunClone,
  branches: readonly string[] = record.target ? [record.target] : [],
  commits: readonly string[] = [],
): void {
  const tips = branches.flatMap((branch) => {
    git(record.parentGitDir, 'check-ref-format', `refs/heads/${branch}`);
    const origin = parentOrigin(record, branch);
    return origin ? [{ branch, ...origin }] : [];
  });
  if (commits.some((commit) => !HASH.test(commit)))
    throw new Error('isolated Git: hand-off requires full commit hashes');
  const wanted = [...tips.map(({ tip }) => tip), ...commits];
  if (wanted.length === 0) return;
  // pack-objects renames its pack from the parent's objects dir; /tmp may be another filesystem (EXDEV).
  const scratch = mkdtempSync(join(record.parentGitDir, 'bb-target-refresh-'));
  try {
    execFileSync(
      'git',
      [
        `--git-dir=${record.parentGitDir}`,
        'pack-objects',
        '--quiet',
        '--revs',
        join(scratch, 'pack'),
      ],
      {
        input: `${wanted.join('\n')}\n^${record.expected}\n`,
        stdio: ['pipe', 'ignore', 'pipe'],
      },
    );
    const pack = pinDir(record.gitDir, 'objects/pack', true);
    try {
      for (const file of readdirSync(scratch)) {
        try {
          writeFileSync(
            `/proc/self/fd/${pack}/${file}`,
            readFileSync(join(scratch, file)),
            { flag: 'wx', mode: 0o444 },
          );
        } catch (err) {
          if ((err as NodeJS.ErrnoException).code !== 'EEXIST') throw err;
        }
      }
    } finally {
      closeSync(pack);
    }
    for (const { branch, tip } of tips)
      writeRunRef(record, `refs/remotes/origin/${branch}`, tip);
  } finally {
    rmSync(scratch, { recursive: true, force: true });
  }
}

/**
 * Bring a run's commit and its history into the parent's object store, through
 * clean metadata; no parent ref changes. `verify` runs in the scratch repository.
 */
function importCommit(
  record: RunClone,
  commit: string,
  verify?: (scratch: string) => void,
): void {
  const scratch = mkdtempSync(join(tmpdir(), 'bb-commit-transfer-'));
  try {
    git(
      scratch,
      'init',
      '--bare',
      '--template=',
      `--object-format=${commit.length === 64 ? 'sha256' : 'sha1'}`,
      '-q',
    );
    // History the parent already holds is read from there, never from the run.
    mkdirSync(join(scratch, 'objects/info'), { recursive: true });
    writeFileSync(
      join(scratch, 'objects/info/alternates'),
      `${join(record.parentGitDir, 'objects')}\n`,
    );
    copyObjects(join(record.gitDir, 'objects'), join(scratch, 'objects'));
    git(scratch, 'fsck', '--strict', '--no-reflogs', '--no-dangling', commit);
    if (git(scratch, 'cat-file', '-t', commit) !== 'commit')
      throw new Error('isolated Git: transfer requires a commit');
    rejectGitlinks(git(scratch, 'ls-tree', '-r', '-z', commit));
    verify?.(scratch);
    // Only scratch's clean config is read; the run's hooks/config never reach host Git.
    git(
      record.parentGitDir,
      `--git-dir=${record.parentGitDir}`,
      '-c',
      'protocol.file.allow=always',
      'fetch',
      '--no-tags',
      '--no-write-fetch-head',
      scratch,
      commit,
    );
  } finally {
    rmSync(scratch, { recursive: true, force: true });
  }
}

/**
 * Import the verified commit of another branch of the run, wherever its HEAD is,
 * and return it. No parent ref moves; the caller checks that the ticket owns the branch.
 */
export function importRunBranch(record: RunClone, branch: string): string {
  const tip = readRunRef(record, `refs/heads/${branch}`);
  if (tip === undefined)
    throw new Error(`isolated Git: the run has no branch '${branch}'`);
  if (!HASH.test(tip))
    throw new Error(
      `isolated Git: the run branch '${branch}' has no readable tip`,
    );
  importCommit(record, tip);
  return tip;
}

/** The run's tip does not continue the ticket branch, and no rewrite was allowed. */
export class RewrittenCommitsError extends Error {
  constructor({ branch, expected }: RunClone) {
    super(
      `isolated Git: the run's commits do not continue '${branch}' at ${expected}; after a rewrite (amend, rebase) call forge_push with force_with_lease: true, otherwise run git merge ${expected} first`,
    );
    this.name = 'RewrittenCommitsError';
  }
}

/** Allows a transfer to replace commits the ticket branch already has. */
export interface AllowRewrite {
  /** The remote commit the push will replace; refused unless the run knows it. Absent: no remote branch. */
  replaces?: string;
}

/**
 * Import verified objects through clean metadata and move the ticket branch in
 * the parent with compare-and-swap, fast-forward only unless `rewrite` is
 * given. Defaults to the run's branch tip.
 */
export function transferIsolatedCommit(
  record: RunClone,
  commit: string = runCloneTip(record),
  rewrite?: AllowRewrite,
): string {
  if (!HASH.test(commit))
    throw new Error('isolated Git: transfer requires a full commit hash');
  const { branch, expected } = record;
  if (!rewrite && commit === expected) return commit;
  const parent = (...args: string[]) =>
    git(record.parentGitDir, `--git-dir=${record.parentGitDir}`, ...args);
  const isAncestor = (run: typeof parent, a: string, b: string) => {
    try {
      run('merge-base', '--is-ancestor', a, b);
      return true;
    } catch {
      return false; // Not an ancestor, or not in this repository.
    }
  };
  const current = rewrite && parent('rev-parse', `refs/heads/${branch}`);
  if (current && current !== expected && current !== commit)
    throw new Error(
      `isolated Git: '${branch}' moved to ${current} since the run last synced at ${expected}; nothing changed`,
    );
  const replaces = rewrite?.replaces;
  const known = !replaces || isAncestor(parent, replaces, expected);
  const unknown = () =>
    new Error(
      `isolated Git: the remote '${branch}' is at ${replaces}, which the run does not have; merge or rebase onto it first, so no one's commits are lost`,
    );
  // A run still at a tip the host moved its branch past (forge_update_branch) has nothing to bring.
  if (isAncestor(parent, commit, expected)) {
    if (!known) throw unknown();
    return expected;
  }
  importCommit(record, commit, (scratch) => {
    const inScratch = (...args: string[]) => git(scratch, ...args);
    if (!known && !isAncestor(inScratch, replaces, commit)) throw unknown();
    if (!rewrite && !isAncestor(inScratch, expected, commit))
      throw new RewrittenCommitsError(record);
  });
  // A crash before the record was saved leaves the branch at the tip already.
  if (current !== commit)
    parent('update-ref', `refs/heads/${branch}`, commit, expected);
  refreshRunCloneIndex(record);
  return commit;
}

/** Move the ticket branch back from `commit` to where the run last synced: its push failed. */
export function undoTransfer(record: RunClone, commit: string): void {
  git(
    record.parentGitDir,
    `--git-dir=${record.parentGitDir}`,
    'update-ref',
    `refs/heads/${record.branch}`,
    record.expected,
    commit,
  );
  refreshRunCloneIndex(record);
}

/** HEAD's and every branch's commit in the run's Git directory, HEAD first, read as plain files. */
function runTips(record: RunClone): string[] {
  const refs = new Map<string, string>();
  for (const line of readRunFile(record.gitDir, 'packed-refs')?.split('\n') ??
    []) {
    const [tip = '', ref = ''] = line.split(' ');
    if (ref.startsWith('refs/heads/')) refs.set(ref, tip);
  }
  const walk = (dir: string) => {
    let fd: number;
    try {
      fd = pinDir(record.gitDir, dir);
    } catch (err) {
      if ((err as NodeJS.ErrnoException).code === 'ENOENT') return;
      throw err;
    }
    let entries: Dirent[];
    try {
      entries = readdirSync(`/proc/self/fd/${fd}`, { withFileTypes: true });
    } finally {
      closeSync(fd);
    }
    for (const entry of entries) {
      const ref = `${dir}/${entry.name}`;
      if (entry.isDirectory()) walk(ref);
      // A leftover lock is no branch; Git allows none of that name.
      else if (!ref.endsWith('.lock'))
        refs.set(ref, readRunFile(record.gitDir, ref)?.trim() ?? '');
    }
  };
  walk('refs/heads');
  const head = readRunFile(record.gitDir, 'HEAD')?.trim() ?? '';
  const branch = head.replace(/^ref: /, '');
  const current = branch === head ? head : refs.get(branch);
  // A branch without a commit yet has nothing to keep.
  const tips = [...(current === undefined ? [] : [current]), ...refs.values()];
  const bad = tips.find((tip) => !HASH.test(tip));
  if (bad !== undefined)
    throw new Error('isolated Git: a run branch has no readable tip');
  return [...new Set(tips)];
}

/**
 * Keep the run clone's commits that are on no remote as local branches
 * `backup/<identifier>-run` (`-2`, `-3`, … for further tips) of the parent; an
 * existing branch is never moved. Returns the branches it made. Throws when a
 * commit cannot be kept: the clone must then stay.
 */
export function backupRunClone(record: RunClone, identifier: string): string[] {
  if (!existsSync(record.gitDir)) return [];
  const parent = (...args: string[]) =>
    git(record.parentGitDir, `--git-dir=${record.parentGitDir}`, ...args);
  const ok = (...args: string[]) => {
    try {
      parent(...args);
      return true;
    } catch {
      return false;
    }
  };
  const made: string[] = [];
  for (const tip of runTips(record)) {
    if (!ok('cat-file', '-e', `${tip}^{commit}`)) importCommit(record, tip);
    // `sandbox-<name>` is a sandbox's own Git daemon, gone with the sandbox.
    const local = parent(
      'rev-list',
      '--max-count=1',
      tip,
      '--not',
      '--exclude=sandbox-*',
      '--remotes',
    );
    if (!local) continue;
    for (let n = 1; ; n++) {
      const branch = `backup/${identifier}-run${n > 1 ? `-${n}` : ''}`;
      const ref = `refs/heads/${branch}`;
      if (!ok('rev-parse', '--verify', '--quiet', ref)) {
        // The empty old value refuses a branch made in between.
        parent('update-ref', ref, tip, '');
        made.push(branch);
        break;
      }
      if (ok('merge-base', '--is-ancestor', tip, ref)) break;
    }
  }
  return made;
}
