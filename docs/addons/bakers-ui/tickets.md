# Tickets in the terminal

Follow, answer and freeze tickets with the CLI. Use a signed-in connection with ticket access. The agent route is in [Daily work](/get-started/#after-your-first-ticket).

## Read a ticket

The terminal UI's Overview tab leads with the latest `summary`:

```sh
bakers ui <identifier>
```

`bakers ui <identifier> | cat` prints the same sections as text. The full record with its 2 newest comments and an index of all of them, through the `bakers_ticket_read` tool that every agent run starts with. Its `types` input narrows the comments to the newest per named type, so a run reads its handoff comments in the same call; `bakers_comment_read` returns the others:

```sh
bakers tools tool_api__bakers_ticket_read --data '{"ticket":"<identifier>"}'
```

## Runs

A run is one execution attempt for a ticket state: a claim, a worktree and an agent session hosted by the configured executor. A state may have retries. The ticket's **Runs** tab lists them; `Enter` opens one with its log and footprint (tokens, turns, tool calls), and `x` on that run detail cancels a `claimed` or `running` run. The list rows themselves only open.

| Run state | Meaning |
|---|---|
| `claimed` | lease granted, agent not started |
| `running` | agent session is up |
| `done` | the state write retired the run |
| `expired` | the lease ran out before the agent started; the ticket is claimable again |
| `failed` | dispatch failed (for example, a worktree or executor error); lifecycle-hook failures alone are logged best-effort; the cause is in the run's error log |
| `cancelled` | a person cancelled it in the terminal UI or on the ticket page, a person or agent cancelled it with the `bakers_run_cancel` tool, or the ticket's runner changed; the runner stops the agent on its next tick; the ticket page, the tool and a runner change put the cause in the run's error log |

One `bb_activity` row per event: `created`; `status_changed` with the step's summary and any closed run and its runner; `claimed` for the first run outside qualification only; `run_ended` for a `failed`, `expired` or `cancelled` run; `assigned`, `review_requested` and `review_completed` when the assignee changes, a ticket with reviewers becomes ready to test (or gains a reviewer while it is), or a review is submitted (they can also be [mailed to you](/configuration/guides/get-emails-about-ticket-activity)). Later claims, unchanged saves, heartbeats and `done` runs add none. Visibility follows ticket view.

```sh
bakers tools tool_api__bakers_activity_list --data '{"ticket":"<identifier>","limit":20}'
```

Pass `project` (identifier prefix or UUID) instead of `ticket` for a whole project's feed, and `offset` with the returned `next_offset` for the next page. Clients cannot write these rows. The tool reference is [bakers tools](/cli/tools).

## Answer a waiting agent

Open the active run in the [client hosting it](/get-started/use-your-client) and answer in that agent session. For herdr-cli, use `herdr tab list`; herdr-app and Orca have their own terminals.

A quiet run may be working or waiting: inspect its session and error log. Ticket comments become context for the next run; they do not automatically answer an already waiting agent.

## Freeze a ticket

```sh
bakers tools tool_api__bakers_ticket_update --data '{"ticket":"<identifier>","frozen":true}'
```

In the terminal UI, press `f` on the ticket; `"frozen":false` or `f` again releases it. To stop one runner, use `bakers runner stop`; this does not set ticket freeze flags or stop every runner on a machine.

Freezing ends the ticket's active run: the server cancels it with the note `frozen by <account>`. The runner that holds the ticket's worktree notices the change on its next poll and:

- stops the cancelled run's agent and keeps the worktree;
- runs the [`on_freeze` hook](/provision/add-lifecycle-hooks#when-each-hook-runs) once in that worktree;
- stops the ticket's VM, if its runtime has one, and keeps its disk; a failed stop is retried on every poll;
- marks the worktree's herdr workspace with the display-only token `bb_frozen`, and clears it on unfreeze.

herdr shows the token in its left-hand sidebar once a row names it. Add it to `~/.config/herdr/config.toml`:

```toml
[ui.sidebar.spaces]
rows = [["state_icon", "workspace", "$bb_frozen"], ["branch", "git_status"]]
```

A ticket without a worktree on that machine gets no hook and no marker. The runner records the frozen tickets it has seen in `.bakers/<config name>.frozen.json` beside its config, so a restart or a one-shot `bakers runner once` does not repeat `on_freeze`, and a ticket unfrozen while the runner was down still gets its `on_resume`.

A frozen ticket holds no place on its machine. After unfreezing it needs a free one again; `on_resume` runs at its next run, before `before_run`, when the VM is up and the worktree is still the same. Closing or reassigning a frozen ticket runs no `on_resume`. A runner follows its first 50 frozen tickets; any beyond that get no hooks, and an hourly check stops their VM. The server records the freeze time in `frozen_at`; clients cannot write it.

## Restart a ticket

A ticket whose runs fail in a row waits before the next attempt, typically because the environment did not start (DDEV, credentials, the host): 2 minutes after the first failure and 10 minutes after the second, so a short outage heals by itself. The third failure in a row **parks** it: runners skip it until someone fixes the cause and restarts it. While it waits, its Stall reads `failing` with the time of the next attempt, and `bakers ui` lists it as `retry at`; a parked ticket shows `failing` without a time. A run that does not fail resets the count, and a restart lifts the wait or the park at once.

**Restart runs** in the Properties footer (`r` in `bakers ui`) restarts an open ticket that is not frozen while its newest run is `claimed`, `running` or `failed`, parked or not. Its dialog names the runs; **OK** cancels them and **Cancel** closes without a change. Through the tools, list the runs and cancel them:

```sh
bakers tools tool_api__bakers_run_list --data '{"ticket":"<identifier>","restartable":true}'
bakers tools tool_api__bakers_run_cancel --data '{"runs":["<run uuid>"],"reason":"environment fixed"}'
```

A restart sets those runs to `cancelled`; a cancelled run counts neither as active nor as a failure, so the next claim gives the ticket one fresh run. Every run stays with its error log, and the reason is appended as `cancelled by <you>: <reason>`. Restart needs update access to the ticket and its runs. New failures count from one again; the third in a row parks the ticket again.

## Blockers, parents and branches

- **Blocked by.** A ticket is not dispatched while any ticket in `blocked_by` is open.
- **Parent.** A sub-ticket's base branch is its parent's branch; otherwise it is the project's default branch. It is computed, never set.
- **Carrier ticket.** To base several tickets on a long-lived branch, create one ticket whose `branch_name` is that branch (writable only at creation) and hang the real tickets under it.

Every ticket runs the one workflow `bb_work`. A shipment or a verification is a ticket with the type `ship` or `verification` and its recipe.
