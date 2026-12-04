# Plan: repair
<!-- digest: 25ee9015dbcd386a795c6136ed3c2d8abc0d34187fefa694395928e8b7a2bb80 -->

## Schemas
```yaml
definitions:
  Issue:
    type: object
    required:
      - severity
      - description
    properties:
      id:
        type: string
      story_id:
        type: string
      checkKey:
        type: string
      severity:
        type: string
        enum:
          - critical
          - major
          - minor
      description:
        type: string
      file_hint:
        type: string
      check:
        type: string
      source:
        type: string
      details:
        type: string
      properties:
        type: array
        items:
          type: object
          properties:
            property:
              type: string
            expected:
              type: string
            actual:
              type: string
  Screenshot:
    type: object
    title: Screenshot
    description: |
      Atomic capture descriptor — one rendered image, identical shape on the reference (baseline) and story sides. Identity is (element, state, breakpoint). The on-disk filename is derived: `<breakpoint>--<element>--<state>.png`.
    required:
      - element
      - state
      - breakpoint
      - selector
    properties:
      element:
        type: string
        description: |
          Stable label for the comparison subject, used in filenames and scores. Name the rendered surface, not the capture area: entity stories use `entity-<entity_type>-<bundle>-<view_mode>` (for example `entity-paragraph-signage-full`, where `full` is the view mode), scene regions use names such as `scene-header` or `scene-footer`, and components use `component-<name>`. Use `selector: ""` to capture the isolated story root; do not encode that capture mode as `id: full`. A trailing `full` in an entity id is valid when it is the entity view mode.
      state:
        type: string
        description: rest | interaction-state name
      breakpoint:
        type: string
        description: |
          Viewport breakpoint identifier from `design-tokens.yml` (sm, md, lg, xl, ...). Determines the viewport width for capture/verify operations.
        examples:
          - sm
          - md
          - lg
          - xl
      threshold:
        type: number
        minimum: 0
        maximum: 1
        description: Maximum differing-pixel ratio accepted by this planned check; set during intake.
      selector:
        type: string
        description: |
          CSS selector for THIS side's capture; "" ⇒ isolated root / full. Reference side uses the Reference element's selector, story side uses the StoryMeta element's selector — context (which meta) disambiguates.
  StoryId:
    type: string
    description: |
      CSF story id (`sanitize(title)--sanitize(name)`). `sanitize` lowercases and turns spaces, slashes and other non-alphanumerics into `-` (CSF `toId`).

      SDC component stories: derive from frozen identity namespace + group + component + variant (see designbook-drupal `sdc-components` story-address rule). Example: `test-integration-drupal-shell-header--default`.

      Vue component stories: derive from title `Components/<Human Name>` (see designbook-vue `vue-components` story-address rule). Example: `components-book-card--default`.

      Scene files (`*.scenes.yml`): each scene export uses title `<group>/Scenes` and the scene display name, so the id is `sanitize(<group>/Scenes)--sanitize(<scene>)`. The stem is the `group` field, not the section file `id`. Example: group `Designbook/Sections/Wayfinding`, scene `signage` → `designbook-sections-wayfinding-scenes--signage`. The overview entry (section files only) uses title `<group>` and name `Overview`, so the id is `sanitize(<group>)--overview`. Example: group `Designbook/Sections/Wayfinding` → `designbook-sections-wayfinding--overview`.

      Entity stories use their own title prefixes. Copy retained ids from the live index when unchanged.
    examples:
      - test-integration-drupal-shell-header--default
      - test-integration-drupal-action-button--primary
      - components-book-card--default
      - designbook-sections-wayfinding-scenes--signage
      - designbook-sections-wayfinding--overview
  FrozenObservationQuery:
    type: object
    title: Bound observation cell
    additionalProperties: false
    required:
      - reference
      - package
      - subjects
      - states
      - views
      - fingerprint
    properties:
      reference:
        type: string
        description: Absolute directory of the published revision.
      package:
        type: string
        enum:
          - component
      subjects:
        type: array
        minItems: 1
        maxItems: 1
        items:
          type: string
        description: Exactly one observed subject for this comparison.
      states:
        type: array
        minItems: 1
        maxItems: 1
        items:
          type: string
        description: Exactly one observed state for this comparison.
      views:
        type: array
        minItems: 1
        maxItems: 1
        items:
          type: string
        description: Exactly one native view
        explicitly mapped to the other side.: null
      fingerprint:
        type: string
        pattern: ^[a-f0-9]{64}$
        description: Fingerprint returned by reference prepare.
  BreakpointId:
    type: string
    description: |
      Viewport breakpoint identifier from `design-tokens.yml` (sm, md, lg, xl, ...). Determines the viewport width for capture/verify operations.
    examples:
      - sm
      - md
      - lg
      - xl
  ElementId:
    type: string
    description: |
      Stable label for the comparison subject, used in filenames and scores. Name the rendered surface, not the capture area: entity stories use `entity-<entity_type>-<bundle>-<view_mode>` (for example `entity-paragraph-signage-full`, where `full` is the view mode), scene regions use names such as `scene-header` or `scene-footer`, and components use `component-<name>`. Use `selector: ""` to capture the isolated story root; do not encode that capture mode as `id: full`. A trailing `full` in an entity id is valid when it is the entity view mode.
  CompareArtifact:
    type: object
    title: Compare Artifact
    description: |
      Structured result of one screenshot compare check. One item is emitted per `(breakpoint, element, state)` triple so outtake can summarize visual review without rerunning capture or compare.
    required:
      - story_id
      - breakpoint
      - element
      - passed
    properties:
      story_id:
        $ref: '#/definitions/StoryId'
      breakpoint:
        $ref: '#/definitions/BreakpointId'
      element:
        $ref: '#/definitions/ElementId'
      state:
        type: string
        default: rest
        description: Interaction state compared (see `#/CaptureState`). `rest` = default.
      passed:
        type: boolean
        description: True when this compare check passed within its configured threshold.
      diff_path:
        type: string
        description: Path to the diff/report artifact for this check when one was written.
      screenshot_path:
        type: string
        description: Path to the captured Storybook screenshot used in the compare.
      reference_path:
        type: string
        description: Path to the reference screenshot used in the compare.
      diff_percent:
        type: number
        description: Measured visual deviation ratio for this check when available.
      severity:
        type: string
        enum:
          - pass
          - minor
          - major
          - critical
        description: |
          Deterministic severity from the compare-images CLI, derived from pixel ratio, spatial extent, and dimension drift together. Carried onto the artifact so outtake scores by severity, not pixel ratio alone — a small but widely-spread shift (low diff_percent, high extent) still lands as `major`/`critical` here.
