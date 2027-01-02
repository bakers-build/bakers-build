import { execFileSync } from 'node:child_process';
import { existsSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { afterEach, describe, expect, it } from 'vitest';
import {
  measureDiff,
  measureMrChanges,
  mrChangesRows,
} from '../../src/core/mr-changes.js';

describe('mrChangesRows', () => {
  it('writes the four values in definition order with four decimals and one timestamp', () => {
    expect(
      mrChangesRows(
        { score: 71, files_changed: 4, additions: 69, deletions: 2 },
        1700000000,
      ),
    ).toEqual([
      {
        name: 'mr_changes.score',
        value: '71.0000',
        unit: 'lines',
        recorded: 1700000000,
      },
      {
        name: 'mr_changes.files_changed',
        value: '4.0000',
        unit: 'count',
        recorded: 1700000000,
      },
      {
        name: 'mr_changes.additions',
        value: '69.0000',
        unit: 'lines',
        recorded: 1700000000,
      },
      {
        name: 'mr_changes.deletions',
        value: '2.0000',
        unit: 'lines',
        recorded: 1700000000,
      },
    ]);
  });
});

describe('measureMrChanges', () => {
  const dirs: string[] = [];
  afterEach(() => {
    for (const d of dirs.splice(0)) rmSync(d, { recursive: true, force: true });
  });

  const git = (cwd: string, ...args: string[]) =>
    execFileSync('git', args, { cwd, encoding: 'utf8' });

  it('measures the branch against the merge base with its base on origin, renames as renames', async () => {
    const root = mkdtempSync(join(tmpdir(), 'mr-changes-'));
    dirs.push(root);
    const origin = join(root, 'origin.git');
    const work = join(root, 'work');
    git(root, 'init', '--bare', '-b', 'develop', origin);
    git(root, 'clone', origin, work);
    git(work, 'config', 'user.email', 't@example.com');
    git(work, 'config', 'user.name', 't');
    git(work, 'config', 'diff.renames', 'false');
    writeFileSync(join(work, 'old.txt'), 'a\nb\nc\nd\ne\n');
    git(work, 'add', '.');
    git(work, 'commit', '-m', 'base');
    git(work, 'push', 'origin', 'develop');
    git(work, 'checkout', '-b', 'feature');
    git(work, 'mv', 'old.txt', 'new.txt');
    writeFileSync(join(work, 'added.txt'), 'x\ny\n');
    git(work, 'add', '.');
    git(work, 'commit', '-m', 'feature');
    // The base moves on after the fork; that change is not the branch's.
    git(work, 'checkout', 'develop');
    writeFileSync(join(work, 'later.txt'), '1\n2\n3\n');
    git(work, 'add', '.');
    git(work, 'commit', '-m', 'later');
    git(work, 'push', 'origin', 'develop');
    git(work, 'checkout', 'feature');
    git(work, 'reset', '--hard', 'HEAD');

    expect(await measureMrChanges(work, 'develop')).toEqual({
      score: 2,
      files_changed: 2,
      additions: 2,
      deletions: 0,
    });
  });

  it('lists every changed file once, with its status and lines', async () => {
    const root = mkdtempSync(join(tmpdir(), 'mr-changes-'));
    dirs.push(root);
    const origin = join(root, 'origin.git');
    const work = join(root, 'work');
    git(root, 'init', '--bare', '-b', 'develop', origin);
    git(root, 'clone', '-q', origin, work);
    git(work, 'config', 'user.email', 't@example.com');
    git(work, 'config', 'user.name', 't');
    writeFileSync(join(work, 'old.txt'), 'a\nb\nc\nd\ne\n');
    writeFileSync(join(work, 'gone.txt'), '1\n2\n');
    writeFileSync(join(work, 'edit.txt'), 'x\ny\n');
    git(work, 'add', '.');
    git(work, 'commit', '-qm', 'base');
    git(work, 'push', '-q', 'origin', 'develop');
    const base = git(work, 'rev-parse', 'HEAD').trim();
    git(work, 'checkout', '-qb', 'feature');
    git(work, 'mv', 'old.txt', 'new name ü.txt');
    git(work, 'rm', '-q', 'gone.txt');
    writeFileSync(join(work, 'edit.txt'), 'x\nz\nz\n');
    writeFileSync(join(work, 'logo.png'), Buffer.from([0, 1, 2, 0]));
    git(work, 'add', '.');
    git(work, 'commit', '-qm', 'feature');

    const diff = await measureDiff(work, 'develop');

    expect(diff.base).toBe(base);
    expect(diff.head).toBe(git(work, 'rev-parse', 'HEAD').trim());
    expect([...diff.files].sort((a, b) => (a.path < b.path ? -1 : 1))).toEqual([
      { path: 'edit.txt', status: 'modified', additions: 2, deletions: 1 },
      { path: 'gone.txt', status: 'deleted', additions: 0, deletions: 2 },
      { path: 'logo.png', status: 'new', additions: 0, deletions: 0 },
      { path: 'new name ü.txt', status: 'renamed', additions: 0, deletions: 0 },
    ]);
  });

  it('never lets git read the base branch as an option', async () => {
    const root = mkdtempSync(join(tmpdir(), 'mr-changes-'));
    dirs.push(root);
    const origin = join(root, 'origin.git');
    const work = join(root, 'work');
    git(root, 'init', '--bare', '-b', 'develop', origin);
    git(root, 'clone', '-q', origin, work);
    const pwned = join(work, 'PWNED');

    await expect(
      measureMrChanges(work, `--upload-pack=touch ${pwned}; git-upload-pack`),
    ).rejects.toThrow();
    expect(existsSync(pwned)).toBe(false);
  });
});
