# Tools and integrations

<span id="work-across-permissions-and-isolation"></span>

## Why tools?

In a sandbox the agent may not run `docker`, `git push` or open a preview. So it asks bakers.build, and bakers.build does it outside the sandbox with its own credentials. The agent gets the result, never the credentials.

## What the agent can ask for

- <span id="prepare-an-environment-with-provision-up"></span>Start the app for this ticket (`provision_up`).
- Run a fixed project command, such as tests or lint, in the app container (`provision_exec`).
- Push, open a merge request and read CI ([Forge tools](/addons/forge)).
- Share a preview link (`ports_up`).

Addons add more, for example the [DDEV](/addons/ddev#agent-tools) and [Agents](/addons/agents) addons.

## Where tools run

There are two kinds of runner tools, and the kind decides where they run:

| Kind | Examples | Runs |
|---|---|---|
| **Command tool**: a fixed shell command, with `args` only where configured | [lifecycle hooks](/configuration/project/hooks), `provision_up`, `provision_exec`, links, `ddev_status`, `ddev_start`, `ddev` | Where the run's runtime places it: inside the ticket's sandbox under `runtime-microsandbox` or `runtime-sbx`; on the host under a runtime without `envCommand` |
| **Code tool**: a JavaScript handler in the runner | forge, `bakers_*`, ports, agents | Always on the host, so credentials and pushes stay there |

Hooks get the 30-minute limit of `provision_up`. Under `runtime-microsandbox` or `runtime-sbx` the shell part of `after_create` and `before_run` runs once the sandbox is ready, after the addon listeners, just before the agent starts. A dispatch's clean checkout removes untracked files the project does not ignore, so ignore what a hook must keep, such as `.ddev/config.worktree.yaml`.

Switching runtimes stays a one-line `runtime.default` change: project config, `WORKFLOW.md` and skills stay the same. The runtime declares where the project environment runs (`environment`); addon tools such as the [DDEV addon](/addons/ddev#agent-tools)'s follow it, so a run under `runtime-microsandbox` or `runtime-sbx` gets the free `ddev` tool and a run with DDEV on the host gets `ddev_status`, `ddev_start` and the fixed `provision_exec` keys. Under a runtime with `envCommand` a command tool never falls back to the host. Before the first dispatch creates the ticket's environment the call fails; after a runner restart the runner places it by the runtime that dispatched the worktree, and fails the call when that runtime is gone or holds no environment for it.

No config moves a command tool back to the host: the machine's former `runtime.placement` is removed, and a leftover key logs a warning and has no effect. `provision_exec` is offered only where commands run on the host (a host runtime or `system`); under `runtime-microsandbox` or `runtime-sbx` use the environment's own tools.

## Caution

Code tools, and command tools on the host, run with your rights, outside the sandbox. Configure only commands you trust, and prefer fixed `provision_exec` keys without `args`.

<span id="where-tools-come-from"></span><span id="call-tools-from-an-agent"></span>

## How to enable

- Enable the addons you need in their [configuration scope](/addons/configure-addons).
- `provision_up` and `provision_exec` appear once you configure their [hooks](/configuration/project/hooks#provision-on-an-agent-s-request). Give each profile and key a one-line `description`: the agent reads it before its first call.
- Claude and Codex get the tools through MCP; other harnesses call [`bakers tools`](/cli/tools) from their shell.
- More: [call tools from outside an agent](/addons/build/tools#call-tools-from-outside-an-agent) and [how long `provision_up` may take](/configuration/project/hooks#provision-on-an-agent-s-request).

**Next:** choose [agent permissions and isolation](/agents/permissions-and-isolation), then [verify the project](/provision/guide#verify-independent-operation).
