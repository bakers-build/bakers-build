/**
 * Whether a project needs the host-execution protection (protected entry
 * points, read-only mounts, forge's protected-path checks): it isolates runs,
 * and a command can still run on the host — an enabled runtime runs commands
 * on the host, or the machine places one there. A runtime that runs commands
 * in its own environment (`'run'`) cannot execute the run's files on the host.
 */
export function hostExecutes(
  runtimes: readonly { isolates: boolean; environment?: 'run' | 'host' }[],
  placement: Readonly<Record<string, string>>,
): boolean {
  return (
    runtimes.some((r) => r.isolates) &&
    (runtimes.some((r) => r.environment !== 'run') ||
      Object.values(placement).includes('host'))
  );
}
