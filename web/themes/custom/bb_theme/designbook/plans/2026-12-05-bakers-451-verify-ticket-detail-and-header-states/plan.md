# Plan: design-verify
<!-- digest: ca586f1151c1f776def13fc3610bab45d23126747baace702accfe44e9f698b5 -->

## Schemas
```yaml
definitions:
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
  ObservationComparison:
    type: object
    title: Explicit correspondence between captured source and actual observations
    additionalProperties: false
    required:
      - reference_query
      - actual_query
      - threshold
      - diff_path
    properties:
      reference_query:
        $ref: '#/definitions/FrozenObservationQuery'
      actual_query:
        $ref: '#/definitions/FrozenObservationQuery'
      threshold:
        type: number
        minimum: 0
        maximum: 1
        description: Maximum measured pixel deviation accepted by this check.
      diff_path:
        type: string
        description: Absolute planned path for the comparison diff outside either published revision.
  CaptureFile:
    title: Captured binary artifact
    description: Declared direct screenshot or asset file; plan done records its exact file integrity.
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
  ObservationCompareArtifact:
    type: object
    title: Measured comparison of two published observation cells
    required:
      - story_id
      - reference_subject
      - reference_view
      - reference_state
      - actual_subject
      - actual_view
      - actual_state
      - passed
      - diff_percent
      - severity
      - reference_path
      - screenshot_path
    properties:
      story_id:
        $ref: '#/definitions/StoryId'
      reference_subject:
        type: string
        description: Selected source subject identity.
      reference_view:
        type: string
        description: Selected native source view identity.
      reference_state:
        type: string
        description: Selected observed source state.
      actual_subject:
        type: string
        description: Corresponding actual subject identity.
      actual_view:
        type: string
        description: Corresponding actual view identity.
      actual_state:
        type: string
        description: Corresponding observed actual state.
      passed:
        type: boolean
        description: Measured diff is within the declared threshold and all evidence is valid.
      diff_percent:
        type: number
        description: Measured pixel deviation from compare-images.
      severity:
        type: string
        enum:
          - pass
          - minor
          - major
          - critical
      reference_path:
        type: string
        description: Exact source image path returned by the frozen query.
      screenshot_path:
        type: string
        description: Exact actual image path returned by the frozen query.
      diff_path:
        type: string
        description: Written comparison diff path.
```

## Context
### task:compare-observations (task, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/design/tasks/compare-observations.md)
```
---
title: Compare published observations
trigger:
  steps: [compare-observations]
params:
  type: object
  required: [story_id, comparison]
  properties:
    story_id: { $ref: '../../scenes/schemas.yml#/StoryId' }
    comparison: { $ref: '../schemas.yml#/ObservationComparison' }
result:
  type: object
  required: [issues, compare_artifacts]
  properties:
    diff:
      path: '{{ comparison.diff_path }}'
      submission: direct
      validators: [image]
      $ref: '../schemas.yml#/CaptureFile'
    issues:
      type: array
      items: { $ref: '../schemas.yml#/Issue' }
    compare_artifacts:
      type: array
      items: { $ref: '../schemas.yml#/ObservationCompareArtifact' }
---

# Compare published observations

Measured visual and structural findings for the explicitly corresponding source
and actual observation cells. Every selected cell has one comparison artifact;
missing evidence produces a blocked check rather than a visual pass.

```

### task:triage (task, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/design/tasks/triage.md)
````
---
name: designbook:design:triage--design-verify
title: "Triage: {{ story_id }}"
trigger:
  steps: [triage]
priority: 10
params:
  type: object
  required: [story_id, issues]
  properties:
    story_id:
      $ref: ../../scenes/schemas.yml#/StoryId
    issues:
      type: array
      items:
        $ref: ../schemas.yml#/Issue
result:
  type: object
  required: [issues]
  properties:
    issues:
      type: array
      items:
        $ref: ../schemas.yml#/Issue
---

# Triage

Reads all draft issues from the compare stage, consolidates duplicates and overlapping issues, improves descriptions, and passes the consolidated `issues` array as workflow params for the polish stage.

## Step 1: Read All Draft Issues

Read the `issues` array from scope — it contains all issues collected from the compare tasks via their `result: issues` declarations.

If the `issues` array is empty, complete the task (no issues to consolidate).

## Step 2: Consolidate and Rewrite

Review the full issue list across all checks and breakpoints:

1. **Merge duplicates** — same element + same property across different breakpoints or check types (e.g., markup extraction and screenshot both flag the same font-size). Keep the most specific description, note affected breakpoints.

2. **Group related issues** — multiple property deviations on the same element (e.g., Hero Heading has wrong fontSize AND fontFamily AND color) become ONE issue with a combined description. This prevents 6 separate polish tasks for one CSS fix.

   **Separation rule:** Each distinct actionable fix SHALL be a separate issue. If fixing one problem does not fix the other, they are separate issues — even if both appear in the same region or component. Example: "Logo icon missing" and "Search button missing" are two issues, not one.