```

## Context
### task:polish (task, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook/design/tasks/polish.md)
````
---
name: designbook:design:polish
title: Polish {{ issue.id }}
description: '{{ issue.description }}'
trigger:
  steps:
    - polish
priority: 50
params:
  type: object
  required:
    - issue
  properties:
    issue:
      type: object
      $ref: ../schemas.yml#/Issue
    design_tokens:
      path: $DESIGNBOOK_DATA/design-system/design-tokens.yml
      type: object
---

# Polish

Fixes a single consolidated issue from the triage stage. Each polish task receives one issue with actionable description and concrete values.

## Parameters from the repair intake

| Field | Description |
|---|---|
| `issue.id` | Issue ID (e.g. `issue-001`) |
| `issue.story_id` | Story identifier |
| `issue.checkKey` | Check key (e.g. `sm--header`, `xl--markup`) |
| `issue.severity` | `critical` or `major` |
| `issue.description` | Actionable work instruction from triage |
| `issue.file_hint` | Primary file to edit |
| `issue.properties` | Array of `{property, expected, actual}` (extraction issues) |

## Step 0: Inspection (Before Any Fix)

Before applying any fix, inspect what exists:

1. **Read the component files** referenced by `issue.file_hint` and any related templates
2. **Read the scene YAML** associated with the affected story (`issue.story_id`)
3. **Open the Storybook URL** and verify current rendering state — understand what the issue looks like before changing code

Only proceed to the fix after completing the inspection.

## Step 1: Understand the Issue

Read the `issue.description` — it contains:
- Which element is affected
- What properties need to change (with VON → NACH values)
- Which file to edit

If `issue.properties` array is present, use the concrete values directly.
If `issue.file_hint` is present, start there.

## Step 2: Rule Compliance Check

Before applying any fix, verify it does not contradict any loaded rules for the current stage.

## Step 3: Fix Code

Edit the file(s) to resolve the issue. Keep changes minimal and focused.

**Change scope:**

| In scope | Out of scope |
|----------|-------------|
| Component templates | `design-tokens.yml` (requires tokens workflow) |
| Scene definitions (`*.scenes.yml`) | Workflow configuration |
| Story files (`*.story.yml`) | Component schema structure |
| CSS framework output files | |

When CSS output values are changed to match the reference, the polish report MUST include a reconciliation note: "CSS output values adjusted — reconcile with `design-tokens.yml` via tokens workflow."

## Step 4: Mark Task Done

Mark the workflow task as done. The task status IS the issue status — no separate issue tracking needed.

## Output

```
## Polish: {{ issue.description }}

