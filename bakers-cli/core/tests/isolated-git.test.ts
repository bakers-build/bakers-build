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
  refreshRunTarget,
  runCloneTip,
  transferIsolatedCommit,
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
  const record = {
    ...createRunClone({
      parent,
      workspace,
      gitDir: join(root, 'storage/run.git'),
      branch: 'ticket',
      target: 'next',
      shared,
    }),
    protectedPaths: ['.bakers', '.ddev', '.github'],
  };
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

type Fixture = ReturnType<typeof fixture>;
const PROTECTED = '.bakers/provision.sh';
const lines = 'a\nb\nc\nd\ne\nf\ng\nh\n';

function writeFiles(dir: string, files: Record<string, string>) {
  for (const [path, text] of Object.entries(files)) {
    mkdirSync(dirname(join(dir, path)), { recursive: true });
    writeFileSync(join(dir, path), text);
  }
}

/** One more commit on the parent's `origin/next`, handed to the run like a fetch. */
function moveTarget(
  { parent, record }: Fixture,
  files: Record<string, string>,
  alter: () => void = () => {},
) {
  git(parent, 'checkout', '-q', '--detach', 'origin/next');
  writeFiles(parent, files);
  alter();
  git(parent, 'add', '-A');
  git(parent, ...ident, 'commit', '-qm', 'target moves');
  git(parent, 'update-ref', 'refs/remotes/origin/next', 'HEAD');
  refreshRunTarget(record);
  return git(parent, 'rev-parse', 'HEAD');
}

/** The run merges `ref`, resolves `file` and may change more inside the merge commit. */
function mergeInRun(
  { workspace, run }: Fixture,
  ref: string,
  alter: () => void = () => {},
) {
  try {
    run(
      ...ident,
      'merge',
      '-q',
      '--no-ff',
      '--no-commit',
      '--allow-unrelated-histories',
      ref,
    );
  } catch {
    // Stopped at the conflict the run resolves next.
  }
  writeFileSync(join(workspace, 'file'), 'resolved');
  alter();
  run('add', '-A');
  run(...ident, 'commit', '-qm', 'merge');
  // The commit and both parents: a merge that failed outright leaves one parent.
  expect(
    run('rev-list', '--parents', '-n', '1', 'HEAD').split(' '),
  ).toHaveLength(3);
  return run('rev-parse', 'HEAD');
}

/** The run merges `ref` and writes the version the branches forked from back. */
const mergeAndUndo = (f: Fixture, ref: string) =>
  mergeInRun(f, ref, () =>
    writeFileSync(join(f.workspace, PROTECTED), 'trusted'),
  );

/** A commit beside the target that forks at `from` and is dated after every other one. */
function sideCommit(
  { parent }: Fixture,
  from: string,
  files: Record<string, string> = { side: 'side' },
) {
  git(parent, 'checkout', '-q', '--detach', from);
  writeFiles(parent, files);
  git(parent, 'add', '-A');
  const date = `${Math.floor(Date.now() / 1000) + 3600} +0000`;
  execFileSync('git', [...ident, 'commit', '-qm', 'side'], {
    cwd: parent,
    env: { ...process.env, GIT_COMMITTER_DATE: date },
  });
  return git(parent, 'rev-parse', 'HEAD');
}

/** The parent's `origin/next` moves on by a merge commit that brings `side`. */
function mergeIntoTarget(
  { parent }: Fixture,
  side: string,
  ...options: string[]
) {
  git(parent, 'checkout', '-q', '--detach', 'origin/next');
  git(
    parent,
    ...ident,
    'merge',
    '-q',
    '--no-ff',
    '--no-edit',
    ...options,
    side,
  );
  git(parent, 'update-ref', 'refs/remotes/origin/next', 'HEAD');
}

/** The same fixture with a run that starts at `tip` of the parent. */
function startAt(f: Fixture, tip: string): Fixture {
  refreshRunTarget(f.record, ['next'], [tip]);
  git(f.parent, 'update-ref', 'refs/heads/ticket', tip);
  f.run('reset', '-q', '--hard', tip);
  return { ...f, record: { ...f.record, expected: tip } };
}

function expectRejected(
  { parent, record }: Fixture,
  tip: string,
  path = PROTECTED,
) {
  const refs = git(parent, 'show-ref');
  expect(() => transferIsolatedCommit(record, tip)).toThrow(
    `changes a protected path: ${path}`,
  );
  expect(git(parent, 'show-ref')).toBe(refs);
}

