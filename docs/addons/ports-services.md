# Shared processes

**Decides which processes of a ticket's worktree [Ports](/addons/ports) may share, such as a docs or app dev server.**

Services of a runtime addon need nothing here; a [claimer](/addons/ports#options) claims them.

## Enable it

Start the intended server in the ticket worktree. Add `services` alongside the configured transport in the `with` of the `@bakers-build/addon-ports` entry, in the project's `.bakers/project.config.js` or in `~/.bakers/machine.config.js`:

```js
addons: [
  {
    use: '@bakers-build/addon-ports',
    with: { services: [{ key: 'docs', match: 'vitepress' }] },
  },
],
```

## Options

| Option | Meaning |
|---|---|
| `services[].key` | The service key: lowercase letters, digits and internal `-`; start and end with a letter or digit. |
| `services[].match` | Text the process's command line contains, compared without case. An argument with a line break, such as an agent's prompt, does not count. The port is read from the running process. |
| `all_node` | `true` also shares every other Node application as `node-<port>`. Off by default. |

Storybook is a built-in entry (`key: 'storybook'`, `match: 'storybook'`, plus a static build found by its `index.json`); your own `storybook` entry replaces it. Several matches get `<key>`, then `<key>-<port>`.

With the entry in both files, the machine wins (deprecated: it warns at every load): `services` merge per key, `transport`, `claimers` and `all_node` come whole from the machine when it sets them. A project `all_node: true` applies to everyone in the repository unless their machine sets `all_node: false`.

## Check it works

```sh
bakers ports list          # docs  process  http://127.0.0.1:5173
bakers ports up docs
bakers config check --scope project --online
```

A malformed setting is never ignored: `bakers ports` names the file and the key, and `bakers config check` reports it against the addon's options schema.

## Good to know

- A Node inspector port is not shared: 9229, one named by an `--inspect…` flag, or one answering as an inspector. A public one runs anyone's code on your machine.
- `all_node` skips a process that does not speak HTTP. A `services` entry claims it: match only dev servers you mean. Without `node` where the worktree runs, or a result within 2 seconds, the process stays unclaimed, as `list` says.
- Order: `services`, then the `claimers` in listed order, then `all_node`; each claims only what is left. A claimer's keys never change; a process entry reusing one becomes `<key>-<port>`.
- Ports looks where the worktree runs: in its VM, else on the host. It misses services in a [Docker run in allowlist mode](/addons/runtime-docker#allowlist-mode), which has its own network. sbx cannot reach one bound to `127.0.0.1`.
- A runtime's own services, such as DDEV's, need the addon's claimer package in `claimers`.

::: tip Ask your AI
"Share my worktree's dev server with a ports `services` entry, then run `bakers ports list`."
:::

Package source in a checkout: `bakers-cli/addons/ports`.
