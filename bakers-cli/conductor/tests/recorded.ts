import type {
  BbExecutor,
  BbWorkspace,
  HookContext,
  HookName,
  HookResult,
  WorktreeTeardown,
} from '@bakers-build/conductor/contract';
import type { ConductorDeps } from '../src/core/conductor.js';

/** The hook and teardown recorders a suite's executor double may carry beside its contract. */
interface Recorders {
  runHook?(
    name: HookName,
    cwd: string,
    ctx: HookContext,
    env?: Record<string, string>,
  ): Promise<HookResult>;
  removeWorktree?(
    branch: string,
    worktreePath?: string,
  ): Promise<WorktreeTeardown>;
}

/**
 * Conductor dependencies that send hooks and `workspace.remove` to the executor
 * double's recorders, when it has them. Each call looks the recorder up afresh,
 * so a test may still wrap it after construction.
 */
export function recorded(
  executor: BbExecutor,
  workspace: BbWorkspace,
): Pick<ConductorDeps, 'executor' | 'workspace' | 'runHook'> {
  const rec = executor as BbExecutor & Recorders;
  const wired: BbWorkspace = Object.create(workspace);
  wired.remove = (branch, worktreePath) =>
    rec.removeWorktree
      ? rec.removeWorktree(branch, worktreePath)
      : workspace.remove(branch, worktreePath);
  return {
    executor,
    workspace: wired,
    ...(rec.runHook
      ? {
          runHook: (name, cwd, ctx, env) =>
            (rec.runHook as NonNullable<Recorders['runHook']>)(
              name,
              cwd,
              ctx,
              env,
            ),
        }
      : {}),
  };
}