3. **Assign an ID** — each consolidated issue gets a short, stable ID: `issue-<NNN>` (zero-padded, sequential). Example: `issue-001`, `issue-002`. The ID is used as task identifier in the polish stage.

4. **Rewrite descriptions as work instructions** — each issue description is rewritten so the polish task can execute it without additional context:

   **Format:**
   ```
   <Element>: <Property1> FROM → TO, <Property2> FROM → TO. File: <file_hint>. [Breakpoints: sm, xl.]
   ```

   **Example:**
   ```
   Hero Heading: fontSize 14px → 48px, fontFamily 'Nunito Sans' → 'Inter', color #1D1B20 → #FFFFFF. File: components/hero/hero.twig. Breakpoints: sm, xl.
   ```

   Rules for rewriting:
   - Start with the element name (from `label` or inferred from description)
   - List ALL properties with concrete FROM → TO values
   - Always include `File:` with the file path
   - If the issue spans multiple breakpoints, list them
   - Keep it to one line — no markdown, no bullet lists

5. **Assign priority** — `critical` before `major`. Within same severity, group by file (so one polish task can fix multiple properties in one file).

## Result: issues

Return the complete consolidated issue list with stable IDs, severity, affected targets and evidence.
Completion: every input finding is accounted for. After this check completes, its intake hands
these issues to a separate repair intake; the checking workflow's task list remains fixed.

````

### task:outtake--design (task, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/design/tasks/outtake--design.md)
````
---
name: designbook:design:outtake--verify-scenes
title: "Outtake: Verify Scenes"
trigger:
  steps: [design-verify:outtake]
priority: 50
params:
  type: object
  required: [story_id, issues]
  properties:
    reference: { type: array, default: [] }
    story_id:
      $ref: ../../scenes/schemas.yml#/StoryId
    issues:
      type: array
---

# Outtake — Score & Verify

Displays the visual comparison results from the inline capture/compare stages, then offers to run design-verify.

## Step 1: Read Issues and Compute Score

Read the `issues` array from scope — it contains all issues collected from the compare tasks via their `result: issues` declarations. Each issue has `severity` (critical, major, minor) and `check` (breakpoint--region).

**Score formula per region:**
```
score = (critical_count × 3) + (major_count × 2) + (minor_count × 1)
```

If the `issues` array is empty (compare found no issues), skip to Step 2.

## Step 2: Display Score Table

Display a table with the comparison results:

```
## Visual Comparison — ${story_id}

| Breakpoint | Region | Score | Diff |
|------------|--------|-------|------|
| sm         | header |     5 | Background color mismatch (#00336a → #1a1a2e), nav font too large |
| sm         | footer |     0 | — |
| xl         | header |     3 | Logo left spacing too small |
| xl         | footer |     1 | Link color slightly off |

**Total Score: 9** (0 = perfect match)
```

- Score 0 for a region means perfect visual match — show `—` as Diff
- List the key issues from each draft file as a short summary in the Diff column
- Total score is the sum of all region scores

## Step 3: Ask for User Observations

Ask the user:

> "Anything else you noticed?"

Wait for the response. If the user mentions additional issues, acknowledge them.

## Step 4: Offer Design-Verify

Ask the user:

> "Start design-verify?"

- **If yes** → create and run the design-verify workflow as a child workflow with params `{"story_id": "${story_id}", "reference": <params.reference>}`.

  Execute the child workflow completely. Since screenshots already exist from the inline capture, the capture tasks will auto-skip.

- **If no** → archive the workflow normally.

## Output

```
## Outtake — ${story_id}

Total Score: {score} (0 = perfect match)
{score table}

User feedback: {feedback or "none"}
Design-verify: {launched / skipped}
```

````

### ctx:cli-surface (rule, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/workflow/rules/cli-surface.md)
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

### ctx:compare-observations (rule, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/design/rules/compare-observations.md)
```
---
name: compare-published-observations
trigger:
  steps: [compare-observations]
---

# Compare the bound observation pair

Resolve `comparison.reference_query` and `comparison.actual_query` through
`reference query --request <query-file>`. Each query must return exactly one
capture and its corresponding observed structure. Use the exact returned capture
paths. Native source and actual node identities may differ; their declared
subject/view/state correspondence determines the pair.

Compare observed hierarchy, dimensions, content and available properties against
the planner's supplied acceptance criteria. Required unavailable evidence, a
missing story or an error-page capture blocks this check. A file existing alone
cannot establish that the intended subject was captured.

Measure the two images using `compare-images --reference <reference-path>
--actual <actual-path> --diff <comparison.diff_path>`. Keep the returned
`diff_percent`, dimensions and deterministic `severity`. Set `passed` only when
both cells are valid and the deviation is within `comparison.threshold`; report
structural dimension drift explicitly. Preserve every finding and both native
cell identities in the comparison artifact.

The two capture revisions remain read-only. Additional evidence requires a new
capture workflow and a new comparison plan. Diff output belongs outside either
published directory.

```

