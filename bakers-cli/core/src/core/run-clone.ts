import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import {
  cpSync,
  existsSync,
  lstatSync,
  mkdirSync,
  readdirSync,
  readFileSync,
  renameSync,
  rmSync,
  writeFileSync,
} from 'node:fs';
import { homedir } from 'node:os';
import { basename, dirname, join, resolve } from 'node:path';
import { DispatchBlocked } from './dispatch-blocked.js';
import {
  refreshRunCloneIndex,
  runCloneTip,
  transferIsolatedCommit,
} from './isolated-git.js';
import { UI_REFRESH_FILE } from './ui-refresh.js';

/** Host-owned record of one isolated run's clone; never store it where the run can write. */
export interface RunClone {
  /**
   * The run's Git directory, outside the workspace; mounted as `.git` only
   * inside the run. On the host `<workspace>/.git` is a host-written stub
   * without objects that only names the ticket branch.
   */
  gitDir: string;
  workspace: string;
  /** The parent repository's common Git directory. */
  parentGitDir: string;
  branch: string;
  /** The ticket branch tip the run started from; the transfer's compare-and-swap base. */
  expected: string;
  target?: string;
  shared: boolean;
  /** The runtime alias that dispatched the run; a restarted runner places its commands by it. */
  runtime?: string;
  /** `false`: the run's files live in its sandbox, and the host copy in {@link workspace} is stale. */
  hostWorkspace?: boolean;
  /** The previous run's uncommitted changes to tracked files, stored as `stash@{0}` on its tip. */
  stash?: { paths: string[]; patch?: string };
  /** The previous run's uncommitted work copied aside: all of it when its tip could not be transferred, else its untracked files the new tip tracks. */
  setAside?: SetAside;
}

export interface RunCloneOptions {
  /** Any path inside the parent checkout. */
  parent: string;
  /** Stable per-ticket directory; refreshed in place. */
  workspace: string;
  /** Default: {@link runCloneGitDir}, in the conductor's cache. */
  gitDir?: string;
  env?: Env;
  branch: string;
  /** Start from this commit of `parent` instead of its `branch`, which then exists in the clone only; never shared. */
  commit?: string;
  /** Carried as `origin/<target>`; nothing is merged. */
  target?: string;
  /** Borrow the parent's objects through alternates instead of copying them. */
  shared?: boolean;
}

type Env = Record<string, string | undefined>;

/** Where a workspace's run Git directory lives: the conductor's cache, never the workspace. */
export function runCloneGitDir(workspace: string, env: Env = process.env) {
  const cache = env.XDG_CACHE_HOME || join(env.HOME || homedir(), '.cache');
  const key = createHash('sha256').update(resolve(workspace)).digest('hex');
  return join(cache, 'bakers/run-git', `${key.slice(0, 16)}.git`);
}

const recordOf = (gitDir: string) => `${gitDir}.json`;
/** Where a refresh builds the next clone, out of reach of a sandbox that still mounts the Git directory. */
const stagingOf = (gitDir: string) => `${gitDir}.next`;

export function saveRunClone(record: RunClone): void {
  writeFileSync(recordOf(record.gitDir), JSON.stringify(record), {
    mode: 0o600,
  });
}

/** The record of the workspace's current run clone; `undefined` for a linked worktree. */
export function loadRunClone(
  workspace: string,
  env: Env = process.env,
): RunClone | undefined {
  return loadRecord(runCloneGitDir(workspace, env));
}

function loadRecord(gitDir: string): RunClone | undefined {
  try {
    return JSON.parse(readFileSync(recordOf(gitDir), 'utf8'));
  } catch {
    return undefined;
  }
}

/** The parent's worktree entry for a run clone; named after its Git directory, so it never clashes. */
const adminOf = ({ parentGitDir, gitDir }: RunClone) =>
  join(parentGitDir, 'worktrees', `run-${basename(gitDir, '.git')}`);

