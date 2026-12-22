# microsandbox runtime

**Experimental**, unreleased. Review
[limits](/agents/isolation-models#experimental-runtimes-known-limits). The
[recommended sandbox](/provision/security/execution#choose-a-sandbox).

`@bakers-build/addon-runtime-microsandbox` runs a ticket's agent, worktree and DDEV in one
[microsandbox](https://github.com/superradcompany/microsandbox) (`msb`) microVM per ticket. Unlike
[sbx](/addons/runtime-sbx) it needs no Docker account and no daemon. It fills the
[runtime slot](/addons/slots#runtime-where-a-run-starts); machine scope only:

```js
{
  use: '@bakers-build/addon-runtime-microsandbox',
  // A Drupal setup needs these hosts beyond what Docker and DDEV pull from.
  with: {
    msbHome: '/srv/msb',
    allowHosts: ['ftp.drupal.org', 'packages.drupal.org', 'git.drupalcode.org', 'registry.npmjs.org'],
  },
}
```

## Requirements

- Linux x64 with read-write `/dev/kvm` for the runner user. Others are refused.
- msb **0.8.7** on the runner's `PATH`; msb is beta, so other versions are refused.
- An `MSB_HOME` without group- or world-writable ancestors, else msb refuses it ("permits path
  substitution"); with umask `002` the home directory fails. Create one as root:
  `sudo install -d -o $USER -m 700 /srv/msb`.
- Docker on the host, to build the VM image.
- A workspace with run clones: [Git workspace](/addons/workspace-git#isolated-runs) or
  [herdr](/addons/herdr#isolated-runs).

Without one the runner refuses to start, naming it.

## Options

<!-- @options @bakers-build/addon-runtime-microsandbox -->

## How it works

- **Per ticket:** the first run creates the VM; later runs reuse it, and start it when it is stopped.
- **Image:** the [Docker runtime](/addons/runtime-docker)'s image for the agent plus Docker Engine,
  built on the host, no registry. Your own `image` replaces it.
- **Tools:** [kits](/addons/build/kits), such as `ddev`; without it there is no DDEV.
- **Runs:** the agent starts in a work tree on the VM's own disk, at the host's branch tip;
  uncommitted work does not carry over. It has `sudo`: the boundary is the VM, not the user.
- **Provisioning:** `provision_up` and `ddev` run inside.
- **Tunnels:** `bakers ports` shares DDEV through ports published on the host's loopback, at most
  eight at once per VM.
- **Commits:** kept in the host's Git directory, with the host's Git `user.name` and `user.email`.
- **Holds:** a failed setup holds the ticket 5 minutes with msb's error; so does a VM made for
  another agent, other mounts, hosts, secrets or kits, naming the `msb rm` that lets the next run
  recreate it.
- **Removal:** with the ticket, after `after_done`; an hourly sweep takes what was missed.

## More

- [Network and credentials](/addons/runtime-microsandbox/network): reachable hosts; which secrets
  stay on the host.
- [Warm start](/addons/runtime-microsandbox/warm): new VMs from a snapshot of a provisioned one.
- [In Coder](/addons/runtime-microsandbox/coder).

## Limits

- A process a command tool leaves in the background ends with that command; containers stay.
- After a runner restart, the model credential is a dummy until the ticket's next run.
- `maxSandboxes` counts microsandbox VMs only; sbx sandboxes on the same host need their own share
  of its memory.
- The preview ports are fixed when the VM is created.

Unverified: agents other than Claude. Not measured, hence refused: macOS.
