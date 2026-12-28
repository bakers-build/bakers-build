# Grok

**Runs tickets with xAI Grok Build.**

Install and authenticate using the [vendor guide](https://docs.x.ai/build/overview). Keep `grok` on the runner's `PATH`.

## Enable it

In `~/.bakers/machine.config.js`:

```js
addons: [{ use: '@bakers-build/addon-grok', with: {} }],
```

The alias is `grok`; `bakers agents` lists it.

## Options

<!-- @options @bakers-build/addon-grok -->

Without `env_deny`, the [default list](/provision/security/execution#ticket-env-vars) of ticket env vars is kept from the run.

## Security

[Isolation models](/agents/isolation-models): platform support.

| Mode | Flags |
|---|---|
| `sandbox` | `--sandbox workspace --permission-mode acceptEdits --allow 'Bash(*)' --deny 'MCPTool(*)'` |
| `system` | none |
| `custom` | rejected |
| other modes | see [Agent permissions › Modes](/provision/security/execution#modes) |

| Sandbox key | Accepted value |
|---|---|
| `network` | `['*']` |
| `mcp_servers` | `{}` |
| `trusted_commands`, `deny_read` | `[]`; a value from a shared machine or project [`permissions` block](/provision/security/shared-settings) is skipped with a warning |
| `allow_write` | Existing absolute or `~/` directories; default `[]` |

```js
with: {
  sandbox: {
    allow_write: ['/projects/example/.git', '~/.npm'],
  },
},
```

Nonempty `allow_write` selects a unique managed profile extending `workspace`. Globs, relative paths and whitespace edges fail; symlinks resolve before launch. Whole directory trees become writable, including granted Git hooks/configuration. This grants no Docker isolation or command exceptions.

Requires Grok 1.0.70+, Linux Landlock and bubblewrap, or macOS Seatbelt. macOS enforcement remains unverified. Unavailable custom-profile enforcement fails closed.

Bakers appends to `~/.grok/sandbox.toml` and removes its appended bytes after exit, preserving existing configuration, authentication and transcripts. A newly created file remains empty. Nonempty enterprise requirements, symlinked Grok homes and symlinked/hard-linked profile files block launch.

One managed run per Grok home: concurrent runs fail. After crashes, inspect `.bakers-profile.lock`, confirm its PID stopped, and remove only its recorded profile and lock. Concurrent operator edits are preserved and reported; unfinished profiles block launch.

Reserved arguments: `--permission-mode`, `--session-id`/`-s`; in sandbox mode also `--sandbox`, `--always-approve`, `--allow`, `--allowedTools`, `--allowed-tools`, `--add-dir`, `--cwd`, `--worktree`/`-w`, `--agents`, `--agent`. Managed profiles additionally reserve `--continue`/`-c`, `--resume`/`-r`, `--fork-session`, `--restore-code`, `--leader-socket`. Clustered flags and bare subcommands cannot bypass these restrictions.

`bakers runner check` checks Linux prerequisites. Storage, directory and version checks precede launch. Shell approval prompts remain possible; unattended container-runtime completion is unverified.

## Read-only threads

A [thread](/get-started/daily-work/talk-in-a-thread) without its own worktree starts like this in every mode, also `yolo`: `--tools` names only tools that read or ask, and `--permission-mode dontAsk` refuses every MCP tool except those of the `bakers` server, which an agent file in `~/.cache/bakers/agent-homes/grok/` adds. A rule in your own Grok configuration that allows another MCP server's tools still applies. The operating-system sandbox is not used.

## Isolated runtimes

Under [Bubblewrap](/addons/runtime-bwrap) or [Docker](/addons/runtime-docker) the run gets a private `GROK_HOME` with copies of `config.toml`, `sandbox.toml` and `requirements.toml`; a managed profile is written into that copy. This worktree's transcript folder under `~/.grok/sessions/` stays writable on the host. The run shares the host's single `auth.json`; `XAI_API_KEY` in the run env, the [secrets file](/configuration/machine#secrets-file) or the runner's shell replaces it. Docker installs Grok in the run image with xAI's installer unless `image` supplies one.

Runs reach the runner's [addon tools](build/tools.md) through `bakers tools` in Bash, so they work in sandbox mode although `MCPTool(*)` is denied.

More: [Run security](/provision/security/native-sandboxes#grok-in-sandbox-mode), [Choose agents](/agents/configure-and-select-agents).
