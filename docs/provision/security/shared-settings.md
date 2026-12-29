---
title: Configure agent permissions
description: Set the permissions mode, read-denied paths, writable paths and trusted commands once for every agent, in the machine config and in the committed project config, and how those layers combine with each harness entry.
---

# Configure agent permissions

<span id="shared-run-security"></span>

**Deprecated** (warns): prefer the [slot keys](/configuration/slot-catalogs#slot-keys) `agents.permissions` and `agents.sandbox`, which a project changes only through `agents.allow`. The top-level `permissions` block sets [agent permissions](/provision/security/execution); it selects no [isolation](/agents/isolation-models). It may appear in `~/.bakers/machine.config.js` and the project's `.bakers/project.config.js` (or variant):

```js
permissions: {
  mode: 'sandbox',                 // sandbox | system | bypass mode
  sandbox: {
    deny_read: ['$inherit', '~/.aws'],
    allow_write: ['$inherit', '~/.designbook'],
    trusted_commands: [],
  },
},
```

**One rule for every layer.** The layers, from bottom to top, are: harness default, project, machine, then the harness entry's `with`. A layer that sets a key replaces the value below it. The list element `'$inherit'` inserts the value of the layer below at that position; duplicates are dropped. `mode` replaces, with no placeholder; an entry's `permissions` replaces both shared modes. The former key `security` fails loading with `security was renamed: use permissions`.

- Add one command without restating the layer below: `trusted_commands: ['$inherit', 'docker']`, on any layer. No harness trusts a command by default.
- Veto a project grant on your machine: `trusted_commands: []`, or a list without `'$inherit'`, in `machine.config.js`.
- A harness entry's list without `'$inherit'` replaces everything below it, so existing entries behave as before.

Only `mode` and those three lists can be shared; `network`, `mcp_servers`, `config` and `env_deny` stay per entry, and any other key fails loading with the file named. The shared `mode` takes `sandbox`, `system` or the [bypass mode](/provision/security/execution#modes); `custom` needs a harness entry's `config`.

Shared lists apply only while an agent's effective mode is `sandbox`. A shared value a harness cannot express is skipped with the warning `<harness>: <layer> permissions.sandbox.<key> is not applied` (see the table).

## Harness support

| Harness | Shared mode | Shared `allow_write` | Shared `deny_read` / `trusted_commands` | Direct-entry restrictions |
|---|---|---|---|---|
| Claude | Applied; entry overrides | Applied in sandbox mode | Applied in sandbox mode | `sandbox` object requires sandbox mode; `custom` requires `config` |
| Codex | Applied; entry overrides | Applied in sandbox mode | `trusted_commands` applied; `deny_read` skipped with a warning | Nonempty `deny_read` rejected; network is empty/off or nonempty/all hosts |
| Grok | Applied; entry overrides | Applied in sandbox mode through managed profiles | Skipped with a warning | Nonempty read-deny/trusted-command lists, restricted network, selective MCP grants and `custom` rejected |
| OpenCode | Ignored; entry defaults to `system` | Ignored | Ignored | `sandbox` and `custom` rejected |
| Pi | Ignored; entry defaults to `system` | Ignored | Ignored | `sandbox` and the bypass mode rejected; `custom` accepts explicit extensions |
| Kimi | No permissions integration | Not applied | Not applied | No Bakers sandbox policy |

Full mode and option details remain in [Run security](/provision/security/execution#modes).

`bakers agents` prints each alias's effective `permissions`: the `mode` and its source, every list entry with its source (`default`, `project`, `machine`, `agent`), the `removed` defaults and the shared keys `not_applied` with the reason.

**Risk.** Without any `mode`, runs use `system`. A committed project config that loosens the sandbox (a `mode` other than `sandbox`, an `allow_write` or `trusted_commands` entry, a `deny_read` without `'$inherit'`) gives **anyone who can push to the repository** more rights on every machine that runs the project and does not replace that key. With [the bypass mode](/provision/security/execution#modes) that is everything the run's environment allows. Each such loosening prints a warning whenever the runner loads, including at `bakers runner start`, naming the file and the grant. Replace the key in `machine.config.js` to refuse it. See [Risk of loosening](/provision/security/execution#risk-of-loosening).

## No global tools

When no layer sets `mode`, runs use `system`. A `sandbox` run trusts no command by default: no harness exempts `bakers`, `git` or any other command from its sandbox. Whatever a run needs beyond its worktree comes through tools the runner serves for an addon, such as `provision_up`, `provision_exec` and `ports_up`. Configure [Forge](/addons/forge) and its backend for repository delivery through runner tools; sandbox mode does not enable them automatically.

Without Forge, shell-based delivery needs an explicitly supported permission path for the selected harness. Where supported, trusted commands run with your full rights; do not add broad command exemptions merely to work around missing Forge configuration. Keep the Forge credentials with the runner.

## Verify

From a connected project checkout, run `bakers agents` and inspect each alias's effective mode, sources and `not_applied` entries. Run `bakers runner check` for sandbox prerequisites on the host. With a runtime other than Docker configured, check and startup warn that its environment is not checked. A successful host check does not establish that the sandbox can start inside a container. These checks do not prove that an addon tool or application container has the same limits as the agent.

Runtime selection preserves these settings. Rules apply inside the runtime filesystem: `~` names
the private run home, and `allow_write` does not mount an otherwise hidden host path. Native sandbox
mode still needs its prerequisites there; unavailable sandboxes fail closed instead of switching modes.

The shipped Docker image has no `bwrap` or `socat`. Native sandbox mode needs an operator image
with those tools and working nested namespaces. The warning does not block dispatch or change
permissions; an unavailable sandbox can still cause a run to fail and consume retries.

## Host-executed paths

When a project enables a host runtime ([Docker](/addons/runtime-docker) or
[Bubblewrap](/addons/runtime-bwrap)), one principle holds: on the host, only code
from locked paths runs; everything else runs in a container. An [sbx](/addons/runtime-sbx),
[microsandbox](/addons/runtime-microsandbox) or `system`-only project has no entry-point rule
([rules, examples and risks](/provision/add-lifecycle-hooks#when-the-protection-applies)).

Locked paths are set per runtime alias, in `.bakers/project.config.js` alone:

```js
runtime: { docker: { locked: ['.ddev', '.github'] }, sbx: { locked: ['.github'] } },
```

Paths are relative to the worktree; a host runtime's run also locks `.bakers`. A listed path must
exist; otherwise dispatch fails. Symlinks and hardlinked files inside a locked tree also fail
dispatch. No machine-level key or addon default exists. bakers.build mounts a runtime's list
read-only in that runtime's runs only.

In a project with a host runtime every hook and provision command must begin with a script in
`.bakers` or a path every host runtime locks
([entry-point rule](/provision/add-lifecycle-hooks#protect-host-executed-files)); otherwise the
config fails to load. The forge checks no locked path: `forge_update_branch` merges in place and
`forge_push` accepts the commit. The removed `runtime.read_only` alias fails the config load.

### DDEV tool protection

Your project's own containers must protect the same paths: bakers.build does not propagate
the `locked` lists into them. This repository uses ordinary DDEV Compose configuration in
`.ddev/docker-compose.protection.yaml`. It mounts `.bakers`, `.github`, `.ddev` and the host's
`.git` stub read-only into the web container, where Git answers nothing. Mount whole directories: protecting only one
file leaves a writable ancestor that can be renamed and replaced. Apply Compose changes by
recreating the containers.

Host-side DDEV and provisioning can still write generated, ignored files there, such as
`.ddev/config.worktree.yaml` and DDEV's `.ddev/.gitignore`.

## Isolated Git delivery

At every isolated run start, the [Git workspace](/addons/workspace-git#isolated-runs) or
[herdr](/addons/herdr) creates a fresh **run clone** of the ticket branch at the stable worktree
path. Its Git directory lives in the runner's cache, at
`$XDG_CACHE_HOME/bakers/run-git/<hash>.git`, and is mounted as `.git` only
inside the run. The host's `.git` is a stub rewritten per run, without
objects; under [herdr](/addons/herdr#isolated-runs) a linked worktree of the parent, its hooks and
Git drivers off. The run never sees the parent repository.

The clone carries the ticket's target branch as `origin/<target>`; nothing is merged. Tracked files
are reset; untracked files and ignored files such as `node_modules` and `vendor` are kept.
Uncommitted tracked changes return as `stash@{0}` on the previous run's tip, with a patch in the runner cache, which also keeps any untracked file the branch now tracks; the prompt names the stash.
A host-runtime worktree becomes a clone with its uncommitted work; a clone that becomes a
worktree sets it aside ([slot catalogs](/configuration/slot-catalogs#unsandboxed-runs)).

At run end, and inside `forge_push`, the host transfers the run's commits to the ticket branch in
the parent repository:

- objects are copied without following links and checked with `git fsck`;
- the commit must descend from the tip the run last synced, and the branch moves only if it still
  has that tip;
- submodules are refused, and the run's Git config and hooks never execute on the host.

`forge_fetch` fetches into the parent repository and refreshes the run's `origin/*` refs.
`forge_push` transfers, then pushes. It also delivers the ticket's `<branch_name>-<suffix>` branches:
their commits pass the same object checks and go to the remote, and no branch in the parent moves.
Run end transfers only the ticket branch.

Rewritten commits need `forge_push` with `force_with_lease: true`; the other checks still apply. For
the ticket branch it refuses remote commits the run lacks and a moved branch; a failed push changes
nothing.

On a switch to a non-isolating runtime, rewritten commits go to
`backup/<identifier>-run`, named in the log; the ticket branch stays.

With the runtime option `shared: true`, the clone borrows the parent's objects and the parent's
`objects` directory is mounted read-only in the run. While a run is open, do not prune the parent
repository or run `git repack -d` or `git gc --prune` there: the clone can lose objects it needs.

Measured on ext4 with 16 CPUs and 5918 tracked files, three runs each: an independent clone took
1.81 s without an existing copy and 0.90 s with one, using 140 MB; `shared` took 0.45 s and 114 MB;
a linked worktree took 0.43 s and 113 MB. Startup is not equivalent to a worktree's.

**Residual risks.** The DDEV web container is as untrusted as the run, and all DDEV projects share
the `ddev-global-cache` volume. bakers.build checks only the entry point of a host command: not
what that script calls, and of a chain (`a.sh; b`) only its first command. The host runtime, in any permission mode including `sandbox`, has none of
this protection: it keeps linked worktrees and host installs. Reasoning: the decision record
`docs/decisions/run-isolation.md`.
