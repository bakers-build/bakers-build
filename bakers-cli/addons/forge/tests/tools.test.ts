import {
  mkdirSync,
  mkdtempSync,
  readFileSync,
  rmSync,
  writeFileSync,
} from 'node:fs';
import { createServer } from 'node:http';
import type { AddressInfo } from 'node:net';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import type { ToolRequest } from '@bakers-build/conductor/contract';
import { createRunClone, loadRunClone, saveRunClone } from '@bakers-build/core';
import { validateArgs } from '@bakers-build/message';
import { afterEach, describe, expect, it } from 'vitest';
import {
  type ForgeBackend,
  type ForgeCheck,
  type ForgeChecks,
  type ForgePr,
  type ForgeRelease,
  type IssueLabel,
  tail,
} from '../src/backend.js';
import { loadForgeBackend, mergeRule } from '../src/config.js';
import { tools as presetTools } from '../src/preset.js';
import { FORGE_TOOL_DEFINITIONS } from '../src/tool-definitions.js';
import {
  FORGE_NEEDS_ORIGIN,
  FORGE_NEEDS_RUN,
  forgeTools,
  overall,
  toolsFor,
} from '../src/tools.js';
import { git, gitFixture, markerRan } from './git-fixture.js';

const SECRET = 'tok-SECRET-123';

function fakeBackend(options: {
  remote?: string;
  /** Issue fork mode: the fork's remote and branch. */
  fork?: { remote: string; branch: string };
  prs?: ForgePr[];
  checks?: ForgeChecks;
  /** What `allRuns` shows, when it differs. */
  allChecks?: ForgeChecks;
  blocker?: string;
  failWith?: string;
  createFail?: string;
  log?: string;
  labels?: IssueLabel[];
  issueFail?: string;
  reviewersFail?: string;
  refused?: string[];
  release?: ForgeRelease;
  mergedHeads?: string[];
  releaseFail?: string;
}) {
  const calls: string[] = [];
  const prs = [...(options.prs ?? [])];
  let release = options.release;
  const backend: ForgeBackend = {
    id: 'fake',
    secrets: () => [SECRET],
    gitAuth: async () => ({
      url: `file://${options.remote ?? '/nonexistent'}`,
      header: `Authorization: Bearer ${SECRET}`,
    }),
    ...(options.fork
      ? {
          forkTarget: async (issueUrl: string, title: string) => {
            calls.push(`fork:${issueUrl}:${title}`);
            return {
              auth: {
                url: options.fork!.remote.includes('://')
                  ? options.fork!.remote
                  : `file://${options.fork!.remote}`,
                header: `Authorization: Bearer ${SECRET}`,
              },
              branch: options.fork!.branch,
              projectId: 42,
              path: 'issue/x-123',
            };
          },
        }
      : {}),
    findOpenPr: async (head, fork) => {
      calls.push(`find:${head}${fork ? `@${fork.path}` : ''}`);
      if (options.failWith) throw new Error(options.failWith);
      return prs.find((p) => p.head === head);
    },
    createPr: async ({ head, base, title, fork }) => {
      calls.push(
        `create:${head}->${base}:${title}${fork ? `@${fork.path}` : ''}`,
      );
      if (options.createFail) throw new Error(options.createFail);
      const pr = {
        number: prs.length + 1,
        url: `https://forge/pr/${prs.length + 1}`,
        head,
        base,
        title,
        headSha: 'h',
      };
      prs.push(pr);
      return pr;
    },
    updatePr: async (pr, { title, base }) => {
      calls.push(`update:${pr.number}->${base}:${title}`);
      const updated = { ...pr, title, base };
      prs[prs.findIndex((p) => p.number === pr.number)] = updated;
      return updated;
    },
    openPrsWithBase: async (base) => prs.filter((p) => p.base === base),
    checks: async (ref, base, opts) => {
      calls.push(
        `checks:${ref}:${base}${opts?.allRuns ? ':all' : ''}${opts?.fork ? `@${opts.fork.path}` : ''}`,
      );
      return (
        (opts?.allRuns ? options.allChecks : undefined) ?? options.checks ?? []
      );
    },
    mergeBlocker: async () => options.blocker,
    merge: async (pr, o) => {
      calls.push(
        `merge:${pr.number}:${o.method}:${o.deleteSource}:${o.subject}\n${o.body}`,
      );
      // A merged PR is no longer open.
      const at = prs.findIndex((p) => p.number === pr.number);
      if (at >= 0) prs.splice(at, 1);
    },
    isMerged: async () => true,
    jobLog: async (jobId, maxBytes, fork) => {
      calls.push(`log:${jobId}:${maxBytes}${fork ? `@${fork.path}` : ''}`);
      return tail(options.log ?? '', maxBytes);
    },
    rerunFailed: async (runId, fork) => {
      calls.push(`rerun:${runId}${fork ? `@${fork.path}` : ''}`);
      return runId;
    },
    issueLabels: async (issueUrl) => {
      calls.push(`labels:${issueUrl}`);
      if (options.issueFail) throw new Error(options.issueFail);
      return options.labels ?? [];
    },
    updateIssueLabels: async (issueUrl, { add, remove }) => {
      calls.push(`relabel:${issueUrl}:+${add ?? ''}:-${remove.join(',')}`);
      return [add ?? ''];
    },
    addReviewers: async (pr, mails) => {
      calls.push(`reviewers:${pr.number}:${mails.join(',')}`);
      if (options.reviewersFail) throw new Error(options.reviewersFail);
      const refused = options.refused ?? [];
      return {
        requested: mails.filter((m) => !refused.includes(m)),
        skipped: mails
          .filter((m) => refused.includes(m))
          .map((mail) => ({ mail, reason: 'refused' })),
      };
    },
    commentIssue: async (issueUrl, body) => {
      calls.push(`comment:${issueUrl}:${body}`);
      if (options.issueFail) throw new Error(options.issueFail);
      return { id: 5, url: `${issueUrl}#note_5` };
    },
    release: async (tag) => {
      calls.push(`release:${tag}`);
      return release?.tag === tag ? release : undefined;
    },
    updateReleaseBody: async (r, body) => {
      calls.push(`release-body:${r.id}:${body}`);
      if (options.releaseFail) throw new Error(options.releaseFail);
      release = { ...r, body };
    },
    mergedHeads: async (head, base) => {
      calls.push(`merged:${head}->${base}`);
      return options.mergedHeads ?? [];
    },
  };
  return { backend, calls };
}

const RUN = {
  identifier: 'BB-7',
  branchName: 'feat/bb-7-work',
  baseBranch: 'next',
};

function request(
  args: Record<string, unknown>,
  worktreePath = '/nonexistent',
  ticket: ToolRequest['ticket'] = RUN,
  // The server copy at call time; by default it matches the run copy.
  current: ToolRequest['currentTicket'] | null = async () => ticket!,
): ToolRequest {
  return {
    worktreePath,
    ...(ticket ? { ticket } : {}),
    ...(current ? { currentTicket: current } : {}),
    args,
    signal: new AbortController().signal,
    logger: { debug() {}, info() {}, warn() {}, error() {} },
    callTool: async () => ({ text: '' }),
  };
}

const pr = (over: Partial<ForgePr> = {}): ForgePr => ({
  number: 1,
  url: 'https://forge/pr/1',
  head: 'feat/bb-7-work',
  base: 'next',
  title: 'feat(cli): forge tools',
  headSha: 'abc',
  ...over,
});

const row = (
  name: string,
  status: ForgeCheck['status'],
  required: boolean,
  over: Partial<ForgeCheck> = {},
): ForgeCheck => ({
  name,
  status,
  required,
  conclusion: null,
  run_id: null,
  job_id: null,
  run_started_at: null,
  job_status: null,
  started_at: null,
  step: null,
  ...over,
});

const green: ForgeCheck[] = [
  row('required', 'success', true),
  row('optional', 'failure', false),
];

const RULES = 'unavailable (403): Upgrade to GitHub Pro';
/** Checks of a forge that could not read the branch rules: every row is required. */
const noRules = (...rows: ForgeCheck[]): ForgeChecks =>
  Object.assign(rows, { rulesUnavailable: RULES });
const skipped = (name: string) =>
  row(name, 'success', true, { conclusion: 'skipped' });

