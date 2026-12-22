# microsandbox is the default sandbox

- **Status:** Accepted (cw, 2026-12-22).
- **Scope:** which sandbox setup recommends for a machine that runs tickets. The checks and the
  configuration are in *Choose a sandbox* in the [execution security docs](../provision/security/execution.md#choose-a-sandbox).

## Decision

1. **Default:** `runtime-microsandbox`, wherever `msb doctor` and the addon's own checks pass.
2. **Fallback:** `runtime-docker` with `egress: 'allowlist'`.
3. **sbx** stays for machines that already use it. It gets fixes, no new features, and setup offers it
   only on request.
4. **msb is pinned to one version, 0.8.7.** An update is a change of its own: raise the pin, then repeat
   the live checks for egress, the run token, commits and DDEV.

"Default" is what setup recommends. A machine with no runtime addon still runs tickets on the host.

## Why

- microsandbox needs no Docker account and no central daemon, and is Apache-2.0. sbx needs an account, is
  proprietary, and its one daemon stopped every sandbox when it failed on 2026-12-21.
- The agent, DDEV, the project's scripts and Git run inside the VM. `runtime-docker` runs project commands
  on the host, which is why it needs `provision_exec` and locked paths.
- It is [faster and smaller than sbx](microsandbox-vs-sbx.md).
- The safe settings are the default ones: only listed hosts are reachable, and the model credential and
  the run token stay on the host.
- `runtime-docker` runs where there is no KVM. Its allowlist mode also limits the hosts and keeps the model
  credential on the host, but the run token is in the container.

## Consequences

- `msb doctor` alone is not enough: it passes on a host whose `MSB_HOME` the addon refuses. The docs list
  both sets of checks.
- msb is beta, so a pinned version can lack a fix until someone does the update.
- macOS is not measured; the addon refuses it, and a Mac gets `runtime-docker`.
