import { execFileSync } from 'node:child_process';
import {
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
import { join } from 'node:path';
import { afterEach, expect, it } from 'vitest';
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

it('starts every run fresh: drops run refs, config and uncommitted work, keeps ignored files', () => {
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
  expect(existsSync(join(workspace, 'untracked'))).toBe(false);
  expect(readFileSync(join(workspace, 'node_modules/kept'), 'utf8')).toBe(
    'installed',
  );
  expect(existsSync(join(root, 'executed'))).toBe(false);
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

it('refuses a linked worktree with uncommitted work and keeps it untouched', () => {
  const { parent, workspace, create } = fixture();
  git(parent, 'worktree', 'add', '-q', workspace, 'ticket');
  writeFileSync(join(workspace, 'new.txt'), 'uncommitted');

  expect(create).toThrow(/uncommitted work/);

  expect(readFileSync(join(workspace, 'new.txt'), 'utf8')).toBe('uncommitted');
  expect(readFileSync(join(workspace, '.git'), 'utf8')).toMatch(/^gitdir: /);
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

it('hands the target tip and the given commits to the sandbox as well', () => {
  const { root, parent, create } = fixture();
  const { sandbox } = sandboxOf(root, parent);
  const record = { ...create(), sandboxRemote: sandbox };
  const target = git(parent, 'rev-parse', 'origin/next');

  refreshRunTarget(record, ['next'], [target]);

  expect(git(sandbox, 'rev-parse', 'refs/remotes/origin/next')).toBe(target);
  expect(git(sandbox, 'rev-parse', `refs/bakers/sync/${target}`)).toBe(target);
  expect(git(sandbox, 'merge-base', '--is-ancestor', target, target)).toBe('');
});