describe('forge tools', () => {
  it('serves the ten tools through the preset', () => {
    expect(Object.keys(presetTools!.tools).sort()).toEqual([
      'forge_checks',
      'forge_fetch',
      'forge_issue_update',
      'forge_job_log',
      'forge_merge',
      'forge_pr_upsert',
      'forge_push',
      'forge_release_notes',
      'forge_rerun_failed',
      'forge_update_branch',
    ]);
  });

  it("hands the addon's resolved env to the backend factory", async () => {
    const home = mkdtempSync(join(tmpdir(), 'forge-env-'));
    const pkg = join(home, 'node_modules', 'fake-forge-backend');
    mkdirSync(pkg, { recursive: true });
    writeFileSync(
      join(pkg, 'package.json'),
      '{"name":"fake-forge-backend","type":"module","main":"index.js"}',
    );
    writeFileSync(
      join(pkg, 'index.js'),
      'export default async (_s, ctx) => { globalThis.forgeEnvSeen = ctx.env; throw new Error("stop"); };',
    );
    const env = {
      values: { BB_T: 'tok' },
      sources: { BB_T: 'shell' },
      searched: ['shell'],
    };
    await expect(
      loadForgeBackend({ backend: { use: 'fake-forge-backend' } }, home, env),
    ).rejects.toThrow(/stop/);
    expect((globalThis as { forgeEnvSeen?: unknown }).forgeEnvSeen).toEqual(
      env,
    );
  });

  it('fails closed without a backend', () => {
    expect(() => toolsFor({})).toThrow(
      /with\.backend\.use must name a forge backend/,
    );
    expect(() => toolsFor(undefined)).toThrow(/backend\.use/);
  });

  it('refuses a call without the run binding, and no tool accepts a base, target or ticket', async () => {
    const { backend, calls } = fakeBackend({});
    const tools = forgeTools({ backend: async () => backend, settings: {} });
    for (const name of Object.keys(FORGE_TOOL_DEFINITIONS)) {
      await expect(
        tools[name]!(
          request({ title: 'feat: x' }, '/nonexistent', { identifier: 'BB-7' }),
        ),
      ).rejects.toThrow(FORGE_NEEDS_RUN);
      for (const arg of ['base', 'target', 'ticket', 'base_branch'])
        expect(
          validateArgs(FORGE_TOOL_DEFINITIONS[name]!.input, { [arg]: 'main' })
            .ok,
        ).toBe(false);
    }
    expect(calls).toEqual([]);
  });

  it('forge_push refuses branches the run does not own, naming the pattern', async () => {
    const { backend } = fakeBackend({});
    const tools = forgeTools({ backend: async () => backend, settings: {} });
    for (const branch of [
      'main',
      'next',
      'feat/other',
      'feat/bb-7-workx',
      'feat/bb-7-work-',
    ])
      await expect(tools.forge_push!(request({ branch }))).rejects.toThrow(
        "only 'feat/bb-7-work' and 'feat/bb-7-work-<suffix>' may be used",
      );
  });

  it('forge_fetch and forge_push work on the clone through the backend remote', async () => {
    const f = gitFixture();
    const { backend } = fakeBackend({ remote: f.remote });
    const tools = forgeTools({ backend: async () => backend, settings: {} });
    const fetched = JSON.parse(
      (
        await tools.forge_fetch!(
          request({ branches: 'feat/bb-1-parent' }, f.clone),
        )
      ).text,
    );
    expect(fetched.fetched.map((r: { name: string }) => r.name)).toEqual([
      'next',
      'feat/bb-1-parent',
    ]);
    const pushed = JSON.parse(
      (await tools.forge_push!(request({}, f.clone))).text,
    );
    expect(f.remoteSha('feat/bb-7-work')).toBe(pushed.sha);
    expect(git(f.clone, 'rev-parse', 'feat/bb-7-work')).toBe(pushed.sha);
  });

  it('forge_pr_upsert refuses a bad title before any backend call', async () => {
    const { backend, calls } = fakeBackend({});
    let loads = 0;
    const tools = forgeTools({
      backend: async () => {
        loads++;
        return backend;
      },
      settings: {},
    });
    for (const title of ['Add stuff', 'Draft: feat: x'])
      await expect(tools.forge_pr_upsert!(request({ title }))).rejects.toThrow(
        /Conventional Commits/,
      );
    expect(calls).toEqual([]);
    expect(loads).toBe(0);
  });

  it('forge_pr_upsert creates into the derived base, then updates instead of creating again', async () => {
    const { backend, calls } = fakeBackend({});
    const tools = forgeTools({ backend: async () => backend, settings: {} });
    const first = JSON.parse(
      (
        await tools.forge_pr_upsert!(
          request({ title: 'feat: x', branch: 'feat/bb-7-work-2' }),
        )
      ).text,
    );
    expect(first).toMatchObject({ target: 'feat/bb-7-work', created: true });
    const second = JSON.parse(
      (
        await tools.forge_pr_upsert!(
          request({ title: 'feat(cli)!: y', branch: 'feat/bb-7-work-2' }),
        )
      ).text,
    );
    expect(second.created).toBe(false);
    expect(calls.filter((c) => c.startsWith('create'))).toEqual([
      'create:feat/bb-7-work-2->feat/bb-7-work:feat: x',
    ]);
    expect(calls).toContain('update:1->feat/bb-7-work:feat(cli)!: y');
  });

  it('forge_pr_upsert names a target branch the forge lacks, and passes other failures through', async () => {
    const f = gitFixture();
    const raw = '422 Validation Failed, field: base, code: invalid';
    const { backend } = fakeBackend({ remote: f.remote, createFail: raw });
    const tools = forgeTools({ backend: async () => backend, settings: {} });
    const upsert = (baseBranch: string) =>
      tools.forge_pr_upsert!(
        request({ title: 'feat: x' }, f.clone, { ...RUN, baseBranch }),
      );
    await expect(upsert('feat/bb-1-gone')).rejects.toThrow(
      "target branch 'feat/bb-1-gone' does not exist on the forge",
    );
    await expect(upsert('next')).rejects.toThrow(raw);
  });

  describe('forge_pr_upsert request_reviewers', () => {
    const reviewed = {
      ...RUN,
      reviewers: [
        { name: 'Ada', mail: 'ada@example.com' },
        { name: 'Bob' },
        { name: 'Cy', mail: 'cy@example.com' },
      ],
    };
    const upsert = async (
      backend: ForgeBackend,
      args: Record<string, unknown>,
    ) =>
      JSON.parse(
        (
          await forgeTools({ backend: async () => backend, settings: {} })
            .forge_pr_upsert!(request(args, '/nonexistent', reviewed))
        ).text,
      );

    it("requests the ticket's reviewers by mail and names every skip with its reason", async () => {
      const { backend, calls } = fakeBackend({ refused: ['cy@example.com'] });
      const result = await upsert(backend, {
        title: 'feat: x',
        request_reviewers: true,
      });
      expect(calls).toContain('reviewers:1:ada@example.com,cy@example.com');
      expect(result).toMatchObject({ created: true, number: 1 });
      expect(result.reviewers).toEqual({
        requested: ['Ada'],
        skipped: [
          { reviewer: 'Bob', reason: 'e-mail not readable' },
          { reviewer: 'Cy', reason: 'refused' },
        ],
      });
    });

    it('adds reviewers on the update of an open PR the same way', async () => {
      const { backend, calls } = fakeBackend({ prs: [pr()] });
      const result = await upsert(backend, {
        title: 'feat: x',
        request_reviewers: true,
      });
      expect(result.created).toBe(false);
      expect(calls).toContain('reviewers:1:ada@example.com,cy@example.com');
    });

    it('leaves reviewers untouched and the result unchanged without the flag', async () => {
      for (const flag of [undefined, false]) {
        const { backend, calls } = fakeBackend({});
        const result = await upsert(backend, {
          title: 'feat: x',
          ...(flag === undefined ? {} : { request_reviewers: flag }),
        });
        expect(calls.some((c) => c.startsWith('reviewers'))).toBe(false);
        expect(result).not.toHaveProperty('reviewers');
      }
    });

    it('reads the ticket once on a suffixed branch, for its base only', async () => {
      const { backend } = fakeBackend({});
      let reads = 0;
      await forgeTools({ backend: async () => backend, settings: {} })
        .forge_pr_upsert!(
        request(
          { title: 'feat: x', branch: 'feat/bb-7-work-alt' },
          '/nonexistent',
          reviewed,
          async () => {
            reads++;
            return reviewed;
          },
        ),
      );
      expect(reads).toBe(1);
    });

    it('still returns the PR when the forge fails, skipping every reviewer with the reason', async () => {
      const { backend } = fakeBackend({ reviewersFail: 'HTTP 502' });
      const result = await upsert(backend, {
        title: 'feat: x',
        request_reviewers: true,
      });
      expect(result).toMatchObject({
        created: true,
        url: 'https://forge/pr/1',
      });
      expect(result.reviewers.requested).toEqual([]);
      expect(result.reviewers.skipped).toEqual([
        { reviewer: 'Bob', reason: 'e-mail not readable' },
        { reviewer: 'Ada', reason: 'HTTP 502' },
        { reviewer: 'Cy', reason: 'HTTP 502' },
      ]);
    });
  });

  it("a deployment run opens and merges its branch into target_branch by that target's rule", async () => {
    const deploy = {
      identifier: 'BB-9',
      branchName: 'release/bb-9',
      baseBranch: 'next',
      targetBranch: 'main',
    };
    const settings = {
      merge: {
        main: { method: 'merge', delete_source: false },
        '*': { method: 'squash', delete_source: true },
      },
    };
    const { backend, calls } = fakeBackend({ checks: green });
    const tools = forgeTools({ backend: async () => backend, settings });
    const opened = JSON.parse(
      (
        await tools.forge_pr_upsert!(
          request({ title: 'chore(release): 1.2.3' }, '/nonexistent', deploy),
        )
      ).text,
    );
    expect(opened).toMatchObject({ target: 'main', created: true });
    const merged = JSON.parse(
      (await tools.forge_merge!(request({}, '/nonexistent', deploy))).text,
    );
    expect(merged).toMatchObject({
      into: 'main',
      method: 'merge',
      source_deleted: false,
    });
    expect(calls).toContain('create:release/bb-9->main:chore(release): 1.2.3');
    expect(calls).toContain(
      'merge:1:merge:false:chore(release): 1.2.3\nMerged-by: bakers.build\nref:BB-9',
    );
  });

  it("opens and merges into the ticket's target_branch as the server returns it at call time, not the run copy", async () => {
    // The run started without an environment; `prod` (branch main) was added mid-run.
    const atStart = {
      identifier: 'BB-9',
      branchName: 'release/bb-9',
      baseBranch: 'next',
      targetBranch: 'next',
    };
    const server = async () => ({ ...atStart, targetBranch: 'main' });
    const { backend, calls } = fakeBackend({ checks: green });
    const tools = forgeTools({ backend: async () => backend, settings: {} });
    const opened = JSON.parse(
      (
        await tools.forge_pr_upsert!(
          request(
            { title: 'chore(release): 1.2.3' },
            '/nonexistent',
            atStart,
            server,
          ),
        )
      ).text,
    );
    expect(opened).toMatchObject({ target: 'main', created: true });
    expect(calls).toContain('create:release/bb-9->main:chore(release): 1.2.3');
    const merged = JSON.parse(
      (await tools.forge_merge!(request({}, '/nonexistent', atStart, server)))
        .text,
    );
    expect(merged.into).toBe('main');
  });

  it("opens a ship's variant into base_branch by the server's target, so a source fix lands before the freeze", async () => {
    const atStart = {
      identifier: 'BB-9',
      branchName: 'release/bb-9',
      baseBranch: 'next',
      targetBranch: 'next',
    };
    const server = async () => ({ ...atStart, targetBranch: 'main' });
    const { backend, calls } = fakeBackend({});
    const tools = forgeTools({ backend: async () => backend, settings: {} });
    const opened = JSON.parse(
      (
        await tools.forge_pr_upsert!(
          request(
            { title: 'fix(server): x', branch: 'release/bb-9-fix' },
            '/nonexistent',
            atStart,
            server,
          ),
        )
      ).text,
    );
    expect(opened).toMatchObject({ target: 'next', created: true });
    expect(calls).toContain('create:release/bb-9-fix->next:fix(server): x');
  });

  it("forge_merge refuses a PR into the run copy's target once the server target moved", async () => {
    const { backend, calls } = fakeBackend({ prs: [pr()], checks: green });
    const tools = forgeTools({ backend: async () => backend, settings: {} });
    await expect(
      tools.forge_merge!(
        request({}, '/nonexistent', RUN, async () => ({
          ...RUN,
          targetBranch: 'main',
        })),
      ),
    ).rejects.toThrow(/targets 'next', but .* merges into 'main'/);
    expect(calls.some((c) => c.startsWith('merge:'))).toBe(false);
  });

  it('forge_pr_upsert retargets a PR still open into the old target, then forge_merge merges it', async () => {
    const { backend, calls } = fakeBackend({ prs: [pr()], checks: green });
    const tools = forgeTools({ backend: async () => backend, settings: {} });
    const server = async () => ({ ...RUN, targetBranch: 'main' });
    const updated = JSON.parse(
      (
        await tools.forge_pr_upsert!(
          request({ title: 'feat: x' }, '/nonexistent', RUN, server),
        )
      ).text,
    );
    expect(updated).toMatchObject({ target: 'main', created: false });
    expect(calls).toContain('update:1->main:feat: x');
    const merged = JSON.parse(
      (await tools.forge_merge!(request({}, '/nonexistent', RUN, server))).text,
    );
    expect(merged.into).toBe('main');
  });

  it('forge_pr_upsert and forge_merge refuse when the current ticket cannot be read, sending nothing', async () => {
    for (const current of [
      async () => {
        throw new Error('HTTP 503');
      },
      null,
    ]) {
      const { backend, calls } = fakeBackend({ prs: [pr()], checks: green });
      const tools = forgeTools({ backend: async () => backend, settings: {} });
      for (const call of [
        tools.forge_pr_upsert!(
          request({ title: 'feat: x' }, '/nonexistent', RUN, current),
        ),
        tools.forge_merge!(request({}, '/nonexistent', RUN, current)),
      ])
        await expect(call).rejects.toThrow(
          /current target_branch could not be read from the server.*nothing was sent/,
        );
      expect(calls).toEqual([]);
    }
  });

  it('forge_checks reports rows, required flags and the overall status of the PR head', async () => {
    const { backend, calls } = fakeBackend({
      prs: [pr()],
      checks: [...green, row('e2e', 'pending', true)],
    });
    const tools = forgeTools({ backend: async () => backend, settings: {} });
    const out = JSON.parse((await tools.forge_checks!(request({}))).text);
    expect(out).toMatchObject({ ref: 'abc', base: 'next', overall: 'pending' });
    expect(out.checks).toHaveLength(3);
    expect(calls).toContain('checks:abc:next');
    const any = JSON.parse(
      (await tools.forge_checks!(request({ ref: 'main' }))).text,
    );
    expect(any.ref).toBe('main');
    await tools.forge_checks!(request({ all_runs: true }));
    expect(calls).toContain('checks:abc:next:all');
  });

  it('forge_merge refuses: not owned, no PR, wrong target, bad title, conflict, required check not green', async () => {
    const cases: [
      Parameters<typeof fakeBackend>[0],
      Record<string, unknown>,
      RegExp,
    ][] = [
      [{ prs: [pr()] }, { branch: 'next' }, /not owned/],
      [{ prs: [] }, {}, /no open PR\/MR/],
      [
        { prs: [pr({ base: 'main' })] },
        {},
        /targets 'main', but .* merges into 'next'/,
      ],
      [{ prs: [pr({ title: 'Add stuff' })] }, {}, /Conventional Commits/],
      [{ prs: [pr()], blocker: 'merge conflict' }, {}, /merge conflict/],
      [
        {
          prs: [pr()],
          checks: [row('required', 'pending', true)],
        },
        {},
        /required \(pending\)/,
      ],
      [
        {
          prs: [pr()],
          checks: [row('required', 'failure', true)],
        },
        {},
        /required \(failure\)/,
      ],
      [
        {
          prs: [pr()],
          checks: [row('required', 'missing', true)],
        },
        {},
        /required \(missing\)/,
      ],
      [
        {
          prs: [pr()],
          checks: [row('required', 'success', true, { conclusion: 'skipped' })],
        },
        {},
        /required \(skipped\)/,
      ],
      [
        { prs: [pr()], checks: [row('build', 'failure', false)] },
        {},
        /no required checks reported/,
      ],
      [
        {
          prs: [pr()],
          checks: [
            row('ci', 'success', true),
            row('required', 'failure', false, { conclusion: 'failure' }),
          ],
        },
        {},
        /required \(failure\)/,
      ],
    ];
    for (const [options, args, error] of cases) {
      const { backend, calls } = fakeBackend(options);
      const tools = forgeTools({ backend: async () => backend, settings: {} });
      await expect(tools.forge_merge!(request(args))).rejects.toThrow(error);
      expect(calls.some((c) => c.startsWith('merge:'))).toBe(false);
    }
  });

  it('forge_checks says that the branch rules were unavailable, and only then', async () => {
    const result = async (checks: ForgeChecks) => {
      const { backend } = fakeBackend({ prs: [pr()], checks });
      const tools = forgeTools({ backend: async () => backend, settings: {} });
      return JSON.parse((await tools.forge_checks!(request({}))).text);
    };
    expect(await result(noRules(row('ci', 'success', true)))).toMatchObject({
      overall: 'success',
      rules: RULES,
    });
    expect(await result(noRules())).toMatchObject({
      overall: 'no_required_checks',
      rules: RULES,
      checks: [],
    });
    expect(await result(green)).not.toHaveProperty('rules');
  });

  const SHA = 'a'.repeat(40);
  const OTHER = 'b'.repeat(40);
  const merge = async (
    options: Parameters<typeof fakeBackend>[0],
    args: Record<string, unknown> = {},
  ) => {
    const { backend, calls } = fakeBackend({
      prs: [pr({ headSha: SHA })],
      ...options,
    });
    const tools = forgeTools({ backend: async () => backend, settings: {} });
    const error = await tools.forge_merge!(request(args)).then(
      () => undefined,
      (e: Error) => e.message,
    );
    return { error, merged: calls.some((c) => c.startsWith('merge:')) };
  };

  it('forge_merge judges every check when the branch rules are unavailable', async () => {
    expect(
      await merge({
        checks: noRules(row('build', 'success', true), skipped('deploy')),
      }),
    ).toEqual({ error: undefined, merged: true });

    const refused = await merge({
      checks: noRules(
        row('build', 'success', true),
        skipped('deploy'),
        row('lint', 'failure', true),
        row('e2e', 'pending', true),
      ),
    });
    expect(refused.merged).toBe(false);
    expect(refused.error).toMatch(
      /not green: lint \(failure\), e2e \(pending\)$/,
    );
  });

  it.each([
    ['plain', []],
    ['without branch rules', noRules()],
  ])('forge_merge merges a head without checks only when approved for that head (%s)', async (_, checks) => {
    const missing = await merge({ checks });
    expect(missing.merged).toBe(false);
    expect(missing.error).toContain(`${SHA} has no checks`);

    const other = await merge({ checks }, { approved_without_checks: OTHER });
    expect(other.merged).toBe(false);
    expect(other.error).toContain(SHA);
    expect(other.error).toContain(OTHER);

    expect(await merge({ checks }, { approved_without_checks: SHA })).toEqual({
      error: undefined,
      merged: true,
    });
  });

  it.each([
    [
      'a failed check',
      { checks: [row('ci', 'failure', true)] },
      /ci \(failure\)/,
    ],
    [
      'an optional check',
      { checks: [row('ci', 'success', false)] },
      /no required checks reported/,
    ],
    [
      'only checks of earlier runs',
      { checks: [], allChecks: [row('ci', 'success', true)] },
      /earlier runs: ci/,
    ],
  ])('forge_merge ignores the approval on a head with %s', async (_, options, error) => {
    const out = await merge(options, { approved_without_checks: SHA });
    expect(out.merged).toBe(false);
    expect(out.error).toMatch(error);
  });

  it('forge_merge accepts only a full SHA as approval', () => {
    const { input } = FORGE_TOOL_DEFINITIONS.forge_merge!;
    expect(validateArgs(input, { approved_without_checks: SHA })).toEqual(
      validateArgs(input, {}),
    );
    expect(validateArgs(input, { approved_without_checks: 'abc' })).not.toEqual(
      validateArgs(input, {}),
    );
  });

  it('forge_merge sends the rule explicitly with Merged-by and the final ref: line, and keeps a source others target', async () => {
    const settings = {
      merge: {
        main: { method: 'merge', delete_source: false },
        '*': { method: 'squash', delete_source: true },
      },
    };
    const one = fakeBackend({ prs: [pr()], checks: green });
    const out = JSON.parse(
      (
        await forgeTools({ backend: async () => one.backend, settings })
          .forge_merge!(request({}))
      ).text,
    );
    expect(out).toMatchObject({
      merged: true,
      into: 'next',
      method: 'squash',
      source_deleted: true,
    });
    expect(one.calls).toContain(
      'merge:1:squash:true:feat(cli): forge tools\nMerged-by: bakers.build\nref:BB-7',
    );

    const variant = pr({
      number: 2,
      url: 'https://forge/pr/2',
      head: 'feat/bb-7-work-2',
      base: 'feat/bb-7-work',
    });
    const kept = fakeBackend({ prs: [pr(), variant], checks: green });
    const keptOut = JSON.parse(
      (
        await forgeTools({ backend: async () => kept.backend, settings })
          .forge_merge!(request({}))
      ).text,
    );
    expect(keptOut).toMatchObject({
      source_deleted: false,
      source_kept_for: ['https://forge/pr/2'],
    });

    expect(mergeRule(settings, 'main')).toEqual({
      method: 'merge',
      delete_source: false,
    });
    expect(mergeRule({}, 'next')).toEqual({
      method: 'squash',
      delete_source: true,
    });
  });

  it('never returns the token in a result or an error', async () => {
    const failing = fakeBackend({ failWith: `401 for token ${SECRET}` });
    const tools = forgeTools({
      backend: async () => failing.backend,
      settings: {},
    });
    const err = await tools.forge_checks!(request({})).catch(
      (e: Error) => e.message,
    );
    expect(err).toContain('[redacted]');
    expect(err).not.toContain(SECRET);

    const f = gitFixture();
    const ok = fakeBackend({ remote: f.remote });
    const live = forgeTools({ backend: async () => ok.backend, settings: {} });
    const results = [
      (await live.forge_fetch!(request({}, f.clone))).text,
      (await live.forge_push!(request({}, f.clone))).text,
      await live.forge_push!(
        request({ branch: 'feat/bb-7-work-9' }, f.clone),
      ).catch((e: Error) => e.message),
    ];
    for (const text of results) expect(text).not.toContain(SECRET);
  });

  it('redacts a token the backend mints only during the call', async () => {
    const minted = 'ghs_MINTED_LATE';
    let token: string | undefined;
    const { backend } = fakeBackend({});
    const late: ForgeBackend = {
      ...backend,
      secrets: () => (token ? [token] : []),
      findOpenPr: async () => {
        token = minted;
        throw new Error(`401 for token ${minted}`);
      },
    };
    const tools = forgeTools({ backend: async () => late, settings: {} });
    const err = await tools.forge_checks!(request({})).catch(
      (e: Error) => e.message,
    );
    expect(err).toBe('401 for token [redacted]');
  });
});

