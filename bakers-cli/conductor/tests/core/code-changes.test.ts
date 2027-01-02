import { execFileSync } from 'node:child_process';
import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import {
  FakeBbRemote,
  fakeExecutor,
  fakeRemote,
  fakeWorkspace,
} from '@bakers-build/addon-fake';
import type {
  BbAgent,
  ConductorFileConfig,
} from '@bakers-build/conductor/contract';
import { emptyAgentFootprint } from '@bakers-build/conductor/contract';
import { type ConductorLogger, createRunClone } from '@bakers-build/core';
import { afterEach, describe, expect, it } from 'vitest';
import { callRunTool } from '../../src/commands/oven-tools.js';
import {
  type CodeChanges,
  measureCodeChanges,
  storeCodeChanges,
} from '../../src/core/code-changes.js';
import { Conductor } from '../../src/core/conductor.js';
import { measureMrChanges } from '../../src/core/mr-changes.js';
import type { TicketMetric } from '../../src/plugins/remote.js';
import { codeChangesTools, loadTools } from '../../src/plugins/tools.js';

const dirs: string[] = [];
afterEach(() => {
  for (const d of dirs.splice(0)) rmSync(d, { recursive: true, force: true });
});

const git = (cwd: string, ...args: string[]) =>
  execFileSync('git', args, { cwd, encoding: 'utf8', stdio: 'pipe' });

function commit(work: string, files: Record<string, string | Buffer>) {
  for (const [path, content] of Object.entries(files)) {
    mkdirSync(dirname(join(work, path)), { recursive: true });
    writeFileSync(join(work, path), content);
  }
  git(work, 'add', '-A');
  git(work, 'commit', '-qm', 'change');
}

/** A clone on branch `feature`, forked from `develop` holding `files`. */
function repo(files: Record<string, string>): string {
  const root = mkdtempSync(join(tmpdir(), 'code-changes-'));
  dirs.push(root);
  const work = join(root, 'work');
  git(root, 'init', '-q', '--bare', '-b', 'develop', join(root, 'origin.git'));
  git(root, 'clone', '-q', join(root, 'origin.git'), work);
  git(work, 'config', 'user.email', 't@example.com');
  git(work, 'config', 'user.name', 't');
  commit(work, files);
  git(work, 'push', '-q', 'origin', 'develop');
  git(work, 'checkout', '-qb', 'feature');
  return work;
}

/** `{ area: { value: number } }`; the total under `''`. */
function numbers({ rows }: CodeChanges) {
  const out: Record<string, Record<string, number>> = {};
  for (const row of rows) {
    const [, ...rest] = row.name.split('.');
    const value = rest.pop() as string;
    const area = rest.join('.');
    out[area] = { ...out[area], [value]: Number(row.value) };
  }
  return out;
}

const AREAS = {
  generated: ['src/types.generated.ts'],
  tests: ['**/tests/**'],
  skills: ['.claude/skills'],
  cli: ['src'],
  docs: ['docs', '*.md'],
};

