// The forge tools' definitions, apart from their handlers so the preset stays
// import-light. No tool takes a ticket, a base or a target: those come from
// the calling run.

import type { ToolDefinition } from '@bakers-build/conductor/contract';

const branch = {
  type: 'string',
  description:
    "an owned branch: the ticket's branch_name (default) or <branch_name>-<suffix>",
} as const;

export const FORGE_TOOL_DEFINITIONS: Record<string, ToolDefinition> = {
  forge_fetch: {
    description:
      "Fetch the ticket's base_branch, its own branch and the named parent branches into refs/remotes/origin/*; read only. To integrate the target into the ticket branch call forge_update_branch.",
    input: {
      type: 'object',
      properties: {
        branches: {
          type: 'string',
          description:
            'further branches to fetch, space-separated, e.g. those of parent-linked tickets',
        },
      },
    },
  },
  forge_update_branch: {
    description:
      "Merge the ticket's current target (fetched fresh) into the ticket branch of an isolated run; pushes nothing, changes no PR/MR. Commit first. Returns previous, target and resulting SHAs and sync: none (no-op) or in_place (run the returned git merge --ff-only before further work). Refuses uncommitted work, conflicts and concurrent branch movement without changing anything. A conflict names its paths and the way on: merge origin/<target> in the run, resolve those paths, commit and forge_push; if Git cannot write a read-only path, stop and report it to the developers.",
    input: { type: 'object', properties: {} },
  },
  forge_push: {
    description:
      "Push an owned branch's local head. Fast-forward only, unless force_with_lease: then the remote must still be at expected_sha (default: refs/remotes/origin/<branch>). After rewriting pushed commits in a run clone, force_with_lease is required; on the ticket branch it refuses a remote commit the run does not have, and a refused push changes nothing. Bare force does not exist.",
    input: {
      type: 'object',
      properties: {
        branch,
        force_with_lease: { type: 'boolean' },
        expected_sha: { type: 'string', pattern: '^[0-9a-f]{40}$' },
      },
    },
  },
  forge_pr_upsert: {
    description:
      "Create the PR/MR of an owned branch into its base (target_branch, which is base_branch unless a ship names its environment branch; the ticket branch for a variant, base_branch for a ship's variant), or update the open one's title and body. The title must be a Conventional Commits subject.",
    input: {
      type: 'object',
      properties: {
        branch,
        title: { type: 'string' },
        body: { type: 'string' },
        request_reviewers: {
          type: 'boolean',
          description:
            "set when the ticket asks for its reviewers on the PR/MR: adds the ticket's reviewers, found by their public forge e-mail, and removes none; the result lists requested and skipped reviewers with the reason",
        },
      },
      required: ['title'],
    },
  },
  forge_checks: {
    description:
      "Status of each check or pipeline job on the head of an owned branch's PR/MR, or on any `ref` (branch or SHA); read only, one shot. Each row: status, required, the forge's raw conclusion (cancelled, skipped, timed_out, ...), run_id, job_id (for forge_job_log), run_started_at (the run's start), job_status (queued, in_progress or completed), started_at (the job's own start, null while queued), step (the running step's name, else null; always null on GitLab). A row that is no job has null in job_id, job_status, started_at and step. overall is success only when every required check (flagged, or named required) is green; else failure, pending or no_required_checks. A `rules` field appears only when the forge's plan has no branch rules: every check then counts as required, and a skipped one passes unless it is named required or all are skipped.",
    input: {
      type: 'object',
      properties: {
        branch,
        ref: { type: 'string', description: 'any branch or SHA, read only' },
        all_runs: {
          type: 'boolean',
          description:
            'every run on the commit; default: only the newest run per workflow',
        },
      },
    },
  },
  forge_job_log: {
    description:
      "The end of one job's log, by a job_id from forge_checks, read with the conductor's token; read only. Starts at a whole line; truncated says whether earlier lines were cut. An unfinished job returns its log so far when the forge serves it, else an error saying it is still queued or running.",
    input: {
      type: 'object',
      properties: {
        job_id: { type: 'integer', minimum: 1 },
        max_bytes: {
          type: 'integer',
          minimum: 1,
          description: 'bytes from the end; default 16384, at most 262144',
        },
      },
      required: ['job_id'],
    },
  },
  forge_rerun_failed: {
    description:
      "Rerun the failed and cancelled jobs of a CI run on an owned branch's current head on the forge, with the conductor's token. run_id: a run_id from forge_checks; default the newest run on that head. Refuses a run that is not on the head, still queued or in progress, or has no failed or cancelled job. Returns the run_id forge_checks shows for the rerun.",
    input: {
      type: 'object',
      properties: {
        branch,
        run_id: { type: 'integer', minimum: 1 },
      },
    },
  },
  forge_issue_update: {
    description:
      "The run ticket's origin issue, with the conductor's credentials. operation list_labels: the origin project's labels, inherited group labels included, as {name, is_project_label}. update_labels: in one update add the label `add` and remove the labels `remove`; every name must be a listed label spelled exactly, none is created; returns the issue's labels. comment: post `body` (Markdown, sent unchanged) once, never retried; returns {id, url}. Refused without an origin, and on a backend without origin issues (GitHub): record the step in Problems.",
    input: {
      type: 'object',
      properties: {
        operation: {
          type: 'string',
          enum: ['list_labels', 'update_labels', 'comment'],
        },
        add: { type: 'string', description: 'update_labels: label to set' },
        remove: {
          type: 'array',
          items: { type: 'string' },
          description: 'update_labels: labels to remove',
        },
        body: { type: 'string', description: 'comment: Markdown text' },
      },
      required: ['operation'],
    },
  },
  forge_release_notes: {
    description:
      "Correct the text of the published release that belongs to the run's own ship ticket, with the conductor's token. With body: replaces the whole text and returns {url, tag, updated: true, body}, body as saved; send the full corrected text. Without body: only reads, updated: false. Changes neither tag, title, files nor flags. Refused, changing nothing, unless the ticket's type is ship and the tag's commit is the head of a merged PR from the ticket's branch into its target. GitHub only.",
    input: {
      type: 'object',
      properties: {
        tag: { type: 'string', description: "the release's tag, e.g. v1.2.0" },
        body: {
          type: 'string',
          description: 'the complete new text, Markdown; leave out to read',
        },
      },
      required: ['tag'],
    },
  },
  forge_merge: {
    description:
      "Merge the open PR/MR of an owned branch into its base, once it is conflict free and overall is success; a head without any check merges only with approved_without_checks. Human approval is the workflow's merge gate, not this tool's.",
    input: {
      type: 'object',
      properties: {
        branch,
        approved_without_checks: {
          type: 'string',
          pattern: '^[0-9a-f]{40}$',
          description:
            "the PR/MR's head SHA, only after a person approved merging exactly that commit without checks; ignored when the head has any check",
        },
      },
    },
  },
};
