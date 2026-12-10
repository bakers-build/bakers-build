import { execFileSync } from 'node:child_process';
import {
  chmodSync,
  existsSync,
  mkdirSync,
  mkdtempSync,
  readdirSync,
  readFileSync,
  rmSync,
  statSync,
  symlinkSync,
  writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { afterEach, expect, it } from 'vitest';
import {
  type DispatchBlocked,
  isDispatchBlocked,
} from '../src/core/dispatch-blocked.js';
import {
  refreshRunTarget,
  transferIsolatedCommit,
} from '../src/core/isolated-git.js';
import {
  createRunClone,
  loadRunClone,
  registerRunCloneWorktree,
  removeRunClone,
  runCloneGitDir,
  saveRunClone,
} from '../src/core/run-clone.js';
import { commitLargeTree } from './fixtures/large-tree.js';

const roots: string[] = [];
afterEach(() =>
  roots.splice(0).forEach((root) => {
    rmSync(root, { recursive: true, force: true });
  }),
);
const git = (cwd: string, ...args: string[]) =>
  execFileSync('git', args, { cwd, encoding: 'utf8', stdio: 'pipe' }).trim();
const commit = (cwd: string, message: string) =>
  git(
    cwd,
    '-c',
    'user.name=test',
    '-c',
    'user.email=test@test',
    'commit',
    '-qm',
    message,
  );

/** A parent with `ticket` one commit ahead of the base and `origin/next` one commit beside it. */
function fixture() {
  const root = mkdtempSync(join(tmpdir(), 'bb-run-clone-'));
  roots.push(root);
  const parent = join(root, 'parent');
  mkdirSync(parent);
  git(parent, 'init', '-q', '-b', 'main');
  writeFileSync(join(parent, '.gitignore'), 'node_modules/\n');
  writeFileSync(join(parent, 'file'), 'base');
  git(parent, 'add', '.');
  commit(parent, 'base');
  git(parent, 'checkout', '-qb', 'target-work');
  writeFileSync(join(parent, 'target-only'), 'target');
  git(parent, 'add', '.');
  commit(parent, 'target');
  git(parent, 'update-ref', 'refs/remotes/origin/next', 'HEAD');
  git(parent, 'checkout', '-qb', 'ticket', 'main');
  mkdirSync(join(parent, 'dir'));
  writeFileSync(join(parent, 'dir/tracked'), 'ticket');
  git(parent, 'add', '.');
  commit(parent, 'ticket');
  git(parent, 'checkout', '-q', 'main');
  const workspace = join(root, 'workspace');
  const gitDir = join(root, 'storage/run.git');
  const create = (shared = false) =>
    createRunClone({
      parent,
      workspace,
      gitDir,
      branch: 'ticket',
      target: 'next',
      shared,
    });
  const run = (...args: string[]) =>
    git(workspace, `--git-dir=${gitDir}`, `--work-tree=${workspace}`, ...args);
  return { root, parent, workspace, gitDir, create, run };
}

it('clones the ticket branch with its Git directory outside the workspace, a host stub that names the branch, and the target as an unmerged ref', () => {
  const { parent, workspace, gitDir, create, run } = fixture();
  const record = create();

  expect(readdirSync(join(workspace, '.git')).sort()).toEqual([
    'HEAD',
    'config',
    'objects',
    'refs',
  ]);
  expect(readFileSync(join(workspace, 'dir/tracked'), 'utf8')).toBe('ticket');
  expect(run('symbolic-ref', 'HEAD')).toBe('refs/heads/ticket');
  expect(run('rev-parse', 'HEAD')).toBe(git(parent, 'rev-parse', 'ticket'));
  expect(record.expected).toBe(git(parent, 'rev-parse', 'ticket'));
  expect(run('rev-parse', 'origin/next')).toBe(
    git(parent, 'rev-parse', 'origin/next'),
  );
  // Nothing is merged: the target's file is absent and the tree is clean.
  expect(existsSync(join(workspace, 'target-only'))).toBe(false);
  expect(run('status', '--porcelain')).toBe('');
  expect(record).toMatchObject({ gitDir, workspace, branch: 'ticket' });
  // Host tools in the workspace see the ticket branch, not the parent checkout above.
  expect(git(workspace, 'branch', '--show-current')).toBe('ticket');
  expect(git(workspace, 'rev-parse', '--show-toplevel')).toBe(workspace);
});

it('copies objects into independent inodes without alternates by default', () => {
  const { gitDir, create } = fixture();
  create();
  expect(existsSync(join(gitDir, 'objects/info/alternates'))).toBe(false);
  const files = readdirSync(join(gitDir, 'objects'), {
    recursive: true,
    withFileTypes: true,
  }).filter((entry) => entry.isFile());
  expect(files.length).toBeGreaterThan(0);
  for (const entry of files)
    expect(statSync(join(entry.parentPath, entry.name)).nlink).toBe(1);
});

it('borrows the parent objects through alternates when shared', () => {
  const { parent, gitDir, create, run } = fixture();
  create(true);
  expect(
    readFileSync(join(gitDir, 'objects/info/alternates'), 'utf8').trim(),
  ).toBe(join(parent, '.git/objects'));
  expect(run('status', '--porcelain')).toBe('');
});

it('starts every run with a fresh Git directory: drops run refs, config and tracked changes, keeps untracked and ignored files', () => {
  const { root, workspace, gitDir, create, run } = fixture();
  create();
  run('update-ref', 'refs/heads/planted', 'HEAD');
  run('config', 'core.fsmonitor', `touch ${join(root, 'executed')}`);
  writeFileSync(join(workspace, 'file'), 'edited');
  writeFileSync(join(workspace, 'untracked'), 'left over');
  mkdirSync(join(workspace, 'node_modules'));
  writeFileSync(join(workspace, 'node_modules/kept'), 'installed');

  create();

  expect(run('for-each-ref', '--format=%(refname)', 'refs/heads')).toBe(
    'refs/heads/ticket',
  );
  expect(readFileSync(join(gitDir, 'config'), 'utf8')).not.toContain(
    'fsmonitor',
  );
  expect(readFileSync(join(workspace, 'file'), 'utf8')).toBe('base');
  expect(readFileSync(join(workspace, 'untracked'), 'utf8')).toBe('left over');
  expect(readFileSync(join(workspace, 'node_modules/kept'), 'utf8')).toBe(
    'installed',
  );
  expect(existsSync(join(root, 'executed'))).toBe(false);
});

it("stashes the previous run's uncommitted tracked changes on its own tip, with a patch copy", () => {
  const { parent, workspace, create, run } = fixture();
  create();
  writeFileSync(join(workspace, 'file'), 'edited');
  rmSync(join(workspace, 'dir/tracked'));
  // The branch moves between the runs: the stash must not revert that.
  git(parent, 'checkout', '-q', 'ticket');
  writeFileSync(join(parent, 'moved'), 'upstream');
  git(parent, 'add', 'moved');
  commit(parent, 'moved');
  git(parent, 'checkout', '-q', 'main');

  const record = create();

  expect(readFileSync(join(workspace, 'file'), 'utf8')).toBe('base');
  expect(record.stash?.paths).toEqual(['dir/tracked', 'file']);
  expect(run('stash', 'list')).toContain(
    'bakers: uncommitted work of the previous run',
  );
  expect(readFileSync(record.stash!.patch!, 'utf8')).toContain('+edited');
  run('stash', 'apply', '--quiet');
  expect(readFileSync(join(workspace, 'file'), 'utf8')).toBe('edited');
  expect(existsSync(join(workspace, 'dir/tracked'))).toBe(false);
  expect(readFileSync(join(workspace, 'moved'), 'utf8')).toBe('upstream');
});

// Root ignores the read-only directory that makes the first refresh fail.
it.skipIf(process.getuid?.() === 0)(
  'keeps every tracked change of the previous run in the stash when a retry follows a failed refresh',
  () => {
    const { workspace, create, run } = fixture();
    create();
    writeFileSync(join(workspace, 'file'), 'edited');
    writeFileSync(join(workspace, 'dir/tracked'), 'edited');
    chmodSync(join(workspace, 'dir'), 0o555);
    expect(() => create()).toThrow();
    chmodSync(join(workspace, 'dir'), 0o755);

    const record = create();

    expect(record.stash?.paths).toEqual(['dir/tracked', 'file']);
    run('stash', 'apply', '--quiet');
    expect(readFileSync(join(workspace, 'file'), 'utf8')).toBe('edited');
    expect(readFileSync(join(workspace, 'dir/tracked'), 'utf8')).toBe('edited');
  },
);

it('stashes on the previous tip when a retry follows a refresh whose copy failed after the branch moved', () => {
  const { parent, workspace, gitDir, create, run } = fixture();
  const old = create().expected;
  writeFileSync(join(workspace, 'file'), 'edited');
  git(parent, 'checkout', '-q', 'ticket');
  writeFileSync(join(parent, 'other'), 'upstream');
  git(parent, 'add', 'other');
  commit(parent, 'other');
  git(parent, 'checkout', '-q', 'main');
  writeFileSync(`${gitDir}.set-aside`, 'in the way');
  expect(() => create()).toThrow();
  rmSync(`${gitDir}.set-aside`);

  const record = create();

  expect(record.stash?.paths).toEqual(['file']);
  expect(run('rev-parse', 'stash@{0}^1')).toBe(old);
  expect(readFileSync(join(workspace, 'other'), 'utf8')).toBe('upstream');
});

it('sets aside an untracked file of the previous run where the moved tip now tracks a directory', () => {
  const { parent, workspace, create, run } = fixture();
  const old = create().expected;
  writeFileSync(join(workspace, 'foo'), 'run-untracked');
  writeFileSync(join(workspace, 'file'), 'edited');
  git(parent, 'checkout', '-q', 'ticket');
  mkdirSync(join(parent, 'foo'));
  writeFileSync(join(parent, 'foo/bar'), 'upstream');
  git(parent, 'add', 'foo');
  commit(parent, 'foo/bar');
  git(parent, 'checkout', '-q', 'main');

  const record = create();

  expect(readFileSync(join(workspace, 'foo/bar'), 'utf8')).toBe('upstream');
  expect(record.setAside?.paths).toEqual(['foo']);
  expect(readFileSync(join(record.setAside!.dir, 'files/foo'), 'utf8')).toBe(
    'run-untracked',
  );
  expect(record.stash?.paths).toEqual(['file']);
  expect(run('rev-parse', 'stash@{0}^1')).toBe(old);
});

it('sets aside an untracked file of the previous run that the moved tip now tracks', () => {
  const { parent, workspace, create } = fixture();
  create();
  writeFileSync(join(workspace, 'newfile'), 'run-untracked');
  git(parent, 'checkout', '-q', 'ticket');
  writeFileSync(join(parent, 'newfile'), 'upstream');
  git(parent, 'add', 'newfile');
  commit(parent, 'newfile');
  git(parent, 'checkout', '-q', 'main');

  const record = create();

  expect(readFileSync(join(workspace, 'newfile'), 'utf8')).toBe('upstream');
  expect(record.setAside?.paths).toEqual(['newfile']);
  expect(
    readFileSync(join(record.setAside!.dir, 'files/newfile'), 'utf8'),
  ).toBe('run-untracked');
});

it('stashes nothing when the previous run left no tracked change', () => {
  const { workspace, create, run } = fixture();
  create();
  writeFileSync(join(workspace, 'untracked'), 'kept');

  const record = create();

  expect(record.stash).toBeUndefined();
  expect(run('stash', 'list')).toBe('');
});

it("sets a previous run's uncommitted work aside when its tip cannot be transferred", () => {
  const { workspace, create, run } = fixture();
  create();
  mkdirSync(join(workspace, '.bakers'));
  writeFileSync(join(workspace, '.bakers/planted'), 'x');
  run('add', '-A');
  run('-c', 'user.name=t', '-c', 'user.email=t@t', 'commit', '-qm', 'planted');
  writeFileSync(join(workspace, 'file'), 'edited');

  const record = create();

  expect(record.stash).toBeUndefined();
  expect(readFileSync(join(record.setAside!.dir, 'files/file'), 'utf8')).toBe(
    'edited',
  );
});

it("holds a previous run's uncommitted work that cannot be set aside until the work tree is clean", async () => {
  const { workspace, gitDir, create, run } = fixture();
  create();
  mkdirSync(join(workspace, '.bakers'));
  writeFileSync(join(workspace, '.bakers/planted'), 'x');
  run('add', '-A');
  run('-c', 'user.name=t', '-c', 'user.email=t@t', 'commit', '-qm', 'planted');
  writeFileSync(join(workspace, 'file'), 'edited');
  writeFileSync(`${gitDir}.set-aside`, 'in the way');

  let error: unknown;
  try {
    create();
  } catch (err) {
    error = err;
  }

  expect(isDispatchBlocked(error)).toBe(true);
  expect(readFileSync(join(workspace, 'file'), 'utf8')).toBe('edited');
  const { recheck } = error as DispatchBlocked;
  expect(await recheck()).toBe(false);
  run('checkout', '--', 'file');
  rmSync(join(workspace, '.bakers'), { recursive: true });
  expect(await recheck()).toBe(true);
});

it('does not write through a symlink the previous run planted over a tracked directory', () => {
  const { root, workspace, create } = fixture();
  create();
  const outside = join(root, 'outside');
  mkdirSync(outside);
  rmSync(join(workspace, 'dir'), { recursive: true });
  symlinkSync(outside, join(workspace, 'dir'));
  rmSync(join(workspace, '.git'), { recursive: true });
  symlinkSync(outside, join(workspace, '.git'));

  create();

  expect(readdirSync(outside)).toEqual([]);
  expect(readFileSync(join(workspace, 'dir/tracked'), 'utf8')).toBe('ticket');
  expect(readdirSync(join(workspace, '.git')).sort()).toEqual([
    'HEAD',
    'config',
    'objects',
    'refs',
  ]);
});

it('refuses a branch the parent does not have', () => {
  const { parent, workspace, gitDir } = fixture();
  expect(() =>
    createRunClone({ parent, workspace, gitDir, branch: 'missing' }),
  ).toThrow();
});

it('stores the clone outside the workspace by default and finds it again by workspace path', () => {
  const { root, parent, workspace } = fixture();
  const env = { XDG_CACHE_HOME: join(root, 'cache') };
  expect(loadRunClone(workspace, env)).toBeUndefined();

  const record = createRunClone({ parent, workspace, branch: 'ticket', env });

  expect(record.gitDir).toBe(runCloneGitDir(workspace, env));
  expect(record.gitDir.startsWith(join(root, 'cache/bakers/run-git/'))).toBe(
    true,
  );
  expect(loadRunClone(workspace, env)).toEqual(record);
  saveRunClone({ ...record, expected: 'moved', protectedPaths: ['.ddev'] });
  expect(loadRunClone(workspace, env)).toMatchObject({
    expected: 'moved',
    protectedPaths: ['.ddev'],
  });
  removeRunClone(workspace, env);
  expect(loadRunClone(workspace, env)).toBeUndefined();
  expect(existsSync(record.gitDir)).toBe(false);
});

it('keeps the .git stub directory in place so mounts over it survive a refresh, and rewrites its content', () => {
  const { workspace, create } = fixture();
  create();
  const before = statSync(join(workspace, '.git')).ino;
  create();
  expect(statSync(join(workspace, '.git')).ino).toBe(before);
  writeFileSync(join(workspace, '.git/HEAD'), 'ref: refs/heads/planted\n');
  writeFileSync(join(workspace, '.git/config'), '[core]\n\tfsmonitor = x\n');
  mkdirSync(join(workspace, '.git/hooks'));
  create();
  expect(readFileSync(join(workspace, '.git/config'), 'utf8')).not.toContain(
    'fsmonitor',
  );
  expect(git(workspace, 'branch', '--show-current')).toBe('ticket');
  expect(readdirSync(join(workspace, '.git')).sort()).toEqual([
    'HEAD',
    'config',
    'objects',
    'refs',
  ]);
});

it('saves the previous run commits before starting fresh, and sets a refused Git directory aside', () => {
  const { parent, workspace, gitDir, create, run } = fixture();
  create();
  writeFileSync(join(workspace, 'file'), 'run work');
  run('-c', 'user.name=t', '-c', 'user.email=t@t', 'commit', '-qam', 'work');
  const tip = run('rev-parse', 'HEAD');

  const next = create();

  // The run ended without a transfer: its commits reach the branch first.
  expect(git(parent, 'rev-parse', 'ticket')).toBe(tip);
  expect(next.expected).toBe(tip);
  expect(existsSync(`${gitDir}.unsaved`)).toBe(false);

  mkdirSync(join(workspace, '.bakers'));
  writeFileSync(join(workspace, '.bakers/planted'), 'x');
  run('add', '-A');
  run('-c', 'user.name=t', '-c', 'user.email=t@t', 'commit', '-qm', 'planted');
  const refused = run('rev-parse', 'HEAD');

  create();

  expect(git(parent, 'rev-parse', 'ticket')).toBe(tip);
  expect(
    git(
      parent,
      `--git-dir=${gitDir}.unsaved`,
      'rev-parse',
      'refs/heads/ticket',
    ),
  ).toBe(refused);
});

/** Setup output and edits a dispatch did not make: two untracked, one modified, one deleted. */
function dirty(workspace: string) {
  mkdirSync(join(workspace, '.ddev'));
  writeFileSync(join(workspace, '.ddev/config.local.yaml'), 'ddev');
  mkdirSync(join(workspace, 'recipes'));
  writeFileSync(join(workspace, 'recipes/README.txt'), 'scaffold');
  writeFileSync(join(workspace, 'file'), 'edited');
  rmSync(join(workspace, 'dir/tracked'));
}
const DIRT = [
  '.ddev/config.local.yaml',
  'dir/tracked',
  'file',
  'recipes/README.txt',
];

it("carries a linked worktree's uncommitted work into the run clone", () => {
  const { parent, workspace, gitDir, create, run } = fixture();
  git(parent, 'worktree', 'add', '-q', workspace, 'ticket');
  dirty(workspace);

  create();

  expect(statSync(join(workspace, '.git')).isDirectory()).toBe(true);
  expect(readFileSync(join(workspace, '.ddev/config.local.yaml'), 'utf8')).toBe(
    'ddev',
  );
  expect(readFileSync(join(workspace, 'recipes/README.txt'), 'utf8')).toBe(
    'scaffold',
  );
  expect(readFileSync(join(workspace, 'file'), 'utf8')).toBe('edited');
  expect(existsSync(join(workspace, 'dir/tracked'))).toBe(false);
  expect(run('status', '--porcelain', '--untracked-files=all')).toBe(
    'D dir/tracked\n M file\n?? .ddev/config.local.yaml\n?? recipes/README.txt',
  );
  expect(readdirSync(`${gitDir}.set-aside`)).toEqual([]);
});

// Root ignores the read-only directory that makes the first refresh fail.
it.skipIf(process.getuid?.() === 0)(
  'gives a linked worktree its uncommitted work back when a retry follows a failed refresh',
  () => {
    const { parent, workspace, gitDir, create } = fixture();
    git(parent, 'worktree', 'add', '-q', workspace, 'ticket');
    dirty(workspace);
    // The reset cannot recreate dir/tracked: a site hardened the directory.
    chmodSync(join(workspace, 'dir'), 0o555);
    expect(() => create()).toThrow();
    chmodSync(join(workspace, 'dir'), 0o755);

    create();

    expect(readFileSync(join(workspace, 'file'), 'utf8')).toBe('edited');
    expect(
      readFileSync(join(workspace, '.ddev/config.local.yaml'), 'utf8'),
    ).toBe('ddev');
    expect(readFileSync(join(workspace, 'recipes/README.txt'), 'utf8')).toBe(
      'scaffold',
    );
    expect(existsSync(join(workspace, 'dir/tracked'))).toBe(false);
    expect(readdirSync(`${gitDir}.set-aside`)).toEqual([]);
    expect(existsSync(`${gitDir}.pending.json`)).toBe(false);
  },
);

it('refuses a submodule before it touches a linked worktree', () => {
  const { parent, workspace, gitDir, create } = fixture();
  git(parent, 'checkout', '-q', 'ticket');
  git(
    parent,
    'update-index',
    '--add',
    '--cacheinfo',
    `160000,${git(parent, 'rev-parse', 'HEAD')},sub`,
  );
  commit(parent, 'submodule');
  git(parent, 'checkout', '-q', 'main');
  git(parent, 'worktree', 'add', '-q', workspace, 'ticket');
  writeFileSync(join(workspace, 'file'), 'edited');

  expect(() => create()).toThrow('run clone: submodules are not supported');

  expect(statSync(join(workspace, '.git')).isFile()).toBe(true);
  expect(existsSync(`${gitDir}.pending.json`)).toBe(false);
  expect(readFileSync(join(workspace, 'file'), 'utf8')).toBe('edited');
});

it('holds a linked worktree whose uncommitted work cannot be set aside, names its files and keeps it untouched', async () => {
  const { parent, workspace, gitDir, create } = fixture();
  git(parent, 'worktree', 'add', '-q', workspace, 'ticket');
  dirty(workspace);
  mkdirSync(dirname(gitDir), { recursive: true });
  writeFileSync(`${gitDir}.set-aside`, 'in the way');

  let error: unknown;
  try {
    create();
  } catch (err) {
    error = err;
  }

  expect(isDispatchBlocked(error)).toBe(true);
  const message = (error as Error).message;
  expect(message).toContain(workspace);
  for (const path of DIRT) expect(message).toContain(path);
  expect(message).not.toContain('commit or remove it');
  expect(readFileSync(join(workspace, '.git'), 'utf8')).toMatch(/^gitdir: /);
  expect(readFileSync(join(workspace, 'file'), 'utf8')).toBe('edited');
  const { recheck } = error as DispatchBlocked;
  expect(await recheck()).toBe(false);
  git(workspace, 'checkout', '.');
  rmSync(join(workspace, '.ddev'), { recursive: true });
  rmSync(join(workspace, 'recipes'), { recursive: true });
  expect(await recheck()).toBe(true);
});

it('turns a clean linked worktree into a run clone and drops the parent worktree entry', () => {
  const { parent, workspace, create } = fixture();
  git(parent, 'worktree', 'add', '-q', workspace, 'ticket');
  mkdirSync(join(workspace, 'node_modules'));
  writeFileSync(join(workspace, 'node_modules/kept'), 'ignored');

  const record = create();

  expect(record.expected).toBe(git(parent, 'rev-parse', 'ticket'));
  expect(statSync(join(workspace, '.git')).isDirectory()).toBe(true);
  expect(existsSync(join(workspace, 'node_modules/kept'))).toBe(true);
  expect(git(parent, 'worktree', 'list', '--porcelain')).not.toContain(
    workspace,
  );
});

it('registers the run clone as a linked worktree of the parent on the ticket branch until it is removed', () => {
  const { root, parent, workspace } = fixture();
  const env = { XDG_CACHE_HOME: join(root, 'cache') };
  const list = () => git(parent, 'worktree', 'list', '--porcelain');

  registerRunCloneWorktree(
    createRunClone({ parent, workspace, branch: 'ticket', env }),
  );

  expect(list()).toContain(
    `worktree ${workspace}\nHEAD ${git(parent, 'rev-parse', 'ticket')}\nbranch refs/heads/ticket`,
  );
  git(parent, 'worktree', 'prune');
  expect(list()).toContain(`worktree ${workspace}`);
  // Host Git in the workspace sees the parent repository on the ticket branch.
  expect(git(workspace, 'rev-parse', '--abbrev-ref', 'HEAD')).toBe('ticket');
  // ...and a clean checkout, so a host commit there can't delete every file.
  expect(git(workspace, 'status', '--porcelain')).toBe('');

  removeRunClone(workspace, env);
  expect(list()).not.toContain(workspace);
});

it('runs no hook the run wrote when the host commits in a registered run clone', () => {
  const { root, parent, workspace } = fixture();
  const env = { XDG_CACHE_HOME: join(root, 'cache') };
  git(parent, 'config', 'core.hooksPath', '.husky');
  registerRunCloneWorktree(
    createRunClone({ parent, workspace, branch: 'ticket', env }),
  );
  const marker = join(root, 'hook-ran');
  mkdirSync(join(workspace, '.husky'));
  writeFileSync(
    join(workspace, '.husky/pre-commit'),
    `#!/bin/sh\ntouch ${marker}\n`,
    { mode: 0o755 },
  );

  writeFileSync(join(workspace, 'file'), 'host change');
  git(workspace, 'add', 'file');
  commit(workspace, 'host commit');

  expect(existsSync(marker)).toBe(false);
});

it('runs no filter or diff driver the run wrote when the host reads status and diff in a registered run clone', () => {
  const { root, parent, workspace, create } = fixture();
  const marker = join(root, 'driver-ran');
  for (const [key, value] of [
    ['filter.x.clean', './driver.sh'],
    ['filter.x.smudge', './driver.sh'],
    ['filter.x.process', './driver.sh'],
    ['filter.x.required', 'true'],
    ['diff.x.textconv', './driver.sh'],
    ['diff.y.command', './driver.sh'],
    ['diff.external', './driver.sh'],
    ['merge.x.driver', './driver.sh'],
  ])
    git(parent, 'config', key, value);
  registerRunCloneWorktree(create());
  writeFileSync(
    join(workspace, 'driver.sh'),
    `#!/bin/sh\ntouch ${marker}\ncat "$@"\n`,
    { mode: 0o755 },
  );
  for (const [attribute, file] of [
    ['filter=x', 'filtered'],
    ['diff=x', 'converted'],
    ['diff=y', 'external'],
  ]) {
    writeFileSync(join(workspace, file), 'run change');
    git(workspace, 'add', file);
    writeFileSync(join(workspace, file), 'second run change');
    writeFileSync(join(workspace, '.gitattributes'), `${file} ${attribute}\n`, {
      flag: 'a',
    });
  }
  writeFileSync(join(workspace, 'file'), 'run change');

  expect(git(workspace, 'status', '--porcelain')).toContain('M file');
  expect(git(workspace, 'diff', '--no-ext-diff')).toContain(
    '+second run change',
  );
  // Git has no pass-through value for an external diff: it fails closed.
  expect(() => git(workspace, 'diff')).toThrow(/external diff died/);
  git(workspace, 'checkout', '--', 'filtered');

  expect(existsSync(marker)).toBe(false);
  expect(git(workspace, 'config', 'merge.x.driver')).toBe('false');
  expect(git(parent, 'config', 'filter.x.clean')).toBe('./driver.sh');
});

it('keeps host Git clean in a registered run clone after the run transfers a commit', () => {
  const { root, parent, workspace } = fixture();
  const env = { XDG_CACHE_HOME: join(root, 'cache') };
  const record = createRunClone({ parent, workspace, branch: 'ticket', env });
  registerRunCloneWorktree(record);
  const run = (...args: string[]) =>
    git(
      workspace,
      '--git-dir',
      record.gitDir,
      '--work-tree',
      workspace,
      ...args,
    );
  writeFileSync(join(workspace, 'file'), 'changed by the run');
  writeFileSync(join(workspace, 'added'), 'new');
  run('add', '.');
  run(
    '-c',
    'user.name=test',
    '-c',
    'user.email=test@test',
    'commit',
    '-qm',
    'run',
  );

  transferIsolatedCommit(record);

  expect(git(parent, 'rev-parse', 'ticket')).toBe(run('rev-parse', 'HEAD'));
  expect(git(workspace, 'status', '--porcelain')).toBe('');
});

it('registers a run clone whose host index is locked', () => {
  const { root, parent, workspace } = fixture();
  const env = { XDG_CACHE_HOME: join(root, 'cache') };
  const record = createRunClone({ parent, workspace, branch: 'ticket', env });
  writeFileSync(join(workspace, '.git/index.lock'), '');

  registerRunCloneWorktree(record);

  expect(git(parent, 'worktree', 'list', '--porcelain')).toContain(
    `worktree ${workspace}`,
  );
});

it('clones a branch whose tree listing exceeds 1 MiB', () => {
  const { parent, create, run } = fixture();
  const large = commitLargeTree(parent, [], 'ticket');
  git(parent, 'update-ref', 'refs/heads/ticket', large);

  expect(create().expected).toBe(large);
  expect(run('rev-parse', 'HEAD')).toBe(large);
});

it('refuses a gitlink in a tree whose listing exceeds 1 MiB', () => {
  const { parent, create } = fixture();
  git(
    parent,
    'update-ref',
    'refs/heads/ticket',
    commitLargeTree(parent, [], 'ticket', true),
  );

  expect(() => create()).toThrow('run clone: submodules are not supported');
});

/** A sandbox's own clone of the ticket branch, as `sbx create --clone` serves it to the host. */
function sandboxOf(root: string, parent: string) {
  const sandbox = join(root, 'sandbox');
  git(root, 'clone', '-q', '-b', 'ticket', parent, sandbox);
  const work = (path: string) => {
    mkdirSync(join(sandbox, path, '..'), { recursive: true });
    writeFileSync(join(sandbox, path), 'inside');
    git(sandbox, 'add', '.');
    commit(sandbox, `inside ${path}`);
    return git(sandbox, 'rev-parse', 'HEAD');
  };
  return { sandbox, work };
}

it("takes the run's tip from its sandbox remote, so a commit made inside reaches the parent through the transfer", () => {
  const { root, parent, create } = fixture();
  const { sandbox, work } = sandboxOf(root, parent);
  const record = { ...create(), sandboxRemote: sandbox };
  saveRunClone(record);
  const tip = work('inside.txt');

  expect(transferIsolatedCommit(record)).toBe(tip);
  expect(git(parent, 'rev-parse', 'ticket')).toBe(tip);
});

it('refuses a sandbox commit that changes a protected path', () => {
  const { root, parent, create } = fixture();
  const { sandbox, work } = sandboxOf(root, parent);
  const record = { ...create(), sandboxRemote: sandbox };
  const before = git(parent, 'rev-parse', 'ticket');
  work('.bakers/planted.sh');

  expect(() => transferIsolatedCommit(record)).toThrow(/protected path/);
  expect(git(parent, 'rev-parse', 'ticket')).toBe(before);
});

it('pushes nothing into the sandbox: the sandbox fetches the target tip and the hand-off commit from its sync source, the parent', () => {
  const { root, parent, create } = fixture();
  const { sandbox } = sandboxOf(root, parent);
  // As with `sbx create --clone`, the clone inside keeps the parent's forge remote, unreachable from the sandbox.
  git(sandbox, 'remote', 'set-url', 'origin', join(root, 'forge-unreachable'));
  // Like the `--clone` Git daemon, the sandbox refuses every push.
  writeFileSync(
    join(sandbox, '.git/hooks/pre-receive'),
    '#!/bin/sh\nexit 1\n',
    {
      mode: 0o755,
    },
  );
  const record = {
    ...create(),
    sandboxRemote: sandbox,
    sandboxSyncRef: 'refs/bakers/sync/bb-test',
    syncSource: parent,
  };
  const target = git(parent, 'rev-parse', 'origin/next');

  const fetch = refreshRunTarget(record, ['next'], [target]);
  expect(fetch).toContain(`'--no-tags' '${parent}' `);

  expect(git(parent, 'rev-parse', 'refs/bakers/sync/bb-test')).toBe(target);
  execFileSync('sh', ['-c', fetch!], { cwd: sandbox, stdio: 'pipe' });
  expect(git(sandbox, 'rev-parse', 'refs/remotes/origin/next')).toBe(target);
  expect(git(sandbox, 'cat-file', '-t', target)).toBe('commit');
});

it('fetches from origin inside a sandbox whose runtime names no sync source', () => {
  const { root, parent, create } = fixture();
  const { sandbox } = sandboxOf(root, parent);
  const record = { ...create(), sandboxRemote: sandbox };

  expect(refreshRunTarget(record, ['next'])).toMatch(
    /^'git' 'fetch' '-q' '--no-tags' 'origin' /,
  );
});

it('asks for no sandbox fetch when the run has no sandbox', () => {
  const { create } = fixture();

  expect(refreshRunTarget(create(), ['next'])).toBeUndefined();
});