Fixed: {{ issue.description }}
File: {{ issue.file_hint }}
Changes: fontSize 14px → 48px, fontFamily 'Nunito Sans' → 'Inter'
```

````

### task:capture-storybook (task, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook/design/tasks/capture-storybook.md)
```
---
name: designbook:design:capture-storybook
title: >-
  Capture Storybook: {{ story_id }} ({{ screenshot.breakpoint }}/{{ screenshot.element }}--{{ screenshot.state
  }})
trigger:
  steps:
    - capture
    - re-capture
params:
  type: object
  required:
    - screenshot
    - story_id
  properties:
    screenshot:
      $ref: ../schemas.yml#/Screenshot
    story_id:
      $ref: ../../scenes/schemas.yml#/StoryId
    story_url:
      type: string
      resolve: story_url
      from: story_id
    design_tokens:
      path: $DESIGNBOOK_DATA/design-system/design-tokens.yml
      type: object
result:
  type: object
  required:
    - screenshot_file
  properties:
    screenshot_file:
      path: >-
        $DESIGNBOOK_DATA/stories/{{ story_id }}/screenshots/{{ screenshot.breakpoint }}--{{ screenshot.element
        }}--{{ screenshot.state }}.png
      submission: direct
      validators:
        - image
---

# Capture Storybook

One Storybook PNG at `screenshot.breakpoint` / `screenshot.element` /
`screenshot.state` from the resolved `story_url` iframe, at the token width
for that breakpoint.

```

### task:compare-screenshots (task, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook/design/tasks/compare-screenshots.md)
```
---
name: designbook:design:compare-screenshots
title: >-
  Compare Screenshots: {{ story_id }} ({{ screenshot.breakpoint }}/{{ screenshot.element }}--{{
  screenshot.state }})
trigger:
  steps:
    - compare
    - re-compare
params:
  type: object
  required:
    - screenshot
    - reference_query
    - actual_path
    - story_id
  properties:
    screenshot:
      $ref: ../schemas.yml#/Screenshot
    story_id:
      $ref: ../../scenes/schemas.yml#/StoryId
    reference_query:
      $ref: ../schemas.yml#/FrozenObservationQuery
    actual_path:
      type: string
      description: Exact absolute path of the actual screenshot declared by the predecessor capture task.
    design_tokens:
      path: $DESIGNBOOK_DATA/design-system/design-tokens.yml
      type: object
result:
  type: object
  required:
    - issues
    - compare_artifacts
  properties:
    issues:
      type: array
      items:
        $ref: ../schemas.yml#/Issue
    compare_artifacts:
      type: array
      items:
        $ref: ../schemas.yml#/CompareArtifact