/**
 * Register the run clone as a linked worktree of the parent on the host, so
 * herdr groups its workspace under the repository, with the branch tip as its
 * index. The run never sees this: its own Git directory is mounted over the
 * stub. Repeat after every {@link createRunClone}, which empties the stub.
 */
export function registerRunCloneWorktree(record: RunClone): void {
  const admin = adminOf(record);
  const stub = join(record.workspace, '.git');
  mkdirSync(admin, { recursive: true });
  writeFileSync(join(admin, 'HEAD'), `ref: refs/heads/${record.branch}\n`);
  writeFileSync(join(admin, 'commondir'), '../..\n');
  writeFileSync(join(admin, 'gitdir'), `${stub}\n`);
  writeFileSync(join(stub, 'commondir'), `${record.parentGitDir}\n`);
  writeFileSync(join(stub, 'gitdir'), `${stub}\n`);
  // The run writes this work tree: a parent `core.hooksPath` relative to it
  // (husky) must not make host Git there run the run's files.
  const extension = [
    '--git-dir',
    record.parentGitDir,
    'config',
    'extensions.worktreeConfig',
  ];
  if (tryGit(extension) !== 'true') git([...extension, 'true']);
  const override = join(stub, 'config.worktree');
  writeFileSync(
    override,
    '[core]\n\thooksPath = /dev/null\n\tfsmonitor = false\n',
  );
  // Likewise the parent's filter, diff and merge drivers: the run chooses
  // their paths through `.gitattributes`, and a plain status or diff runs them.
  const keys =
    tryGit([
      '--git-dir',
      record.parentGitDir,
      'config',
      '--local',
      '--includes',
      '--name-only',
      '--list',
      '-z',
    ]) ?? '';
  for (const key of new Set(keys.split('\0'))) {
    const value = driverOff(key);
    if (value !== undefined) git(['config', '--file', override, key, value]);
  }
  refreshRunCloneIndex(record);
}

/** The value that switches a command-valued driver key off; `undefined` for any other key. */
function driverOff(key: string): string | undefined {
  if (key === 'diff.external') return '';
  const [, section = '', name = ''] =
    /^(filter|diff|merge)\..+\.([^.]+)$/.exec(key) ?? [];
  const off: Record<string, Record<string, string>> = {
    filter: { clean: '', smudge: '', process: '', required: 'false' },
    diff: { textconv: 'cat', command: '' },
    merge: { driver: 'false' },
  };
  return off[section]?.[name];
}

export function removeRunClone(workspace: string, env: Env = process.env) {
  const gitDir = runCloneGitDir(workspace, env);
  const record = loadRecord(gitDir);
  if (record) rmSync(adminOf(record), { recursive: true, force: true });
  rmSync(gitDir, { recursive: true, force: true });
  rmSync(stagingOf(gitDir), { recursive: true, force: true });
  rmSync(recordOf(gitDir), { force: true });
}

const git = (args: string[], cwd?: string) =>
  execFileSync('git', args, {
    cwd,
    encoding: 'utf8',
    stdio: ['ignore', 'pipe', 'pipe'],
    // Node's 1 MiB default overflows on a large tree listing (ENOBUFS).
    maxBuffer: Infinity,
  }).trim();

const tryGit = (args: string[]) => {
  try {
    return git(args);
  } catch {
    return undefined;
  }
};

/** Uncommitted work copied out of a work tree; `paths` are its `git status` paths. */
export interface SetAside {
  dir: string;
  paths: string[];
}

/**
 * Copy every path `git status` lists (untracked, modified; a deleted one only
 * in `status.txt`) to `<gitDir>.set-aside/<stamp>/files/`, byte for byte.
 * `undefined` when the tree is clean. A failed copy is a {@link DispatchBlocked}
 * naming the work tree and its files, held until `recheck`.
 * shortcut: copies, O(size of the dirty files); move instead if large untracked trees show up.
 */
