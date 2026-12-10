import { execFileSync } from 'node:child_process';
import {
  closeSync,
  constants,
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
import { shellQuote } from './shell.js';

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

function normalizeProtectedPaths(paths: readonly string[]): string[] {
  return [
    ...new Set(
      ['.bakers', ...paths].map((path) => {
        if (
          !path ||
          path.startsWith('/') ||
          path.includes('\0') ||
          path.includes('\\') ||
          path.includes(':') ||
          path.split('/').includes('..')
        )
          throw new Error(`isolated Git: invalid protected path ${path}`);
        const normalized = posix.normalize(path).replace(/\/$/, '');
        if (normalized === '.')
          throw new Error(`isolated Git: invalid protected path ${path}`);
        return normalized;
      }),
    ),
  ];
}

/** Protected paths `to` changes against `from`, NUL-separated; empty when none. */
function protectedDiff(
  run: (...args: string[]) => string,
  record: RunClone,
  from: string,
  to: string,
): string {
  return run(
    'diff-tree',
    '-r',
    '--name-only',
    '-z',
    '--no-renames',
    from,
    to,
    '--',
    ...normalizeProtectedPaths(record.protectedPaths ?? []).map(
      (path) => `:(literal)${path}`,
    ),
  );
}

/** Protected paths `to` changes against `from`, both commits of the parent. */
export function changedProtectedPaths(
  record: RunClone,
  from: string,
  to: string,
): string[] {
  return protectedDiff(
    (...args) =>
      git(record.parentGitDir, `--git-dir=${record.parentGitDir}`, ...args),
    record,
    from,
    to,
  )
    .split('\0')
    .filter(Boolean);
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

/** Host Git toward a sandbox remote: its Git daemon or a local path, no transport that runs a command. */
const SANDBOX_GIT = [
  '-c',
  'protocol.allow=never',
  '-c',
  'protocol.git.allow=always',
  '-c',
  'protocol.file.allow=always',
];

/**
 * The command the run's sandbox runs to fetch the target tips and the hand-off
 * commit from the parent: the record's `syncSource`, else `origin`. Nothing is pushed: a sandbox's Git
 * daemon refuses pushes. The hand-off commit gets the record's sync ref in the
 * parent, so the parent advertises it. A run without a sandbox gets none.
 */
function sandboxFetch(
  record: RunClone,
  tips: readonly { branch: string; ref: string }[],
  commits: readonly string[],
): string | undefined {
  if (!record.sandboxRemote) return undefined;
  const sync = record.sandboxSyncRef;
  if (commits.length > 1 || (commits.length > 0 && !sync))
    throw new Error(
      'isolated Git: a sandbox takes one hand-off commit, through its sync ref',
    );
  if (sync && commits[0])
    git(
      record.parentGitDir,
      `--git-dir=${record.parentGitDir}`,
      'update-ref',
      sync,
      commits[0],
    );
  const refspecs = [
    ...tips.map(({ branch, ref }) => `+${ref}:refs/remotes/origin/${branch}`),
    ...(sync && commits[0] ? [`+${sync}:refs/bakers/sync/head`] : []),
  ];
  return [
    'git',
    'fetch',
    '-q',
    '--no-tags',
    record.syncSource ?? 'origin',
    ...refspecs,
  ]
    .map(shellQuote)
    .join(' ');
}

/**
 * The run's ticket branch tip, read as plain files: Git never runs under the
 * run's config. A sandbox's branch is fetched first into the host-only Git
 * directory; the transfer verifies its objects like any run's.
 */
export function runCloneTip(record: RunClone): string {
  const ref = `refs/heads/${record.branch}`;
  if (record.sandboxRemote)
    git(
      record.gitDir,
      `--git-dir=${record.gitDir}`,
      ...SANDBOX_GIT,
      'fetch',
      '--quiet',
      '--no-tags',
      '--no-write-fetch-head',
      '--update-head-ok',
      record.sandboxRemote,
      `+${ref}:${ref}`,
    );
  if (readRunFile(record.gitDir, 'HEAD')?.trim() !== `ref: ${ref}`)
    throw new Error('isolated Git: the run left its ticket branch');
  const tip =
    readRunFile(record.gitDir, ref)?.trim() ??
    readRunFile(record.gitDir, 'packed-refs')
      ?.split('\n')
      .find((line) => line.endsWith(` ${ref}`))
      ?.split(' ')[0];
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
 * Returns the fetch a sandbox run must run for the same refs (see {@link sandboxFetch}).
 */
export function refreshRunTarget(
  record: RunClone,
  branches: readonly string[] = record.target ? [record.target] : [],
  commits: readonly string[] = [],
): string | undefined {
  const tips = branches.flatMap((branch) => {
    git(record.parentGitDir, 'check-ref-format', `refs/heads/${branch}`);
    const origin = parentOrigin(record, branch);
    return origin ? [{ branch, ...origin }] : [];
  });
  if (commits.some((commit) => !HASH.test(commit)))
    throw new Error('isolated Git: hand-off requires full commit hashes');
  const wanted = [...tips.map(({ tip }) => tip), ...commits];
  if (wanted.length === 0) return undefined;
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
    return sandboxFetch(record, tips, commits);
  } finally {
    rmSync(scratch, { recursive: true, force: true });
  }
}

/**
 * Import verified objects through clean metadata and fast-forward the ticket
 * branch in the parent with compare-and-swap. Defaults to the run's branch tip.
 */
export function transferIsolatedCommit(
  record: RunClone,
  commit: string = runCloneTip(record),
): string {
  if (!HASH.test(commit))
    throw new Error('isolated Git: transfer requires a full commit hash');
  if (commit === record.expected) return commit;
  const parent = (...args: string[]) =>
    git(record.parentGitDir, `--git-dir=${record.parentGitDir}`, ...args);
  // A run still at a tip the host moved its branch past (forge_update_branch) has nothing to bring.
  try {
    parent('merge-base', '--is-ancestor', commit, record.expected);
    return record.expected;
  } catch {
    // Not an ancestor, or not in the parent yet: transfer it.
  }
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
    git(scratch, 'merge-base', '--is-ancestor', record.expected, commit);
    // Against the tip the run started from, so a merge of the target passes.
    if (
      protectedDiff(
        (...args) => git(scratch, ...args),
        record,
        record.expected,
        commit,
      )
    )
      throw new Error(
        `isolated Git: commit ${commit} changes a protected path`,
      );
    // Only scratch's clean config is read; the run's hooks/config never reach host Git.
    parent(
      '-c',
      'protocol.file.allow=always',
      'fetch',
      '--no-tags',
      '--no-write-fetch-head',
      scratch,
      commit,
    );
    parent(
      'update-ref',
      `refs/heads/${record.branch}`,
      commit,
      record.expected,
    );
    refreshRunCloneIndex(record);
    return commit;
  } finally {
    rmSync(scratch, { recursive: true, force: true });
  }
}
