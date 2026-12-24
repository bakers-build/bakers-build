# microsandbox runtime

**Experimental**, unreleased. Review
[limits](/agents/isolation-models#experimental-runtimes-known-limits). The
[recommended sandbox](/provision/security/execution#choose-a-sandbox).

`@bakers-build/addon-runtime-microsandbox` runs a ticket's agent, worktree and DDEV in one
[microsandbox](https://github.com/superradcompany/microsandbox) (`msb`) microVM per ticket. Unlike
[sbx](/addons/runtime-sbx) it needs no Docker account or daemon. It fills the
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
- msb **0.8.7** on the runner's `PATH`; others are refused, as msb is beta.
- An `MSB_HOME` without group- or world-writable ancestors, else msb refuses it ("permits path
  substitution"); with umask `002` the home directory fails. Create one as root:
  `sudo install -d -o $USER -m 700 /srv/msb`.
- Docker on the host, to build the VM image.
- A workspace with run clones: [Git workspace](/addons/workspace-git#isolated-runs) or
  [herdr](/addons/herdr#isolated-runs).

Without one the runner refuses to start.

## Options

<!-- @options @bakers-build/addon-runtime-microsandbox -->

## How it works

- **Per ticket:** the first run creates the VM; later runs reuse it.
- **Replacement:** a crash, first kits, or changed mounts (a bakers update), hosts or secrets
  replace an unused VM once its new image is built, losing its database, ignored files and
  uncommitted work.
- **Image:** the [Docker runtime](/addons/runtime-docker)'s image for the agent plus Docker Engine,
  built on the host. Your own `image` replaces it.
- **Tools:** [kits](/addons/build/kits), such as `ddev`; DDEV needs it.
- **Runs:** the agent starts in a work tree on the VM's own disk, at the host's branch tip;
  uncommitted work does not carry over. It has `sudo`: the boundary is the VM, not the user.
- **Provisioning:** `provision_up` and `ddev` run inside.
- **Tunnels:** `bakers ports` shares DDEV through host loopback ports, at most eight per VM.
- **Commits:** kept in the host's Git directory, under its `user.name` and `user.email`.
- **Holds:** a failed setup holds 5 minutes with msb's error; a VM in use, until free;
  one for another agent or changed kits (list, version, argument), until removed: a ticket
  comment names the command.
- **Memory:** the machine's `max_parallel` is the number of tickets it takes on, each with one VM that
  keeps running between runs. The runner warns when they may need more RAM than the host has
  beside 8 GiB for itself. [How to choose it](/addons/runtime-sbx/memory).
- **Freeze:** stops the ticket's VM and keeps its disk; the next run after unfreezing starts it.
- **Removal:** with the ticket, after `after_done`; an hourly sweep takes leftovers.

## More

- [Network and credentials](/addons/runtime-microsandbox/network): reachable hosts; which secrets
  stay on the host.
- [Warm start](/addons/runtime-microsandbox/warm): new VMs from a snapshot of a provisioned one.
- [In Coder](/addons/runtime-microsandbox/coder).

## Limits

- A process a command tool leaves in the background ends with that command; containers stay.
- After a runner restart, the model credential is a dummy until the ticket's next run.
- `maxSandboxes` has no effect any more; a machine file that sets it loads with a warning.
- The preview ports are fixed when the VM is created. After a replacement, run `provision_up`, then
  `ports_up`.

Unverified: agents other than Claude.