## Steps

### Step: compare-observations
Context: [ctx:cli-surface, ctx:compare-observations]

- [x] compare-observations — ticket-detail-sidebar

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-overview
      states:
        - default
      views:
        - desktop
      fingerprint: fc90f4aead860c7367452bb2c0abf0b89ece2d141b213b49bc3f862fddd5067b
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/e237007a9c1b22b6/34c100227d82537d
      package: component
      subjects:
        - ticket-detail-sidebar
      states:
        - default
      views:
        - desktop
      fingerprint: f34380d33c70a2b672dd35929d830b1d484a745e41be96c433fea64078d8afa4
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-ticket-detail-sidebar.png
  ```

  #### Contract
  ```yaml
  outputs:
    diff:
      required: false
      schema:
        $ref: '#/definitions/CaptureFile'
      submission: direct
      validators:
        - image
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-ticket-detail-sidebar.png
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
          $ref: '#/definitions/ObservationCompareArtifact'
      submission: data
      validators: []
  ```

  #### Results
  <!-- done -->

- [x] compare-observations — ticket-detail-header

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-overview
      states:
        - default
      views:
        - desktop
      fingerprint: fc90f4aead860c7367452bb2c0abf0b89ece2d141b213b49bc3f862fddd5067b
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/e237007a9c1b22b6/34c100227d82537d
      package: component
      subjects:
        - ticket-detail-header
      states:
        - default
      views:
        - desktop
      fingerprint: c3fbb63a9b674cb88ee33ddaf960026ea27865bb2f3f2362368099d8668f6542
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-ticket-detail-header.png
  ```

  #### Contract
  ```yaml
  outputs:
    diff:
      required: false
      schema:
        $ref: '#/definitions/CaptureFile'
      submission: direct
      validators:
        - image
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-ticket-detail-header.png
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
          $ref: '#/definitions/ObservationCompareArtifact'
      submission: data
      validators: []
  ```

  #### Results
  <!-- done -->

- [x] compare-observations — ticket-detail-description

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-overview
      states:
        - default
      views:
        - desktop
      fingerprint: fc90f4aead860c7367452bb2c0abf0b89ece2d141b213b49bc3f862fddd5067b
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/e237007a9c1b22b6/34c100227d82537d
      package: component
      subjects:
        - ticket-detail-description
      states:
        - default
      views:
        - desktop
      fingerprint: 449f1df334af7426e96877022fb4b8501d38ae5d815253cce474a88aa07d0889
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-ticket-detail-description.png
  ```

  #### Contract
  ```yaml
  outputs:
    diff:
      required: false
      schema:
        $ref: '#/definitions/CaptureFile'
      submission: direct
      validators:
        - image
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-ticket-detail-description.png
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
          $ref: '#/definitions/ObservationCompareArtifact'
      submission: data
      validators: []
  ```

  #### Results
  <!-- done -->

- [x] compare-observations — ticket-detail-acceptance

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-overview
      states:
        - default
      views:
        - desktop
      fingerprint: fc90f4aead860c7367452bb2c0abf0b89ece2d141b213b49bc3f862fddd5067b
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/e237007a9c1b22b6/34c100227d82537d
      package: component
      subjects:
        - ticket-detail-acceptance
      states:
        - default
      views:
        - desktop
      fingerprint: 7a1e06e3e96bd4af36621d27065ac5a697caa187d810fa4bef0f59deba2532ac
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-ticket-detail-acceptance.png
  ```

  #### Contract
  ```yaml
  outputs:
    diff:
      required: false
      schema:
        $ref: '#/definitions/CaptureFile'
      submission: direct
      validators:
        - image
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-ticket-detail-acceptance.png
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
          $ref: '#/definitions/ObservationCompareArtifact'
      submission: data
      validators: []
  ```

  #### Results
  <!-- done -->