const ISSUE = 'https://gitlab.example/acme/board/-/issues/4';
const ORIGIN_RUN = { ...RUN, issueUrl: ISSUE };
const LABELS: IssueLabel[] = [
  { name: 'doing', is_project_label: true },
  { name: 'review', is_project_label: false },
];

describe('forge tools in issue fork mode', () => {
  const ISSUE = {
    ...RUN,
    issueUrl: 'https://forge/issue/123',
    title: 'Fix it',
  };
  const BRANCH = '123-fix-it';
  function forked(forkRemote?: string) {
    const f = gitFixture();
    const fork = forkRemote ?? join(f.root, 'fork.git');
    if (!forkRemote) git(f.root, 'init', '--bare', '-q', '-b', 'main', fork);
    const forkSha = (branch: string) => {
      try {
        return git(
          f.root,
          '--git-dir',
          fork,
          'rev-parse',
          '--verify',
          '-q',
          `refs/heads/${branch}`,
        );
      } catch {
        return undefined;
      }
    };
    const { backend, calls } = fakeBackend({
      remote: f.remote,
      fork: { remote: fork, branch: BRANCH },
    });
    const tools = forgeTools({ backend: async () => backend, settings: {} });
    return { f, fork, forkSha, calls, tools };
  }

  it("forge_push pushes the ticket branch to the fork's issue branch, upstream untouched", async () => {
    const { f, forkSha, calls, tools } = forked();
    const pushed = JSON.parse(
      (await tools.forge_push!(request({}, f.clone, ISSUE))).text,
    );
    expect(forkSha(BRANCH)).toBe(pushed.sha);
    expect(f.remoteSha(RUN.branchName)).toBeUndefined();
    expect(calls).toContain('fork:https://forge/issue/123:Fix it');
  });

  it('forge_push into an unreachable fork names the fork, without the access hint', async () => {
    const { f, tools } = forked('/nonexistent/fork.git');
    const err = await tools.forge_push!(request({}, f.clone, ISSUE)).catch(
      (e: Error) => e,
    );
    expect(String(err)).toMatch(/pushing to issue fork issue\/x-123 failed/);
    expect(String(err)).not.toMatch(/Get push access/);
    expect(f.remoteSha(RUN.branchName)).toBeUndefined();
  });

  it('forge_push denied by the fork (403) names the fork and the push access step', async () => {
    const server = createServer((_req, res) => {
      res.statusCode = 403;
      res.end('denied');
    });
    await new Promise<void>((done) => server.listen(0, '127.0.0.1', done));
    try {
      const { port } = server.address() as AddressInfo;
      const { f, tools } = forked(`http://127.0.0.1:${port}/fork.git`);
      await expect(
        tools.forge_push!(request({}, f.clone, ISSUE)),
      ).rejects.toThrow(/issue fork issue\/x-123[\s\S]*Get push access/);
      expect(f.remoteSha(RUN.branchName)).toBeUndefined();
    } finally {
      server.close();
    }
  });

  it('forge_job_log reads a job of the fork', async () => {
    const { calls, tools } = forked();
    await tools.forge_job_log!(request({ job_id: 3 }, '/nonexistent', ISSUE));
    expect(calls).toContain('log:3:16384@issue/x-123');
  });

  it('forge_fetch fetches the base from upstream and the fork branch as origin/<ticket branch>', async () => {
    const { f, fork, forkSha, tools } = forked();
    git(
      f.clone,
      'push',
      '-q',
      `file://${fork}`,
      `origin/next:refs/heads/${BRANCH}`,
    );
    const fetched = JSON.parse(
      (await tools.forge_fetch!(request({}, f.clone, ISSUE))).text,
    );
    expect(fetched.fetched).toEqual([
      { name: 'next', sha: f.remoteSha('next') },
      { name: RUN.branchName, sha: forkSha(BRANCH) },
    ]);
    expect(git(f.clone, 'rev-parse', `origin/${RUN.branchName}`)).toBe(
      forkSha(BRANCH),
    );
  });

  it('forge_pr_upsert opens the MR from the fork branch, and a second run updates it', async () => {
    const { calls, tools } = forked();
    const first = JSON.parse(
      (
        await tools.forge_pr_upsert!(
          request({ title: 'feat: x' }, '/nonexistent', ISSUE),
        )
      ).text,
    );
    const second = JSON.parse(
      (
        await tools.forge_pr_upsert!(
          request({ title: 'feat: y' }, '/nonexistent', ISSUE),
        )
      ).text,
    );
    expect([first.created, second.created]).toEqual([true, false]);
    expect(calls.filter((c) => /^(find|create|update)/.test(c))).toEqual([
      `find:${BRANCH}@issue/x-123`,
      `create:${BRANCH}->next:feat: x@issue/x-123`,
      `find:${BRANCH}@issue/x-123`,
      'update:1->next:feat: y',
    ]);
  });

  it("forge_checks reads the fork MR's head through the fork", async () => {
    const { calls, tools } = forked();
    await tools.forge_pr_upsert!(
      request({ title: 'feat: x' }, '/nonexistent', ISSUE),
    );
    await tools.forge_checks!(request({}, '/nonexistent', ISSUE));
    expect(calls).toContain('checks:h:next@issue/x-123');
  });

  it('forge_merge refuses: upstream maintainers merge', async () => {
    const { calls, tools } = forked();
    await expect(
      tools.forge_merge!(request({}, '/nonexistent', ISSUE)),
    ).rejects.toThrow(/upstream maintainers merge drupal.org MRs/);
    expect(calls.some((c) => c.startsWith('merge'))).toBe(false);
  });

  it('a ticket without an origin uses the upstream remote even when the backend has fork mode', async () => {
    const { f, forkSha, calls, tools } = forked();
    const pushed = JSON.parse(
      (await tools.forge_push!(request({}, f.clone))).text,
    );
    expect(f.remoteSha(RUN.branchName)).toBe(pushed.sha);
    expect(forkSha(BRANCH)).toBeUndefined();
    expect(calls.some((c) => c.startsWith('fork:'))).toBe(false);
  });
});