---

# Compare Screenshots

Measured deviations between the bound source observation cell and the exact
actual screenshot produced by the predecessor capture task. The source cell may
use a different native subject, view and state identity from the actual render.
Every selected comparison produces one measured artifact and its complete issues.

## Result: issues

Visual deviations with the deterministic severity returned by the comparison.

## Result: compare_artifacts

One artifact per actual screenshot, preserving its identity, exact source and
actual image paths, measured deviation and severity.

```

### ctx:cli-surface (rule, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook/workflow/rules/cli-surface.md)
```
---
name: designbook-cli-surface
trigger:
  steps:
    [
      capture,
      capture-backend,
      capture-file,
      capture-image,
      compare,
      compare-observations,
      compile-css,
      create-data-model,
      create-sample-data,
      create-scene-file,
      create-tokens,
      create-vision,
      generate-css,
      generate-index,
      generate-jsonata,
      guard-css,
      map-entity,
      observe-figma,
      observe-storybook,
      observe-website,
      outtake,
      polish,
      polish-config,
      prepare-fonts,
      publish-capture,
      re-capture,
      re-capture-backend,
      re-compare,
      refresh-components,
      setup-storybook,
      sync,
      transform,
      triage,
      triage-config,
      validate,
      verify-install,
      write-component,
      write-config,
      write-scene,
    ]
---

# CLI command surface

`_debo` / `npx storybook-addon-designbook` is the command contract for every
workflow. Run the command. Its stdout and stderr are the spec: intake context,
schemas, instructions, status. Skill descriptions only fire the skill; they
are not the command surface.

Every intake's first command is `intake <id>`. Source dumps use
`_debo reference save --reference <dir> --url <url> --state <name> --session
<name>`. Screenshots use `_debo reference capture-image --reference <dir> --path
<png> --url <url> --selector <sel> --width <px> --session <name>` (optional
`--steps`, `--prelude`). Asset files use `_debo reference capture-file
--reference <dir> --path <rel> --url <absolute-http-url> --session <name>`.
Unpublished revisions are read with `_debo reference inspect`; a prelude is
fingerprinted with `_debo reference prelude`. A full matrix uses
`_debo capture matrix`. Story identity uses `_debo storybook check`.
`plan instructions` supplies the saved step. A nonzero CLI exit ends this
work with that exact message. Recover with `--help`, the intake context, or the
saved step instructions.

`packages/storybook-addon-designbook` is not a recovery path. When the work needs
a fact that `--help`, the intake context and the saved step instructions do not carry,
stop and name that missing fact in the report — the skills own it, so the gap is
the finding. Reconstructing it from the addon source, or from a stored artifact
opened off disk, publishes a guess in the place of an observation.

```

### ctx:playwright-capture (rule, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook/design/rules/playwright-capture.md)
```
---
name: designbook:design:playwright-capture
trigger:
  steps: [capture, re-capture, capture-backend, re-capture-backend, compare, re-compare, polish, polish-config]
---

# Screenshot capture

Write each declared PNG with `_debo reference capture-image --reference <revision-dir> --path <png>
--url <url> --selector <css-locator> --width <px> --session <name> [--steps <json>]
[--prelude <file>]`. Empty selector is the full page except on a
Storybook story, where the full subject is `#storybook-root`. `--steps`
reaches a non-rest state. A prelude makes the page observable before the
shot — dismissing consent, closing widgets, forcing lazy content.

A whole element × state × breakpoint matrix uses `_debo capture matrix
<meta.yml> --url <url> --out <dir>`. After template, scene or CSS writes,
restart with `_debo storybook start --force` before recapture.

Capture directly to the absolute screenshot path in the saved task
(`submission: direct`). Inspect the resulting image: the selected subject,
requested state and relevant overlay must be visible. On compare, recapture
and polish, a selector with no matches skips with a warning. Create the
output directory before the command. A nonzero CLI exit is the diagnosis.