- [x] compare-observations — ticket-detail-runs

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-overview
      states:
        - default
      views:
        - desktop
      fingerprint: fc90f4aead860c7367452bb2c0abf0b89ece2d141b213b49bc3f862fddd5067b
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/e237007a9c1b22b6/34c100227d82537d
      package: component
      subjects:
        - ticket-detail-runs
      states:
        - default
      views:
        - desktop
      fingerprint: 95fd6c1bb7ea0f014216b73df8256a30ae5b4d6bcb46c16faa91e62821a9cd1f
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-ticket-detail-runs.png
  ```

  #### Contract
  ```yaml
  outputs:
    diff:
      required: false
      schema:
        $ref: '#/definitions/CaptureFile'
      submission: direct
      validators:
        - image
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-ticket-detail-runs.png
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
          $ref: '#/definitions/ObservationCompareArtifact'
      submission: data
      validators: []
  ```

  #### Results
  <!-- done -->

- [x] compare-observations — ticket-detail-documents

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-overview
      states:
        - default
      views:
        - desktop
      fingerprint: fc90f4aead860c7367452bb2c0abf0b89ece2d141b213b49bc3f862fddd5067b
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/e237007a9c1b22b6/34c100227d82537d
      package: component
      subjects:
        - ticket-detail-documents
      states:
        - default
      views:
        - desktop
      fingerprint: 14915fc150e7a2fb8321d4dfb3db1089255ed43d3d15865bd7f42b20d7b75701
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-ticket-detail-documents.png
  ```

  #### Contract
  ```yaml
  outputs:
    diff:
      required: false
      schema:
        $ref: '#/definitions/CaptureFile'
      submission: direct
      validators:
        - image
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-ticket-detail-documents.png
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
          $ref: '#/definitions/ObservationCompareArtifact'
      submission: data
      validators: []
  ```

  #### Results
  <!-- done -->

- [x] compare-observations — ticket-detail-inspector

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-overview
      states:
        - default
      views:
        - desktop
      fingerprint: fc90f4aead860c7367452bb2c0abf0b89ece2d141b213b49bc3f862fddd5067b
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/e237007a9c1b22b6/34c100227d82537d
      package: component
      subjects:
        - ticket-detail-inspector
      states:
        - default
      views:
        - desktop
      fingerprint: 60bd765752a21133390154d5aa3b36be264b4a2d84b2bac6dddae5ab7eb17de5
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-ticket-detail-inspector.png
  ```

  #### Contract
  ```yaml
  outputs:
    diff:
      required: false
      schema:
        $ref: '#/definitions/CaptureFile'
      submission: direct
      validators:
        - image
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-ticket-detail-inspector.png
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
          $ref: '#/definitions/ObservationCompareArtifact'
      submission: data
      validators: []
  ```

  #### Results
  <!-- done -->

- [x] compare-observations — property-row-select

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: bb-theme-data-display-property-row--select
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - component-property-row
      states:
        - default
      views:
        - desktop
      fingerprint: 1128d61ee01f62ba497050a1c1094a6ea5c58b43ab45cd13993a789d3352e2d4
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/93af6ed51a981e63/ad0cefa76534f401
      package: component
      subjects:
        - property-row-select
      states:
        - default
      views:
        - desktop
      fingerprint: 26e47146514de444004f2d9daed17a0f0a5ec0d848dbfed04bf9b0e904aca814
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-property-row-select.png
  ```

  #### Contract
  ```yaml
  outputs:
    diff:
      required: false
      schema:
        $ref: '#/definitions/CaptureFile'
      submission: direct
      validators:
        - image
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-property-row-select.png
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
          $ref: '#/definitions/ObservationCompareArtifact'
      submission: data
      validators: []
  ```

  #### Results
  <!-- done -->

- [x] compare-observations — property-row-text

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: bb-theme-data-display-property-row--text
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - component-property-row
      states:
        - default
      views:
        - desktop
      fingerprint: 1128d61ee01f62ba497050a1c1094a6ea5c58b43ab45cd13993a789d3352e2d4
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/d3bb2a30be8f7bb9/8354ca92683b8921
      package: component
      subjects:
        - property-row-text
      states:
        - default
      views:
        - desktop
      fingerprint: 5aebe4ca352614ac5d1ea62a5198a73018cbd1f9ec6df26ecfec5890901982f1
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-property-row-text.png
  ```

  #### Contract
  ```yaml
  outputs:
    diff:
      required: false
      schema:
        $ref: '#/definitions/CaptureFile'
      submission: direct
      validators:
        - image
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-property-row-text.png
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
          $ref: '#/definitions/ObservationCompareArtifact'
      submission: data
      validators: []
  ```

  #### Results
  <!-- done -->

- [x] compare-observations — property-row-mono

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: bb-theme-data-display-property-row--mono
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - component-property-row
      states:
        - default
      views:
        - desktop
      fingerprint: 1128d61ee01f62ba497050a1c1094a6ea5c58b43ab45cd13993a789d3352e2d4
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/fd6ae92ebd03c570/3aee4aca80410756
      package: component
      subjects:
        - property-row-mono
      states:
        - default
      views:
        - desktop
      fingerprint: 5b954fe19160a65dd8e6f2a2ccc18df718fce8a8db706f5a692ee269109c420b
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-property-row-mono.png
  ```

  #### Contract
  ```yaml
  outputs:
    diff:
      required: false
      schema:
        $ref: '#/definitions/CaptureFile'
      submission: direct
      validators:
        - image
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-property-row-mono.png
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
          $ref: '#/definitions/ObservationCompareArtifact'
      submission: data
      validators: []
  ```

  #### Results
  <!-- done -->

