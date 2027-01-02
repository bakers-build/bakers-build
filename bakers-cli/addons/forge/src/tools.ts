// The forge tools. Every call takes the ticket, branch_name and base_branch
// from the calling run; the token stays with the backend and is redacted
// from every result and error.

import type {
  ToolHandler,
  ToolRequest,
  ToolResult,
} from '@bakers-build/conductor/contract';
import {
  type AllowRewrite,
  homeBbDir,
  importRunBranch,
  loadRunClone,
  type RunClone,
  refreshRunTarget,
  runCloneTip,
  saveRunClone,
  transferIsolatedCommit,
  undoTransfer,
} from '@bakers-build/core';
import type {
  AddonEnv,
  ForgeBackend,
  ForgeCheck,
  ForgeChecks,
  ForgePr,
  ForgeRelease,
  ForkTarget,
  ReviewerResult,
} from './backend.js';
import { FORGE_NEEDS_BACKEND, loadForgeBackend, mergeRule } from './config.js';
import {
  fetchBranches,
  localSha,
  type PushLease,
  pushBranch,
  updateBranch,
} from './git.js';
import {
  derivedBase,
  isConventionalTitle,
  isOwned,
  ownershipRefusal,
  redact,
  TITLE_REFUSAL,
} from './rules.js';

export const FORGE_NEEDS_RUN =
  'forge tools act only for an agent run: the call carries no ticket branch_name and base_branch (an operator delivers by hand)';

export const FORGE_NEEDS_ORIGIN =
  "forge_issue_update acts only on the run ticket's origin issue, and this ticket has none";

export interface ForgeToolDeps {
  backend(): Promise<ForgeBackend>;
  /** The forge entry's `with` (merge rules). */
  settings: unknown;
}

interface Run {
  identifier: string;
  branchName: string;
  baseBranch: string;
  targetBranch?: string;
}

function runOf(req: ToolRequest): Run {
  const t = req.ticket;
  if (!t?.branchName || !t.baseBranch) throw new Error(FORGE_NEEDS_RUN);
  return {
    identifier: t.identifier,
    branchName: t.branchName,
    baseBranch: t.baseBranch,
    ...(t.targetBranch ? { targetBranch: t.targetBranch } : {}),
  };
}

/**
 * Where `branch` merges, by `derivedBase` on the ticket's current target as the
 * server returns it now. A failed read refuses; the run copy may predate an
 * environment added during the run.
 */
async function currentBase(
  req: ToolRequest,
  branch: string,
  run: Run,
): Promise<string> {
  const refuse = (why: string) =>
    new Error(
      `forge: the ticket's current target_branch could not be read from the server (${why}); nothing was sent`,
    );
  if (!req.currentTicket) throw refuse('no server read for this call');
  const t = await req.currentTicket().catch((err: unknown) => {
    throw refuse(err instanceof Error ? err.message : String(err));
  });
  const target = t.targetBranch ?? t.baseBranch;
  if (!target) throw refuse('no target_branch or base_branch returned');
  return derivedBase(branch, {
    ...run,
    baseBranch: t.baseBranch ?? run.baseBranch,
    targetBranch: target,
  });
}

/** The ticket's origin as the server returns it now, else the run's copy. */
async function originOf(req: ToolRequest): Promise<string> {
  const t = req.currentTicket ? await req.currentTicket() : req.ticket;
  if (!t?.issueUrl) throw new Error(FORGE_NEEDS_ORIGIN);
  return t.issueUrl;
}

/**
 * Requests the ticket's reviewers on `pr` by e-mail. Never throws: the PR is
 * already written, so every failure becomes a named skip.
 */