```

### ctx:component-contract-index (rule, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook/design/rules/component-contract-index.md)
```
---
trigger:
  steps: [write-component, refresh-components, validate, design-component, polish]
  domain: components
---

# Component Contract Index

A single cross-cutting index for the constraints that govern component work across
its full lifecycle — creation, variant stories, entity mapping, and review/polish.
Each detailed constraint remains owned by its own rule file; this index exists so
that inventory and review tooling can cite a stable ID instead of re-deriving the
constraint from prose each time.

| ID | Contract |
| --- | --- |
| CCI-01 | [Variant transport](variant-transport.md): display variants are declared at the top-level `variants:` and never re-declared as a `variant`/`*_variant` prop. |
| CCI-02 | [Typed component boundary](typed-component-boundary.md): a component varies only through named typed props or declared variants — never through an open-ended styling prop. |
| CCI-03 | [Presenter composition](presenter-composition.md): the smallest existing component is reused before new markup is introduced; presenters map data, branch, loop, and compose components — they do not own visible markup. |
| CCI-04 | [Entity reference rendering](entity-reference-rendering.md): referenced entities render as their own render node in a slot, never inlined as child field values. |

Each owning rule file's own `trigger`/`filter` governs when it loads; this index
adds no additional activation condition beyond citing the stable ID. A project's
CSS-framework integration adds its own styling-utility contract under its own
`rules/` — this index does not duplicate framework-specific styling constraints.

These constraints apply at component creation, variant-story creation, entity
mapping, component/screen work, and final polish/review alike. The detailed
owner files load at their own declared triggers; this index is the discoverability
boundary across that full set of stages.

## Checks

| ID | Severity | What to verify | Where |
|---|---|---|---|
| CCI-05 | error | Every ID in this index's table links to a rule file that actually exists | design/rules |
| CCI-06 | warning | No contract listed here duplicates prose already owned by its linked rule file (this index only cites, it never re-states the constraint) | body |


