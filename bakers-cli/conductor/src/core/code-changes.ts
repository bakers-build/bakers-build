import { createHash } from 'node:crypto';
import { exec, type ProjectConfig } from '@bakers-build/core';
import type { TicketMetric } from '../plugins/remote.js';
import {
  type Diff,
  type FileChange,
  MAX_DIFF_BYTES,
  measureDiff,
  sumChanges,
} from './mr-changes.js';

/** The project's areas in matching order: name to Git pathspecs. */
export type CodeAreas = NonNullable<ProjectConfig['code_areas']>;

/** The `code_changes` measurement (skill definition `code-changes.json`) and its report. */
export interface CodeChanges {
  /** Empty when nothing changed. */
  rows: TicketMetric[];
  /** Markdown: commit and base, then one table row per touched area and the total. */
  text: string;
}

const GENERATED = 'generated';
const OTHER = 'other';
const ROOT = 'root';

const LOCK_FILES = new Set([
  'Cargo.lock',
  'Gemfile.lock',
  'Pipfile.lock',
  'bun.lock',
  'bun.lockb',
  'composer.lock',
  'deno.lock',
  'flake.lock',
  'go.sum',
  'npm-shrinkwrap.json',
  'package-lock.json',
  'pnpm-lock.yaml',
  'poetry.lock',
  'uv.lock',
  'yarn.lock',
]);

/** Longest area name: `code_changes.<area>.files_modified` then has 64 characters, the metric name limit. */
const MAX_AREA = 36;

/** Value name, unit and table heading, in definition order. */
const VALUES = [
  ['files', 'count', 'Files'],
  ['files_new', 'count', 'New'],
  ['files_modified', 'count', 'Changed'],
  ['files_renamed', 'count', 'Renamed'],
  ['files_deleted', 'count', 'Deleted'],
  ['additions', 'lines', 'Lines added'],
  ['deletions', 'lines', 'Lines deleted'],
] as const;

type AreaValues = Record<(typeof VALUES)[number][0], number>;

function valuesOf(files: readonly FileChange[]): AreaValues {
  const count = (status: FileChange['status']) =>
    files.filter((file) => file.status === status).length;
  const { files_changed, additions, deletions } = sumChanges(files);
  return {
    files: files_changed,
    files_new: count('new'),
    files_modified: count('modified'),
    files_renamed: count('renamed'),
    files_deleted: count('deleted'),
    additions,
    deletions,
  };
}

/** Area name per top-level folder; a clash, a reserved or an overlong name gets a short hash. */
function folderAreas(folders: readonly string[]): Map<string, string> {
  const short = (folder: string) =>
    folder
      .toLowerCase()
      .replace(/[^a-z0-9]+/g, '_')
      .replace(/^[^a-z]+|_+$/g, '') || 'folder';
  const names = folders.map(short);
  return new Map(
    folders.map((folder, i) => {
      const name = names[i] as string;
      const unique =
        name.length <= MAX_AREA &&
        ![GENERATED, OTHER, ROOT, 'folder'].includes(name) &&
        names.filter((n) => n === name).length === 1;
      const hash = createHash('sha256').update(folder).digest('hex');
      return [
        folder,
        unique ? name : `${name.slice(0, MAX_AREA - 7)}_${hash.slice(0, 6)}`,
      ];
    }),
  );
}

/** The changed paths per configured area; Git matches the pathspecs. */
async function pathsByArea(
  worktreePath: string,
  { base, head }: Diff,
  areas: CodeAreas,
): Promise<[string, Set<string>][]> {
  const found: [string, Set<string>][] = [];
  for (const [area, pathspecs] of Object.entries(areas)) {
    const out = await exec(
      'git',
      [
        '--glob-pathspecs',
        'diff',
        // Without rename detection a renamed file is listed under its new path too.
        '--no-renames',
        '--name-only',
        '-z',
        base,
        head,
        '--',
        ...pathspecs,
      ],
      { cwd: worktreePath, maxBuffer: MAX_DIFF_BYTES },
    );
    found.push([area, new Set(out.split('\0'))]);
  }
  return found;
}

