# Problems

- polish-issue-004: the issue text asked for the chip and a right-aligned position on one line.
  The scene now carries the chip (issue-009), but `active-filters` places the position beneath
  the chips, left-aligned, by a recorded human decision (component header comment, tickets
  section spec), and the app renders it so. The gap above the table remains; recompare
  issue-r1 measures it. Revisiting that placement is a design decision, not a scene fix.
