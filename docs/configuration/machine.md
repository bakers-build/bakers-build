# Machine

`machine.config.js` is the private file that identifies one execution host and owns its preview-tunnel policy, agent harnesses and agent routes. The web UI lists this account's machines at `/user/{user}/machines`; a row opens View (UUID, max parallel, current load) and, for the owner holding `update own bb_machine`, **Settings** (name, max parallel, assignment). The heartbeat creates a machine; **Delete** on Settings opens `/user/{user}/machine/{id}/delete`. The Overview lists its conductors. **Restart runs** (owner only) lists the covered tickets, all checked; **OK** cancels their runs and each gets one fresh run. `bakers ui`: `r` on a machine or conductor Overview.

## Location

| Item | Value |
|---|---|
| File | `~/.bakers/machine.config.js` |
| Relocate | `BAKERS_HOME` names the `.bakers` directory itself, not a home containing one. It moves the machine file and `connections/` together. A relative value resolves against the working directory. |
| Create | `bakers init` writes identity. Configure installed harnesses in `addons` before starting work. `bakers config init --scope machine` does the machine step alone. |
| Commit | Never. It is per user and per host. |

## Minimal example

```js
// @bakers-schema-version 1
/** @type {import('@bakers-build/core').MachineConfig} */
export default {
  schema_version: 1,
  machine_id: '0b6f3c1e-9a2d-4e57-8c41-2f7d9e5a1b30',
  label: 'alex-laptop',
  addons: ['@bakers-build/addon-codex'],
};
```

## Fields

