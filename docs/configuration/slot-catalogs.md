# Slot catalogs

A slot catalog names several configurations of one slot by alias and picks one per run. It lives in the [machine file](/configuration/machine); the project may only restrict it.

`agent` and `runtime` are catalogs; `workspace` and `executor` hold exactly one entry (the executor keeps per-branch state), so more than one is refused with a message and a single-plugin config loads unchanged as the default entry.

```js
runtime: {
  catalog: [
    { alias: 'sandbox', use: '@bakers-build/addon-runtime-bwrap' },
    { alias: 'box', use: '@bakers-build/addon-runtime-docker', with: { image: 'node:22' } },
  ],
  routes: { default: { '*': 'sandbox', review: 'box' } },
  allow_unsandboxed: false,
},
```

The runtime catalog holds the built-in `system` entry (the host, a reserved alias that does not isolate), the runtime a top-level addon supplies (the **preset**, under its id) and your `catalog` entries; an alias equal to the preset id replaces it. A machine with no runtime runs on `system`, which the run note records.

## Which entry runs a ticket

The first match wins, for `runtime` and for `agent` through its [own chain](/agents/agent-policy-reference#which-agent-runs-a-state):

1. A permitted ticket label `runtime:<alias>` (or `runtime:<route>`), also with `@<state>` ([labels](/skills-and-workflows/decide-when-people-approve#runtime-labels)).
2. The route for the ticket's state, `routes.default[<state>]`.
3. `routes.default['*']`.
4. The project's `runtime.default`.
5. The addon preset.
6. The built-in `system`.

A machine `select(candidates, ticket) => alias` replaces this order. An alias it returns that is not a candidate, or a throw, fails the run with the reason; there is no fallback. An unknown `runtime:` label alias fails the run too. `agents.select` does the same for agents, and replaces the deprecated project `select_agent`.

```js
runtime: {
  catalog: [{ alias: 'sandbox', use: '@bakers-build/addon-runtime-bwrap' }],
  select: (candidates, ticket) => (ticket.labels.includes('risky') ? 'sandbox' : 'system'),
},
```

## Which entry runs a thread

A [thread](/get-started/daily-work/talk-in-a-thread) follows only its own labels: `agent:<alias>` and `runtime:<alias>`, or a named route with an entry for `*`. Without them it takes the default agent, and the host whatever the default runtime is. The project's `runtime.default`, routes for a state and `select` do not apply. An alias or route that does not exist, `@<state>` or a second label of the same slot ends the thread with a `reason`; nothing is replaced. So does a runtime that isolates when the thread has its [own worktree](/get-started/daily-work/give-a-thread-a-worktree), because the sandbox is deleted at the end.

### A thread's sandbox

With a runtime that isolates ([Bubblewrap](/addons/runtime-bwrap), [Docker](/addons/runtime-docker), [microsandbox](/addons/runtime-microsandbox), [sbx](/addons/runtime-sbx)) the agent works in a clone of the checkout's current commit under `~/.cache/bakers/threads/`:

- It has the agent's login and the bakers.build tools, but no uncommitted or ignored files and no ticket data.
- Changes there, commits too, are lost: ending the thread removes the sandbox and the clone. The checkout and the sandboxes of tickets stay as they are.
- microsandbox and sbx take the agent's login from the runner's environment, as for tickets; Docker needs that for [some agents](/addons/runtime-docker#before-the-first-run). A microsandbox or sbx sandbox uses memory beside those of the machine's tickets.
- A repository with submodules cannot be cloned this way; the thread ends with that reason.

## Unsandboxed runs

A label may put a run on an entry that does not isolate (`system`) only when `runtime.allow_unsandboxed` is `true` on the machine. Otherwise the label is ignored, the order continues and the runner logs a warning naming the ticket and alias. The server decides who may add the label ([protected namespaces](/skills-and-workflows/decide-when-people-approve#protected-label-namespaces)); this flag is the machine's own lock. It also keeps `yolo` in [threads](/get-started/daily-work/talk-in-a-thread) that run on the host.

Each run appends a run note with the agent and runtime alias, the reason (`label`, `function`, `route`, `default-route`, `project`, `preset`, `fallback`) and the runner's owner. A run that a label put on a runtime that does not isolate also posts a ticket comment saying so; a host default posts none. Clone mode follows the run's runtime, so a catalog may mix isolating and host entries; the git and herdr workspaces switch between a run clone and a worktree at the same path per run. [Rewritten commits](/provision/security/shared-settings) go to a backup branch. Uncommitted work never blocks the switch. A worktree that becomes a clone keeps it. A clone that becomes a worktree copies it, with a `status.txt` of every path, to `<run Git dir>.set-aside/<time>/` in the runner cache (`~/.cache/bakers/run-git/`), and the runner logs that location; nothing prunes it. When the copy fails, the ticket is held and the run error names the workspace and its files.

## Slot keys

Some options belong to the slot, not to one addon. The machine's `agents` and `runtime` blocks set them for every addon of that slot that reads the key. The project's blocks of the same name may change a key only where the machine lists it in that slot's `allow`.

| Slot | Block | Keys | Read by |
|---|---|---|---|
| agent | `agents` | `args`, `model`, `effort`, `permissions`, `sandbox`, `config`, `env_deny` | every agent harness that ships an options schema declaring the key; a harness without one gets every agent key |
| runtime | `runtime` | `image`, `shared`, `prompt`, `network` | `image`: [Docker](/addons/runtime-docker), [microsandbox](/addons/runtime-microsandbox) and [sbx](/addons/runtime-sbx). `shared`: Docker, [Bubblewrap](/addons/runtime-bwrap), [microsandbox](/addons/runtime-microsandbox) and [sbx](/addons/runtime-sbx). `prompt`: the host and those four. `network`: Docker, microsandbox and sbx |

```js
// ~/.bakers/machine.config.js
addons: ['@bakers-build/addon-runtime-docker', '@bakers-build/addon-claude'],
runtime: { image: 'ghcr.io/acme/base:1', allow: ['image', 'shared'] },
agents: { permissions: 'sandbox', allow: ['effort'] },

// .bakers/project.config.js
runtime: { image: 'ghcr.io/acme/php:8.3', shared: true },
agents: { effort: 'high' },
```

Here the project's image runs, without the project listing the Docker addon. The project's `effort` applies to every agent. The machine's `permissions` stays, because `agents.allow` does not list it.

### Network

`network: { allow, ignore }` lists hosts, exact or `*.suffix`. `allow` opens them to every run of a runtime that reads the key: [Docker](/addons/runtime-docker#allowlist-mode) in allowlist mode, [microsandbox](/addons/runtime-microsandbox) and [sbx](/addons/runtime-sbx). Unlike other lists, the machine's and the project's lists are **unioned**: a project adds hosts and never removes the machine's, such as a local mirror. A project's `network` applies only where the machine's `runtime.allow` lists `network`; the runner then warns at start that the project opens these hosts on every machine that runs it.

A blocked host outside `ignore` never fails the run; only the command that needed it fails. After a runner restart, runs that were already going are no longer checked. The runner log warns once per host and run, with the fix:

```text
Network access to `getcomposer.org` blocked. Add it to `.bakers/project.config.js` under `runtime.network.allow` (or `runtime.network.ignore` if it is not needed), commit, and restart the runner.
```

Docker reads refusals from its proxy's log. sbx reads them from `sbx policy log --json` and counts only hosts blocked since the run started; its JSON fields are undocumented, so this is unverified on a live sbx. microsandbox reports no refused hosts, so `ignore` has no effect there. Docker's former `with.network` and `with.allow` are now `with.egress` and `network.allow`; the old keys fail to load.

Put harmless denials in `ignore`, such as DDEV's internet check `one.one.one.one`; they stay blocked, without a warning. The runner reads both lists at start only.

```js
// ~/.bakers/machine.config.js
runtime: { network: { allow: ['mirror.example.lan'] }, allow: ['network'] },
// .bakers/project.config.js
runtime: { network: { allow: ['getcomposer.org'], ignore: ['one.one.one.one'] } },
```

Each addon instance (an `addons[]` entry, an `agents.catalog` or `runtime.catalog` entry) gets, weakest first:

1. the addon's own defaults;
2. the machine's slot keys;
3. the entry's own `with`;
4. the project's slot keys listed in the machine's `allow`.

Plain objects such as `sandbox` merge key by key; lists and strings replace. Without `allow` a project changes nothing. A project value the machine does not allow keeps the machine value (or the default) and prints one warning at every load. It is a warning, not an error, because one project file serves many machines. Slot blocks only configure: they load no addon and create no alias. An unknown key, in either file or in `allow`, fails to load.

Options that reach the host, such as Docker `mounts`, `network` and `allow`, or Bubblewrap `readPaths`, are not slot keys. They stay in the machine's `with` on the `addons[]` or catalog entry. Listing `config`, `env_deny`, `permissions` or `sandbox` in `agents.allow` lets anyone who can push to the repository loosen the agent sandbox on this machine.

`bakers runner check` prints each key with its value, its source (`machine`, `project` or `default`) and the addons that read it, plus each rejected project value:

```text
runtime.image = "ghcr.io/acme/php:8.3" (project) — read by @bakers-build/addon-runtime-docker
rejected: project agents.permissions = "yolo" (not in agents.allow)
```

### Runtime prompt {#runtime-prompt}

After the instructions, every run's prompt carries its runtime's rules: what a run may do there beyond the ticket's step. The host adds `Not isolated: touch no file outside the worktree. Install only the project's own dependencies, inside the worktree or its containers.` The isolating runtimes add nothing, so a run may install software inside them. `runtime.prompt` replaces the text for every runtime that reads it, a catalog entry's `with.prompt` for that entry alone, and `''` removes it. A project may set it only where the machine lists `prompt` in `runtime.allow`, because it can loosen the host's rule.

```js
// ~/.bakers/machine.config.js
runtime: { prompt: 'Not isolated: ask before installing anything.' },
```
