// The forge backend contract. A backend package (`@bakers-build/addon-forge-
// github`, `@bakers-build/addon-forge-gitlab`) default-exports a
// `ForgeBackendFactory`; the forge tools know only this shape, never a
// service's API. Ownership, titles and merge gates stay with the tools.

import { execFile } from 'node:child_process';
import type { AddonEnv } from '@bakers-build/core';
import type { GitAuth } from './git.js';

export type { AddonEnv, GitAuth };

export interface ForgePr {
  /** GitHub PR number, GitLab MR iid. */
  readonly number: number;
  readonly url: string;
  readonly head: string;
  readonly base: string;
  readonly title: string;
  readonly headSha: string;
}

export type CheckStatus = 'success' | 'pending' | 'failure' | 'missing';

export type JobStatus = 'queued' | 'in_progress' | 'completed';

export interface ForgeCheck {
  readonly name: string;
  readonly status: CheckStatus;
  /** Required by the base branch's rules (GitHub) or not allowed to fail (GitLab). */
  readonly required: boolean;
  /** The forge's own verdict (`cancelled`, `skipped`, `timed_out`, ...); null while running. */
  readonly conclusion: string | null;
  /** GitHub Actions run / GitLab pipeline; null for a commit status. */
  readonly run_id: number | null;
  /** The id `forge_job_log` reads; null when the row is no job. */
  readonly job_id: number | null;
  readonly run_started_at: string | null;
  /** Tells a queued job from a running one, both `pending`; null when the row is no job. */
  readonly job_status: JobStatus | null;
  /** The job's own start; null while queued and when the row is no job. */
  readonly started_at: string | null;
  /** The name of the running step; null when none runs or the forge has no steps. */
  readonly step: string | null;
}

/**
 * An array with a note, so a backend that always reads the rules returns a
 * plain one.
 */
export interface ForgeChecks extends ReadonlyArray<ForgeCheck> {
  /**
   * Set when the forge's plan offers no branch rules: what it answered. Every
   * row is then `required`, since nothing says which ones are.
   */
  readonly rulesUnavailable?: string;
}

export interface ForgeMerge {
  readonly method: 'squash' | 'merge';
  readonly deleteSource: boolean;
  readonly subject: string;
  readonly body: string;
}

/**
 * Where a ticket whose origin is an issue with its own fork works: the fork's
 * git remote and branch, and the fork project the MR comes from.
 */
export interface ForkTarget {
  readonly auth: GitAuth;
  /** The fork branch the ticket branch maps to. */
  readonly branch: string;
  readonly projectId: number;
  readonly path: string;
}

export interface IssueLabel {
  readonly name: string;
  /** False for a label inherited from a group. */
  readonly is_project_label: boolean;
}

export interface ForgeRelease {
  readonly id: number;
  readonly tag: string;
  readonly url: string;
  readonly body: string;
  /** The commit the tag points to. */
  readonly sha: string;
  /** The forge locks its tag and files. */
  readonly immutable: boolean;
}

export interface ForgeBackend {
  readonly id: string;
  /** Every credential value; the tools redact them from all output. */
  secrets(): readonly string[];
  /** The configured repository URL and the header that authenticates git. */
  gitAuth(): Promise<GitAuth>;
  /**
   * The issue fork for this origin; undefined when the backend has no fork
   * mode or the origin is not one of its issues. Refuses a missing fork.
   */
  forkTarget?(issueUrl: string, title: string): Promise<ForkTarget | undefined>;
  /** With `fork`, only an MR from that fork. */
  findOpenPr(head: string, fork?: ForkTarget): Promise<ForgePr | undefined>;
  createPr(input: {
    head: string;
    base: string;
    title: string;
    body: string;
    fork?: ForkTarget;
  }): Promise<ForgePr>;
  /** Also retargets the PR to `base`, which may have moved since it opened. */
  updatePr(
    pr: ForgePr,
    input: { title: string; body: string; base: string },
  ): Promise<ForgePr>;
  openPrsWithBase(base: string): Promise<ForgePr[]>;
  /**
   * Checks on `ref` (a SHA or branch), `required` as `base`'s rules say. Only
   * the newest run per workflow unless `allRuns`, where the forge has several.
   */
  checks(
    ref: string,
    base: string,
    opts?: { allRuns?: boolean; fork?: ForkTarget },
  ): Promise<ForgeChecks>;
  /** A conflict or a not yet computed mergeability is a reason. */
  mergeBlocker(pr: ForgePr): Promise<string | undefined>;
  /** Merges with every option sent explicitly; deletes the source when asked. */
  merge(pr: ForgePr, options: ForgeMerge): Promise<void>;
  isMerged(pr: ForgePr): Promise<boolean>;
  /** The [tail] of a job's log; refuses a job outside the repository (or `fork`). */
  jobLog(jobId: number, maxBytes: number, fork?: ForkTarget): Promise<LogTail>;
  /**
   * Reruns the failed jobs of a run (GitHub workflow run, GitLab pipeline) in
   * the repository (or `fork`); returns the id `checks` shows for the rerun.
   */
  rerunFailed(runId: number, fork?: ForkTarget): Promise<number>;
  /**
   * The origin issue's operations, by its web URL; a backend refuses a URL
   * outside its host before any request. Labels include inherited ones.
   */
  issueLabels(issueUrl: string): Promise<IssueLabel[]>;
  /** One update; returns the issue's labels afterwards. */
  updateIssueLabels(
    issueUrl: string,
    change: { add?: string; remove: readonly string[] },
  ): Promise<string[]>;
  /**
   * Adds the forge accounts found by these e-mails as reviewers of `pr`;
   * removes none. A mail without an account or refused by the forge is skipped.
   */
  addReviewers(pr: ForgePr, mails: readonly string[]): Promise<ReviewerResult>;
  /** One write, never retried: a lost answer must not post twice. */
  commentIssue(
    issueUrl: string,
    body: string,
  ): Promise<{ id: number; url: string }>;
  /** The published release of `tag`; undefined when there is none, a draft included. */
  release(tag: string): Promise<ForgeRelease | undefined>;
  /** Replaces the text only. */
  updateReleaseBody(release: ForgeRelease, body: string): Promise<void>;
  /** Head SHAs of the merged PRs from `head` into `base`. */
  mergedHeads(head: string, base: string): Promise<string[]>;
}

