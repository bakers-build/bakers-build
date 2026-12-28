# Agent catalog

**Shows which agent aliases, defaults and routes this machine offers.**

For anyone checking their agent setup, and for agents that pick a harness.

## Enable it

Nothing to enable. The command ships with the bakers.build CLI as `bakers agents`.

## Command

Run inside a configured project, or pass `--config <path>` for its project config. The command loads that config together with the machine [agent policy](/agents/agent-policy-reference#the-agents-object).

## Check it works

The command prints JSON with each alias, its harness and model, plus `permissions`, `secret_env` (each variable a run of the alias gets on the default runtime: the ones the harness declares and the ones placed in a project, runtime or agent [env file](/configuration/env-files); each shows `shell`, the path of the file it comes from, or `unset`, never its value), `enabled_agents`, `disabled_agents`, `default_agent` and `routes`.

::: details Per CLI
```sh
bakers agents
```
:::

## Good to know

- A [thread](/get-started/daily-work/talk-in-a-thread) needs an agent that can hold a conversation: claude, codex, grok, opencode and pi can, kimi cannot. Where the machine isolates ticket runs, a `yolo` agent runs a thread in `system` mode: your own settings of the harness decide what it asks. `runtime.allow_unsandboxed` keeps `yolo`.
- A thread without its own worktree starts read-only in every mode. The agent gets no tool that writes ([Claude](/addons/claude#read-only-threads), [Grok](/addons/grok#read-only-threads), [OpenCode](/addons/opencode#read-only-threads), [pi](/addons/pi#read-only-threads)) or runs in the harness's read-only sandbox ([Codex](/addons/codex#read-only-threads)). An option in `args` that could give write access back ends the thread with its name.
- It neither installs a harness nor checks its sign-in.

More: [Choose agents and models](/agents/configure-and-select-agents).

Package source in a checkout: `bakers-cli/addons/agents`.