describe('measureCodeChanges with code_areas', () => {
  it('counts every file in the first matching area, generated first and the rest in other', async () => {
    const work = repo({
      'docs/old.md': 'a\nb\nc\nd\n',
      'src/gone.ts': 'gone\naway\n',
      'src/edit.ts': 'x\n',
    });
    git(work, 'mv', 'docs/old.md', 'src/moved.md');
    git(work, 'rm', '-q', 'src/gone.ts');
    commit(work, {
      'src/edit.ts': 'x\ny\n',
      'src/types.generated.ts': '1\n2\n3\n',
      'src/tests/a.test.ts': '1\n',
      'src/pnpm-lock.yaml': '1\n2\n3\n4\n5\n',
      '.claude/skills/a/SKILL.md': '1\n2\n',
      'logo.png': Buffer.from([0, 1, 2, 0]),
    });

    const changes = await measureCodeChanges(work, 'develop', AREAS);

    const none = {
      files: 0,
      files_new: 0,
      files_modified: 0,
      files_renamed: 0,
      files_deleted: 0,
      additions: 0,
      deletions: 0,
    };
    expect(numbers(changes)).toEqual({
      '': {
        score: 14,
        files: 8,
        files_new: 5,
        files_modified: 1,
        files_renamed: 1,
        files_deleted: 1,
        additions: 12,
        deletions: 2,
      },
      tests: { ...none, files: 1, files_new: 1, additions: 1 },
      skills: { ...none, files: 1, files_new: 1, additions: 2 },
      cli: {
        ...none,
        files: 3,
        files_modified: 1,
        files_renamed: 1,
        files_deleted: 1,
        additions: 1,
        deletions: 2,
      },
      other: { ...none, files: 1, files_new: 1 },
      generated: { ...none, files: 2, files_new: 2, additions: 8 },
    });
    expect(changes.text).toBe(
      [
        `Commit \`${git(work, 'rev-parse', 'HEAD').trim()}\`, base \`${git(work, 'rev-parse', 'develop').trim()}\` (\`develop\`)`,
        '',
        '| Area | Files | New | Changed | Renamed | Deleted | Lines added | Lines deleted |',
        '|---|---:|---:|---:|---:|---:|---:|---:|',
        '| tests | 1 | 1 | 0 | 0 | 0 | 1 | 0 |',
        '| skills | 1 | 1 | 0 | 0 | 0 | 2 | 0 |',
        '| cli | 3 | 0 | 1 | 1 | 1 | 1 | 2 |',
        '| generated | 2 | 2 | 0 | 0 | 0 | 8 | 0 |',
        '| other | 1 | 1 | 0 | 0 | 0 | 0 | 0 |',
        '| **Total** | 8 | 5 | 1 | 1 | 1 | 12 | 2 |',
      ].join('\n'),
    );
  });

  it('has the totals of mr_changes for the same commit and base', async () => {
    const work = repo({ 'a.ts': '1\n2\n3\n' });
    commit(work, { 'a.ts': '1\n4\n', 'docs/b.md': 'x\n', 'yarn.lock': 'y\n' });

    const total = numbers(await measureCodeChanges(work, 'develop', AREAS))[''];

    expect(await measureMrChanges(work, 'develop')).toEqual({
      score: total?.score,
      files_changed: total?.files,
      additions: total?.additions,
      deletions: total?.deletions,
    });
    expect(total?.score).toBe(5);
  });
});

describe('measureCodeChanges without code_areas', () => {
  it('takes each top-level folder as an area and root files as root', async () => {
    const work = repo({ 'keep.md': '1\n' });
    const long = `${'very-long-folder-name-'.repeat(3)}end`;
    commit(work, {
      'README.md': '1\n',
      'web/modules/a.php': '1\n',
      'My App/a.ts': '1\n',
      '.github/ci.yml': '1\n',
      'github/a.ts': '1\n',
      'other/a.ts': '1\n',
      '2027/a.ts': '1\n',
      [`${long}/a.ts`]: '1\n',
      'web/composer.lock': '1\n',
    });

    const changes = await measureCodeChanges(work, 'develop');

    const areas = Object.keys(numbers(changes));
    expect(areas).toEqual(
      expect.arrayContaining(['', 'web', 'my_app', 'root', 'generated']),
    );
    // `.github` and `github` share a short form; `other` is reserved.
    expect(areas.filter((a) => /^github_[0-9a-f]{6}$/.test(a))).toHaveLength(2);
    expect(areas.filter((a) => /^other_[0-9a-f]{6}$/.test(a))).toHaveLength(1);
    expect(areas).toHaveLength(10);
    for (const row of changes.rows) {
      expect(row.name.length).toBeLessThanOrEqual(64);
      expect(row.name).toMatch(
        /^code_changes\.([a-z][a-z0-9_]{0,35}\.)?[a-z_]+$/,
      );
    }
    expect(new Set(changes.rows.map((r) => r.name)).size).toBe(
      changes.rows.length,
    );
  });
});

