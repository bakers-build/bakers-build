// The GitHub forge backend: a GitHub App's installation token, minted with
// an RS256 app JWT, scoped to the one configured repository and cached until
// shortly before it expires; or, with `auth: 'gh'`, the conductor's own `gh`
// login. The repository comes from config, never from a clone's `origin`.

import { createSign } from 'node:crypto';
import {
  type CheckStatus,
  cliToken,
  envCredential,
  type ForgeBackend,
  type ForgeBackendContext,
  type ForgeBackendFactory,
  type ForgeCheck,
  type ForgeChecks,
  type ForgePr,
  type JobStatus,
  requestJson,
  requestText,
  tail,
} from '@bakers-build/addon-forge/backend';

const API = 'https://api.github.com';
const REFRESH_MS = 60_000;

interface Settings {
  repository: string;
  gh: boolean;
  appId: string;
  installationId: string;
  privateKey: string;
}

function settingsOf(raw: unknown, context: ForgeBackendContext): Settings {
  const s = (raw ?? {}) as Record<string, unknown>;
  if (
    typeof s.repository !== 'string' ||
    !/^[\w.-]+\/[\w.-]+$/.test(s.repository)
  )
    throw new Error("repository must be 'owner/repo'");
  if (s.auth === 'gh')
    return {
      repository: s.repository,
      gh: true,
      appId: '',
      installationId: '',
      privateKey: '',
    };
  if (s.auth !== undefined)
    throw new Error("auth must be 'gh' or left out for a GitHub App");
  for (const k of ['app_id', 'installation_id'])
    if (typeof s[k] !== 'number' && (typeof s[k] !== 'string' || s[k] === ''))
      throw new Error(`${k} must be the App's numeric ${k.replace('_', ' ')}`);
  const privateKey =
    typeof s.private_key === 'string'
      ? s.private_key
      : typeof s.private_key_env === 'string' && s.private_key_env
        ? envCredential(context, 'private_key_env', s.private_key_env)
        : undefined;
  if (!privateKey)
    throw new Error(
      'private_key or private_key_env (naming a set environment variable) must give the App private key',
    );
  return {
    repository: s.repository,
    gh: false,
    appId: String(s.app_id),
    installationId: String(s.installation_id),
    privateKey,
  };
}

const b64url = (v: string | Buffer) => Buffer.from(v).toString('base64url');

function appJwt(appId: string, key: string): string {
  const now = Math.floor(Date.now() / 1000);
  const head = `${b64url(JSON.stringify({ alg: 'RS256', typ: 'JWT' }))}.${b64url(
    JSON.stringify({ iat: now - 60, exp: now + 540, iss: appId }),
  )}`;
  return `${head}.${createSign('RSA-SHA256').update(head).sign(key, 'base64url')}`;
}

interface Pull {
  number: number;
  html_url: string;
  head: { ref: string; sha: string };
  base: { ref: string };
  title: string;
  merged?: boolean;
  mergeable?: boolean | null;
  merged_at?: string | null;
}

const prOf = (p: Pull): ForgePr => ({
  number: p.number,
  url: p.html_url,
  head: p.head.ref,
  base: p.base.ref,
  title: p.title,
  headSha: p.head.sha,
});

function runStatus(r: {
  status: string;
  conclusion: string | null;
}): CheckStatus {
  if (r.status !== 'completed') return 'pending';
  return ['success', 'neutral', 'skipped'].includes(r.conclusion ?? '')
    ? 'success'
    : 'failure';
}

/** `waiting`, `pending` and `requested` jobs have not started either. */
function jobStatus(status: string): JobStatus {
  return status === 'in_progress' || status === 'completed' ? status : 'queued';
}

function stateStatus(state: string): CheckStatus {
  if (state === 'success') return 'success';
  return state === 'pending' ? 'pending' : 'failure';
}

interface WorkflowRun {
  id: number;
  workflow_id: number;
  check_suite_id: number;
  run_started_at: string;
}

