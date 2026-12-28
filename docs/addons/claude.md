# Claude

Run tickets with Claude.

## AI first

Ask AI to check [skills](/skills-and-workflows/install-the-bakers-skills).

## Setup

[Install Claude](https://docs.claude.com/en/docs/claude-code/setup), authenticate as the runner user and put its binary on `PATH`, also for non-interactive shells.

## Enable it

Enable in `~/.bakers/machine.config.js`:

```js
addons: ['@bakers-build/addon-claude'],
```

Aliases: `opus` (reasoning), `sonnet` (well-specified changes), `fable` (demanding work), `opus-proxy` (request logs in ignored `assets-ai/`). Select `agent:fable`, or `agent:fable@working` for working only.

Fable needs Claude Code **2.1.257+** and access. `--model fable` honors `ANTHROPIC_DEFAULT_FABLE_MODEL`; see [Fable documentation](https://code.claude.com/docs/en/model-config#work-with-fable).

Custom candidate:

```js
{ use: '@bakers-build/addon-claude', with: { model: 'opus', effort: 'high' } }
```

## Options

<!-- @options @bakers-build/addon-claude -->

Without `env_deny`, the [default list](/provision/security/execution#ticket-env-vars) of ticket env vars is kept from the run.

## Security

Default: `system`. A [runtime](/addons/runtime-docker) preserves the configured permissions. [Execution security](/provision/security/execution) covers environment filtering; [isolation models](/agents/isolation-models) compare boundaries per platform.

| `permissions` | Launch flags |
|---|---|
| `sandbox` | `--permission-mode default --setting-sources project,local --settings '<generated>' --strict-mcp-config --mcp-config '<sandbox.mcp_servers>'` |
| `system` | none: your own Claude settings apply unchanged |
| `custom` | `--settings '<config as JSON>'`, nothing else |
| other modes | see [Agent permissions › Modes](/provision/security/execution#modes) |

`sandbox` keys and their defaults:

| Key | Default | Becomes |
|---|---|---|
| `trusted_commands` | `[]` | `sandbox.excludedCommands` as `<name> *`, or unchanged if ending in `*`: these run outside the sandbox |
| `deny_read` | `['~/.ssh', '~/.bakers']` | `sandbox.filesystem.denyRead` and the rules `Read(<path>)`, `Read(<path>/**)`; an absolute path becomes `//<path>` |
| `allow_write` | `[]` | `sandbox.filesystem.allowWrite`, plus worktree, `$TMPDIR`, [Git metadata](/provision/security/native-sandboxes#git-metadata-in-codex-and-claude-sandboxes); `.git` dropped |
| `network` | `['*']` | `sandbox.network.allowedDomains`; `['*']` allows every host |
| `mcp_servers` | `{}` | `--mcp-config`, in Claude's `mcpServers` shape; plus [`bakers`](/addons/build/tools) |

```js
{ use: '@bakers-build/addon-claude', with: { permissions: 'sandbox', sandbox: { trusted_commands: ['git', 'docker'] } } }
```

## Isolated runtimes

[Docker](/addons/runtime-docker) gives Claude a private home without its login; plugins are read-only, transcripts stay on the host. Set
`CLAUDE_CODE_OAUTH_TOKEN` (`claude setup-token`) or `ANTHROPIC_API_KEY` in the [secrets file](/configuration/machine#secrets-file); allowlist mode keeps it in the proxy. [Bubblewrap](/addons/runtime-bwrap) can share the host login instead. Its settings carry `skipDangerousModePermissionPrompt`, so [the bypass mode](/provision/security/execution#modes) skips its dialog.

## Read-only threads

A [thread](/get-started/daily-work/talk-in-a-thread) without its own worktree starts like this in every mode, also `yolo`: `--tools` names only tools that read, ask or load a skill, `--disallowedTools` denies the writing ones, and `--strict-mcp-config` leaves only the `bakers` server. `--tools`, `--allowedTools`, `--disallowedTools` and `--worktree` in `args` end the thread. Your own hooks still run.

## Deny unused tools

Deny unused built-in tools in committed `.claude/settings.json`. [Project setup](/get-started/connect-a-project) writes your choices.

```json
{ "permissions": { "deny": ["<ToolName>"] } }
```

- **Saves:** a denied tool's definition leaves every model request.
- **Binds:** interactive sessions in the repository too.
- **Lives in one file:** deny rules from all settings sources merge and `deny` wins; only deleting the line re-enables a tool.

Keep `AskUserQuestion` for planning.

## Check it works

`bakers agents` lists these aliases under harness `claude`. Default: `opus`.

::: details Per CLI
```sh
bakers agents
```
:::

## Good to know

- bakers.build owns `--session-id`, `--dangerously-skip-permissions`, `--allow-dangerously-skip-permissions`, `--permission-mode`, `--settings`, `--setting-sources`, `--strict-mcp-config` and `--mcp-config`. Putting them in `args` fails loading.
- `skip_permissions` and `security` fail loading; use `permissions` ([modes](/provision/security/execution#modes)).
- With `measure: true`, the wrapper folds the generated or `custom` settings into its state-group settings; permission lists are joined.
- `proxy: true` only logs the requests; `measure` wins when both are set.
- Listed in a project config, an agent addon is ignored with a warning.

More: [Choose agents and models](/agents/configure-and-select-agents), [Machines](/agents/agent-policy-reference#harnesses).

