import { exec } from '@bakers-build/core';
import type { TicketMetric } from '../plugins/remote.js';

/** The `mr_changes` measurement (skill definition `mr-changes.json`). */
export interface MrChanges {
  score: number;
  files_changed: number;
  additions: number;
  deletions: number;
}

/** Definition order and units of the `mr_changes` values. */
const VALUES: [keyof MrChanges, string][] = [
  ['score', 'lines'],
  ['files_changed', 'count'],
  ['additions', 'lines'],
  ['deletions', 'lines'],
];

/** One changed file; a renamed one has its new path, a binary one zero lines. */
export interface FileChange {
  path: string;
  status: 'new' | 'modified' | 'renamed' | 'deleted';
  additions: number;
  deletions: number;
}

/** The changed files between two commits. */
export interface Diff {
  base: string;
  head: string;
  files: FileChange[];
}

const STATUS: Record<string, FileChange['status']> = {
  A: 'new',
  D: 'deleted',
  R: 'renamed',
};

/** Output limit of the diff calls: Node's 1 MiB ends at some thousand files. */
export const MAX_DIFF_BYTES = 64 * 1024 * 1024;

/**
 * Reads `git diff --raw --numstat -z`: the raw records (`:… <status>`, path,
 * for a rename old and new path), then the numstat ones (`<added>\t<deleted>\t<path>`,
 * for a rename an empty path followed by old and new path).
 */
function parseDiff(text: string): FileChange[] {
  const files = new Map<string, FileChange>();
  const tokens = text.split('\0');
  let at = 0;
  const next = () => tokens[at++] ?? '';
  while (at < tokens.length) {
    const record = next();
    if (!record) continue;
    if (record.startsWith(':')) {
      const letter = record.slice(record.lastIndexOf(' ') + 1).charAt(0);
      if (letter === 'R') next();
      const path = next();
      files.set(path, {
        path,
        status: STATUS[letter] ?? 'modified',
        additions: 0,
        deletions: 0,
      });
      continue;
    }
    const [added, deleted, ...rest] = record.split('\t');
    let path = rest.join('\t');
    if (!path) {
      next();
      path = next();
    }
    const file = files.get(path);
    if (!file) throw new Error(`git diff: no status for ${path}`);
    // A binary file prints `-`.
    file.additions = Number(added) || 0;
    file.deletions = Number(deleted) || 0;
  }
  return [...files.values()];
}

/** The files' sum. */
export function sumChanges(files: readonly FileChange[]): MrChanges {
  const sum = (key: 'additions' | 'deletions') =>
    files.reduce((total, file) => total + file[key], 0);
  const additions = sum('additions');
  const deletions = sum('deletions');
  return {
    score: additions + deletions,
    files_changed: files.length,
    additions,
    deletions,
  };
}

/** The fixed-format `bb_metric` rows, one shared `recorded`. */
export function mrChangesRows(v: MrChanges, recorded: number): TicketMetric[] {
  return VALUES.map(([name, unit]) => ({
    name: `mr_changes.${name}`,
    value: v[name].toFixed(4),
    unit,
    recorded,
  }));
}

/**
 * Measures the ticket branch checked out in `worktreePath` against the merge
 * base with `origin/<baseBranch>` — the diff the merge request's Changes tab
 * shows. `HEAD`, not the remote branch: a merge deletes the remote branch.
 * With `branch`, `worktreePath` is the parent repository and the local branch
 * is measured: an isolated run's workspace has no Git on the host.
 */
export async function measureDiff(
  worktreePath: string,
  baseBranch: string,
  branch?: string,
): Promise<Diff> {
  const git = (...args: string[]) =>
    exec('git', args, { cwd: worktreePath, maxBuffer: MAX_DIFF_BYTES });
  await git('fetch', 'origin', '--', baseBranch);
  const head = (
    await git(
      'rev-parse',
      '--verify',
      `${branch ? `refs/heads/${branch}` : 'HEAD'}^{commit}`,
    )
  ).trim();
  const base = (
    await git('merge-base', `refs/remotes/origin/${baseBranch}`, head)
  ).trim();
  const out = await git('diff', '--raw', '--numstat', '-z', '-M', base, head);
  return { base, head, files: parseDiff(out) };
}

/** The totals of {@link measureDiff}. */
export async function measureMrChanges(
  worktreePath: string,
  baseBranch: string,
  branch?: string,
): Promise<MrChanges> {
  return sumChanges(
    (await measureDiff(worktreePath, baseBranch, branch)).files,
  );
}