| Field | Meaning and default |
|---|---|
| `schema_version` | `1`. The `// @bakers-schema-version 1` header and this field must agree. |
| `machine_id` | Required; this host's own key on the server. `bakers init` generates a UUID for a new machine and keeps an existing one; a UUID in any case loads lowercased. Conductor ids derive from it, so a second user with the same id is refused at `bakers conductor start`; remove `machine_id` and run `bakers init` for a fresh UUID. |
| `label` | Required display name for people, never a key. `bakers init` asks for it (default: the short hostname, used without a prompt when there is no terminal) or takes `--label`. It names the machine on the server when the machine first registers, and a machine still named after its `machine_id` on its next start; rename it there afterwards. |
| `addons` | This host's addons: a package name or `{ use, alias?, with? }`, the same shape as the project's `addons`. Agent harnesses go here as agent candidates; with none, the catalog is empty and the conductor fails to load. Any addon whose page allows the machine file may go here too, for example `@bakers-build/addon-bakers-ui-artifacts` or `@bakers-build/addon-ports`. An entry in a file its addon does not allow is not loaded. `with` is checked against the addon's options schema. See [Configure addons](/addons/configure-addons). |
| `addons[].use`, `addons[].alias`, `addons[].with`, `addons[].priority` | An entry's package name, its alias, its options (`with`) and an optional `priority` function. |
| `agents` | Object, [below](#agents); not an array. |
| `agents.catalog` | Extra aliases `{ harness, alias?, with? }` built from installed harnesses. |
| `agents.catalog[].harness`, `agents.catalog[].alias`, `agents.catalog[].with` | The installed harness package, the alias it is offered as, and its options. |
| `agents.enabled` | Aliases to keep (default all). |
| `agents.disabled` | Aliases to drop. |
| `agents.routes` | Named routes from workflow states (or `'*'`) to aliases. |
| `agents.routes.default` | The automatic route, applied without a route label. `agents.routes.default['*']` is the default agent; without it the first enabled alias is. |
| `agents.select` | Optional function `(candidates, ticket) => alias`; see [Slot catalogs](/configuration/slot-catalogs). |
| `runtime` | Optional. Without a catalog, `addons[]` is the preset. |
| `runtime.catalog`, `runtime.catalog[].alias`, `runtime.catalog[].use`, `runtime.catalog[].with` | Entries `{ alias, use, with? }`. |
| `runtime.routes` | Named routes, as for agents. |
| `runtime.select` | Optional function `(candidates, ticket) => alias`. |
| `runtime.allow_unsandboxed` | Boolean, default `false`. |
| `agents.args`, `agents.model`, `agents.effort`, `agents.permissions`, `agents.sandbox`, `agents.sandbox.trusted_commands`, `agents.sandbox.deny_read`, `agents.sandbox.allow_write`, `agents.sandbox.network`, `agents.sandbox.mcp_servers`, `agents.config`, `agents.env_deny`, `runtime.image`, `runtime.shared` | [Slot keys](/configuration/slot-catalogs#slot-keys). |
| `agents.allow`, `runtime.allow` | Keys a project may change. |
| `tunnel` | Optional literal boolean, default `false`. See [below](#preview-link-tunnels). |
| `connection_url` | Optional SSH or HTTPS address of this host, or `null` to clear the saved one. See [below](#connection-address). |
| `permissions` | Deprecated (warns); use `agents.permissions`. Run permissions for every agent on this host, layered as [Shared run security](/provision/security/shared-settings) describes. |
| `permissions.mode` | `sandbox`, `system` or `yolo`. |
| `permissions.sandbox`, `permissions.sandbox.deny_read`, `permissions.sandbox.allow_write`, `permissions.sandbox.trusted_commands` | The `sandbox` block and its lists. |
| `executor` | Optional single executor slot `{ use, export?, with? }`, e.g. [herdr-core](/addons/herdr-core) or [Rex](/addons/rex), overriding every project executor on this machine; omitted uses the project's. Server and worktree stay project-owned. |
| `executor.use`, `executor.export`, `executor.with` | The slot's package, its named factory and the factory's options. |

Unknown keys fail. The run budget (**Max parallel**) is set on the machine in the backend; a new machine starts with 5. Every conductor on this host shares it and picks up a change on its next tick.

## Who may assign this conductor

Assigning means setting a conductor on a ticket or template. The machine's **Assignment** decides it for every conductor on the machine that follows the machine:

| Value | Who may assign |
|---|---|
| `allow` | The owner and anyone who can view the conductor. |
| `forbid` | The owner only; nobody else, administrators included. |

A new machine starts with `forbid`; machines registered before this setting existed were set to `allow`. Only the owner changes it, on the machine's web UI **Settings**; `machine.config.js` and the CLI never write it, so re-registering keeps it. A conductor can override it ([Conductors](/configuration/project/conductors-and-variants#who-may-assign-this-conductor)). `bakers_user_read`, `bakers_machine_list` and `bakers_conductor_list` show the value ([Tools](/cli/tools)).

## Preview-link tunnels

`tunnel: true` tells workflow agents to share addon-claimed HTTP(S) services through [Ports](/addons/ports), using this machine's configured transport. The flag does not install or start a transport. Agents receive `BAKERS_TUNNEL` (`1` or `0`); omitted or `false` means share local URLs only. Unknown policy or a failed share must be reported as local-only. Public URLs are reachable from the internet while the tunnel is active. `bakers config check --scope machine` reports the effective policy and its source.

## Shared service tunnels (`bakers ports`)

Configure [Ports](/addons/ports) and its chosen transport in this machine's `addons`. The [Ports reference](/addons/ports) lists the supported transports and their prerequisites. Share a claimed service key, never a raw port; an omitted key shares every eligible service. The `tunnel` flag guides workflow agents and does not disable manual `bakers ports` commands.

## Agents

Top-level `addons` supplies harnesses; the sibling `agents` object holds the catalog, filters and routes. Keep these beside `machine_id`, not in the project file. The guide shows complete files for [one catalog agent](/agents/configure-and-select-agents#use-one-agent) and [agent routes](/agents/configure-and-select-agents#use-agent-routes).

### The agents object

`agents.catalog` adds or overrides aliases supplied by the harness addons. `enabled` and `disabled` filter what is available. See [all catalog fields, defaults and loading order](/agents/agent-policy-reference#configure-the-catalog).

### Which agent runs a state

`agents.routes` maps workflow states to catalog aliases; its `default` route applies without a route label, and its `'*'` entry is the default agent. Ticket labels can select an alias or named route. See [selection fields](/agents/agent-policy-reference#configure-selection) and [the complete precedence order](/agents/agent-policy-reference#which-agent-runs-a-state).

[Harness configuration](/agents/agent-policy-reference#harnesses) links package-specific options; [Execution security](/provision/security/execution) owns sandbox modes and prerequisites.

### Agent plugins

The plugins a run installs are the project's [`marketplaces`](/configuration/project#agent-plugins); the key fails loading here. A harness entry turns them off for this machine with `plugins: false` ([Claude](/addons/claude#options), [Codex](/addons/codex#options)):

```js
addons: [{ use: '@bakers-build/addon-claude', with: { plugins: false } }],
```

Claude in `system` or [bypass mode](/provision/security/execution#modes) uses your own `~/.claude`; `home: 'individual'` keeps a separate [agent home](/configuration/project#agent-plugins).

## Secrets file

The conductor reads this machine's model credentials from `~/.bakers/.bakers.env`, beside `machine.config.js` (`BAKERS_HOME` moves both). It reads the file at every start, `bakers conductor once` included. Never commit it to the project's `.bakers/`.

```sh
# ~/.bakers/.bakers.env
CLAUDE_CODE_OAUTH_TOKEN=sk-ant-oat01-...
export OPENAI_API_KEY='sk-...'
```

| Rule | Behavior |
|---|---|
| Format | One `KEY=value` per line; a leading `export `, `#` comment lines and blank lines are allowed. A value in matching `'…'` or `"…"` loses the quotes. No expansion and no escapes: `$(…)`, backticks and `$VAR` stay literal text, and the file is never run as shell. |
| Bad line | The start stops and names the file and line number, never its text. |
| Config files | Never in `process.env` while config files load: `process.env.X` in `machine.config.js` or `project.config.js` is `undefined`. |
| Permissions | Only you may read it. A file group or others can read stops the start with `chmod 600 ~/.bakers/.bakers.env` as the fix. A missing file is no error. |
| Shell wins | A variable exported in the shell that starts the conductor overrides the file, so `( . ~/.bakers/.backer.env; bakers conductor start )` keeps working. To switch, rename that file to `.bakers.env` and `chmod 600` it. |
| Hand-out | A run receives a value from this file only when its agent addon declares the variable; the rest stays in the conductor. [Env files](/configuration/env-files) layer per-run values over it. |
| Addon credentials | A variable an addon option ending in `_env` names (the forge's `token_env` or `private_key_env`) counts as declared for that addon alone. Core resolves it like a run's env, without the runtime and agent files: a non-empty shell value, then the project file `~/.bakers/envs/project/.bakers-<project>.env`, then this file. The addon gets only its own names. The value never enters `process.env` or a run. A name set nowhere fails the addon with an error that names the variable and the files searched. The start log and `bakers agents` (`addon_env`) show each name's source. |
| Redaction | Logs and `bakers agents` name variables and their source file, never values. |
| Change | A running conductor [restarts itself](/cli/conductor#restart-on-change) on every write, once its runs end, and logs `secrets file changed; restarting conductor`. A file that fails to load restarts and stops nothing, also before a config or upgrade restart: the conductor logs the error with its fix and keeps its last good values. |

| Addon | Declared variables |
|---|---|
| [Claude](/addons/claude) | `CLAUDE_CODE_OAUTH_TOKEN`, `ANTHROPIC_API_KEY` |
| [Codex](/addons/codex) | `CODEX_API_KEY`, `OPENAI_API_KEY` |
| [Grok](/addons/grok) | `XAI_API_KEY` |

## Verify

```sh
bakers config check --scope machine
bakers agents
```

Check host identity; from a connected checkout, the agent catalog must contain an installed, authenticated harness.

## Connection address

Set `connection_url: 'ssh://christian@192.168.1.20:22'` or an absolute HTTPS URL
in the machine configuration. The address is shown on the machine page, so it must not be secret: never include
passwords, tokens or secret query parameters. SSH permits an optional username and
port (1–65535), DNS, IPv4 or bracketed IPv6, and no path except `/`. HTTPS permits
paths, queries and fragments but no username. The maximum length is 2048 characters.

An actual conductor start publishes the address. A manual value takes precedence
over addon discovery; `connection_url: null` explicitly clears it. Omitting the
field preserves the saved address. Later heartbeats and CLI preflight registrations
do not change it. Invalid manual addresses are omitted with a warning and disable
start discovery for that start. If the server refuses the address, the conductor
still starts and the saved address stays unchanged. The address is a snapshot, not proof of reachability.
