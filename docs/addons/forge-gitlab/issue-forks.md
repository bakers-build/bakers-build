# Issue forks

**Work on an issue in its own fork with the [Forge for GitLab](/addons/forge-gitlab) `fork` option.**

Some GitLab instances give each issue its own fork, e.g. `issue/<project>-<issue number>`, whose branches are named `<issue number>-<slug>`; the merge request goes from the fork into the project. With `fork` set, a ticket whose origin is an issue of `project` works in that issue's fork. Every other ticket works as before.

Use one bakers.build project per upstream project. Its repository and `base_branch` are the upstream project and its development branch. In `~/.bakers/machine.config.js`:

```js
backend: {
  use: '@bakers-build/addon-forge-gitlab',
  with: {
    url: 'https://gitlab.example.org',
    project: 'project/shop',
    fork: 'issue/shop-{iid}',
    token_env: 'BB_FORGE_GITLAB_TOKEN',
  },
},
```

- **Token:** your own personal access token, scope `api`. Put it in `~/.bakers/.bakers.env` (`BB_FORGE_GITLAB_TOKEN=…`, `chmod 600`), never in the project: `token_env` resolves from the [env files](/configuration/machine#secrets-file), and pushes count for the account that owns the token.
- **Before the first run (human steps):** create the issue's fork and get push access to it, as the instance asks. Without a fork the run stops with `issue fork … does not exist`. Without push access, the push fails and names the fork. Nothing is pushed anywhere else.
- **Branch:** when the fork has exactly one `<issue number>-…` branch, the ticket continues it, even when someone else started it. With several, it takes the one with an open MR from the fork, else it refuses and names them. Without one it creates `<issue number>-<title slug>`, at most 60 characters. The local ticket branch keeps its bakers.build name: `forge_fetch` fetches the fork branch as `origin/<ticket branch>`, and its answer tells the run to merge it when its branch does not contain it yet.
- **Merge request:** `forge_pr_upsert` opens it on the fork into `project`, and a later run updates the same one. `forge_checks` and `forge_job_log` read the fork's pipelines and jobs. `forge_merge` refuses: the project's maintainers merge.
- **Issue feedback:** `forge_issue_update` comments on a GitLab origin issue and changes its scoped labels when the token may. Otherwise the run's outtake gives the text for you to post.

Package source in a checkout: `bakers-cli/addons/forge-gitlab`.
