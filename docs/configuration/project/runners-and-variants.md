---
title: Runners
description: Start, inspect, stop and clean up a runner, what one polling cycle does, how several runners share a repository and a host, and how to run one for a team.
---

# Runners

A runner is the claim-and-dispatch loop bound to one project checkout: it claims eligible tickets from the control plane and starts one agent run per ticket state.

This page covers the `bakers runner` commands, one polling cycle, logs, several runners in one repository and a team host. The file that wires a runner is described in [Project configuration](/configuration/project); the per-command flags are in [bakers runner](/cli/runner).

## Before you start

Run every command from inside the checkout. A runner needs:

- the committed `.bakers/project.config.js` ([Project configuration](/configuration/project));
- a machine file with host identity and agents ([Machines](/configuration/machine));
- a signed-in connection ([Connections](/configuration/connection));
- a configured [executor and workspace](/addons/slots), with their prerequisites available on this host;
- the agent harness of your routes, installed and logged in.

A runner starts without a `WORKFLOW.md`, but then logs a warning and dispatches its runs with no prompt, so the project needs one.

## Commands

| Command | What it does |
|---|---|
| `bakers runner start` | Starts the loop as a detached background process that logs to `.bakers/log.txt`, waits for the first fresh heartbeat and prints the runner id, pid and host. |
| `bakers runner status` | One line for this checkout's runner. |
| `bakers runner ls` | One line for every runner you own on the control plane, on any machine. |
| `bakers runner stop` | Sends `SIGTERM`; the process POSTs its own `/offline` lifecycle operation on the way out. |
| `bakers runner once` | Runs one cycle and exits. |
| `bakers runner clean` | Tears down the worktrees of finished tickets that were never cleaned up. |

```sh
cd /path/to/your/repo
bakers runner start
bakers runner status
bakers runner stop
```

**Done when:** `status` reports this runner online and a small assigned ticket starts a run. Stop the runner on the host where it runs; already-started agent sessions may continue.

