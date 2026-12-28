# herdr-core

Run each ticket's agent in a herdr-core terminal. herdr-core is the local server behind herdr-app; its terminals live independently of the app. See [Use your client](/get-started/use-your-client#herdr-app) for usage. Its preset brings [Git workspace](/addons/workspace-git) in project scope.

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

Its preset brings `@bakers-build/addon-workspace-git`; no separate worktree entry is needed.
Existing projects can list it in `.bakers/project.config.js`:

```js
addons: [
  '@bakers-build/addon-herdr-core',
],
```

`bakers runner start` runs the runner as a detached process; it needs no herdr process host. Use `bakers runner start --foreground` to keep it attached to the current terminal.

The executor calls `hc` from the runner, outside any agent sandbox. A sandboxed agent that calls `hc` from its own shell needs it among the trusted commands, for example `trusted_commands: ['$inherit', 'hc']` in a [shared `permissions` block](/provision/security/shared-settings). A trusted `hc run` starts any program outside the sandbox, so grant it only on a machine where that is acceptable.

To use it on your machine only, while the project keeps its own executor, set it in `~/.bakers/machine.config.js`:

```js
executor: { use: '@bakers-build/addon-herdr-core' },
```

The machine's executor wins for every project on that machine; the project keeps its workspace and hooks. [Runner slots](/addons/slots) explains the precedence. No `with` options are required; [Options](#options) lists them.

## Options

<!-- @options @bakers-build/addon-herdr-core -->

## Run lifecycle

`startRun` starts an 80x24 background terminal in the worktree through `hc connect`. A forwarder passes each resize (`SIGWINCH`) to the agent. An isolated run starts through a launcher named after its agent, so `hc ls` names it. Its terminal name holds at most 32 characters of `a-z0-9-_`. The run's environment travels in a private launch script, not the command line. `stopRun` does nothing. Cleanup ends (`hc kill`) and removes (`hc rm`) only this run's terminals, found by their labels. Run state reaches bakers.build as with herdr.

herdr-core has no workspace of its own and opens no layout. Remote machines (`hc run --on`) are not used.

## Threads

A [thread](/runner/node#threads) is a terminal in the project checkout with the label `bakers.thread` and a name that starts with `thread-`. Open it in herdr-app, or in any terminal, also after `ssh <host>`:

```sh
hc ls
hc attach <name>
```

`Ctrl+\` detaches and leaves the agent running.

## Verify

Run `bakers runner check`, then [a first ticket](/get-started/run-the-first-ticket). The run appears in `hc ls`, named `<identifier>-<run id>` in lowercase, in the ticket worktree, with the labels `bakers.ticket`, `bakers.branch` and `bakers.run`. Quit herdr-app: the run keeps working, and `hc ls` still shows it. When the run is finalised, its terminal ends and disappears.

Package source in a checkout: `bakers-cli/addons/herdr-core`.
