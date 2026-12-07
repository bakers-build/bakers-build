# Plan: design-verify
<!-- digest: 20711c0e61118b7a34c28c8f3e1644260f92f2c785f60082ec30af7eafaaefd7 -->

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
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/e237007a9c1b22b6/7a1b781065565ce8
      package: component
      subjects:
        - ticket-detail-header
      states:
        - review
      views:
        - desktop
      fingerprint: e68d19524f9c603b4ed242f94831250bd5b719b12b86c700592260884c5aff0f
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-06-bakers-451-verify-e83dd63d3/diff-ticket-detail-header.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-06-bakers-451-verify-e83dd63d3/diff-ticket-detail-header.png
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

- [x] compare-observations — ticket-detail-inspector-properties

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
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/e237007a9c1b22b6/7a1b781065565ce8
      package: component
      subjects:
        - ticket-detail-inspector-properties
      states:
        - review
      views:
        - desktop
      fingerprint: bdf1a31e53cac89881e5a4f5fd9b2e3c34a896b2ffb6dc47e0d8cf913b1c3a52
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-06-bakers-451-verify-e83dd63d3/diff-ticket-detail-inspector-properties.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-06-bakers-451-verify-e83dd63d3/diff-ticket-detail-inspector-properties.png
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
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/67524666228a41bb/0c21193abbf71dd9
      package: component
      subjects:
        - ticket-header-run-active
      states:
        - review
      views:
        - desktop
      fingerprint: 13d65c4407bddda97127e79afc62d6a64850493d36d32561f284995c4371d23a
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-06-bakers-451-verify-e83dd63d3/diff-ticket-header-run-active.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-06-bakers-451-verify-e83dd63d3/diff-ticket-header-run-active.png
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
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/688fe1a76ba443c3/6e012c3c8e704272
      package: component
      subjects:
        - ticket-header-run-failed
      states:
        - review
      views:
        - desktop
      fingerprint: 478f29f4ff9d90017daabc088e6dbb309f4bcba9c3cb36e4bc118cf957af0cb6
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-06-bakers-451-verify-e83dd63d3/diff-ticket-header-run-failed.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-06-bakers-451-verify-e83dd63d3/diff-ticket-header-run-failed.png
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
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/4d267456198120ac/f50bf5c30c7c754c
      package: component
      subjects:
        - ticket-header-run-stuck
      states:
        - review
      views:
        - desktop
      fingerprint: 266bcc6d0146f8b3fa089eba0cf840c996b3352c1d4930a6c502e7c5b3e06fcf
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-06-bakers-451-verify-e83dd63d3/diff-ticket-header-run-stuck.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-06-bakers-451-verify-e83dd63d3/diff-ticket-header-run-stuck.png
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
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/e6b99bdddf912b28/0d7836cb167d05ee
      package: component
      subjects:
        - ticket-header-runner-offline
      states:
        - review
      views:
        - desktop
      fingerprint: 7721792721951c1288bb144beeddd33a25211cec0fb843ad51bd587966cad54b
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-06-bakers-451-verify-e83dd63d3/diff-ticket-header-runner-offline.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-06-bakers-451-verify-e83dd63d3/diff-ticket-header-runner-offline.png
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
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/afa9cd84aa0fadc6/e14ef094f897c377
      package: component
      subjects:
        - ticket-header-frozen
      states:
        - review
      views:
        - desktop
      fingerprint: 9942a52342ff2a9db5539ecdfe4aa61230d64e13dac764064d448c635893fdba
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-06-bakers-451-verify-e83dd63d3/diff-ticket-header-frozen.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-06-bakers-451-verify-e83dd63d3/diff-ticket-header-frozen.png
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
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/4ff40a3c0965af48/c2a5c4572f8ebb6a
      package: component
      subjects:
        - ticket-header-blocked
      states:
        - review
      views:
        - desktop
      fingerprint: 5ddd085a7d8de77c00f6bad7d8de54ee293aa84642740b51f0e5054597e32c08
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-06-bakers-451-verify-e83dd63d3/diff-ticket-header-blocked.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-06-bakers-451-verify-e83dd63d3/diff-ticket-header-blocked.png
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
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/a8309131f5f4c96f/5cf402bfe5b3d25a
      package: component
      subjects:
        - ticket-header-unassigned
      states:
        - review
      views:
        - desktop
      fingerprint: c2de7c3376050d7f82b1c611f20c3781d03f38dce53ff0b19d1b80c44a045959
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-06-bakers-451-verify-e83dd63d3/diff-ticket-header-unassigned.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-06-bakers-451-verify-e83dd63d3/diff-ticket-header-unassigned.png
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
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/ed419b4ae441eced/dda808946f7523ad
      package: component
      subjects:
        - ticket-header-done
      states:
        - review
      views:
        - desktop
      fingerprint: ad4a4ce6b69c0fa314837d1463113154c7a58a7df0902cc961ff125d07e55cc9
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-06-bakers-451-verify-e83dd63d3/diff-ticket-header-done.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-06-bakers-451-verify-e83dd63d3/diff-ticket-header-done.png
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
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/352affb7dc741a54/eacc900474a77fe6
      package: component
      subjects:
        - ticket-header-cancelled
      states:
        - review
      views:
        - desktop
      fingerprint: 4a5fba6853434126436fb086b3e568a5dd4efba30f41e5ac8534358a3c4a626a
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-06-bakers-451-verify-e83dd63d3/diff-ticket-header-cancelled.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-06-bakers-451-verify-e83dd63d3/diff-ticket-header-cancelled.png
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

