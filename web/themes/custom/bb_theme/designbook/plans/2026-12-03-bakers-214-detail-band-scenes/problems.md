# Problems

- Only `write-scene ticket-detail` is done here. Each later task's result failed `plan done` with "sibling scenes do not match the frozen baseline": a design-screen plan may change one scene against its frozen file. The other eight scenes were written by one-scene plans built from the file as it then stood:
  - `2026-12-03-bakers-214-band-long-handoff`
  - `2026-12-03-bakers-214-band-reviews-reviewer`
  - `2026-12-03-bakers-214-band-reviews-draft`
  - `2026-12-03-bakers-214-band-pending-reviews`
  - `2026-12-03-bakers-214-band-reviews-rejected`
  - `2026-12-03-bakers-214-band-intervention`
  - `2026-12-03-bakers-214-band-intervention-cancel`
  - `2026-12-03-bakers-214-band-ticket-cancel`
- `ticket-detail (reviews: accepted)` keeps its plain-text "claimed by" sub-line. It embeds `bb_comment.review.teaser`, an expression mapping (the tag is derived from `type`, the link is built from `id`), which no binding snapshot can declare, so plan build rejects the scene.
