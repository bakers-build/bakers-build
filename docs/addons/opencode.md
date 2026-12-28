# OpenCode

**Lets bakers.build run tickets with the OpenCode CLI.**

For anyone whose machine should run tickets with OpenCode.

## AI first

Ask your AI to check this harness and its [bakers skills](/skills-and-workflows/install-the-bakers-skills).

## Setup

Follow the [vendor installation guide](https://opencode.ai/docs/), then authenticate `opencode` as the runner user and check it resolves on `PATH`.

## Enable it

Add the package to `addons` in `~/.bakers/machine.config.js`; agent harnesses may be listed only there. Keep the other fields there.

```js
addons: ['@bakers-build/addon-opencode'],
```

It publishes one alias, `opencode`, which uses your locally configured OpenCode model.

## Options

<!-- @options @bakers-build/addon-opencode -->

Without `env_deny`, the [default list](/provision/security/execution#ticket-env-vars) of ticket env vars is kept from the run.

## Security

[Isolation models](/agents/isolation-models): platform support.

OpenCode has no OS sandbox, and its permission policies do not sandbox plugin code, so bakers.build cannot protect an OpenCode run. It therefore runs in `system`, the default for every harness, and rejects `sandbox`:

| `permissions` | Launch flags |
|---|---|
| `system` (default) | none; your own OpenCode configuration decides |
| `sandbox` | fails loading: OpenCode has no OS sandbox |
| `custom` | fails loading: `OpenCode has no config hand-off for permissions: 'custom'; use permissions: 'system' with your own OpenCode configuration` |
| other modes | see [Agent permissions › Modes](/provision/security/execution#modes) |

A `sandbox` block therefore always fails loading too. `bakers runner check` reports OpenCode as `sandbox ok`, as for every agent outside `sandbox` mode, which it does not check.

What `system` and the bypass mode expose: [Run security › Risk of loosening](/provision/security/execution#risk-of-loosening).

## Read-only threads

A [thread](/get-started/daily-work/talk-in-a-thread) without its own worktree starts like this in every mode, also `yolo`: an agent `bakers-read-only`, passed in `OPENCODE_CONFIG_CONTENT`, denies every tool except those that read or ask and those of the `bakers` server; the agents `build` and `plan` are off. `--agent` in `args` ends the thread. OpenCode's plugins still load.

## Isolated runtimes

[Bubblewrap](/addons/runtime-bwrap) and [Docker](/addons/runtime-docker) runs get a private home: copied OpenCode config files, its config folders read-only, writable `storage/` for the transcript, and the host's shared `auth.json`. A provider key (`ANTHROPIC_API_KEY`, `OPENAI_API_KEY`, `GEMINI_API_KEY`, `OPENROUTER_API_KEY`) from the [secrets file](/configuration/machine#secrets-file) or the runner's shell reaches the run beside that login; OpenCode chooses per provider. Docker installs `opencode-ai` in the run image unless `image` supplies one.

## Check it works

The agent catalog lists `opencode` with harness `opencode`.

::: details Per CLI
```sh
bakers agents
```
:::

## Good to know

- Only [the bypass mode](/provision/security/execution#modes) runs with `--auto`; the default `system` does not. `--prompt` and `--auto` are reserved in every mode; putting them in `args` fails loading.
- On the host the addon starts `opencode`; it does not install it or sign it in. The binary must be on `PATH`.
- Listed in a project config, an agent addon is ignored with a warning.
- Runs reach the runner's [addon tools](build/tools.md) through `bakers tools`, not through MCP.

More: [Choose agents and models](/agents/configure-and-select-agents), [Machines](/agents/agent-policy-reference#harnesses).

