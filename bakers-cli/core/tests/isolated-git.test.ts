import { execFileSync } from 'node:child_process';
import {
  chmodSync,
  existsSync,
  mkdirSync,
  mkdtempSync,
  readdirSync,
  readFileSync,
  rmSync,
  symlinkSync,
  writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { afterEach, expect, it } from 'vitest';
import {
  backupRunClone,
  importRunBranch,
  RewrittenCommitsError,
  refreshRunTarget,
  runCloneTip,
  transferIsolatedCommit,
  undoTransfer,
} from '../src/core/isolated-git.js';
import { createRunClone } from '../src/core/run-clone.js';
import { commitLargeTree } from './fixtures/large-tree.js';

const roots: string[] = [];
afterEach(() =>
  roots.splice(0).forEach((root) => {
    rmSync(root, { recursive: true, force: true });
  }),
);
const git = (cwd: string, ...args: string[]) =>
  execFileSync('git', args, { cwd, encoding: 'utf8', stdio: 'pipe' }).trim();
const ident = ['-c', 'user.name=test', '-c', 'user.email=test@test'];

/** Parent with `ticket`, a `sibling` branch and `origin/next` one commit ahead of the base. */
function fixture(shared = false) {
  const root = mkdtempSync(join(tmpdir(), 'bb-transfer-'));
  roots.push(root);
  const parent = join(root, 'parent');
  mkdirSync(join(parent, '.bakers'), { recursive: true });
  git(parent, 'init', '-q', '-b', 'main');
  writeFileSync(join(parent, 'file'), 'base');
  writeFileSync(join(parent, '.bakers/provision.sh'), 'trusted');
  git(parent, 'add', '.');
  git(parent, ...ident, 'commit', '-qm', 'base');
  git(parent, 'branch', 'ticket');
  git(parent, 'branch', 'sibling');
  writeFileSync(join(parent, 'target-only'), 'target');
  git(parent, 'add', '.');
  git(parent, ...ident, 'commit', '-qm', 'target');
  git(parent, 'update-ref', 'refs/remotes/origin/next', 'HEAD');
  git(parent, 'reset', '-q', '--hard', 'ticket');
  const workspace = join(root, 'workspace');
  const record = createRunClone({
    parent,
    workspace,
    gitDir: join(root, 'storage/run.git'),
    branch: 'ticket',
    target: 'next',
    shared,
  });
  const run = (...args: string[]) =>
    git(
      workspace,
      `--git-dir=${record.gitDir}`,
      `--work-tree=${workspace}`,
      ...args,
    );
  const commit = (path = 'file') => {
    mkdirSync(join(workspace, path, '..'), { recursive: true });
    writeFileSync(join(workspace, path), 'local');
    run('add', '-A');
    run(...ident, 'commit', '-qm', 'local');
    return run('rev-parse', 'HEAD');
  };
  const plantHostileConfig = () => {
    const touch = `touch ${join(root, 'executed')}`;
    writeFileSync(
      join(record.gitDir, 'config'),
      `[core]\nfsmonitor = ${touch}\nhooksPath = ${join(record.gitDir, 'hooks')}\n[uploadpack]\npackObjectsHook = ${touch}\n`,
    );
    mkdirSync(join(record.gitDir, 'hooks'), { recursive: true });
    for (const hook of ['reference-transaction', 'post-merge', 'pre-receive'])
      writeFileSync(
        join(record.gitDir, 'hooks', hook),
        `#!/bin/sh\n${touch}\n`,
        {
          mode: 0o755,
        },
      );
  };
  return { root, parent, workspace, record, run, commit, plantHostileConfig };
}

it.each([
  false,
  true,
])('fast-forwards only the ticket branch and never runs the run-owned config or hooks (shared=%s)', (shared) => {
  const { root, parent, record, run, commit, plantHostileConfig } =
    fixture(shared);
  const tip = commit();
  run('update-ref', 'refs/heads/sibling', tip);
  run('update-ref', 'refs/heads/unrelated', tip);
  const siblingBefore = git(parent, 'rev-parse', 'sibling');
  const config = readFileSync(join(parent, '.git/config'), 'utf8');
  plantHostileConfig();

  expect(runCloneTip(record)).toBe(tip);
  expect(transferIsolatedCommit(record)).toBe(tip);

  expect(git(parent, 'rev-parse', 'ticket')).toBe(tip);
  expect(git(parent, 'rev-parse', 'sibling')).toBe(siblingBefore);
  expect(
    git(parent, 'for-each-ref', '--format=%(refname)', 'refs/heads/unrelated'),
  ).toBe('');
  expect(readFileSync(join(parent, '.git/config'), 'utf8')).toBe(config);
  expect(existsSync(join(root, 'executed'))).toBe(false);
});

it('transfers a merge of the target that the run made', () => {
  const { parent, record, run, commit } = fixture();
  commit();
  run(...ident, 'merge', '-q', '--no-edit', 'origin/next');
  const tip = run('rev-parse', 'HEAD');

  transferIsolatedCommit(record, tip);

  expect(git(parent, 'rev-parse', 'ticket')).toBe(tip);
  expect(git(parent, 'show', 'ticket:target-only')).toBe('target');
});

it('returns the start tip and changes nothing when the run made no commit', () => {
  const { parent, record } = fixture();
  const refs = git(parent, 'show-ref');
  expect(transferIsolatedCommit(record)).toBe(record.expected);
  expect(git(parent, 'show-ref')).toBe(refs);
});

it('returns the recorded tip and changes nothing when the run tip is behind it', () => {
  const { parent, record } = fixture();
  const merged = git(
    parent,
    ...ident,
    'commit-tree',
    'origin/next^{tree}',
    '-p',
    record.expected,
    '-p',
    'origin/next',
    '-m',
    'merge',
  );
  git(parent, 'update-ref', 'refs/heads/ticket', merged);
  const refs = git(parent, 'show-ref');

  expect(transferIsolatedCommit({ ...record, expected: merged })).toBe(merged);

  expect(git(parent, 'show-ref')).toBe(refs);
});

it('rejects a destination that moved since the run started and keeps the local work', () => {
  const { parent, record, run, commit } = fixture();
  const tip = commit();
  const moved = git(
    parent,
    ...ident,
    'commit-tree',
    `${record.expected}^{tree}`,
    '-p',
    record.expected,
    '-m',
    'concurrent',
  );
  git(parent, 'update-ref', 'refs/heads/ticket', moved);
  const refs = git(parent, 'show-ref');

  expect(() => transferIsolatedCommit(record, tip)).toThrow();

  expect(git(parent, 'show-ref')).toBe(refs);
  expect(run('show', 'HEAD:file')).toBe('local');
});

it('rejects malformed, missing, non-commit and unrelated commits', () => {
  const { parent, record, run } = fixture();
  const refs = git(parent, 'show-ref');
  const blob = run('rev-parse', 'HEAD:file');
  const tree = run('rev-parse', 'HEAD^{tree}');
  const unrelated = run(...ident, 'commit-tree', tree, '-m', 'unrelated');
  for (const value of ['HEAD', '0'.repeat(40), blob, tree, unrelated]) {
    expect(() => transferIsolatedCommit(record, value)).toThrow();
    expect(git(parent, 'show-ref')).toBe(refs);
  }
});

it.each([
  '.bakers/provision.sh',
  '.ddev/config.yaml',
  '.github/workflows/checks.yml',
])('transfers a commit-tree commit that changes %s: no path is protected', (path) => {
  const { parent, record, run } = fixture();
  // Built without the read-only working tree, as a run could.
  const blob = execFileSync(
    'git',
    [`--git-dir=${record.gitDir}`, 'hash-object', '-w', '--stdin'],
    { input: 'planted', encoding: 'utf8' },
  ).trim();
  run('update-index', '--add', '--cacheinfo', `100644,${blob},${path}`);
  const planted = run(
    ...ident,
    'commit-tree',
    run('write-tree'),
    '-p',
    record.expected,
    '-m',
    'planted',
  );

  expect(transferIsolatedCommit(record, planted)).toBe(planted);
  expect(git(parent, 'rev-parse', 'ticket')).toBe(planted);
});

it('rejects a gitlink before changing the parent', () => {
  const { parent, record, run } = fixture();
  const refs = git(parent, 'show-ref');
  run(
    'update-index',
    '--add',
    '--cacheinfo',
    `160000,${record.expected},nested`,
  );
  const tip = run(
    ...ident,
    'commit-tree',
    run('write-tree'),
    '-p',
    record.expected,
    '-m',
    'submodule',
  );
  expect(() => transferIsolatedCommit(record, tip)).toThrow(/submodules/);
  expect(git(parent, 'show-ref')).toBe(refs);
});

it('transfers a commit whose tree listing exceeds 1 MiB', () => {
  const { parent, record } = fixture();
  const tip = commitLargeTree(
    record.workspace,
    [`--git-dir=${record.gitDir}`],
    'HEAD',
  );
  transferIsolatedCommit(record, tip);
  expect(git(parent, 'rev-parse', 'ticket')).toBe(tip);
});

it('rejects a gitlink in a tree whose listing exceeds 1 MiB', () => {
  const { parent, record } = fixture();
  const refs = git(parent, 'show-ref');
  const tip = commitLargeTree(
    record.workspace,
    [`--git-dir=${record.gitDir}`],
    'HEAD',
    true,
  );
  expect(() => transferIsolatedCommit(record, tip)).toThrow(/submodules/);
  expect(git(parent, 'show-ref')).toBe(refs);
});

it.each([
  'objects',
  'directory',
  'file',
])('rejects a symlinked %s in the run object store', (kind) => {
  const { root, parent, record, commit } = fixture();
  const tip = commit();
  const objects = join(record.gitDir, 'objects');
  const target =
    kind === 'objects'
      ? objects
      : kind === 'directory'
        ? join(objects, tip.slice(0, 2))
        : join(objects, tip.slice(0, 2), tip.slice(2));
  const outside = join(root, 'outside');
  if (kind === 'file') writeFileSync(outside, readFileSync(target));
  else mkdirSync(outside);
  rmSync(target, { recursive: true, force: true });
  symlinkSync(outside, target);
  const refs = git(parent, 'show-ref');
  expect(() => transferIsolatedCommit(record, tip)).toThrow();
  expect(git(parent, 'show-ref')).toBe(refs);
});

/** The run's commit, transferred, then replaced by an amended or rebased one. */
function rewrite(kind: 'amend' | 'rebase') {
  const f = fixture();
  const old = f.commit();
  transferIsolatedCommit(f.record);
  const record = { ...f.record, expected: old };
  if (kind === 'amend') f.run(...ident, 'commit', '-q', '--amend', '-m', 'new');
  else f.run(...ident, 'rebase', '-q', 'origin/next');
  return { ...f, record, old, tip: f.run('rev-parse', 'HEAD') };
}

it.each([
  'amend',
  'rebase',
] as const)('moves the ticket branch to rewritten commits only when a rewrite is allowed (%s)', (kind) => {
  const { parent, record, old, tip } = rewrite(kind);

  expect(() => transferIsolatedCommit(record)).toThrow(RewrittenCommitsError);
  expect(git(parent, 'rev-parse', 'ticket')).toBe(old);

  expect(transferIsolatedCommit(record, tip, { replaces: old })).toBe(tip);
  expect(git(parent, 'rev-parse', 'ticket')).toBe(tip);
  // A crash before the record was saved: the retry finds the branch moved already.
  expect(transferIsolatedCommit(record, tip, { replaces: old })).toBe(tip);

  undoTransfer(record, tip);
  expect(git(parent, 'rev-parse', 'ticket')).toBe(old);
});

it('checks rewritten commits like any other', () => {
  const { parent, workspace, record, run, tip } = rewrite('amend');
  const refs = git(parent, 'show-ref');
  const refused = (commit: string, why: RegExp, replaces = record.expected) => {
    expect(() => transferIsolatedCommit(record, commit, { replaces })).toThrow(
      why,
    );
    expect(git(parent, 'show-ref')).toBe(refs);
  };

  refused(
    tip,
    /merge or rebase onto it/,
    git(parent, 'rev-parse', 'origin/next'),
  );

  run(
    'update-index',
    '--add',
    '--cacheinfo',
    `160000,${record.expected},nested`,
  );
  const nested = run(
    ...ident,
    'commit-tree',
    run('write-tree'),
    '-p',
    `${tip}^`,
    '-m',
    'submodule',
  );
  refused(nested, /submodules/);
  run('reset', '-q', '--hard', tip);

  writeFileSync(join(workspace, 'file'), 'corrupt me');
  run(...ident, 'commit', '-qam', 'x', '--amend');
  const broken = run('rev-parse', 'HEAD');
  const blob = run('rev-parse', 'HEAD:file');
  rmSync(join(record.gitDir, 'objects', blob.slice(0, 2), blob.slice(2)));
  refused(broken, /fsck/);

  run('update-ref', 'HEAD', tip);
  git(parent, 'update-ref', 'refs/heads/ticket', 'sibling');
  expect(() =>
    transferIsolatedCommit(record, tip, { replaces: record.expected }),
  ).toThrow();
  expect(git(parent, 'rev-parse', 'ticket')).toBe(
    git(parent, 'rev-parse', 'sibling'),
  );
});

it('refuses a run tip read through a redirected HEAD or a symlinked ref', () => {
  const { root, record, commit } = fixture();
  const tip = commit();
  writeFileSync(join(record.gitDir, 'HEAD'), 'ref: refs/heads/sibling\n');
  expect(() => runCloneTip(record)).toThrow(/ticket branch/);
  writeFileSync(join(record.gitDir, 'HEAD'), 'ref: refs/heads/ticket\n');
  writeFileSync(join(root, 'outside'), `${tip}\n`);
  rmSync(join(record.gitDir, 'refs/heads/ticket'));
  symlinkSync(join(root, 'outside'), join(record.gitDir, 'refs/heads/ticket'));
  expect(() => runCloneTip(record)).toThrow();
});

it.each([
  'loose',
  'packed',
])('imports a second branch of the run from a %s ref, moving no parent ref and running no run-owned config or hooks', (kind) => {
  const { root, parent, record, run, commit, plantHostileConfig } = fixture();
  run('checkout', '-q', '-b', 'ticket-fix', 'origin/next');
  const tip = commit('fix');
  if (kind === 'packed') run('pack-refs', '--all');
  const refs = git(parent, 'show-ref');
  plantHostileConfig();

  expect(importRunBranch(record, 'ticket-fix')).toBe(tip);

  expect(git(parent, 'show', `${tip}:fix`)).toBe('local');
  expect(git(parent, 'show-ref')).toBe(refs);
  expect(existsSync(join(root, 'executed'))).toBe(false);
});

it('refuses to import a branch the run does not have, naming it', () => {
  const { record } = fixture();
  expect(() => importRunBranch(record, 'ticket-fix')).toThrow(
    "the run has no branch 'ticket-fix'",
  );
});

it.each([
  'symlinked ref',
  'unreadable ref',
  'symlinked object',
  'corrupt object',
  'non-commit',
  'submodule',
])('refuses to import a run branch with a %s and changes no parent ref', (kind) => {
  const { root, parent, record, run, commit } = fixture();
  run('checkout', '-q', '-b', 'ticket-fix');
  const tip = commit('fix');
  const ref = join(record.gitDir, 'refs/heads/ticket-fix');
  const object = join(record.gitDir, 'objects', tip.slice(0, 2), tip.slice(2));
  const outside = join(root, 'outside');
  const refs = git(parent, 'show-ref');
  const error = {
    'symlinked ref': () => {
      writeFileSync(outside, `${tip}\n`);
      rmSync(ref);
      symlinkSync(outside, ref);
      return /ELOOP/;
    },
    'unreadable ref': () => {
      writeFileSync(ref, 'ref: refs/heads/ticket\n');
      return /no readable tip/;
    },
    'symlinked object': () => {
      writeFileSync(outside, readFileSync(object));
      rmSync(object);
      symlinkSync(outside, object);
      return /ELOOP/;
    },
    'corrupt object': () => {
      rmSync(object);
      writeFileSync(object, 'corrupt');
      return /fsck/;
    },
    'non-commit': () => {
      writeFileSync(ref, `${run('rev-parse', 'HEAD:fix')}\n`);
      return /requires a commit/;
    },
    submodule: () => {
      run('update-index', '--add', '--cacheinfo', `160000,${tip},nested`);
      run(...ident, 'commit', '-qm', 'submodule');
      return /submodules/;
    },
  }[kind]!();

  expect(() => importRunBranch(record, 'ticket-fix')).toThrow(error);

  expect(git(parent, 'show-ref')).toBe(refs);
});

it('refreshes the run target ref from the parent without running the run-owned config or hooks', () => {
  const { root, parent, record, run, plantHostileConfig } = fixture();
  writeFileSync(join(parent, 'newer'), 'newer');
  git(parent, 'checkout', '-q', '--detach', 'origin/next');
  git(parent, 'add', '.');
  git(parent, ...ident, 'commit', '-qm', 'newer target');
  const newer = git(parent, 'rev-parse', 'HEAD');
  git(parent, 'update-ref', 'refs/remotes/origin/next', newer);
  const ticket = run('rev-parse', 'refs/heads/ticket');
  plantHostileConfig();

  refreshRunTarget(record);

  rmSync(join(record.gitDir, 'config'));
  rmSync(join(record.gitDir, 'hooks'), { recursive: true });
  expect(run('rev-parse', 'origin/next')).toBe(newer);
  expect(run('show', 'origin/next:newer')).toBe('newer');
  expect(run('rev-parse', 'refs/heads/ticket')).toBe(ticket);
  expect(existsSync(join(root, 'executed'))).toBe(false);
});

it('hands the run an unreferenced merge commit with the target ref, without running the run-owned config or hooks', () => {
  const { root, parent, record, run, plantHostileConfig } = fixture();
  const merged = git(
    parent,
    ...ident,
    'commit-tree',
    'origin/next^{tree}',
    '-p',
    record.expected,
    '-p',
    'origin/next',
    '-m',
    'merge',
  );
  plantHostileConfig();

  refreshRunTarget(record, ['next'], [merged]);

  rmSync(join(record.gitDir, 'config'));
  rmSync(join(record.gitDir, 'hooks'), { recursive: true });
  expect(run('show', `${merged}:target-only`)).toBe('target');
  expect(run('rev-parse', 'origin/next')).toBe(
    git(parent, 'rev-parse', 'origin/next'),
  );
  expect(run('rev-parse', 'refs/heads/ticket')).toBe(record.expected);
  expect(existsSync(join(root, 'executed'))).toBe(false);
});

it('does not write the target ref through a symlinked refs directory', () => {
  const { root, parent, record } = fixture();
  git(parent, 'update-ref', 'refs/remotes/origin/next', 'refs/heads/main');
  const outside = join(root, 'outside');
  mkdirSync(outside);
  rmSync(join(record.gitDir, 'refs/remotes/origin'), { recursive: true });
  symlinkSync(outside, join(record.gitDir, 'refs/remotes/origin'));
  expect(() => refreshRunTarget(record)).toThrow();
  expect(existsSync(join(outside, 'next'))).toBe(false);
  expect(refreshScratches(record.parentGitDir)).toEqual([]);
});

const refreshScratches = (gitDir: string) =>
  readdirSync(gitDir).filter((name) => name.startsWith('bb-target-refresh-'));

// Git renames the pack beside its base name; a system temp dir on another filesystem fails with EXDEV.
it('refreshes the run target without using the system temp directory', () => {
  const { root, record, run } = fixture();
  const previous = process.env.TMPDIR;
  process.env.TMPDIR = join(root, 'no-such-dir');
  try {
    refreshRunTarget(record);
  } finally {
    if (previous === undefined) delete process.env.TMPDIR;
    else process.env.TMPDIR = previous;
  }
  expect(run('show', 'origin/next:target-only')).toBe('target');
  expect(refreshScratches(record.parentGitDir)).toEqual([]);
});

it('refuses a FIFO planted as an object or as the branch ref instead of waiting on it', () => {
  const { record, commit } = fixture();
  const tip = commit();
  mkdirSync(join(record.gitDir, 'objects/aa'), { recursive: true });
  execFileSync('mkfifo', [join(record.gitDir, 'objects/aa', 'b'.repeat(38))]);

  expect(() => transferIsolatedCommit(record, tip)).toThrow(
    /escaped its private store/,
  );

  const ref = join(record.gitDir, 'refs/heads/ticket');
  rmSync(ref);
  execFileSync('mkfifo', [ref]);
  expect(() => runCloneTip(record)).toThrow(/is not a file/);
});

const backups = (parent: string) =>
  git(
    parent,
    'for-each-ref',
    '--format=%(refname:short) %(objectname)',
    'refs/heads/backup',
  );

it('keeps the unpushed commits of the ticket branch, a second branch and a detached HEAD', () => {
  const { root, parent, record, run, commit, plantHostileConfig } = fixture();
  const ticket = commit();
  run('checkout', '-q', '-b', 'side/work', record.expected);
  const side = commit('side');
  run('pack-refs', '--all');
  run('checkout', '-q', '--detach', record.expected);
  const detached = commit('detached');
  plantHostileConfig();

  const kept = backupRunClone(record, 'BB-7');

  expect(kept).toEqual([
    'backup/BB-7-run',
    'backup/BB-7-run-2',
    'backup/BB-7-run-3',
  ]);
  expect(kept.map((branch) => git(parent, 'rev-parse', branch)).sort()).toEqual(
    [ticket, side, detached].sort(),
  );
  expect(git(parent, 'rev-parse', 'ticket')).toBe(record.expected);
  expect(existsSync(join(root, 'executed'))).toBe(false);
});

it('makes no backup branch when a remote has every commit', () => {
  const { parent, record, commit } = fixture();
  const tip = commit();
  transferIsolatedCommit(record, tip);
  git(parent, 'update-ref', 'refs/remotes/origin/ticket', tip);

  expect(backupRunClone(record, 'BB-7')).toEqual([]);
  expect(backups(parent)).toBe('');
});

it('does not count the Git daemon of a sandbox as a remote', () => {
  const { parent, record, commit } = fixture();
  const tip = commit();
  transferIsolatedCommit(record, tip);
  git(parent, 'update-ref', 'refs/remotes/sandbox-bb-1/ticket', tip);

  expect(backupRunClone(record, 'BB-7')).toEqual(['backup/BB-7-run']);
});

it('never moves an existing backup and adds none for a commit it already holds', () => {
  const { parent, record, commit } = fixture();
  const first = commit();
  expect(backupRunClone(record, 'BB-7')).toEqual(['backup/BB-7-run']);
  expect(backupRunClone(record, 'BB-7')).toEqual([]);
  const second = commit('more');
  expect(backupRunClone(record, 'BB-7')).toEqual(['backup/BB-7-run-2']);
  expect(backups(parent)).toBe(
    `backup/BB-7-run ${first}\nbackup/BB-7-run-2 ${second}`,
  );
});

it('has nothing to back up without a Git directory, and refuses an unreadable branch tip', () => {
  const { record } = fixture();
  symlinkSync('/etc/hostname', join(record.gitDir, 'refs/heads/planted'));
  expect(() => backupRunClone(record, 'BB-7')).toThrow();
  rmSync(record.gitDir, { recursive: true });
  expect(backupRunClone(record, 'BB-7')).toEqual([]);
});
