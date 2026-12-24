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
  // Optional: kits for every project of this machine; see Kits.
  // with: { kits: ['ddev', 'node'] },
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

`bakers runner check` probes the host and sbx, naming fixes.

## Options

<!-- @options @bakers-build/addon-runtime-sbx -->


A ticket label `runtime:system` overrides `runtime.default: 'sbx'`.

## How it works

- **Per ticket:** the first run creates the sandbox with `sbx create`, the agent's
  harness id as workload, `image` and [kits](/addons/build/kits). Later runs reuse it.
- **Nothing is installed:** DDEV, Node and the rest come from `image`,
  [`kits`](/addons/runtime-sbx/kits), `provision_up` or a [`warm`](/addons/runtime-sbx/warm) template.
- **Holds:** a failed setup, kit builds included, holds the ticket 5 minutes with sbx's error; so
  does a sandbox without `node`, or with another workload, mounts, kits or arguments; a ticket
  comment names `sbx rm <name>`.
- **Runs:** the agent starts with `sbx exec` in a work tree on the sandbox's own disk, at the
  host's branch tip; uncommitted work does not carry over.
- **Provisioning:** `provision_up` runs inside the sandbox; use `ddev`, not `provision_exec`.
- **Tunnels:** `bakers ports` shares DDEV via `sbx ports`; an older router (before
  `router_bind_all_interfaces`) needs `ddev poweroff`.
- **Commits:** the Git directory is mounted from the host, so commits survive the sandbox;
  `forge_push` checks and pushes them.
- **Run token:** stays on the host; tools and `bakers ports` go through the sbx MCP gateway.
- **Credentials:** only as [sbx secrets](/addons/runtime-sbx/secrets); a subscription token is the
  exception.

## When is a sandbox removed?

- **Ticket closed:** after `after_done`, even if its worktree stays.
- **Sweep:** hourly, for closed tickets and unused warm-ups.
- **Backup first:** unpushed commits stay on `backup/<ticket>-run`.
- **Failures** are retried and reported once with the fix:
  `sbx rm -f <name>`, then `sbx daemon restart` while no sandbox is in use.

[Details](/addons/runtime-sbx/removal).

## Memory

New sandboxes get `memory: '8g'`, `cpus: 4`; the machine's `max_parallel`, the number of
tickets it takes on, ≈ usable RAM / 8 GiB. A frozen ticket's sandbox is stopped and keeps its disk.
[Details](/addons/runtime-sbx/memory).

## Limits

- A first `ddev start` takes about 6 minutes.
- After a runner restart, provisioning is refused until the ticket's next run.

Unverified: the `codex` workload on sbx 0.51, `-t`, and macOS.