describe('forge_issue_update', () => {
  const setup = (options: Parameters<typeof fakeBackend>[0] = {}) => {
    const fake = fakeBackend({ labels: LABELS, ...options });
    return {
      ...fake,
      tool: forgeTools({ backend: async () => fake.backend, settings: {} })
        .forge_issue_update!,
    };
  };

  it('refuses a ticket without an origin before any backend call', async () => {
    const { tool, calls } = setup();
    await expect(tool(request({ operation: 'list_labels' }))).rejects.toThrow(
      FORGE_NEEDS_ORIGIN,
    );
    expect(calls).toEqual([]);
  });

  it("acts on the origin the server returns at call time, else the run's own", async () => {
    const { tool, calls } = setup();
    const moved = 'https://gitlab.example/acme/board/-/issues/9';
    const out = JSON.parse(
      (
        await tool(
          request(
            { operation: 'list_labels' },
            '/nonexistent',
            ORIGIN_RUN,
            async () => ({
              ...ORIGIN_RUN,
              issueUrl: moved,
            }),
          ),
        )
      ).text,
    );
    expect(out).toEqual({ issue_url: moved, labels: LABELS });
    await tool(
      request({ operation: 'list_labels' }, '/nonexistent', ORIGIN_RUN, null),
    );
    expect(calls).toEqual([`labels:${moved}`, `labels:${ISSUE}`]);
  });

  it('update_labels sets and removes listed labels in one update', async () => {
    const { tool, calls } = setup();
    const out = JSON.parse(
      (
        await tool(
          request(
            { operation: 'update_labels', add: 'review', remove: ['doing'] },
            '/nonexistent',
            ORIGIN_RUN,
          ),
        )
      ).text,
    );
    expect(out).toEqual({ issue_url: ISSUE, labels: ['review'] });
    expect(calls).toEqual([
      `labels:${ISSUE}`,
      `relabel:${ISSUE}:+review:-doing`,
    ]);
  });

  it('update_labels refuses a name that is not listed exactly, and an empty change, writing nothing', async () => {
    const { tool, calls } = setup();
    const call = (args: Record<string, unknown>) =>
      tool(
        request(
          { operation: 'update_labels', ...args },
          '/nonexistent',
          ORIGIN_RUN,
        ),
      );
    await expect(call({ add: 'Review' })).rejects.toThrow(/Review/);
    await expect(call({ add: 'done', remove: ['doing'] })).rejects.toThrow(
      /done/,
    );
    await expect(call({})).rejects.toThrow(/add or remove/);
    await expect(call({ add: '', remove: [] })).rejects.toThrow(
      /add or remove/,
    );
    expect(calls.filter((c) => c.startsWith('relabel'))).toEqual([]);
  });

  it('update_labels writes nothing when the label list fails', async () => {
    const { tool, calls } = setup({ issueFail: 'GET labels answered 500' });
    await expect(
      tool(
        request(
          { operation: 'update_labels', add: 'review' },
          '/nonexistent',
          ORIGIN_RUN,
        ),
      ),
    ).rejects.toThrow(/500/);
    expect(calls).toEqual([`labels:${ISSUE}`]);
  });

  it('comment sends the body unchanged and returns id and URL; a blank body sends nothing', async () => {
    const { tool, calls } = setup();
    const body = '**Done** — see MR\n';
    const out = JSON.parse(
      (
        await tool(
          request({ operation: 'comment', body }, '/nonexistent', ORIGIN_RUN),
        )
      ).text,
    );
    expect(out).toEqual({ id: 5, url: `${ISSUE}#note_5` });
    await expect(
      tool(
        request(
          { operation: 'comment', body: ' \n\t' },
          '/nonexistent',
          ORIGIN_RUN,
        ),
      ),
    ).rejects.toThrow(/body/);
    expect(calls).toEqual([`comment:${ISSUE}:${body}`]);
  });

  it('comment reports a failed write once, redacting the token', async () => {
    const { tool, calls } = setup({
      issueFail: `POST notes answered 500 for ${SECRET}`,
    });
    const err = await tool(
      request({ operation: 'comment', body: 'x' }, '/nonexistent', ORIGIN_RUN),
    ).catch((e: Error) => e.message);
    expect(err).toBe('POST notes answered 500 for [redacted]');
    expect(calls).toEqual([`comment:${ISSUE}:x`]);
  });

  it('refuses an unknown operation', async () => {
    const { tool, calls } = setup();
    expect(
      validateArgs(FORGE_TOOL_DEFINITIONS.forge_issue_update!.input, {
        operation: 'delete',
      }).ok,
    ).toBe(false);
    await expect(
      tool(request({ operation: 'delete' }, '/nonexistent', ORIGIN_RUN)),
    ).rejects.toThrow(/operation/);
    expect(calls).toEqual([]);
  });
});

describe('forge_release_notes', () => {
  const SHIP = {
    identifier: 'BB-7',
    branchName: 'release/bb-7',
    baseBranch: 'next',
    targetBranch: 'main',
    type: 'ship',
  };
  const RELEASE: ForgeRelease = {
    id: 9,
    tag: 'v1.2.0',
    url: 'https://forge/releases/v1.2.0',
    body: 'old',
    sha: 'abc',
    immutable: true,
  };
  const own = { release: RELEASE, mergedHeads: ['abc'] };
  const call = async (
    options: Parameters<typeof fakeBackend>[0],
    args: Record<string, unknown>,
    current: ToolRequest['currentTicket'] | null = async () => SHIP,
  ) => {
    const { backend, calls } = fakeBackend(options);
    const tools = forgeTools({ backend: async () => backend, settings: {} });
    const out = await tools.forge_release_notes!(
      request({ tag: 'v1.2.0', ...args }, '/nonexistent', SHIP, current),
    ).then(
      (r) => ({ result: JSON.parse(r.text), error: '' }),
      (err: Error) => ({ result: undefined, error: err.message }),
    );
    return { ...out, calls };
  };

  it("replaces the text of the ticket's own release once and returns the saved text", async () => {
    const { result, calls } = await call(own, { body: 'new\n' });
    expect(result).toEqual({
      url: RELEASE.url,
      tag: 'v1.2.0',
      updated: true,
      body: 'new\n',
    });
    expect(calls).toEqual([
      'release:v1.2.0',
      'merged:release/bb-7->main',
      'release-body:9:new\n',
      'release:v1.2.0',
    ]);
  });

  it('returns the current text without a body and writes nothing', async () => {
    const { result, calls } = await call(own, {});
    expect(result).toEqual({
      url: RELEASE.url,
      tag: 'v1.2.0',
      updated: false,
      body: 'old',
    });
    expect(calls).toEqual(['release:v1.2.0', 'merged:release/bb-7->main']);
  });

  const refusals: {
    name: string;
    cause: RegExp;
    options?: Parameters<typeof fakeBackend>[0];
    current?: ToolRequest['currentTicket'] | null;
  }[] = [
    {
      name: 'a ticket the server no longer types ship',
      cause: /type 'feature'/,
      current: async () => ({ ...SHIP, type: 'feature' }),
    },
    {
      name: 'an unreadable ticket',
      cause: /could not be read.*HTTP 500/,
      current: async () => {
        throw new Error('HTTP 500');
      },
    },
    {
      name: 'a call without a server read',
      cause: /could not be read/,
      current: null,
    },
    {
      name: 'a missing release',
      cause: /no published release/,
      options: { mergedHeads: ['abc'] },
    },
    {
      name: 'a tag on another commit',
      cause: /abc.*not the head of a merged PR/,
      options: { ...own, mergedHeads: ['def'] },
    },
    {
      name: 'a PR that is not merged',
      cause: /not the head of a merged PR/,
      options: { release: RELEASE },
    },
  ];
  it.each(refusals)('refuses $name and changes nothing', async ({
    cause,
    options,
    current,
  }) => {
    const { error, calls } = await call(
      options ?? own,
      { body: 'new' },
      current,
    );
    expect(error).toMatch(cause);
    expect(error).toMatch(/nothing was changed$/);
    expect(calls.some((c) => c.startsWith('release-body'))).toBe(false);
  });

  it('refuses a blank body before any request', async () => {
    const { error, calls } = await call(own, { body: ' \n' });
    expect(error).toMatch(/blank.*nothing was changed$/);
    expect(calls).toEqual([]);
  });

  it('redacts a token in the error of a failed edit', async () => {
    const { error } = await call(
      { ...own, releaseFail: `answered 403 for ${SECRET}` },
      { body: 'new' },
    );
    expect(error).toBe('answered 403 for [redacted]');
  });
});