- [x] compare-observations — property-row-stacked

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: bb-theme-data-display-property-row--stacked
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - component-property-row
      states:
        - default
      views:
        - desktop
      fingerprint: 1128d61ee01f62ba497050a1c1094a6ea5c58b43ab45cd13993a789d3352e2d4
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/f748dc0b316cfce2/f52dfafcecac3930
      package: component
      subjects:
        - property-row-stacked
      states:
        - default
      views:
        - desktop
      fingerprint: 596b81987cb2c3716775f0e33e6b53375715e9bc8c0291bb07e930084c3a891a
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-property-row-stacked.png
  ```

  #### Contract
  ```yaml
  outputs:
    diff:
      required: false
      schema:
        $ref: '#/definitions/CaptureFile'
      submission: direct
      validators:
        - image
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-property-row-stacked.png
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
          $ref: '#/definitions/ObservationCompareArtifact'
      submission: data
      validators: []
  ```

  #### Results
  <!-- done -->

- [x] compare-observations — property-row-multi

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: bb-theme-data-display-property-row--multi
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - component-property-row
      states:
        - default
      views:
        - desktop
      fingerprint: 1128d61ee01f62ba497050a1c1094a6ea5c58b43ab45cd13993a789d3352e2d4
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/ae759e64566d0db7/9eacd6632e1cccb9
      package: component
      subjects:
        - property-row-multi
      states:
        - default
      views:
        - desktop
      fingerprint: 5ae2724ff59b4656a8b76bcc758e7cc9bb036cdeffd21fe85cac8df27b9ef9e4
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-property-row-multi.png
  ```

  #### Contract
  ```yaml
  outputs:
    diff:
      required: false
      schema:
        $ref: '#/definitions/CaptureFile'
      submission: direct
      validators:
        - image
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-property-row-multi.png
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
          $ref: '#/definitions/ObservationCompareArtifact'
      submission: data
      validators: []
  ```

  #### Results
  <!-- done -->

- [x] compare-observations — property-row-saving

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: bb-theme-data-display-property-row--saving
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - component-property-row
      states:
        - default
      views:
        - desktop
      fingerprint: 1128d61ee01f62ba497050a1c1094a6ea5c58b43ab45cd13993a789d3352e2d4
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/4ad528c61d3d2ca9/825b3836430132c2
      package: component
      subjects:
        - property-row-saving
      states:
        - default
      views:
        - desktop
      fingerprint: 85f9dbfbd8997110b005fd35bbc393477293ced584ffaaebcc3cb3e6c3219dde
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-property-row-saving.png
  ```

  #### Contract
  ```yaml
  outputs:
    diff:
      required: false
      schema:
        $ref: '#/definitions/CaptureFile'
      submission: direct
      validators:
        - image
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-property-row-saving.png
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
          $ref: '#/definitions/ObservationCompareArtifact'
      submission: data
      validators: []
  ```

  #### Results
  <!-- done -->

- [x] compare-observations — property-row-saved

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: bb-theme-data-display-property-row--saved
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - component-property-row
      states:
        - default
      views:
        - desktop
      fingerprint: 1128d61ee01f62ba497050a1c1094a6ea5c58b43ab45cd13993a789d3352e2d4
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3f40cd1ec18d43ab/38d241d82a7c0ca9
      package: component
      subjects:
        - property-row-saved
      states:
        - default
      views:
        - desktop
      fingerprint: a2971701c728eb15748d6023c5f275d92a210e5acc99768b6f44592f1472c6a3
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-property-row-saved.png
  ```

  #### Contract
  ```yaml
  outputs:
    diff:
      required: false
      schema:
        $ref: '#/definitions/CaptureFile'
      submission: direct
      validators:
        - image
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-property-row-saved.png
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
          $ref: '#/definitions/ObservationCompareArtifact'
      submission: data
      validators: []
  ```

  #### Results
  <!-- done -->

