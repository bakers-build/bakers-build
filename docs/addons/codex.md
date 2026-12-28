# Codex

Run tickets with the OpenAI Codex CLI.

## AI first

Ask your AI to check this harness and its [bakers skills](/skills-and-workflows/install-the-bakers-skills).

## Setup

Follow the [vendor installation guide](https://learn.chatgpt.com/docs/codex/cli), then authenticate `codex` as the runner user and check it resolves on `PATH`.

## Enable it

Add the package to `addons` in `~/.bakers/machine.config.js`; agent harnesses may be listed only there. Keep the other fields there.

```js
addons: ['@bakers-build/addon-codex'],
```

Without a `model` it publishes `codex` (your Codex default) plus `astra`, `sol`, `terra`, `luna`: each family's newest model in `codex debug models`, else the default. A CLI update and runner restart bring new models. A `model` publishes only `codex`.

## Options

<!-- @options @bakers-build/addon-codex -->

Without `env_deny`, the [default list](/provision/security/execution#ticket-env-vars) of ticket env vars is kept from the run.

## Security

[Isolation models](/agents/isolation-models): platform support.

Runs default to `system`; `permissions: 'sandbox'` starts the OS sandbox. [Execution security](/provision/security/execution) owns boundaries, environment filtering and isolation risks.

| `permissions` | Launch flags |
|---|---|
| `sandbox` | `-a never` with a generated `bakers` permission profile extending `:workspace`; MCP servers not in `mcp_servers` are disabled |
| `system` | none: your own `~/.codex/config.toml` applies unchanged |
| `custom` | one `-c key=value` per `config` entry (non-string values as JSON), nothing else; an object value fails loading, so write one dotted key per value (`'a.b': 1`) |
| other modes | see [Agent permissions › Modes](/provision/security/execution#modes) |

`sandbox` keys and their defaults:

| Key | Default | Becomes |
|---|---|---|
| `allow_write` | `[]` | Extra workspace roots, `~/` expanded; `.git` is dropped ([Git metadata](/provision/security/native-sandboxes#git-metadata-in-codex-and-claude-sandboxes)) |
| `network` | `['*']` | network on when not empty; Codex has no host list, so any non-empty value allows every host |
| `mcp_servers` | `{}` | the names of servers from your Codex config that stay enabled; [`bakers`](/addons/build/tools) is added at launch |
| `trusted_commands` | `[]` | One Codex `prefix_rule` with `decision="allow"` per entry, outside the sandbox without a prompt; see [Trusted commands](/addons/codex/trusted-commands) |
| `deny_read` | `[]` | Codex has no equivalent; a non-empty list fails loading rather than promise a protection Codex does not give |

Needs Codex 0.166.0+. Writable: Git directories, not config or hooks; read-only: `.agents`, `.codex`, `.aws`.

## Read-only threads

A [thread](/get-started/daily-work/talk-in-a-thread) without its own worktree starts like this in every mode, also `yolo`: `--sandbox read-only -a never`, without plugins, without your MCP servers and without any command rule, since a rule lets a command leave the sandbox. Of the `-c` keys in `args` only those that start with `model` are accepted.

A project with its own `.codex` folder, or a linked Git worktree as checkout, opens as an untrusted folder, so its rules, hooks and servers stay off. Codex then asks once in the terminal: choose *Open restricted*.

## Isolated runtimes

[Bubblewrap](/addons/runtime-bwrap) and [Docker](/addons/runtime-docker) runs get a private `CODEX_HOME`: copied `config.toml` and `rules/`, read-only plugins, writable `sessions/`, and `auth.json` minus its refresh token. `CODEX_API_KEY` or `OPENAI_API_KEY`, from the [secrets file](/configuration/machine#secrets-file) or the runner's shell, replaces it. Docker installs `@openai/codex` in the run image unless `image` supplies one.

## Check it works

The agent catalog lists `codex` with harness `codex`.

::: details Per CLI
```sh
bakers agents
```
:::

## Good to know

- `--sandbox`, `-s`, `-a`, `--ask-for-approval`, `--dangerously-bypass-approvals-and-sandbox` and `--dangerously-bypass-hook-trust` are reserved; putting them in `args` fails loading.
- Listed in a project config, an agent addon is ignored with a warning.

More: [Choose agents and models](/agents/configure-and-select-agents), [Machines](/agents/agent-policy-reference#harnesses).

