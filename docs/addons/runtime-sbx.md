# sbx runtime

**Experimental**, unreleased; a live run on sbx 0.51.0 reached `provision_up`, none finished.

`@bakers-build/addon-runtime-sbx` runs a ticket's agent, worktree and DDEV in one
[Docker Sandbox](https://docs.docker.com/ai/sandboxes/) (`sbx`) microVM per ticket. It fills the
[runtime slot](/addons/slots#runtime-where-a-run-starts); machine scope only:

```js
{
  use: '@bakers-build/addon-runtime-sbx',
  // A Drupal setup needs these hosts beyond the sbx policy preset.
  with: { allowHosts: ['ftp.drupal.org', 'packages.drupal.org', 'git.drupalcode.org', 'registry.npmjs.org'] },
  // Optional: sbx mixin kits instead of, or on top of, a template image.
  // with: { kits: ['docker.io/sbx/playwright', '/srv/sbx-kits/ddev', '/srv/sbx-kits/node'], kitArgs: { version: '1.61' } },
}
```

## Requirements

- Linux with read-write `/dev/kvm` for the runner user.
- `sbx` on `PATH` (measured: 0.51.0), signed in with a Docker account (`sbx login`), its daemon
  running (`sbx daemon start --detach`) and a policy preset set (`sbx policy init balanced`).
- Headless Linux: unlock the GNOME keyring holding the sbx login with
  `printf %s "$PASSWORD" | gnome-keyring-daemon --replace --unlock`.
- Claude's `CLAUDE_CODE_OAUTH_TOKEN` or `ANTHROPIC_API_KEY`, or Codex's `CODEX_API_KEY` or
  `OPENAI_API_KEY` (no ChatGPT login), in `~/.bakers/envs/runtime/.bakers-sbx.env`.
- A workspace with run clones: [Git workspace](/addons/workspace-git#isolated-runs) or
  [herdr](/addons/herdr#isolated-runs).

`bakers runner check` probes sbx and each `claude` sandbox's `node`, naming each fix.

## Options

<!-- @options @bakers-build/addon-runtime-sbx -->

A ticket label `runtime:system` overrides `runtime.default: 'sbx'`.

## How it works

- **Per ticket:** the first run creates the sandbox with `sbx create --clone` and the agent's
  workload (`claude` or `codex`), plus `image` (`-t`) and `kits` if set.
  Later runs reuse it until `sbx rm <name>`; removing the ticket's worktree removes it.
- **Nothing is installed:** DDEV, Node (Claude's launch needs it) and the rest come from `image`,
  `kits` or `provision_up`.
- **Holds:** a failed setup, kit builds included, holds the ticket 5 minutes with sbx's error; so
  does a sandbox without `node`, or with another workload, mounts or `kits` than configured,
  naming `sbx rm <name>`.
- **Runs:** the agent starts with `sbx exec` in the ticket's worktree inside, at the host's branch
  tip, fetched from the parent's read-only mount `/run/sandbox/source`; uncommitted
  work does not carry over.
- **Provisioning:** `provision_up` and `provision_exec` run inside the sandbox.
- **Commits:** the host fetches them from the sandbox's Git remote, checks them and pushes with
  `forge_push`; nothing is pushed into the sandbox: the forge tools return a `git fetch` from that
  mount to run inside.
- **Run token:** stays on the host; tools go through the sbx MCP gateway.
- **Model credential:** in the agent's environment, as with the
  [Docker runtime](/addons/runtime-docker) outside allowlist mode.

## Limits

- A first `ddev start` takes about 6 minutes.
- A sandbox keeps 4.5–5.4 GiB after a Drupal setup: about 10 tickets fit a 60 GiB host.
- `bakers ports up` cannot see its services; publish them with `sbx ports <sandbox> --publish 443`.
- After a runner restart, provisioning runs on the host until the ticket's next run.

Unverified: the `codex` workload on sbx 0.51, the commit transfer back and `forge_push`, the
mount fetch after `forge_update_branch`, `-t` and `--kit` with `--clone`, and macOS.
