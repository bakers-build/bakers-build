---
title: Addon options
description: Set the options of an active addon from the machine or the project config, for a whole slot, one addon or one alias, and see which value wins and why.
---

# Addon options

Set an addon's options without listing the addon again. The `options` block works the same in `~/.bakers/machine.config.js` and in `.bakers/project.config.js` (or a variant): a project can, for example, choose the image of the Docker runtime the machine owns. The machine still wins every key it sets.

## The block

```js
options: {
  slots: { agent: { permissions: 'sandbox' }, runtime: { shared: true } },
  addons: { '@bakers-build/addon-runtime-docker': { image: 'ghcr.io/acme/php:8.3' } },
  aliases: { 'runtime:docker': { mounts: ['$inherit', '/srv/composer-cache'] } },
},
```

| Level | Key | Takes |
|---|---|---|
| Slot | `slots.agent`, `slots.runtime` | The slot's shared keys: the [harness options](/agents/agent-policy-reference#harnesses) for `agent`, `shared` for `runtime`. A key reaches every addon of the slot whose options schema has it. |
| Addon | `addons['<package>']` | That addon's options, as in its `with`. |
| Alias | `aliases['<slot>:<alias>']` | The options of one alias of an agent or runtime addon, as in the `runtime:<alias>` ticket label. |

`executor` and `workspace` have no slot keys yet; `slots.executor` fails as an unknown key.

The block configures only. It loads no addon and creates no alias: list the addon in `addons[]`, or the runtime in the machine's [runtime catalog](/configuration/slot-catalogs), first.

## Which value wins

Every addon instance reads eight levels, weakest first:

1. the defaults of the addon's options schema;
2. the values an alias ships, such as Claude's `model: 'opus'`;
3. project slot;
4. project addon;
5. project alias;
6. machine slot;
7. machine addon;
8. machine alias.

The machine file beats the project file; within one file the alias beats the addon, which beats the slot. Levels merge key by key:

- A key a stronger level sets wins. A key it omits keeps the weaker value, so a project may set what the machine leaves open.
- Objects merge per key (`permissions.sandbox`), except one carrying `use`, such as a ports `transport` or a forge `backend`: it replaces the weaker one whole.
- A list replaces the weaker list, unless it contains `'$inherit'`, which inserts the weaker list there; duplicates are dropped. With nothing below, `'$inherit'` stays for the addon's own default (a harness's sandbox defaults).
- A list of objects with a `key`, such as ports `services`, merges by key, stronger entries first.

Machine level 7 beating project level 5: with the block above in the project and `addons: { '@bakers-build/addon-runtime-docker': { image: 'ghcr.io/acme/base:1' } }` in the machine, runs use `ghcr.io/acme/base:1`, mount `/srv/composer-cache` and share clones.

## The other notations

They keep working and take a level:

| Notation | Level |
|---|---|
| A `permissions` block (`mode`, `sandbox`) | That file's agent slot: `mode` is `permissions`. |
| `with` of an agent or runtime entry in `addons[]` | That file's alias level, for every alias the entry publishes. |
| `with` of any other entry in `addons[]` | That file's addon level. An addon in both files merges its two `with` key by key. |
| `agents.catalog[].with`, `runtime.catalog[].with` | Machine alias level; a catalog entry replaces a same-named alias whole and does not inherit the `addons[]` entry's `with`. |

Agent permissions keep their own rules on top: from the project and the machine slot only `permissions` (`sandbox`, `system` or the bypass mode) and the `deny_read`, `allow_write` and `trusted_commands` lists are shared, apply only in `sandbox` mode and are skipped with a warning where a harness cannot express them; `network`, `mcp_servers`, `config` and `env_deny` are machine only: a project value fails loading. See [Configure agent permissions](/provision/security/shared-settings).

A `model` at slot or addon level replaces Claude's four aliases with one custom candidate, as `with.model` does; set a model per alias with `aliases['agent:<alias>']`.

## Errors

- A key the target's schema does not allow fails loading in either file, `'$inherit'` aside. An addon without an options schema takes no options here.
- A project block naming an addon that is not active, or an alias that is not present, is skipped with a warning. In the machine file it fails loading.
- `bakers config check` checks `slots` and `addons` without running the file; aliases are checked when the conductor loads.

## Check

```sh
bakers conductor check
```

It prints each addon instance's options, every value with its level, and the project values a machine level overrode:

```text
options @bakers-build/addon-runtime-docker (runtime:docker):
  image = "ghcr.io/acme/base:1" (machine addon)
  mounts = ["/srv/composer-cache"] (project alias)
  shared = true (project slot)
  lost: image = "ghcr.io/acme/php:8.3" (project addon), machine addon wins
```

**Risk.** A key the machine leaves unset is the repository's to choose: whoever may push to the project can, for example, mount host paths through Docker `mounts`. Set the key in `machine.config.js` to refuse it, and read the levels in the check output.
