import { mkdirSync, mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { describe, expect, it, vi } from 'vitest';
import {
  isLinkedWorktree,
  readCheckoutRunners,
} from '../../../../src/Entity/conductor/Data/checkout-runners.js';
import type { ConductorRow } from '../../../../src/Entity/conductor/Data/conductors.js';

const HOST = 'host-a';

/** A checkout with a `.git` dir and one `.bakers` config per variant. */
function checkout(
  variants: Record<string, string> = { conductor: 'bakers' },
  git: 'dir' | 'file' = 'dir',
): { root: string; bakersDir: string } {
  const root = mkdtempSync(join(tmpdir(), 'checkout-runners-'));
  if (git === 'dir') mkdirSync(join(root, '.git'));
  else writeFileSync(join(root, '.git'), 'gitdir: /elsewhere/.git/worktrees/x\n');
  const bakersDir = join(root, '.bakers');
  mkdirSync(bakersDir);
  writeFileSync(join(bakersDir, 'vite.config.js'), 'export default {};\n');
  for (const [stem, project] of Object.entries(variants)) {
    const file =
      stem === 'conductor' ? 'project.config.js' : `project.${stem}.config.js`;
    writeFileSync(
      join(bakersDir, file),
      `export default { schema_version: 1, project: { name: '${project}' } };\n`,
    );
  }
  return { root, bakersDir };
}

const row = (over: Partial<ConductorRow>): ConductorRow =>
  ({
    id: 'c1',
    hostKey: HOST,
    conductorName: undefined,
    derivedStatus: 'online',
    lastPid: 42,
    lastSeen: 100,
    ...over,
  }) as ConductorRow;

const pages = (...rowsPerPage: ConductorRow[][]) =>
  vi.fn(async (_c: unknown, _ctx: unknown, _q: unknown, page = 0) => ({
    rows: rowsPerPage[page] ?? [],
    hasNext: page < rowsPerPage.length - 1,
    page,
    total: null,
    window: null,
  }));

const read = (
  bakersDir: string | undefined,
  listPage: ReturnType<typeof pages>,
  projectName = 'bakers',
) =>
  readCheckoutRunners({
    bakersDir,
    projectId: 'p1',
    projectName,
    client: {} as never,
    thisHostKey: HOST,
    now: 1000,
    listPage: listPage as never,
  });

describe('readCheckoutRunners (BAKERS-525)', () => {
  it('outside a checkout reads nothing (AC-1)', async () => {
    const listPage = pages([]);
    expect(await read(undefined, listPage)).toEqual([]);
    expect(listPage).not.toHaveBeenCalled();
  });

  it('a linked git worktree offers no runner (AC-6)', async () => {
    const { root, bakersDir } = checkout({ conductor: 'bakers' }, 'file');
    expect(isLinkedWorktree(root)).toBe(true);
    expect(await read(bakersDir, pages([]))).toEqual([]);
  });

  it('a config naming another project is not listed (AC-1)', async () => {
    const { bakersDir } = checkout({ conductor: 'other' });
    expect(await read(bakersDir, pages([]))).toEqual([]);
  });

  it('no record reads never started (AC-1/AC-2)', async () => {
    const { bakersDir } = checkout();
    const listPage = pages([]);
    expect(await read(bakersDir, listPage)).toEqual([
      { stem: 'conductor', status: 'never started' },
    ]);
    expect(listPage.mock.calls[0]?.[2]).toEqual({ projectId: 'p1' });
  });

  it('a matching record gives its status, legacy .bakers path included', async () => {
    const { root, bakersDir } = checkout();
    const online = row({ workspaceRoot: root });
    expect(await read(bakersDir, pages([online]))).toEqual([
      { stem: 'conductor', status: 'online', record: online },
    ]);
    const offline = row({ workspaceRoot: bakersDir, derivedStatus: 'stale' });
    expect(await read(bakersDir, pages([offline]))).toEqual([
      { stem: 'conductor', status: 'offline', record: offline },
    ]);
  });

  it('the same path on another machine stays never started', async () => {
    const { root, bakersDir } = checkout();
    const foreign = row({ workspaceRoot: root, hostKey: 'host-b' });
    expect(await read(bakersDir, pages([foreign]))).toEqual([
      { stem: 'conductor', status: 'never started' },
    ]);
  });

  it('two variants, a record for one: the other reads never started (AC-4)', async () => {
    const { root, bakersDir } = checkout({
      conductor: 'bakers',
      review: 'bakers',
      side: 'other',
    });
    const review = row({ workspaceRoot: root, conductorName: 'review' });
    expect(await read(bakersDir, pages([review]))).toEqual([
      { stem: 'conductor', status: 'never started' },
      { stem: 'review', status: 'online', record: review },
    ]);
  });

  it('finds a match on the second page', async () => {
    const { root, bakersDir } = checkout();
    const other = row({ id: 'x', workspaceRoot: '/elsewhere' });
    const mine = row({ id: 'c2', workspaceRoot: root });
    const listPage = pages([other], [mine]);
    expect(await read(bakersDir, listPage)).toEqual([
      { stem: 'conductor', status: 'online', record: mine },
    ]);
    expect(listPage).toHaveBeenCalledTimes(2);
  });
});