describe('a branch without a change', () => {
  it('has no table and no rows, and clears earlier ones', async () => {
    const work = repo({ 'a.ts': '1\n' });

    const changes = await measureCodeChanges(work, 'develop');

    expect(changes.rows).toEqual([]);
    expect(changes.text).not.toContain('|');
    const stored: TicketMetric[][] = [];
    const text = await storeCodeChanges(changes, async (rows) => {
      stored.push(rows);
    });
    expect(stored).toEqual([[]]);
    expect(text).toBe(changes.text);
    expect(text).toContain('No code change');
  });
});

describe('a failure', () => {
  it('rejects when the base cannot be fetched', async () => {
    const work = repo({ 'a.ts': '1\n' });
    await expect(measureCodeChanges(work, 'missing')).rejects.toThrow(
      /missing/,
    );
  });

  it('keeps the table and names the reason when storing fails', async () => {
    const work = repo({ 'a.ts': '1\n' });
    commit(work, { 'a.ts': '2\n' });
    const changes = await measureCodeChanges(work, 'develop');

    const text = await storeCodeChanges(changes, async () => {
      throw new Error('HTTP 403');
    });

    expect(text).toContain(changes.text);
    expect(text).toMatch(/Not stored on the ticket: .*HTTP 403/);
  });
});