- [x] compare-observations — property-row-refused

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: bb-theme-data-display-property-row--refused
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - component-property-row
      states:
        - default
      views:
        - desktop
      fingerprint: 1128d61ee01f62ba497050a1c1094a6ea5c58b43ab45cd13993a789d3352e2d4
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/9ccd79fa8466696e/0cf5974789b43f78
      package: component
      subjects:
        - property-row-refused
      states:
        - default
      views:
        - desktop
      fingerprint: 657f2175c64cb283a6ae2eb99a50e6e3355615d588bcb3a6b488a91aae714cd9
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-property-row-refused.png
  ```

  #### Contract
  ```yaml
  outputs:
    diff:
      required: false
      schema:
        $ref: '#/definitions/CaptureFile'
      submission: direct
      validators:
        - image
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-property-row-refused.png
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
          $ref: '#/definitions/ObservationCompareArtifact'
      submission: data
      validators: []
  ```

  #### Results
  <!-- done -->

- [x] compare-observations — save-status-saving

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: bb-theme-data-display-save-status--saving
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - component-save-status
      states:
        - default
      views:
        - desktop
      fingerprint: e77800596888129a298340e92acc984870a8c61c6397fb57a1e502acb289e3fd
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/1260625d8c8e7c6c/1076322451d26071
      package: component
      subjects:
        - save-status-saving
      states:
        - default
      views:
        - desktop
      fingerprint: 640b259af1eb2032a5a8243ec3c4ebf7f7095f82e5028f338deebe29b7edbe23
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-save-status-saving.png
  ```

  #### Contract
  ```yaml
  outputs:
    diff:
      required: false
      schema:
        $ref: '#/definitions/CaptureFile'
      submission: direct
      validators:
        - image
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-save-status-saving.png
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
          $ref: '#/definitions/ObservationCompareArtifact'
      submission: data
      validators: []
  ```

  #### Results
  <!-- done -->

- [x] compare-observations — save-status-saved

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: bb-theme-data-display-save-status--saved
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - component-save-status
      states:
        - default
      views:
        - desktop
      fingerprint: e77800596888129a298340e92acc984870a8c61c6397fb57a1e502acb289e3fd
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/a3cbf957e161e505/d09332a58ff31759
      package: component
      subjects:
        - save-status-saved
      states:
        - default
      views:
        - desktop
      fingerprint: c0386f7d254701434c609256288b3ef76388cb19c496d0147ad5f20d6727217f
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-save-status-saved.png
  ```

  #### Contract
  ```yaml
  outputs:
    diff:
      required: false
      schema:
        $ref: '#/definitions/CaptureFile'
      submission: direct
      validators:
        - image
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-save-status-saved.png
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
          $ref: '#/definitions/ObservationCompareArtifact'
      submission: data
      validators: []
  ```

  #### Results
  <!-- done -->

- [x] compare-observations — save-status-refused

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: bb-theme-data-display-save-status--refused
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - component-save-status
      states:
        - default
      views:
        - desktop
      fingerprint: e77800596888129a298340e92acc984870a8c61c6397fb57a1e502acb289e3fd
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/ffafbdc48cc1e72e/57bebf2a1380d7ea
      package: component
      subjects:
        - save-status-refused
      states:
        - default
      views:
        - desktop
      fingerprint: 97c7a21b23acf1618bacd8ff921b4daf34987d0b28af17bcc070602479b8aeab
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-save-status-refused.png
  ```

  #### Contract
  ```yaml
  outputs:
    diff:
      required: false
      schema:
        $ref: '#/definitions/CaptureFile'
      submission: direct
      validators:
        - image
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-save-status-refused.png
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
          $ref: '#/definitions/ObservationCompareArtifact'
      submission: data
      validators: []
  ```

  #### Results
  <!-- done -->

- [x] compare-observations — ticket-header-run-active

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: bb-theme-layout-page-header--ticket-run-active
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - component-ticket-header-run-active
      states:
        - default
      views:
        - desktop
      fingerprint: 0cfac9bdae67d0f7043828cd55916a7a809a8066597b68c0e61ed00f860fe466
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/67524666228a41bb/ac906ef4d79163a5
      package: component
      subjects:
        - ticket-header-run-active
      states:
        - default
      views:
        - desktop
      fingerprint: 11583bda2ffd3e8db2ad0c847facbe0a190b5f38917b2bae4b572b7c9d5f150a
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-ticket-header-run-active.png
  ```

  #### Contract
  ```yaml
  outputs:
    diff:
      required: false
      schema:
        $ref: '#/definitions/CaptureFile'
      submission: direct
      validators:
        - image
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-ticket-header-run-active.png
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
          $ref: '#/definitions/ObservationCompareArtifact'
      submission: data
      validators: []
  ```

  #### Results
  <!-- done -->

- [x] compare-observations — ticket-header-run-failed

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: bb-theme-layout-page-header--ticket-run-failed
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - component-ticket-header-run-failed
      states:
        - default
      views:
        - desktop
      fingerprint: 50ce527d733f6326c87de65f80baa7c47d02b91c63fc9507ca17774c5f95ddd7
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/688fe1a76ba443c3/b95d547eb64ffc7b
      package: component
      subjects:
        - ticket-header-run-failed
      states:
        - default
      views:
        - desktop
      fingerprint: b6153fbee9afebef560c46b0470763dcd823b873a659b8f8b4f8bfda527b780d
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-ticket-header-run-failed.png
  ```

  #### Contract
  ```yaml
  outputs:
    diff:
      required: false
      schema:
        $ref: '#/definitions/CaptureFile'
      submission: direct
      validators:
        - image
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-ticket-header-run-failed.png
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
          $ref: '#/definitions/ObservationCompareArtifact'
      submission: data
      validators: []
  ```

  #### Results
  <!-- done -->