it("accepts a run's merge that brings the target's protected change and resolves an ordinary conflict", () => {
  const f = fixture();
  f.commit();
  moveTarget(f, { [PROTECTED]: 'newer', file: 'target' });
  const tip = mergeInRun(f, 'origin/next');

  expect(transferIsolatedCommit(f.record, tip)).toBe(tip);

  expect(git(f.parent, 'rev-parse', 'ticket')).toBe(tip);
  expect(git(f.parent, 'show', `ticket:${PROTECTED}`)).toBe('newer');
  expect(git(f.parent, 'show', 'ticket:file')).toBe('resolved');
});

it.each([
  ['content', (path: string) => writeFileSync(path, 'evil')],
  ['mode', (path: string) => chmodSync(path, 0o755)],
  ['presence', (path: string) => rmSync(path)],
])('rejects a merge commit that itself changes the %s of a protected path', (_, alter) => {
  const f = fixture();
  f.commit();
  moveTarget(f, { [PROTECTED]: 'newer', file: 'target' });

  expectRejected(
    f,
    mergeInRun(f, 'origin/next', () => alter(join(f.workspace, PROTECTED))),
  );
});

it('rejects an agent edit of a protected path beside a merge of the target', () => {
  const f = fixture();
  f.commit(PROTECTED);
  moveTarget(f, { file: 'target' });

  expectRejected(f, mergeInRun(f, 'origin/next'));
});

it("rejects protected changes of a merge parent the host's target does not contain", () => {
  const f = fixture();
  f.run('checkout', '-q', '-b', 'foreign');
  const foreign = f.commit(PROTECTED);
  f.run('checkout', '-q', 'ticket');
  // The run's own origin/next is no evidence.
  f.run('update-ref', 'refs/remotes/origin/next', foreign);

  expectRejected(f, mergeInRun(f, 'origin/next'));
});

it('rejects a plain commit that sets a protected path back to the version the branches forked from', () => {
  const f = fixture();
  const tip = f.commit(PROTECTED);
  // A maintainer's change on the ticket branch, which the run starts from.
  git(f.parent, 'fetch', '-q', f.record.gitDir, tip);
  git(f.parent, 'update-ref', 'refs/heads/ticket', tip);
  writeFileSync(join(f.workspace, PROTECTED), 'trusted');
  f.run('add', '-A');
  f.run(...ident, 'commit', '-qm', 'undo');

  expectRejected(
    { ...f, record: { ...f.record, expected: tip } },
    f.run('rev-parse', 'HEAD'),
  );
});

it('rejects an older protected version of the target kept beside a newer merged one', () => {
  const f = fixture();
  const older = moveTarget(f, { [PROTECTED]: 'older' });
  moveTarget(f, { [PROTECTED]: 'newest' });
  mergeInRun(f, older);

  expectRejected(
    f,
    mergeInRun(f, 'origin/next', () =>
      writeFileSync(join(f.workspace, PROTECTED), 'older'),
    ),
  );
});

it('rejects an older protected version restored through a side branch the target merged', () => {
  const f = fixture();
  const fork = f.record.expected;
  const started = startAt(f, moveTarget(f, { [PROTECTED]: 'newer' }));
  const side = sideCommit(f, fork);
  mergeIntoTarget(f, side);
  refreshRunTarget(started.record);

  expectRejected(started, mergeAndUndo(started, side));
});

it("accepts a run's merge of the target after the target merged the branch the ticket is built on", () => {
  const f = fixture();
  const built = sideCommit(f, f.record.expected);
  const started = startAt(f, built);
  moveTarget(started, { [PROTECTED]: 'newer', file: 'target' });
  const tip = mergeInRun(started, 'origin/next');
  mergeIntoTarget(f, built);

  expect(transferIsolatedCommit(started.record, tip)).toBe(tip);

  expect(git(f.parent, 'show', `ticket:${PROTECTED}`)).toBe('newer');
});

it("rejects a merge that undoes the ticket branch's own protected version", () => {
  const f = fixture();
  const own = sideCommit(f, f.record.expected, { [PROTECTED]: 'newer' });
  const started = startAt(f, own);

  expectRejected(started, mergeAndUndo(started, 'origin/next'));
});

it('rejects a merge that undoes a protected version the target merges later', () => {
  const f = fixture();
  const built = sideCommit(f, f.record.expected, { [PROTECTED]: 'newer' });
  const started = startAt(f, built);
  const tip = mergeAndUndo(started, 'origin/next');
  mergeIntoTarget(f, built);

  expectRejected(started, tip);
});

