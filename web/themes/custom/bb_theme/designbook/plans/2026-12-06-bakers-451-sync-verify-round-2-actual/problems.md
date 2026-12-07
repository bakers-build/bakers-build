# Execution problems — extract-reference (role actual) / sync-verify round 2

| When | Step | Task | Title | Why | Attempted correction |
|---|---|---|---|---|---|
| 2026-12-06T15:40:00Z | intake | capture-location | source identity | The source identity is `http://localhost/bakers/ticket/bb-142`, the URL the provision wrapper renders, not round 1's ddev hostname. That gives a new id (`6741836ddc6fbc28`, previously `0962c3213bfe11bf`). | None needed; the revision observes the same page as north-lead. |
| 2026-12-06T15:40:00Z | intake | locators | inspector | The live inspector changed structure. Properties, Links and Relations are now `form > section:nth-of-type(1..3)`; Code and Billing are `details:nth-of-type(1..2)`; there is no Related disclosure. | Locators were re-confirmed with `reference inspect` and the directory was resolved again (draft `4f5fd91f9b3568b5` discarded unpublished). |
