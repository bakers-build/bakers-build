# Execution problems — sync-to

| When | Step | Task | Title | Why | Attempted correction |
|---|---|---|---|---|---|
| 2026-12-08T10:09:58Z | transform | transform | core.entity_view_mode.bb_ticket.inspector | `plan done` runs the validator `drush designbook:config-validate`; the site answers "There are no commands defined in the \"designbook\" namespace" (no Designbook Drupal module in `web/modules` or `core.extension`). | None inside the sealed plan: the validator is fixed in the contract. File written to `config/sync/`; proven instead by `tests/config-sync/check-config-sync.sh` and a fresh `existing-config-fresh` install. |
| 2026-12-08T10:09:58Z | transform | transform | core.entity_view_display.bb_ticket.bb_ticket.inspector | Same validator, same missing `designbook` drush namespace. | Same as above. |
| 2026-12-08T10:09:58Z | transform | transform | views.view.ticket_comments | Same validator, same missing `designbook` drush namespace. | Same as above. |
| 2026-12-08T10:09:58Z | transform | transform | views.view.ticket_runs | Same validator, same missing `designbook` drush namespace. | Same as above. |
| 2026-12-08T10:09:58Z | transform | transform | views.view.activities | Same validator, same missing `designbook` drush namespace. | Same as above. |
| 2026-12-08T10:09:58Z | sync | sync | import ticket detail tabs config | `drush config:import --partial` has no provision key in this run (no free drush command), and the transforms it imports stay pending. | Config applied by a fresh `existing-config-fresh` install from `config/sync/` instead. |
| 2026-12-08T10:09:58Z | outtake | outtake | ticket detail tabs sync summary | Depends on the pending transform results. | None; summary reported in the ticket's coding comment instead. |
