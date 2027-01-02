import { mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import factory from '../src/index.js';

const SETTINGS = { project: 'acme/shop', token: 'glpat-SECRET' };
const P = '/api/v4/projects/acme%2Fshop';

type Route = (url: URL) => unknown;

function fakeFetch(routes: Record<string, Route>) {
  const calls: {
    method: string;
    path: string;
    body?: Record<string, unknown>;
    token?: string;
  }[] = [];
  const doFetch = (async (input: string, init: RequestInit = {}) => {
    const url = new URL(input);
    const method = init.method ?? 'GET';
    calls.push({
      method,
      path: url.pathname + url.search,
      ...(init.body ? { body: JSON.parse(String(init.body)) } : {}),
      token:
        new Headers(init.headers)
          .get('authorization')
          ?.replace(/^Bearer /, '') ?? undefined,
    });
    const route = routes[`${method} ${url.pathname.replace(P, '')}`];
    if (!route) return new Response('not found', { status: 404 });
    const out = route(url);
    if (out instanceof Response) return out;
    return typeof out === 'string' ? new Response(out) : Response.json(out);
  }) as typeof fetch;
  return { doFetch, calls };
}

const MR = {
  iid: 9,
  web_url: 'https://gitlab.com/acme/shop/-/merge_requests/9',
  source_branch: 'feat/bb-7-work',
  target_branch: 'develop',
  title: 'feat: x',
  sha: 'abc',
  state: 'opened',
  has_conflicts: false,
  detailed_merge_status: 'mergeable',
  force_remove_source_branch: false,
};
const PR = {
  number: 9,
  url: MR.web_url,
  head: MR.source_branch,
  base: 'develop',
  title: 'feat: x',
  headSha: 'abc',
};

describe('forge-gitlab', () => {
  it('needs a project and a token, from token or token_env', async () => {
    await expect(factory({ token: 't' }, { home: '/h' })).rejects.toThrow(
      /project/,
    );
    await expect(factory({ project: 'a/b' }, { home: '/h' })).rejects.toThrow(
      /token or token_env/,
    );
  });

  const SEARCHED = [
    'shell',
    '/h/.bakers/envs/project/.bakers-bakers.env',
    '/h/.bakers/.bakers.env',
  ];
  const envOf = (values: Record<string, string>) => ({
    values,
    sources: {},
    searched: SEARCHED,
  });

  it("takes token_env's value from the env core resolved, not process.env", async () => {
    delete process.env.BB_DRUPALCODE_TOKEN;
    const b = await factory(
      { project: 'a/b', token_env: 'BB_DRUPALCODE_TOKEN' },
      { home: '/h', env: envOf({ BB_DRUPALCODE_TOKEN: 'glpat-ENV' }) },
    );
    expect(b.secrets()).toEqual([
      'glpat-ENV',
      Buffer.from('oauth2:glpat-ENV').toString('base64'),
    ]);
  });

  it('names the variable and the files searched when token_env is set nowhere, no value', async () => {
    process.env.BB_DRUPALCODE_TOKEN = 'glpat-PROCESS';
    try {
      const failure = factory(
        { project: 'a/b', token_env: 'BB_DRUPALCODE_TOKEN' },
        { home: '/h', env: envOf({}) },
      );
      await expect(failure).rejects.toThrow(
        /BB_DRUPALCODE_TOKEN.*shell.*\.bakers\.env/,
      );
      await expect(failure).rejects.not.toThrow(/glpat/);
    } finally {
      delete process.env.BB_DRUPALCODE_TOKEN;
    }
  });

  it('prefers token over a token_env that is set nowhere', async () => {
    const b = await factory(
      { project: 'a/b', token: 'glpat-FIXED', token_env: 'BB_GONE' },
      { home: '/h', env: envOf({}) },
    );
    expect(b.secrets()[0]).toBe('glpat-FIXED');
  });

  it('authenticates git with an oauth2 basic header on the configured project URL', async () => {
    const b = await factory(
      { ...SETTINGS, url: 'https://git.example.test/' },
      { home: '/h' },
    );
    expect(await b.gitAuth()).toEqual({
      url: 'https://git.example.test/acme/shop.git',
      header: `Authorization: Basic ${Buffer.from('oauth2:glpat-SECRET').toString('base64')}`,
    });
  });

  it("with auth 'glab' takes the conductor's glab login token for the configured host and keeps it in secrets", async () => {
    const bin = mkdtempSync(join(tmpdir(), 'fake-glab-'));
    writeFileSync(
      join(bin, 'glab'),
      '#!/bin/sh\n[ "$*" = "config get token --host git.example.test" ] && echo glab-LOGIN\n',
      { mode: 0o755 },
    );
    const path = process.env.PATH;
    process.env.PATH = `${bin}:${path}`;
    try {
      const f = fakeFetch({ 'GET /merge_requests': () => [MR] });
      const b = await factory(
        { project: 'acme/shop', url: 'https://git.example.test', auth: 'glab' },
        { home: '/h', fetch: f.doFetch },
      );
      expect((await b.findOpenPr('feat/bb-7-work'))?.number).toBe(9);
      expect(f.calls.at(-1)?.token).toBe('glab-LOGIN');
      expect((await b.gitAuth()).header).toBe(
        `Authorization: Basic ${Buffer.from('oauth2:glab-LOGIN').toString('base64')}`,
      );
      expect(b.secrets()).toContain('glab-LOGIN');
    } finally {
      process.env.PATH = path;
    }
  });

  it("rejects auth 'glab' when glab has no token for the host", async () => {
    const bin = mkdtempSync(join(tmpdir(), 'fake-glab-'));
    writeFileSync(join(bin, 'glab'), '#!/bin/sh\n', { mode: 0o755 });
    const path = process.env.PATH;
    process.env.PATH = `${bin}:${path}`;
    try {
      const b = await factory(
        { project: 'acme/shop', auth: 'glab' },
        { home: '/h', fetch: fakeFetch({}).doFetch },
      );
      await expect(b.findOpenPr('x')).rejects.toThrow(/glab auth login/);
    } finally {
      process.env.PATH = path;
    }
  });

  it('finds, creates and updates MRs with a Bearer token', async () => {
    const f = fakeFetch({
      'GET /merge_requests': (url) =>
        url.searchParams.get('source_branch') === 'feat/bb-7-work' ||
        url.searchParams.get('target_branch') === 'develop'
          ? [MR]
          : [],
      'POST /merge_requests': () => MR,
      'PUT /merge_requests/9': () => ({ ...MR, title: 'feat: y' }),
    });
    const b = await factory(SETTINGS, { home: '/h', fetch: f.doFetch });
    expect(await b.findOpenPr('feat/bb-7-work')).toEqual(PR);
    expect(await b.findOpenPr('feat/other')).toBeUndefined();
    await b.createPr({
      head: 'feat/bb-7-work',
      base: 'develop',
      title: 'feat: x',
      body: 'd',
    });
    expect(f.calls.find((c) => c.method === 'POST')?.body).toEqual({
      source_branch: 'feat/bb-7-work',
      target_branch: 'develop',
      title: 'feat: x',
      description: 'd',
    });
    expect(
      (await b.updatePr(PR, { title: 'feat: y', body: '', base: 'main' }))
        .title,
    ).toBe('feat: y');
    expect(f.calls.find((c) => c.method === 'PUT')?.body).toEqual({
      title: 'feat: y',
      description: '',
      target_branch: 'main',
    });
    expect(await b.openPrsWithBase('develop')).toHaveLength(1);
    expect(f.calls.every((c) => c.token === 'glpat-SECRET')).toBe(true);
  });

  it('requires the pipeline and every job that may not fail, and writes nothing', async () => {
    const f = fakeFetch({
      'GET /pipelines': () => [
        {
          id: 77,
          status: 'running',
          started_at: '2026-11-14T10:00:00Z',
          created_at: '2026-11-14T09:59:00Z',
        },
      ],
      'GET /pipelines/77/jobs': () => [
        {
          id: 1,
          name: 'lint',
          status: 'success',
          allow_failure: false,
          started_at: '2026-11-14T10:00:01Z',
        },
        { id: 2, name: 'gate', status: 'manual', allow_failure: false },
        {
          id: 3,
          name: 'flaky',
          status: 'failed',
          allow_failure: true,
          started_at: '2026-11-14T10:00:03Z',
        },
        {
          id: 4,
          name: 'e2e',
          status: 'canceled',
          allow_failure: false,
          started_at: '2026-11-14T10:00:04Z',
        },
        { id: 5, name: 'docs', status: 'skipped', allow_failure: false },
        {
          id: 6,
          name: 'image',
          status: 'running',
          allow_failure: false,
          started_at: '2026-11-14T10:00:06Z',
        },
      ],
    });
    const b = await factory(SETTINGS, { home: '/h', fetch: f.doFetch });
    const run = { run_id: 77, run_started_at: '2026-11-14T10:00:00Z' };
    expect(await b.checks('a'.repeat(40), 'develop')).toEqual([
      {
        name: 'pipeline',
        status: 'pending',
        required: true,
        conclusion: 'running',
        job_id: null,
        job_status: null,
        started_at: null,
        step: null,
        ...run,
      },
      {
        name: 'lint',
        status: 'success',
        required: true,
        conclusion: 'success',
        job_id: 1,
        job_status: 'completed',
        started_at: '2026-11-14T10:00:01Z',
        step: null,
        ...run,
      },
      {
        name: 'gate',
        status: 'pending',
        required: true,
        conclusion: 'manual',
        job_id: 2,
        job_status: 'queued',
        started_at: null,
        step: null,
        ...run,
      },
      {
        name: 'flaky',
        status: 'failure',
        required: false,
        conclusion: 'failed',
        job_id: 3,
        job_status: 'completed',
        started_at: '2026-11-14T10:00:03Z',
        step: null,
        ...run,
      },
      {
        name: 'e2e',
        status: 'failure',
        required: true,
        conclusion: 'canceled',
        job_id: 4,
        job_status: 'completed',
        started_at: '2026-11-14T10:00:04Z',
        step: null,
        ...run,
      },
      // overall() fails a required check whose conclusion is skipped.
      {
        name: 'docs',
        status: 'success',
        required: true,
        conclusion: 'skipped',
        job_id: 5,
        job_status: 'completed',
        started_at: null,
        step: null,
        ...run,
      },
      {
        name: 'image',
        status: 'pending',
        required: true,
        conclusion: 'running',
        job_id: 6,
        job_status: 'in_progress',
        started_at: '2026-11-14T10:00:06Z',
        step: null,
        ...run,
      },
    ]);
    expect(f.calls[0]!.path).toContain(`sha=${'a'.repeat(40)}`);
    expect(f.calls.every((c) => c.method === 'GET')).toBe(true);

    const none = fakeFetch({ 'GET /pipelines': () => [] });
    const empty = await factory(SETTINGS, { home: '/h', fetch: none.doFetch });
    expect(await empty.checks('feat/bb-7-work', 'develop')).toEqual([
      {
        name: 'pipeline',
        status: 'missing',
        required: true,
        conclusion: null,
        run_id: null,
        job_id: null,
        run_started_at: null,
        job_status: null,
        started_at: null,
        step: null,
      },
    ]);
    expect(none.calls[0]!.path).toContain('ref=feat%2Fbb-7-work');
  });

  it('reads the tail of a job trace and refuses a job outside the project', async () => {
    const f = fakeFetch({ 'GET /jobs/9/trace': () => 'one\ntwo\n' });
    const b = await factory(SETTINGS, { home: '/h', fetch: f.doFetch });
    expect(await b.jobLog(9, 100)).toEqual({
      text: 'one\ntwo\n',
      bytes: 8,
      truncated: false,
    });
    await expect(b.jobLog(8, 100)).rejects.toThrow(
      'job 8 is not a job of acme/shop',
    );
  });

  it('retries the failed jobs of a pipeline and returns the id the answer names', async () => {
    const f = fakeFetch({
      'POST /pipelines/5/retry': () => ({ id: 5, status: 'pending' }),
    });
    const b = await factory(SETTINGS, { home: '/h', fetch: f.doFetch });
    expect(await b.rerunFailed(5)).toBe(5);
    expect(f.calls.at(-1)).toMatchObject({
      method: 'POST',
      path: `${P}/pipelines/5/retry`,
    });
  });

  it('blocks on conflicts, sends squash and source deletion explicitly, and blocks a stored force_remove_source_branch it must not honour', async () => {
    let mr: Record<string, unknown> = { ...MR, has_conflicts: true };
    const f = fakeFetch({
      'GET /merge_requests/9': () => mr,
      'PUT /merge_requests/9/merge': () => {
        mr = { ...mr, state: 'merged' };
        return mr;
      },
    });
    const b = await factory(SETTINGS, { home: '/h', fetch: f.doFetch });
    expect(await b.mergeBlocker(PR)).toMatch(/conflict/);
    mr = { ...MR, detailed_merge_status: 'checking' };
    expect(await b.mergeBlocker(PR)).toMatch(/not computed yet/);
    mr = { ...MR };
    expect(await b.mergeBlocker(PR)).toBeUndefined();

    await b.merge(PR, {
      method: 'squash',
      deleteSource: true,
      subject: 'feat: x',
      body: 'Merged-by: bakers.build\nref:BB-7',
    });
    expect(f.calls.find((c) => c.method === 'PUT')?.body).toEqual({
      squash: true,
      should_remove_source_branch: true,
      sha: 'abc',
      squash_commit_message: 'feat: x\n\nMerged-by: bakers.build\nref:BB-7',
    });
    expect(await b.isMerged(PR)).toBe(true);

    mr = { ...MR, force_remove_source_branch: true };
    const before = f.calls.length;
    await expect(
      b.merge(PR, {
        method: 'merge',
        deleteSource: false,
        subject: 'feat: x',
        body: 'ref:BB-7',
      }),
    ).rejects.toThrow(/force_remove_source_branch/);
    expect(f.calls.slice(before).some((c) => c.method === 'PUT')).toBe(false);
  });

  describe('addReviewers', () => {
    const users = (url: URL) =>
      ({
        'ada@example.com': [
          { id: 3, public_email: 'other@example.com' },
          { id: 7, public_email: 'Ada@Example.com' },
        ],
        'hidden@example.com': [{ id: 8, public_email: '' }],
        // A non-admin token gets basic fields only, no e-mail.
        'bea@example.com': [{ id: 4, username: 'bea' }],
        'two@example.com': [
          { id: 1, username: 'a' },
          { id: 2, username: 'b' },
        ],
      })[url.searchParams.get('search') ?? ''] ?? [];

    it('takes the single hit when the list shows no e-mail, as for a non-admin token', async () => {
      const f = fakeFetch({
        'GET /api/v4/users': users,
        'GET /merge_requests/9': () => ({ ...MR, reviewers: [] }),
        'PUT /merge_requests/9': () => MR,
      });
      const b = await factory(SETTINGS, { home: '/h', fetch: f.doFetch });
      expect(
        await b.addReviewers(PR, ['bea@example.com', 'two@example.com']),
      ).toMatchObject({
        requested: ['bea@example.com'],
        skipped: [{ mail: 'two@example.com' }],
      });
      expect(f.calls.find((c) => c.method === 'PUT')?.body).toEqual({
        reviewer_ids: [4],
      });
    });

    it('resolves mails to users by exact e-mail and PUTs the union with the reviewers already on the MR', async () => {
      const f = fakeFetch({
        'GET /api/v4/users': users,
        'GET /merge_requests/9': () => ({ ...MR, reviewers: [{ id: 5 }] }),
        'PUT /merge_requests/9': () => MR,
      });
      const b = await factory(SETTINGS, { home: '/h', fetch: f.doFetch });
      expect(
        await b.addReviewers(PR, ['ada@example.com', 'hidden@example.com']),
      ).toEqual({
        requested: ['ada@example.com'],
        skipped: [
          {
            mail: 'hidden@example.com',
            reason: 'no GitLab user with this public e-mail',
          },
        ],
      });
      expect(f.calls.filter((c) => c.method === 'PUT')).toEqual([
        {
          method: 'PUT',
          path: `${P}/merge_requests/9`,
          body: { reviewer_ids: [5, 7] },
          token: 'glpat-SECRET',
        },
      ]);
    });

    it('sends no PUT when every found user already reviews the MR', async () => {
      const f = fakeFetch({
        'GET /api/v4/users': users,
        'GET /merge_requests/9': () => ({ ...MR, reviewers: [{ id: 7 }] }),
      });
      const b = await factory(SETTINGS, { home: '/h', fetch: f.doFetch });
      expect(
        await b.addReviewers(PR, ['ada@example.com', 'nobody@example.com']),
      ).toMatchObject({
        requested: ['ada@example.com'],
        skipped: [{ mail: 'nobody@example.com' }],
      });
      expect(f.calls.some((c) => c.method !== 'GET')).toBe(false);
    });
  });

  describe('origin issue', () => {
    const ISSUE = 'https://gitlab.com/acme/board/-/issues/4';
    const B = '/api/v4/projects/acme%2Fboard';
    const fail = () => new Response('boom', { status: 500 });
    const page1 = Array.from({ length: 100 }, (_, i) => ({
      name: `p${i}`,
      is_project_label: true,
    }));

    it('lists project and inherited group labels across pages, from the project in the origin URL', async () => {
      const f = fakeFetch({
        [`GET ${B}/labels`]: (url) =>
          url.searchParams.get('page') === '2'
            ? [{ name: 'doing', is_project_label: false, color: '#fff' }]
            : page1,
      });
      const b = await factory(SETTINGS, { home: '/h', fetch: f.doFetch });
      const labels = await b.issueLabels(ISSUE);
      expect(labels).toHaveLength(101);
      expect(labels.at(-1)).toEqual({ name: 'doing', is_project_label: false });
      expect(labels[0]).toEqual({ name: 'p0', is_project_label: true });
      expect(f.calls.map((c) => c.path)).toEqual([
        `${B}/labels?include_ancestor_groups=true&per_page=100&page=1`,
        `${B}/labels?include_ancestor_groups=true&per_page=100&page=2`,
      ]);
    });

    it('accepts a work_items URL and a URL without /-/', async () => {
      const f = fakeFetch({ [`GET ${B}/labels`]: () => [] });
      const b = await factory(SETTINGS, { home: '/h', fetch: f.doFetch });
      await b.issueLabels('https://gitlab.com/acme/board/-/work_items/4');
      await b.issueLabels('https://gitlab.com/acme/board/issues/4');
      expect(f.calls).toHaveLength(2);
    });

    it('refuses an origin on another host or of another shape before any request', async () => {
      const f = fakeFetch({});
      const b = await factory(SETTINGS, { home: '/h', fetch: f.doFetch });
      for (const url of [
        'https://evil.example/acme/board/-/issues/4',
        'http://gitlab.com/acme/board/-/issues/4',
        'https://gitlab.com/acme/board/-/merge_requests/4',
        'https://github.com/acme/board/issues/4',
        'not a url',
      ]) {
        await expect(b.issueLabels(url)).rejects.toThrow(/nothing was sent/);
        await expect(
          b.updateIssueLabels(url, { add: 'x', remove: [] }),
        ).rejects.toThrow(/nothing was sent/);
        await expect(b.commentIssue(url, 'x')).rejects.toThrow(
          /nothing was sent/,
        );
      }
      expect(f.calls).toEqual([]);
    });

    it('updates the labels in one PUT and returns them', async () => {
      const f = fakeFetch({
        [`PUT ${B}/issues/4`]: () => ({ iid: 4, labels: ['review', 'bug'] }),
      });
      const b = await factory(SETTINGS, { home: '/h', fetch: f.doFetch });
      expect(
        await b.updateIssueLabels(ISSUE, {
          add: 'review',
          remove: ['doing', 'plan'],
        }),
      ).toEqual(['review', 'bug']);
      expect(f.calls).toEqual([
        {
          method: 'PUT',
          path: `${B}/issues/4`,
          body: { add_labels: 'review', remove_labels: 'doing,plan' },
          token: 'glpat-SECRET',
        },
      ]);
    });

    it('a failed label list is an error', async () => {
      const f = fakeFetch({ [`GET ${B}/labels`]: fail });
      const b = await factory(SETTINGS, { home: '/h', fetch: f.doFetch });
      await expect(b.issueLabels(ISSUE)).rejects.toThrow(/500/);
    });

    it('posts one note with the body unchanged and returns its URL; a failure is one call', async () => {
      const body = '## Status\n\n**review** — `x`\n';
      const f = fakeFetch({
        [`POST ${B}/issues/4/notes`]: () => ({ id: 77, body }),
      });
      const b = await factory(SETTINGS, { home: '/h', fetch: f.doFetch });
      expect(await b.commentIssue(ISSUE, body)).toEqual({
        id: 77,
        url: `${ISSUE}#note_77`,
      });
      expect(f.calls).toEqual([
        {
          method: 'POST',
          path: `${B}/issues/4/notes`,
          body: { body },
          token: 'glpat-SECRET',
        },
      ]);

      const g = fakeFetch({ [`POST ${B}/issues/4/notes`]: fail });
      const c = await factory(SETTINGS, { home: '/h', fetch: g.doFetch });
      await expect(c.commentIssue(ISSUE, body)).rejects.toThrow(/500/);
      expect(g.calls).toHaveLength(1);
    });
  });
});

describe('issue fork (drupal.org)', () => {
  const HOST = 'https://git.drupalcode.org';
  const FORK_SETTINGS = {
    url: HOST,
    project: 'project/ui_patterns',
    token: 'glpat-SECRET',
    fork: 'issue/ui_patterns-{iid}',
  };
  const UP = '/api/v4/projects/project%2Fui_patterns';
  const FK = '/api/v4/projects/issue%2Fui_patterns-3632355';
  const ORIGIN = `${HOST}/project/ui_patterns/-/work_items/3632355`;
  const FORK = {
    id: 258535,
    path_with_namespace: 'issue/ui_patterns-3632355',
    http_url_to_repo: `${HOST}/issue/ui_patterns-3632355.git`,
    forked_from_project: { id: 1, path_with_namespace: 'project/ui_patterns' },
  };
  const make = async (routes: Record<string, Route>, settings = {}) => {
    const f = fakeFetch(routes);
    const b = await factory(
      { ...FORK_SETTINGS, ...settings },
      { home: '/h', fetch: f.doFetch },
    );
    return { b, calls: f.calls };
  };
  const branches =
    (...names: string[]) =>
    () =>
      names.map((name) => ({ name }));

  it('derives the fork, its push URL and the single existing <iid>- branch from a work item origin', async () => {
    const { b, calls } = await make({
      [`GET ${FK}`]: () => FORK,
      [`GET ${FK}/repository/branches`]: branches(
        '3632355-phpstan-changes-in-drupal',
      ),
    });
    const fork = await b.forkTarget!(ORIGIN, 'PHPStan changes');
    expect(fork).toEqual({
      path: 'issue/ui_patterns-3632355',
      projectId: 258535,
      branch: '3632355-phpstan-changes-in-drupal',
      auth: {
        url: FORK.http_url_to_repo,
        header: `Authorization: Basic ${Buffer.from('oauth2:glpat-SECRET').toString('base64')}`,
      },
    });
    expect(calls.map((c) => `${c.method} ${c.path}`)).toEqual([
      `GET ${FK}`,
      `GET ${FK}/repository/branches?search=%5E3632355-&per_page=100`,
    ]);
  });

  it('takes a classic drupal.org issue of the project as origin, its node id as {iid}; another project is no fork', async () => {
    const { b } = await make({
      [`GET ${FK}`]: () => FORK,
      [`GET ${FK}/repository/branches`]: branches('3632355-x'),
    });
    for (const url of [
      'https://www.drupal.org/project/ui_patterns/issues/3632355',
      'https://www.drupal.org/project/ui_patterns/issues/3632355#comment-1',
    ])
      expect((await b.forkTarget!(url, 't'))?.path).toBe(
        'issue/ui_patterns-3632355',
      );
    expect(
      await b.forkTarget!(
        'https://www.drupal.org/project/daisy_cms/issues/3632355',
        't',
      ),
    ).toBeUndefined();
  });

  it('accepts an origin with a note fragment or a trailing slash', async () => {
    const { b } = await make({
      [`GET ${FK}`]: () => FORK,
      [`GET ${FK}/repository/branches`]: branches('3632355-x'),
    });
    for (const url of [`${ORIGIN}#note_12`, `${ORIGIN}/`])
      expect((await b.forkTarget!(url, 't'))?.branch).toBe('3632355-x');
  });

  it('among several <iid>- branches takes the one with an open MR from the fork, else refuses naming them', async () => {
    const mr = (source_branch: string, source_project_id: number) => ({
      ...MR,
      source_branch,
      source_project_id,
    });
    const routes = (open: unknown[]) => ({
      [`GET ${FK}`]: () => FORK,
      [`GET ${FK}/repository/branches`]: branches('3632355-a', '3632355-b'),
      [`GET ${UP}/merge_requests`]: () => open,
    });
    const { b } = await make(
      routes([mr('3632355-a', 999), mr('3632355-b', 258535)]),
    );
    expect((await b.forkTarget!(ORIGIN, 't'))?.branch).toBe('3632355-b');
    const none = await make(routes([mr('3632355-a', 999)]));
    await expect(none.b.forkTarget!(ORIGIN, 't')).rejects.toThrow(
      /3632355-a, 3632355-b/,
    );
  });

  it('names a new branch <iid>-<slug> of at most 60 characters, <iid>-issue for a title without ASCII', async () => {
    const { b } = await make({
      [`GET ${FK}`]: () => FORK,
      [`GET ${FK}/repository/branches`]: branches('36323550-other-issue'),
    });
    expect(
      (await b.forkTarget!(ORIGIN, 'Fix: PHPStan *changes* in Drupal 11!'))
        ?.branch,
    ).toBe('3632355-fix-phpstan-changes-in-drupal-11');
    const long = (await b.forkTarget!(ORIGIN, 'word '.repeat(30)))!.branch;
    expect(long.length).toBeLessThanOrEqual(60);
    expect(long).toMatch(/^3632355-word-[a-z-]*[a-z]$/);
    expect((await b.forkTarget!(ORIGIN, 'Ärger über ß'))?.branch).toBe(
      '3632355-rger-ber',
    );
    expect((await b.forkTarget!(ORIGIN, 'ÄÖÜ'))?.branch).toBe('3632355-issue');
  });

  it('refuses a missing fork and a fork not forked from the project, sending nothing else', async () => {
    const missing = await make({});
    await expect(missing.b.forkTarget!(ORIGIN, 't')).rejects.toThrow(
      /issue fork issue\/ui_patterns-3632355 does not exist; create it on the issue page, then run again; nothing was pushed/,
    );
    expect(missing.calls).toHaveLength(1);
    const foreign = await make({
      [`GET ${FK}`]: () => ({
        ...FORK,
        forked_from_project: { id: 2, path_with_namespace: 'project/other' },
      }),
    });
    await expect(foreign.b.forkTarget!(ORIGIN, 't')).rejects.toThrow(
      /not forked from project\/ui_patterns/,
    );
    expect(foreign.calls).toHaveLength(1);
  });

  it('has no fork without the fork option, or for an origin on another project or host', async () => {
    const plain = await make({}, { fork: undefined });
    expect(await plain.b.forkTarget!(ORIGIN, 't')).toBeUndefined();
    const { b, calls } = await make({});
    expect(
      await b.forkTarget!(`${HOST}/project/other/-/issues/5`, 't'),
    ).toBeUndefined();
    expect(
      await b.forkTarget!(
        'https://gitlab.com/project/ui_patterns/-/issues/5',
        't',
      ),
    ).toBeUndefined();
    expect(plain.calls).toEqual([]);
    expect(calls).toEqual([]);
  });

  it('refuses a fork template without a / or {iid}', async () => {
    for (const fork of ['ui_patterns-{iid}', 'issue/ui_patterns'])
      await expect(make({}, { fork })).rejects.toThrow(/fork/);
  });

  it('creates the MR on the fork into the upstream project and finds open MRs only from that fork', async () => {
    const fork = {
      auth: { url: FORK.http_url_to_repo, header: 'h' },
      branch: '3632355-x',
      projectId: 258535,
      path: 'issue/ui_patterns-3632355',
    };
    const { b, calls } = await make({
      [`GET ${UP}`]: () => ({ id: 1 }),
      [`POST ${FK}/merge_requests`]: () => ({
        ...MR,
        source_branch: '3632355-x',
        target_branch: '2.0.x',
      }),
      [`GET ${UP}/merge_requests`]: () => [
        { ...MR, source_branch: '3632355-x', source_project_id: 777 },
        {
          ...MR,
          iid: 10,
          source_branch: '3632355-x',
          source_project_id: 258535,
        },
      ],
    });
    const pr = await b.createPr({
      head: '3632355-x',
      base: '2.0.x',
      title: 'feat: x',
      body: 'b',
      fork,
    });
    expect(pr.head).toBe('3632355-x');
    expect(calls.find((c) => c.method === 'POST')).toMatchObject({
      path: `${FK}/merge_requests`,
      body: {
        source_branch: '3632355-x',
        target_branch: '2.0.x',
        target_project_id: 1,
      },
    });
    expect((await b.findOpenPr('3632355-x', fork))?.number).toBe(10);
  });

  it("reads a fork job's trace from the fork project", async () => {
    const { b } = await make({ [`GET ${FK}/jobs/9/trace`]: () => 'log\n' });
    const fork = {
      auth: { url: FORK.http_url_to_repo, header: 'h' },
      branch: '3632355-x',
      projectId: 258535,
      path: 'issue/ui_patterns-3632355',
    };
    expect((await b.jobLog(9, 100, fork)).text).toBe('log\n');
  });

  it('refuses every release operation as unsupported, without a request', async () => {
    const { b, calls } = await make({});
    const release = {
      id: 1,
      tag: 'v1',
      url: 'u',
      body: '',
      sha: 'abc',
      immutable: false,
    };
    for (const op of [
      () => b.release('v1'),
      () => b.updateReleaseBody(release, 'x'),
      () => b.mergedHeads('a', 'b'),
    ])
      await expect(op()).rejects.toThrow(
        'release notes are unsupported on GitLab; record the step in Problems',
      );
    expect(calls).toEqual([]);
  });

  it('retries a fork pipeline in the fork project', async () => {
    const { b, calls } = await make({
      [`POST ${FK}/pipelines/5/retry`]: () => ({ id: 5 }),
    });
    const fork = {
      auth: { url: FORK.http_url_to_repo, header: 'h' },
      branch: '3632355-x',
      projectId: 258535,
      path: 'issue/ui_patterns-3632355',
    };
    expect(await b.rerunFailed(5, fork)).toBe(5);
    expect(calls.at(-1)?.path).toBe(`${FK}/pipelines/5/retry`);
  });

  it("reads checks from the fork project's pipelines, where fork MR pipelines run", async () => {
    const fork = {
      auth: { url: FORK.http_url_to_repo, header: 'h' },
      branch: '3632355-x',
      projectId: 258535,
      path: 'issue/ui_patterns-3632355',
    };
    const { b, calls } = await make({
      [`GET ${FK}/pipelines`]: () => [{ id: 5, status: 'success' }],
      [`GET ${FK}/pipelines/5/jobs`]: () => [],
    });
    const checks = await b.checks('a'.repeat(40), '2.0.x', { fork });
    expect(checks[0]).toMatchObject({ name: 'pipeline', status: 'success' });
    expect(calls.every((c) => c.path.startsWith(FK))).toBe(true);
  });
});
