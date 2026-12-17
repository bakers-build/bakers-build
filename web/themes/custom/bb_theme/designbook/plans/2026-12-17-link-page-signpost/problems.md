# Execution problems — design-component

| When | Step | Task | Title | Why | Attempted correction |
|---|---|---|---|---|---|
| 2026-12-17T00:20:00Z | validate | validate | link scenes | `storybook check` returns `ok: false` for every story, unchanged ones included: the preview head loads Drupal's scripts from cdn.jsdelivr.net, which this sandbox cannot reach (`ERR_CERT_AUTHORITY_INVALID`). No missing font, no other console error. | None possible inside the plan. The seven scenes were rendered in Chromium from the static build instead. |
