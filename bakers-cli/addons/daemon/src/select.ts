import type { ConductorStatus } from '@bakers-build/conductor/contract';

export type SelectOpts = {
  hostKey: string;
  firstPass: boolean;
  exists: (path: string) => boolean;
  running: (row: ConductorStatus) => boolean;
  stopped: (row: ConductorStatus) => boolean;
};

export function selectToStart(
  rows: ConductorStatus[],
  o: SelectOpts,
): ConductorStatus[] {
  return rows.filter(
    (r) =>
      r.hostKey === o.hostKey &&
      r.autostart &&
      o.exists(r.workspaceRoot) &&
      !o.running(r) &&
      (o.firstPass || !o.stopped(r)),
  );
}

export const nextDelay = (attempts: number): number =>
  Math.min(60000, 1000 * 2 ** attempts);
