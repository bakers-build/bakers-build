# Orca

Host ticket worktrees and agent terminals in Orca. The runner still owns dispatch, claims and ticket status. See [Use your client](/get-started/use-your-client#orca) for the first action and everyday use.

## AI first

```text
Read https://bakers.build/addons/orca.
Use Orca as this project’s client. Check its local CLI/runtime, propose
replacing the current client’s paired addon entry, and verify it with bakers
runner check. Preserve environment hooks and explain the single-user boundary.
```

The reference below explains the commands and configuration changes.

## Setup

Use Orca 1.4 or later, enable its `orca` CLI in settings, and make it available on the runner's `PATH`. Start the desktop app or `orca serve`, then:

```sh
orca status
```

The local runtime must answer. bakers.build does not start Orca itself. **Orca and the runner must run on the same machine.** Orca has no multi-user accounts/roles and keeps credentials on its host; a shared team Orca is unsupported.

## Configuration

Replace the herdr entry in `.bakers/project.config.js` with one Orca entry, supplying both executor and workspace:

```js
addons: [
  { use: '@bakers-build/addon-orca', with: { worktree_dir: '.bakers-worktrees' } },
],
```

No `with` options are required. [Options](#options) owns defaults, terminal labels, adoption/launch timeouts and cleanup behavior.

## Options

<!-- @options @bakers-build/addon-orca -->

`auto_setup_merge` behaves as in [workspace-git](/addons/workspace-git#options).

The agent terminal title is set as the terminal's manual name (`orca terminal rename`). The agent can still change the title shown for the terminal itself; the run's terminal is found again by the renamed tab title in the Orca app, or by the terminal title with `orca serve`.

## Worktree lifecycle

Git creates the exact ticket branch; Orca adopts the worktree after the addon registers the repository. The executor registers it too, so it adopts a worktree from any workspace ([Runner slots](/addons/slots)). `stopRun` does nothing; cleanup closes the terminal, including after an Orca restart. Removal uses `orca worktree rm`, falling back to Git when Orca does not know the worktree.

## Threads

A [thread](/get-started/daily-work/talk-in-a-thread) is a terminal in Orca, titled `Thread: <title> · <id>`, of the project checkout or of the thread's [own worktree](/get-started/daily-work/give-a-thread-a-worktree). Open that one in the Orca app and select the terminal. From another computer, connect an Orca client to the machine; Orca describes this under [SSH and remote servers](https://www.onorca.dev/docs/ssh). Orca has no command that opens the terminal in a plain SSH session.

## Verify

Run `bakers runner check`, then [a small ticket](/get-started/run-the-first-ticket). The Git worktree should appear in Orca and the agent should run in its terminal. Adoption waits up to 35 seconds by default. An unreachable-runtime error requires starting Orca and retrying dispatch.

Package source in a checkout: `bakers-cli/addons/orca`.
