import { createVerify, generateKeyPairSync } from 'node:crypto';
import { mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import factory from '../src/index.js';

const { privateKey, publicKey } = generateKeyPairSync('rsa', {
  modulusLength: 2048,
});
const PEM = privateKey.export({ type: 'pkcs1', format: 'pem' }).toString();
const SETTINGS = {
  repository: 'acme/shop',
  app_id: 123,
  installation_id: 456,
  private_key: PEM,
};

type Route = (url: URL, init: RequestInit) => unknown;

function fakeFetch(routes: Record<string, Route>, expiresInMs = 3_600_000) {
  const calls: {
    method: string;
    path: string;
    body?: unknown;
    auth?: string;
  }[] = [];
  let mint = 0;
  const doFetch = (async (input: string, init: RequestInit = {}) => {
    const url = new URL(input);
    const method = init.method ?? 'GET';
    const headers = new Headers(init.headers);
    calls.push({
      method,
      path: url.pathname + url.search,
      ...(init.body ? { body: JSON.parse(String(init.body)) } : {}),
      auth: headers.get('authorization') ?? undefined,
    });
    if (url.pathname === '/app/installations/456/access_tokens') {
      mint++;
      return Response.json({
        token: `ghs_TOKEN${mint}`,
        expires_at: new Date(Date.now() + expiresInMs).toISOString(),
      });
    }
    const route = routes[`${method} ${url.pathname}`];
    if (!route) return new Response('not found', { status: 404 });
    const out = route(url, init);
    if (out instanceof Response) return out;
    if (out === undefined) return new Response(null, { status: 204 });
    return typeof out === 'string' ? new Response(out) : Response.json(out);
  }) as typeof fetch;
  return { doFetch, calls, mints: () => mint };
}

const PULL = {
  number: 5,
  html_url: 'https://github.com/acme/shop/pull/5',
  head: { ref: 'feat/bb-7-work', sha: 'abc' },
  base: { ref: 'next' },
  title: 'feat: x',
  state: 'open',
  merged: false,
  mergeable: true,
};

const NO_RUN = {
  run_id: null,
  job_id: null,
  run_started_at: null,
  job_status: null,
  started_at: null,
  step: null,
};

/** A check run of suite `suite` on commit `abc`. */
const cr = (
  id: number,
  name: string,
  status: string,
  conclusion: string | null,
  suite = 100,
  app = 'github-actions',
) => ({
  id,
  name,
  status,
  conclusion,
  // GitHub sends it on a queued check run too.
  started_at: `2026-11-14T10:00:${id}Z`,
  head_sha: 'abc',
  check_suite: { id: suite },
  app: { slug: app },
});

/** A workflow run owning check suite `suite`. */
const run = (id: number, workflow: number, suite: number, started: string) => ({
  id,
  workflow_id: workflow,
  check_suite_id: suite,
  run_started_at: started,
});

describe('forge-github', () => {
  it('rejects incomplete settings without echoing a key', async () => {
    await expect(
      factory({ repository: 'acme' }, { home: '/h' }),
    ).rejects.toThrow(/repository/);
    await expect(
      factory({ ...SETTINGS, private_key: undefined }, { home: '/h' }),
    ).rejects.toThrow(/private_key or private_key_env/);
  });

  const envOf = (values: Record<string, string>) => ({
    values,
    sources: {},
    searched: ['shell', '/h/.bakers/.bakers.env'],
  });

  it("takes private_key_env's value from the env core resolved, not process.env", async () => {
    delete process.env.BB_TEST_GH_KEY;
    const { doFetch } = fakeFetch({});
    const b = await factory(
      {
        ...SETTINGS,
        private_key: undefined,
        private_key_env: 'BB_TEST_GH_KEY',
      },
      { home: '/h', fetch: doFetch, env: envOf({ BB_TEST_GH_KEY: PEM }) },
    );
    expect(b.secrets()).toContain(PEM);
  });

  it('names the variable and the files searched when private_key_env is set nowhere, no value', async () => {
    process.env.BB_TEST_GH_KEY = PEM;
    try {
      const failure = factory(
        {
          ...SETTINGS,
          private_key: undefined,
          private_key_env: 'BB_TEST_GH_KEY',
        },
        { home: '/h', env: envOf({}) },
      );
      await expect(failure).rejects.toThrow(
        /BB_TEST_GH_KEY.*shell.*\.bakers\.env/,
      );
      await expect(failure).rejects.not.toThrow(/PRIVATE KEY/);
    } finally {
      delete process.env.BB_TEST_GH_KEY;
    }
  });

  it('prefers private_key over a private_key_env that is set nowhere', async () => {
    const { doFetch } = fakeFetch({});
    const b = await factory(
      { ...SETTINGS, private_key_env: 'BB_GONE' },
      { home: '/h', fetch: doFetch, env: envOf({}) },
    );
    expect(b.secrets()).toContain(PEM);
  });

  it('mints a repository-scoped installation token with an RS256 app JWT, caches it until shortly before expiry', async () => {
    const f = fakeFetch({ 'GET /repos/acme/shop/pulls': () => [] });
    const b = await factory(SETTINGS, { home: '/h', fetch: f.doFetch });
    const auth = await b.gitAuth();
    expect(auth.url).toBe('https://github.com/acme/shop.git');
    expect(auth.header).toBe(
      `Authorization: Basic ${Buffer.from('x-access-token:ghs_TOKEN1').toString('base64')}`,
    );
    await b.findOpenPr('feat/bb-7-work');
    expect(f.mints()).toBe(1);
    const mint = f.calls[0]!;
    expect(mint.body).toEqual({ repositories: ['shop'] });
    const jwt = mint.auth!.replace('Bearer ', '');
    const [h, p, s] = jwt.split('.');
    const verify = createVerify('RSA-SHA256');
    verify.update(`${h}.${p}`);
    expect(verify.verify(publicKey, Buffer.from(s!, 'base64url'))).toBe(true);
    expect(JSON.parse(Buffer.from(p!, 'base64url').toString()).iss).toBe('123');
    expect(f.calls[1]!.auth).toBe('Bearer ghs_TOKEN1');
    expect(b.secrets()).toContain('ghs_TOKEN1');
    expect(b.secrets()).toContain(
      auth.header.replace('Authorization: Basic ', ''),
    );

    const soon = fakeFetch({}, 30_000);
    const short = await factory(SETTINGS, { home: '/h', fetch: soon.doFetch });
    await short.gitAuth();
    await short.gitAuth();
    expect(soon.mints()).toBe(2);
  });

  it('keeps every token and app JWT it minted in secrets after a refresh', async () => {
    const f = fakeFetch({}, 30_000);
    const b = await factory(SETTINGS, { home: '/h', fetch: f.doFetch });
    const first = await b.gitAuth();
    await b.gitAuth();
    expect(f.mints()).toBe(2);
    const secrets = b.secrets();
    expect(secrets).toContain('ghs_TOKEN1');
    expect(secrets).toContain('ghs_TOKEN2');
    expect(secrets).toContain(
      first.header.replace('Authorization: Basic ', ''),
    );
    for (const mint of f.calls.filter((c) => c.path.startsWith('/app/')))
      expect(secrets).toContain(mint.auth!.replace('Bearer ', ''));
  });

  it("with auth 'gh' takes the conductor's gh login token, keeps it in secrets, and mints nothing", async () => {
    const bin = mkdtempSync(join(tmpdir(), 'fake-gh-'));
    writeFileSync(
      join(bin, 'gh'),
      '#!/bin/sh\n[ "$1 $2" = "auth token" ] && echo gho_LOGIN\n',
      { mode: 0o755 },
    );
    const path = process.env.PATH;
    process.env.PATH = `${bin}:${path}`;
    try {
      const f = fakeFetch({ 'GET /repos/acme/shop/pulls': () => [PULL] });
      const b = await factory(
        { repository: 'acme/shop', auth: 'gh' },
        { home: '/h', fetch: f.doFetch },
      );
      expect((await b.findOpenPr('feat/bb-7-work'))?.number).toBe(5);
      expect(f.calls.at(-1)?.auth).toBe('Bearer gho_LOGIN');
      expect(f.mints()).toBe(0);
      expect((await b.gitAuth()).header).toBe(
        `Authorization: Basic ${Buffer.from('x-access-token:gho_LOGIN').toString('base64')}`,
      );
      expect(b.secrets()).toContain('gho_LOGIN');
    } finally {
      process.env.PATH = path;
    }
  });

  it("rejects auth 'gh' when gh prints no token", async () => {
    const bin = mkdtempSync(join(tmpdir(), 'fake-gh-'));
    writeFileSync(join(bin, 'gh'), '#!/bin/sh\nexit 1\n', { mode: 0o755 });
    const path = process.env.PATH;
    process.env.PATH = `${bin}:${path}`;
    try {
      const b = await factory(
        { repository: 'acme/shop', auth: 'gh' },
        { home: '/h', fetch: fakeFetch({}).doFetch },
      );
      await expect(b.findOpenPr('x')).rejects.toThrow(/gh auth login/);
    } finally {
      process.env.PATH = path;
    }
  });

  it('finds, creates and updates PRs', async () => {
    const f = fakeFetch({
      'GET /repos/acme/shop/pulls': (url) =>
        url.searchParams.get('head') === 'acme:feat/bb-7-work' ||
        url.searchParams.get('base') === 'next'
          ? [PULL]
          : [],
      'POST /repos/acme/shop/pulls': () => PULL,
      'PATCH /repos/acme/shop/pulls/5': () => ({ ...PULL, title: 'feat: y' }),
    });
    const b = await factory(SETTINGS, { home: '/h', fetch: f.doFetch });
    const pr = await b.findOpenPr('feat/bb-7-work');
    expect(pr).toEqual({
      number: 5,
      url: PULL.html_url,
      head: 'feat/bb-7-work',
      base: 'next',
      title: 'feat: x',
      headSha: 'abc',
    });
    expect(await b.findOpenPr('feat/other')).toBeUndefined();
    await b.createPr({
      head: 'feat/bb-7-work',
      base: 'next',
      title: 'feat: x',
      body: 'b',
    });
    expect(
      f.calls.find((c) => c.method === 'POST' && c.path.endsWith('/pulls'))
        ?.body,
    ).toEqual({
      head: 'feat/bb-7-work',
      base: 'next',
      title: 'feat: x',
      body: 'b',
    });
    expect(
      (await b.updatePr(pr!, { title: 'feat: y', body: '', base: 'main' }))
        .title,
    ).toBe('feat: y');
    expect(f.calls.find((c) => c.method === 'PATCH')?.body).toEqual({
      title: 'feat: y',
      body: '',
      base: 'main',
    });
    expect(await b.openPrsWithBase('next')).toHaveLength(1);
  });

  it('marks required checks from rulesets and branch protection, a missing required one as missing, and writes nothing', async () => {
    const f = fakeFetch({
      'GET /repos/acme/shop/commits/abc/check-runs': () => ({
        check_runs: [
          cr(11, 'required', 'completed', 'success'),
          cr(12, 'lint', 'in_progress', null),
          cr(13, 'optional', 'completed', 'cancelled'),
        ],
      }),
      'GET /repos/acme/shop/commits/abc/status': () => ({
        statuses: [{ context: 'ci/legacy', state: 'success' }],
      }),
      'GET /repos/acme/shop/rules/branches/next': () => [
        {
          type: 'required_status_checks',
          parameters: {
            required_status_checks: [
              { context: 'required' },
              { context: 'e2e' },
            ],
          },
        },
        { type: 'pull_request', parameters: {} },
      ],
      'GET /repos/acme/shop/branches/next': () => ({
        protection: {
          required_status_checks: { contexts: ['lint', 'ci/legacy'] },
        },
      }),
      'GET /repos/acme/shop/actions/runs': () => ({
        workflow_runs: [run(900, 1, 100, '2026-11-14T10:00:00Z')],
      }),
      'GET /repos/acme/shop/actions/runs/900/jobs': () => ({ jobs: [] }),
    });
    const b = await factory(SETTINGS, { home: '/h', fetch: f.doFetch });
    const checks = await b.checks('abc', 'next');
    const inRun = { run_id: 900, run_started_at: '2026-11-14T10:00:00Z' };
    expect(checks).toEqual([
      {
        name: 'required',
        status: 'success',
        required: true,
        conclusion: 'success',
        job_id: 11,
        job_status: 'completed',
        started_at: '2026-11-14T10:00:11Z',
        step: null,
        ...inRun,
      },
      {
        name: 'lint',
        status: 'pending',
        required: true,
        conclusion: null,
        job_id: 12,
        job_status: 'in_progress',
        started_at: '2026-11-14T10:00:12Z',
        step: null,
        ...inRun,
      },
      {
        name: 'optional',
        status: 'failure',
        required: false,
        conclusion: 'cancelled',
        job_id: 13,
        job_status: 'completed',
        started_at: '2026-11-14T10:00:13Z',
        step: null,
        ...inRun,
      },
      {
        name: 'ci/legacy',
        status: 'success',
        required: true,
        conclusion: 'success',
        ...NO_RUN,
      },
      {
        name: 'e2e',
        status: 'missing',
        required: true,
        conclusion: null,
        ...NO_RUN,
      },
    ]);
    expect(
      f.calls.filter((c) => c.method !== 'GET' && !c.path.startsWith('/app/')),
    ).toEqual([]);
  });

  const PLAN_403 =
    'Upgrade to GitHub Pro or make this repository public to enable this feature.';
  /** One green, one skipped check on `ref`; the branch rules answer as given. */
  const withRules = async (ref: string, rules?: Route) => {
    const f = fakeFetch({
      [`GET /repos/acme/shop/commits/${encodeURIComponent(ref)}/check-runs`]:
        () => ({
          check_runs: [
            cr(11, 'build', 'completed', 'success'),
            cr(12, 'deploy', 'completed', 'skipped'),
          ],
        }),
      [`GET /repos/acme/shop/commits/${encodeURIComponent(ref)}/status`]:
        () => ({ statuses: [{ context: 'ci/legacy', state: 'pending' }] }),
      'GET /repos/acme/shop/actions/runs': () => ({
        workflow_runs: [run(900, 1, 100, '2026-11-14T10:00:00Z')],
      }),
      ...(rules ? { 'GET /repos/acme/shop/rules/branches/next': rules } : {}),
    });
    const b = await factory(SETTINGS, { home: '/h', fetch: f.doFetch });
    return b.checks(ref, 'next');
  };
  const forbidden = (message: string) => () =>
    Response.json({ message }, { status: 403 });

  it.each([
    'abc',
    'feat/bb-7-work',
  ])('counts every check on %s as required when the plan has no branch rules', async (ref) => {
    const checks = await withRules(ref, forbidden(PLAN_403));
    expect(checks.map((c) => [c.name, c.required])).toEqual([
      ['build', true],
      ['deploy', true],
      ['ci/legacy', true],
    ]);
    expect(checks.rulesUnavailable).toBe(`unavailable (403): ${PLAN_403}`);
  });

  it.each([
    'Resource not accessible by integration',
    'API rate limit exceeded for installation ID 456.',
  ])('still fails when the branch rules answer 403 "%s"', async (message) => {
    await expect(withRules('abc', forbidden(message))).rejects.toThrow(
      `answered 403: {"message":"${message}"}`,
    );
  });

  it.each([
    ['readable', () => []],
    ['missing (404)', undefined],
  ])('requires no check on its own with %s branch rules', async (_, rules) => {
    const checks = await withRules('abc', rules);
    expect(checks.some((c) => c.required)).toBe(false);
    expect(checks.rulesUnavailable).toBeUndefined();
  });

  it('keeps only the newest run per workflow and the newest attempt per job, unless all runs are asked for', async () => {
    const f = fakeFetch({
      'GET /repos/acme/shop/commits/feat%2Fbb-7-work/check-runs': () => ({
        check_runs: [
          cr(21, 'build', 'completed', 'cancelled', 100),
          cr(22, 'required', 'completed', 'cancelled', 100),
          cr(31, 'build', 'completed', 'failure', 200),
          cr(32, 'required', 'completed', 'failure', 200),
          cr(33, 'build', 'completed', 'success', 200),
          cr(41, 'docs', 'completed', 'success', 300),
          cr(51, 'external', 'completed', 'success', 999, 'other-ci'),
          // An earlier attempt whose suite the runs list no longer names.
          cr(15, 'required', 'completed', 'failure', 50),
        ],
      }),
      'GET /repos/acme/shop/commits/feat%2Fbb-7-work/status': () => ({
        statuses: [],
      }),
      'GET /repos/acme/shop/actions/runs': (url) => {
        expect(url.searchParams.get('head_sha')).toBe('abc');
        return {
          workflow_runs: [
            run(1, 7, 100, '2026-11-14T10:00:00Z'),
            run(2, 7, 200, '2026-11-14T10:05:00Z'),
            run(3, 8, 300, '2026-11-14T09:00:00Z'),
          ],
        };
      },
    });
    const b = await factory(SETTINGS, { home: '/h', fetch: f.doFetch });
    const pick = (rows: Awaited<ReturnType<typeof b.checks>>) =>
      rows.map((r) => [r.name, r.run_id, r.job_id, r.conclusion]);

    expect(pick(await b.checks('feat/bb-7-work', 'next'))).toEqual([
      ['required', 2, 32, 'failure'],
      ['build', 2, 33, 'success'],
      ['docs', 3, 41, 'success'],
      ['external', null, null, 'success'],
    ]);
    expect(
      pick(await b.checks('feat/bb-7-work', 'next', { allRuns: true })),
    ).toEqual([
      ['build', 1, 21, 'cancelled'],
      ['required', 1, 22, 'cancelled'],
      ['build', 2, 31, 'failure'],
      ['required', 2, 32, 'failure'],
      ['build', 2, 33, 'success'],
      ['docs', 3, 41, 'success'],
      ['external', null, null, 'success'],
      ['required', null, null, 'failure'],
    ]);
  });

  /** The checks on `abc`, where workflow run 900 owns suite 100 and 901 suite 200. */
  const progress = async (
    checkRuns: ReturnType<typeof cr>[],
    routes: Record<string, Route> = {},
    opts?: { allRuns: boolean },
  ) => {
    const f = fakeFetch({
      'GET /repos/acme/shop/commits/abc/check-runs': () => ({
        check_runs: checkRuns,
      }),
      'GET /repos/acme/shop/commits/abc/status': () => ({ statuses: [] }),
      'GET /repos/acme/shop/actions/runs': () => ({
        workflow_runs: [
          run(900, 1, 100, '2026-11-14T09:00:00Z'),
          run(901, 2, 200, '2026-11-14T09:00:00Z'),
        ],
      }),
      ...routes,
    });
    const b = await factory(SETTINGS, { home: '/h', fetch: f.doFetch });
    return {
      rows: await b.checks('abc', 'next', opts),
      jobCalls: f.calls
        .map((c) => c.path)
        .filter((path) => /\/runs\/\d+\/jobs/.test(path)),
    };
  };
  const jobsOf =
    (...jobs: { id: number; steps?: { name: string; status: string }[] }[]) =>
    () => ({ jobs });

  it.each([
    'queued',
    'waiting',
    'pending',
    'requested',
  ])('shows a %s job as queued, without the start time GitHub sends for it', async (status) => {
    const { rows, jobCalls } = await progress([cr(11, 'build', status, null)]);
    expect(rows).toMatchObject([
      {
        status: 'pending',
        job_status: 'queued',
        started_at: null,
        step: null,
        run_started_at: '2026-11-14T09:00:00Z',
      },
    ]);
    expect(jobCalls).toEqual([]);
  });

  it.each([
    undefined,
    { allRuns: true },
  ])('shows the start and step of running jobs with one call per running workflow run (%o)', async (opts) => {
    const { rows, jobCalls } = await progress(
      [
        cr(11, 'build (1)', 'in_progress', null),
        cr(12, 'build (2)', 'in_progress', null),
        cr(13, 'lint', 'completed', 'success'),
        cr(21, 'docs', 'completed', 'success', 200),
        cr(31, 'external', 'in_progress', null, 999, 'other-ci'),
      ],
      {
        'GET /repos/acme/shop/actions/runs/900/jobs': jobsOf(
          {
            id: 11,
            steps: [
              { name: 'Checkout', status: 'completed' },
              { name: 'Build image', status: 'in_progress' },
              { name: 'Push', status: 'queued' },
            ],
          },
          // Finished between the two calls.
          { id: 12, steps: [{ name: 'Checkout', status: 'completed' }] },
        ),
      },
      opts,
    );
    const pick = rows.map((r) => [
      r.name,
      r.status,
      r.job_status,
      r.started_at,
      r.step,
    ]);
    expect(pick).toEqual([
      [
        'build (1)',
        'pending',
        'in_progress',
        '2026-11-14T10:00:11Z',
        'Build image',
      ],
      ['build (2)', 'pending', 'in_progress', '2026-11-14T10:00:12Z', null],
      ['lint', 'success', 'completed', '2026-11-14T10:00:13Z', null],
      ['docs', 'success', 'completed', '2026-11-14T10:00:21Z', null],
      ['external', 'pending', null, null, null],
    ]);
    expect(jobCalls).toEqual([
      '/repos/acme/shop/actions/runs/900/jobs?per_page=100',
    ]);
  });

  it('fails rather than show no step when the jobs of a running workflow run cannot be read', async () => {
    await expect(
      progress([cr(11, 'build', 'in_progress', null)]),
    ).rejects.toThrow(/runs\/900\/jobs answered 404/);
  });

  it('refuses a commit with more check runs than one page rather than judge a partial list', async () => {
    const f = fakeFetch({
      'GET /repos/acme/shop/commits/abc/check-runs': () => ({
        total_count: 101,
        check_runs: [cr(1, 'build', 'completed', 'success')],
      }),
      'GET /repos/acme/shop/commits/abc/status': () => ({ statuses: [] }),
    });
    const b = await factory(SETTINGS, { home: '/h', fetch: f.doFetch });
    await expect(b.checks('abc', 'next')).rejects.toThrow(/101 check runs/);
  });

  it('reads the tail of a job log of the repository and refuses another job', async () => {
    const f = fakeFetch({
      'GET /repos/acme/shop/actions/jobs/9/logs': () => 'x'.repeat(30),
    });
    const b = await factory(SETTINGS, { home: '/h', fetch: f.doFetch });
    expect(await b.jobLog(9, 10)).toEqual({
      text: 'x'.repeat(10),
      bytes: 30,
      truncated: true,
    });
    await expect(b.jobLog(8, 10)).rejects.toThrow(
      'job 8 is not a job of acme/shop',
    );
  });

  it.each([
    ['queued', /is still queued; .*available after it finishes/],
    ['waiting', /is still queued; .*available after it finishes/],
    ['in_progress', /is still running; .*available after it finishes/],
    ['completed', /has finished, but GitHub serves no log for it/],
  ])('says why a %s job of the repository has no log', async (status, message) => {
    const f = fakeFetch({
      'GET /repos/acme/shop/actions/jobs/9': () => ({ id: 9, status }),
    });
    const b = await factory(SETTINGS, { home: '/h', fetch: f.doFetch });
    await expect(b.jobLog(9, 10)).rejects.toThrow(message);
  });

  it('reruns the failed jobs of a workflow run and names the permission a 403 lacks', async () => {
    const f = fakeFetch({
      'POST /repos/acme/shop/actions/runs/7/rerun-failed-jobs': () =>
        new Response(null, { status: 201 }),
      'POST /repos/acme/shop/actions/runs/8/rerun-failed-jobs': () =>
        new Response('{"message":"Resource not accessible by integration"}', {
          status: 403,
        }),
    });
    const b = await factory(SETTINGS, { home: '/h', fetch: f.doFetch });
    expect(await b.rerunFailed(7)).toBe(7);
    expect(f.calls.at(-1)).toMatchObject({
      method: 'POST',
      path: '/repos/acme/shop/actions/runs/7/rerun-failed-jobs',
    });
    await expect(b.rerunFailed(8)).rejects.toThrow(
      /Actions: Read and write.*Resource not accessible/,
    );
  });

  it('asks for no workflow runs when the commit has no check runs', async () => {
    const f = fakeFetch({
      'GET /repos/acme/shop/commits/abc/check-runs': () => ({ check_runs: [] }),
      'GET /repos/acme/shop/commits/abc/status': () => ({
        statuses: [{ context: 'ci/legacy', state: 'failure' }],
      }),
    });
    const b = await factory(SETTINGS, { home: '/h', fetch: f.doFetch });
    expect(await b.checks('abc', 'next')).toEqual([
      {
        name: 'ci/legacy',
        status: 'failure',
        required: false,
        conclusion: 'failure',
        ...NO_RUN,
      },
    ]);
    expect(f.calls.some((c) => c.path.includes('/actions/runs'))).toBe(false);
  });

  it('reports conflicts and uncomputed mergeability, merges with the method sent explicitly and deletes only when asked', async () => {
    let merged = false;
    let mergeable: boolean | null = false;
    const f = fakeFetch({
      'GET /repos/acme/shop/pulls/5': () => ({ ...PULL, mergeable, merged }),
      'PUT /repos/acme/shop/pulls/5/merge': () => {
        merged = true;
        return { merged: true };
      },
      'DELETE /repos/acme/shop/git/refs/heads/feat/bb-7-work': () => undefined,
    });
    const b = await factory(SETTINGS, { home: '/h', fetch: f.doFetch });
    const pr = {
      number: 5,
      url: PULL.html_url,
      head: 'feat/bb-7-work',
      base: 'next',
      title: 'feat: x',
      headSha: 'abc',
    };
    expect(await b.mergeBlocker(pr)).toMatch(/conflict/);
    mergeable = null;
    expect(await b.mergeBlocker(pr)).toMatch(/not computed yet/);
    mergeable = true;
    expect(await b.mergeBlocker(pr)).toBeUndefined();

    await b.merge(pr, {
      method: 'squash',
      deleteSource: false,
      subject: 'feat: x',
      body: 'Merged-by: bakers.build\nref:BB-7',
    });
    expect(f.calls.find((c) => c.method === 'PUT')?.body).toEqual({
      merge_method: 'squash',
      commit_title: 'feat: x',
      commit_message: 'Merged-by: bakers.build\nref:BB-7',
      sha: 'abc',
    });
    expect(f.calls.some((c) => c.method === 'DELETE')).toBe(false);
    expect(await b.isMerged(pr)).toBe(true);

    await b.merge(pr, {
      method: 'merge',
      deleteSource: true,
      subject: 'feat: x',
      body: 'ref:BB-7',
    });
    expect(f.calls.some((c) => c.method === 'DELETE')).toBe(true);
  });

  it('requests reviewers found by public e-mail one by one, skips unknown and refused ones and deletes none', async () => {
    const f = fakeFetch({
      'GET /search/users': (url) =>
        ({
          'ada@example.com in:email': {
            total_count: 1,
            items: [{ login: 'ada' }],
          },
          'me@example.com in:email': {
            total_count: 1,
            items: [{ login: 'me' }],
          },
        })[url.searchParams.get('q') ?? ''] ?? { total_count: 0, items: [] },
      'POST /repos/acme/shop/pulls/5/requested_reviewers': (_url, init) =>
        String(init.body).includes('"me"')
          ? new Response(
              JSON.stringify({
                message: 'Review cannot be requested from pull request author.',
              }),
              { status: 422 },
            )
          : PULL,
    });
    const b = await factory(SETTINGS, { home: '/h', fetch: f.doFetch });
    const result = await b.addReviewers(
      {
        number: 5,
        url: PULL.html_url,
        head: 'feat/bb-7-work',
        base: 'next',
        title: 'feat: x',
        headSha: 'abc',
      },
      ['ada@example.com', 'nobody@example.com', 'me@example.com'],
    );
    expect(result.requested).toEqual(['ada@example.com']);
    expect(result.skipped).toEqual([
      {
        mail: 'nobody@example.com',
        reason: 'no GitHub user with this public e-mail',
      },
      {
        mail: 'me@example.com',
        reason: expect.stringContaining(
          'Review cannot be requested from pull request author.',
        ),
      },
    ]);
    expect(
      f.calls
        .filter((c) => c.method === 'POST' && c.path.includes('requested'))
        .map((c) => c.body),
    ).toEqual([{ reviewers: ['ada'] }, { reviewers: ['me'] }]);
    expect(f.calls.some((c) => c.method === 'DELETE')).toBe(false);
  });

  const RELEASE = {
    id: 9,
    tag_name: 'v1.2.0',
    html_url: 'https://github.com/acme/shop/releases/tag/v1.2.0',
    body: 'old',
    draft: false,
    immutable: true,
  };
  const OWN = {
    id: 9,
    tag: 'v1.2.0',
    url: RELEASE.html_url,
    body: 'old',
    sha: 'abc',
    immutable: true,
  };

  it('reads the published release of a tag with the commit the tag points to', async () => {
    const f = fakeFetch({
      'GET /repos/acme/shop/releases/tags/v1.2.0': () => RELEASE,
      'GET /repos/acme/shop/commits/tags%2Fv1.2.0': () => ({ sha: 'abc' }),
      'GET /repos/acme/shop/releases/tags/draft': () => ({
        ...RELEASE,
        draft: true,
      }),
      'GET /repos/acme/shop/releases/tags/a%2Fb': () => ({
        ...RELEASE,
        tag_name: 'a/b',
        body: null,
        immutable: undefined,
      }),
      'GET /repos/acme/shop/commits/tags%2Fa%2Fb': () => ({ sha: 'def' }),
    });
    const b = await factory(SETTINGS, { home: '/h', fetch: f.doFetch });
    expect(await b.release('v1.2.0')).toEqual(OWN);
    expect(await b.release('a/b')).toMatchObject({
      tag: 'a/b',
      body: '',
      sha: 'def',
      immutable: false,
    });
    expect(await b.release('v9')).toBeUndefined();
    expect(await b.release('draft')).toBeUndefined();
  });

  it('lists the heads of merged PRs of exactly this branch and base', async () => {
    const row = (sha: string, over: Record<string, unknown> = {}) => ({
      ...PULL,
      head: { ref: 'release/bb-7', sha },
      base: { ref: 'main' },
      merged_at: '2027-01-01T00:00:00Z',
      ...over,
    });
    const f = fakeFetch({
      'GET /repos/acme/shop/pulls': () => [
        row('merged'),
        row('closed', { merged_at: null }),
        row('other-head', { head: { ref: 'release/bb-8', sha: 'x' } }),
        row('other-base', { base: { ref: 'next' } }),
      ],
    });
    const b = await factory(SETTINGS, { home: '/h', fetch: f.doFetch });
    expect(await b.mergedHeads('release/bb-7', 'main')).toEqual(['merged']);
    expect(f.calls.at(-1)?.path).toBe(
      '/repos/acme/shop/pulls?state=closed&head=acme%3Arelease%2Fbb-7&base=main&per_page=100',
    );
  });

  it('sends only the text of a release, and keeps another release the latest', async () => {
    let latest = { id: 9 };
    const f = fakeFetch({
      'GET /repos/acme/shop/releases/latest': () => latest,
      'PATCH /repos/acme/shop/releases/9': () => RELEASE,
    });
    const b = await factory(SETTINGS, { home: '/h', fetch: f.doFetch });
    await b.updateReleaseBody(OWN, 'new');
    latest = { id: 10 };
    await b.updateReleaseBody(OWN, 'new');
    expect(
      f.calls.filter((c) => c.method === 'PATCH').map((c) => c.body),
    ).toEqual([{ body: 'new' }, { body: 'new', make_latest: 'false' }]);
  });

  it('names the immutable release, the permissions and the answer when GitHub refuses an edit', async () => {
    let status = 403;
    const f = fakeFetch({
      'GET /repos/acme/shop/releases/latest': () => ({ id: 9 }),
      'PATCH /repos/acme/shop/releases/9': () =>
        new Response('the answer', { status }),
    });
    const b = await factory(SETTINGS, { home: '/h', fetch: f.doFetch });
    const refusal = (release: typeof OWN) =>
      b.updateReleaseBody(release, 'new').then(
        () => '',
        (err: Error) => err.message,
      );
    for (status of [403, 404]) {
      const message = await refusal(OWN);
      expect(message).toContain('immutable');
      expect(message).toContain('Contents: Read and write');
      expect(message).toContain('Workflows: Read and write');
      expect(message).toContain(`answered ${status}: the answer`);
    }
    expect(await refusal({ ...OWN, immutable: false })).not.toContain(
      'immutable',
    );
    status = 422;
    const invalid = await refusal(OWN);
    expect(invalid).toContain('immutable');
    expect(invalid).toContain('answered 422: the answer');
    expect(invalid).not.toContain('permission');
  });

  it('refuses every origin issue operation as unsupported, without a request', async () => {
    const f = fakeFetch({});
    const b = await factory(SETTINGS, { home: '/h', fetch: f.doFetch });
    const issue = 'https://github.com/acme/shop/issues/3';
    for (const op of [
      b.issueLabels(issue),
      b.updateIssueLabels(issue, { add: 'x', remove: [] }),
      b.commentIssue(issue, 'x'),
    ])
      await expect(op).rejects.toThrow(
        'origin issues are unsupported on GitHub; record the step in Problems',
      );
    expect(f.calls).toEqual([]);
  });
});
