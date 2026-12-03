# Conductor reassignment and worktrees

- **Status:** Accepted 2026-12-03. Implementation in two follow-up tickets (see [Follow-ups](#follow-ups)).
- **Scope:** what happens to a conductor's worktree, its DDEV project and its unpushed work once the
  ticket is assigned to another conductor. No product code.
- **Decision (cw, 2026-12-03):** D1–D6 below, a combination of option A (reap a clean tree that left
  the conductor) with option B (remember own worktrees until it is safe), made safe by an automatic
  handoff of the cancelled run instead of a manual handoff step (option C).

## Current behaviour (verified on `next`)

- The reap list is scoped to the reaping conductor: `fetchUncleanedTickets(id)` loads only closed
  tickets whose `conductor_id.conductor_id` equals `id`
  (`bakers-cli/addons/remote-drupal/src/index.ts`). A ticket that moved to another conductor never
  reaches the old conductor's reaper.
- The worktree path the reaper tears down comes from the ticket's **latest** run's `worktree_path`, so
  after a reassignment it is the new conductor's worktree.
- `cleaned_up` is one boolean per ticket (`web/modules/custom/bb_core/src/Entity/BbTicketFieldMap.php`);
  `bb_run` has no cleanup flag. The new conductor's reap sets it, and nothing points to the old worktree.
- A conductor change cancels the runs still active on another conductor (`BbTicket::postSave()`), so
  an active run's uncommitted work stays on the old machine.
- Setting a conductor fills an **empty** assignee with its owner; an assignee already set is kept
  (`BbTicket::deriveAssigneeFromConductor()`).

These texts claim the reap covers reassignment and contradict the code above:

- the `UncleanTicket` docblock in `bakers-cli/conductor/src/plugins/remote.ts` ("NOT scoped to a
  conductor's machine_id … whose `conductor_id` was reassigned");
- the `conductor clean` help in `bakers-cli/conductor/src/commands/conductor.ts` ("… or reassigned");
- `docs/cli/conductor.md` (`clean` "… or the ticket was reassigned");
- `docs/configuration/project/conductors-and-variants.md` ("… was restarted or was reassigned").

## Decisions

- **D1 Assignee follows the conductor.** Changing the conductor always sets the assignee to the new
  conductor's owner. Changing only the assignee keeps the conductor.
- **D2 Handoff of the cancelled run.** The server still cancels the run. When the old conductor
  finalizes a run whose ticket now belongs to another conductor, after killing the run's processes it
  commits a dirty tree (`git add -A`, `git commit --no-verify -m "wip: handoff from <conductor>"`),
  pushes the ticket branch if it is ahead, then closes the run. If the push fails it closes the run
  anyway, writes command, output, SHA, machine and path to the run's error log and keeps the
  worktree. No fallback branch, no retry, no force push.
- **D3 Claim guard.** A ticket is not claimable while it has an unclosed cancelled run of another
  conductor that is online. An offline conductor is not waited for.
- **D4 Per-run cleanup.** A new boolean `bb_run.cleaned_up` (an update hook sets it TRUE on existing
  runs). Each reap pass, a conductor loads its own closed runs with `cleaned_up` FALSE and a
  `worktree_path` whose ticket is closed or assigned elsewhere. Clean tree and nothing unpushed: run
  `after_done`, remove the worktree, set the flag on all its runs of that ticket. Otherwise keep the
  worktree, retry next pass, and list it as kept in `bakers conductor clean`. Unpushed work is never
  deleted, also at `done` or `cancelled`. The ticket's `cleaned_up` keeps today's meaning for the
  current conductor.
- **D5 Return to the original conductor.** Reuse the worktree if it is still there and fast-forward
  it from the remote. A diverged branch is recorded in the run log and not merged. An absent worktree
  is created as usual.
- **D6 Local links.** Published comments are not rewritten. On a conductor change the server adds a
  ticket note naming the old conductor and machine: earlier preview links and `assets-ai/` evidence
  are local to it.

## Scenarios

| # | Case | Behaviour | Why |
|---|---|---|---|
| 1 | Clean tree, nothing unpushed | Reaped on the old conductor's next pass: `after_done` (for example `ddev delete`), worktree removed (D4). | Nothing to lose; the DDEV project frees RAM and disk now, not at `done`. |
| 2 | Unpushed commits or uncommitted changes | The work is committed and pushed by D2 when the run is finalized; then case 1. If the push fails, or the work arose outside a run, the worktree is kept and listed by `conductor clean` (D4); a failed push is also in the run's error log (D2). | No data loss: deletion needs a clean, pushed tree. |
| 3 | Reassignment during an active run | The server cancels the run; the old conductor hands off its work (D2); the new conductor waits for that while the old one is online (D3). | The new owner starts from the old run's work instead of an empty branch. |
| 4 | The ticket returns to the original conductor | Reuse and fast-forward; diverged: recorded, not merged; absent: created (D5). | Keeps the DDEV project and local state when it is still there, never merges silently. |
| 5 | Machine-local preview links and evidence in comments | Not rewritten; a ticket note marks them as local to the old machine (D6). | Rewriting published comments changes the record; a note tells the new owner at the point of change. |

## Rejected options

- **A alone (reap on reassignment):** deletes nothing unpushed but strands it: the new owner never
  gets the work and the old worktree stays forever.
- **B alone (reap at terminal state):** the old DDEV project holds RAM and disk until the ticket is
  `done`, which may be weeks.
- **C (a handoff step before the conductor may change):** blocks a simple reassignment on the old
  machine being online and on a person running the step. D2 does the handoff automatically instead.
- **D (manual only):** is today's behaviour, which produces the orphans this record addresses.

## Follow-ups

- **BAKERS-446** (server): D1, D3, `bb_run.cleaned_up` with its update hook, D6.
- **BAKERS-447** (conductor, blocked by BAKERS-446): D2, the D4 reap over own runs, D5, and the four
  contradicting texts listed above.

Open for BAKERS-447: whether the conductor process (not the agent) holds forge push credentials at
finalize. A killed agent may leave half-done edits in the WIP commit; the next run sees them and a
squash merge drops the commit.

## Listing

No page or index lists `docs/decisions/*`: the manual excludes the directory
(`SRC_EXCLUDE` in `docs/.vitepress/manual.mjs`), so this record is listed nowhere else.
