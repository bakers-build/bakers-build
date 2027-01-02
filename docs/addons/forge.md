# Forge

**Runner tools for a sandboxed run's branch, PR/MR and origin issue; the token stays with the runner.**

For agents in `sandbox` permissions without trusted `git`, `gh` or `glab`. See `docs/decisions/sandbox-forge-tools.md`.

## Enable it

Add the addon with exactly one backend, [GitHub](/addons/forge-github) or [GitLab](/addons/forge-gitlab), in `~/.bakers/machine.config.js` or the project's `.bakers/project.config.js`:

```js
addons: [
  {
    use: '@bakers-build/addon-forge',
    with: {
      merge: {
        main: { method: 'merge', delete_source: false },
        '*': { method: 'squash', delete_source: true },
      },
      backend: { use: '@bakers-build/addon-forge-github', with: { repository: 'acme/shop', auth: 'gh' } },
    },
  },
],
```

Without a `forge` entry no tool is served; without `backend.use` the runner won't start.

## Options

<!-- @options @bakers-build/addon-forge -->

`bakers config check` validates these options; the backend checks its own at runner start. Keep `token` and `private_key` in `~/.bakers/machine.config.js`, or use the `*_env` keys. `.bakers/project.config.js` reaches every clone.

## Tools

| Tool | Does | Limit |
|---|---|---|
| `forge_fetch` | Fetches `base_branch`, the ticket branch and parents named in `branches`. | Read only; no tags. |
| `forge_update_branch` | Merges the current target into a run clone's ticket branch; `sync` says how the run follows. | Pushes nothing. |
| `forge_push` | Pushes an owned branch. | Fast-forward or `force_with_lease`; ticket-branch leases refuse unknown commits. |
| `forge_pr_upsert` | Opens, updates or retargets the PR/MR into the derived base; `request_reviewers` only adds ticket reviewers, by public e-mail. | Refuses non-Conventional Commits titles first; names skipped reviewers. |
| `forge_checks` | Lists checks with raw `conclusion`, `run_id`, `job_id`, `job_status`, `started_at`, `step`, `overall`. | Read only. |
| `forge_job_log` | A job's log tail, 16 KiB by default; unfinished: so far, or why none. | Read only. |
| `forge_rerun_failed` | Reruns failed jobs. | Owned branch's head only. |
| `forge_issue_update` | Labels or comments on the origin issue. | [GitLab](/addons/forge-gitlab) only. |
| `forge_release_notes` | Reads or replaces the text of a ship ticket's own published release, nothing else. | [GitHub](/addons/forge-github) only; the tag must be on the head of the ticket's merged PR. |
| `forge_merge` | Merges an owned branch's PR/MR. | Correct target, valid title, no conflict, `overall` is `success`. |

Required checks, also one named `required`, must all be green for `overall` `success`; none gives `no_required_checks`.

Without branch rules in the plan, `rules` says so and every check counts; skipped ones pass unless named `required` or all are skipped.

A GitHub head without checks merges only with its SHA in `approved_without_checks`, which [only a person approves](/skills-and-workflows/decide-when-people-approve).

## Ownership and merge

Tools act only for a run's ticket. A run owns `<branch_name>` and variants `<branch_name>-<suffix>`. The ticket branch merges into the server's current `target_branch`, a variant into the ticket branch, a ship's variant into `base_branch`. The merge body ends with `Merged-by: bakers.build` and `ref:<identifier>`; a source another open PR/MR targets stays.

## Isolation

Network git runs in a throwaway repository against the configured URL, so planted config and hooks have no effect; a clone with `objects/info/alternates` is refused. The token is redacted from every result.

## Good to know

- Without these tools a run uses `git` and the service's client, in `sandbox` only as trusted commands.

Package source in a checkout: `bakers-cli/addons/forge`.
