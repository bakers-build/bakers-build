# drupal.org issue forks

**Work on a drupal.org issue in its own fork with the [Forge for GitLab](/addons/forge-gitlab) `fork` option.**

On git.drupalcode.org each issue gets its own fork, `issue/<project>-<issue number>`. Its branches are named `<issue number>-<slug>`, and the merge request goes from the fork into the project. With `fork` set, a ticket whose origin is an issue of `project` works in that issue's fork: a GitLab issue or work item, or a classic drupal.org issue such as `https://www.drupal.org/project/daisy_cms/issues/3644330`, whose node id is the issue number. Every other ticket works as before.

Use one bakers.build project per drupal.org project. Its repository and `base_branch` are the upstream project and its development branch, e.g. `2.0.x`. In `~/.bakers/machine.config.js`:

```js
backend: {
  use: '@bakers-build/addon-forge-gitlab',
  with: {
    url: 'https://git.drupalcode.org',
    project: 'project/ui_patterns',
    fork: 'issue/ui_patterns-{iid}',
    token_env: 'BB_DRUPALCODE_TOKEN',
  },
},
```

- **Token:** your own personal access token on git.drupalcode.org, scope `api`. Put it in `~/.bakers/.bakers.env` (`BB_DRUPALCODE_TOKEN=…`, `chmod 600`), never in the project: `token_env` resolves from the [env files](/configuration/machine#secrets-file), and drupal.org credits a contribution to the person whose account pushed it.
- **Before the first run (human steps):** on the issue page, use **Create issue fork** if there is none, then **Get push access**. Without a fork the run stops with `issue fork … does not exist`. Without push access, the push fails and names the fork. Nothing is pushed anywhere else.
- **Branch:** when the fork has exactly one `<issue number>-…` branch, the ticket continues it, even when someone else started it. With several, it takes the one with an open MR from the fork, else it refuses and names them. Without one it creates `<issue number>-<title slug>`, at most 60 characters. The local ticket branch keeps its bakers.build name: `forge_fetch` fetches the fork branch as `origin/<ticket branch>`, and its answer tells the run to merge it when its branch does not contain it yet.
- **Merge request:** `forge_pr_upsert` opens it on the fork into `project`, and a later run updates the same one. `forge_checks` and `forge_job_log` read the fork's pipelines and jobs. `forge_merge` refuses: the project's maintainers merge.
- **Issue feedback:** a classic drupal.org issue is not on GitLab, so `forge_issue_update` refuses it and the outtake gives the text for you to post. For a GitLab issue, `forge_issue_update` comments on the origin and changes its scoped labels (such as `state::needs-review`) when the token may. Otherwise the run's outtake gives the text for you to post. Credit stays with people; bakers.build never sets it.
- **Local testing:** a contrib project tests with [ddev-drupal-contrib](https://github.com/ddev/ddev-drupal-contrib) (`ddev poser`, `ddev symlink-project`, `ddev phpunit`) in that project's own `.ddev`.

Package source in a checkout: `bakers-cli/addons/forge-gitlab`.
