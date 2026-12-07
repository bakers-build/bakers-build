# sbx runtime

**Experimental**, unreleased on `next` (7 December 2026); no live run recorded yet.

`@bakers-build/addon-runtime-sbx` runs a ticket's agent, worktree and DDEV in one
[Docker Sandbox](https://docs.docker.com/ai/sandboxes/) (`sbx`) microVM per ticket. It fills the
[runtime slot](/addons/slots#runtime-where-a-run-starts); machine scope only:

```js
{
  use: '@bakers-build/addon-runtime-sbx',
  // A Drupal setup needs these hosts beyond the sbx policy preset.
  with: { allowHosts: ['ftp.drupal.org', 'packages.drupal.org', 'git.drupalcode.org', 'registry.npmjs.org'] },
}
```

## Requirements

- Linux with read-write `/dev/kvm` for the runner user.
- `sbx` on `PATH` (measured: 0.51.0), signed in with a Docker account (`sbx login`), its daemon
  running and a policy preset set (`sbx policy init balanced`).
- `CLAUDE_CODE_OAUTH_TOKEN` or `ANTHROPIC_API_KEY` in the runner environment.
- A workspace with run clones: [Git workspace](/addons/workspace-git#isolated-runs) or
  [herdr](/addons/herdr#isolated-runs).

## Options

<!-- @options @bakers-build/addon-runtime-sbx -->

## How it works

- **Per ticket:** the first run creates the sandbox with `sbx create --clone` from the `claude` kit
  and installs DDEV and Node 22. Later runs reuse it; removing the ticket's worktree removes it.
- **Runs:** the agent starts with `sbx exec` in the ticket's worktree inside, at the host's branch
  tip; uncommitted work does not carry over.
- **Provisioning:** `provision_up` and `provision_exec` run inside the sandbox. The first
  `ddev start` builds the web image there; there is no prebuilt image.
- **Commits:** the host fetches them from the sandbox's Git remote, checks them like any run's
  commits and pushes with `forge_push`. Nothing pushes from inside.
- **Run token:** stays on the host; the tools are reached through the sbx MCP gateway, registered
  per run.
- **Model credential:** passed into the agent's environment, as the
  [Docker runtime](/addons/runtime-docker) does outside allowlist mode.

## Limits

- A ticket's first `ddev start` takes about 6 minutes.
- A sandbox keeps 4.5–5.4 GiB after a Drupal setup: about 10 tickets fit a 60 GiB host.
- Claude only; the model credential is inside.
- `bakers ports up` cannot see its services; publish them with `sbx ports <sandbox> --publish 443`.
- After a runner restart, provisioning runs on the host until the ticket's next run.

Unverified until a live run: `sbx exec -e`, the clone path inside, pushes into the sandbox's Git
remote, read-write mounts and per-run gateway servers.