- [x] compare-observations — ticket-header-run-stuck

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: bb-theme-layout-page-header--ticket-run-stuck
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - component-ticket-header-run-stuck
      states:
        - default
      views:
        - desktop
      fingerprint: 8f0a6c37c7314015d9442c5e09ca46ccb5cb84fd4f0967d639a1332dd552d2ab
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/4d267456198120ac/c37ec27740a87d0f
      package: component
      subjects:
        - ticket-header-run-stuck
      states:
        - default
      views:
        - desktop
      fingerprint: 90f15121da4e44c6dab307011ce5f0c45c6ca45e8155a42bfeb575e742961a2d
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-ticket-header-run-stuck.png
  ```

  #### Contract
  ```yaml
  outputs:
    diff:
      required: false
      schema:
        $ref: '#/definitions/CaptureFile'
      submission: direct
      validators:
        - image
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-ticket-header-run-stuck.png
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
          $ref: '#/definitions/ObservationCompareArtifact'
      submission: data
      validators: []
  ```

  #### Results
  <!-- done -->

- [x] compare-observations — ticket-header-runner-offline

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: bb-theme-layout-page-header--ticket-runner-offline
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - component-ticket-header-runner-offline
      states:
        - default
      views:
        - desktop
      fingerprint: 1d7f373f5b4844691038ea091bbf3ce75be55efb2feb37a260e42fb5e6ed0daf
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/e6b99bdddf912b28/7c4b108506229e9d
      package: component
      subjects:
        - ticket-header-runner-offline
      states:
        - default
      views:
        - desktop
      fingerprint: be80d79fd9ab1e313efb1fe1ed31139f0bef98cbf32a5758a22b61be39dc4825
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-ticket-header-runner-offline.png
  ```

  #### Contract
  ```yaml
  outputs:
    diff:
      required: false
      schema:
        $ref: '#/definitions/CaptureFile'
      submission: direct
      validators:
        - image
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-ticket-header-runner-offline.png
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
          $ref: '#/definitions/ObservationCompareArtifact'
      submission: data
      validators: []
  ```

  #### Results
  <!-- done -->

- [x] compare-observations — ticket-header-frozen

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: bb-theme-layout-page-header--ticket-frozen
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - component-ticket-header-frozen
      states:
        - default
      views:
        - desktop
      fingerprint: 39173e4b52b67dc0f1d434a9b2b8717d9f1003cf888b17f01624b9ab6cfaa235
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/afa9cd84aa0fadc6/3770bf3d42a87dce
      package: component
      subjects:
        - ticket-header-frozen
      states:
        - default
      views:
        - desktop
      fingerprint: e650ef2a0e7b3a19264a909a50688128bb0f15553e7f1ad5df1e23ced80cdc99
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-ticket-header-frozen.png
  ```

  #### Contract
  ```yaml
  outputs:
    diff:
      required: false
      schema:
        $ref: '#/definitions/CaptureFile'
      submission: direct
      validators:
        - image
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-ticket-header-frozen.png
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
          $ref: '#/definitions/ObservationCompareArtifact'
      submission: data
      validators: []
  ```

  #### Results
  <!-- done -->

- [x] compare-observations — ticket-header-blocked

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: bb-theme-layout-page-header--ticket-blocked
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - component-ticket-header-blocked
      states:
        - default
      views:
        - desktop
      fingerprint: 4d91241a4ca3b1f90ba48473e1940cdb9ff2a4e04e5f6793259391a75e906003
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/4ff40a3c0965af48/6df77b6d76641037
      package: component
      subjects:
        - ticket-header-blocked
      states:
        - default
      views:
        - desktop
      fingerprint: 213a8d697dee28c7917412d99c981d2826ba95f83a62accff390dfe5358b05a0
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-ticket-header-blocked.png
  ```

  #### Contract
  ```yaml
  outputs:
    diff:
      required: false
      schema:
        $ref: '#/definitions/CaptureFile'
      submission: direct
      validators:
        - image
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-ticket-header-blocked.png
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
          $ref: '#/definitions/ObservationCompareArtifact'
      submission: data
      validators: []
  ```

  #### Results
  <!-- done -->

