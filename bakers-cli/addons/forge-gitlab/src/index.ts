// The GitLab forge backend: a Project Access Token (role Developer, with an
// expiry date) for the one configured project, or, with `auth: 'glab'`, the
// conductor's own `glab` login. Every merge sends `squash`
// and `should_remove_source_branch` explicitly, so nothing stored on the MR
// or the project decides them.

import {
  type CheckStatus,
  cliToken,
  envCredential,
  type ForgeBackend,
  type ForgeBackendFactory,
  type ForgePr,
  type ForkTarget,
  type JobStatus,
  requestJson,
  requestText,
  tail,
} from '@bakers-build/addon-forge/backend';

interface Mr {
  iid: number;
  web_url: string;
  source_branch: string;
  source_project_id?: number;
  target_branch: string;
  title: string;
  sha: string;
  state: string;
  has_conflicts?: boolean;
  detailed_merge_status?: string;
  force_remove_source_branch?: boolean | null;
}

const prOf = (m: Mr): ForgePr => ({
  number: m.iid,
  url: m.web_url,
  head: m.source_branch,
  base: m.target_branch,
  title: m.title,
  headSha: m.sha,
});

function statusOf(status: string): CheckStatus {
  if (status === 'success' || status === 'skipped') return 'success';
  if (status === 'failed' || status === 'canceled') return 'failure';
  return 'pending';
}

/** Every other status, `manual` included, has not started. */
function jobStatus(status: string): JobStatus {
  if (['running', 'canceling'].includes(status)) return 'in_progress';
  return ['success', 'failed', 'canceled', 'skipped'].includes(status)
    ? 'completed'
    : 'queued';
}

const NO_JOB = {
  job_id: null,
  job_status: null,
  started_at: null,
  step: null,
} as const;

const noReleases = async (): Promise<never> => {
  throw new Error(
    'release notes are unsupported on GitLab; record the step in Problems',
  );
};

