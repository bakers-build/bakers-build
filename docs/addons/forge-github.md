# Forge for GitHub

**A [Forge](/addons/forge) backend that authenticates with a GitHub App installation token scoped to one repository, or with the runner's `gh` login.**

For GitHub repositories. The runner mints a short-lived installation token for the configured repository only and renews it shortly before it expires.

## Enable it

Create a GitHub App in the organization or account that owns the repository and install it on that repository only. Give it these repository permissions:

| Permission | Access |
|---|---|
| Contents | Read and write |
| Pull requests | Read and write |
| Actions | Read and write |
| Checks | Read |
| Commit statuses | Read |
| Metadata | Read |

Generate a private key for the App and keep it on the runner's machine. Then set the backend of the [Forge](/addons/forge) entry, usually in `~/.bakers/machine.config.js`:

```js
backend: {
  use: '@bakers-build/addon-forge-github',
  with: {
    repository: 'acme/shop',
    app_id: 123456,
    installation_id: 7890123,
    private_key_env: 'BB_FORGE_GITHUB_KEY',
  },
},
```

## Options

<!-- @options @bakers-build/addon-forge-github -->

With `auth: 'gh'` no App option is needed. Otherwise `app_id`, `installation_id` and one of `private_key_env` or `private_key` are required. `private_key_env` resolves like a run's env: the runner's shell, then the project env file, then `~/.bakers/.bakers.env` ([Secrets file](/configuration/machine#secrets-file)).

### With your gh login

Without a GitHub App, the runner can use its own `gh` login. Run `gh auth login` on the runner's machine, then set:

```js
backend: {
  use: '@bakers-build/addon-forge-github',
  with: { repository: 'acme/shop', auth: 'gh' },
},
```

The runner reads the token with `gh auth token` and reads it again after five minutes. Runs still get only the forge tools, never the token. The login reaches every repository your account can, so the tools' ownership rules are the only limit.

## Check it works

Start the runner and let a run call `forge_checks` with `ref: 'main'`: it lists the checks of `main` without writing anything.

## Good to know

- `run_id`, `job_id` and `run_started_at` come from the workflow runs of the commit (Actions: Read); a check outside GitHub Actions and a commit status carry `null`. `forge_job_log` reads a job's log the same way.
- `job_status` is `queued`, `in_progress` or `completed`, `started_at` the job's own start (`null` while queued) and `step` the running step. The step costs one more API call per running workflow run.
- When GitHub serves no log for a job that is still queued or running, `forge_job_log` says so; the log is available after the job finishes.
- `forge_rerun_failed` reruns a workflow run's failed jobs, which needs Actions: Read and write. An App installed with Actions: Read keeps working for everything else; the rerun is refused with a message naming the missing permission until you raise it.
- Required checks come from the base branch's rulesets and its branch protection; a required check that has not reported yet counts as `missing`, which blocks the merge.
- Private repositories without GitHub Pro have no branch rules (403): [every check counts](/addons/forge#tools). Any other 403 fails.
- The source branch is deleted after a verified merge, and only when the merge rule asks for it and no open PR targets it.

Package source in a checkout: `bakers-cli/addons/forge-github`.
