# Delivery

Commit scoped work under project conventions. Use [forge](forge.md) to push and create/update MR;
MR title/description carry no bakers.build reference. Before coding handoff persist its verified
URL, also when staying working: unless present, `bakers_ticket_update` with ticket/`links_add` and
**no state**. Verify MR and existing links in the result; failure/uncertainty blocks handoff
([write recovery](write-recovery.md)).
Resolve applicable checks before claiming GREEN.

For review supply confirmed scope, pinned base/head diff, environment and [results](results.md).
Reuse evidence under that contract; record added checks and independent verdict in ticket.
