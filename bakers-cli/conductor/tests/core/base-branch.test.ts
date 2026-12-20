import { execFileSync } from 'node:child_process';
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { afterEach, describe, expect, it } from 'vitest';
import { ensureBaseBranch } from '../../src/core/base-branch.js';

const git = (cwd: string, ...args: string[]) =>
  execFileSync('git', args, { cwd, encoding: 'utf8' }).trim();

describe('ensureBaseBranch', () => {
  const dirs: string[] = [];
  afterEach(() => {
    for (const d of dirs.splice(0)) rmSync(d, { recursive: true, force: true });
  });

  /** A checkout root whose origin is a bare remote holding only `next`. */
  function fixture() {
    const dir = mkdtempSync(join(tmpdir(), 'base-branch-'));
    dirs.push(dir);
    const origin = join(dir, 'origin.git');
    const root = join(dir, 'root');
    git(dir, 'init', '--bare', '-b', 'next', origin);
    git(dir, 'clone', '-q', origin, root);
    git(root, 'config', 'user.email', 't@example.com');
    git(root, 'config', 'user.name', 't');
    writeFileSync(join(root, 'a.txt'), 'a\n');
    git(root, 'add', '.');
    git(root, 'commit', '-qm', 'base');
    git(root, 'push', '-q', 'origin', 'next');
    const heads = () => git(origin, 'for-each-ref', '--format=%(refname)');
    return { origin, root, heads, next: git(origin, 'rev-parse', 'next') };
  }

  const warnings: string[] = [];
  const logger = { warn: (_o: object, m: string) => void warnings.push(m) };
  afterEach(() => void warnings.splice(0));

  it("creates a missing parent branch on the remote at the parent base's commit", async () => {
    const f = fixture();
    await ensureBaseBranch(
      f.root,
      {
        baseBranch: 'feat/p',
        parent: { branchName: 'feat/p', baseBranch: 'next' },
      },
      logger,
    );
    expect(git(f.origin, 'rev-parse', 'refs/heads/feat/p')).toBe(f.next);
  });

  it('leaves an existing base alone', async () => {
    const f = fixture();
    await ensureBaseBranch(f.root, { baseBranch: 'next' }, logger);
    expect(f.heads()).toBe('refs/heads/next');
  });

  it("stops, naming the branch, when a missing base is not the parent's branch", async () => {
    const f = fixture();
    await expect(
      ensureBaseBranch(
        f.root,
        {
          baseBranch: 'feat/x',
          parent: { branchName: 'feat/p', baseBranch: 'next' },
        },
        logger,
      ),
    ).rejects.toThrow("base branch 'feat/x' does not exist on origin");
    expect(f.heads()).toBe('refs/heads/next');
  });

  it("stops, naming both branches, when the parent's own base is missing too", async () => {
    const f = fixture();
    await expect(
      ensureBaseBranch(
        f.root,
        {
          baseBranch: 'feat/p',
          parent: { branchName: 'feat/p', baseBranch: 'feat/gp' },
        },
        logger,
      ),
    ).rejects.toThrow(/'feat\/p'.*'feat\/gp'/);
    expect(f.heads()).toBe('refs/heads/next');
  });

  it('warns and continues when the remote cannot be reached', async () => {
    const f = fixture();
    git(f.root, 'remote', 'set-url', 'origin', join(f.root, 'missing.git'));
    await ensureBaseBranch(f.root, { baseBranch: 'feat/x' }, logger);
    expect(warnings).toHaveLength(1);
  });
});
