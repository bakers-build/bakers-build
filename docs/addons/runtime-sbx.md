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
  // Optional: sbx mixin kits instead of, or on top of, a template image; see Kits.
  // with: { kits: ['/srv/bakers/bakers-cli/addons/runtime-sbx/kits/ddev', '/srv/bakers/bakers-cli/addons/runtime-sbx/kits/node'] },
  // Optional: other limits than 8 GiB and 4 CPUs per sandbox; see Memory.
  // with: { memory: '12g', cpus: 6 },
}
```

## Requirements

- Linux with read-write `/dev/kvm` for the runner user.
- `sbx` on `PATH` (measured: 0.51.0), signed in (`sbx login`, Docker account), its daemon
  running (`sbx daemon start --detach`) and a policy preset set (`sbx policy init balanced`).
- Headless Linux: unlock the sbx login's GNOME keyring:
  `printf %s "$PASSWORD" | gnome-keyring-daemon --replace --unlock`.
- Claude's `CLAUDE_CODE_OAUTH_TOKEN` or `ANTHROPIC_API_KEY`, or Codex's `CODEX_API_KEY` or
  `OPENAI_API_KEY` in an [env file](/configuration/env-files), or Codex login.
- A workspace with run clones: [Git workspace](/addons/workspace-git#isolated-runs) or
  [herdr](/addons/herdr#isolated-runs).

`bakers runner check` probes sbx and each sandbox's `node`, naming fixes.

## Options

<!-- @options @bakers-build/addon-runtime-sbx -->

A ticket label `runtime:system` overrides `runtime.default: 'sbx'`.

## How it works

- **Per ticket:** the first run creates the sandbox with `sbx create --clone`, the agent's
  harness id as workload, plus `image` and `kits`. Later runs reuse it until `sbx rm <name>` or
  worktree removal.
- **Nothing is installed:** DDEV, Node and the rest come from `image`,
  [`kits`](/addons/runtime-sbx/kits) or `provision_up`.
- **Holds:** a failed setup, kit builds included, holds the ticket 5 minutes with sbx's error; so
  does a sandbox without `node`, or with another workload, mounts or `kits`, naming `sbx rm <name>`.
- **Runs:** the agent starts with `sbx exec` in the sandbox's worktree, at the host's branch
  tip, fetched from the parent's read-only mount `/run/sandbox/source`; uncommitted
  work does not carry over.
- **Provisioning:** `provision_up` and `provision_exec` run inside the sandbox.
- **Tunnels:** `bakers ports` shares DDEV via `sbx ports`; an older router (before
  `router_bind_all_interfaces`) needs `ddev poweroff`.
- **Commits:** the host fetches them from the sandbox's Git remote, checks them and pushes with
  `forge_push`; forge tools return a `git fetch` from that mount to run inside.
- **Run token:** stays on the host; tools and `bakers ports` go through the sbx MCP gateway.
- **Credentials:** only as [sbx secrets](/addons/runtime-sbx/secrets); a subscription token is the
  exception.

## Memory

Each sandbox VM keeps its own page cache. New sandboxes get `memory: '8g'`, `cpus: 4`; the
runner drops the cache after each run and `provision_up`. Existing sandboxes keep their limits
until `sbx rm`. `max_parallel` ≈ usable RAM / 8 GiB. [Details](/addons/runtime-sbx/memory).

## Limits

- A first `ddev start` takes about 6 minutes.
- After a runner restart, provisioning runs on the host until the ticket's next run.

Unverified: the `codex` workload on sbx 0.51, the commit transfer back and `forge_push`, the
mount fetch after `forge_update_branch`, `-t` and `--kit` with `--clone`, and macOS.
