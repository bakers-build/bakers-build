---
title: Project configuration
description: The committed .bakers/project.config.js - project identity, engine slots, served states, scheduling, hooks, permissions, and named variants.
---

# Project

`.bakers/project.config.js` is the committed file that names a bakers.build project and wires the engine that works its tickets: the executor and the worktree.

It holds no credentials and no agent policy. The server and sign-in come from the [connection](/configuration/connection): a connection that names no `server` is served by `@bakers-build/addon-remote-drupal`. Host identity and agents come from the [machine](/configuration/machine). `bakers config init --scope project --project <name>` writes the file; `bakers config check --scope project` validates it offline by reading addon presets.

## The generated file

```js
// @bakers-schema-version 1
/** @type {import('@bakers-build/core').ProjectConfig} */
export default {
  schema_version: 1,
  project: { name: 'demo', workspace: 'Engineering' },
  capture_logs: true,
  addons: ['@bakers-build/addon-herdr'],
};
```

For secrets, see [`env()`](/configuration/env-files#values-in-config-files).

herdr's preset fills the executor and the worktree. The generator also writes a `hooks` block when you answered its questions. `--server`, `--executor` and `--worktree` write an explicit choice instead of the defaults ([Runner slots](/addons/slots)).

The file carries no identity and is identical for everyone. bakers derives the runner id `<machine_id>-<project>-<variant>` at runtime from the [machine file](/configuration/machine)'s `machine_id`, `project.name` and the variant (`conductor` for `project.config.js`, `review` for `project.review.config.js`); it is never written to a config, and `bakers runner ls` prints it as the last column, after the `autostart` flag. A new runner is named `<machine label> · <project>`, plus `/<variant>` for a variant other than `conductor`; rename it on its **Settings** tab. When this machine, project and variant already have a runner under an older id, the first `bakers runner start` offers to take it over ([bakers runner](/cli/runner)).

## Fields

| Field | Meaning and default |
|---|---|
| `schema_version` | `1`, written by `bakers config init`. |
| `project` | Required object `{ name, workspace? }`, written literally: the loader reads it without running the file, so no variables or spreads. |
| `project.name` | Required project name. `BAKERS_PROJECT` overrides it for one process. |
| `project.workspace` | Workspace name. Required only when the project name exists in more than one workspace; the error names the candidates. |
| `server` | Optional engine slot that talks to the control plane: `{ use, export?, with? }`, or a constructed plugin with `kind: 'server'`. It and a server addon in `addons` win over the connection's `server`; without either, the connection's server is used, by default `@bakers-build/addon-remote-drupal`. |
| `executor` | Engine slot that runs agent sessions, same shape. A machine `executor` overrides it. |
| `worktree` | Engine slot that creates ticket worktrees, same shape. |
| `server.use`, `server.export`, `server.with`, `executor.use`, `executor.export`, `executor.with`, `worktree.use`, `worktree.export`, `worktree.with` | A slot's package, its named factory and the factory's options; see [Slot descriptors](#slot-descriptors). |
| `addons` | Packages that contribute slots and tools: a name, or `{ use, alias?, with? }`. A direct slot beats an addon; otherwise the last contributor wins with a warning. `with` is checked against the addon's options schema. Agent harnesses belong in the machine file. |
| `addons[].use`, `addons[].alias`, `addons[].with`, `addons[].priority` | An entry's package name, its alias, its options (`with`) and an optional `priority` function. |
| `states` | Optional array of non-empty state strings; omitted or empty seeds all claimable states on first registration. Later edits belong on the runner **Settings** tab or API; changing this file does not update an existing registration. |
| `prompt` | Agent prompt template with `{identifier}`, `{state}`, `{run_uuid}` and `{ticket_uuid}`. The default runs only the current state through `WORKFLOW.md`; the runtime appends [its rules](/configuration/slot-catalogs#runtime-prompt). Keep a custom prompt short and on one line. |
| `poll_interval_ms` | Positive integer, default `5000`. |
| `lease_seconds` | Positive integer requested run lease, default `300`; the server caps it at 3600. It is an ownership duration, not a task timeout. |
| `restart_on_change` | Boolean, default `true`: a running runner restarts itself when a config file, the [secrets file](/configuration/machine#secrets-file) or the installed CLI version changes. Needs Node.js 22.15 or later. |
| `capture_logs` | Boolean, default `true`. Transcripts upload only where the server's [run-log storage policy](/self-hosting/server#run-log-storage) allows it; `false` keeps this runner's transcripts local even then. Metrics are unaffected. |
| `hooks` | Optional command object. [Lifecycle hooks](/configuration/project/hooks) owns its keys, timing, environment, failure behavior and on-demand `provision_up` profiles. |
| `hooks.after_create`, `hooks.before_run`, `hooks.after_run`, `hooks.after_done`, `hooks.on_freeze`, `hooks.on_resume`, `hooks.provision_up`, `hooks.provision_exec`, `hooks.links` | The lifecycle hooks, on-demand commands and [project links](/configuration/project/links). |
| `code_areas` | [Code areas](/configuration/project/code-areas). |
| `test_accounts` | [Test accounts](/configuration/project/test-accounts). |
| `marketplaces` | Optional array of agent plugin marketplaces every run installs: `{ url, ref, plugins }`. See [Agent plugins](#agent-plugins). |
| `marketplaces[].url`, `marketplaces[].ref`, `marketplaces[].plugins` | The marketplace's Git URL, the ref to check out and the plugins to install from it. |
| `runtime.enabled`, `runtime.default` | Restrict only: allowed machine runtime aliases, and the default. A project `select` is refused. See [Slot catalogs](/configuration/slot-catalogs). |
| `runtime`, `runtime.<alias>.locked`, `runtime.read_only` | Worktree paths that runtime's runs see read-only, such as `docker: { locked: ['.ddev'] }`; a host runtime adds `.bakers`. See [Host-executed paths](/provision/security/shared-settings#host-executed-paths). The removed `runtime.read_only` fails the config load. |
| `runtime.image`, `runtime.shared`, `runtime.prompt`, `runtime.network`, `runtime.network.allow`, `runtime.network.ignore`, `agents`, `agents.args`, `agents.model`, `agents.effort`, `agents.permissions`, `agents.sandbox`, `agents.sandbox.trusted_commands`, `agents.sandbox.deny_read`, `agents.sandbox.allow_write`, `agents.sandbox.network`, `agents.sandbox.mcp_servers`, `agents.config`, `agents.env_deny` | [Slot keys](/configuration/slot-catalogs#slot-keys); each applies only where the machine's `allow` lists it. |
| `runtime.kits` | [Kits](/addons/build/kits). |
| `runtime.<alias>.warm` | The [warm template](/addons/runtime-sbx/warm). |
| `permissions` | Deprecated (warns); use `agents.permissions`. Run permissions for every agent of every machine that runs this project. The machine's own block and a harness entry replace it key by key; `'$inherit'` keeps the layer below. A block that loosens the sandbox gives anyone who can push here more rights on those machines and warns at every load. See [Shared run security](/provision/security/shared-settings). |
| `permissions.mode` | `sandbox`, `system` or `yolo`. |
| `permissions.sandbox`, `permissions.sandbox.deny_read`, `permissions.sandbox.allow_write`, `permissions.sandbox.trusted_commands` | The `sandbox` block and its lists. |
| `select_agent` | Deprecated, warns at load. Function `(candidates, ticket) => candidate` replacing the agent choice; use the machine's `agents.select`. |

Unknown keys fail.

Offline checks import addon preset modules to read their contributions, scopes and nested
addons; they make no server connection and do not evaluate your configuration file.
Keep preset imports free of side effects. An unresolved package remains opaque and
missing slots are reported as `unknown_value` until its preset can be read.

## Slot descriptors

A slot entry `{ use, export, with }` names an installed package. `use` resolves from the config directory, then the current directory, then the CLI install. `export` picks a named factory; without it the default export is used, and a package with several function exports and no default needs `export`. `with` is the factory's options. A config need not import its plugin packages.

| Package | Provides | Options |
|---|---|---|
| `@bakers-build/addon-remote-drupal` | The server for a bakers.build control plane, and the default when neither the project nor the connection names one | None; it uses the connection and engine context. |
| `@bakers-build/addon-herdr` | Executor and worktree from one `addons` entry; the same `with` goes to both | [herdr options](/addons/herdr#options) |
| `@bakers-build/addon-orca` | Executor and worktree hosted in [Orca](https://www.onorca.dev/), from one `addons` entry | [Orca options](/addons/orca#options) |
| `@bakers-build/addon-workspace-git` | A worktree only, without a terminal executor; needs a compatible executor | [Git workspace](/addons/workspace-git) |

[Runner slots](/addons/slots) explains ownership and selection.

## Agent plugins

Declare the plugins every run needs, so all machines share skills and hooks:

```js
// Fragment: add inside the exported object.
marketplaces: [
  { url: 'https://github.com/mattpocock/skills.git', ref: 'v1.3.2', plugins: ['mattpocock-skills'] },
  { url: 'https://github.com/obra/superpowers.git', ref: 'v7.0.0', plugins: ['superpowers'] },
],
```

- `url` is a remote Git URL (`https://`, `ssh://` or `git@`), never a local path or `file://`. `ref`, one per `url`, is a fixed tag or a followed branch.
- Every run start updates the plugins to the current commit of `ref`, even without a new version; an unmoved `ref` installs nothing. The host updates in place, so isolated runs, even in existing VMs, get it. Running Codex runs lose their plugin files for milliseconds, or for good if a branch returns to a lower version.
- If that fails, the run warns and uses the installed plugins; without any it fails.
- Claude in `system` or [the bypass mode](/provision/security/execution#modes) without an isolating runtime uses your own `~/.claude`: it updates the user and this project's entries, and leaves a marketplace at another ref or a disabled plugin unchanged with a warning. `home: 'individual'` ([options](/addons/claude#options)) chooses the agent home.
- Otherwise the addon uses an agent home at `~/.cache/bakers/agent-homes/<harness>/<hash>/` (`$XDG_CACHE_HOME` when set), hashed from the list. It sets `CLAUDE_CONFIG_DIR` or `CODEX_HOME`, links only the credential file (`~/.claude/.credentials.json`, `~/.codex/auth.json`; a Claude refresh stays yours), trusts the run's worktree and leaves your own home untouched. Codex starts with `--dangerously-bypass-hook-trust`: plugin hooks run unprompted. For a macOS keychain login, set `CLAUDE_CODE_OAUTH_TOKEN` or `ANTHROPIC_API_KEY` in the [secrets file](/configuration/machine#secrets-file); without a login the run start fails.
- The runner checks no skills: a missing required one stops the agent, under the `bb-workflow` stop rule.
- Each run logs one `plugins` entry: harness, alias, mode, on or off with the reason, hash, home, `built`, `reused` or `host`, marketplaces, `versions` (version and commit per plugin, `1.2.0 (d6cdb810)`), trust bypass and warnings. A failed install puts its reason in the run's error log.
- Plugins are off, and the run uses your own agent home (Claude then installs the `.claude/settings.json` plugins first), when the project declares none, the harness is neither `claude` nor `codex`, or the machine's agent entry sets `plugins: false`.
- `marketplaces` belongs to the project; in `machine.config.js` it fails loading.

## Serve fewer states or poll more slowly

```js
// Fragment: add inside the exported object.
states: ['working', 'review'],
poll_interval_ms: 10000,
```

Use real workflow state names ([Workflows and states](/skills-and-workflows/workflow-reference)). Add `qualification` when it should qualify hand-written tickets.

## Named variants

A variant is a second, complete project file `.bakers/project.<name>.config.js`, for example `project.review.config.js` with `states: ['review']`. It is not an overlay: it repeats `project` and every slot it needs. Its variant is `review`, so it registers as a separate runner. Select it with `--runner review` or `BAKERS_CONDUCTOR=review`; without a selector `project.config.js` is used, or the only file when there is just one. See [Runners](/configuration/project/runners-and-variants).

Shared values can live in a module both files import; `bakers config check` reports a value it cannot read statically as not checked. Keep `project` literal.

## Verify

```sh
bakers config check --scope project --online
bakers info
```

The online check must pass and the resolved project/workspace must match your checkout. Use [project setup](/get-started/connect-a-project) for the first connection.