[bakers runner](/cli/runner#start) owns start/restart flags, [restart on change](/cli/runner#restart-on-change) and graceful versus hard stop. Its [status reference](/cli/runner#status-and-ls) defines the columns and online/stale/offline states.

The `bakers ui` Runners tab shows the same list; see [bakers ui](/addons/bakers-ui/reference). The web UI has two listings: opening the person mark swaps the rail to Account, Runners (`/user/{user}/runners`, the runners assigned to that account) and Machines (`/user/{user}/machines`), and `/{workspace}/project/{key}/runners` is the runners assigned to that project (Title search, status and reported load). Opening a row shows Overview at `/{workspace}/runner/{id}`: Activities, the five newest ticket activities of this runner's own runs, with a **Refresh** button, beside one Identity card. With more than five, **More** opens the **Activities** tab at `/{workspace}/runner/{id}/activities`, which lists them all. An activity counts for a runner only through its run, never through the ticket's later assignment, so work stays with the runner and machine that did it; an activity without a run is in no runner's or machine's feed. Activities list only tickets you may inspect.

The Identity card shows the label, served states, assignment, runner id, project, machine and owner read-only. Who may update the runner (its owner) also sees the **Settings** tab at `/{workspace}/runner/{id}/settings`, which edits the label, served states and assignment. The Overview shows none of the runner's status, last seen and load: the heartbeat writes them. The served states are set when the runner first registers and change on Settings or through the API. Only the owner edits; other readers see the values only. **Disable runner** and **Enable runner** below the card change Activity after a confirmation, for the owner and, on a service account's runner, for an Admin of its workspace; the Admin gets no other setting. A disabled runner can still be online; lists mark it *Disabled*, or *Machine disabled* when only its [machine](/configuration/machine#disable-a-machine) is. A runner is the machine + project + variant, so another machine registers its own runner id. Disabling stops new assignments and claims and reassigns or clears eligible pending tickets; work already in flight is not cancelled. Enabling restores eligibility without moving tickets back or starting a process. The heartbeat creates a runner; **Delete** on Settings opens `/{workspace}/runner/{id}/delete`. Capacity is the machine's **Max parallel**, edited on the machine's Settings.

## What a cycle does

The loop repeats every `poll_interval_ms` (default 5000). Each cycle:

1. Heartbeats its registration with its active-run count and reads the machine's `max_parallel`.
2. Finalises runs the control plane has closed: records the footprint, uploads the transcript only when [run-log storage policy](/self-hosting/server#run-log-storage) allows it, and closes the hosted tab.
3. Reaps worktrees of closed tickets that were not cleaned up.
4. Claims tickets one at a time until nothing is claimable or the machine is full, and dispatches each: it ensures the worktree under `.bakers-worktrees/`, prepares it through [`after_create`](/configuration/project/hooks#when-each-hook-runs) when needed, lays out a fresh worktree's overview tab, runs `before_run` and starts the agent session detached.

A cycle never writes ticket state; the agent does that. A dispatch error marks that run `failed` with the error; the server then waits 2 minutes before the next claim, 10 minutes after a second failure, and parks the ticket at the third until it [is restarted](/addons/bakers-ui/tickets#restart-a-ticket).

`once` runs one cycle without looping. With `--log-level debug` it shows whether it claimed, was at capacity or found nothing. It never says why a given ticket was passed over, because an ineligible ticket is simply not a candidate.

## Which tickets it takes

A runner claims tickets that:

- belong to its project;
- are assigned to it (set on the ticket's edit popup in `bakers ui`), or have no workflow yet, in which case any runner of the project may qualify them;
- are in a claimable state, and in `states` if the config narrows it;
- have no open blockers and no live claim;
- are not frozen.

Eligible tickets are taken by priority (lower value first), then oldest first. Capacity belongs to the machine: `max_parallel` is the number of **tickets** it takes on, not of runs. It is set in the backend on the machine form, starts at 5 for a new machine and is shared by every runner on that host.

A ticket takes a place with its first run on the machine and keeps it between runs, also while it waits in `review`. It gives the place back when it is done, cancelled or [frozen](/get-started/daily-work/freeze-a-ticket), or when it runs on another machine. A full machine gets no new ticket, but the tickets it has still get their next run. The machine's page shows how many places are taken and by which tickets; of tickets you may not see it shows only the number.

With a runtime that gives each ticket a VM, choose a number the memory carries: [sandbox memory](/addons/runtime-sbx/memory). A runner reads it on every tick, so a change needs no restart; when the machine row cannot be read, it claims nothing that tick.

## Logs

Read `.bakers/log.txt` in the checkout. For one diagnostic cycle:

```sh
bakers runner --log-level debug once
```

[Logging flags and defaults](/cli/runner#global-flags) are in the command reference.

The ticket's Runs tab shows the footprint and any transcript stored under the server policy.

## Clean up worktrees

```sh
bakers runner clean
```

Every cycle already reaps, so run this by hand when the runner was down while tickets closed, was restarted or was reassigned. It runs the configured cleanup commands; check their resource scope and preserve needed data first.

## Several runners in one repository

One repository can serve several bakers.build projects, for example a Drupal multisite with a project per site. Put one engine config per project in `.bakers/`:

```
.bakers/
  project.config.js           # the default
  project.shop.config.js      # variant: shop
  project.intra.config.js     # variant: intra
```

Select a variant by its name:

```sh
bakers --runner shop runner start
```

[Selector precedence](/cli/runner#global-flags) and the [project variant reference](/configuration/project#named-variants) define discovery and fallback.

Each file is its own variant, so each is a separate runner with its own claims, and `bakers runner ls` lists all of them. When a detached runner starts, it carries its selector along, so it keeps the config you chose.

## Run a runner for a team

A team host provides execution capacity so project managers need no runner of their own.

1. Prepare the host: herdr with a running session, the agent harnesses, repository access, and a machine file from `bakers init` (its own `machine_id`, a UUID for a new machine, and `label`) ([Machines](/configuration/machine)); after its first start, set the machine's `max_parallel` in the backend to fit the hardware.
2. Give the host a service identity: a connection with the `client_credentials` profile and a secret kept private ([Connections](/configuration/connection)). The identity needs workspace and project access.
3. Clone each project on the host, commit its `.bakers/project.config.js`, and start one runner per checkout with `bakers runner start`. Under a service manager, run `bakers runner start --foreground`; start herdr first when its executor runs the agent sessions.
4. Check `bakers runner ls` from any machine, assign a small ticket to the runner and confirm a run appears.

If a ticket is not picked up, check its runner, state and blockers, and the runner's liveness.

## Who may assign this runner

Assigning means setting a runner on a ticket or template. The owner always may. Everyone else depends on the runner's **Assignment**:

| Value | Who may assign |
|---|---|
| `machine` | The default, also for runners registered before this setting existed: the machine's value applies ([Machines](/configuration/machine#who-may-assign-this-runner)). |
| `allow` | Anyone who can view the runner. |
| `forbid` | Nobody else, administrators included. |

Only the owner changes it, in the web UI on the runner's **Settings** tab; the Identity card shows the value in force and its source. The CLI never writes it. Pickers offer only runners you may assign; a refused save says `Runner <label> cannot be assigned: its owner <owner> forbids assignment by others (<source> setting).` A [team host](#run-a-runner-for-a-team) needs `allow` before others can assign its runners.

## Command reference

[bakers runner](/cli/runner) covers every `bakers runner` option.
