# Code changes per area

Call the runner tool `code_changes` ([tools](tools.md)) before publishing `review`. It counts the
branch per area, replaces the ticket's `code_changes.` metrics and returns commit, base and a
finished table. Pass its numbers on unchanged; write no metric yourself.

1. The commit differs from the reviewed head: `forge_push`, then call again.
2. `review`: commit, base and table, copied under `### Code changes`.
3. `summary`, *Outcome*, one line: total files, lines added and deleted, commit and base.

"No code change": omit both. "Not stored on the ticket", a tool error or no such tool: one line with
the reason in *Problems*, then go on.

The numbers inform only: they justify no finding, verdict, rating or gate.