async function requestReviewers(
  req: ToolRequest,
  b: ForgeBackend,
  pr: ForgePr,
): Promise<{
  requested: string[];
  skipped: { reviewer: string; reason: string }[];
}> {
  const skipped: { reviewer: string; reason: string }[] = [];
  let reviewers: { name: string; mail?: string }[];
  try {
    reviewers =
      (req.currentTicket ? await req.currentTicket() : req.ticket)?.reviewers ??
      [];
  } catch (err) {
    return {
      requested: [],
      skipped: [{ reviewer: '*', reason: errorText(err) }],
    };
  }
  const byMail = new Map<string, string>();
  for (const r of reviewers)
    if (r.mail) byMail.set(r.mail, r.name);
    else skipped.push({ reviewer: r.name, reason: 'e-mail not readable' });
  if (byMail.size === 0) return { requested: [], skipped };
  let result: ReviewerResult;
  try {
    result = await b.addReviewers(pr, [...byMail.keys()]);
  } catch (err) {
    result = {
      requested: [],
      skipped: [...byMail.keys()].map((mail) => ({
        mail,
        reason: errorText(err),
      })),
    };
  }
  const name = (mail: string) => byMail.get(mail) ?? mail;
  return {
    requested: result.requested.map(name),
    skipped: [
      ...skipped,
      ...result.skipped.map((s) => ({
        reviewer: name(s.mail),
        reason: s.reason,
      })),
    ],
  };
}

/** The issue fork the run's ticket works in, when its origin has one. */
const forkOf = (
  req: ToolRequest,
  b: ForgeBackend,
): Promise<ForkTarget | undefined> =>
  req.ticket?.issueUrl && b.forkTarget
    ? b.forkTarget(req.ticket.issueUrl, req.ticket.title ?? '')
    : Promise.resolve(undefined);

/** The ticket branch maps to the fork's issue branch; its variants keep their names. */
const remoteName = (branch: string, run: Run, fork?: ForkTarget) =>
  fork && branch === run.branchName ? fork.branch : branch;

/** Someone else may have started the issue branch; the run continues it. */
const adoptHint = (run: Run, fork: ForkTarget) =>
  `origin/${run.branchName} is the issue branch ${fork.branch} of ${fork.path}; when your branch lacks it, run git merge origin/${run.branchName} to continue it`;

/** Fetch `branches` from upstream, and the ticket branch from the fork in fork mode. */
async function fetchAll(
  dir: string,
  b: ForgeBackend,
  fork: ForkTarget | undefined,
  run: Run,
  branches: string[],
) {
  if (!fork) return fetchBranches(dir, await b.gitAuth(), branches);
  return [
    ...(await fetchBranches(
      dir,
      await b.gitAuth(),
      branches.filter((x) => x !== run.branchName),
    )),
    ...(await fetchBranches(dir, fork.auth, [fork.branch], {
      [fork.branch]: run.branchName,
    })),
  ];
}

const errorText = (err: unknown) =>
  err instanceof Error ? err.message : String(err);

function ownedBranch(req: ToolRequest, run: Run): string {
  const branch = (req.args.branch as string | undefined) ?? run.branchName;
  if (!isOwned(branch, run.branchName))
    throw new Error(ownershipRefusal(branch, run.branchName));
  return branch;
}

/**
 * Bring the run's commits into the parent. A run behind its branch (an update
 * it has not synced) is refused: it would act on stale files. The caller saves
 * the returned record.
 */
function transferRun(clone: RunClone, rewrite?: AllowRewrite): RunClone {
  const tip = runCloneTip(clone);
  const expected = transferIsolatedCommit(clone, tip, rewrite);
  if (expected !== tip)
    throw new Error(
      `forge: the run is behind its branch at ${expected}; run git merge --ff-only ${expected} and validate first`,
    );
  return { ...clone, expected };
}

/**
 * Transfer the run's possibly rewritten commits and push them under a lease on
 * `replaces`. A failed push moves the parent's ticket branch back.
 */
async function pushRewritten(
  clone: RunClone,
  replaces: string | undefined,
  push: (lease: PushLease) => Promise<string>,
): Promise<string> {
  const moved = transferRun(clone, replaces ? { replaces } : {});
  try {
    const sha = await push({
      forceWithLease: true,
      expectedSha: replaces ?? '',
    });
    saveRunClone(moved);
    return sha;
  } catch (err) {
    try {
      undoTransfer(clone, moved.expected);
    } catch (undo) {
      throw new Error(
        `${errorText(err)}; '${clone.branch}' could not be moved back to ${clone.expected} (${errorText(undo)})`,
      );
    }
    throw err;
  }
}

