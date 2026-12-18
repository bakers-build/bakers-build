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

/** The run's protected roots; none for a VM-only project's run. */
function protectedRoots(record: RunClone): string[] {
  return record.unprotected
    ? []
    : normalizeProtectedPaths(record.protectedPaths ?? []);
}

/** Those of `paths` that are, or lie below, a protected path of the run. */
export function protectedAmong(
  record: RunClone,
  paths: readonly string[],
): string[] {
  const roots = protectedRoots(record);
  return paths.filter((path) =>
    roots.some((root) => path === root || path.startsWith(`${root}/`)),
  );
}

/** Protected paths whose content, mode or presence differs between two commits. */
function protectedDiff(
  run: (...args: string[]) => string,
  record: RunClone,
  from: string,
  to: string,
): string[] {
  const roots = protectedRoots(record);
  // An empty pathspec would match every path.
  if (roots.length === 0) return [];
  return run(
    'diff-tree',
    '-r',
    '--name-only',
    '-z',
    '--no-renames',
    from,
    to,
    '--',
    ...roots.map((path) => `:(literal)${path}`),
  )
    .split('\0')
    .filter(Boolean);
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
  );
}

/**
 * The newest commit on the main line of the host's `origin/<target>` that
 * `commit` newly brings in; `undefined` when it brings none. Only that one: a
 * branch the target merged, or an older target commit, may hold an older
 * protected version the run must not restore.
 */
function mergedTarget(
  record: RunClone,
  scratch: string,
  commit: string,
): string | undefined {
  const origin = record.target && parentOrigin(record, record.target);
  // The host's remote-tracking ref only: never the run's, never a local branch.
  if (!origin || !origin.ref.startsWith('refs/remotes/')) return undefined;
  // Full listings, no `^` exclusion: that walk trusts commit dates, which a run can forge.
  const history = (...args: string[]) =>
    git(scratch, 'rev-list', ...args).split('\n');
  try {
    const contained = new Set(history(commit));
    const merged = history('--first-parent', origin.tip).find((sha) =>
      contained.has(sha),
    );
    return merged && !history(record.expected).includes(merged)
      ? merged
      : undefined;
  } catch {
    // Unreadable history: the old tip alone counts.
    return undefined;
  }
}

/**
 * Git's own merge of two commits: its tree, and the paths it could not merge,
 * which that tree holds with conflict markers.
 */
function mergeTrees(scratch: string, ours: string, theirs: string) {
  let out: string;
  try {
    out = git(
      scratch,
      'merge-tree',
      '--write-tree',
      '--name-only',
      '--no-messages',
      '--allow-unrelated-histories',
      '-z',
      ours,
      theirs,
    );
  } catch (err) {
    const { status, stdout } = err as { status?: number; stdout?: string };
    if (status !== 1) throw err; // 1 reports conflicts.
    out = String(stdout);
  }
  const [tree = '', ...conflicts] = out.split('\0').filter(Boolean);
  return { tree, conflicts };
}

/**
 * Those of `changed`, protected paths `commit` changes against the old tip, that
 * merging `target` does not explain. Each path is judged by whether the ticket
 * branch changed it since the merge base, because Git's rename guesses move files
 * to other names: if not, only the target's version counts, unless the path
 * conflicts; if so, only Git's clean merge of a path the target still has, which
 * must be the target's version where the old tip has no such path. Several merge
 * bases count as their merge, like in Git; a path that conflicts there counts as
 * changed.
 */
function unexplainedByMerge(
  record: RunClone,
  scratch: string,
  commit: string,
  target: string,
  changed: string[],
): string[] {
  const diff = (from: string, to: string) =>
    protectedDiff((...args) => git(scratch, ...args), record, from, to);
  let bases: string[];
  try {
    bases = git(scratch, 'merge-base', '--all', record.expected, target).split(
      '\n',
    );
  } catch {
    // No common history, so nothing to merge: the old tip alone counts.
    return changed;
  }
  const baseConflicts: string[] = [];
  const base = bases.reduce((ours, theirs) => {
    const { tree, conflicts } = mergeTrees(scratch, ours, theirs);
    baseConflicts.push(...conflicts);
    return git(
      scratch,
      '-c',
      'user.name=bakers',
      '-c',
      'user.email=bakers@localhost',
      'commit-tree',
      tree,
      '-p',
      ours,
      '-p',
      theirs,
      '-m',
      'merge base',
    );
  });
  const changedByTicket = new Set([
    ...diff(base, record.expected),
    ...baseConflicts,
  ]);
  const pathsIn = (tree: string) =>
    new Set(
      git(scratch, 'ls-tree', '-r', '-z', '--name-only', tree).split('\0'),
    );
  const inTarget = pathsIn(target);
  const inTip = pathsIn(record.expected);
  const offTarget = new Set(diff(target, commit));
  const merge = mergeTrees(scratch, record.expected, target);
  const offMerge = new Set(diff(merge.tree, commit));
  const conflict = protectedAmong(record, merge.conflicts).length > 0;
  return changed.filter((path) =>
    changedByTicket.has(path)
      ? conflict ||
        !inTarget.has(path) ||
        offMerge.has(path) ||
        // New here: a rename may have carried a ticket edit to it.
        (!inTip.has(path) && offTarget.has(path))
      : offTarget.has(path) || merge.conflicts.includes(path),
  );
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

/** The run's ticket branch tip, read as plain files: Git never runs under the run's config. */
export function runCloneTip(record: RunClone): string {
  const ref = `refs/heads/${record.branch}`;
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
    // A protected path must match the tip the run started from, or come from the
    // merge of the target: the target's version alone may undo a newer one.
    let changed = protectedDiff(
      (...args) => git(scratch, ...args),
      record,
      record.expected,
      commit,
    );
    const target = changed.length > 0 && mergedTarget(record, scratch, commit);
    if (target)
      changed = unexplainedByMerge(record, scratch, commit, target, changed);
    if (changed.length > 0)
      throw new Error(
        `isolated Git: commit ${commit} changes a protected path: ${changed.join(', ')}`,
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
