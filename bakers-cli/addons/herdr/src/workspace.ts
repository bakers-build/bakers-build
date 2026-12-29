import { existsSync, realpathSync } from 'node:fs';
import { resolve } from 'node:path';
import {
  ensureRunClone,
  leaveRunClone,
  loadInstructions,
  runBranchGit,
  targetOf,
  type WorktreeGitExec,
} from '@bakers-build/addon-workspace-git';
import type {
  BbWorkspace,
  ConductorFileConfig,
  EnsuredWorkspace,
  ExecutorDeps,
  WorkspacePlugin,
  WorktreeTeardown,
} from '@bakers-build/conductor/contract';
import { THREAD_BRANCH_PREFIX } from '@bakers-build/conductor/contract';
import type { ConductorLogger } from '@bakers-build/core';
import { exec, loadRunClone } from '@bakers-build/core';
import { isRecord, parseJson } from './pane-layout.js';
import { deriveHerdrRoot, type RootGitExec } from './root-anchor.js';
import { resolveBaseRef } from './shared.js';
import {
  closeCloneWorkspace,
  normPath,
  openCloneWorkspace,
  removeHerdrWorktree,
  type WorktreeEntry,
} from './worktrees.js';

export type HerdrExec = (args: string[]) => Promise<string>;
export type GitExec = (args: string[]) => Promise<string>;

export interface HerdrWorkspaceOptions {
  /** Main clone (a git repo): herdr `--cwd` target + worktree base. */
  root: string;
  /** Relative dir (under root) for new worktrees. Default: `.bakers-worktrees`. */
  worktreeDir?: string;
  /**
   * Base ref new worktree branches are created from. Default: the remote
   * tracking branch of the repo's checked-out branch (e.g. `origin/develop`),
   * so runs start from the pushed remote state, not the host's local branch.
   */
  baseBranch?: string;
  /** Overrideable herdr exec fn — defaults to the real `herdr` binary. */
  execHerdr?: HerdrExec;
  /** Overrideable git exec fn — defaults to the real `git` binary. */
  execGit?: GitExec;
  /** Overrideable git runner in a cwd, for the teardown fallback. */
  runGit?: WorktreeGitExec;
  /** Optional logger for the teardown (defaults to noop). */
  logger?: ConductorLogger;
  /**
   * Default `false`: before creating a worktree, set `branch.autoSetupMerge=false`
   * in `root`, and give runs `push.default=current`. `true` leaves Git alone.
   */
  autoSetupMerge?: boolean;
  /**
   * The runtime isolates: a fresh run clone per ensure instead of a herdr
   * worktree. The default mode; a run's `clone` overrides it.
   */
  clone?: boolean;
  /** Run clones borrow the root's objects (`git clone --shared`). */
  shared?: boolean;
}

const defaultExec: HerdrExec = (args) => exec('herdr', args);
const defaultGitExec: GitExec = (args) => exec('git', args);
const defaultRunGit: WorktreeGitExec = (args, cwd) =>
  exec('git', args, { cwd });

const noopLogger: ConductorLogger = {
  debug() {},
  info() {},
  warn() {},
  error() {},
};

/** Parse `herdr worktree list --json` → array of on-disk worktrees. */
function parseWorktreeList(output: string): WorktreeEntry[] {
  const parsed = parseJson(output, 'worktree list');
  const worktrees = isRecord(parsed)
    ? (parsed.result as { worktrees?: unknown } | undefined)?.worktrees
    : undefined;
  if (!Array.isArray(worktrees)) {
    throw new Error('herdr worktree list returned invalid schema');
  }
  return worktrees
    .filter(isRecord)
    .filter((w) => typeof w.path === 'string')
    .map((w) => ({
      branch: typeof w.branch === 'string' ? w.branch : null,
      path: w.path as string,
      ...(typeof w.open_workspace_id === 'string'
        ? { open_workspace_id: w.open_workspace_id }
        : {}),
    }));
}

/** Git lists real paths, the configured root may be a symlink. */
const realPath = (path: string) =>
  existsSync(path) ? realpathSync(path) : normPath(path);

/** Parse `worktree create`/`worktree open` → the created/opened worktree path. */
function parseWorktreePath(output: string, command: string): string {
  const parsed = parseJson(output, command);
  const path = isRecord(parsed)
    ? (parsed.result as { worktree?: { path?: unknown } } | undefined)?.worktree
        ?.path
    : undefined;
  if (typeof path !== 'string') {
    throw new Error(`herdr ${command} returned invalid schema`);
  }
  return path;
}

export class HerdrWorkspace implements BbWorkspace {
  private readonly execHerdr: HerdrExec;
  private readonly execGit: GitExec;
  private readonly root: string;
  private readonly worktreeDir: string;
  private readonly logger: ConductorLogger;
  private readonly runGit: WorktreeGitExec;

