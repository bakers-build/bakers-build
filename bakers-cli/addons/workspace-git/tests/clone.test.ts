import { execFileSync } from 'node:child_process';
import {
  chmodSync,
  existsSync,
  mkdirSync,
  mkdtempSync,
  readdirSync,
  readFileSync,
  rmSync,
  writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import type { ConductorFileConfig } from '@bakers-build/conductor/contract';
import {
  type DispatchBlocked,
  isDispatchBlocked,
  loadRunClone,
  saveRunClone,
  transferIsolatedCommit,
} from '@bakers-build/core';
import { afterEach, beforeEach, expect, it } from 'vitest';
import { GitWorkspace, gitWorkspace } from '../src/index.js';

let base: string;
let root: string;
let cacheHome: string | undefined;
const git = (cwd: string, ...args: string[]) =>
  execFileSync('git', args, { cwd, encoding: 'utf8', stdio: 'pipe' }).trim();
const ident = ['-c', 'user.name=test', '-c', 'user.email=test@test'];

beforeEach(() => {
  base = mkdtempSync(join(tmpdir(), 'bakers-ws-clone-'));
  root = join(base, 'repo');
  mkdirSync(join(root, 'locked'), { recursive: true });
  git(root, 'init', '-q', '-b', 'main');
  writeFileSync(join(root, 'WORKFLOW.md'), 'rules');
  writeFileSync(join(root, '.gitignore'), '/.bakers-worktrees/\n');
  writeFileSync(join(root, 'locked/settings.php'), 'one');
  git(root, 'add', '.');
  git(root, ...ident, 'commit', '-qm', 'base');
  git(root, 'update-ref', 'refs/remotes/origin/next', 'HEAD');
  cacheHome = process.env.XDG_CACHE_HOME;
  process.env.XDG_CACHE_HOME = join(base, 'cache');
});
afterEach(() => {
  if (cacheHome === undefined) delete process.env.XDG_CACHE_HOME;
  else process.env.XDG_CACHE_HOME = cacheHome;
  rmSync(base, { recursive: true, force: true });
});

it('creates a run clone instead of a linked worktree and refreshes it on every ensure', async () => {
  const workspace = new GitWorkspace({ root, clone: true });

  const first = await workspace.ensure(
    'HERDRAPP-1',
    'feat/herdrapp-1-x',
    'origin/next',
  );

  expect(first.created).toBe(true);
  expect(first.path).toBe(join(root, '.bakers-worktrees', 'feat/herdrapp-1-x'));
  expect(existsSync(`${root}-worktrees`)).toBe(false);
  expect(git(root, 'branch', '--list', 'bakers/*')).toBe('');
  expect(first.instructions?.text).toBe('rules');
  expect(readdirSync(join(first.path, '.git')).sort()).toEqual([
    'HEAD',
    'config',
    'objects',
    'refs',
  ]);
  expect(first.clone).toMatchObject({
    workspace: first.path,
    branch: 'feat/herdrapp-1-x',
    target: 'next',
    shared: false,
    expected: git(root, 'rev-parse', 'main'),
  });
  expect(git(root, 'worktree', 'list', '--porcelain')).not.toContain(
    'herdrapp',
  );
  expect(git(root, 'rev-parse', 'feat/herdrapp-1-x')).toBe(
    git(root, 'rev-parse', 'main'),
  );

  writeFileSync(join(first.path, 'left-over'), 'uncommitted');
  const second = await workspace.ensure(
    'HERDRAPP-1',
    'feat/herdrapp-1-x',
    'origin/next',
  );
  expect(second.created).toBe(false);
  expect(readFileSync(join(second.path, 'left-over'), 'utf8')).toBe(
    'uncommitted',
  );
  expect(second.clone?.gitDir).toBe(first.clone?.gitDir);
});

it('lets the call override the clone mode set at build time', async () => {
  const cloned = await new GitWorkspace({ root }).ensure(
    'GL-1',
    'feat/gl-1',
    undefined,
    { clone: true },
  );
  expect(cloned.clone?.branch).toBe('feat/gl-1');

  const linked = await new GitWorkspace({ root, clone: true }).ensure(
    'GL-2',
    'feat/gl-2',
    undefined,
    { clone: false },
  );
  expect(linked.clone).toBeUndefined();
  expect(git(root, 'worktree', 'list', '--porcelain')).toContain('feat/gl-2');
});

it.each([
  true,
  false,
])('cuts a new ticket branch at its base, not at the root HEAD (clone: %s)', async (clone) => {
  const next = git(root, 'rev-parse', 'origin/next');
  writeFileSync(join(root, 'local'), 'ahead');
  git(root, 'add', '.');
  git(root, ...ident, 'commit', '-qm', 'local only');

  await new GitWorkspace({ root }).ensure('GL-3', 'feat/gl-3', 'origin/next', {
    clone,
  });

  expect(git(root, 'rev-parse', 'feat/gl-3')).toBe(next);
});

it('keeps the ticket branch where it is when it already exists', async () => {
  git(root, 'checkout', '-qb', 'feat/gl-9');
  writeFileSync(join(root, 'work'), 'done');
  git(root, 'add', '.');
  git(root, ...ident, 'commit', '-qm', 'work');
  const tip = git(root, 'rev-parse', 'HEAD');
  git(root, 'checkout', '-q', 'main');

  const ws = await new GitWorkspace({ root, clone: true }).ensure(
    'GL-9',
    'feat/gl-9',
  );

  expect(ws.clone?.expected).toBe(tip);
  expect(readFileSync(join(ws.path, 'work'), 'utf8')).toBe('done');
});

it('borrows the parent objects with the shared option', async () => {
  const ws = await new GitWorkspace({ root, clone: true, shared: true }).ensure(
    'GL-9',
    'feat/gl-9',
  );
  expect(ws.clone?.shared).toBe(true);
});

it('lets the call override the shared option set at build time', async () => {
  const on = await new GitWorkspace({ root, clone: true }).ensure(
    'GL-1',
    'feat/gl-1',
    undefined,
    { shared: true },
  );
  expect(on.clone?.shared).toBe(true);

  const off = await new GitWorkspace({
    root,
    clone: true,
    shared: true,
  }).ensure('GL-2', 'feat/gl-2', undefined, { shared: false });
  expect(off.clone?.shared).toBeFalsy();
});

it('refreshes a tree the site hardened read-only', async () => {
  const workspace = new GitWorkspace({ root, clone: true });
  const first = await workspace.ensure('GL-9', 'feat/gl-9');
  chmodSync(join(first.path, 'locked/settings.php'), 0o444);
  chmodSync(join(first.path, 'locked'), 0o555);
  writeFileSync(join(root, 'locked/settings.php'), 'two');
  git(root, 'add', '.');
  git(root, ...ident, 'commit', '-qm', 'changed');
  git(root, 'branch', '-f', 'feat/gl-9');

  const second = await workspace.ensure('GL-9', 'feat/gl-9');

  expect(readFileSync(join(second.path, 'locked/settings.php'), 'utf8')).toBe(
    'two',
  );
});

it('removes the clone directory and its Git directory', async () => {
  const workspace = new GitWorkspace({ root, clone: true });
  const ws = await workspace.ensure('GL-9', 'feat/gl-9');
  chmodSync(join(ws.path, 'locked'), 0o555);

  expect(await workspace.remove('feat/gl-9', ws.path)).toBe('removed');

  expect(existsSync(ws.path)).toBe(false);
  expect(existsSync(ws.clone?.gitDir as string)).toBe(false);
  expect(loadRunClone(ws.path)).toBeUndefined();
  expect(await workspace.remove('feat/gl-9', ws.path)).toBe('already_absent');
});

it('turns a run clone into a linked worktree when the next run does not isolate', async () => {
  const workspace = new GitWorkspace({ root });
  const cloned = await workspace.ensure('GL-9', 'feat/gl-9', undefined, {
    clone: true,
  });
  const gitDir = cloned.clone?.gitDir as string;
  const inClone = (...args: string[]) =>
    git(
      cloned.path,
      `--git-dir=${gitDir}`,
      `--work-tree=${cloned.path}`,
      ...args,
    );
  writeFileSync(join(cloned.path, 'work'), 'done');
  inClone('add', 'work');
  inClone(...ident, 'commit', '-qm', 'run work');
  const tip = inClone('rev-parse', 'HEAD');

  const linked = await workspace.ensure('GL-9', 'feat/gl-9', undefined, {
    clone: false,
  });

  expect(linked.path).toBe(cloned.path);
  expect(linked.clone).toBeUndefined();
  expect(loadRunClone(linked.path)).toBeUndefined();
  expect(existsSync(gitDir)).toBe(false);
  expect(git(root, 'rev-parse', 'feat/gl-9')).toBe(tip);
  expect(git(linked.path, 'rev-parse', 'HEAD')).toBe(tip);
  expect(git(linked.path, 'rev-parse', '--abbrev-ref', 'HEAD')).toBe(
    'feat/gl-9',
  );
  expect(readFileSync(join(linked.path, 'work'), 'utf8')).toBe('done');
});

/** A clone whose transferred commit the run amended, with a draft left uncommitted. */
async function rewrittenClone(workspace: GitWorkspace) {
  const { path } = await workspace.ensure('GL-9', 'feat/gl-9', undefined, {
    clone: true,
  });
  const record = loadRunClone(path)!;
  const inClone = (...args: string[]) =>
    git(path, `--git-dir=${record.gitDir}`, `--work-tree=${path}`, ...args);
  writeFileSync(join(path, 'work'), 'first');
  inClone('add', 'work');
  inClone(...ident, 'commit', '-qm', 'run work');
  const old = transferIsolatedCommit(record);
  saveRunClone({ ...record, expected: old });
  writeFileSync(join(path, 'work'), 'second');
  inClone(...ident, 'commit', '-q', '-a', '--amend', '-m', 'rewritten');
  const tip = inClone('rev-parse', 'HEAD');
  writeFileSync(join(path, 'draft'), 'wip');
  return { path, record, old, tip };
}

it('starts a host run after a rewrite, with the rewritten commits on a named backup branch', async () => {
  const warnings: { obj: object; msg?: string }[] = [];
  const logger = {
    debug() {},
    info() {},
    error() {},
    warn: (obj: object, msg?: string) => warnings.push({ obj, msg }),
  };
  const workspace = new GitWorkspace({ root, logger });
  const { path, old, tip } = await rewrittenClone(workspace);

  const linked = await workspace.ensure('GL-9', 'feat/gl-9', undefined, {
    clone: false,
  });

  expect(linked.path).toBe(path);
  expect(loadRunClone(path)).toBeUndefined();
  expect(git(path, 'rev-parse', '--abbrev-ref', 'HEAD')).toBe('feat/gl-9');
  expect(git(path, 'rev-parse', 'HEAD')).toBe(old);
  expect(git(path, 'status', '--porcelain')).toBe('');
  expect(git(root, 'rev-parse', 'backup/GL-9-run')).toBe(tip);
  expect(warnings).toEqual([
    {
      obj: { path, branch: 'feat/gl-9', tip, backups: ['backup/GL-9-run'] },
      msg: expect.stringContaining('backup/GL-9-run'),
    },
    // Only the draft: the rewritten commit's own files are no uncommitted work.
    {
      obj: { path, setAside: expect.any(String), files: ['draft'] },
      msg: 'run clone: uncommitted work set aside',
    },
  ]);
});

it('keeps the run clone and says what to do when its commits cannot be transferred', async () => {
  const workspace = new GitWorkspace({ root });
  const { path, record } = await rewrittenClone(workspace);
  writeFileSync(join(record.gitDir, 'HEAD'), 'ref: refs/heads/elsewhere\n');

  const failure = await workspace
    .ensure('GL-9', 'feat/gl-9', undefined, { clone: false })
    .catch((err: unknown) => err);

  const { message } = failure as Error;
  expect(message).toContain('the run left its ticket branch');
  expect(message).toContain(path);
  expect(message).toContain(record.gitDir);
  expect(message).toContain('dispatch again');
  expect(loadRunClone(path)).toBeDefined();
  expect(readFileSync(join(path, 'draft'), 'utf8')).toBe('wip');
});

/** Setup output and edits the run left: two untracked, one modified, one deleted. */
function dirty(path: string) {
  mkdirSync(join(path, '.ddev'));
  writeFileSync(join(path, '.ddev/config.local.yaml'), 'ddev');
  mkdirSync(join(path, 'recipes'));
  writeFileSync(join(path, 'recipes/README.txt'), 'scaffold');
  writeFileSync(join(path, 'WORKFLOW.md'), 'edited');
  rmSync(join(path, 'locked/settings.php'));
}
const DIRT = [
  '.ddev/config.local.yaml',
  'WORKFLOW.md',
  'locked/settings.php',
  'recipes/README.txt',
];

it("sets a run clone's uncommitted work aside and becomes a worktree", async () => {
  const warnings: { obj: object; msg?: string }[] = [];
  const logger = {
    debug() {},
    info() {},
    error() {},
    warn: (obj: object, msg?: string) => warnings.push({ obj, msg }),
  };
  const workspace = new GitWorkspace({ root, logger });
  const cloned = await workspace.ensure('GL-9', 'feat/gl-9', undefined, {
    clone: true,
  });
  const { gitDir } = loadRunClone(cloned.path)!;
  dirty(cloned.path);

  const linked = await workspace.ensure('GL-9', 'feat/gl-9', undefined, {
    clone: false,
  });

  expect(linked.path).toBe(cloned.path);
  expect(loadRunClone(linked.path)).toBeUndefined();
  expect(git(linked.path, 'rev-parse', '--abbrev-ref', 'HEAD')).toBe(
    'feat/gl-9',
  );
  const [stamp, ...more] = readdirSync(`${gitDir}.set-aside`);
  expect(more).toEqual([]);
  const dir = join(`${gitDir}.set-aside`, stamp!);
  const files = join(dir, 'files');
  expect(readFileSync(join(files, '.ddev/config.local.yaml'), 'utf8')).toBe(
    'ddev',
  );
  expect(readFileSync(join(files, 'recipes/README.txt'), 'utf8')).toBe(
    'scaffold',
  );
  expect(readFileSync(join(files, 'WORKFLOW.md'), 'utf8')).toBe('edited');
  expect(existsSync(join(files, 'locked/settings.php'))).toBe(false);
  const status = readFileSync(join(dir, 'status.txt'), 'utf8');
  for (const path of DIRT) expect(status).toContain(path);
  expect(warnings).toEqual([
    {
      obj: {
        path: cloned.path,
        setAside: dir,
        files: expect.arrayContaining(DIRT),
      },
      msg: 'run clone: uncommitted work set aside',
    },
  ]);
});

it('holds a run clone whose uncommitted work cannot be set aside, names its files, and rechecks until it is clean', async () => {
  const workspace = new GitWorkspace({ root });
  const cloned = await workspace.ensure('GL-9', 'feat/gl-9', undefined, {
    clone: true,
  });
  writeFileSync(`${loadRunClone(cloned.path)!.gitDir}.set-aside`, 'in the way');
  dirty(cloned.path);

  const refusal = await workspace
    .ensure('GL-9', 'feat/gl-9', undefined, { clone: false })
    .catch((err: unknown) => err);
  expect(isDispatchBlocked(refusal)).toBe(true);
  const message = (refusal as Error).message;
  expect(message.split('\n')[0]).toContain(
    `run clone: ${cloned.path} has uncommitted work that could not be set aside`,
  );
  for (const path of DIRT) expect(message).toContain(path);
  expect(message).not.toContain('commit or remove it');
  expect(loadRunClone(cloned.path)).toBeDefined();
  expect(readFileSync(join(cloned.path, 'WORKFLOW.md'), 'utf8')).toBe('edited');
  const { recheck } = refusal as DispatchBlocked;
  expect(await recheck()).toBe(false);

  git(cloned.path, 'checkout', '.');
  git(cloned.path, 'clean', '-fd');
  expect(await recheck()).toBe(true);
});

// Root ignores the read-only parent that makes the removal fail.
it.skipIf(process.getuid?.() === 0)(
  'names where the uncommitted work went when the run clone cannot be removed',
  async () => {
    const workspace = new GitWorkspace({ root });
    const cloned = await workspace.ensure('GL-9', 'feat/gl-9', undefined, {
      clone: true,
    });
    const { gitDir } = loadRunClone(cloned.path)!;
    dirty(cloned.path);
    chmodSync(dirname(cloned.path), 0o555);

    const failure = await workspace
      .ensure('GL-9', 'feat/gl-9', undefined, { clone: false })
      .catch((err: unknown) => err)
      .finally(() => chmodSync(dirname(cloned.path), 0o755));

    const [stamp] = readdirSync(`${gitDir}.set-aside`);
    expect((failure as Error).message).toContain(
      join(`${gitDir}.set-aside`, stamp!),
    );
  },
);

it('clones only under an isolating runtime', async () => {
  const config = (isolates: boolean) =>
    ({
      config_path: join(root, '.bakers/project.config.js'),
      runtime: { isolates },
    }) as unknown as ConductorFileConfig;
  mkdirSync(join(root, '.bakers'));
  const isolated = await gitWorkspace({ shared: true }).createWorkspace(
    config(true),
  );
  expect((await isolated.ensure('GL-1', 'feat/gl-1')).clone?.shared).toBe(true);
  const host = await gitWorkspace({
    shared: true,
    worktree_dir: 'wt',
  }).createWorkspace(config(false));
  const ws = await host.ensure('GL-2', 'feat/gl-2');
  expect(ws.path).toBe(join(root, 'wt', 'feat/gl-2'));
  expect(ws.clone).toBeUndefined();
  expect(readFileSync(join(ws.path, '.git'), 'utf8')).toMatch(/^gitdir: /);
});

it('takes shared from the isolating runtime, the workspace option as fallback', async () => {
  mkdirSync(join(root, '.bakers'));
  const cases: [boolean | undefined, boolean | undefined, boolean][] = [
    [true, undefined, true],
    [undefined, true, true],
    [false, true, false],
    [undefined, undefined, false],
  ];
  for (const [i, [runtime, workspace, expected]] of cases.entries()) {
    const config = {
      config_path: join(root, '.bakers/project.config.js'),
      runtime: {
        isolates: true,
        ...(runtime === undefined ? {} : { shared: runtime }),
      },
    } as unknown as ConductorFileConfig;
    const ws = await gitWorkspace(
      workspace === undefined ? {} : { shared: workspace },
    ).createWorkspace(config);
    expect(
      (await ws.ensure(`GL-${10 + i}`, `feat/gl-${10 + i}`)).clone?.shared,
    ).toBe(expected);
  }
});

it('marks the workspace shared option deprecated in favor of the runtime', () => {
  const schema = JSON.parse(
    readFileSync(new URL('../options.schema.json', import.meta.url), 'utf8'),
  );
  expect(schema.properties.shared.deprecated).toBe(true);
  expect(schema.properties.shared.description).toMatch(
    /runtime-bwrap.*runtime-docker/,
  );
});

it('fetches the target, so the clone carries where the remote moved it', async () => {
  const remote = join(base, 'remote.git');
  git(base, 'clone', '-q', '--bare', root, remote);
  git(root, 'remote', 'add', 'origin', remote);
  git(root, 'push', '-q', 'origin', 'main:next');
  const scratch = join(base, 'scratch');
  git(base, 'clone', '-q', '--branch', 'next', remote, scratch);
  writeFileSync(join(scratch, 'moved'), 'yes');
  git(scratch, 'add', '.');
  git(scratch, ...ident, 'commit', '-qm', 'moved');
  git(scratch, 'push', '-q', 'origin', 'next');
  const moved = git(scratch, 'rev-parse', 'HEAD');

  const ws = await new GitWorkspace({ root, clone: true }).ensure(
    'GL-9',
    'feat/gl-9',
    'origin/next',
  );

  expect(
    git(root, `--git-dir=${ws.clone?.gitDir}`, 'rev-parse', 'origin/next'),
  ).toBe(moved);
  // A new ticket branch starts where the remote moved its base.
  expect(git(root, 'rev-parse', 'feat/gl-9')).toBe(moved);
  // No upstream: a push must never follow the base branch.
  expect(() => git(root, 'config', 'branch.feat/gl-9.merge')).toThrow();
});