- [x] compare-observations — ticket-header-unassigned

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: bb-theme-layout-page-header--ticket-unassigned
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - component-ticket-header-unassigned
      states:
        - default
      views:
        - desktop
      fingerprint: 4211929aacf99c7411a204f08df920a9ee9466157b34e88e22c2e5cc564f9c2a
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/a8309131f5f4c96f/0fbcd1f252a7736b
      package: component
      subjects:
        - ticket-header-unassigned
      states:
        - default
      views:
        - desktop
      fingerprint: 56c4a3937ec419d14ba4534c0091b23ab09f24329b39877ae40602d6e8cc3e47
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-ticket-header-unassigned.png
  ```

  #### Contract
  ```yaml
  outputs:
    diff:
      required: false
      schema:
        $ref: '#/definitions/CaptureFile'
      submission: direct
      validators:
        - image
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-ticket-header-unassigned.png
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
          $ref: '#/definitions/ObservationCompareArtifact'
      submission: data
      validators: []
  ```

  #### Results
  <!-- done -->

- [x] compare-observations — ticket-header-done

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: bb-theme-layout-page-header--ticket-done
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - component-ticket-header-done
      states:
        - default
      views:
        - desktop
      fingerprint: 590dcf6df59c06d5b7b4f1dd8c585e909e48a336db85f9c3650778f33e20976f
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/ed419b4ae441eced/13371f9181cae06e
      package: component
      subjects:
        - ticket-header-done
      states:
        - default
      views:
        - desktop
      fingerprint: 7de781f82a45f52a0469f5ea9e0fb4205c036c13d7c3edbc5989b395a0f7144d
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-ticket-header-done.png
  ```

  #### Contract
  ```yaml
  outputs:
    diff:
      required: false
      schema:
        $ref: '#/definitions/CaptureFile'
      submission: direct
      validators:
        - image
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-ticket-header-done.png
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
          $ref: '#/definitions/ObservationCompareArtifact'
      submission: data
      validators: []
  ```

  #### Results
  <!-- done -->

- [x] compare-observations — ticket-header-cancelled

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: bb-theme-layout-page-header--ticket-cancelled
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - component-ticket-header-cancelled
      states:
        - default
      views:
        - desktop
      fingerprint: 8c9c30f5b4ff2e8b156154ef9fcfd308712a1ac286f718f4e913b1a179f49fe1
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/352affb7dc741a54/656d6453bb37b68b
      package: component
      subjects:
        - ticket-header-cancelled
      states:
        - default
      views:
        - desktop
      fingerprint: f9675422f7bcc0119e7b3e210ddc8859927a4ea5309147cf0b88bdfc3782d8c9
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-ticket-header-cancelled.png
  ```

  #### Contract
  ```yaml
  outputs:
    diff:
      required: false
      schema:
        $ref: '#/definitions/CaptureFile'
      submission: direct
      validators:
        - image
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-05-bakers-451-verify-ticket-detail-and-header-states/diff-ticket-header-cancelled.png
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
          $ref: '#/definitions/ObservationCompareArtifact'
      submission: data
      validators: []
  ```

  #### Results
  <!-- done -->

### Step: triage
Context: [ctx:cli-surface]

- [x] triage — triage-ticket-detail

  Instruction: task:triage

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail
  issues: []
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
  ```

  #### Results
  <!-- done -->

- [x] triage — triage-property-row

  Instruction: task:triage

  #### Params
  ```yaml
  story_id: bb-theme-data-display-property-row--select
  issues: []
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
  ```

  #### Results
  <!-- done -->

- [x] triage — triage-save-status

  Instruction: task:triage

  #### Params
  ```yaml
  story_id: bb-theme-data-display-save-status--saving
  issues: []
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
  ```

  #### Results
  <!-- done -->

- [x] triage — triage-ticket-header

  Instruction: task:triage

  #### Params
  ```yaml
  story_id: bb-theme-layout-page-header--ticket-run-active
  issues: []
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
  ```

  #### Results
  <!-- done -->

### Step: outtake
Context: [ctx:cli-surface]

- [x] outtake--design — outtake-ticket-detail

  Instruction: task:outtake--design

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail
  issues: []
  reference: []
  ```

  #### Contract
  ```yaml
  outputs: {}
  ```

  #### Results
  <!-- done -->

- [x] outtake--design — outtake-property-row

  Instruction: task:outtake--design

  #### Params
  ```yaml
  story_id: bb-theme-data-display-property-row--select
  issues: []
  reference: []
  ```

  #### Contract
  ```yaml
  outputs: {}
  ```

  #### Results
  <!-- done -->

- [x] outtake--design — outtake-save-status

  Instruction: task:outtake--design

  #### Params
  ```yaml
  story_id: bb-theme-data-display-save-status--saving
  issues: []
  reference: []
  ```

  #### Contract
  ```yaml
  outputs: {}
  ```

  #### Results
  <!-- done -->

- [x] outtake--design — outtake-ticket-header

  Instruction: task:outtake--design

  #### Params
  ```yaml
  story_id: bb-theme-layout-page-header--ticket-run-active
  issues: []
  reference: []
  ```

  #### Contract
  ```yaml
  outputs: {}
  ```

  #### Results
  <!-- done -->

