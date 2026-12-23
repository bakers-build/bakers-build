import { existsSync, realpathSync } from 'node:fs';
import { homedir } from 'node:os';
import { basename, dirname, isAbsolute, join, resolve, sep } from 'node:path';

/** What a runtime wants to mount for one run; every path is a host path. */
export interface MountPlan {
  workspace: string;
  /** The run's private home; bind targets lie inside it. */
  home: string;
  /** Holds every run's home and launch state. */
  privateState: string;
  /** The bakers CLI build. */
  cliRoot: string;
  /** The run's own Git directory. */
  gitDir?: string | undefined;
  /** The parent's objects a shared run clone borrows. */
  sharedObjects?: string | undefined;
  /** Read-only paths from the runtime's configuration. */
  mounts?: readonly string[] | undefined;
  readPaths?: readonly string[] | undefined;
  writePaths?: readonly string[] | undefined;
  binds?: readonly MountBind[] | undefined;
  /** The host's own programs: read-only, but not protected from a write path. */
  toolPaths?: readonly string[] | undefined;
  /** The operator's home; default: this process's. */
  hostHome?: string | undefined;
}

export interface MountBind {
  source: string;
  target: string;
}

const RULES = {
  InvalidPath: 'not an existing absolute path without ":"',
  BroadPath: 'refusing broad path, it holds the host home',
  BindTargetOutsideHome: 'shared file target outside the run home',
  ProtectedPath: 'protected write path',
  GitDirInWorkspace: 'the run Git directory must stay outside the workspace',
  PrivateStateInWorkspace: 'private state must stay outside the workspace',
} as const;

/** A refused mount plan; `name` is the broken rule. */
export class MountPlanError extends Error {
  constructor(
    override readonly name: keyof typeof RULES,
    readonly path: string,
  ) {
    super(`${RULES[name]}: ${path}`);
  }
}

const within = (path: string, root: string) =>
  path === root || root === sep || path.startsWith(root + sep);
/** The real path; of a missing one, its nearest existing parent's plus the rest. */
const canonical = (path: string): string =>
  existsSync(path)
    ? realpathSync(path)
    : join(canonical(dirname(resolve(path))), basename(path));

/**
 * The mount rules every runtime enforces, on real paths: throws a
 * {@link MountPlanError} for the first broken one, else returns the read-only
 * and writable paths as given, in mount order. The caller only renders them.
 */
export function validateMountPlan(plan: MountPlan): {
  ro: string[];
  rw: string[];
  binds: MountBind[];
} {
  const { workspace, home, privateState, cliRoot, gitDir } = plan;
  const binds = [...(plan.binds ?? [])];
  const writePaths = plan.writePaths ?? [];
  const guarded = [
    cliRoot,
    ...(plan.sharedObjects ? [plan.sharedObjects] : []),
    ...(plan.mounts ?? []),
    ...(plan.readPaths ?? []),
  ];
  const ro = [...(plan.toolPaths ?? []), ...guarded];
  const rw = [workspace, home, ...writePaths];
  const sources = binds.map(({ source }) => source);

  const hostHome = plan.hostHome || homedir();
  const hostHomes = [resolve(hostHome), canonical(hostHome)];
  for (const path of [
    ...rw,
    privateState,
    ...(gitDir ? [gitDir] : []),
    ...ro,
    ...sources,
  ]) {
    if (!isAbsolute(path) || path.includes(':') || !existsSync(path))
      throw new MountPlanError('InvalidPath', path);
    // As spelled too: a linked home is also reached through the link's parent.
    const spellings = [resolve(path), realpathSync(path)];
    if (hostHomes.some((own) => spellings.some((s) => within(own, s))))
      throw new MountPlanError('BroadPath', path);
  }

  const realWorkspace = realpathSync(workspace);
  if (gitDir && within(realpathSync(gitDir), realWorkspace))
    throw new MountPlanError('GitDirInWorkspace', gitDir);
  if (within(realpathSync(privateState), realWorkspace))
    throw new MountPlanError('PrivateStateInWorkspace', privateState);

  for (const { target } of binds) {
    if (!isAbsolute(target) || target.includes(':'))
      throw new MountPlanError('InvalidPath', target);
    if (
      !within(resolve(target), resolve(home)) ||
      !within(canonical(target), canonical(home))
    )
      throw new MountPlanError('BindTargetOutsideHome', target);
  }

  const protectedPaths = [
    ...(gitDir ? [gitDir] : []),
    privateState,
    join(workspace, '.git'),
    ...guarded,
  ].map(canonical);
  for (const path of [...writePaths, ...sources]) {
    const real = realpathSync(path);
    if (protectedPaths.some((own) => within(real, own) || within(own, real)))
      throw new MountPlanError('ProtectedPath', path);
  }
  return { ro, rw, binds };
}
