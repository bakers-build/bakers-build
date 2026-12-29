# Plan: repair
<!-- digest: 2e74b27b10cbbf6aa41526de654c0fa9f69c6f40ab6388a9760e08cf290e66d6 -->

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
### task:polish (task, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/design/tasks/polish.md)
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

### task:capture-storybook (task, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/design/tasks/capture-storybook.md)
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

### task:compare-screenshots (task, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/design/tasks/compare-screenshots.md)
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

### ctx:cli-surface (rule, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/workflow/rules/cli-surface.md)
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

### ctx:playwright-capture (rule, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/design/rules/playwright-capture.md)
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

### ctx:component-contract-index (rule, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/design/rules/component-contract-index.md)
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

### ctx:screen-compare (rule, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/design/rules/screen-compare.md)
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

- [x] polish — issue-011

  Instruction: task:polish

  #### Params
  ```yaml
  issue:
    id: issue-011
    story_id: designbook-sections-projects-scenes--billing-account-non-billable
    severity: minor
    file_hint: sections/projects/projects.section.scenes.yml
    description: Months table of the non-billable account in the left half, so the hours sit near the month.
  ```

  #### Contract
  ```yaml
  outputs: {}
  ```

  #### Results
  <!-- done -->

- [x] polish — issue-017

  Instruction: task:polish

  #### Params
  ```yaml
  issue:
    id: issue-017
    story_id: designbook-sections-projects-scenes--billing-account-fixed-milestones
    severity: minor
    file_hint: components/threshold-chart/threshold-chart.src.js
    description: Grid line stops at the limit label; same fix for issue-038.
  ```

  #### Contract
  ```yaml
  outputs: {}
  ```

  #### Results
  <!-- done -->

- [x] polish — issue-020

  Instruction: task:polish

  #### Params
  ```yaml
  issue:
    id: issue-020
    story_id: designbook-sections-projects-scenes--billing-account-fixed-milestones
    severity: minor
    file_hint: components/list/list.twig
    description: 'Next to release on one line: label_width wide.'
  ```

  #### Contract
  ```yaml
  outputs: {}
  ```

  #### Results
  <!-- done -->

- [x] polish — issue-037

  Instruction: task:polish

  #### Params
  ```yaml
  issue:
    id: issue-037
    story_id: designbook-sections-projects-scenes--billing-account-time-and-materials
    severity: minor
    file_hint: sections/projects/projects.section.scenes.yml
    description: Budget exceeded no longer repeated above the chart; the header says it.
  ```

  #### Contract
  ```yaml
  outputs: {}
  ```

  #### Results
  <!-- done -->

- [x] polish — issue-039

  Instruction: task:polish

  #### Params
  ```yaml
  issue:
    id: issue-039
    story_id: designbook-sections-projects-scenes--billing-account-time-and-materials
    severity: minor
    file_hint: components/threshold-chart/threshold-chart.twig
    description: Chart without own vertical padding, spaced like the other sections; Exact values stays as the text alternative.
  ```

  #### Contract
  ```yaml
  outputs: {}
  ```

  #### Results
  <!-- done -->

- [x] polish — issue-045

  Instruction: task:polish

  #### Params
  ```yaml
  issue:
    id: issue-045
    story_id: designbook-sections-projects-scenes--billing-account-time-and-materials
    severity: minor
    file_hint: sections/projects/projects.section.scenes.yml
    description: External ID quiet, panel 344px wide.
  ```

  #### Contract
  ```yaml
  outputs: {}
  ```

  #### Results
  <!-- done -->

### Step: capture
Context: [ctx:cli-surface, ctx:playwright-capture]

- [x] capture-storybook — time-and-materials

  Instruction: task:capture-storybook

  #### Params
  ```yaml
  screenshot:
    element: page
    state: time-and-materials
    breakpoint: desktop
    threshold: 0.02
    selector: ''
  story_id: designbook-sections-projects-scenes--billing-account-time-and-materials
  story_url: http://localhost:6006/iframe.html?id=designbook-sections-projects-scenes--billing-account-time-and-materials&viewMode=story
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
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/stories/designbook-sections-projects-scenes--billing-account-time-and-materials/screenshots/desktop--page--time-and-materials.png
      glob: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/stories/*/screenshots/*--*--*.png
  ```

  #### Results
  <!-- done -->

- [x] capture-storybook — fixed-single

  Instruction: task:capture-storybook

  #### Params
  ```yaml
  screenshot:
    element: page
    state: fixed-single
    breakpoint: desktop
    threshold: 0.02
    selector: ''
  story_id: designbook-sections-projects-scenes--billing-account-fixed-single
  story_url: http://localhost:6006/iframe.html?id=designbook-sections-projects-scenes--billing-account-fixed-single&viewMode=story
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
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/stories/designbook-sections-projects-scenes--billing-account-fixed-single/screenshots/desktop--page--fixed-single.png
      glob: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/stories/*/screenshots/*--*--*.png
  ```

  #### Results
  <!-- done -->

- [x] capture-storybook — fixed-milestones

  Instruction: task:capture-storybook

  #### Params
  ```yaml
  screenshot:
    element: page
    state: fixed-milestones
    breakpoint: desktop
    threshold: 0.02
    selector: ''
  story_id: designbook-sections-projects-scenes--billing-account-fixed-milestones
  story_url: http://localhost:6006/iframe.html?id=designbook-sections-projects-scenes--billing-account-fixed-milestones&viewMode=story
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
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/stories/designbook-sections-projects-scenes--billing-account-fixed-milestones/screenshots/desktop--page--fixed-milestones.png
      glob: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/stories/*/screenshots/*--*--*.png
  ```

  #### Results
  <!-- done -->