it('rejects a merge that undoes a protected version after the target moved onto a side branch', () => {
  const f = fixture();
  const side = sideCommit(f, f.record.expected);
  const started = startAt(f, moveTarget(f, { [PROTECTED]: 'newer' }));
  git(f.parent, 'checkout', '-q', '--detach', side);
  git(f.parent, ...ident, 'merge', '-q', '--no-edit', 'origin/next');
  git(f.parent, 'update-ref', 'refs/remotes/origin/next', 'HEAD');
  refreshRunTarget(started.record);

  expectRejected(started, mergeAndUndo(started, side));
});

it('accepts a protected file that both sides changed and Git merged cleanly', () => {
  const f = fixture();
  const text = (first: string, last: string) =>
    `${first}\n1\n2\n3\n4\n5\n${last}\n`;
  const fork = moveTarget(f, { [PROTECTED]: text('a', 'z') });
  const own = sideCommit(f, fork, { [PROTECTED]: text('A', 'z'), file: 'own' });
  const started = startAt(f, own);
  moveTarget(started, { [PROTECTED]: text('a', 'Z'), file: 'target' });
  const tip = mergeInRun(started, 'origin/next');

  expect(transferIsolatedCommit(started.record, tip)).toBe(tip);

  expect(git(f.parent, 'show', `ticket:${PROTECTED}`)).toBe(
    text('A', 'Z').trim(),
  );
});

it("rejects the target's version of a protected path that conflicts with the ticket branch", () => {
  const f = fixture();
  git(f.parent, 'checkout', '-q', '--detach', f.record.expected);
  git(f.parent, 'rm', '-q', PROTECTED);
  git(f.parent, ...ident, 'commit', '-qm', 'drop the script');
  const started = startAt(f, git(f.parent, 'rev-parse', 'HEAD'));
  moveTarget(started, { [PROTECTED]: 'newer' });

  expectRejected(started, mergeInRun(started, 'origin/next'));
});

it('rejects a ticket edit that a rename in the target would carry into a protected path', () => {
  const f = fixture();
  const fork = moveTarget(f, { tool: lines });
  const own = sideCommit(f, fork, { tool: `${lines}edited\n` });
  const started = startAt(f, own);
  moveTarget(started, {}, () => git(f.parent, 'mv', 'tool', '.bakers/tool'));

  expectRejected(started, mergeInRun(started, 'origin/next'), '.bakers/tool');
});

it("accepts the target's version of an ordinary file it moved into a protected path", () => {
  const f = fixture();
  const fork = moveTarget(f, { tool: lines });
  const own = sideCommit(f, fork, { tool: `${lines}edited\n` });
  const started = startAt(f, own);
  moveTarget(started, {}, () => git(f.parent, 'mv', 'tool', '.bakers/tool'));
  const tip = mergeInRun(started, 'origin/next', () =>
    writeFileSync(join(f.workspace, '.bakers/tool'), lines),
  );

  expect(transferIsolatedCommit(started.record, tip)).toBe(tip);

  expect(git(f.parent, 'show', 'ticket:.bakers/tool')).toBe(lines.trim());
});

it('rejects a ticket edit that a rename in the target would carry onto a former protected directory', () => {
  const f = fixture();
  const fork = moveTarget(f, { tool: lines, '.bakers/tool/x': 'x' });
  const own = sideCommit(f, fork, { tool: `${lines}edited\n` });
  const started = startAt(f, own);
  moveTarget(started, {}, () => {
    git(f.parent, 'rm', '-rq', '.bakers/tool');
    git(f.parent, 'mv', 'tool', '.bakers/tool');
  });
  const tip = mergeInRun(started, 'origin/next', () => {
    for (const path of ['tool', '.bakers/tool'])
      rmSync(join(f.workspace, path), { recursive: true, force: true });
    writeFileSync(join(f.workspace, '.bakers/tool'), `${lines}edited\n`);
  });

  expectRejected(started, tip, '.bakers/tool');
});

it.each([
  ['inside the protected path', '.bakers/b'],
  ['out of the protected path', 'b'],
])('rejects a merge that drops a protected file of the ticket branch when the target moved its directory %s', (_, to) => {
  const f = fixture();
  const fork = moveTarget(f, {
    '.bakers/a/1': `1\n${lines}`,
    '.bakers/a/2': `2\n${lines}`,
  });
  const started = startAt(f, sideCommit(f, fork, { '.bakers/a/new': 'guard' }));
  moveTarget(started, {}, () => git(f.parent, 'mv', '.bakers/a', to));
  const tip = mergeInRun(started, 'origin/next', () => {
    for (const dir of ['.bakers/a', to])
      rmSync(join(f.workspace, dir, 'new'), { force: true });
  });

  expectRejected(started, tip, '.bakers/a/new');
});

