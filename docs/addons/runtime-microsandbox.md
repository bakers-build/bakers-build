# microsandbox runtime

**Experimental**, unreleased on `next` (3 December 2026); no live run recorded yet. Review
[limits](/agents/isolation-models#experimental-runtimes-known-limits).

`@bakers-build/addon-runtime-microsandbox` starts every agent run in its own
[microsandbox](https://github.com/superradcompany/microsandbox) microVM with its own guest kernel.
It fills the [runtime slot](/addons/slots#runtime-where-a-run-starts); executors such as herdr
still manage the terminal. Machine scope only:

```js
{ use: '@bakers-build/addon-runtime-microsandbox', with: { msbHome: '/srv/msb' } }
```

It declares `boundary: microvm` and `environment: host`: DDEV and the site stay on the host, reached through `provision_*` and `ddev_status`/`ddev_start`.

## Requirements

- Linux with read-write `/dev/kvm` for the runner user. macOS is refused until measured.
- msb **0.8.4** on the runner's `PATH`; msb is beta, so other versions are refused.
- An `MSB_HOME` without group- or world-writable ancestors, else msb refuses it ("permits path
  substitution"); with umask `002` the home directory fails. Create one as root:
  `sudo install -d -o $USER -m 700 /srv/msb`.
- Docker on the host, to build the run image.

The runner refuses to start, naming the reason, when one is missing. The workspace must provide
a run clone: the [Git workspace](/addons/workspace-git#isolated-runs) or
[herdr](/addons/herdr#isolated-runs).

## Options

<!-- @options @bakers-build/addon-runtime-microsandbox -->

## Image, files and credentials

The run image is the [Docker runtime](/addons/runtime-docker)'s image plus `socat` and `setpriv`,
built locally and moved with `docker save` and `msb load`; nothing is pulled from a registry.
It installs the agent from its addon's `installCommand`, which every agent addon has. Each agent
signs in as listed under the Docker runtime's [Before the first run](/addons/runtime-docker#before-the-first-run).

Each run gets a VM `bb-run-<conductor>-<run>` and a private home. The VM mounts the run clone read-write at
the worktree path, with the run's Git directory as `.git`, the home read-write, and the CLI build,
`shared` objects and `readPaths` read-only. The guest drops from root to the runner user's uid
and gid, without capabilities or a way back. Its environment arrives in a private file that the guest deletes at start.

The model credential stays out of the VM: msb holds it as a secret, the guest sees a placeholder,
and msb inserts the value only for the model API host.

Cleanup removes the run's VM and home, and the VMs of this runner's ended runs.

## Boundaries

The VM has public egress only; host loopback services are unreachable. The runner tools are
relayed into the VM over vsock at `127.0.0.1:<port>`. DDEV stays on the host behind those tools.
msb's default limits apply (1 vCPU, 512 MiB); there is no egress allowlist.

Unverified on a KVM host: the vsock route, the secret placeholder (Claude trusting msb's TLS
interception), nested mounts, file ownership after `setpriv`, and herdr agent detection.
