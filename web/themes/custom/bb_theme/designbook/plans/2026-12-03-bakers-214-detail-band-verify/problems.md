# Problems

- The actual capture `e237007a9c1b22b6/87a9875dbf4d3409` is three regions (header, band, inspector). A whole-page subject exceeds the 64 KB package limit of `reference prepare`.
- `capture-image` writes 1440×900 viewport images even with a region selector, so the pixel diff also covers content outside the region. The diffs (85% and 96%) are dominated by the reference's different sample content (GAIA) and the band surface tint; the triage reads the regions by eye.
- `_debo verify score` is not reachable through `provision_exec designbook`. By the outtake formula the score is 7 (seven minor issues, issue-101 to issue-107).
- Band height, measured in the static Storybook at 1440 px: 156 px (flow 26, summary 42, links 62), inside 150±10.