export function setAsideChanges(
  workspace: string,
  gitArgs: string[],
  gitDir: string,
  recheck: () => boolean,
  /** Only these paths; default every path `git status` lists. */
  only?: Set<string>,
): SetAside | undefined {
  const entries = execFileSync(
    'git',
    [
      ...gitArgs,
      'status',
      '--porcelain',
      '-z',
      '--untracked-files=all',
      '--no-renames',
    ],
    { cwd: workspace, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] },
  )
    .split('\0')
    .filter((entry) => entry && (!only || only.has(entry.slice(3))));
  if (!entries.length) return undefined;
  const paths = entries.map((entry) => entry.slice(3));
  const dir = join(`${gitDir}.set-aside`, stamp());
  try {
    mkdirSync(join(dir, 'files'), { recursive: true });
    writeFileSync(join(dir, 'status.txt'), `${entries.join('\n')}\n`);
    for (const path of paths)
      if (lstatSync(join(workspace, path), { throwIfNoEntry: false }))
        cpSync(join(workspace, path), join(dir, 'files', path), {
          recursive: true,
          verbatimSymlinks: true,
          preserveTimestamps: true,
        });
  } catch (err) {
    throw new DispatchBlocked(
      [
        `run clone: ${workspace} has uncommitted work that could not be set aside (${(err as Error).message})`,
        ...entries,
      ].join('\n'),
      recheck,
    );
  }
  return { dir, paths };
}

const stamp = () => new Date().toISOString().replace(/[:.]/g, '-');

const STASH_MESSAGE = 'bakers: uncommitted work of the previous run';

/**
 * Store the work tree's changes to tracked files as `stash@{0}` on `base`, in
 * the run's fresh Git directory `fresh` (never the previous run's), and copy them as a
 * patch to `<gitDir>.set-aside/<stamp>.patch`. `undefined` when nothing changed.
 */
function stashChanges(
  tree: (...args: string[]) => string,
  base: string,
  fresh: string,
  gitDir: string,
): RunClone['stash'] {
  tree('read-tree', base);
  tree('add', '--update');
  const paths = tree('diff-index', '--cached', '--name-only', '-z', base)
    .split('\0')
    .filter(Boolean);
  if (!paths.length) return undefined;
  const ident = ['-c', 'user.name=bakers', '-c', 'user.email=bakers@localhost'];
  const index = tree(
    ...ident,
    'commit-tree',
    `${base}^{tree}`,
    '-p',
    base,
    '-m',
    `index on ${base}`,
  );
  const work = tree(
    ...ident,
    'commit-tree',
    tree('write-tree'),
    '-p',
    base,
    '-p',
    index,
    '-m',
    STASH_MESSAGE,
  );
  tree(...ident, 'stash', 'store', '-m', STASH_MESSAGE, work);
  const patch = join(`${gitDir}.set-aside`, `${stamp()}.patch`);
  try {
    mkdirSync(dirname(patch), { recursive: true });
    writeFileSync(
      patch,
      execFileSync(
        'git',
        [
          '--git-dir',
          fresh,
          'diff',
          '--binary',
          '--no-ext-diff',
          '--no-textconv',
          base,
          work,
        ],
        {
          encoding: 'utf8',
          stdio: ['ignore', 'pipe', 'pipe'],
          maxBuffer: Infinity,
        },
      ),
    );
  } catch {
    // The stash still holds the work; only the safety copy is missing.
    return { paths };
  }
  return { paths, patch };
}

/** Move everything in `from` into `to`; both directories stay. */
function moveContents(from: string, to: string) {
  for (const entry of readdirSync(from))
    renameSync(join(from, entry), join(to, entry));
}

/** An untracked file or link where the tip has a directory above `path` (`foo` for `foo/bar`), else `path`. */
function blockingFile(workspace: string, path: string): string {
  const parts = path.split('/');
  for (let i = 1; i < parts.length; i++) {
    const prefix = parts.slice(0, i).join('/');
    const stat = lstatSync(join(workspace, prefix), { throwIfNoEntry: false });
    if (!stat) break;
    if (!stat.isDirectory()) return prefix;
  }
  return path;
}

