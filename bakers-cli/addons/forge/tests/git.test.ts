import { readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import { fetchBranches, localSha, pushBranch } from '../src/git.js';
import { git, gitFixture, markerRan } from './git-fixture.js';

const authOf = (remote: string) => ({
  url: `file://${remote}`,
  header: 'Authorization: Basic dG9rLVNFQ1JFVC0xMjM=',
});

describe('isolated git', () => {
  it('fetches the named branches into refs/remotes/origin, no tags, and skips missing ones', async () => {
    const f = gitFixture();
    const before = git(f.root, '--git-dir', f.remote, 'for-each-ref');
    const refs = await fetchBranches(f.clone, authOf(f.remote), [
      'next',
      'feat/bb-1-parent',
      'feat/bb-7-work',
    ]);
    expect(refs).toEqual([
      { name: 'next', sha: f.remoteSha('next') },
      { name: 'feat/bb-1-parent', sha: f.remoteSha('feat/bb-1-parent') },
    ]);
    expect(git(f.clone, 'rev-parse', 'origin/feat/bb-1-parent')).toBe(
      f.remoteSha('feat/bb-1-parent'),
    );
    expect(git(f.clone, 'tag')).toBe('');
    expect(git(f.root, '--git-dir', f.remote, 'for-each-ref')).toBe(before);
    expect(markerRan(f)).toBe(false);
  });

  it('pushes to the configured remote only; planted hooks, pushurl, insteadOf and sshCommand never act', async () => {
    const f = gitFixture();
    const sha = await pushBranch(
      f.clone,
      authOf(f.remote),
      'feat/bb-7-work',
      {},
    );
    expect(sha).toBe(await localSha(f.clone, 'feat/bb-7-work'));
    expect(f.remoteSha('feat/bb-7-work')).toBe(sha);
    expect(git(f.root, '--git-dir', f.evil, 'for-each-ref')).toBe('');
    expect(git(f.clone, 'rev-parse', 'origin/feat/bb-7-work')).toBe(sha);
    expect(markerRan(f)).toBe(false);
    // The token never lands in the clone's config.
    expect(readFileSync(join(f.clone, '.git', 'config'), 'utf8')).not.toContain(
      'dG9rLVNFQ1JFVC0xMjM',
    );
  });

  it('refuses a clone with a non-empty alternates file; an empty one passes', async () => {
    const f = gitFixture();
    const alternates = join(f.clone, '.git', 'objects', 'info', 'alternates');
    writeFileSync(alternates, '');
    await expect(
      fetchBranches(f.clone, authOf(f.remote), ['next']),
    ).resolves.toHaveLength(1);
    writeFileSync(alternates, `${join(f.remote, 'objects')}\n`);
    await expect(
      fetchBranches(f.clone, authOf(f.remote), ['next']),
    ).rejects.toThrow(/alternates/);
    await expect(
      pushBranch(f.clone, authOf(f.remote), 'feat/bb-7-work', {}),
    ).rejects.toThrow(/alternates/);
  });

  it('pushes from a linked worktree into the shared object store', async () => {
    const f = gitFixture();
    const sha = f.commit(f.worktree, 'variant');
    await pushBranch(f.worktree, authOf(f.remote), 'feat/bb-7-work-2', {});
    expect(f.remoteSha('feat/bb-7-work-2')).toBe(sha);
    expect(markerRan(f)).toBe(false);
  });

  it('refuses a non-fast-forward without lease and with a stale lease; a correct lease rewrites', async () => {
    const f = gitFixture();
    const auth = authOf(f.remote);
    const first = await pushBranch(f.clone, auth, 'feat/bb-7-work', {});
    git(f.clone, 'commit', '-q', '--amend', '-m', 'rewritten');
    await expect(
      pushBranch(f.clone, auth, 'feat/bb-7-work', {}),
    ).rejects.toThrow();
    await expect(
      pushBranch(f.clone, auth, 'feat/bb-7-work', {
        forceWithLease: true,
        expectedSha: '0'.repeat(40),
      }),
    ).rejects.toThrow();
    const rewritten = await pushBranch(f.clone, auth, 'feat/bb-7-work', {
      forceWithLease: true,
    });
    expect(rewritten).not.toBe(first);
    expect(f.remoteSha('feat/bb-7-work')).toBe(rewritten);
  });

  it('a lease without a remote-tracking ref requires the branch to be absent remotely', async () => {
    const f = gitFixture();
    git(
      f.root,
      '--git-dir',
      f.remote,
      'update-ref',
      'refs/heads/feat/bb-7-work',
      f.remoteSha('next')!,
    );
    await expect(
      pushBranch(f.clone, authOf(f.remote), 'feat/bb-7-work', {
        forceWithLease: true,
      }),
    ).rejects.toThrow();
  });

  describe('a differently named branch on another remote (issue fork)', () => {
    const forkOf = (f: ReturnType<typeof gitFixture>) => {
      const fork = join(f.root, 'fork.git');
      git(f.root, 'init', '--bare', '-q', '-b', 'main', fork);
      const sha = (branch: string) =>
        git(f.root, '--git-dir', fork, 'rev-parse', `refs/heads/${branch}`);
      return { fork, sha };
    };

    it('pushes the local ticket branch to the mapped name and records it as the ticket branch', async () => {
      const f = gitFixture();
      const { fork, sha } = forkOf(f);
      const pushed = await pushBranch(
        f.clone,
        authOf(fork),
        'feat/bb-7-work',
        {},
        '123-slug',
      );
      expect(pushed).toBe(await localSha(f.clone, 'feat/bb-7-work'));
      expect(sha('123-slug')).toBe(pushed);
      expect(f.remoteSha('feat/bb-7-work')).toBeUndefined();
      expect(git(f.clone, 'rev-parse', 'origin/feat/bb-7-work')).toBe(pushed);
    });

    it("fetches a remote branch into the local ticket branch's tracking ref", async () => {
      const f = gitFixture();
      const { fork, sha } = forkOf(f);
      git(
        f.clone,
        'push',
        '-q',
        `file://${fork}`,
        'feat/bb-7-work:refs/heads/123-slug',
      );
      const refs = await fetchBranches(f.clone, authOf(fork), ['123-slug'], {
        '123-slug': 'feat/bb-7-work',
      });
      expect(refs).toEqual([{ name: 'feat/bb-7-work', sha: sha('123-slug') }]);
      expect(git(f.clone, 'rev-parse', 'origin/feat/bb-7-work')).toBe(
        sha('123-slug'),
      );
      expect(() =>
        git(f.clone, 'rev-parse', '--verify', '-q', 'origin/123-slug'),
      ).toThrow();
    });

    it('leases against the mapped remote name', async () => {
      const f = gitFixture();
      const { fork, sha } = forkOf(f);
      const auth = authOf(fork);
      await pushBranch(f.clone, auth, 'feat/bb-7-work', {}, '123-slug');
      git(f.clone, 'commit', '-q', '--amend', '-m', 'rewritten');
      const rewritten = await pushBranch(
        f.clone,
        auth,
        'feat/bb-7-work',
        { forceWithLease: true },
        '123-slug',
      );
      expect(sha('123-slug')).toBe(rewritten);
    });
  });

  it('fails for a branch the clone does not have', async () => {
    const f = gitFixture();
    await expect(
      pushBranch(f.clone, authOf(f.remote), 'feat/bb-7-work-9', {}),
    ).rejects.toThrow(/no local branch 'feat\/bb-7-work-9'/);
  });
});
