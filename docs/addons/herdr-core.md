# herdr-core

Run each ticket's agent in a herdr-core terminal. herdr-core is the local server behind herdr-app; its terminals live independently of the app. See [Use your client](/get-started/use-your-client#herdr-app) for usage.

## AI first

```text
Read https://bakers.build/addons/herdr-core.
Use herdr-core as this machine's executor. Check `hc --version` (0.1.18 or
later), propose the machine.config.js executor entry or a project addon entry
and verify it with bakers runner check.
```

## Setup

Install herdr-core from [herdr.dev/core](https://herdr.dev/core/). bakers.build requires `hc` 0.1.18 or later on the runner's `PATH`; `hc` starts its server on demand.

```sh
hc --version
hc ls
```

A run fails at once with an install or upgrade message when `hc` is missing or older.

## Configuration

Initialize a project with the executor choice:

```sh
bakers config init --scope project --project <name> --executor @bakers-build/addon-herdr-core
```

Its preset brings [Git workspace](/addons/workspace-git).
Existing projects can list it in `.bakers/project.config.js`:

```js
addons: [
  '@bakers-build/addon-herdr-core',
],
```

The executor calls `hc` from the runner, outside any agent sandbox. A sandboxed agent that calls `hc` from its own shell needs it among the trusted commands, for example `trusted_commands: ['$inherit', 'hc']` in a [shared `permissions` block](/provision/security/shared-settings). A trusted `hc run` starts any program outside the sandbox, so grant it only on a machine where that is acceptable.

To use it on your machine only, while the project keeps its own executor, set it in `~/.bakers/machine.config.js`:

```js
executor: { use: '@bakers-build/addon-herdr-core' },
```

This executor wins for every project on that machine; the project keeps its workspace and hooks. [Runner slots](/addons/slots) explains the precedence.

## Options

<!-- @options @bakers-build/addon-herdr-core -->

## Run lifecycle

`startRun` starts an 80x24 background terminal in the worktree through `hc connect`. A forwarder passes each resize (`SIGWINCH`) to the agent. An isolated run starts through a launcher named after its agent, so `hc ls` names it. Its terminal name holds at most 32 characters of `a-z0-9-_`. The run's environment travels in a private launch script, not the command line. `stopRun` does nothing. Cleanup ends (`hc kill`) and removes (`hc rm`) only this run's terminals, found by their labels.

herdr-core has no workspace of its own and opens no layout. Remote machines (`hc run --on`) are not used.

## Spaces of a closed ticket

Before the runner removes a closed ticket's worktree, it closes each herdr-app space whose first running terminal is in that folder or below, even one opened by hand. **All its terminals end, without a question.** Other spaces stay. If closing fails or exceeds 30 seconds, the worktree still goes and the runner log says why.

## Threads

A [thread](/get-started/daily-work/talk-in-a-thread) is a terminal named `thread-…`. Open it in herdr-app or a shell, also over SSH:

```sh
hc ls
hc attach <name>
```

`Ctrl+\` detaches.

## Verify

Run `bakers runner check`, then [a first ticket](/get-started/run-the-first-ticket). The run appears in `hc ls`, named `<identifier>-<run id>` in lowercase, in the ticket worktree, with the labels `bakers.ticket`, `bakers.branch` and `bakers.run`.

Package source in a checkout: `bakers-cli/addons/herdr-core`.
