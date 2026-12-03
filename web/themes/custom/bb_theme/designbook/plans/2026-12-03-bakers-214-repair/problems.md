# Problems

- capture: the wrapper's `capture-image` writes only into a reference revision, so both recaptures went through a throwaway revision and were moved to the declared `stories/<id>/screenshots/` paths; the throwaway revision was removed.
- capture: the tasks declare `selector: ""`, but a full-page shot includes the shell; the captures use the baselines' locators instead (`body > div:nth-of-type(5) > div` for the list, `… > main` for the run page) so the cells correspond.
- validate data: fails on `bb_ticket` `state_icon_formatted` (no base field `state_icon`), already on origin/main since 0f5e417c6; the new run 8 and activity record 8 add no errors.
- Not repaired, by finding: issue-008 (state tone) — the app deliberately renders a ticket's state badge `neutral` and carries the state colour on the row rail (`TicketStateCellFormatter`), so toning the sample would make the scene disagree with the app. issue-011 (conductor label) — `cw · framework` is the conductor's sample label used by seven data and scene files and the D7 baselines; the Figma name is a sample value, not a design property.
- Out of scope (component work, follow-up tickets): issue-001..006, 009, 010, 014..017, 019. Exempt or accepted: 012 (D6), 018 (D10), 021 (D21), 022..024, 026 (planned table change), 013/020 (dimension notes).