it('rejects a merge that drops a protected change of the ticket branch when the target replaced the file with a directory', () => {
  const f = fixture();
  const own = sideCommit(f, f.record.expected, { [PROTECTED]: 'newer' });
  const started = startAt(f, own);
  moveTarget(started, {}, () => {
    rmSync(join(f.parent, PROTECTED));
    writeFiles(f.parent, { [`${PROTECTED}/part`]: 'part' });
  });
  const tip = mergeInRun(started, 'origin/next', () => {
    // Git keeps the ticket's file beside the directory, as `<path>~<commit>`.
    rmSync(join(f.workspace, '.bakers'), { recursive: true });
    writeFiles(f.workspace, { [`${PROTECTED}/part`]: 'part' });
  });

  expectRejected(started, tip);
});

/**
 * A run on a ticket branch with two merge bases: the branch merged the target into
 * `built`, and the target merged `built` itself.
 */
function startCrossed(
  f: Fixture,
  built: string,
  ticket: Record<string, string>,
  ...options: string[]
): Fixture {
  git(f.parent, 'checkout', '-q', '--detach', built);
  git(
    f.parent,
    ...ident,
    'merge',
    '-q',
    '--no-edit',
    ...options,
    'origin/next',
  );
  const own = sideCommit(f, git(f.parent, 'rev-parse', 'HEAD'), ticket);
  mergeIntoTarget(f, built, ...options);
  const bases = git(f.parent, 'merge-base', '--all', own, 'origin/next');
  expect(bases.split('\n')).toHaveLength(2);
  return startAt(f, own);
}

it('rejects a ticket edit that a rename in the target would carry onto a protected path deleted since one of two merge bases', () => {
  const f = fixture();
  const fork = moveTarget(f, { tool: lines, '.bakers/tool': 'old' });
  const built = sideCommit(f, fork);
  moveTarget(f, {}, () => git(f.parent, 'rm', '-q', '.bakers/tool'));
  const started = startCrossed(f, built, { tool: `${lines}edited\n` });
  moveTarget(started, {}, () => git(f.parent, 'mv', 'tool', '.bakers/tool'));

  expectRejected(started, mergeInRun(started, 'origin/next'), '.bakers/tool');
});

it('accepts that the target deletes a protected file only another merged branch had changed', () => {
  const f = fixture();
  const built = sideCommit(f, f.record.expected, { [PROTECTED]: 'newer' });
  const started = startCrossed(f, built, { file: 'own' });
  moveTarget(started, { file: 'target' }, () =>
    git(f.parent, 'rm', '-q', PROTECTED),
  );
  const tip = mergeInRun(started, 'origin/next');

  expect(transferIsolatedCommit(started.record, tip)).toBe(tip);

  expect(git(f.parent, 'ls-tree', 'ticket', PROTECTED)).toBe('');
});

it("rejects the target's version of a protected file the ticket branch set back to one of two merge bases", () => {
  const f = fixture();
  const built = sideCommit(f, f.record.expected, { [PROTECTED]: 'newer' });
  const started = startCrossed(f, built, { [PROTECTED]: 'trusted' });
  moveTarget(started, { file: 'target' });

  expectRejected(
    started,
    mergeInRun(started, 'origin/next', () =>
      writeFileSync(join(f.workspace, PROTECTED), 'newer'),
    ),
  );
});

it('rejects a merge that drops what the ticket branch set back when the target renamed the protected file', () => {
  const f = fixture();
  const built = sideCommit(f, f.record.expected, { [PROTECTED]: 'newer' });
  const started = startCrossed(f, built, { [PROTECTED]: 'trusted' });
  moveTarget(started, {}, () => git(f.parent, 'mv', PROTECTED, '.bakers/new'));
  const tip = mergeInRun(started, 'origin/next', () => {
    rmSync(join(f.workspace, PROTECTED), { force: true });
    writeFileSync(join(f.workspace, '.bakers/new'), 'newer');
  });

  expectRejected(started, tip);
});