/** Put set-aside work back at its own paths; a path deleted then is deleted again. */
function restoreChanges({ dir, paths }: SetAside, workspace: string) {
  for (const path of paths) {
    const copy = join(dir, 'files', path);
    if (lstatSync(copy, { throwIfNoEntry: false }))
      cpSync(copy, join(workspace, path), {
        recursive: true,
        force: true,
        verbatimSymlinks: true,
        preserveTimestamps: true,
      });
    else rmSync(join(workspace, path), { recursive: true, force: true });
  }
}

/**
 * A fresh clone of the ticket branch for one isolated run. The previous run's
 * Git directory is emptied and refilled, never replaced, so a sandbox's mount of
 * it survives, but no ref, config or hook the run wrote does; the workspace
 * resets tracked files and keeps untracked and ignored ones, and a linked
 * worktree's uncommitted work.
 */
export function createRunClone(options: RunCloneOptions): RunClone {
  const { workspace, branch, commit, target, shared = false } = options;
  const gitDir = options.gitDir ?? runCloneGitDir(workspace, options.env);
  const parentGitDir = git(
    ['rev-parse', '--path-format=absolute', '--git-common-dir'],
    options.parent,
  );
  const parent = (...args: string[]) =>
    git(['--git-dir', parentGitDir, ...args]);
  git(['check-ref-format', `refs/heads/${branch}`]);
  const tip = () =>
    commit === undefined
      ? parent('rev-parse', '--verify', `refs/heads/${branch}^{commit}`)
      : git(['rev-parse', '--verify', `${commit}^{commit}`], options.parent);
  // Git runs a submodule's own config; the host never checks one out for a run.
  // Refused before anything moves, so the work tree stays as it was; a
  // transferred commit cannot add one (its gitlinks are refused).
  if (
    parent('ls-tree', '-r', '-z', tip())
      .split('\0')
      .some((entry) => entry.startsWith('160000 '))
  )
    throw new Error('run clone: submodules are not supported');
  // A linked worktree from before isolation: the refresh below would delete
  // its uncommitted work, so it is set aside and put back after it, and the
  // parent would keep a stale worktree entry.
  const link = join(workspace, '.git');
  // An earlier attempt set the work aside and removed the link, then failed:
  // without this record a retry would no longer see a linked worktree.
  const pending = `${gitDir}.pending.json`;
  let setAside: SetAside | undefined = existsSync(pending)
    ? JSON.parse(readFileSync(pending, 'utf8'))
    : undefined;
  if (lstatSync(link, { throwIfNoEntry: false })?.isFile()) {
    const admin = readFileSync(link, 'utf8')
      .replace(/^gitdir: /, '')
      .trim();
    if (dirname(admin) !== join(parentGitDir, 'worktrees'))
      throw new Error(`run clone: ${workspace} belongs to another repository`);
    // The host made this work and `after_create` does not run again: carry it over.
    setAside = setAsideChanges(
      workspace,
      [],
      gitDir,
      () =>
        !lstatSync(link, { throwIfNoEntry: false })?.isFile() ||
        !git(['status', '--porcelain'], workspace),
    );
    if (setAside) {
      mkdirSync(dirname(pending), { recursive: true });
      writeFileSync(pending, JSON.stringify(setAside));
    }
    rmSync(admin, { recursive: true, force: true });
    rmSync(link);
  }
  // A run that ended without its transfer (a crash, a re-dispatch) still
  // holds commits: bring them over, or set its Git directory aside when the
  // transfer refuses them, so starting fresh never destroys work.
  const previous = loadRecord(gitDir);
  // The previous run's tip: its uncommitted changes are stashed on it below.
  let base: string | undefined;
  let unsaved = false;
  if (previous) {
    try {
      const tip = runCloneTip(previous);
      // Saved, so a retry after any failure below compares with the moved branch.
      saveRunClone({
        ...previous,
        expected: transferIsolatedCommit(previous, tip),
      });
      base = tip;
    } catch {
      unsaved = true;
    }
  }
  const expected = tip();

  // Host Git runs only in here: a sandbox that still runs can write `gitDir`, its config included.
  const fresh = stagingOf(gitDir);
  rmSync(fresh, { recursive: true, force: true });
  mkdirSync(gitDir, { recursive: true });
  const files = ['-c', 'init.defaultRefFormat=files'];
  if (commit === undefined)
    git([
      ...files,
      'clone',
      '--quiet',
      '--bare',
      '--template=',
      '--no-tags',
      '--single-branch',
      '--branch',
      branch,
      ...(shared ? ['--shared'] : ['--no-local', '--no-hardlinks']),
      parentGitDir,
      fresh,
    ]);
  else {
    // A clone starts from a ref, and the parent gets none for this.
    git([
      ...files,
      'init',
      '--quiet',
      '--bare',
      '--template=',
      `--initial-branch=${branch}`,
      `--object-format=${parent('rev-parse', '--show-object-format')}`,
      fresh,
    ]);
    git([
      '--git-dir',
      fresh,
      // The older protocol serves only what a ref points to.
      '-c',
      'protocol.version=2',
      'fetch',
      '--quiet',
      '--no-tags',
      '--no-write-fetch-head',
      '--update-shallow',
      parentGitDir,
      `${expected}:refs/heads/${branch}`,
    ]);
  }
  const run = (...args: string[]) => git(['--git-dir', fresh, ...args]);
  run('config', 'core.bare', 'false');
  const cloned = run('rev-parse', `refs/heads/${branch}`);
  // Stale host files are no work of the run: nothing to keep.
  const hostWork = previous !== undefined && previous.hostWorkspace !== false;
  const stashed =
    hostWork &&
    base &&
    tryGit(['--git-dir', fresh, 'cat-file', '-e', `${base}^{commit}`]) !==
      undefined
      ? base
      : undefined;
  // The conductor's reload signal is not the run's untracked work.
  mkdirSync(join(fresh, 'info'), { recursive: true });
  writeFileSync(join(fresh, 'info/exclude'), `/.bakers/${UI_REFRESH_FILE}\n`);
  run('config', 'remote.origin.fetch', '+refs/heads/*:refs/remotes/origin/*');
  // Fails locally at once: only the forge tools reach the forge. Without a URL, `git fetch` would exit 0.
  run('config', 'remote.origin.url', '/use-the-forge-tools');
  // Host tools read the real origin from the stub below.
  const url = tryGit([
    '--git-dir',
    parentGitDir,
    'config',
    '--get',
    'remote.origin.url',
  ]);
  if (target) {
    const source = [
      `refs/remotes/origin/${target}`,
      `refs/heads/${target}`,
    ].find((ref) =>
      tryGit([
        '--git-dir',
        parentGitDir,
        'rev-parse',
        '--verify',
        '--quiet',
        ref,
      ]),
    );
    if (source)
      run(
        'fetch',
        '--quiet',
        '--no-tags',
        '--no-write-fetch-head',
        parentGitDir,
        `+${source}:refs/remotes/origin/${target}`,
      );
  }

  mkdirSync(workspace, { recursive: true });
  // On the host `.git` is a stub the host writes: just enough for host tools
  // (herdr, `bakers ui --here`) to name the ticket branch instead of finding
  // the parent checkout above. The directory itself stays, because the run's
  // and the site containers' mounts sit on it; whatever is inside is replaced,
  // and rm removes a planted link itself, never its target.
  const stub = join(workspace, '.git');
  if (!lstatSync(stub, { throwIfNoEntry: false })?.isDirectory()) {
    rmSync(stub, { recursive: true, force: true });
    mkdirSync(stub);
  }
  for (const entry of readdirSync(stub))
    rmSync(join(stub, entry), { recursive: true, force: true });
  mkdirSync(join(stub, 'objects'));
  mkdirSync(join(stub, 'refs'));
  writeFileSync(join(stub, 'HEAD'), `ref: refs/heads/${branch}\n`);
  writeFileSync(
    join(stub, 'config'),
    `[core]\n\trepositoryformatversion = 0\n\tbare = false\n${url ? `[remote "origin"]\n\turl = ${url}\n` : ''}`,
  );
  const tree = (...args: string[]) =>
    git(['--git-dir', fresh, '--work-tree', workspace, ...args], workspace);
  // A run that ended without committing (cancel, crash) keeps its tracked changes as a stash.
  let stash: RunClone['stash'];
  let leftOver: SetAside | undefined;
  const gitArgs = ['--git-dir', fresh, '--work-tree', workspace];
  const clean = () =>
    !lstatSync(workspace, { throwIfNoEntry: false }) ||
    !tryGit([...gitArgs, '-C', workspace, 'status', '--porcelain'])?.trim();
  if (stashed) stash = stashChanges(tree, stashed, fresh, gitDir);
  else if (hostWork) {
    tree('read-tree', cloned);
    leftOver = setAsideChanges(workspace, gitArgs, gitDir, clean);
  }
  // Index first, so reset rewrites only tracked files; untracked and ignored ones stay.
  tree('read-tree', cloned);
  // Every file the reset rewrites, copied first: a reset that fails halfway
  // gets them back, and an untracked file the tip now tracks stays recoverable.
  const overwritten = stashed
    ? setAsideChanges(
        workspace,
        gitArgs,
        gitDir,
        clean,
        new Set(
          tree('diff', '--name-only', '--no-renames', '-z')
            .split('\0')
            .map((path) => blockingFile(workspace, path)),
        ),
      )
    : undefined;
  try {
    tree('reset', '--hard', '--quiet', cloned);
  } catch (err) {
    if (overwritten) {
      // Path by path: one the reset could not rewrite need not come back either.
      const failed = overwritten.paths.filter((path) => {
        try {
          restoreChanges({ ...overwritten, paths: [path] }, workspace);
          return false;
        } catch {
          return true;
        }
      });
      if (failed.length)
        throw new Error(
          `run clone: ${workspace} could not be refreshed; its overwritten files are kept in ${overwritten.dir} (${(err as Error).message})`,
        );
      rmSync(overwritten.dir, { recursive: true, force: true });
    }
    throw err;
  }
  if (overwritten && stashed) {
    const tracked = new Set(
      tree('ls-tree', '-r', '--name-only', '-z', stashed).split('\0'),
    );
    const paths = overwritten.paths.filter((path) => !tracked.has(path));
    if (paths.length) leftOver = { dir: overwritten.dir, paths };
    else rmSync(overwritten.dir, { recursive: true, force: true });
  }
  if (setAside) {
    try {
      restoreChanges(setAside, workspace);
    } catch (err) {
      throw new Error(
        `run clone: ${workspace} could not get its uncommitted work back; it is kept in ${setAside.dir} (${(err as Error).message})`,
      );
    }
    rmSync(setAside.dir, { recursive: true, force: true });
    rmSync(pending, { force: true });
  }
  // Moved out before anything is deleted: a live sandbox cannot plant links under the removal.
  const old = `${gitDir}.${unsaved ? 'unsaved' : 'old'}`;
  rmSync(old, { recursive: true, force: true });
  mkdirSync(old);
  moveContents(gitDir, old);
  moveContents(fresh, gitDir);
  rmSync(fresh, { recursive: true, force: true });
  if (!unsaved) rmSync(old, { recursive: true, force: true });
  const record: RunClone = {
    gitDir,
    workspace,
    parentGitDir,
    branch,
    expected,
    ...(target ? { target } : {}),
    shared,
    ...(stash && { stash }),
    ...(leftOver && { setAside: leftOver }),
  };
  saveRunClone(record);
  return record;
}
