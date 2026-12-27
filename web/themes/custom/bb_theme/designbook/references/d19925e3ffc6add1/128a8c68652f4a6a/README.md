# My time: review a time proposal

Eleven desktop screens captured from Figma. Read them through `reference query`, not by opening the JSON.

| Screen | Subject | State |
|---|---|---|
| [Week with an open proposal; save or discard each day](https://www.figma.com/design/sr31HfHNWbCeNsxvXbt4wv?node-id=1309-3646) | `time-week-proposal` | `proposal-open` |
| [One day of the proposal saved](https://www.figma.com/design/sr31HfHNWbCeNsxvXbt4wv?node-id=1309-4166) | `time-week-day-saved` | `day-saved` |
| [One day discarded, with Undo](https://www.figma.com/design/sr31HfHNWbCeNsxvXbt4wv?node-id=1309-4681) | `time-week-day-discarded` | `day-discarded-undo` |
| [Several entries in one cell](https://www.figma.com/design/sr31HfHNWbCeNsxvXbt4wv?node-id=1309-5196) | `time-week-multiple-entries` | `multiple-entries-cell` |
| [Proposal that spans two weeks](https://www.figma.com/design/sr31HfHNWbCeNsxvXbt4wv?node-id=1309-2007) | `time-week-two-weeks` | `proposal-two-weeks` |
| [Saving failed](https://www.figma.com/design/sr31HfHNWbCeNsxvXbt4wv?node-id=1309-2530) | `time-week-save-failed` | `save-failed` |
| [After saving, week not submitted](https://www.figma.com/design/sr31HfHNWbCeNsxvXbt4wv?node-id=1309-1012) | `time-week-saved` | `week-saved-not-submitted` |
| [Edit a proposed entry in the modal](https://www.figma.com/design/sr31HfHNWbCeNsxvXbt4wv?node-id=1309-428) | `time-entry-dialog` | `edit-entry-dialog` |
| [Invalid duration in the modal](https://www.figma.com/design/sr31HfHNWbCeNsxvXbt4wv?node-id=1309-3061) | `time-entry-dialog-error` | `edit-entry-dialog-error` |
| [Edit several entries of a cell in the modal](https://www.figma.com/design/sr31HfHNWbCeNsxvXbt4wv?node-id=1309-5720) | `time-entries-dialog` | `edit-multiple-entries-dialog` |
| [Confirm discarding the proposal](https://www.figma.com/design/sr31HfHNWbCeNsxvXbt4wv?node-id=1309-1472) | `time-discard-dialog` | `discard-proposal-dialog` |

## Intent (from the design note)

- A card above the table says that a proposal is open, how much it holds, for which days, and that nothing is booked yet. `Discard proposal` sits there.
- Proposed cells are dashed, recorded cells are solid. There is no separate colour.
- The day header shows the sum and the scheduled hours. A dot marks today.
- Rows name the ticket title, key, project and customer.
- A click on a cell opens the app's centred modal (720 px). There is no side panel.
- Saving records the week with its proposal. Submitting is a separate step afterwards.
- Discarding the whole proposal asks once for confirmation.

## Not checked against the code (from the design note)

- `Remove entry` in the modal for a proposed entry.
- The confirmation before discarding: the code discards at once.
- Scheduled hours per day in the day header, and the source shown in the modal.
- Whether `/time/submission/<uuid>` is dropped and the proposal links straight to the week.

Customers, projects, tickets and times are invented.
