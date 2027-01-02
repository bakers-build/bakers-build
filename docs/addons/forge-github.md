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

The runner reads the token with `gh auth token`, again after five minutes. Runs still get only the forge tools, never the token. The login reaches every repository your account can, so only the tools' ownership rules limit it.

## Check it works

Start the runner and let a run call `forge_checks` with `ref: 'main'`: it lists `main`'s checks, read only.

## Good to know

- `run_id`, `job_id` and `run_started_at` come from the commit's workflow runs (Actions: Read, also for `forge_job_log`); a check outside GitHub Actions and a commit status carry `null`, here and below.
- `job_status` tells queued from running, `started_at` is the job's own start, `step` the running step (one more API call per running workflow run). Without a log yet, `forge_job_log` says the job is queued or running.
- `forge_rerun_failed` reruns a workflow run's failed jobs, which needs Actions: Read and write. With Actions: Read, only the rerun is refused, naming the missing permission.
- `forge_release_notes` edits a release's text with Contents: Read and write. If the release's commit changes workflow files, GitHub also wants Workflows: Read and write; the refusal names both. The text of an immutable release stays editable.
- Required checks come from the base branch's rulesets and branch protection; one not reported yet counts as `missing` and blocks the merge.
- Private repositories without GitHub Pro have no branch rules (403): [every check counts](/addons/forge#tools). Any other 403 fails.
- The source branch is deleted after a verified merge, only when the merge rule asks and no open PR targets it.

Package source in a checkout: `bakers-cli/addons/forge-github`.
