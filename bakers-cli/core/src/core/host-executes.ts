type RuntimeKind = { isolates: boolean; environment?: 'run' | 'host' };

/** A host runtime isolates runs but executes their commands on the host; an undeclared environment counts as host. */
function isHostRuntime(r: RuntimeKind): boolean {
  return r.isolates && r.environment !== 'run';
}

/**
 * Whether a project needs the host-execution protection (hooks and provision
 * commands start with a locked script): one of its enabled runtimes is a host
 * runtime. A runtime that runs commands in its own environment (`'run'`) never
 * executes the run's files on the host; a non-isolating one has no run files
 * to protect.
 */
export function hostExecutes(runtimes: readonly RuntimeKind[]): boolean {
  return runtimes.some(isHostRuntime);
}

/** The paths a run of `runtime` mounts read-only: its own `locked` list, with `.bakers` first on a host runtime. */
export function lockedPaths(
  runtime: RuntimeKind,
  own: readonly string[],
): string[] {
  if (!runtime.isolates) return [];
  return [...new Set(isHostRuntime(runtime) ? ['.bakers', ...own] : own)];
}
