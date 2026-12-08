# Problems

## sync — ticket-detail (not run)

- The task's import command is `drush config:import --partial -y --source=/var/www/html/config/sync`.
  This run reaches the site only through the fixed `provision_exec` keys, and none of them runs drush.
- No config unit needs it. The existence filter found every unit of the ticket scene already present
  (`core.entity_view_display.bb_ticket.bb_ticket.full` exists). The branch also changes no file under
  `config/`, `recipes/` or a module's `config/`, so the import would apply nothing.
- What AC3 asks (a bare ticket title, without the `<ID> · ` prefix) is PHP, not config. It is the route
  title callback `BbTicketDetailController::title()`, and `sync-verify` checks it on the live page.

## outtake — ticket-detail (not run)

The outtake depends on the sync task above.
