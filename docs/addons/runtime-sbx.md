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

- **Per ticket:** the first run creates the sandbox with `sbx create`, the agent's
  harness id as workload, plus `image` and `kits`. Later runs reuse it until `sbx rm <name>` or
  worktree removal.
- **Nothing is installed:** DDEV, Node and the rest come from `image`,
  [`kits`](/addons/runtime-sbx/kits) or `provision_up`.
- **Holds:** a failed setup, kit builds included, holds the ticket 5 minutes with sbx's error; so
  does a sandbox without `node`, or with another workload, mounts or `kits`, naming `sbx rm <name>`.
- **Runs:** the agent starts with `sbx exec` in a work tree on the sandbox's own disk, at the
  host's branch tip; uncommitted work does not carry over.
- **Provisioning:** `provision_up` runs inside the sandbox; `provision_exec` is not offered, use the
  environment's own tools such as `ddev`. Hooks need no `.bakers/` wrapper in an sbx-only project.
- **Locked paths:** only `runtime.sbx.locked` (with your alias) is read-only in the run.
- **Tunnels:** `bakers ports` shares DDEV via `sbx ports`; an older router (before
  `router_bind_all_interfaces`) needs `ddev poweroff`.
- **Commits:** the Git directory is mounted from the host, so commits survive the sandbox;
  `forge_push` checks and pushes them.
- **Older sandboxes** (made with `--clone`) hold their ticket; the error names the command that
  saves their commits. Update the runner without active sbx runs.
- **Run token:** stays on the host; tools and `bakers ports` go through the sbx MCP gateway.
- **Credentials:** only as [sbx secrets](/addons/runtime-sbx/secrets); a subscription token is the
  exception.

## Memory

Each sandbox VM keeps its own page cache. New sandboxes get `memory: '8g'`, `cpus: 4`; the
runner drops the cache after each run and `provision_up`. Existing sandboxes keep their limits
until `sbx rm`. `max_parallel` ≈ usable RAM / 8 GiB. [Details](/addons/runtime-sbx/memory).

## Limits

- A first `ddev start` takes about 6 minutes.
- After a runner restart, provisioning is refused until the ticket's next run; it never falls back
  to the host.

Unverified: the `codex` workload on sbx 0.51, `-t`, and macOS.
