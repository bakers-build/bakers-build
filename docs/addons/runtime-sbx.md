# sbx runtime

**Experimental**, unreleased; a live run on sbx 0.51.0 reached `provision_up`, none has finished yet.

`@bakers-build/addon-runtime-sbx` runs a ticket's agent, worktree and DDEV in one
[Docker Sandbox](https://docs.docker.com/ai/sandboxes/) (`sbx`) microVM per ticket. It fills the
[runtime slot](/addons/slots#runtime-where-a-run-starts); machine scope only:

```js
{
  use: '@bakers-build/addon-runtime-sbx',
  // A Drupal setup needs these hosts beyond the sbx policy preset.
  with: { allowHosts: ['ftp.drupal.org', 'packages.drupal.org', 'git.drupalcode.org', 'registry.npmjs.org'] },
  // Optional: sbx mixin kits instead of, or on top of, a template image.
  // with: { kits: ['docker.io/sbx/playwright', '/srv/sbx-kits/ddev'], kitArgs: { version: '1.61' } },
}
```

## Requirements

- Linux with read-write `/dev/kvm` for the runner user.
- `sbx` on `PATH` (measured: 0.51.0), signed in with a Docker account (`sbx login`), its daemon
  running (`sbx daemon start --detach`) and a policy preset set (`sbx policy init balanced`).
- Headless Linux: sbx keeps its login in the GNOME keyring; unlock it first with
  `printf %s "$PASSWORD" | gnome-keyring-daemon --replace --unlock`.
- `CLAUDE_CODE_OAUTH_TOKEN` or `ANTHROPIC_API_KEY` in `~/.bakers/envs/runtime/.bakers-sbx.env`.
- A workspace with run clones: [Git workspace](/addons/workspace-git#isolated-runs) or
  [herdr](/addons/herdr#isolated-runs).

`bakers runner check` probes `sbx version` and `sbx ls` and names each fix.

## Options

<!-- @options @bakers-build/addon-runtime-sbx -->

A ticket label `runtime:system` overrides `runtime.default: 'sbx'`.

## How it works

- **Per ticket:** the first run creates the sandbox with `sbx create --clone` from the `claude` kit,
  or from `image` (`sbx create -t`), plus `kits`. Later runs reuse it unchanged; `sbx rm <name>`
  lets the next run recreate it with new options. Removing the ticket's worktree removes it.
- **Nothing is installed:** DDEV, Node and the rest come from `image`, `kits` or the project's own
  provisioning (`provision_up`).
- **Setup failures:** the runner holds the ticket 5 minutes with sbx's error, kit builds
  included.
- **Runs:** the agent starts with `sbx exec` in the ticket's worktree inside, at the host's branch
  tip, fetched from its read-only `origin`; uncommitted work does not carry over.
- **Provisioning:** `provision_up` and `provision_exec` run inside the sandbox.
- **Commits:** the host fetches them from the sandbox's Git remote, checks them like any run's
  commits and pushes with `forge_push`. Nothing pushes from inside, and nothing is pushed into
  the sandbox: `forge_fetch`, `forge_push` and `forge_update_branch` return a `git fetch` from
  `origin` for the agent to run inside.
- **Run token:** stays on the host; tools go through the sbx MCP gateway.
- **Model credential:** passed into the agent's environment, as the
  [Docker runtime](/addons/runtime-docker) does outside allowlist mode.

## Limits

- A ticket's first `ddev start` takes about 6 minutes.
- A sandbox keeps 4.5–5.4 GiB after a Drupal setup: about 10 tickets fit a 60 GiB host.
- Claude only; the model credential is inside.
- `bakers ports up` cannot see its services; publish them with `sbx ports <sandbox> --publish 443`.
- After a runner restart, provisioning runs on the host until the ticket's next run.

Unverified: the commit transfer back and `forge_push`, the `origin` fetch inside, `-t` and
`--kit` with `--clone`, and macOS.