const factory: ForgeBackendFactory = async (raw, context) => {
  const s = (raw ?? {}) as Record<string, unknown>;
  if (typeof s.project !== 'string' || !s.project.includes('/'))
    throw new Error("project must be the project path, e.g. 'group/repo'");
  if (
    s.fork !== undefined &&
    (typeof s.fork !== 'string' ||
      !s.fork.includes('/') ||
      !s.fork.includes('{iid}'))
  )
    throw new Error(
      "fork must be the issue fork path with {iid}, e.g. 'issue/ui_patterns-{iid}'",
    );
  const base = (
    typeof s.url === 'string' ? s.url : 'https://gitlab.com'
  ).replace(/\/+$/, '');
  const seen: string[] = [];
  let token: () => Promise<string>;
  if (s.auth === 'glab') {
    token = cliToken(
      'glab',
      ['config', 'get', 'token', '--host', new URL(base).host],
      seen,
    );
  } else if (s.auth !== undefined) {
    throw new Error("auth must be 'glab' or left out for a token");
  } else {
    const fixed =
      typeof s.token === 'string'
        ? s.token
        : typeof s.token_env === 'string' && s.token_env
          ? envCredential(context, 'token_env', s.token_env)
          : undefined;
    if (!fixed)
      throw new Error(
        'token or token_env (naming a set environment variable) must give the Project Access Token',
      );
    seen.push(fixed);
    token = async () => fixed;
  }
  const basic = (t: string) => Buffer.from(`oauth2:${t}`).toString('base64');
  const doFetch = context.fetch ?? fetch;
  const projectApi = (path: string) =>
    `${base}/api/v4/projects/${encodeURIComponent(path)}`;
  const project = projectApi(s.project);
  const apiAt = async (
    at: string,
    path: string,
    init: {
      method?: string;
      body?: unknown;
      allow404?: boolean;
      text?: boolean;
    } = {},
  ) =>
    (init.text ? requestText : requestJson)(doFetch, `${at}${path}`, {
      method: init.method ?? 'GET',
      // Bearer takes access tokens and the OAuth token a `glab` login holds.
      headers: {
        authorization: `Bearer ${await token()}`,
        'content-type': 'application/json',
      },
      ...(init.body === undefined ? {} : { body: JSON.stringify(init.body) }),
      ...(init.allow404 ? { allow404: true } : {}),
    });
  const api = (path: string, init?: Parameters<typeof apiAt>[2]) =>
    apiAt(project, path, init);
  // The origin may sit in another project, never on another host.
  const root = new URL(base);
  const prefix = root.pathname.replace(/\/+$/, '');
  const issue = (issueUrl: string) => {
    const u = URL.canParse(issueUrl) ? new URL(issueUrl) : undefined;
    const m =
      u &&
      u.protocol === root.protocol &&
      u.host === root.host &&
      u.pathname.startsWith(`${prefix}/`)
        ? /^\/(.+?)\/(?:-\/)?(?:issues|work_items)\/(\d+)\/?$/.exec(
            u.pathname.slice(prefix.length),
          )
        : null;
    if (!m)
      throw new Error(
        `origin ${issueUrl} is no issue on ${base}; nothing was sent`,
      );
    const [, raw = '', iid = ''] = m;
    const path = decodeURIComponent(raw);
    return {
      at: projectApi(path),
      path,
      iid,
      url: issueUrl.replace(/#.*$/, ''),
    };
  };
  const labelsOf = async (at: string) => {
    const all: { name: string; is_project_label: boolean }[] = [];
    // shortcut: a full page means another one; switch to x-next-page if the API ever pages short.
    for (let page = 1; ; page++) {
      const batch = (await apiAt(
        at,
        `/labels?include_ancestor_groups=true&per_page=100&page=${page}`,
      )) as { name: string; is_project_label: boolean }[];
      all.push(
        ...batch.map((l) => ({
          name: l.name,
          is_project_label: l.is_project_label,
        })),
      );
      if (batch.length < 100) return all;
    }
  };
  const mr = async (iid: number) => (await api(`/merge_requests/${iid}`)) as Mr;
  const q = encodeURIComponent;
  const openFrom = async (head: string, fork?: ForkTarget) =>
    (
      (await api(
        `/merge_requests?state=opened&source_branch=${q(head)}`,
      )) as Mr[]
    ).filter(
      (m) =>
        m.source_branch === head &&
        (!fork || m.source_project_id === fork.projectId),
    );
  /** `<iid>-<slug>` as drupal.org names issue branches, at most 60 characters. */
  const branchFor = (iid: string, title: string) => {
    const slug = title
      .toLowerCase()
      .replace(/[^a-z0-9]+/g, '-')
      .replace(/^-+|-+$/g, '');
    return `${iid}-${slug || 'issue'}`.slice(0, 60).replace(/-+$/, '');
  };

  const backend: ForgeBackend = {
    id: 'gitlab',
    secrets: () => seen.flatMap((t) => [t, basic(t)]),
    gitAuth: async () => ({
      url: `${base}/${s.project}.git`,
      header: `Authorization: Basic ${basic(await token())}`,
    }),
    forkTarget: async (issueUrl, title) => {
      if (typeof s.fork !== 'string') return undefined;
      let i: { path: string; iid: string };
      try {
        i = issue(issueUrl);
      } catch {
        // A classic drupal.org issue: its node id names the fork.
        const m =
          /^https:\/\/www\.drupal\.org\/project\/([a-z0-9_]+)\/issues\/(\d+)\/?(?:#.*)?$/.exec(
            issueUrl,
          );
        if (!m) return undefined;
        i = { path: `project/${m[1]}`, iid: m[2] ?? '' };
      }
      if (i.path !== s.project) return undefined;
      const path = s.fork.replaceAll('{iid}', i.iid);
      const at = projectApi(path);
      const fork = (await apiAt(at, '', { allow404: true })) as
        | {
            id: number;
            http_url_to_repo: string;
            forked_from_project?: { path_with_namespace: string };
          }
        | undefined;
      if (!fork)
        throw new Error(
          `issue fork ${path} does not exist; create it on the issue page, then run again; nothing was pushed`,
        );
      if (fork.forked_from_project?.path_with_namespace !== s.project)
        throw new Error(
          `${path} is not forked from ${s.project}; nothing was pushed`,
        );
      const found = (
        (await apiAt(
          at,
          `/repository/branches?search=${q(`^${i.iid}-`)}&per_page=100`,
        )) as { name: string }[]
      )
        .map((b) => b.name)
        .filter((n) => n.startsWith(`${i.iid}-`));
      const target = {
        path,
        projectId: fork.id,
        branch: found[0] ?? branchFor(i.iid, title),
        auth: {
          url: fork.http_url_to_repo,
          header: `Authorization: Basic ${basic(await token())}`,
        },
      };
      if (found.length > 1) {
        const withMr: string[] = [];
        for (const name of found)
          if ((await openFrom(name, target)).length > 0) withMr.push(name);
        const [only] = withMr;
        if (!only || withMr.length !== 1)
          throw new Error(
            `issue fork ${path} has several branches for issue ${i.iid} (${found.join(', ')}) and not exactly one with an open MR; keep one, then run again; nothing was pushed`,
          );
        return { ...target, branch: only };
      }
      return target;
    },
    findOpenPr: async (head, fork) => {
      const [found] = await openFrom(head, fork);
      return found && prOf(found);
    },
    createPr: async ({ head, base: target, title, body, fork }) =>
      prOf(
        (await apiAt(
          fork ? projectApi(fork.path) : project,
          '/merge_requests',
          {
            method: 'POST',
            body: {
              source_branch: head,
              target_branch: target,
              title,
              description: body,
              // A fork's MR is opened on the fork, into the configured project.
              ...(fork
                ? { target_project_id: ((await api('')) as { id: number }).id }
                : {}),
            },
          },
        )) as Mr,
      ),
    updatePr: async (pr, { title, body, base }) =>
      prOf(
        (await api(`/merge_requests/${pr.number}`, {
          method: 'PUT',
          body: { title, description: body, target_branch: base },
        })) as Mr,
      ),
    openPrsWithBase: async (target) =>
      (
        (await api(
          `/merge_requests?state=opened&target_branch=${q(target)}&per_page=100`,
        )) as Mr[]
      )
        .filter((m) => m.target_branch === target)
        .map(prOf),
    checks: async (ref, _base, opts) => {
      const by = /^[0-9a-f]{40}$/.test(ref) ? `sha=${ref}` : `ref=${q(ref)}`;
      // A fork MR's pipelines run in the fork project.
      const at = opts?.fork ? projectApi(opts.fork.path) : project;
      const [pipeline] = (await apiAt(
        at,
        `/pipelines?${by}&order_by=id&sort=desc&per_page=1`,
      )) as {
        id: number;
        status: string;
        started_at?: string | null;
        created_at?: string | null;
      }[];
      if (!pipeline)
        return [
          {
            name: 'pipeline',
            status: 'missing',
            required: true,
            conclusion: null,
            run_id: null,
            run_started_at: null,
            ...NO_JOB,
          },
        ];
      const jobs = (await apiAt(
        at,
        `/pipelines/${pipeline.id}/jobs?per_page=100`,
      )) as {
        id: number;
        name: string;
        status: string;
        allow_failure: boolean;
        started_at?: string | null;
      }[];
      const run = {
        run_id: pipeline.id,
        run_started_at: pipeline.started_at ?? pipeline.created_at ?? null,
      };
      return [
        {
          name: 'pipeline',
          status: statusOf(pipeline.status),
          required: true,
          conclusion: pipeline.status,
          ...NO_JOB,
          ...run,
        },
        ...jobs.map((j) => ({
          name: j.name,
          status: statusOf(j.status),
          required: !j.allow_failure,
          conclusion: j.status,
          job_id: j.id,
          job_status: jobStatus(j.status),
          started_at:
            jobStatus(j.status) === 'queued' ? null : (j.started_at ?? null),
          step: null,
          ...run,
        })),
      ];
    },
    mergeBlocker: async (pr) => {
      const m = await mr(pr.number);
      if (m.has_conflicts) return 'merge conflict with its target';
      if (
        m.detailed_merge_status === 'checking' ||
        m.detailed_merge_status === 'unchecked'
      )
        return 'mergeability is not computed yet; call again shortly';
      return undefined;
    },
    merge: async (pr, o) => {
      if (!o.deleteSource && (await mr(pr.number)).force_remove_source_branch)
        throw new Error(
          `MR ${pr.url} stores force_remove_source_branch: true, but its source must be kept; the branch owner clears it before the merge`,
        );
      const message = `${o.subject}\n\n${o.body}`;
      await api(`/merge_requests/${pr.number}/merge`, {
        method: 'PUT',
        body: {
          squash: o.method === 'squash',
          should_remove_source_branch: o.deleteSource,
          sha: pr.headSha,
          [o.method === 'squash'
            ? 'squash_commit_message'
            : 'merge_commit_message']: message,
        },
      });
    },
    isMerged: async (pr) => (await mr(pr.number)).state === 'merged',
    jobLog: async (jobId, maxBytes, fork) => {
      const log = (await apiAt(
        fork ? projectApi(fork.path) : project,
        `/jobs/${jobId}/trace`,
        { allow404: true, text: true },
      )) as string | undefined;
      if (log === undefined)
        throw new Error(
          `job ${jobId} is not a job of ${fork?.path ?? s.project}`,
        );
      return tail(log, maxBytes);
    },
    rerunFailed: async (runId, fork) =>
      (
        (await apiAt(
          fork ? projectApi(fork.path) : project,
          `/pipelines/${runId}/retry`,
          { method: 'POST' },
        )) as { id: number }
      ).id,
    issueLabels: async (issueUrl) => labelsOf(issue(issueUrl).at),
    updateIssueLabels: async (issueUrl, { add, remove }) => {
      const i = issue(issueUrl);
      const updated = (await apiAt(i.at, `/issues/${i.iid}`, {
        method: 'PUT',
        body: {
          ...(add ? { add_labels: add } : {}),
          ...(remove.length > 0 ? { remove_labels: remove.join(',') } : {}),
        },
      })) as { labels: string[] };
      return updated.labels;
    },
    commentIssue: async (issueUrl, body) => {
      const i = issue(issueUrl);
      const note = (await apiAt(i.at, `/issues/${i.iid}/notes`, {
        method: 'POST',
        body: { body },
      })) as { id: number };
      return { id: note.id, url: `${i.url}#note_${note.id}` };
    },
    release: noReleases,
    updateReleaseBody: noReleases,
    mergedHeads: noReleases,
    addReviewers: async (pr, mails) => {
      const requested: string[] = [];
      const skipped: { mail: string; reason: string }[] = [];
      const ids: number[] = [];
      for (const mail of mails) {
        const hits = (await apiAt(
          `${base}/api/v4`,
          `/users?search=${encodeURIComponent(mail)}`,
        )) as { id: number; public_email?: string; email?: string }[];
        // An admin token sees e-mails: match exactly. Others get basic fields
        // only; the search already matched the public e-mail, so one hit counts.
        const found =
          hits.find((u) =>
            [u.public_email, u.email].some(
              (e) => e?.toLowerCase() === mail.toLowerCase(),
            ),
          ) ??
          (hits.length === 1 &&
          hits[0]!.public_email === undefined &&
          hits[0]!.email === undefined
            ? hits[0]
            : undefined);
        if (found) {
          ids.push(found.id);
          requested.push(mail);
        } else
          skipped.push({
            mail,
            reason: 'no GitLab user with this public e-mail',
          });
      }
      if (ids.length === 0) return { requested, skipped };
      const current = (
        (
          (await api(`/merge_requests/${pr.number}`)) as {
            reviewers?: { id: number }[];
          }
        ).reviewers ?? []
      ).map((r) => r.id);
      const added = ids.filter((id) => !current.includes(id));
      if (added.length > 0)
        await api(`/merge_requests/${pr.number}`, {
          method: 'PUT',
          body: { reviewer_ids: [...new Set([...current, ...added])] },
        });
      return { requested, skipped };
    },
  };
  return backend;
};

export default factory;