  constructor(private readonly options: HerdrWorkspaceOptions) {
    this.execHerdr = options.execHerdr ?? defaultExec;
    this.execGit = options.execGit ?? defaultGitExec;
    this.root = resolve(options.root);
    this.worktreeDir = options.worktreeDir ?? '.bakers-worktrees';
    this.runGit = options.runGit ?? defaultRunGit;
    this.logger = options.logger ?? noopLogger;
  }

  /**
   * Ensure the branch's worktree + herdr workspace exist.
   *
   * `identifier` only names a backup branch HERE: the worktree is located by
   * branch, and the open layout, which renders `{identifier}` (BB-234), is
   * applied by `HerdrExecutor.openWorkspace` from its own `ctx`. It is taken
   * as-passed, never parsed back out of `branch`.
   */
  async ensure(
    identifier: string,
    branch?: string,
    baseRefOverride?: string,
    options?: { clone?: boolean },
  ): Promise<EnsuredWorkspace> {
    if (branch === undefined) {
      throw new Error('herdr workspace requires a branch name');
    }
    const clone = options?.clone ?? !!this.options.clone;
    const extra = this.options.autoSetupMerge
      ? {}
      : { env: await runBranchGit(this.root, this.logger) };

    if (clone) {
      // A host worktree at the path becomes the clone (`ensureRunClone`).
      return {
        ...(await this.ensureClone(branch, baseRefOverride)),
        ...extra,
      };
    }
    await this.leaveClone(identifier, branch);

    const worktrees = parseWorktreeList(
      await this.execHerdr(['worktree', 'list', '--cwd', this.root, '--json']),
    );
    const own = realPath(resolve(this.root, this.worktreeDir, branch));
    // A thread may leave its worktree on no branch, as in a paused rebase, or on another one.
    // Only its resume, whose base is the branch itself, goes on there: a ticket needs the branch.
    const resumed = baseRefOverride === `origin/${branch}`;
    const existing =
      worktrees.find((w) => w.branch === branch) ??
      (branch.startsWith(THREAD_BRANCH_PREFIX)
        ? worktrees.find(
            (w) => (!w.branch || resumed) && realPath(w.path) === own,
          )
        : undefined);

    if (existing) {
      // Reuse: an existing worktree is never re-created, so created=false — the
      // core skips after_create only when a success is recorded for it. The open layout is NOT
      // re-applied on reuse (BB-139): no duplicate editor process on reattach.
      let path = existing.path;
      if (!existing.open_workspace_id) {
        // On-disk worktree with no open herdr workspace — open it.
        path = parseWorktreePath(
          await this.execHerdr([
            'worktree',
            'open',
            '--cwd',
            this.root,
            ...(existing.branch === branch
              ? ['--branch', branch]
              : ['--path', existing.path]),
            '--no-focus',
            '--json',
          ]),
          'worktree open',
        );
      }
      return {
        path,
        instructions: loadInstructions(path),
        created: false,
        ...extra,
      };
    }

    // Fresh: create the git worktree + herdr workspace in one call. Base the
    // new branch on the (freshly fetched) remote tracking branch, not the
    // host's local checked-out branch. A ticket passes its `origin/<base_branch>`
    // as the override; use it only when it resolves on the remote, else fall
    // back to the default base.
    const baseRef = await resolveBaseRef(this.root, this.execGit, {
      ...(this.options.baseBranch
        ? { baseBranch: this.options.baseBranch }
        : {}),
      ...(baseRefOverride !== undefined ? { override: baseRefOverride } : {}),
    });
    const createOutput = await this.execHerdr([
      'worktree',
      'create',
      '--cwd',
      this.root,
      '--branch',
      branch,
      ...(baseRef !== undefined ? ['--base', baseRef] : []),
      '--label',
      branch,
      // ABSOLUTE, never relative: herdr canonicalizes a relative `--path`
      // against its own `current_dir()`, which fails with
      // `Os { code: 2, kind: NotFound }` whenever the CALLER's cwd has been
      // deleted — e.g. a conductor still polling from a reaped worktree. That
      // killed every dispatch with an unattributable herdr exit 1. `resolve`
      // (not `join`) so an absolute `worktreeDir` override still wins.
      '--path',
      resolve(this.root, this.worktreeDir, branch),
      '--no-focus',
      '--json',
    ]);
    const path = parseWorktreePath(createOutput, 'worktree create');

    // The `after_create` hook and the open layout run after `ensure()` returns
    // (conductor, then `HerdrExecutor.openWorkspace`) — the workspace only
    // reports that it created a fresh worktree.
    return {
      path,
      instructions: loadInstructions(path),
      created: true,
      ...extra,
    };
  }