const LOG_DEFAULT_BYTES = 16_384;
const LOG_MAX_BYTES = 262_144;

const json = (value: unknown): ToolResult => ({
  text: JSON.stringify(value, null, 2),
});

export type Overall = 'success' | 'failure' | 'pending' | 'no_required_checks';

/** Required by the forge, or the aggregate check a workflow names `required`. */
const isRequired = (c: ForgeCheck): boolean =>
  c.required || c.name === 'required';

const isRed = (c: ForgeCheck): boolean =>
  c.status === 'failure' || c.conclusion === 'skipped';

/**
 * The required checks that are not green. Without branch rules every check is
 * required, so a skipped one passes there unless it is named `required` or
 * nothing but skipped checks exists.
 */
function blocking(checks: ForgeChecks): ForgeCheck[] {
  const skipPasses =
    checks.rulesUnavailable !== undefined &&
    checks.some((c) => c.conclusion !== 'skipped');
  return checks.filter(
    (c) =>
      isRequired(c) &&
      (isRed(c) || c.status !== 'success') &&
      !(skipPasses && c.conclusion === 'skipped' && c.name !== 'required'),
  );
}

/** Failure first, then pending, over the required checks; none required is never green. */
export function overall(checks: ForgeChecks): Overall {
  if (!checks.some(isRequired)) return 'no_required_checks';
  const open = blocking(checks);
  if (open.some(isRed)) return 'failure';
  return open.length > 0 ? 'pending' : 'success';
}

/**
 * Why a PR whose newest runs show no check may not merge; undefined once
 * `approved` names its head and no run, earlier ones included, has a check.
 */
async function withoutChecksBlocker(
  b: ForgeBackend,
  pr: ForgePr,
  approved: unknown,
): Promise<string | undefined> {
  const earlier = await b.checks(pr.headSha, pr.base, { allRuns: true });
  if (earlier.length > 0)
    return `its head ${pr.headSha} has only checks of earlier runs: ${earlier.map((c) => c.name).join(', ')}`;
  if (approved === undefined)
    return `its head ${pr.headSha} has no checks; once a person approved merging that commit without checks, pass it as approved_without_checks`;
  if (approved !== pr.headSha)
    return `approved_without_checks names ${approved}, but its head is ${pr.headSha}; a person must approve that commit`;
  return undefined;
}