export interface ReviewerResult {
  readonly requested: string[];
  readonly skipped: { mail: string; reason: string }[];
}

export interface LogTail {
  readonly text: string;
  /** The whole log's size. */
  readonly bytes: number;
  readonly truncated: boolean;
}

export interface ForgeBackendContext {
  readonly home: string;
  /** The `*_env` names of the forge options, resolved by core; a backend reads no other env. */
  readonly env?: AddonEnv;
  readonly fetch?: typeof fetch;
}

export type ForgeBackendFactory = (
  settings: unknown,
  context: ForgeBackendContext,
) => Promise<ForgeBackend>;

/** The value core resolved for `option`'s variable `name`; the error names the sources searched, never a value. */
export function envCredential(
  context: ForgeBackendContext,
  option: string,
  name: string,
): string {
  const value = context.env?.values[name];
  if (value) return value;
  throw new Error(
    `${option} names ${name}, which is set in none of: ${context.env?.searched.join(', ') || 'shell'}`,
  );
}

const METHODS = [
  'secrets',
  'gitAuth',
  'findOpenPr',
  'createPr',
  'updatePr',
  'openPrsWithBase',
  'checks',
  'mergeBlocker',
  'merge',
  'isMerged',
  'jobLog',
  'rerunFailed',
  'issueLabels',
  'updateIssueLabels',
  'commentIssue',
  'addReviewers',
  'release',
  'updateReleaseBody',
  'mergedHeads',
] as const;

/** Reject a factory result that is not a `ForgeBackend`. */
export function assertForgeBackend(
  value: unknown,
  spec: string,
): asserts value is ForgeBackend {
  const obj = value as Record<string, unknown> | null;
  if (typeof obj !== 'object' || obj === null)
    throw new Error(`forge backend '${spec}' did not return an object`);
  if (typeof obj.id !== 'string' || obj.id === '')
    throw new Error(`forge backend '${spec}' is missing string "id"`);
  for (const m of METHODS)
    if (typeof obj[m] !== 'function')
      throw new Error(`forge backend '${spec}' is missing function "${m}"`);
}

/**
 * A token from the conductor's own CLI login (`gh`, `glab`), run outside any
 * sandbox and read again after five minutes so a new login is picked up.
 * Every value read is pushed to `seen`, for the backend's `secrets()`.
 */
export function cliToken(
  cmd: string,
  args: string[],
  seen: string[],
): () => Promise<string> {
  let cached: { value: string; until: number } | undefined;
  return async () => {
    if (cached && Date.now() < cached.until) return cached.value;
    const value = await new Promise<string>((resolve) =>
      execFile(cmd, args, { timeout: 10_000 }, (err, out) =>
        resolve(err ? '' : String(out).trim()),
      ),
    );
    if (!value)
      throw new Error(
        `${cmd} gave no token: run '${cmd} auth login' on the runner's machine`,
      );
    seen.push(value);
    cached = { value, until: Date.now() + 300_000 };
    return value;
  };
}

/** Text over HTTP for backends: throws status and body text on failure. */
export async function requestText(
  doFetch: typeof fetch,
  url: string,
  init: RequestInit & { allow404?: boolean },
): Promise<string | undefined> {
  const res = await doFetch(url, init);
  if (res.status === 404 && init.allow404) return undefined;
  const text = await res.text();
  if (!res.ok)
    throw new Error(
      `${init.method ?? 'GET'} ${new URL(url).pathname} answered ${res.status}: ${text.slice(0, 500)}`,
    );
  return text;
}

/** JSON over HTTP for backends: throws status and body text on failure. */
export async function requestJson(
  doFetch: typeof fetch,
  url: string,
  init: RequestInit & { allow404?: boolean },
): Promise<unknown> {
  const text = await requestText(doFetch, url, init);
  return text ? JSON.parse(text) : undefined;
}

/**
 * The last `maxBytes` bytes of `log`, from the first whole line in them; when
 * the last line alone is longer, from the first whole character.
 */
export function tail(log: string, maxBytes: number): LogTail {
  const buf = Buffer.from(log);
  if (buf.length <= maxBytes)
    return { text: log, bytes: buf.length, truncated: false };
  let start = buf.length - maxBytes;
  const newline = buf.indexOf(0x0a, start - 1);
  if (newline !== -1 && newline < buf.length - 1) start = newline + 1;
  else
    while (start < buf.length && (buf.readUInt8(start) & 0xc0) === 0x80)
      start++;
  return {
    text: buf.subarray(start).toString(),
    bytes: buf.length,
    truncated: true,
  };
}