/** The touched areas with their files: in config order (folders by name), then generated and other. */
async function groupByArea(
  worktreePath: string,
  diff: Diff,
  areas: CodeAreas | undefined,
): Promise<[string, FileChange[]][]> {
  const configured = await pathsByArea(worktreePath, diff, areas ?? {});
  const generated = configured.find(([area]) => area === GENERATED)?.[1];
  const folderOf = (path: string) =>
    path.includes('/') ? path.slice(0, path.indexOf('/')) : undefined;
  const folders = folderAreas(
    [
      ...new Set(diff.files.flatMap((file) => folderOf(file.path) ?? [])),
    ].sort(),
  );
  const areaOf = ({ path }: FileChange): string => {
    const name = path.slice(path.lastIndexOf('/') + 1);
    if (LOCK_FILES.has(name) || generated?.has(path)) return GENERATED;
    if (areas)
      return configured.find(([, paths]) => paths.has(path))?.[0] ?? OTHER;
    const folder = folderOf(path);
    return folder === undefined ? ROOT : (folders.get(folder) as string);
  };
  const order = [
    ...(areas
      ? Object.keys(areas).filter((area) => area !== GENERATED)
      : [...folders.values(), ROOT]),
    GENERATED,
    OTHER,
  ];
  const groups = new Map(order.map((area) => [area, [] as FileChange[]]));
  for (const file of diff.files) groups.get(areaOf(file))?.push(file);
  return [...groups].filter(([, files]) => files.length > 0);
}

/**
 * Measures {@link measureDiff} per area. Each file counts once: as generated
 * (lock files, the area `generated`), else in the first matching area, else
 * in `other`; without `areas`, in its top-level folder or `root`.
 */
export async function measureCodeChanges(
  worktreePath: string,
  baseBranch: string,
  areas?: CodeAreas,
  branch?: string,
): Promise<CodeChanges> {
  const diff = await measureDiff(worktreePath, baseBranch, branch);
  const measured = `Commit \`${diff.head}\`, base \`${diff.base}\` (\`${baseBranch}\`)`;
  if (diff.files.length === 0)
    return { rows: [], text: `${measured}\n\nNo code change.` };
  const groups = (await groupByArea(worktreePath, diff, areas)).map(
    ([area, files]) => [area, valuesOf(files)] as const,
  );
  const total = valuesOf(diff.files);
  const recorded = Math.floor(Date.now() / 1000);
  const row = (name: string, value: number, unit: string): TicketMetric => ({
    name: `code_changes.${name}`,
    value: value.toFixed(4),
    unit,
    recorded,
  });
  const rowsOf = (prefix: string, values: AreaValues) =>
    VALUES.map(([name, unit]) => row(`${prefix}${name}`, values[name], unit));
  const line = (label: string, values: AreaValues) =>
    `| ${[label, ...VALUES.map(([name]) => values[name])].join(' | ')} |`;
  return {
    rows: [
      row('score', total.additions + total.deletions, 'lines'),
      ...rowsOf('', total),
      ...groups.flatMap(([area, values]) => rowsOf(`${area}.`, values)),
    ],
    text: [
      measured,
      '',
      `| Area | ${VALUES.map(([, , heading]) => heading).join(' | ')} |`,
      `|---|${VALUES.map(() => '---:|').join('')}`,
      ...groups.map(([area, values]) => line(area, values)),
      line('**Total**', total),
    ].join('\n'),
  };
}

/** Stores the rows, none too (that clears earlier ones); a failure is named below the report. */
export async function storeCodeChanges(
  { rows, text }: CodeChanges,
  store: (rows: TicketMetric[]) => Promise<void>,
): Promise<string> {
  try {
    await store(rows);
    return text;
  } catch (err) {
    return `${text}\n\nNot stored on the ticket: ${err instanceof Error ? err.message : String(err)}`;
  }
}