- [x] capture-storybook — fixed-monthly

  Instruction: task:capture-storybook

  #### Params
  ```yaml
  screenshot:
    element: page
    state: fixed-monthly
    breakpoint: desktop
    threshold: 0.02
    selector: ''
  story_id: designbook-sections-projects-scenes--billing-account-fixed-monthly
  story_url: http://localhost:6006/iframe.html?id=designbook-sections-projects-scenes--billing-account-fixed-monthly&viewMode=story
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
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/stories/designbook-sections-projects-scenes--billing-account-fixed-monthly/screenshots/desktop--page--fixed-monthly.png
      glob: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/stories/*/screenshots/*--*--*.png
  ```

  #### Results
  <!-- done -->

- [x] capture-storybook — non-billable

  Instruction: task:capture-storybook

  #### Params
  ```yaml
  screenshot:
    element: page
    state: non-billable
    breakpoint: desktop
    threshold: 0.02
    selector: ''
  story_id: designbook-sections-projects-scenes--billing-account-non-billable
  story_url: http://localhost:6006/iframe.html?id=designbook-sections-projects-scenes--billing-account-non-billable&viewMode=story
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
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/stories/designbook-sections-projects-scenes--billing-account-non-billable/screenshots/desktop--page--non-billable.png
      glob: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/stories/*/screenshots/*--*--*.png
  ```

  #### Results
  <!-- done -->

### Step: compare
Context: [ctx:cli-surface, ctx:screen-compare, ctx:playwright-capture]

- [x] compare-screenshots — time-and-materials

  Instruction: task:compare-screenshots

  #### Params
  ```yaml
  screenshot:
    element: page
    state: time-and-materials
    breakpoint: desktop
    threshold: 0.02
    selector: ''
  story_id: designbook-sections-projects-scenes--billing-account-time-and-materials
  actual_path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/stories/designbook-sections-projects-scenes--billing-account-time-and-materials/screenshots/desktop--page--time-and-materials.png
  reference_query:
    reference: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/references/80b95f896b6ae27e/e68f98d08a0f5af6
    package: component
    subjects:
      - billing-account-time-and-materials
    states:
      - time-and-materials
    views:
      - desktop
    fingerprint: e2a3faf54b2f61b2d75fdf77029141fb8059cd3318895dcb69ff0e5108985f28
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

- [x] compare-screenshots — fixed-single

  Instruction: task:compare-screenshots

  #### Params
  ```yaml
  screenshot:
    element: page
    state: fixed-single
    breakpoint: desktop
    threshold: 0.02
    selector: ''
  story_id: designbook-sections-projects-scenes--billing-account-fixed-single
  actual_path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/stories/designbook-sections-projects-scenes--billing-account-fixed-single/screenshots/desktop--page--fixed-single.png
  reference_query:
    reference: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/references/80b95f896b6ae27e/e68f98d08a0f5af6
    package: component
    subjects:
      - billing-account-fixed-single
    states:
      - fixed-single
    views:
      - desktop
    fingerprint: 0b4e0d935d09354d121cbb7f1e379f6777e97e6f38e1035d6a5d3a0674895bbf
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

- [x] compare-screenshots — fixed-milestones

  Instruction: task:compare-screenshots

  #### Params
  ```yaml
  screenshot:
    element: page
    state: fixed-milestones
    breakpoint: desktop
    threshold: 0.02
    selector: ''
  story_id: designbook-sections-projects-scenes--billing-account-fixed-milestones
  actual_path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/stories/designbook-sections-projects-scenes--billing-account-fixed-milestones/screenshots/desktop--page--fixed-milestones.png
  reference_query:
    reference: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/references/80b95f896b6ae27e/e68f98d08a0f5af6
    package: component
    subjects:
      - billing-account-fixed-milestones
    states:
      - fixed-milestones
    views:
      - desktop
    fingerprint: 05325299390e67262989cc39f0e46723e906f9d66f19990153051a59390fd204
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

- [x] compare-screenshots — fixed-monthly

  Instruction: task:compare-screenshots

  #### Params
  ```yaml
  screenshot:
    element: page
    state: fixed-monthly
    breakpoint: desktop
    threshold: 0.02
    selector: ''
  story_id: designbook-sections-projects-scenes--billing-account-fixed-monthly
  actual_path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/stories/designbook-sections-projects-scenes--billing-account-fixed-monthly/screenshots/desktop--page--fixed-monthly.png
  reference_query:
    reference: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/references/80b95f896b6ae27e/e68f98d08a0f5af6
    package: component
    subjects:
      - billing-account-fixed-monthly
    states:
      - fixed-monthly
    views:
      - desktop
    fingerprint: 5b8a192b68acd2331da28dc245c23c123483303eca381fb9bef5e724b6a4dae4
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

- [x] compare-screenshots — non-billable

  Instruction: task:compare-screenshots

  #### Params
  ```yaml
  screenshot:
    element: page
    state: non-billable
    breakpoint: desktop
    threshold: 0.02
    selector: ''
  story_id: designbook-sections-projects-scenes--billing-account-non-billable
  actual_path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/stories/designbook-sections-projects-scenes--billing-account-non-billable/screenshots/desktop--page--non-billable.png
  reference_query:
    reference: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/references/80b95f896b6ae27e/e68f98d08a0f5af6
    package: component
    subjects:
      - billing-account-non-billable
    states:
      - non-billable
    views:
      - desktop
    fingerprint: 75febf75267487d323a61de042315a1831dace3121bb6bf95f94098c1d4437d7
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