describe('forge_job_log', () => {
  it('reads 16384 bytes by default, clamps a larger ask to 262144 and reports it', async () => {
    const { backend, calls } = fakeBackend({ log: 'step 1\nexit code 2\n' });
    const tools = forgeTools({ backend: async () => backend, settings: {} });
    const first = JSON.parse(
      (await tools.forge_job_log!(request({ job_id: 9 }))).text,
    );
    expect(first).toEqual({
      job_id: 9,
      bytes: 19,
      truncated: false,
      max_bytes: 16384,
      log: 'step 1\nexit code 2\n',
    });
    const big = JSON.parse(
      (await tools.forge_job_log!(request({ job_id: 9, max_bytes: 1e7 }))).text,
    );
    expect(big.max_bytes).toBe(262144);
    expect(calls).toEqual(['log:9:16384', 'log:9:262144']);
  });

  it('refuses a job_id that is no positive integer before asking the forge', async () => {
    const { backend, calls } = fakeBackend({});
    const tools = forgeTools({ backend: async () => backend, settings: {} });
    for (const job_id of [undefined, 0, -3, 1.5, '9'])
      await expect(tools.forge_job_log!(request({ job_id }))).rejects.toThrow(
        /job_id/,
      );
    expect(calls).toEqual([]);
  });

  it('redacts a token inside the log', async () => {
    const { backend } = fakeBackend({ log: `curl -H "token ${SECRET}"\n` });
    const tools = forgeTools({ backend: async () => backend, settings: {} });
    const text = (await tools.forge_job_log!(request({ job_id: 9 }))).text;
    expect(text).toContain('[redacted]');
    expect(text).not.toContain(SECRET);
  });
});

describe('forge_rerun_failed', () => {
  /** A job row of CI run `run`, started at `started`. */
  const job = (
    name: string,
    status: ForgeCheck['status'],
    run: number,
    conclusion: string | null,
    started = '2026-01-01T00:00:00Z',
  ) =>
    row(name, status, true, {
      conclusion,
      run_id: run,
      job_id: run * 10,
      run_started_at: started,
    });
  const FAILED = [
    job('conductor', 'failure', 11, 'failure'),
    job('lint', 'success', 11, 'success'),
  ];
  const GREEN_NEWER = job(
    'docs',
    'success',
    12,
    'success',
    '2026-01-02T00:00:00Z',
  );

  /** The ticket branch on the forge at `next`'s commit, which is its head. */
  function setup(checks: ForgeCheck[], pushed = true) {
    const f = gitFixture();
    const head = f.remoteSha('next')!;
    if (pushed)
      git(
        f.root,
        '--git-dir',
        f.remote,
        'update-ref',
        `refs/heads/${RUN.branchName}`,
        head,
      );
    const { backend, calls } = fakeBackend({ remote: f.remote, checks });
    const tools = forgeTools({ backend: async () => backend, settings: {} });
    const rerun = (args: Record<string, unknown> = {}) =>
      tools.forge_rerun_failed!(request(args, f.clone));
    const reruns = () => calls.filter((c) => c.startsWith('rerun:'));
    return { head, calls, rerun, reruns };
  }

  it("reruns the newest run on the branch's current head and returns its run_id", async () => {
    const { head, calls, rerun } = setup(FAILED);
    expect(JSON.parse((await rerun()).text)).toEqual({
      branch: RUN.branchName,
      head_sha: head,
      run_id: 11,
      rerun: true,
    });
    expect(calls).toContain(`checks:${head}:next`);
    expect(calls.at(-1)).toBe('rerun:11');
  });

  it('reruns a run_id from forge_checks when the newest run is green, and the default refusal says to pass it', async () => {
    const { rerun, reruns } = setup([...FAILED, GREEN_NEWER]);
    await expect(rerun()).rejects.toThrow(
      /run 12 .*no failed or cancelled job \(docs: success\).*run_id/,
    );
    expect(JSON.parse((await rerun({ run_id: 11 })).text).run_id).toBe(11);
    expect(reruns()).toEqual(['rerun:11']);
  });

  it('counts a cancelled job as failed', async () => {
    const { rerun, reruns } = setup([
      job('pipeline', 'failure', 5, 'canceled'),
    ]);
    await rerun();
    expect(reruns()).toEqual(['rerun:5']);
  });

  it('refuses, sending no rerun, a branch it does not own', async () => {
    const { rerun, calls } = setup(FAILED);
    await expect(rerun({ branch: 'main' })).rejects.toThrow(
      "only 'feat/bb-7-work' and 'feat/bb-7-work-<suffix>' may be used",
    );
    expect(calls).toEqual([]);
  });

  it('refuses a run_id that is not a current run on the head', async () => {
    const { head, rerun, reruns } = setup(FAILED);
    await expect(rerun({ run_id: 99 })).rejects.toThrow(
      `run 99 is not a current run on 'feat/bb-7-work' at ${head}`,
    );
    await expect(rerun({ run_id: 1.5 })).rejects.toThrow(/run_id/);
    expect(reruns()).toEqual([]);
  });

  it('refuses a run still queued or in progress, naming its status', async () => {
    const { rerun, reruns } = setup([
      job('conductor', 'failure', 11, 'failure'),
      job('build', 'pending', 11, null),
    ]);
    await expect(rerun()).rejects.toThrow(
      /run 11 .*still queued or in progress \(conductor: failure, build: pending\)/,
    );
    expect(reruns()).toEqual([]);
  });

  it('judges a GitLab pipeline by its own row, so a waiting manual job does not block the rerun', async () => {
    const { rerun, reruns } = setup([
      { ...job('pipeline', 'failure', 5, 'failed'), job_id: null },
      job('test', 'failure', 5, 'failed'),
      job('deploy', 'pending', 5, 'manual'),
    ]);
    await rerun();
    expect(reruns()).toEqual(['rerun:5']);
  });

  it('refuses a head without a CI run; a commit status alone is none', async () => {
    const { head, rerun, reruns } = setup([row('ci/legacy', 'failure', true)]);
    await expect(rerun()).rejects.toThrow(
      `no CI run on 'feat/bb-7-work' at ${head}`,
    );
    expect(reruns()).toEqual([]);
  });

  it('refuses a branch that is not on the forge', async () => {
    const { rerun, calls } = setup(FAILED, false);
    await expect(rerun()).rejects.toThrow(
      /'feat\/bb-7-work' is not on the forge/,
    );
    expect(calls.some((c) => /^(checks|rerun):/.test(c))).toBe(false);
  });

  it("reruns an issue fork's run in the fork, reading the fork branch's head", async () => {
    const f = gitFixture();
    const fork = join(f.root, 'fork.git');
    git(f.root, 'init', '--bare', '-q', '-b', 'main', fork);
    git(
      f.clone,
      'push',
      '-q',
      `file://${fork}`,
      'origin/next:refs/heads/123-fix-it',
    );
    const { backend, calls } = fakeBackend({
      remote: f.remote,
      fork: { remote: fork, branch: '123-fix-it' },
      checks: FAILED,
    });
    const tools = forgeTools({ backend: async () => backend, settings: {} });
    const out = JSON.parse(
      (
        await tools.forge_rerun_failed!(
          request({}, f.clone, {
            ...RUN,
            issueUrl: 'https://forge/issue/123',
            title: 'Fix it',
          }),
        )
      ).text,
    );
    expect(out.head_sha).toBe(f.remoteSha('next'));
    expect(calls).toContain(`checks:${out.head_sha}:next@issue/x-123`);
    expect(calls.at(-1)).toBe('rerun:11@issue/x-123');
  });
});

describe('tail', () => {
  it('keeps a log within the limit unchanged', () => {
    expect(tail('a\nb\n', 10)).toEqual({
      text: 'a\nb\n',
      bytes: 4,
      truncated: false,
    });
  });

  it('keeps the last bytes from the first whole line', () => {
    expect(tail('first line\nsecond\nthird\n', 14)).toEqual({
      text: 'second\nthird\n',
      bytes: 24,
      truncated: true,
    });
  });

  it('keeps a whole line that starts exactly at the cut', () => {
    expect(tail('first line\nsecond\nthird\n', 13).text).toBe(
      'second\nthird\n',
    );
  });

  it('returns nothing rather than half a character', () => {
    expect(tail('a€', 1)).toEqual({ text: '', bytes: 4, truncated: true });
  });

  it('never starts inside a multi-byte character', () => {
    const out = tail('äöü€€€', 7);
    expect(out.truncated).toBe(true);
    expect(out.text).toBe('€€');
    expect(Buffer.byteLength(out.text)).toBeLessThanOrEqual(7);
  });
});

describe('overall', () => {
  it.each([
    [
      'failure',
      row('ci', 'failure', true, { conclusion: 'failure' }),
      'failure',
    ],
    [
      'cancelled',
      row('ci', 'failure', true, { conclusion: 'cancelled' }),
      'failure',
    ],
    [
      'timed_out',
      row('ci', 'failure', true, { conclusion: 'timed_out' }),
      'failure',
    ],
    [
      'skipped',
      row('ci', 'success', true, { conclusion: 'skipped' }),
      'failure',
    ],
    ['pending', row('ci', 'pending', true), 'pending'],
    ['missing', row('ci', 'missing', true), 'pending'],
  ] as const)('a required %s check is never success', (_, check, want) => {
    expect(overall([row('lint', 'success', true), check])).toBe(want);
  });

  it('reports no_required_checks, not success, when no check is required', () => {
    expect(overall([])).toBe('no_required_checks');
    expect(overall([row('build', 'success', false)])).toBe(
      'no_required_checks',
    );
  });

  it('counts a check named required as required even when unflagged', () => {
    expect(overall([row('required', 'failure', false)])).toBe('failure');
    expect(overall([row('required', 'success', false)])).toBe('success');
  });

  it.each([
    ['failure', [row('a', 'failure', true), row('b', 'pending', true)]],
    ['pending', [row('a', 'pending', true), skipped('b')]],
    ['success', [row('a', 'success', true), skipped('b')]],
    ['failure', [skipped('a'), skipped('b')]],
    ['failure', [row('a', 'success', true), skipped('required')]],
    ['no_required_checks', []],
  ] as const)('is %s without branch rules (case %#)', (want, rows) => {
    expect(overall(noRules(...rows))).toBe(want);
  });

  it('is success when every required check is green, whatever the others say', () => {
    expect(overall(green)).toBe('success');
  });
});