- [x] compare-observations — list-plain-properties

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: bb-theme-data-display-list--plain-properties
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
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/0d06247f050b2e2c/acb29234f9b48d3b
      package: component
      subjects:
        - list-plain-properties
      states:
        - review
      views:
        - desktop
      fingerprint: 3cb37156b272e6ff24876da478b2c703797594963cdf4db35ca5aa579717aa56
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-06-bakers-451-verify-e83dd63d3/diff-list-plain-properties.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-06-bakers-451-verify-e83dd63d3/diff-list-plain-properties.png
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

- [x] compare-observations — list-plain-save-states

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: bb-theme-data-display-list--plain-save-states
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
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/f19c7a1d358cdf43/9bf14954c6df5fb6
      package: component
      subjects:
        - list-plain-save-states
      states:
        - review
      views:
        - desktop
      fingerprint: 4ef2910d9e8c2436c26ac65535354b0f78a54a24f20a5aa15f8046b0f5c5a15f
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-06-bakers-451-verify-e83dd63d3/diff-list-plain-save-states.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-06-bakers-451-verify-e83dd63d3/diff-list-plain-save-states.png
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

- [x] compare-observations — save-status-default

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: bb-theme-data-display-save-status--default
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
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/05d76728e9618136/27c39a6d52466e79
      package: component
      subjects:
        - save-status-default
      states:
        - review
      views:
        - desktop
      fingerprint: d892c0906f6f6e60e939ca45aacf9aaeccf67a008da51dfb6352d013f453cce4
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-06-bakers-451-verify-e83dd63d3/diff-save-status-default.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-06-bakers-451-verify-e83dd63d3/diff-save-status-default.png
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
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/1260625d8c8e7c6c/e049d4e6fab992a8
      package: component
      subjects:
        - save-status-saving
      states:
        - review
      views:
        - desktop
      fingerprint: 970a04e51ddd6b8cd819375a60f94601010ee8980949965997d7573baa2e1294
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-06-bakers-451-verify-e83dd63d3/diff-save-status-saving.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-06-bakers-451-verify-e83dd63d3/diff-save-status-saving.png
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
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/a3cbf957e161e505/59d34e024ca6932e
      package: component
      subjects:
        - save-status-saved
      states:
        - review
      views:
        - desktop
      fingerprint: 2ff512785a5cb21e01eb3b806a8e10f4f04a0e773e761dcdfd8da2a3950f96e4
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-06-bakers-451-verify-e83dd63d3/diff-save-status-saved.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-06-bakers-451-verify-e83dd63d3/diff-save-status-saved.png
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
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/ffafbdc48cc1e72e/dfc367a81f321850
      package: component
      subjects:
        - save-status-refused
      states:
        - review
      views:
        - desktop
      fingerprint: 2e07bd3bf25ea27dfad7389e290aadb1e1e4d7303212ffade2158fc2195f74db
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-06-bakers-451-verify-e83dd63d3/diff-save-status-refused.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-06-bakers-451-verify-e83dd63d3/diff-save-status-refused.png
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

- [x] triage — triage-property-components

  Instruction: task:triage

  #### Params
  ```yaml
  story_id: bb-theme-data-display-list--plain-properties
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

- [x] outtake--design — outtake-property-components

  Instruction: task:outtake--design

  #### Params
  ```yaml
  story_id: bb-theme-data-display-list--plain-properties
  issues: []
  reference: []
  ```

  #### Contract
  ```yaml
  outputs: {}
  ```

  #### Results
  <!-- done -->

