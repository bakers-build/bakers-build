# Forge

**Runner tools for a sandboxed run's branch, PR/MR and origin issue; the token stays with the runner.**

For operators who run agents in `sandbox` permissions without trusting `git`, `gh` or `glab`. Background: decision record `docs/decisions/sandbox-forge-tools.md`.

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

`bakers config check` validates these options; the backend checks its own at runner start. Keep `token` and `private_key` in `~/.bakers/machine.config.js`, or use the `*_env` keys. The committed `.bakers/project.config.js` reaches every clone, run worktrees included.

## Tools

| Tool | Does | Limit |
|---|---|---|
| `forge_fetch` | Fetches `base_branch`, the ticket branch and parents named in `branches`. | Read only; no tags. |
| `forge_update_branch` | Merges the current target into a run clone's ticket branch; `sync` says how the run follows. | Pushes nothing. |
| `forge_push` | Pushes an owned branch. | Fast-forward, or `force_with_lease`; bare force does not exist. |
| `forge_pr_upsert` | Opens, updates or retargets the PR/MR into the derived base; `request_reviewers` only adds ticket reviewers, by public e-mail. | Refuses non-Conventional Commits titles first; names skipped reviewers. |
| `forge_checks` | Lists checks with raw `conclusion`, `run_id`, `job_id` and `overall`. | Read only. |
| `forge_job_log` | A job's log tail, 16 KiB by default. | Read only. |
| `forge_rerun_failed` | Reruns the failed and cancelled jobs of a CI run on an owned branch's current head; default the newest run, or a `run_id` from `forge_checks`. Returns the `run_id` to follow. | Refuses a run not on that head, still running, or without a failed job. |
| `forge_issue_update` | Labels or comments on the origin issue. | [GitLab](/addons/forge-gitlab) only. |
| `forge_merge` | Merges an owned branch's PR/MR. | Correct target, valid title, no conflict, `overall` is `success`. |

Required checks, also one named `required`, must all be green for `overall` `success`; none gives `no_required_checks`.

Human approval stays the merge gate.

## Ownership and merge

Tools take the ticket, `branch_name` and `base_branch` from the calling run, else refuse. A run owns `<branch_name>` and variants `<branch_name>-<suffix>`. The ticket branch merges into the server's current `target_branch`, a variant into the ticket branch, a ship's variant into `base_branch`. The merge sends method and source deletion explicitly, ends the body with `Merged-by: bakers.build` and `ref:<identifier>`, and keeps a source another open PR/MR targets.

## Isolation

Network git runs in a throwaway repository on the clone's object store, without config or hooks, against the backend's configured URL. Config and hooks planted in the clone have no effect; a clone whose `objects/info/alternates` lists another object store is refused. The token travels as an environment header and is redacted from every result.

## Good to know

- Without these tools a run falls back to `git` and the service's client, allowed in `sandbox` permissions only as trusted commands.

Package source in a checkout: `bakers-cli/addons/forge`.