  /**
   * The isolating-runtime variant: a fresh run clone at the worktree's stable
   * path, opened in herdr as a worktree of the parent. The parent keeps the
   * ticket branch; the host's `.git` there is only the stub that links to it.
   */
  private async ensureClone(
    branch: string,
    baseRefOverride: string | undefined,
  ): Promise<EnsuredWorkspace> {
    const path = resolve(this.root, this.worktreeDir, branch);
    const created = !existsSync(path);
    // Fetches the base, so the clone carries the current target.
    const baseRef = await resolveBaseRef(this.root, this.execGit, {
      ...(this.options.baseBranch
        ? { baseBranch: this.options.baseBranch }
        : {}),
      ...(baseRefOverride !== undefined ? { override: baseRefOverride } : {}),
    });
    try {
      await this.execGit([
        '-C',
        this.root,
        'rev-parse',
        '--verify',
        '--quiet',
        `refs/heads/${branch}`,
      ]);
    } catch {
      await this.execGit([
        '-C',
        this.root,
        'branch',
        '--no-track',
        branch,
        ...(baseRef !== undefined ? [baseRef] : []),
      ]);
    }
    const target = targetOf(baseRefOverride ?? baseRef);
    const clone = ensureRunClone({
      parent: this.root,
      workspace: path,
      branch,
      ...(target ? { target } : {}),
      shared: this.options.shared ?? false,
    });
    await openCloneWorkspace(this.execHerdr, this.root, branch, path);
    return { path, instructions: loadInstructions(path), created, clone };
  }

  /**
   * A host run after an isolated one: close the clone's herdr workspace, move
   * its commits to the ticket branch (rewritten ones to a backup branch) and
   * remove it, so a worktree takes the path. Uncommitted work is set aside in
   * the conductor cache and logged; a clone whose work cannot be set aside
   * stays and gets its workspace back.
   */
  private async leaveClone(identifier: string, branch: string): Promise<void> {
    const path = resolve(this.root, this.worktreeDir, branch);
    if (!loadRunClone(path)) return;
    const deps = {
      root: this.root,
      execHerdr: this.execHerdr,
      runGit: this.runGit,
      logger: this.logger,
    };
    if (!(await closeCloneWorkspace(deps, branch, path)))
      throw new Error(
        `herdr workspace: ${path} is focused and no parent workspace can take focus; switch focus and dispatch again`,
      );
    try {
      leaveRunClone(path, identifier, this.logger);
    } catch (err) {
      // A refusal keeps the clone: give its workspace back before reporting.
      await openCloneWorkspace(this.execHerdr, this.root, branch, path).catch(
        () => undefined,
      );
      throw err;
    }
  }

  /**
   * Tear down the branch's worktree and its herdr workspace
   * (`herdr worktree remove --force`); a worktree herdr no longer tracks is
   * torn down with git alone. See {@link removeHerdrWorktree}.
   */
  remove(branch: string, worktreePath?: string): Promise<WorktreeTeardown> {
    return removeHerdrWorktree(
      {
        root: this.root,
        execHerdr: this.execHerdr,
        runGit: this.runGit,
        logger: this.logger,
      },
      branch,
      worktreePath,
    );
  }
}

export function herdrWorkspace(
  opts: {
    /**
     * Explicit repo-root override; wins over the git-derived anchor. Otherwise
     * the main clone is derived from the git common dir (BB-177).
     */
    root?: string;
    worktree_dir?: string;
    base_branch?: string;
    auto_setup_merge?: boolean;
    /** Isolating runtimes: run clones borrow the root's objects. */
    shared?: boolean;
    /** Overrideable git exec for root derivation (tests). */
    execGit?: RootGitExec;
    /** Overrideable herdr exec (tests) — sibling of `execGit`. */
    execHerdr?: HerdrExec;
  } = {},
): WorkspacePlugin {
  return {
    kind: 'worktree',
    id: 'herdr',
    requiredModules: [],
    // `deps` carries the conductor logger, so teardown warnings are actually
    // logged. Optional per the contract — absent, the noop default stays.
    async createWorkspace(config: ConductorFileConfig, deps?: ExecutorDeps) {
      const root = await deriveHerdrRoot(config.config_path, {
        ...(opts.root !== undefined ? { override: opts.root } : {}),
        ...(opts.execGit ? { execGit: opts.execGit } : {}),
      });
      return new HerdrWorkspace({
        root,
        ...(opts.worktree_dir ? { worktreeDir: opts.worktree_dir } : {}),
        ...(opts.base_branch ? { baseBranch: opts.base_branch } : {}),
        ...(opts.execHerdr ? { execHerdr: opts.execHerdr } : {}),
        ...(opts.auto_setup_merge ? { autoSetupMerge: true } : {}),
        ...(deps?.logger ? { logger: deps.logger } : {}),
        clone: config.runtime?.isolates === true,
        // A runtime's `shared` wins; the workspace option is the deprecated fallback.
        shared: config.runtime?.shared ?? opts.shared ?? false,
      });
    },
  };
}

export default herdrWorkspace;