```

### ctx:screen-compare (rule, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook/design/rules/screen-compare.md)
````
---
name: designbook:design:screen-compare
trigger:
  steps: [compare, re-compare]
---

# Screen Compare

Hard constraints for screenshot-based screen comparison. Applies both to the
regular compare stages used by design verification and final workflow review.
All browser interaction uses `playwright-cli`.

## Declared comparison inputs

Resolve the saved `reference_query` with `reference query --request <query-file>`.
Use the one returned capture's exact path; a native view or a selected frame need
not follow a breakpoint-based filename convention. Use `actual_path` from the
predecessor capture task's declared output. The saved source query and the task's
`screenshot` identity explicitly establish the correspondence between the sides.
Capture is a predecessor task; comparison consumes its exact result and cannot
recapture or select additional targets.

If either image is missing or unreadable, or the frozen query fails, block this
task. A missing comparison cannot pass. Published source metadata and evidence
remain unchanged.

A capture that aborted under
[authenticated-capture-parity.md](authenticated-capture-parity.md) leaves no
image for that cell; treat it exactly as a missing image above — block the
task, never derive `diff_percent` or `severity` from whatever file happens to
exist at the declared path.

## Measurement

Compare the declared files with:

```bash
npx storybook-addon-designbook compare-images --reference <ref.png> --actual <story.png> --diff <declared-diff.png>
```

Use `diff_percent`, `diff_path` and `severity` from the CLI output. It does not emit
`passed`; derive that field as `diff_percent <= screenshot.threshold`. Emit every
observed deviation as an actionable issue and one comparison artifact for each
declared screenshot. Write diff/report files only to declared output paths.

## Structural Dimension Drift

Before interpreting pixel diff quality, compare the reference screenshot dimensions with the Storybook screenshot dimensions for the same breakpoint and element.

When width or height differs enough to indicate missing or extra structure, emit an issue that names the dimension drift and treat it as a structural mismatch. Continue writing the normal diff artifact when possible, but do not let screenshot resizing hide missing landmark sections.

## Severity Is Measured, Not Judged

Severity is **computed by `compare-images`, not assigned by you** — that is what
makes the score model-independent (same screenshots → same score). The CLI returns
a `severity` derived deterministically from the measured signals:

- pixel ratio `diff_percent` (odiff, antialiasing-aware),
- structural `dimension_drift` (per-axis size difference),
- spatial extent (rows touched — catches a small-percentage but widely-spread
  shift that pixel ratio alone undercounts).

Use the returned `severity` verbatim — both on each check's issue and on the
matching `compare_artifact`. A check whose severity is `pass` emits no issue (the
`Issue.severity` enum has no `pass` value); it still emits its `compare_artifact`
carrying `severity: pass`. Your prose describes *what* differs and *where* (so
polish can act); it must not raise or lower the measured severity. The outtake's
`success_rate` folds severity in: `1 − max(effective_deviation)` across all checks,
where `effective_deviation = max(diff_percent, severity_floor[severity])` (floors
`pass → 0.0`, `minor → 0.05`, `major → 0.20`, `critical → 0.50`) — so a widely-spread
shift that pixel ratio alone undercounts still costs at least its severity floor.
Measured, not authored. (The exact band thresholds live in the CLI and are
calibrated there; do not re-derive them here.)

## Output Discipline

- Compare results must be based on an actual screenshot comparison, not only a
  prose judgment.
- Each compare task must emit one compare artifact entry alongside its issues.
- Missing compare artifacts reduce confidence and must be reflected in the
  emitted artifact and later outtake scoring.

````

## Steps

### Step: polish
Context: [ctx:cli-surface, ctx:playwright-capture, ctx:component-contract-index]

- [x] polish — polish-issue-006

  Instruction: task:polish

  #### Params
  ```yaml
  issue:
    severity: major
    description: 'ticket-list scene, State facet shows a multi-state filter: option_picker `filter-state` gets values [working, review, plan] and value_labels [Working, Review, Plan] (trigger reads "Working, Review +1"), aria_label "Filter by state. Currently Working, Review, Plan."; in its option_list the options working, review and plan are selected: true, qualification stays false. Rows: a new view.tickets sample record (id tickets_state_filter, record 1 in data/view.tickets.yml) equal to record 0 without the Qualification row (NWS-82, "Move the staging deploy onto the shared runner") in both `rows` and `table_rows`, same columns; the scene''s view node selects record: 1. Files: sections/tickets/tickets.section.scenes.yml (scene ticket-list only), data/view.tickets.yml.'
    file_hint: sections/tickets/tickets.section.scenes.yml
    source: visual
    details: 'Scene- and sample-fixable: the reference shows State filtered to three values.'
    story_id: designbook-sections-my-work-scenes--ticket-list
    check: desktop--parent-filter-multi-state
    id: issue-006
  ```

  #### Contract
  ```yaml
  outputs: {}
  ```

  #### Results
  <!-- done -->

- [x] polish — polish-issue-009

  Instruction: task:polish

  #### Params
  ```yaml
  issue:
    severity: minor
    description: 'ticket-list scene, bb_theme:active-filters above the table: facets [{field: State, operator: is any of, values: [Working, Review, Plan], remove_url: ''?''}] so the chip reads "State is any of Working, Review, Plan"; empty_label stays "My open tickets". collection-position meta becomes from 1, to 7, total 7, noun tickets. File: sections/tickets/tickets.section.scenes.yml (scene ticket-list only).'
    file_hint: sections/tickets/tickets.section.scenes.yml
    source: visual
    details: 'Scene-fixable: the chip follows from issue-006''s filter.'
    story_id: designbook-sections-my-work-scenes--ticket-list
    check: desktop--parent-filter-multi-state
    id: issue-009
  ```

  #### Contract
  ```yaml
  outputs: {}
  ```

  #### Results
  <!-- done -->

- [x] polish — polish-issue-004

  Instruction: task:polish

  #### Params
  ```yaml
  issue:
    severity: major
    description: 'ticket-list scene: with issue-009''s chip the active-filters row renders the chip and the right-aligned "1–7 of 7" position on one line instead of the empty-state caption block "My open tickets / 1–8 of 8 tickets"; no other change. Verify that the ~120px gap between the search toolbar and the table is gone. File: sections/tickets/tickets.section.scenes.yml (scene ticket-list only).'
    file_hint: sections/tickets/tickets.section.scenes.yml
    source: visual
    details: Scene-fixable through issue-009; no component change.
    story_id: designbook-sections-my-work-scenes--ticket-list
    check: desktop--ticket-list-after
    id: issue-004
  ```

  #### Contract
  ```yaml
  outputs: {}
  ```

  #### Results
  <!-- done -->

- [x] polish — polish-issue-001

  Instruction: task:polish

  #### Params
  ```yaml
  issue:
    severity: major
    description: 'ticket-list scene, Parent facet option_list (filter-parent): props heading "Parent tickets" and hint "↑↓ select · Enter apply · Esc close"; each parent option gets key (its identifier) and label without the "KEY · " prefix: {value: BB-100, key: BB-100, label: Designbook coverage for core bakers.build entities, count: ''3''}, {value: BB-142, key: BB-142, label: Add designbook entity view-mode for bb_ticket, count: ''2''}, as the app''s keyed Parent facet renders since 6a3891bd0. File: sections/tickets/tickets.section.scenes.yml (scene ticket-list only).'
    file_hint: sections/tickets/tickets.section.scenes.yml
    source: visual
    details: Scene-fixable now that option_list has key, heading and hint (plan 2026-12-03-bakers-214-parent-picker).
    story_id: designbook-sections-my-work-scenes--ticket-list
    check: desktop--parent-combobox-open
    id: issue-001
  ```

  #### Contract
  ```yaml
  outputs: {}
  ```

  #### Results
  <!-- done -->

### Step: capture
Context: [ctx:cli-surface, ctx:playwright-capture]

- [x] capture-storybook — recapture-ticket-list

  Instruction: task:capture-storybook

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-list
  screenshot:
    element: scene-ticket-list
    state: default
    breakpoint: desktop
    selector: ''
    threshold: 0.02
  ```

  #### Contract
  ```yaml
  outputs:
    screenshot_file:
      required: true
      schema: {}
      submission: direct
      validators:
        - image
      path: /var/www/html/web/themes/custom/bb_theme/designbook/stories/designbook-sections-my-work-scenes--ticket-list/screenshots/desktop--scene-ticket-list--default.png
      glob: /var/www/html/web/themes/custom/bb_theme/designbook/stories/*/screenshots/*--*--*.png
  ```

  #### Results
  <!-- done -->

### Step: compare
Context: [ctx:cli-surface, ctx:screen-compare, ctx:playwright-capture]

- [x] compare-screenshots — recompare-ticket-list

  Instruction: task:compare-screenshots

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-list
  screenshot:
    element: scene-ticket-list
    state: default
    breakpoint: desktop
    selector: ''
    threshold: 0.02
  reference_query:
    reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/5b8824c4da4b3267
    package: component
    subjects:
      - ticket-list-after
    states:
      - default
    views:
      - desktop
    fingerprint: cc2367cddd6a5991a6a729e21276f3d6c7e44804822144e085266849a3b42491
  actual_path: /var/www/html/web/themes/custom/bb_theme/designbook/stories/designbook-sections-my-work-scenes--ticket-list/screenshots/desktop--scene-ticket-list--default.png
  ```

  #### Contract
  ```yaml
  outputs:
    issues:
      required: true
      schema:
        type: array
        items:
          $ref: '#/definitions/Issue'
      submission: data
      validators: []
    compare_artifacts:
      required: true
      schema:
        type: array
        items:
          $ref: '#/definitions/CompareArtifact'
      submission: data
      validators: []
  ```

  #### Results
  <!-- done -->

