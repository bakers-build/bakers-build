import { execFileSync, spawnSync } from 'node:child_process';
import {
  existsSync,
  mkdtempSync,
  readdirSync,
  readFileSync,
  rmSync,
  writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import { parse } from 'yaml';

const read = (path: string) =>
  readFileSync(new URL(`../../../../${path}`, import.meta.url), 'utf8');

// Jobs that run after the merge (push) and before main, not on PRs into next.
const AFTER_MERGE = [
  'composer_audit',
  'image_gate',
  'tui_musl',
  'release_rehearsal',
];
// Run on every PR, whatever `changes` decides.
const ALWAYS = ['branch_policy', 'mr_title', 'docs_pages'];
// Only an explicit `false` skips; an empty output runs (and requires) everything.
const TESTS = "needs.changes.outputs.tests != 'false'";

// WarpBuild tiers; a repository variable set to '["self-hosted","github-runner-1"]' sends a tier back.
const CHECKS_RUNNER = `\${{ fromJSON(vars.RUNNER_CHECKS || '"warp-ubuntu-latest-x64-2x"') }}`;
const AFTER_MERGE_RUNNER = `\${{ fromJSON(vars.RUNNER_AFTER_MERGE || '"warp-ubuntu-latest-x64-4x"') }}`;
const IMAGE_GATE_RUNNER = `\${{ fromJSON(vars.RUNNER_IMAGE_GATE || '"warp-ubuntu-latest-x64-16x"') }}`;

const PUSH_SKIPS = {
  branch_policy: 'skipped',
  mr_title: 'skipped',
  docs_pages: 'skipped',
};

describe('GitHub migration checks', () => {
  it('publishes only successful same-repository branch pushes after exclusive handover', () => {
    const workflow = parse(read('.github/workflows/release.yml'));
    expect(workflow.on.workflow_run.branches).toEqual(['next', 'main']);
    expect(workflow.on.pull_request).toBeUndefined();
    const job = workflow.jobs.release;
    for (const guard of [
      "vars.RELEASE_OWNER == 'github'",
      "workflow_run.event == 'push'",
      "workflow_run.conclusion == 'success'",
      'workflow_run.head_repository.full_name == github.repository',
    ])
      expect(job.if).toContain(guard);
    expect(workflow.concurrency['cancel-in-progress']).toBe(false);
    expect(job.environment).toBe('release');
    expect(job['runs-on']).toBe(AFTER_MERGE_RUNNER);
    const imported = job.steps.find(
      (step: { uses?: string; with?: { 'run-id'?: string } }) =>
        step.uses?.startsWith('actions/download-artifact@') &&
        step.with?.['run-id'],
    );
    expect(imported.with['run-id']).toBe('${{ env.SOURCE_RUN_ID }}');
    expect(imported.with.name).toBe(
      'verified-images-${{ env.SOURCE_RUN_ATTEMPT }}',
    );
    const releaseCommands = job.steps
      .map((step: { run?: string }) => step.run ?? '')
      .join('\n');
    expect(releaseCommands).not.toContain('github-image-gate.sh');
    expect(releaseCommands).toContain('github-image-import.sh');
    expect(releaseCommands).toContain('github-image-label.sh');

    const names = job.steps.map((step: { name?: string }) => step.name);
    expect(names.indexOf('Deploy and smoke-check')).toBeGreaterThan(
      names.indexOf('Publish verified public images'),
    );
    expect(names.indexOf('Publish complete npm package set')).toBeGreaterThan(
      names.indexOf('Deploy and smoke-check'),
    );
    expect(names).toContain('Tag stable candidate and publish release notes');
    expect(
      job.steps.some(
        (step: { uses?: string; if?: string }) =>
          step.uses?.startsWith('actions/download-artifact@') &&
          step.if?.includes('run_attempt'),
      ),
    ).toBe(true);
  });

  it('limits registry rehearsal to an explicit branch and publishes only after the image gate', () => {
    const workflow = parse(read('.github/workflows/registry-rehearsal.yml'));
    expect(workflow.on.push.branches).toEqual(['ci/ghcr-rehearsal']);
    expect(workflow.on.pull_request).toBeUndefined();
    const job = workflow.jobs.registry;
    expect(job['runs-on']).toBe(AFTER_MERGE_RUNNER);
    expect(workflow.jobs.transfer['runs-on']).toBe(AFTER_MERGE_RUNNER);
    expect(job.permissions).toEqual({ contents: 'read', packages: 'write' });
    const commands = job.steps
      .map((step: { run?: string }) => step.run || '')
      .join('\n');
    expect(
      commands.indexOf('bash scripts/ci/github-image-gate.sh'),
    ).toBeLessThan(
      commands.indexOf('bash scripts/ci/github-registry-rehearsal.sh'),
    );
    expect(
      job.steps.find(
        (step: { name?: string }) =>
          step.name === 'Publish and pull private images',
      ).if,
    ).toBeUndefined();
  });

  it.each([
    'docs_pages',
    'conductor',
    'tui',
    'web_ui',
    'release_rehearsal',
  ])('%s prepares the mounted checkout for container Git and path consumers', (name) => {
    const workflow = parse(read('.github/workflows/checks.yml'));
    const setup = workflow.jobs[name].steps.find(
      (step: { name?: string }) => step.name === 'Prepare container workspace',
    );
    expect(setup).toBeDefined();
    const dir = mkdtempSync(join(tmpdir(), 'github-container-'));
    try {
      execFileSync('git', ['init', '-q', dir]);
      const env = {
        ...process.env,
        GIT_CONFIG_GLOBAL: join(dir, 'gitconfig'),
        GIT_CONFIG_NOSYSTEM: '1',
        GITHUB_ENV: join(dir, 'env'),
        CI_PROJECT_DIR: '/host/path/not/mounted',
      };
      expect(
        spawnSync(
          'git',
          ['config', '--global', '--get-all', 'safe.directory'],
          { cwd: dir, env },
        ).status,
      ).not.toBe(0);
      execFileSync('sh', ['-eu', '-c', setup.run], { cwd: dir, env });
      expect(
        execFileSync(
          'git',
          ['config', '--global', '--get-all', 'safe.directory'],
          {
            cwd: dir,
            env,
            encoding: 'utf8',
          },
        ).trim(),
      ).toBe(dir);
      expect(
        execFileSync('git', ['rev-parse', '--show-toplevel'], {
          cwd: dir,
          env,
          encoding: 'utf8',
        }).trim(),
      ).toBe(dir);
      expect(readFileSync(env.GITHUB_ENV, 'utf8')).toBe(
        `CI_PROJECT_DIR=${dir}\n`,
      );
      expect(readFileSync(env.GIT_CONFIG_GLOBAL, 'utf8')).not.toContain(
        'directory = *',
      );
    } finally {
      rmSync(dir, { recursive: true, force: true });
    }
  });
  it('runs PR checks on the small and after-merge jobs on the larger WarpBuild tier without publication authority', () => {
    const workflow = parse(read('.github/workflows/checks.yml'));
    expect(Object.keys(workflow.on)).toEqual([
      'push',
      'pull_request',
      'workflow_dispatch',
    ]);
    expect(workflow.permissions).toEqual({ contents: 'read' });
    expect(workflow.on.push.branches).toEqual(['next', 'main']);
    const required = [
      'changes',
      'branch_policy',
      'phpcs',
      'phpmd',
      'phpstan',
      'bb_skill_version_gate',
      'docs_pages',
      'mr_title',
      'config_sync',
      'composer_audit',
      'compose_render',
      'conductor',
      'runtime_bwrap',
      'tui',
      'tui_musl',
      'web_ui',
      'image_gate',
      'release_rehearsal',
      'update_from_release',
    ];
    expect(workflow.jobs.required.needs.sort()).toEqual(required.sort());
    for (const [name, job] of Object.entries<Record<string, unknown>>(
      workflow.jobs,
    ))
      expect(job['runs-on'], name).toBe(
        name === 'image_gate'
          ? IMAGE_GATE_RUNNER
          : AFTER_MERGE.includes(name)
            ? AFTER_MERGE_RUNNER
            : CHECKS_RUNNER,
      );
    for (const name of required) {
      const job = workflow.jobs[name];
      expect(job.steps[0].with['persist-credentials']).toBe(false);
      if (name === 'changes') continue;
      expect(job.permissions).toBeUndefined();
      // After-merge jobs run on push, dispatch and PRs into main; the rest already ran in the PR.
      expect(job.if, name).toBe(
        AFTER_MERGE.includes(name)
          ? `(github.event_name != 'pull_request' || github.base_ref == 'main') && ${TESTS}`
          : ALWAYS.includes(name)
            ? "github.event_name != 'push'"
            : `github.event_name != 'push' && ${TESTS}`,
      );
      expect(job.needs, name).toBe(
        ALWAYS.includes(name) ? undefined : 'changes',
      );
    }
    const source = read('.github/workflows/checks.yml');
    expect(source).not.toMatch(
      /pull_request_target|blacksmith|packages: write|npm publish|docker push/,
    );
    const { report_failure, ...others } = workflow.jobs;
    expect(JSON.stringify(others)).not.toContain('secrets.');
    expect(report_failure).toBeDefined();
    expect(workflow.jobs.required.if).toBe('always()');
    expect(workflow.jobs.required.steps[0].run).toContain('success');
  });

  it('decides in a first job, with the run token only, whether the test jobs run', () => {
    const { changes } = parse(read('.github/workflows/checks.yml')).jobs;
    // Without an `if` it runs on every event, so its failure always reaches `required`.
    expect(changes.if).toBeUndefined();
    expect(changes.permissions).toEqual({ contents: 'read', actions: 'read' });
    expect(changes.outputs.tests).toBe('${{ steps.changes.outputs.tests }}');
    // HEAD^1 and HEAD^2 must be in the checkout.
    expect(changes.steps[0].with['fetch-depth']).toBe(2);
    const step = changes.steps[1];
    expect(step.id).toBe('changes');
    expect(step.env).toEqual({ GH_TOKEN: '${{ github.token }}' });
    // No pipe: it would hide a crashed script.
    expect(step.run).toBe(
      'bash scripts/ci/github-changes.sh >> "$GITHUB_OUTPUT"',
    );
  });

  it('tui_musl takes only names from bun-runtime that it exports', async () => {
    const script = parse(read('.github/workflows/checks.yml'))
      .jobs.tui_musl.steps.map((step: { run?: string }) => step.run ?? '')
      .join('\n');
    const names = script
      .match(/const \{([^}]*)\} = await import\(.*bun-runtime\.js/)?.[1]
      .split(',')
      .map((name: string) => name.trim())
      .filter(Boolean);
    expect(names).not.toHaveLength(0);
    // Computed path: a literal import makes `pnpm unused` count every export as used.
    const source = ['ui', 'src', 'bun-runtime.ts'].join('/');
    const runtime = await import(
      new URL(`../../../${source}`, import.meta.url).href
    );
    expect(Object.keys(runtime)).toEqual(expect.arrayContaining(names));
  });

  it('requires a real Bubblewrap lifecycle probe outside the unit-test container', () => {
    const workflow = parse(read('.github/workflows/checks.yml'));
    const job = workflow.jobs.runtime_bwrap;
    expect(job).toBeDefined();
    expect(job.container).toBeUndefined();
    expect(job.env.BAKERS_TEST_BWRAP_REQUIRED).toBe('1');
    // A dind Docker shares the runner's work dir, not the job's /tmp, so bind-mounted temp dirs live there.
    const lifecycle = job.steps.find((step: { run?: string }) =>
      step.run?.includes('protection-runtime.test.ts'),
    );
    expect(lifecycle.env.TMPDIR).toBe('${{ runner.temp }}');
    expect(workflow.jobs.required.needs).toContain('runtime_bwrap');
    const commands = job.steps
      .map((step: { run?: string }) => step.run ?? '')
      .join('\n');
    expect(commands).toContain('bubblewrap');
    expect(commands).toContain('conductor/tests/core/conductor-bwrap.test.ts');
  });

  it('sets up its own Node 22 before compose_render runs the Node-based contract scripts', () => {
    const steps = parse(read('.github/workflows/checks.yml')).jobs
      .compose_render.steps;
    const setup = steps.findIndex(
      (s: { uses?: string }) => s.uses === 'actions/setup-node@v4',
    );
    const gates = steps.findIndex((s: { run?: string }) =>
      s.run?.includes('bash tests/contract/compose.sh'),
    );
    expect(setup).toBeGreaterThanOrEqual(0);
    expect(steps[setup].with['node-version']).toBe('22');
    expect(setup).toBeLessThan(gates);
  });

  it('runs the self-host lifecycle on a disposable WarpBuild runner and names no old runner in any workflow', () => {
    const workflow = parse(read('.github/workflows/self-host-lifecycle.yml'));
    expect(workflow.jobs.lifecycle['runs-on']).toBe(
      'warp-ubuntu-latest-x64-4x',
    );
    const files = readdirSync(
      new URL('../../../../.github/workflows/', import.meta.url),
    ).filter((file) => file.endsWith('.yml'));
    expect(files.length).toBeGreaterThan(3);
    for (const file of files)
      expect(read(`.github/workflows/${file}`), file).not.toMatch(
        /github-runner-1|blacksmith/,
      );
  });

  it('uses the runner context in no job-level env, where GitHub rejects the whole workflow file', () => {
    const files = readdirSync(
      new URL('../../../../.github/workflows/', import.meta.url),
    ).filter((file) => file.endsWith('.yml'));
    for (const file of files)
      for (const [name, job] of Object.entries(
        parse(read(`.github/workflows/${file}`)).jobs ?? {},
      ))
        expect(
          JSON.stringify((job as { env?: unknown }).env ?? {}),
          `${file} › ${name}`,
        ).not.toContain('runner.');
  });

  it('lets a new PR revision cancel its old run, but never a later push cancel a branch run', () => {
    const workflow = parse(read('.github/workflows/checks.yml'));
    expect(workflow.concurrency['cancel-in-progress']).toBe(
      "${{ github.event_name == 'pull_request' }}",
    );
  });

  it('runs the after-merge jobs on every push, dispatch and PR into main, never on PRs into next', () => {
    const workflow = parse(read('.github/workflows/checks.yml'));
    const gate = workflow.jobs.image_gate.if;
    expect(gate).toBe(
      `(github.event_name != 'pull_request' || github.base_ref == 'main') && ${TESTS}`,
    );
    // The push run's tested images are what release.yml deploys (develop from next, app from main).
    expect(
      workflow.jobs.image_gate.steps.find(
        (s: { name?: string }) => s.name === 'Export tested runtime images',
      ).if,
    ).toBe("${{ github.event_name == 'push' }}");
    expect(
      existsSync(
        new URL(
          '../../../../.github/workflows/scheduled-checks.yml',
          import.meta.url,
        ),
      ),
    ).toBe(false);
    // `required` decides with the same expressions which skipped jobs are acceptable.
    const env = workflow.jobs.required.steps[0].env;
    expect(env.AFTER_MERGE_REQUIRED).toBe(`\${{ ${gate} }}`);
    for (const name of AFTER_MERGE) expect(workflow.jobs[name].if).toBe(gate);
    expect(env.CHECKS_REQUIRED).toBe(`\${{ ${workflow.jobs.phpcs.if} }}`);
    expect(env.ALWAYS_REQUIRED).toBe(
      `\${{ ${workflow.jobs.branch_policy.if} }}`,
    );
  });

  it.each([
    [
      'PR into next: image_gate skipped',
      'skipped',
      'success',
      'true',
      'false',
      0,
    ],
    [
      'PR into main: image_gate skipped',
      'skipped',
      'success',
      'true',
      'true',
      1,
    ],
    [
      'PR into next: image_gate failed',
      'failure',
      'success',
      'true',
      'false',
      1,
    ],
    ['PR into main: all passed', 'success', 'success', 'true', 'true', 0],
    ['PR: a check skipped', 'success', 'skipped', 'true', 'false', 1],
    ['push: only image_gate ran', 'success', 'skipped', 'false', 'true', 0],
    ['push: image_gate failed', 'failure', 'skipped', 'false', 'true', 1],
    ['push: image_gate skipped', 'skipped', 'skipped', 'false', 'true', 1],
  ])('required: %s', (_case, gate, other, checks, gateRequired, status) => {
    const step = parse(read('.github/workflows/checks.yml')).jobs.required
      .steps[0];
    const result = spawnSync('sh', ['-c', step.run], {
      env: {
        ...process.env,
        RESULTS: JSON.stringify({
          image_gate: { result: gate },
          tui_musl: { result: gate },
          release_rehearsal: { result: gate },
          phpcs: { result: other },
        }),
        CHECKS_REQUIRED: checks,
        AFTER_MERGE_REQUIRED: gateRequired,
        ALWAYS_REQUIRED: checks,
      },
    });
    expect(result.status).toBe(status);
  });

  // `changes` said tests=false: the test jobs are skipped.
  it.each([
    ['PR without test jobs passes', {}, 'true', 0],
    ['push to main without test jobs passes', PUSH_SKIPS, 'false', 0],
    ['a failed changes job fails', { changes: 'failure' }, 'true', 1],
    ['a skipped changes job fails', { changes: 'skipped' }, 'false', 1],
    ['a skipped docs_pages fails', { docs_pages: 'skipped' }, 'true', 1],
    ['a skipped mr_title fails', { mr_title: 'skipped' }, 'true', 1],
    ['a skipped branch_policy fails', { branch_policy: 'skipped' }, 'true', 1],
    ['a failed test job fails', { phpcs: 'failure' }, 'true', 1],
  ])('required: %s', (_case, results, always, status) => {
    const step = parse(read('.github/workflows/checks.yml')).jobs.required
      .steps[0];
    const jobs = {
      changes: 'success',
      branch_policy: 'success',
      mr_title: 'success',
      docs_pages: 'success',
      phpcs: 'skipped',
      image_gate: 'skipped',
      ...results,
    };
    const result = spawnSync('sh', ['-c', step.run], {
      env: {
        ...process.env,
        RESULTS: JSON.stringify(
          Object.fromEntries(
            Object.entries(jobs).map(([name, result]) => [name, { result }]),
          ),
        ),
        CHECKS_REQUIRED: 'false',
        AFTER_MERGE_REQUIRED: 'false',
        ALWAYS_REQUIRED: always,
      },
    });
    expect(result.status).toBe(status);
  });

  it.each([
    ['advisory audit failed', 'failure', 'success', 0],
    ['advisory audit cancelled', 'cancelled', 'success', 0],
    ['advisory audit skipped', 'skipped', 'success', 0],
    ['image_gate failed beside the audit', 'failure', 'failure', 1],
  ])('required on a PR into main: %s', (_case, audit, gate, status) => {
    const step = parse(read('.github/workflows/checks.yml')).jobs.required
      .steps[0];
    const result = spawnSync('sh', ['-c', step.run], {
      env: {
        ...process.env,
        RESULTS: JSON.stringify({
          composer_audit: { result: audit },
          image_gate: { result: gate },
          phpcs: { result: 'success' },
        }),
        CHECKS_REQUIRED: 'true',
        AFTER_MERGE_REQUIRED: 'true',
        ALWAYS_REQUIRED: 'true',
      },
    });
    expect(result.status).toBe(status);
  });

  it('keeps the run green on an audit finding and passes the finding on', () => {
    const job = parse(read('.github/workflows/checks.yml')).jobs.composer_audit;
    const step = job.steps.find((s: { id?: string }) => s.id === 'audit');
    expect(step['continue-on-error']).toBe(true);
    // A hanging audit must end as a failed step; a job timeout would fail the run.
    expect(step['timeout-minutes']).toBeLessThan(job['timeout-minutes']);
    expect(step.run).toContain('composer audit --locked --abandoned=report');
    expect(job.outputs).toEqual({
      // `outcome`, not `conclusion`: the latter is success under continue-on-error.
      audit: '${{ steps.audit.outcome }}',
      check_run: '${{ job.check_run_id }}',
    });
  });

  describe('reporting an audit finding', () => {
    type Needs = Record<
      string,
      { result: string; outputs?: Record<string, string> }
    >;
    const needs = (audit: string, other = 'success'): Needs => ({
      composer_audit: {
        result: 'success',
        outputs: { audit, check_run: '42' },
      },
      phpcs: { result: other },
    });
    const report = () =>
      parse(read('.github/workflows/checks.yml')).jobs.report_failure;
    // The operators used here mean the same in JavaScript; only the functions need a translation.
    const evaluate = (
      expression: string,
      jobs: Needs,
      event = 'push',
      ref = 'refs/heads/next',
    ) =>
      new Function(
        'needs',
        'github',
        `return ${expression
          .replace(/^\$\{\{|\}\}$/g, '')
          .replaceAll('always()', 'true')
          .replaceAll(
            "contains(needs.*.result, 'failure')",
            "Object.values(needs).some((job) => job.result === 'failure')",
          )}`,
      )(jobs, { event_name: event, ref });

    it.each([
      ['finding on a next push', needs('failure'), 'push', 'next', true],
      [
        'finding on a next dispatch',
        needs('failure'),
        'workflow_dispatch',
        'next',
        true,
      ],
      ['clean audit in a green run', needs('success'), 'push', 'next', false],
      ['finding on main', needs('failure'), 'push', 'main', false],
      ['finding in a PR', needs('failure'), 'pull_request', 'next', false],
      [
        'finding beside a failed job',
        needs('failure', 'failure'),
        'push',
        'next',
        true,
      ],
      [
        'failed job, clean audit',
        needs('success', 'failure'),
        'push',
        'next',
        true,
      ],
    ])('decides whether to run: %s', (_case, jobs, event, branch, runs) => {
      expect(evaluate(report().if, jobs, event, `refs/heads/${branch}`)).toBe(
        runs,
      );
    });

    it('may fail without failing the run only when no job failed', () => {
      const tolerate = report()['continue-on-error'];
      expect(evaluate(tolerate, needs('failure'))).toBe(true);
      expect(evaluate(tolerate, needs('failure', 'failure'))).toBe(false);
    });

    it.each([
      [
        'audit only',
        needs('failure'),
        'composer_audit (https://ci/runs/1/job/42)',
      ],
      [
        'audit and a failed job',
        needs('failure', 'failure'),
        'composer_audit (https://ci/runs/1/job/42), phpcs',
      ],
      ['a failed job only', needs('success', 'failure'), 'phpcs'],
    ])('names %s in FAILED_JOBS', (_case, jobs, expected) => {
      const { run } = report().steps.find((s: { run?: string }) =>
        s.run?.includes('FAILED_JOBS='),
      );
      const line = run
        .split('\n')
        .find((l: string) => l.startsWith('FAILED_JOBS='));
      const result = spawnSync(
        'sh',
        ['-euc', `${line}\nprintf %s "$FAILED_JOBS"`],
        {
          encoding: 'utf8',
          env: {
            ...process.env,
            NEEDS: JSON.stringify(jobs),
            RUN_URL: 'https://ci/runs/1',
          },
        },
      );
      expect(result.stdout).toBe(expected);
    });
  });

  describe('the images a release deploys', () => {
    const step = () =>
      parse(read('.github/workflows/release.yml')).jobs.release.steps.find(
        (s: { name?: string }) => s.name === 'Resolve image source',
      );
    // Stub gh answers the jobs of the source run and the lookup of the next run for `candidate`.
    const resolve = (
      branch: string,
      imageGate: string,
      nextRuns: unknown[],
    ) => {
      const dir = mkdtempSync(join(tmpdir(), 'image-source-'));
      try {
        writeFileSync(join(dir, 'git'), '#!/bin/sh\necho candidate\n', {
          mode: 0o755,
        });
        writeFileSync(
          join(dir, 'gh'),
          `#!/bin/bash
case "$2" in
  */runs/50/jobs*) body='${JSON.stringify({
    jobs: [
      { name: 'phpcs', conclusion: 'skipped' },
      { name: 'image_gate', conclusion: imageGate },
    ],
  })}' ;;
  *head_sha=candidate*) body='${JSON.stringify({ workflow_runs: nextRuns })}' ;;
  */runs/7/artifacts*) body='{"artifacts":[{"name":"verified-images-2","expired":false}]}' ;;
  *) exit 1 ;;
esac
jq -r "$4" <<<"$body"
`,
          { mode: 0o755 },
        );
        const githubEnv = join(dir, 'github_env');
        writeFileSync(githubEnv, '');
        const { status } = spawnSync(
          'bash',
          ['-e', '-o', 'pipefail', '-c', step().run],
          {
            cwd: new URL('../../../../', import.meta.url).pathname,
            env: {
              ...process.env,
              PATH: `${dir}:${process.env.PATH}`,
              GITHUB_ENV: githubEnv,
              GITHUB_REPOSITORY: 'o/r',
              RELEASE_BRANCH: branch,
              RELEASE_HEAD: 'head',
              RUN_ID: '50',
              RUN_ATTEMPT: '1',
            },
          },
        );
        return {
          status,
          env: readFileSync(githubEnv, 'utf8').trim().split('\n'),
        };
      } finally {
        rmSync(dir, { recursive: true, force: true });
      }
    };

    it.each([
      ['next', 'success'],
      ['main', 'success'],
    ])('are those of the %s run that tested them', (branch, gate) => {
      expect(resolve(branch, gate, [])).toEqual({
        status: 0,
        env: ['SOURCE_RUN_ID=50', 'SOURCE_RUN_ATTEMPT=1', 'IMAGE_COMMIT=head'],
      });
    });

    it('are those of the next run when the main run skipped its image gate', () => {
      expect(resolve('main', 'skipped', [{ id: 7 }])).toEqual({
        status: 0,
        env: [
          'SOURCE_RUN_ID=7',
          'SOURCE_RUN_ATTEMPT=2',
          'IMAGE_COMMIT=candidate',
        ],
      });
    });

    it.each([
      ['main skipped its gate and next has no green run', 'main', 'skipped'],
      ['a next run skipped its gate', 'next', 'skipped'],
      ['the gate has no result', 'main', ''],
    ])('fail the release when %s', (_case, branch, gate) => {
      expect(resolve(branch, gate, []).status).not.toBe(0);
    });
  });

  it('files failures of next pushes and dispatches as a bakers.build ticket', () => {
    const workflow = parse(read('.github/workflows/checks.yml'));
    const job = workflow.jobs.report_failure;
    expect(job.needs.sort()).toEqual(workflow.jobs.required.needs.sort());
    for (const guard of [
      'always()',
      "contains(needs.*.result, 'failure')",
      "github.ref == 'refs/heads/next'",
      "github.event_name == 'push'",
      "github.event_name == 'workflow_dispatch'",
    ])
      expect(job.if).toContain(guard);
    expect(job.steps[0].with['persist-credentials']).toBe(false);
    const step = job.steps.find((s: { run?: string }) =>
      s.run?.includes('github-failure-ticket.sh'),
    );
    expect(step.env).toMatchObject({
      BB_CI_CLIENT_ID: '${{ secrets.BB_CI_CLIENT_ID }}',
      BB_CI_CLIENT_SECRET: '${{ secrets.BB_CI_CLIENT_SECRET }}',
    });
    expect(step.run).toMatch(/npm install -g @bakers-build\/bakers@\d/);
    expect(step.run).toContain('--auth-type client_credentials');
    expect(step.run).toContain('--base-url https://app.bakers.build');
    expect(step.run).toContain('--secret-env BB_CI_CLIENT_SECRET');
    expect(step.run).not.toContain('$BB_CI_CLIENT_SECRET');
    expect(step.env).toMatchObject({
      WORKFLOW: 'GitHub checks',
      BRANCH: 'next',
    });
  });

  it('files a failed release on next or main as its own bakers.build ticket', () => {
    const workflow = parse(read('.github/workflows/release.yml'));
    const job = workflow.jobs.report_failure;
    expect(job.needs).toBe('release');
    for (const guard of [
      'always()',
      "needs.release.result == 'failure'",
      '"next"',
      '"main"',
      'github.event.workflow_run.head_branch',
    ])
      expect(job.if).toContain(guard);
    // container: jobs fail on the self-hosted runner a tier can be sent back to.
    expect(job.container).toBeUndefined();
    expect(job['runs-on']).toBe(CHECKS_RUNNER);
    expect(job.steps[0].with).toMatchObject({
      ref: '${{ github.event.workflow_run.head_sha }}',
      'persist-credentials': false,
    });
    const step = job.steps.find((s: { run?: string }) =>
      s.run?.includes('github-failure-ticket.sh'),
    );
    expect(step.env).toMatchObject({
      WORKFLOW: 'GitHub release',
      BRANCH: '${{ github.event.workflow_run.head_branch }}',
      FAILED_JOBS: 'release',
      GITHUB_SHA: '${{ github.event.workflow_run.head_sha }}',
      BB_CI_CLIENT_ID: '${{ secrets.BB_CI_CLIENT_ID }}',
      BB_CI_CLIENT_SECRET: '${{ secrets.BB_CI_CLIENT_SECRET }}',
    });
    expect(step.run).toContain('--secret-env BB_CI_CLIENT_SECRET');
    expect(step.run).not.toContain('$BB_CI_CLIENT_SECRET');
  });

  describe('a release overtaken by a newer push', () => {
    const HEAD = 'd7cd4407e607021c45f125966109a83f386afebf';
    const NEWER = '274e1b11465985b58c356e17c45dea9a0ea6101a';
    const root = new URL('../../../../', import.meta.url).pathname;

    // Stub gh prints STUB_SHA or exits STUB_GH_STATUS; stub docker records its calls.
    const run = (script: string, stub: { sha?: string; ghStatus?: number }) => {
      const dir = mkdtempSync(join(tmpdir(), 'release-head-'));
      try {
        const bin = join(dir, 'bin');
        execFileSync('mkdir', [bin]);
        writeFileSync(
          join(bin, 'gh'),
          '#!/bin/sh\n[ "${STUB_GH_STATUS:-0}" = 0 ] || exit "$STUB_GH_STATUS"\nprintf "%s\\n" "$STUB_SHA"\n',
          { mode: 0o755 },
        );
        writeFileSync(
          join(bin, 'docker'),
          `#!/bin/sh\necho "$*" >> ${join(dir, 'docker.log')}\n`,
          { mode: 0o755 },
        );
        const githubEnv = join(dir, 'github_env');
        writeFileSync(githubEnv, '');
        const result = spawnSync(
          'bash',
          ['-e', '-o', 'pipefail', '-c', script],
          {
            cwd: root,
            encoding: 'utf8',
            env: {
              ...process.env,
              PATH: `${bin}:${process.env.PATH}`,
              GITHUB_ENV: githubEnv,
              GITHUB_REPOSITORY: 'bakers-build/bakers-build',
              RELEASE_BRANCH: 'next',
              RELEASE_HEAD: HEAD,
              GH_TOKEN: 'token',
              GITHUB_ACTOR: 'ci',
              STUB_SHA: stub.sha ?? '',
              STUB_GH_STATUS: String(stub.ghStatus ?? 0),
            },
          },
        );
        const dockerLog = join(dir, 'docker.log');
        return {
          ...result,
          githubEnv: readFileSync(githubEnv, 'utf8'),
          docker: existsSync(dockerLog) ? readFileSync(dockerLog, 'utf8') : '',
        };
      } finally {
        rmSync(dir, { recursive: true, force: true });
      }
    };
    const headCheck = 'bash scripts/ci/github-release-head.sh';

    it('lets the current head proceed', () => {
      const result = run(headCheck, { sha: HEAD });
      expect(result.status).toBe(0);
      expect(result.stdout.trim()).toBe('current');
      expect(result.githubEnv).toBe('');
    });

    it('stops a superseded head without failing and marks the rest of the job skipped', () => {
      const result = run(headCheck, { sha: NEWER });
      expect(result.status).toBe(0);
      expect(result.stdout.trim()).toBe('superseded');
      expect(result.githubEnv).toContain('RELEASE_SUPERSEDED=1');
    });

    it.each([
      ['the branch ref cannot be read', { ghStatus: 1 }],
      ['the branch ref is empty', { sha: '' }],
    ])('fails when %s', (_case, stub) => {
      const result = run(headCheck, stub);
      expect(result.status).not.toBe(0);
      expect(result.githubEnv).not.toContain('RELEASE_SUPERSEDED');
    });

    it('checks the head only through the script and skips every later step once superseded', () => {
      const raw = read('.github/workflows/release.yml');
      expect(raw).not.toContain('git/ref/heads');
      const steps: { name?: string; if?: string }[] =
        parse(raw).jobs.release.steps;
      const first = steps.findIndex(
        (s) => s.name === 'Check branch and candidate',
      );
      expect(first).toBeGreaterThan(-1);
      for (const step of steps.slice(first + 1)) {
        if (step.if === 'always()') continue;
        expect(step.if, step.name).toContain("env.RELEASE_SUPERSEDED != '1'");
      }
    });

    it('promotes no image digest when the branch moved on during the release', () => {
      const promote = parse(
        read('.github/workflows/release.yml'),
      ).jobs.release.steps.find(
        (s: { name?: string }) => s.name === 'Promote verified image digests',
      );
      const result = run(promote.run, { sha: NEWER });
      expect(result.status).toBe(0);
      expect(result.docker).toBe('');
      expect(result.githubEnv).toContain('RELEASE_SUPERSEDED=1');
    });
  });

  it('runs no PM bot job on GitHub', () => {
    const checks = parse(read('.github/workflows/checks.yml'));
    expect(Object.keys(checks.jobs)).not.toContain('pm_bot');
    expect(checks.jobs.required.needs).not.toContain('pm_bot');
  });

  // The commands that do the validating in each job; install and setup lines are not pinned.
  const VALIDATION_COMMANDS: Record<string, string[]> = {
    phpcs: [
      './vendor/bin/phpcs -d memory_limit=512M --standard=phpcs.xml.dist',
    ],
    phpmd: [
      "php -d error_reporting='E_ALL & ~E_DEPRECATED' ./vendor/bin/phpmd web/modules/custom,web/themes/custom text phpmd.xml.dist --exclude 'tests/*,**/tests/*,**/node_modules/*'",
    ],
    phpstan: [
      './vendor/bin/phpstan analyse --configuration=phpstan.neon.dist --memory-limit 1G',
    ],
    docs_pages: [
      'node docs/scripts/check-pages.mjs',
      'node --test docs/scripts/manual.test.mjs docs/scripts/marketplace.test.mjs docs/scripts/third-party.test.mjs docs/scripts/config-fields.test.mjs',
      // The contracts that read docs/ and need no package install; a docs-only PR skips the conductor job.
      'bash tests/contract/commit-convention.sh',
      'bash tests/contract/merge-request-options.sh',
      'bash tests/contract/old-name-gate.sh',
      'bash tests/contract/test-project-guard.sh',
      'bash tests/contract/test-users.sh',
      'node tests/contract/runner-wording.mjs',
      'python3 tests/contract/skill-references.py',
    ],
    config_sync: [
      'bash tests/config-sync/check-config-sync.sh',
      'bash tests/config-sync/check-ci-wiring.sh',
    ],
    compose_render: ['bash tests/contract/compose.sh'],
    conductor: [
      'pnpm run build:all',
      'pnpm run typecheck',
      'pnpm run lint',
      'pnpm run unused',
      'pnpm run duplication',
      'pnpm run test:vitest',
    ],
    tui: ['pnpm run build:all', 'pnpm run test:tui'],
    tui_musl: [
      'pnpm run build:all',
      'node bin/bakers ui --print-config',
      'OPENTUI_LIBC=musl pnpm run test:tui',
    ],
    web_ui: [
      'pnpm run build',
      'pnpm exec storybook build',
      'bash tests/contract/layout-components.sh',
      'bash tests/contract/data-display-components.sh',
      'bash tests/contract/token-discipline.sh',
      'bash tests/contract/time-format.sh',
      'bash tests/contract/run-detail-overlay.sh',
      'bash tests/contract/island-links.sh',
      'node tests/contract/appearance.mjs',
      'node tests/contract/period-range.mjs',
      'node tests/contract/icon-storybook.mjs',
    ],
  };

  it.each(
    Object.entries(VALIDATION_COMMANDS),
  )('%s runs its validation commands', (name, expected) => {
    const workflow = parse(read('.github/workflows/checks.yml'));
    const commands = workflow.jobs[name].steps
      .map((step: { run?: string }) => step.run ?? '')
      .join('\n');
    for (const command of expected) expect(commands).toContain(command);
  });
});
