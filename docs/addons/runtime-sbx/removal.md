# sbx sandbox removal

How the runner removes sandboxes of the [sbx runtime](/addons/runtime-sbx), and what to do when it cannot.

## When

- **The ticket closes** (done or cancelled). The runner runs `after_done`, backs up unpushed
  commits, then removes the worktree and the sandbox. A worktree that cannot be removed does not
  keep the sandbox.
- **Sweep:** at start and every hour, the runner removes leftover sandboxes of closed tickets of its
  project whose teardown is finished, and warm-up sandboxes no warm-up uses. It keeps a sandbox
  whose ticket is open, has an active run or cannot be read, one made for another worktree, and one
  with a running `sbx exec`.
- **Another runner's ticket:** a closed ticket is torn down by the runner it is assigned to; until
  that is done, no other runner removes its sandbox. If that runner is gone for good, or the ticket
  has none, remove the sandbox by hand.
- **By hand:** `sbx rm -f <name>`. The next run creates a new one.

## Unpushed commits

Commits in the ticket's run clone that are on no remote are kept first, as the
local branch `backup/<ticket>-run` in the project checkout. An existing backup is never
overwritten; further commits go to `backup/<ticket>-run-2`, and so on. A squash-merged ticket can
get one too. If the backup fails, worktree and sandbox both stay. Delete a backup you do not need
with `git branch -D backup/<ticket>-run`.

## Retries

A failed step is retried after 1 minute, then 2, 4 and so on, up to every hour. The first
three failures are warnings in the runner log; the third is also noted on the ticket's last run.
A restarted runner starts over and may report again. If sbx is configured but cannot start, closed
tickets wait in the same way.

## `sbx rm` fails

For example with `500 Internal Server Error: failed to fully delete`: run `sbx rm -f <name>`
yourself. If that fails too, run `sbx daemon restart` while no sandbox is in use (it stops them
all), then remove it again.

## Older sandboxes made with `--clone`

They are never removed for you: their commits exist only inside. A new run on such a ticket is held. The
report names the command that saves them as local branches and removes the sandbox.

## Playground sandboxes

The playground's `teardown` removes them. If the worktree of an old playground is
already gone, nothing shows whom its sandboxes belong to: find them with `sbx ls` and
remove them with `sbx rm -f <name>`.