export function forgeTools(deps: ForgeToolDeps): Record<string, ToolHandler> {
  let loaded: ForgeBackend | undefined;
  const backend = async () => (loaded = await deps.backend());
  // Read at redaction time: a backend may mint or refresh its token mid-call.
  const secrets = () => loaded?.secrets() ?? [];
  // Every result and error leaves through the redactor.
  const guarded =
    (handler: ToolHandler): ToolHandler =>
    async (req) => {
      try {
        const result = await handler(req);
        return { text: redact(result.text, secrets()) };
      } catch (err) {
        throw new Error(
          redact(err instanceof Error ? err.message : String(err), secrets()),
        );
      }
    };

  const tools: Record<string, ToolHandler> = {
    forge_fetch: async (req) => {
      const run = runOf(req);
      const extra = String(req.args.branches ?? '')
        .split(/\s+/)
        .filter(Boolean);
      const b = await backend();
      // A run clone has no Git on the host: the parent repository is fetched.
      const clone = loadRunClone(req.worktreePath);
      const fork = await forkOf(req, b);
      const refs = await fetchAll(
        clone?.parentGitDir ?? req.worktreePath,
        b,
        fork,
        run,
        [run.baseBranch, run.branchName, ...extra],
      );
      // The run sees what the parent got, written without Git in its directory.
      if (clone)
        refreshRunTarget(
          clone,
          refs.map((ref) => ref.name),
        );
      return json({
        fetched: refs,
        ...(fork ? { next: adoptHint(run, fork) } : {}),
      });
    },

    forge_push: async (req) => {
      const run = runOf(req);
      const branch = ownedBranch(req, run);
      const b = await backend();
      const clone = loadRunClone(req.worktreePath);
      // Only checked commits leave the run: transfer first, push from the parent.
      const own = clone && branch === clone.branch ? clone : undefined;
      const forceWithLease = req.args.force_with_lease === true;
      if (own && !forceWithLease) saveRunClone(transferRun(own));
      // A suffix branch is pushed by commit; the parent gets no branch of that name.
      const commit = clone && !own ? importRunBranch(clone, branch) : undefined;
      const fork = await forkOf(req, b);
      const auth = fork?.auth ?? (await b.gitAuth());
      const dir = clone?.parentGitDir ?? req.worktreePath;
      const expectedSha = req.args.expected_sha as string | undefined;
      const push = (lease: PushLease) =>
        pushBranch(
          dir,
          auth,
          branch,
          lease,
          remoteName(branch, run, fork),
          commit,
        ).catch((err: unknown) => {
          if (!fork) throw err;
          const why = errorText(err);
          const denied =
            /\b403\b|denied|not allowed|authentication failed/i.test(why);
          throw new Error(
            `pushing to issue fork ${fork.path} failed (${why})${denied ? '; without access, use "Get push access" on the issue page, then run again' : ''}`,
          );
        });
      const sha = await (own && forceWithLease
        ? pushRewritten(
            own,
            expectedSha ?? (await localSha(dir, branch, 'remotes/origin')),
            push,
          )
        : push({ forceWithLease, ...(expectedSha ? { expectedSha } : {}) }));
      if (clone) refreshRunTarget(clone, [branch]);
      return json({ branch, sha });
    },

    forge_update_branch: async (req) => {
      const run = runOf(req);
      const loaded = loadRunClone(req.worktreePath);
      if (!loaded)
        throw new Error(
          'forge_update_branch serves isolated run clones; in this checkout run forge_fetch, then merge origin/<target> locally',
        );
      const target = await currentBase(req, run.branchName, run);
      const b = await backend();
      const auth = await b.gitAuth();
      const fork = await forkOf(req, b);
      const tip = runCloneTip(loaded);
      // Recorded, so a later transfer accepts the run's own merge of this target.
      const current = { ...loaded, target };
      // Run commits first, so the merge keeps them; a run behind its branch keeps its tip.
      const clone = {
        ...current,
        expected: transferIsolatedCommit(current, tip),
      };
      saveRunClone(clone);
      await fetchAll(clone.parentGitDir, b, fork, run, [
        target,
        run.branchName,
      ]);
      refreshRunTarget(clone, fork ? [target, run.branchName] : [target]);
      const u = await updateBranch(clone.parentGitDir, auth, {
        branch: run.branchName,
        target,
        expected: clone.expected,
        // A run whose files live in its sandbox: its `merge --ff-only` refuses to overwrite local changes.
        ...(clone.hostWorkspace === false
          ? {}
          : { workspace: { path: clone.workspace, clean: tip } }),
        conflictAdvice: () =>
          `The run can resolve this: run git merge origin/${target}, resolve only these paths, commit, validate and forge_push. If Git cannot write a read-only path, stop and report it to the developers`,
      }).catch((err: unknown) => {
        if (!fork || !/pushed elsewhere/.test(errorText(err))) throw err;
        throw new Error(`${errorText(err)}. ${adoptHint(run, fork)}`);
      });
      const sync = u.resulting === tip ? 'none' : 'in_place';
      if (sync === 'in_place') refreshRunTarget(clone, [target], [u.resulting]);
      saveRunClone({ ...clone, expected: u.resulting });
      const next = {
        none: `nothing to do: '${run.branchName}' already contains ${u.target}`,
        in_place: `run git merge --ff-only ${u.resulting} before any further work, then validate and forge_push; if Git cannot write a read-only path, stop and report it to the developers`,
      }[sync];
      return json({
        branch: run.branchName,
        target_branch: target,
        previous: u.previous,
        target: u.target,
        resulting: u.resulting,
        noop: u.noop,
        sync,
        next,
      });
    },

    forge_pr_upsert: async (req) => {
      const title = String(req.args.title);
      // Refused before any request reaches the forge.
      if (!isConventionalTitle(title)) throw new Error(TITLE_REFUSAL);
      const run = runOf(req);
      const branch = ownedBranch(req, run);
      const body = (req.args.body as string | undefined) ?? '';
      // One server read serves the base and the reviewers.
      const read = req.currentTicket;
      if (read) {
        let once: ReturnType<typeof read> | undefined;
        req = { ...req, currentTicket: () => (once ??= read()) };
      }
      const base = await currentBase(req, branch, run);
      const b = await backend();
      const fork = await forkOf(req, b);
      const head = remoteName(branch, run, fork);
      const open = await b.findOpenPr(head, fork);
      const pr = await (open
        ? b.updatePr(open, { title, body, base })
        : b.createPr({ head, base, title, body, ...(fork ? { fork } : {}) })
      ).catch(async (err: unknown) => {
        // The forge's own answer (GitHub's 422 `base invalid`) does not say the target is missing.
        const dir =
          loadRunClone(req.worktreePath)?.parentGitDir ?? req.worktreePath;
        const found = await fetchBranches(dir, await b.gitAuth(), [base]).catch(
          () => undefined,
        );
        if (found?.length === 0)
          throw new Error(
            `target branch '${base}' does not exist on the forge`,
          );
        throw err;
      });
      return json({
        url: pr.url,
        number: pr.number,
        target: pr.base,
        created: !open,
        ...(req.args.request_reviewers === true
          ? { reviewers: await requestReviewers(req, b, pr) }
          : {}),
      });
    },

    forge_checks: async (req) => {
      const run = runOf(req);
      const b = await backend();
      const fork = await forkOf(req, b);
      let ref: string;
      let base = run.targetBranch ?? run.baseBranch;
      if (typeof req.args.ref === 'string' && req.args.branch === undefined) {
        ref = req.args.ref;
      } else {
        const branch = ownedBranch(req, run);
        const head = remoteName(branch, run, fork);
        const pr = await b.findOpenPr(head, fork);
        ref = pr?.headSha ?? head;
        base = pr?.base ?? derivedBase(branch, run);
      }
      const checks = await b.checks(ref, base, {
        allRuns: req.args.all_runs === true,
        ...(fork ? { fork } : {}),
      });
      return json({
        ref,
        base,
        overall: overall(checks),
        ...(checks.rulesUnavailable === undefined
          ? {}
          : { rules: checks.rulesUnavailable }),
        checks,
      });
    },

    forge_merge: async (req) => {
      const run = runOf(req);
      const branch = ownedBranch(req, run);
      const base = await currentBase(req, branch, run);
      const b = await backend();
      if (await forkOf(req, b))
        throw new Error(
          'upstream maintainers merge drupal.org MRs; bakers stops at the open MR',
        );
      const pr = await b.findOpenPr(branch);
      if (!pr)
        throw new Error(
          `no open PR/MR from '${branch}'; open it with forge_pr_upsert`,
        );
      if (pr.base !== base)
        throw new Error(
          `PR/MR ${pr.url} targets '${pr.base}', but '${branch}' merges into '${base}'; close it and open one into '${base}'`,
        );
      if (!isConventionalTitle(pr.title))
        throw new Error(
          `PR/MR ${pr.url}: ${TITLE_REFUSAL}; retitle it with forge_pr_upsert`,
        );
      const blocker = await b.mergeBlocker(pr);
      if (blocker) throw new Error(`PR/MR ${pr.url} cannot merge: ${blocker}`);
      const checks = await b.checks(pr.headSha, pr.base);
      if (checks.length === 0) {
        const why = await withoutChecksBlocker(
          b,
          pr,
          req.args.approved_without_checks,
        );
        if (why) throw new Error(`PR/MR ${pr.url} cannot merge: ${why}`);
      } else if (overall(checks) === 'no_required_checks')
        throw new Error(
          `PR/MR ${pr.url} cannot merge: no required checks reported`,
        );
      const notGreen = blocking(checks);
      if (notGreen.length > 0)
        throw new Error(
          `PR/MR ${pr.url} has required checks that are not green: ${notGreen.map((c) => `${c.name} (${c.conclusion ?? c.status})`).join(', ')}`,
        );
      const rule = mergeRule(deps.settings, base);
      const dependents = (await b.openPrsWithBase(branch)).filter(
        (p) => p.number !== pr.number,
      );
      const deleteSource = rule.delete_source && dependents.length === 0;
      await b.merge(pr, {
        method: rule.method,
        deleteSource,
        subject: pr.title,
        body: `Merged-by: bakers.build\nref:${run.identifier}`,
      });
      if (!(await b.isMerged(pr)))
        throw new Error(
          `PR/MR ${pr.url} does not report merged after the merge call`,
        );
      return json({
        url: pr.url,
        merged: true,
        into: base,
        method: rule.method,
        source_deleted: deleteSource,
        ...(dependents.length > 0
          ? { source_kept_for: dependents.map((p) => p.url) }
          : {}),
      });
    },

    forge_job_log: async (req) => {
      runOf(req);
      const jobId = req.args.job_id;
      if (typeof jobId !== 'number' || !Number.isInteger(jobId) || jobId <= 0)
        throw new Error('job_id must be a job_id from forge_checks');
      const asked = req.args.max_bytes;
      const maxBytes =
        typeof asked === 'number' && asked >= 1
          ? Math.min(Math.floor(asked), LOG_MAX_BYTES)
          : LOG_DEFAULT_BYTES;
      const b = await backend();
      const log = await b.jobLog(jobId, maxBytes, await forkOf(req, b));
      return json({
        job_id: jobId,
        bytes: log.bytes,
        truncated: log.truncated,
        max_bytes: maxBytes,
        log: log.text,
      });
    },

    forge_rerun_failed: async (req) => {
      const run = runOf(req);
      const branch = ownedBranch(req, run);
      const asked = req.args.run_id;
      if (
        asked !== undefined &&
        (typeof asked !== 'number' || !Number.isInteger(asked) || asked <= 0)
      )
        throw new Error('run_id must be a run_id from forge_checks');
      const b = await backend();
      const fork = await forkOf(req, b);
      const clone = loadRunClone(req.worktreePath);
      // The head the forge holds now, not a PR's: a run may have no PR yet.
      const head = (
        await fetchAll(clone?.parentGitDir ?? req.worktreePath, b, fork, run, [
          branch,
        ])
      ).find((ref) => ref.name === branch);
      if (!head)
        throw new Error(
          `'${branch}' is not on the forge; push it with forge_push`,
        );
      const at = `'${branch}' at ${head.sha}`;
      const checks = await b.checks(head.sha, derivedBase(branch, run), {
        ...(fork ? { fork } : {}),
      });
      const runs = new Map<number, ForgeCheck[]>();
      for (const c of checks)
        if (c.run_id !== null)
          runs.set(c.run_id, [...(runs.get(c.run_id) ?? []), c]);
      const started = (id: number) => runs.get(id)![0]!.run_started_at ?? '';
      if (runs.size === 0) throw new Error(`no CI run on ${at}`);
      if (asked !== undefined && !runs.has(asked))
        throw new Error(
          `run ${asked} is not a current run on ${at}; forge_checks lists them`,
        );
      const runId =
        (asked as number | undefined) ??
        [...runs.keys()]
          .sort((a, z) => started(a).localeCompare(started(z)) || a - z)
          .at(-1)!;
      const rows = runs.get(runId)!;
      const jobs = rows
        .map((c) => `${c.name}: ${c.conclusion ?? c.status}`)
        .join(', ');
      // A run's own row (GitLab's pipeline) is its verdict: a manual job waits forever.
      const runRow = rows.filter((c) => c.job_id === null);
      const judged = runRow.length > 0 ? runRow : rows;
      if (judged.some((c) => c.status === 'pending'))
        throw new Error(
          `run ${runId} on ${at} is still queued or in progress (${jobs}); wait with forge_checks`,
        );
      if (!judged.some((c) => c.status === 'failure'))
        throw new Error(
          `run ${runId} on ${at} has no failed or cancelled job (${jobs}); pass the run_id of a failed run from forge_checks`,
        );
      return json({
        branch,
        head_sha: head.sha,
        run_id: await b.rerunFailed(runId, fork),
        rerun: true,
      });
    },

    forge_release_notes: async (req) => {
      const run = runOf(req);
      const refuse = (why: string) =>
        new Error(`forge_release_notes: ${why}; nothing was changed`);
      const tag = String(req.args.tag);
      const body = req.args.body as string | undefined;
      if (body !== undefined && body.trim() === '')
        throw refuse('body is blank; leave it out to read the current text');
      // Never the run's copy: the type decides whether the run may write at all.
      const t = await (
        req.currentTicket?.() ??
        Promise.reject(new Error('no server read for this call'))
      ).catch((err: unknown) => {
        throw refuse(
          `the ticket could not be read from the server (${errorText(err)})`,
        );
      });
      if (t.type !== 'ship')
        throw refuse(
          `only a ship ticket has a release, this one has type '${t.type ?? 'none'}'`,
        );
      const target = t.targetBranch ?? t.baseBranch;
      if (!target) throw refuse('the server returned no target branch');
      const b = await backend();
      const release = await b.release(tag);
      if (!release) throw refuse(`no published release has the tag '${tag}'`);
      // A run can move its branch onto another release's commit, but not a merged PR's head.
      const heads = await b.mergedHeads(run.branchName, target);
      if (!heads.includes(release.sha))
        throw refuse(
          `'${tag}' is on ${release.sha}, which is not the head of a merged PR from '${run.branchName}' into '${target}'`,
        );
      const result = (r: ForgeRelease, updated: boolean) =>
        json({ url: r.url, tag: r.tag, updated, body: r.body });
      if (body === undefined) return result(release, false);
      await b.updateReleaseBody(release, body);
      const saved = await b.release(tag).catch((err: unknown) => {
        throw new Error(
          `the text of '${tag}' was replaced, but reading it back failed: ${errorText(err)}`,
        );
      });
      if (!saved)
        throw new Error(
          `the text of '${tag}' was replaced, but the release is no longer found`,
        );
      return result(saved, true);
    },

    forge_issue_update: async (req) => {
      runOf(req);
      const op = req.args.operation;
      if (op === 'comment') {
        const body = req.args.body;
        if (typeof body !== 'string' || body.trim() === '')
          throw new Error('comment needs a non-blank body');
        const issueUrl = await originOf(req);
        return json(await (await backend()).commentIssue(issueUrl, body));
      }
      if (op === 'list_labels') {
        const issueUrl = await originOf(req);
        const labels = await (await backend()).issueLabels(issueUrl);
        return json({ issue_url: issueUrl, labels });
      }
      if (op !== 'update_labels')
        throw new Error(
          'operation must be list_labels, update_labels or comment',
        );
      const add = typeof req.args.add === 'string' ? req.args.add : '';
      const remove = (req.args.remove as string[] | undefined) ?? [];
      if (!add && remove.length === 0)
        throw new Error('update_labels needs add or remove');
      const issueUrl = await originOf(req);
      const b = await backend();
      // GitLab creates an unknown label it is sent: only listed names pass.
      const known = new Set((await b.issueLabels(issueUrl)).map((l) => l.name));
      const unknown = [add, ...remove].filter((n) => n && !known.has(n));
      if (unknown.length > 0)
        throw new Error(
          `update_labels sends only existing labels, spelled exactly; not found: ${unknown.join(', ')}; nothing was sent`,
        );
      const labels = await b.updateIssueLabels(issueUrl, {
        ...(add ? { add } : {}),
        remove,
      });
      return json({ issue_url: issueUrl, labels });
    },
  };
  return Object.fromEntries(
    Object.entries(tools).map(([n, h]) => [n, guarded(h)]),
  );
}

/** The live tools for the conductor's effective forge entry `with`. */
export function toolsFor(
  options: unknown,
  env?: () => AddonEnv,
): Record<string, ToolHandler> {
  const backend = (options as { backend?: { use?: unknown } } | undefined)
    ?.backend;
  // Fail closed: a forge entry without a backend stops the conductor's start.
  if (typeof backend?.use !== 'string' || backend.use === '')
    throw new Error(FORGE_NEEDS_BACKEND);
  let loaded: Promise<ForgeBackend> | undefined;
  return forgeTools({
    settings: options,
    backend: () => {
      loaded ??= loadForgeBackend(options, homeBbDir(), env?.()).catch(
        (err) => {
          loaded = undefined;
          throw err;
        },
      );
      return loaded;
    },
  });
}