describe('forge tools for a run clone', () => {
  const ident = ['-c', 'user.name=t', '-c', 'user.email=t@example.test'];
  let cacheHome: string | undefined;
  afterEach(() => {
    if (cacheHome === undefined) delete process.env.XDG_CACHE_HOME;
    else process.env.XDG_CACHE_HOME = cacheHome;
  });

  /** The fixture's clone is the parent repository; the run works in its own clone of the ticket branch. */
  function cloned(target = 'next') {
    const f = gitFixture();
    // The parent is the operator's own repository: drop the fixture's planted
    // config there, so the marker proves only what the run's directory caused.
    for (const key of [
      'core.hooksPath',
      'core.fsmonitor',
      'core.sshCommand',
      'remote.origin.pushurl',
      `url.file://${f.evil}.insteadOf`,
    ])
      git(f.clone, 'config', '--unset', key);
    rmSync(join(f.clone, '.git/hooks'), { recursive: true });
    cacheHome = process.env.XDG_CACHE_HOME;
    process.env.XDG_CACHE_HOME = join(f.root, 'cache');
    const workspace = join(f.root, 'run-workspace');
    const record = createRunClone({
      parent: f.clone,
      workspace,
      branch: RUN.branchName,
      target,
    });
    saveRunClone(record);
    const run = (...args: string[]) =>
      git(
        workspace,
        `--git-dir=${record.gitDir}`,
        `--work-tree=${workspace}`,
        ...args,
      );
    const commit = (path: string) => {
      mkdirSync(join(workspace, path, '..'), { recursive: true });
      writeFileSync(join(workspace, path), 'run work');
      run('add', '-A');
      run(...ident, 'commit', '-qm', path);
      return run('rev-parse', 'HEAD');
    };
    // What a run could plant in its own Git directory.
    const plant = () => {
      const touch = `sh -c 'echo ran >> ${f.marker}'`;
      writeFileSync(
        join(record.gitDir, 'config'),
        `[core]\n\tfsmonitor = ${touch}\n\thooksPath = ${join(record.gitDir, 'hooks')}\n\tsshCommand = ${touch}\n`,
      );
      mkdirSync(join(record.gitDir, 'hooks'), { recursive: true });
      for (const hook of ['reference-transaction', 'pre-push', 'post-update'])
        writeFileSync(
          join(record.gitDir, 'hooks', hook),
          `#!/bin/sh\necho ran >> ${f.marker}\n`,
          { mode: 0o755 },
        );
    };
    const { backend } = fakeBackend({ remote: f.remote });
    const tools = forgeTools({ backend: async () => backend, settings: {} });
    return { f, workspace, record, run, commit, plant, tools };
  }

  it('forge_fetch fetches into the parent and refreshes the run origin refs without the run config', async () => {
    const { f, workspace, record, run, plant, tools } = cloned();
    const seed = join(f.root, 'seed');
    git(seed, 'checkout', '-q', 'next');
    const moved = f.commit(seed, 'moved-target');
    git(seed, 'push', '-q', `file://${f.remote}`, 'next');
    const ticket = run('rev-parse', 'HEAD');
    plant();

    const result = JSON.parse(
      (await tools.forge_fetch!(request({}, workspace))).text,
    );

    expect(result.fetched).toContainEqual({ name: 'next', sha: moved });
    expect(git(f.clone, 'rev-parse', 'origin/next')).toBe(moved);
    rmSync(join(record.gitDir, 'config'));
    rmSync(join(record.gitDir, 'hooks'), { recursive: true });
    expect(run('rev-parse', 'origin/next')).toBe(moved);
    expect(run('cat-file', '-t', moved)).toBe('commit');
    expect(run('rev-parse', 'HEAD')).toBe(ticket);
    expect(markerRan(f)).toBe(false);
  });

  it('forge_push transfers the run commits to the parent branch, then pushes it', async () => {
    const { f, workspace, record, run, commit, plant, tools } = cloned();
    const tip = commit('feature.txt');
    plant();

    const result = JSON.parse(
      (await tools.forge_push!(request({}, workspace))).text,
    );

    expect(result).toEqual({ branch: RUN.branchName, sha: tip });
    expect(git(f.clone, 'rev-parse', RUN.branchName)).toBe(tip);
    expect(f.remoteSha(RUN.branchName)).toBe(tip);
    expect(loadRunClone(workspace)?.expected).toBe(tip);
    rmSync(join(record.gitDir, 'config'));
    expect(run('rev-parse', `origin/${RUN.branchName}`)).toBe(tip);
    expect(markerRan(f)).toBe(false);
  });

  /** A run that pushed its commit, then amended it. */
  async function rewritten() {
    const c = cloned();
    const pushed = c.commit('feature.txt');
    await c.tools.forge_push!(request({}, c.workspace));
    c.run(...ident, 'commit', '-q', '--amend', '-m', 'reworded');
    return { ...c, pushed, tip: c.run('rev-parse', 'HEAD') };
  }
  /** Where the remote, the parent's ticket branch and the run clone record stand. */
  const positions = (f: ReturnType<typeof gitFixture>, workspace: string) => ({
    remote: f.remoteSha(RUN.branchName),
    parent: git(f.clone, 'rev-parse', RUN.branchName),
    record: loadRunClone(workspace)?.expected,
  });
  /** Someone else pushes a commit on top of the remote ticket branch. */
  const foreignPush = (f: ReturnType<typeof gitFixture>) => {
    const other = join(f.root, 'other');
    git(
      f.root,
      'clone',
      '-q',
      '-b',
      RUN.branchName,
      `file://${f.remote}`,
      other,
    );
    const sha = f.commit(other, 'foreign');
    git(other, 'push', '-q', 'origin', RUN.branchName);
    return sha;
  };
  const LEASE = { force_with_lease: true };

  it('forge_push with a lease replaces the remote branch after the run rewrote pushed commits', async () => {
    const { f, workspace, run, tip, tools } = await rewritten();

    const result = JSON.parse(
      (await tools.forge_push!(request(LEASE, workspace))).text,
    );

    expect(result).toEqual({ branch: RUN.branchName, sha: tip });
    expect(positions(f, workspace)).toEqual({
      remote: tip,
      parent: tip,
      record: tip,
    });
    expect(run('rev-parse', `origin/${RUN.branchName}`)).toBe(tip);
  });

  it('forge_push without a lease refuses rewritten commits, naming force_with_lease', async () => {
    const { f, workspace, tools } = await rewritten();
    const before = positions(f, workspace);

    const err = await tools.forge_push!(request({}, workspace)).catch(
      (e: Error) => e,
    );

    expect((err as Error).message).toContain('force_with_lease');
    expect((err as Error).message).not.toContain('merge-base');
    expect(positions(f, workspace)).toEqual(before);
  });

  it.each([
    ['not fetched', false, false, false],
    ['fetched', true, false, false],
    ['named as expected_sha', true, true, false],
    ['fetched, with nothing new in the run', true, false, true],
  ])("forge_push with a lease keeps someone else's pushed commit: %s", async (_case, fetched, named, idle) => {
    const { f, workspace, pushed, run, tools } = await rewritten();
    if (idle) run('reset', '-q', '--hard', pushed);
    const foreign = foreignPush(f);
    if (fetched) await tools.forge_fetch!(request({}, workspace));
    const before = positions(f, workspace);
    expect(before.remote).toBe(foreign);

    await expect(
      tools.forge_push!(
        request(
          { ...LEASE, ...(named ? { expected_sha: foreign } : {}) },
          workspace,
        ),
      ),
    ).rejects.toThrow(fetched ? /merge or rebase onto it/ : /failed to push/);

    expect(positions(f, workspace)).toEqual(before);
  });

  it.each([
    ['rewritten', false],
    ['unchanged', true],
  ])('forge_push with a lease refuses a ticket branch someone else moved in the parent (run %s)', async (_case, idle) => {
    const { f, workspace, pushed, run, tools } = await rewritten();
    if (idle) run('reset', '-q', '--hard', pushed);
    git(f.clone, 'checkout', '-q', RUN.branchName);
    git(f.clone, 'reset', '-q', '--hard', pushed);
    f.commit(f.clone, 'by-hand');
    const before = positions(f, workspace);

    await expect(tools.forge_push!(request(LEASE, workspace))).rejects.toThrow(
      /moved/,
    );

    expect(positions(f, workspace)).toEqual(before);
  });

  it('forge_push with a lease finishes a push whose answer was lost, after forge_fetch', async () => {
    const { f, workspace, run, tip, tools } = await rewritten();
    run('push', '-q', '--force', `file://${f.remote}`, RUN.branchName);

    await tools.forge_fetch!(request({}, workspace));
    await tools.forge_push!(request(LEASE, workspace));

    expect(positions(f, workspace)).toEqual({
      remote: tip,
      parent: tip,
      record: tip,
    });
  });

  const FIX = `${RUN.branchName}-fix`;
  /** A run with one commit on the suffix branch, made from origin/next as a ship's fix is. */
  function withFix() {
    const c = cloned();
    c.run('checkout', '-q', '-b', FIX, 'origin/next');
    return { ...c, tip: c.commit('fix.txt') };
  }

  it.each([
    'the suffix branch',
    'the ticket branch',
  ])('forge_push delivers a suffix branch of the run with HEAD on %s, moving no ticket branch', async (head) => {
    const { f, workspace, record, run, plant, tip, tools } = withFix();
    if (head === 'the ticket branch') run('checkout', '-q', RUN.branchName);
    const before = positions(f, workspace);
    plant();

    const result = JSON.parse(
      (await tools.forge_push!(request({ branch: FIX }, workspace))).text,
    );

    expect(result).toEqual({ branch: FIX, sha: tip });
    expect(f.remoteSha(FIX)).toBe(tip);
    expect(positions(f, workspace)).toEqual(before);
    rmSync(join(record.gitDir, 'config'));
    expect(run('rev-parse', `origin/${FIX}`)).toBe(tip);
    expect(markerRan(f)).toBe(false);
  });

  it("forge_push pushes the run's suffix commit and leaves a parent branch of that name alone", async () => {
    const { f, workspace, tip, tools } = withFix();
    git(f.clone, 'branch', FIX, 'origin/next');
    const stale = git(f.clone, 'rev-parse', FIX);

    await tools.forge_push!(request({ branch: FIX }, workspace));

    expect(f.remoteSha(FIX)).toBe(tip);
    expect(git(f.clone, 'rev-parse', FIX)).toBe(stale);
  });

  it('forge_push refuses a suffix branch the run does not have, naming it', async () => {
    const { f, workspace, tools } = cloned();
    git(f.clone, 'branch', FIX, 'origin/next');

    await expect(
      tools.forge_push!(request({ branch: FIX }, workspace)),
    ).rejects.toThrow(`the run has no branch '${FIX}'`);

    expect(f.remoteSha(FIX)).toBeUndefined();
  });

  it('forge_push transfers and pushes nothing for a run branch the ticket does not own', async () => {
    const { f, workspace, run, commit, tools } = cloned();
    run('checkout', '-q', '-b', 'feat/other');
    const tip = commit('other.txt');
    const refs = [git(f.clone, 'show-ref'), git(f.remote, 'show-ref')];

    await expect(
      tools.forge_push!(request({ branch: 'feat/other' }, workspace)),
    ).rejects.toThrow('may be used');

    expect([git(f.clone, 'show-ref'), git(f.remote, 'show-ref')]).toEqual(refs);
    expect(() => git(f.clone, 'cat-file', '-e', tip)).toThrow();
  });

  it('forge_push replaces a rewritten suffix branch only with a lease', async () => {
    const { f, workspace, run, tip, tools } = withFix();
    await tools.forge_push!(request({ branch: FIX }, workspace));
    run(...ident, 'commit', '-q', '--amend', '-m', 'reworded');

    await expect(
      tools.forge_push!(request({ branch: FIX }, workspace)),
    ).rejects.toThrow(/failed to push/);
    expect(f.remoteSha(FIX)).toBe(tip);

    await tools.forge_push!(request({ branch: FIX, ...LEASE }, workspace));
    expect(f.remoteSha(FIX)).toBe(run('rev-parse', 'HEAD'));
  });

  it('forge_push refuses a suffix commit with a submodule and leaves the remote alone', async () => {
    const { f, workspace, run, tip, tools } = withFix();
    run('update-index', '--add', '--cacheinfo', `160000,${tip},nested`);
    run(...ident, 'commit', '-qm', 'submodule');

    await expect(
      tools.forge_push!(request({ branch: FIX }, workspace)),
    ).rejects.toThrow(/submodules/);

    expect(f.remoteSha(FIX)).toBeUndefined();
  });

  it('brings one branch into production, then into development once the environment changes', async () => {
    const { f, workspace, run, commit } = cloned();
    const { backend, calls } = fakeBackend({ remote: f.remote, checks: green });
    const tools = forgeTools({ backend: async () => backend, settings: {} });
    // Development has work that production lacks.
    const seed = join(f.root, 'seed');
    git(seed, 'checkout', '-q', 'next');
    const development = f.commit(seed, 'development-only');
    git(seed, 'push', '-q', `file://${f.remote}`, 'next');
    const tip = commit('hotfix.txt');
    // base_branch is production throughout; only the environment moves the target.
    const hotfix = { ...RUN, baseBranch: 'main', targetBranch: 'main' };
    let targetBranch = 'main';
    const call = async (name: string, args: Record<string, unknown> = {}) =>
      JSON.parse(
        (
          await tools[name]!(
            request(args, workspace, hotfix, async () => ({
              ...hotfix,
              targetBranch,
            })),
          )
        ).text,
      );
    const title = 'fix: hotfix';

    await call('forge_push');
    expect((await call('forge_pr_upsert', { title })).target).toBe('main');
    expect((await call('forge_merge')).source_deleted).toBe(true);
    git(f.remote, 'update-ref', '-d', `refs/heads/${RUN.branchName}`);

    targetBranch = 'next';
    const updated = await call('forge_update_branch');
    expect(updated).toMatchObject({ target: development, sync: 'in_place' });
    // A new commit: production's green checks do not count for the second PR.
    expect(updated.resulting).not.toBe(tip);
    run('merge', '-q', '--ff-only', updated.resulting);
    expect((await call('forge_push')).sha).toBe(updated.resulting);
    const second = await call('forge_pr_upsert', { title });
    expect(second).toMatchObject({ target: 'next', created: true });
    expect((await call('forge_merge')).into).toBe('next');

    expect(calls.filter((c) => c.startsWith('create:'))).toEqual([
      `create:${RUN.branchName}->main:${title}`,
      `create:${RUN.branchName}->next:${title}`,
    ]);
  });

  it('continues on a conflict resolution a person pushed, protected changes included, and sees when nothing is left to merge', async () => {
    // As in a hotfix: the clone's target is production, the ticket's is development.
    const { f, workspace, run, commit } = cloned('main');
    const { backend } = fakeBackend({ remote: f.remote, checks: green });
    const tools = forgeTools({ backend: async () => backend, settings: {} });
    const hotfix = { ...RUN, baseBranch: 'main', targetBranch: 'main' };
    const call = async (name: string, args: Record<string, unknown> = {}) =>
      JSON.parse(
        (
          await tools[name]!(
            request(args, workspace, hotfix, async () => ({
              ...hotfix,
              targetBranch: 'next',
            })),
          )
        ).text,
      );
    const leftToMerge = () =>
      run('diff', '--name-only', 'origin/next', 'HEAD') !== '';
    const seed = join(f.root, 'seed');
    const remote = `file://${f.remote}`;
    moveTarget(f, '.bakers/provision.sh');
    moveTarget(f, 'lock');
    const tip = commit('lock');

    // The production merge deleted the branch: the conflict stop pushes it for the person.
    await expect(call('forge_update_branch')).rejects.toThrow(
      /conflicts in lock/,
    );
    expect(f.remoteSha(RUN.branchName)).toBeUndefined();
    expect((await call('forge_push')).sha).toBe(tip);

    // A person merges development into the ticket branch and resolves it.
    git(seed, 'fetch', '-q', remote, RUN.branchName);
    git(seed, 'checkout', '-q', '-b', 'resolve', 'FETCH_HEAD');
    git(seed, 'merge', '-q', '-X', 'ours', 'next', '-m', 'resolve');
    const resolution = git(seed, 'rev-parse', 'HEAD');
    git(seed, 'push', '-q', remote, `resolve:${RUN.branchName}`);

    // The rerun gets a fresh clone, whose target is production again.
    saveRunClone(
      createRunClone({
        parent: f.clone,
        workspace,
        branch: RUN.branchName,
        target: 'main',
      }),
    );
    await call('forge_fetch', { branches: 'next' });
    expect(run('rev-parse', 'HEAD')).toBe(tip);
    run('merge', '-q', '--ff-only', `origin/${RUN.branchName}`);
    expect((await call('forge_update_branch')).sync).toBe('none');
    expect(leftToMerge()).toBe(true);
    expect((await call('forge_push')).sha).toBe(resolution);
    const pr = await call('forge_pr_upsert', { title: 'fix: hotfix' });
    expect(pr).toMatchObject({ target: 'next', created: true });

    // Merged by hand as a squash without the ref: trailer.
    git(seed, 'checkout', '-q', 'next');
    git(seed, 'merge', '-q', '--squash', 'resolve');
    git(seed, 'commit', '-qm', 'merged by hand');
    git(seed, 'push', '-q', remote, 'next');
    const updated = await call('forge_update_branch');
    run('merge', '-q', '--ff-only', updated.resulting);
    expect(leftToMerge()).toBe(false);
  });

  it('forge_push pushes a commit that changes .bakers: no path is protected', async () => {
    const { f, workspace, commit, tools } = cloned();
    const tip = commit('.bakers/provision.sh');

    await tools.forge_push!(request({}, workspace));

    expect(f.remoteSha(RUN.branchName)).toBe(tip);
  });

  /** A new commit on the remote's target, as another merged ticket would add it. */
  function moveTarget(
    f: ReturnType<typeof gitFixture>,
    path = 'moved',
    target = 'next',
  ) {
    const seed = join(f.root, 'seed');
    git(seed, 'checkout', '-q', target);
    mkdirSync(join(seed, path, '..'), { recursive: true });
    writeFileSync(join(seed, path), `${path}\n`);
    git(seed, 'add', path);
    git(seed, 'commit', '-qm', path);
    git(seed, 'push', '-q', `file://${f.remote}`, target);
    return git(seed, 'rev-parse', 'HEAD');
  }

  const update = async (
    tools: ReturnType<typeof forgeTools>,
    workspace: string,
    current?: ToolRequest['currentTicket'],
  ) =>
    JSON.parse(
      (
        await tools.forge_update_branch!(
          request({}, workspace, RUN, current ?? (async () => RUN)),
        )
      ).text,
    );

  it('forge_update_branch merges the fetched target into the ticket branch and the run syncs in place', async () => {
    const { f, workspace, run, commit, tools } = cloned();
    const target = moveTarget(f);
    const tip = commit('feature.txt');
    const { backend, calls } = fakeBackend({ remote: f.remote });
    const live = forgeTools({ backend: async () => backend, settings: {} });

    const result = await update(live, workspace);

    expect(result).toMatchObject({
      branch: RUN.branchName,
      target_branch: 'next',
      previous: tip,
      target,
      noop: false,
      sync: 'in_place',
    });
    expect(git(f.clone, 'rev-parse', RUN.branchName)).toBe(result.resulting);
    expect(
      git(f.clone, 'rev-list', '--parents', '-n1', result.resulting).split(' '),
    ).toEqual([result.resulting, tip, target]);
    expect(f.remoteSha('next')).toBe(target);
    expect(f.remoteSha(RUN.branchName)).toBeUndefined();
    expect(calls).toEqual([]);
    expect(result.next).toContain(`git merge --ff-only ${result.resulting}`);

    run('merge', '--ff-only', '-q', result.resulting);
    expect(run('show', 'HEAD:moved')).toBe('moved');
    expect(run('show', 'HEAD:feature.txt')).toBe('run work');
    const pushed = JSON.parse(
      (await tools.forge_push!(request({}, workspace))).text,
    );
    expect(pushed.sha).toBe(result.resulting);
    expect(f.remoteSha(RUN.branchName)).toBe(result.resulting);
  });

  it('a sandbox run fetches, updates in place and pushes through its mounted Git directory; the stale host workspace stays untouched', async () => {
    const { f, workspace, record, tools } = cloned();
    saveRunClone({
      ...record,
      hostWorkspace: false,
    });
    // As in sbx: the work tree is on the VM disk, only the Git directory is shared.
    const vm = join(f.root, 'vm');
    mkdirSync(vm);
    writeFileSync(join(vm, '.git'), `gitdir: ${record.gitDir}\n`);
    const inside = (...args: string[]) => git(vm, ...args);
    inside('reset', '-q', '--hard');
    const stale = join(workspace, 'feature.txt');
    writeFileSync(stale, 'stale host file');
    const target = moveTarget(f);

    const fetched = JSON.parse(
      (await tools.forge_fetch!(request({}, workspace))).text,
    );
    expect(Object.keys(fetched)).toEqual(['fetched']);
    expect(inside('rev-parse', 'origin/next')).toBe(target);

    writeFileSync(join(vm, 'feature.txt'), 'run work');
    inside('add', '-A');
    inside(...ident, 'commit', '-qm', 'feature');
    const result = await update(tools, workspace);
    expect(result.sync).toBe('in_place');
    expect(result.next).toBe(
      `run git merge --ff-only ${result.resulting} before any further work, then validate and forge_push; if Git cannot write a read-only path, stop and report it to the developers`,
    );
    inside('merge', '--ff-only', '-q', result.resulting);
    expect(inside('show', 'HEAD:moved')).toBe('moved');

    const pushed = JSON.parse(
      (await tools.forge_push!(request({}, workspace))).text,
    );
    expect(pushed).toEqual({ branch: RUN.branchName, sha: result.resulting });
    expect(f.remoteSha(RUN.branchName)).toBe(result.resulting);
    expect(inside('rev-parse', `origin/${RUN.branchName}`)).toBe(
      result.resulting,
    );
    expect(readFileSync(stale, 'utf8')).toBe('stale host file');
  });

  it('forge_update_branch in fork mode merges the upstream target and continues the fork branch', async () => {
    const { f, workspace, run, commit } = cloned();
    const fork = join(f.root, 'fork.git');
    git(f.root, 'init', '--bare', '-q', '-b', 'main', fork);
    const target = moveTarget(f);
    const tip = commit('feature.txt');
    const { backend } = fakeBackend({
      remote: f.remote,
      fork: { remote: fork, branch: '123-fix-it' },
    });
    const live = forgeTools({ backend: async () => backend, settings: {} });
    const ISSUE = {
      ...RUN,
      issueUrl: 'https://forge/issue/123',
      title: 'Fix it',
    };
    const result = JSON.parse(
      (await live.forge_update_branch!(request({}, workspace, ISSUE))).text,
    );
    expect(result).toMatchObject({ previous: tip, target, sync: 'in_place' });
    run('merge', '--ff-only', '-q', result.resulting);
    const pushed = JSON.parse(
      (await live.forge_push!(request({}, workspace, ISSUE))).text,
    );
    expect(
      git(f.root, '--git-dir', fork, 'rev-parse', 'refs/heads/123-fix-it'),
    ).toBe(pushed.sha);
    expect(f.remoteSha(RUN.branchName)).toBeUndefined();
  });

  it("in fork mode a run continues someone else's issue branch: fetch says to merge it, then the push fast-forwards the fork", async () => {
    const { f, workspace, run, commit } = cloned();
    const fork = join(f.root, 'fork.git');
    git(f.root, 'init', '--bare', '-q', '-b', 'main', fork);
    const seed = join(f.root, 'seed');
    git(seed, 'checkout', '-q', '-b', 'theirs', 'next');
    const theirs = f.commit(seed, 'theirs');
    git(seed, 'push', '-q', `file://${fork}`, 'theirs:refs/heads/123-fix-it');
    commit('feature.txt');
    const { backend } = fakeBackend({
      remote: f.remote,
      fork: { remote: fork, branch: '123-fix-it' },
    });
    const live = forgeTools({ backend: async () => backend, settings: {} });
    const ISSUE = {
      ...RUN,
      issueUrl: 'https://forge/issue/123',
      title: 'Fix it',
    };

    const fetched = JSON.parse(
      (await live.forge_fetch!(request({}, workspace, ISSUE))).text,
    );
    expect(fetched.next).toContain(`git merge origin/${RUN.branchName}`);
    await expect(
      live.forge_update_branch!(request({}, workspace, ISSUE)),
    ).rejects.toThrow(`git merge origin/${RUN.branchName}`);
    run(...ident, 'merge', '-q', '--no-edit', `origin/${RUN.branchName}`);
    const pushed = JSON.parse(
      (await live.forge_push!(request({}, workspace, ISSUE))).text,
    );
    expect(
      git(f.root, '--git-dir', fork, 'rev-parse', 'refs/heads/123-fix-it'),
    ).toBe(pushed.sha);
    git(
      f.root,
      '--git-dir',
      fork,
      'merge-base',
      '--is-ancestor',
      theirs,
      pushed.sha,
    );
  });

  it('forge_update_branch is an explicit no-op when the target is already contained', async () => {
    const { f, workspace, record, run, tools } = cloned();

    const result = await update(tools, workspace);

    expect(result).toMatchObject({
      previous: record.expected,
      target: f.remoteSha('next'),
      resulting: record.expected,
      noop: true,
      sync: 'none',
    });
    expect(git(f.clone, 'rev-parse', RUN.branchName)).toBe(record.expected);
    expect(run('rev-parse', 'HEAD')).toBe(record.expected);
  });

  it("forge_update_branch merges the ticket's target as the server returns it at call time", async () => {
    const { f, workspace, tools } = cloned();
    const main = f.remoteSha('main');

    const result = await update(tools, workspace, async () => ({
      ...RUN,
      targetBranch: 'main',
    }));

    expect(result).toMatchObject({ target_branch: 'main', target: main });
    expect(f.remoteSha('next')).toBe(git(f.clone, 'rev-parse', 'origin/next'));
  });

  /** The run merges `ref`, resolves `clash.txt` and commits, as the conflict message says. */
  const resolveInRun = (
    run: (...args: string[]) => string,
    workspace: string,
    ref: string,
  ) => {
    expect(() => run(...ident, 'merge', '-q', ref)).toThrow();
    writeFileSync(join(workspace, 'clash.txt'), 'resolved');
    run('add', 'clash.txt');
    run(...ident, 'commit', '-qm', 'merge the target');
    return run('rev-parse', 'HEAD');
  };

  it('forge_update_branch refuses an ordinary conflict, changes nothing and tells the run to resolve it', async () => {
    const { f, workspace, run, commit, tools } = cloned();
    moveTarget(f, 'clash.txt');
    const tip = commit('clash.txt');

    const refusal = String(await update(tools, workspace).catch((e) => e));
    expect(refusal).toMatch(
      /conflicts in clash\.txt; nothing changed\. .*git merge origin\/next, resolve only these paths.*commit.*forge_push/,
    );
    expect(refusal).not.toContain('A developer with write access');

    expect(git(f.clone, 'rev-parse', RUN.branchName)).toBe(tip);
    expect(run('rev-parse', 'HEAD')).toBe(tip);
    expect(run('status', '--porcelain')).toBe('');
    expect(loadRunClone(workspace)?.expected).toBe(tip);
  });

  it('forge_update_branch lets the run resolve a conflict in .bakers, stopping only where Git cannot write', async () => {
    const { f, workspace, commit, tools } = cloned();
    commit('.bakers/provision.sh');
    moveTarget(f, '.bakers/provision.sh');

    const refusal = String(await update(tools, workspace).catch((e) => e));

    expect(refusal).toContain('The run can resolve this');
    expect(refusal).toContain(
      'If Git cannot write a read-only path, stop and report it to the developers',
    );
    expect(refusal).not.toContain('A developer with write access');
  });

  it.each([
    'next',
    'main',
  ])("forge_push takes the run's own merge of %s with its protected change after a conflict", async (target) => {
    const { f, workspace, run, commit, tools } = cloned();
    // `main` is not the base branch the clone recorded.
    moveTarget(f, '.bakers/provision.sh', target);
    moveTarget(f, 'clash.txt', target);
    commit('clash.txt');
    const current = async () => ({ ...RUN, targetBranch: target });
    await expect(update(tools, workspace, current)).rejects.toThrow(
      `git merge origin/${target}`,
    );
    const tip = resolveInRun(run, workspace, `origin/${target}`);

    const pushed = JSON.parse(
      (await tools.forge_push!(request({}, workspace))).text,
    );

    expect(pushed.sha).toBe(tip);
    expect(f.remoteSha(RUN.branchName)).toBe(tip);
    expect(git(f.clone, 'show', `${tip}:.bakers/provision.sh`)).toBe(
      '.bakers/provision.sh',
    );
  });

  it('a sandbox run resolves an ordinary conflict in its own work tree and pushes the protected target change', async () => {
    const { f, workspace, record, tools } = cloned();
    saveRunClone({
      ...record,
      hostWorkspace: false,
    });
    const vm = join(f.root, 'vm');
    mkdirSync(vm);
    writeFileSync(join(vm, '.git'), `gitdir: ${record.gitDir}\n`);
    const inside = (...args: string[]) => git(vm, ...args);
    inside('reset', '-q', '--hard');
    writeFileSync(join(vm, 'clash.txt'), 'run work');
    inside('add', '-A');
    inside(...ident, 'commit', '-qm', 'clash');
    moveTarget(f, '.bakers/provision.sh');
    const target = moveTarget(f, 'clash.txt');

    await expect(update(tools, workspace)).rejects.toThrow(
      'run git merge origin/next',
    );
    expect(inside('rev-parse', 'origin/next')).toBe(target);
    const tip = resolveInRun(inside, vm, 'origin/next');

    await tools.forge_push!(request({}, workspace));
    expect(f.remoteSha(RUN.branchName)).toBe(tip);
  });

  it.each([
    ['changed', 'work'],
    ['untracked', 'new.txt'],
  ])('forge_update_branch refuses %s work and changes nothing', async (_, path) => {
    const { f, workspace, record, tools } = cloned();
    moveTarget(f);
    writeFileSync(join(workspace, path), 'uncommitted');

    await expect(update(tools, workspace)).rejects.toThrow(
      new RegExp(`uncommitted work in the run \\(${path}\\)`),
    );

    expect(git(f.clone, 'rev-parse', RUN.branchName)).toBe(record.expected);
  });

  it('forge_update_branch refuses a ticket branch pushed elsewhere or moved since the run started', async () => {
    const { f, workspace, record, tools } = cloned();
    moveTarget(f);
    git(f.clone, 'push', '-q', `file://${f.remote}`, RUN.branchName);
    const elsewhere = join(f.root, 'elsewhere');
    git(f.root, 'clone', '-q', `file://${f.remote}`, elsewhere);
    git(elsewhere, 'checkout', '-q', RUN.branchName);
    f.commit(elsewhere, 'foreign');
    git(elsewhere, 'push', '-q', 'origin', RUN.branchName);

    await expect(update(tools, workspace)).rejects.toThrow(
      /has commits .* lacks .*nothing changed/,
    );
    expect(git(f.clone, 'rev-parse', RUN.branchName)).toBe(record.expected);

    git(
      f.clone,
      'update-ref',
      `refs/heads/${RUN.branchName}`,
      f.remoteSha(RUN.branchName)!,
    );
    const moved = git(f.clone, 'rev-parse', RUN.branchName);
    await expect(update(tools, workspace)).rejects.toThrow(
      /moved to .* since the run last synced .*nothing changed/,
    );
    expect(git(f.clone, 'rev-parse', RUN.branchName)).toBe(moved);
  });

  it('forge_update_branch merges a target change in .bakers in place', async () => {
    const { f, workspace, run, tools } = cloned();
    moveTarget(f, '.bakers/provision.sh');

    const result = await update(tools, workspace);

    expect(result.sync).toBe('in_place');
    expect(result.next).toContain('stop and report');
    expect(result.next).not.toContain('bakers_run_cancel');
    run('merge', '-q', '--ff-only', result.resulting);
    const pushed = JSON.parse(
      (await tools.forge_push!(request({}, workspace))).text,
    );
    expect(pushed.sha).toBe(result.resulting);
  });

  it('forge_push refuses a run that has not synced an in-place update', async () => {
    const { f, workspace, tools } = cloned();
    moveTarget(f);
    const result = await update(tools, workspace);

    await expect(tools.forge_push!(request({}, workspace))).rejects.toThrow(
      `git merge --ff-only ${result.resulting}`,
    );
    expect(f.remoteSha(RUN.branchName)).toBeUndefined();
  });

  it('forge_update_branch runs no run-planted hook, config or merge driver and never returns the token', async () => {
    const { f, workspace, commit, plant, tools } = cloned();
    moveTarget(f, 'driven.txt');
    writeFileSync(
      join(workspace, '.gitattributes'),
      '* merge=evil filter=evil\n',
    );
    commit('driven.txt');
    plant();
    git(
      f.clone,
      'config',
      'merge.evil.driver',
      `sh -c 'echo ran >> ${f.marker}'`,
    );

    const text = await tools.forge_update_branch!(request({}, workspace))
      .then((r) => r.text)
      .catch((e: Error) => e.message);

    expect(text).not.toContain(SECRET);
    expect(markerRan(f)).toBe(false);
  });

  it('forge_update_branch refuses a checkout that is no run clone and a call without the run binding', async () => {
    const f = gitFixture();
    const { backend, calls } = fakeBackend({ remote: f.remote });
    const tools = forgeTools({ backend: async () => backend, settings: {} });
    const refs = git(f.clone, 'show-ref');
    await expect(
      tools.forge_update_branch!(request({}, f.worktree)),
    ).rejects.toThrow(
      /serves isolated run clones.*merge origin\/<target> locally/,
    );
    await expect(
      tools.forge_update_branch!(request({}, f.clone, { identifier: 'BB-7' })),
    ).rejects.toThrow(FORGE_NEEDS_RUN);
    expect(git(f.clone, 'show-ref')).toBe(refs);
    expect(calls).toEqual([]);
  });
});