it('rejects the deletion of a protected file the ticket branch kept when two merge bases conflict over it', () => {
  const f = fixture();
  const built = sideCommit(f, f.record.expected, { [PROTECTED]: 'newer' });
  moveTarget(f, {}, () => git(f.parent, 'rm', '-q', PROTECTED));
  // Each side resolved the conflict with its own version.
  const started = startCrossed(f, built, { file: 'own' }, '-s', 'ours');
  moveTarget(started, { file: 'target' });
  const tip = mergeInRun(started, 'origin/next', () =>
    rmSync(join(f.workspace, PROTECTED), { force: true }),
  );

  expectRejected(started, tip);
});

it("rejects the target's new name for a protected file the ticket branch deleted", () => {
  const f = fixture();
  git(f.parent, 'checkout', '-q', '--detach', f.record.expected);
  git(f.parent, 'rm', '-q', PROTECTED);
  git(f.parent, ...ident, 'commit', '-qm', 'drop the script');
  const started = startAt(f, git(f.parent, 'rev-parse', 'HEAD'));
  moveTarget(started, {}, () => git(f.parent, 'mv', PROTECTED, '.bakers/new'));

  // Git reports a rename/delete conflict on the new name.
  expectRejected(started, mergeInRun(started, 'origin/next'), '.bakers/new');
});

it('rejects the file the target kept when two merge bases hold a protected path as file and as directory', () => {
  const f = fixture();
  const built = sideCommit(f, f.record.expected, { '.bakers/x/part': 'part' });
  moveTarget(f, { '.bakers/x': 'file' });
  // Each side resolved the conflict with its own version.
  const started = startCrossed(f, built, { file: 'own' }, '-s', 'ours');
  moveTarget(started, { file: 'target' });
  const tip = mergeInRun(started, 'origin/next', () => {
    rmSync(join(f.workspace, '.bakers'), { recursive: true });
    writeFiles(f.workspace, { [PROTECTED]: 'trusted', '.bakers/x': 'file' });
  });

  expectRejected(started, tip, '.bakers/x');
});

it('rejects a ticket edit that a directory rename in the target would carry into a protected path', () => {
  const f = fixture();
  const fork = moveTarget(f, { 's/1': `1\n${lines}`, 's/2': `2\n${lines}` });
  const built = sideCommit(f, fork, { 's/new': lines });
  moveTarget(f, {}, () => git(f.parent, 'mv', 's', '.bakers/s'));
  // Both branches merge the other one without Git moving `s/new` along.
  git(f.parent, 'config', 'merge.directoryRenames', 'false');
  const started = startCrossed(f, built, { 's/new': `${lines}edited\n` });
  moveTarget(started, {}, () => git(f.parent, 'mv', 's/new', '.bakers/s/new'));

  expectRejected(started, mergeInRun(started, 'origin/next'), '.bakers/s/new');
});

it('names the protected path when the target shares no history with the ticket branch', () => {
  const f = fixture();
  git(f.parent, 'checkout', '-q', '--orphan', 'unrelated-target');
  writeFiles(f.parent, { [PROTECTED]: 'newer' });
  git(f.parent, 'add', '-A');
  git(f.parent, ...ident, 'commit', '-qm', 'unrelated');
  git(f.parent, 'update-ref', 'refs/remotes/origin/next', 'HEAD');
  refreshRunTarget(f.record);
  const tip = mergeInRun(f, 'origin/next', () =>
    writeFileSync(join(f.workspace, PROTECTED), 'newer'),
  );

  expectRejected(f, tip);
});

it("rejects the target's protected change when the host holds the target only as a local branch", () => {
  const f = fixture();
  moveTarget(f, { [PROTECTED]: 'newer' });
  const tip = mergeInRun(f, 'origin/next');
  git(f.parent, 'update-ref', 'refs/heads/next', 'refs/remotes/origin/next');
  git(f.parent, 'update-ref', '-d', 'refs/remotes/origin/next');

  expectRejected(f, tip);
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
])('rejects a commit-tree commit that changes %s', (path) => {
  const { parent, record, run } = fixture();
  const refs = git(parent, 'show-ref');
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

  expect(() => transferIsolatedCommit(record, planted)).toThrow(
    /protected path/,
  );
  expect(git(parent, 'show-ref')).toBe(refs);
});

it('keeps protected pathspecs literal and allows a look-alike path', () => {
  const { parent, record, commit } = fixture();
  const tip = commit('.bakers-notes/file');
  transferIsolatedCommit(record, tip);
  expect(git(parent, 'rev-parse', 'ticket')).toBe(tip);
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