describe('the code_changes tool', () => {
  const metric = (name: string): TicketMetric => ({
    name,
    value: '9.0000',
    unit: 'lines',
    recorded: 1,
  });

  /** A run on ticket BB-1 in `worktree`, and its call of the tool. */
  async function running(checkoutRoot: string, worktree: string) {
    const seed = {
      tickets: {
        't-1': {
          identifier: 'BB-1',
          title: 'One',
          state: 'working',
          branchName: 'feature',
          baseBranch: 'develop',
          metrics: [
            metric('job_rating.score'),
            metric('mr_changes.score'),
            metric('code_changes.gone.files'),
          ],
        },
      },
    };
    const remote = new FakeBbRemote(seed);
    remote.queue.push({
      runUuid: 'r-1',
      runId: 1,
      ticketUuid: 't-1',
      stateAtStart: 'working',
      handler: 'code',
    });
    let env: Record<string, string> = {};
    const agent: BbAgent = {
      id: 'claude',
      launchCommand: () => 'claude',
      getRunLog: async () => '',
      parseFootprint: () => emptyAgentFootprint(),
    };
    const quiet = () => {};
    const logger: ConductorLogger = {
      debug: quiet,
      info: quiet,
      warn: quiet,
      error: quiet,
    };
    const conductor = new Conductor({
      config: {
        site: { base_url: 'http://web', jsonapi_prefix: '/jsonapi' },
        remote: fakeRemote(),
        executor: fakeExecutor(),
        workspace: fakeWorkspace(),
        label: 'test',
        conductor_id: 'bakers-test-conductor',
        project: 'bakers',
        states: ['working'],
        prompt: 'Work.',
        host_key: 'test-host',
        poll_interval_ms: 5000,
        lease_seconds: 300,
        config_path: join(checkoutRoot, 'project.config.js'),
        code_areas: { cli: ['src'], docs: ['docs'] },
        tools: await loadTools(codeChangesTools),
      } as unknown as ConductorFileConfig,
      remote,
      executor: {
        id: 'recording',
        capabilities: () => ({ persistent: false }),
        startRun: async (input) => {
          env = input.env ?? {};
          return { sessionRef: 'feature' };
        },
        stopRun: async () => {},
        cleanupRun: async () => {},
      } as ConstructorParameters<typeof Conductor>[0]['executor'],
      workspace: {
        ensure: async () => ({
          path: worktree,
          instructions: {
            path: join(worktree, 'WORKFLOW.md'),
            sha256: 'fake',
            text: '',
          },
          created: false,
        }),
      } as unknown as ConstructorParameters<typeof Conductor>[0]['workspace'],
      agents: [{ id: agent.id, agent }],
      logger,
      checkoutRoot,
    });
    stops.push(() => conductor.stopTools());
    await conductor.startTools();
    await conductor.start();
    await conductor.tick();
    return {
      remote,
      metrics: () => seed.tickets['t-1'].metrics,
      call: () =>
        callRunTool(
          env.BAKERS_CONDUCTOR_URL as string,
          env.BAKERS_CONDUCTOR_TOKEN as string,
          'code_changes',
          {},
        ),
    };
  }
  const stops: (() => Promise<void>)[] = [];
  const cacheHome = process.env.XDG_CACHE_HOME;
  afterEach(async () => {
    for (const stop of stops.splice(0)) await stop();
    if (cacheHome === undefined) delete process.env.XDG_CACHE_HOME;
    else process.env.XDG_CACHE_HOME = cacheHome;
  });
  const stored = (metrics: TicketMetric[], value: string) =>
    Object.fromEntries(
      metrics
        .filter((m) => m.name.endsWith(value))
        .map((m) => [m.name, Number(m.value)]),
    );

  it("replaces the ticket's code_changes rows by the table's numbers at every call", async () => {
    const work = repo({ 'src/a.ts': '1\n' });
    commit(work, { 'src/a.ts': '1\n2\n', 'docs/a.md': '1\n2\n3\n' });
    const run = await running(dirname(work), work);

    const first = await run.call();

    expect(first.isError).toBe(false);
    expect(first.text).toContain('| cli | 1 | 0 | 1 | 0 | 0 | 1 | 0 |');
    expect(first.text).toContain('| docs | 1 | 1 | 0 | 0 | 0 | 3 | 0 |');
    expect(stored(run.metrics(), '.additions')).toEqual({
      'code_changes.additions': 4,
      'code_changes.cli.additions': 1,
      'code_changes.docs.additions': 3,
    });

    git(work, 'rm', '-q', 'docs/a.md');
    commit(work, { 'src/a.ts': '1\n2\n3\n' });
    const second = await run.call();

    expect(second.text).not.toContain('docs');
    expect(stored(run.metrics(), '.additions')).toEqual({
      'code_changes.additions': 2,
      'code_changes.cli.additions': 2,
    });
    expect(run.metrics().slice(0, 2)).toEqual([
      metric('job_rating.score'),
      metric('mr_changes.score'),
    ]);
  });

  it('measures the transferred branch in the parent repository for a run clone', async () => {
    const parent = repo({ 'src/a.ts': '1\n' });
    commit(parent, { 'src/a.ts': '1\n2\n' });
    git(parent, 'checkout', '-q', 'develop');
    process.env.XDG_CACHE_HOME = join(dirname(parent), 'cache');
    const workspace = join(parent, '.worktrees/bb-1');
    createRunClone({ parent, workspace, branch: 'feature' });
    const run = await running(parent, workspace);

    const { text } = await run.call();

    expect(text).toContain(git(parent, 'rev-parse', 'feature').trim());
    expect(stored(run.metrics(), '.score')).toMatchObject({
      'code_changes.score': 1,
    });
  });

  it('reports a failed measurement as a tool error and a failed write beside the table', async () => {
    const work = repo({ 'src/a.ts': '1\n' });
    commit(work, { 'src/a.ts': '2\n' });
    const run = await running(dirname(work), work);
    run.remote.replaceTicketMetrics = async () => {
      throw new Error('HTTP 403');
    };
    const unstored = await run.call();
    expect(unstored.isError).toBe(false);
    expect(unstored.text).toContain('| cli | 1 |');
    expect(unstored.text).toContain('HTTP 403');

    git(work, 'remote', 'set-url', 'origin', join(work, 'missing.git'));
    expect((await run.call()).isError).toBe(true);
  });
});
