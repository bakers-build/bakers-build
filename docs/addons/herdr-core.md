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

This executor wins for every project on that machine; the project keeps its workspace and hooks. [Runner slots](/addons/slots) explains the precedence. All [`with` options](#options) are optional.

## Options

<!-- @options @bakers-build/addon-herdr-core -->

## Run lifecycle

`startRun` starts an 80x24 background terminal in the worktree through `hc connect`. A forwarder passes each resize (`SIGWINCH`) to the agent. An isolated run starts through a launcher named after its agent, so `hc ls` names it. Its terminal name holds at most 32 characters of `a-z0-9-_`. The run's environment travels in a private launch script, not the command line. `stopRun` does nothing. Cleanup ends (`hc kill`) and removes (`hc rm`) only this run's terminals, found by their labels. Run state reaches bakers.build as with herdr.

herdr-core has no workspace of its own and opens no layout. Remote machines (`hc run --on`) are not used.

## Spaces of a closed ticket

Just before the runner removes a closed ticket's worktree, it closes every herdr-app space in it, also one you opened by hand. **All terminals of such a space end, without a question.** herdr-app need not be running.

- A space is in the worktree when its first running terminal is in that folder or below it. Without a running one, the folder its first terminal started in counts.
- Spaces elsewhere stay, such as those in the main checkout or another worktree. So does a space without a terminal.
- While the ticket is open, its spaces stay, also between runs and in review. Closing a space yourself never removes the worktree.
- When closing fails or takes longer than 30 seconds, the worktree is removed all the same. The runner log then has a warning with the ticket, the worktree path and the reason; a terminal it names may still be running.

## Threads

A [thread](/get-started/daily-work/talk-in-a-thread) is a terminal named `thread-…`. Open it in herdr-app or a shell, also over SSH:

```sh
hc ls
hc attach <name>
```

`Ctrl+\` detaches.

## Verify

Run `bakers runner check`, then [a first ticket](/get-started/run-the-first-ticket). The run appears in `hc ls`, named `<identifier>-<run id>` in lowercase, in the ticket worktree, with the labels `bakers.ticket`, `bakers.branch` and `bakers.run`. Quit herdr-app: the run keeps working.

Package source in a checkout: `bakers-cli/addons/herdr-core`.