/**
 * GitHub's answer when the plan has no branch rules (a private repository
 * without Pro). Any other 403, a missing permission or a rate limit, can hide
 * real rules and stays an error.
 */
function planWithoutRules(err: unknown): string | undefined {
  const message = err instanceof Error ? err.message : '';
  return / answered 403: .*?(Upgrade to GitHub [\w ]+ or make this repository public[^"]*)/s.exec(
    message,
  )?.[1];
}

const NO_RUN = {
  run_id: null,
  job_id: null,
  run_started_at: null,
  job_status: null,
  started_at: null,
  step: null,
} as const;

const basic = (token: string) =>
  Buffer.from(`x-access-token:${token}`).toString('base64');

const unsupported = async (): Promise<never> => {
  throw new Error(
    'origin issues are unsupported on GitHub; record the step in Problems',
  );
};

const factory: ForgeBackendFactory = async (raw, context) => {
  const s = settingsOf(raw, context);
  const doFetch = context.fetch ?? fetch;
  const [owner] = s.repository.split('/');
  const repo = `${API}/repos/${s.repository}`;
  let token: { value: string; until: number } | undefined;
  // Every JWT and token ever minted: a value replaced by a refresh may still be echoed.
  const minted: string[] = [];
  const ghToken = cliToken(
    'gh',
    ['auth', 'token', '--hostname', 'github.com'],
    minted,
  );

  const accessToken = async (): Promise<string> => {
    if (s.gh) {
      const value = await ghToken();
      if (!minted.includes(basic(value))) minted.push(basic(value));
      return value;
    }
    if (token && Date.now() < token.until) return token.value;
    const jwt = appJwt(s.appId, s.privateKey);
    minted.push(jwt);
    const out = (await requestJson(
      doFetch,
      `${API}/app/installations/${s.installationId}/access_tokens`,
      {
        method: 'POST',
        headers: {
          authorization: `Bearer ${jwt}`,
          accept: 'application/vnd.github+json',
          'content-type': 'application/json',
        },
        body: JSON.stringify({ repositories: [s.repository.split('/')[1]] }),
      },
    )) as { token: string; expires_at: string };
    minted.push(out.token, basic(out.token));
    token = {
      value: out.token,
      until: Date.parse(out.expires_at) - REFRESH_MS,
    };
    return out.token;
  };

  const api = async (
    path: string,
    init: {
      method?: string;
      body?: unknown;
      allow404?: boolean;
      text?: boolean;
    } = {},
  ) =>
    // An absolute URL reaches the API outside the repository (user search).
    (init.text ? requestText : requestJson)(
      doFetch,
      path.startsWith(API) ? path : `${repo}${path}`,
      {
        method: init.method ?? 'GET',
        headers: {
          authorization: `Bearer ${await accessToken()}`,
          accept: 'application/vnd.github+json',
          'content-type': 'application/json',
        },
        ...(init.body === undefined ? {} : { body: JSON.stringify(init.body) }),
        ...(init.allow404 ? { allow404: true } : {}),
      },
    );

  const pull = async (n: number) => (await api(`/pulls/${n}`)) as Pull;

  const backend: ForgeBackend = {
    id: 'github',
    secrets: () => [...(s.privateKey ? [s.privateKey] : []), ...minted],
    gitAuth: async () => ({
      url: `https://github.com/${s.repository}.git`,
      header: `Authorization: Basic ${basic(await accessToken())}`,
    }),
    findOpenPr: async (head) => {
      const list = (await api(
        `/pulls?state=open&head=${encodeURIComponent(`${owner}:${head}`)}`,
      )) as Pull[];
      const found = list.find((p) => p.head.ref === head);
      return found && prOf(found);
    },
    createPr: async ({ head, base, title, body }) =>
      prOf(
        (await api('/pulls', {
          method: 'POST',
          body: { head, base, title, body },
        })) as Pull,
      ),
    updatePr: async (pr, { title, body, base }) =>
      prOf(
        (await api(`/pulls/${pr.number}`, {
          method: 'PATCH',
          body: { title, body, base },
        })) as Pull,
      ),
    openPrsWithBase: async (base) =>
      (
        (await api(
          `/pulls?state=open&base=${encodeURIComponent(base)}&per_page=100`,
        )) as Pull[]
      )
        .filter((p) => p.base.ref === base)
        .map(prOf),
    checks: async (ref, base, opts = {}): Promise<ForgeChecks> => {
      let rulesUnavailable: string | undefined;
      const at = encodeURIComponent(ref);
      const b = encodeURIComponent(base);
      const [runs, status, rules, branch] = await Promise.all([
        api(`/commits/${at}/check-runs?filter=all&per_page=100`) as Promise<{
          total_count?: number;
          check_runs: {
            id: number;
            name: string;
            status: string;
            conclusion: string | null;
            started_at?: string | null;
            head_sha: string;
            check_suite?: { id: number } | null;
            app?: { slug: string } | null;
          }[];
        }>,
        api(`/commits/${at}/status`) as Promise<{
          statuses: { context: string; state: string }[];
        }>,
        api(`/rules/branches/${b}`, { allow404: true }).catch((err) => {
          const answer = planWithoutRules(err);
          if (answer === undefined) throw err;
          rulesUnavailable = `unavailable (403): ${answer}`;
          return undefined;
        }) as Promise<
          | {
              type: string;
              parameters?: { required_status_checks?: { context: string }[] };
            }[]
          | undefined
        >,
        api(`/branches/${b}`, { allow404: true }) as Promise<
          | {
              protection?: { required_status_checks?: { contexts?: string[] } };
            }
          | undefined
        >,
      ]);
      const required = new Set<string>([
        ...(rules ?? [])
          .filter((r) => r.type === 'required_status_checks')
          .flatMap((r) => r.parameters?.required_status_checks ?? [])
          .map((c) => c.context),
        ...(branch?.protection?.required_status_checks?.contexts ?? []),
      ]);
      // shortcut: one page only; a partial list could hide a newer attempt, so refuse it; paginate when this trips.
      if ((runs.total_count ?? 0) > runs.check_runs.length)
        throw new Error(
          `${ref} has ${runs.total_count} check runs, more than the ${runs.check_runs.length} one page holds; the result would be partial`,
        );
      // `ref` may be a branch: the runs lookup needs the commit the check runs report.
      const sha = runs.check_runs[0]?.head_sha;
      const workflowRuns = sha
        ? (
            (await api(
              `/actions/runs?head_sha=${encodeURIComponent(sha)}&per_page=100`,
            )) as { workflow_runs: WorkflowRun[] }
          ).workflow_runs
        : [];
      const bySuite = new Map(workflowRuns.map((w) => [w.check_suite_id, w]));
      const newest = new Map<number, WorkflowRun>();
      for (const w of workflowRuns) {
        const kept = newest.get(w.workflow_id);
        if (
          !kept ||
          w.run_started_at > kept.run_started_at ||
          (w.run_started_at === kept.run_started_at && w.id > kept.id)
        )
          newest.set(w.workflow_id, w);
      }
      let jobs = runs.check_runs.map((r) => ({
        r,
        w: r.check_suite ? bySuite.get(r.check_suite.id) : undefined,
      }));
      if (!opts.allRuns) {
        // An Actions check run without a listed run belongs to an earlier attempt.
        jobs = jobs.filter(({ r, w }) =>
          w
            ? newest.get(w.workflow_id) === w
            : r.app?.slug !== 'github-actions',
        );
        // A re-run attempt is a newer check run of the same name in the same run.
        const latest = new Map<string, number>();
        const key = (j: (typeof jobs)[number]) =>
          `${j.w?.id ?? ''}\0${j.r.name}`;
        for (const j of jobs)
          latest.set(key(j), Math.max(latest.get(key(j)) ?? 0, j.r.id));
        jobs = jobs.filter((j) => latest.get(key(j)) === j.r.id);
      }
      // Check runs carry no steps; the jobs of their workflow run do.
      const running = new Set(
        jobs.flatMap(({ r, w }) =>
          w && r.status === 'in_progress' ? [w.id] : [],
        ),
      );
      const steps = new Map<number, string | undefined>();
      await Promise.all(
        [...running].map(async (id) => {
          const out = (await api(`/actions/runs/${id}/jobs?per_page=100`)) as {
            jobs: { id: number; steps?: { name: string; status: string }[] }[];
          };
          for (const j of out.jobs)
            steps.set(
              j.id,
              j.steps?.find((st) => st.status === 'in_progress')?.name,
            );
        }),
      );
      const isRequired = (name: string) =>
        rulesUnavailable !== undefined || required.has(name);
      const rows: ForgeCheck[] = [
        ...jobs.map(({ r, w }) => ({
          name: r.name,
          status: runStatus(r),
          required: isRequired(r.name),
          conclusion: r.conclusion,
          ...(w
            ? {
                run_id: w.id,
                // An Actions job's id is its check run's id.
                job_id: r.id,
                run_started_at: w.run_started_at,
                job_status: jobStatus(r.status),
                // GitHub sends a queued job's creation time as its start.
                started_at:
                  jobStatus(r.status) === 'queued'
                    ? null
                    : (r.started_at ?? null),
                step:
                  r.status === 'in_progress' ? (steps.get(r.id) ?? null) : null,
              }
            : NO_RUN),
        })),
        ...status.statuses.map((st) => ({
          name: st.context,
          status: stateStatus(st.state),
          required: isRequired(st.context),
          conclusion: st.state,
          ...NO_RUN,
        })),
      ];
      for (const name of required)
        if (!rows.some((r) => r.name === name))
          rows.push({
            name,
            status: 'missing',
            required: true,
            conclusion: null,
            ...NO_RUN,
          });
      return rulesUnavailable === undefined
        ? rows
        : Object.assign(rows, { rulesUnavailable });
    },
    mergeBlocker: async (pr) => {
      const p = await pull(pr.number);
      if (p.mergeable === null || p.mergeable === undefined)
        return 'mergeability is not computed yet; call again shortly';
      return p.mergeable ? undefined : 'merge conflict with its base';
    },
    merge: async (pr, o) => {
      await api(`/pulls/${pr.number}/merge`, {
        method: 'PUT',
        body: {
          merge_method: o.method,
          commit_title: o.subject,
          commit_message: o.body,
          sha: pr.headSha,
        },
      });
      if (o.deleteSource)
        await api(
          `/git/refs/heads/${pr.head.split('/').map(encodeURIComponent).join('/')}`,
          {
            method: 'DELETE',
          },
        );
    },
    isMerged: async (pr) => (await pull(pr.number)).merged === true,
    // The API redirects to a signed download URL; fetch follows it.
    jobLog: async (jobId, maxBytes) => {
      const log = (await api(`/actions/jobs/${jobId}/logs`, {
        allow404: true,
        text: true,
      })) as string | undefined;
      if (log !== undefined) return tail(log, maxBytes);
      // GitHub answers 404 for an unfinished job's log too.
      const job = (await api(`/actions/jobs/${jobId}`, {
        allow404: true,
      })) as { status: string } | undefined;
      if (!job) throw new Error(`job ${jobId} is not a job of ${s.repository}`);
      const status = jobStatus(job.status);
      throw new Error(
        status === 'completed'
          ? `job ${jobId} of ${s.repository} has finished, but GitHub serves no log for it`
          : `job ${jobId} of ${s.repository} is still ${status === 'queued' ? 'queued' : 'running'}; its log is available after it finishes`,
      );
    },
    // A rerun is a new attempt of the same run, so `checks` keeps its run id.
    rerunFailed: async (runId) => {
      try {
        await api(`/actions/runs/${runId}/rerun-failed-jobs`, {
          method: 'POST',
          text: true,
        });
      } catch (err) {
        const msg = err instanceof Error ? err.message : String(err);
        if (!/ answered 403: /.test(msg)) throw err;
        throw new Error(
          `rerunning needs the GitHub App's Actions: Read and write permission (or a gh login with the repo scope); GitHub said: ${msg}`,
        );
      }
      return runId;
    },
    issueLabels: unsupported,
    updateIssueLabels: unsupported,
    commentIssue: unsupported,
    addReviewers: async (pr, mails) => {
      const requested: string[] = [];
      const skipped: { mail: string; reason: string }[] = [];
      for (const mail of mails) {
        // Search sees public e-mails only; an ambiguous hit is no match.
        const found = (await api(
          `${API}/search/users?q=${encodeURIComponent(`${mail} in:email`)}`,
        )) as { total_count: number; items: { login: string }[] };
        const login =
          found.total_count === 1 ? found.items[0]?.login : undefined;
        if (!login) {
          skipped.push({
            mail,
            reason: 'no GitHub user with this public e-mail',
          });
          continue;
        }
        try {
          await api(`/pulls/${pr.number}/requested_reviewers`, {
            method: 'POST',
            body: { reviewers: [login] },
          });
          requested.push(mail);
        } catch (err) {
          // 422: GitHub refuses this reviewer (the author, no access); others still go.
          const msg = err instanceof Error ? err.message : String(err);
          if (!/ answered 422: /.test(msg)) throw err;
          skipped.push({ mail, reason: msg });
        }
      }
      return { requested, skipped };
    },
    release: async (tag) => {
      const at = encodeURIComponent(tag);
      const r = (await api(`/releases/tags/${at}`, { allow404: true })) as
        | {
            id: number;
            tag_name: string;
            html_url: string;
            body: string | null;
            draft: boolean;
            immutable?: boolean;
          }
        | undefined;
      if (!r || r.draft) return undefined;
      // The commits API also resolves an annotated tag to its commit.
      const commit = (await api(`/commits/tags%2F${at}`)) as { sha: string };
      return {
        id: r.id,
        tag: r.tag_name,
        url: r.html_url,
        body: r.body ?? '',
        sha: commit.sha,
        immutable: r.immutable === true,
      };
    },
    updateReleaseBody: async (release, body) => {
      const latest = (await api('/releases/latest', { allow404: true })) as
        | { id: number }
        | undefined;
      try {
        await api(`/releases/${release.id}`, {
          method: 'PATCH',
          // GitHub documents make_latest as true by default: another release keeps the mark.
          body: {
            body,
            ...(latest && latest.id !== release.id
              ? { make_latest: 'false' }
              : {}),
          },
        });
      } catch (err) {
        const msg = err instanceof Error ? err.message : String(err);
        const hints = [
          ...(release.immutable
            ? [`release ${release.tag} is immutable on GitHub`]
            : []),
          ...(/ answered 40[34]: /.test(msg)
            ? [
                "editing a release needs the GitHub App's Contents: Read and write permission, and Workflows: Read and write when the release's commit changes workflow files (or a gh login with the repo and workflow scopes)",
              ]
            : []),
          `GitHub said: ${msg}`,
        ];
        throw new Error(hints.join('; '));
      }
    },
    // shortcut: the newest 100 closed PRs of the branch; paginate when a branch has more.
    mergedHeads: async (head, base) =>
      (
        (await api(
          `/pulls?state=closed&head=${encodeURIComponent(`${owner}:${head}`)}&base=${encodeURIComponent(base)}&per_page=100`,
        )) as Pull[]
      )
        .filter(
          (p) => p.merged_at && p.head.ref === head && p.base.ref === base,
        )
        .map((p) => p.head.sha),
  };
  return backend;
};

export default factory;
