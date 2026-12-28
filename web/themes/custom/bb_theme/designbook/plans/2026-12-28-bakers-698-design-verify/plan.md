# Plan: design-verify
<!-- digest: 0716454e988cd6372f19b6c6527e3be86a7fe60f12f18bf98a26a078c2526cc9 -->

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
### task:compare-observations (task, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/design/tasks/compare-observations.md)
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

### task:triage (task, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/design/tasks/triage.md)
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

### task:outtake--design (task, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/design/tasks/outtake--design.md)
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

### ctx:compare-observations (rule, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/design/rules/compare-observations.md)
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

- [x] compare-observations — account-fixed-monthly-header

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-projects-scenes--billing-account-fixed-monthly
  comparison:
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
    actual_query:
      reference: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/references/3bc156072b65cbc5/53b4b99aeab26327
      package: component
      subjects:
        - account-fixed-monthly-header
      states:
        - fixed-monthly
      views:
        - desktop
      fingerprint: c9a7289e1de58ad9e93e136c1b87d2c0b3c4575cc3561009b2136100b7d7cb28
    threshold: 0.02
    diff_path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-fixed-monthly-header.png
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
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-fixed-monthly-header.png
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

- [x] compare-observations — account-fixed-monthly-figures

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-projects-scenes--billing-account-fixed-monthly
  comparison:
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
    actual_query:
      reference: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/references/3bc156072b65cbc5/53b4b99aeab26327
      package: component
      subjects:
        - account-fixed-monthly-figures
      states:
        - fixed-monthly
      views:
        - desktop
      fingerprint: b53d8abb87be648bc13d0ff381c72bd12308d8c462bbe2a4aa2389f3f8474061
    threshold: 0.02
    diff_path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-fixed-monthly-figures.png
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
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-fixed-monthly-figures.png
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

- [x] compare-observations — account-fixed-monthly-months

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-projects-scenes--billing-account-fixed-monthly
  comparison:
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
    actual_query:
      reference: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/references/3bc156072b65cbc5/53b4b99aeab26327
      package: component
      subjects:
        - account-fixed-monthly-months
      states:
        - fixed-monthly
      views:
        - desktop
      fingerprint: d2287150928407c55274d98cb783aae7adb57f0e72143d4e7508c465c4ae41e5
    threshold: 0.02
    diff_path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-fixed-monthly-months.png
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
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-fixed-monthly-months.png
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

- [x] compare-observations — account-fixed-monthly-people

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-projects-scenes--billing-account-fixed-monthly
  comparison:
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
    actual_query:
      reference: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/references/3bc156072b65cbc5/53b4b99aeab26327
      package: component
      subjects:
        - account-fixed-monthly-people
      states:
        - fixed-monthly
      views:
        - desktop
      fingerprint: 2a2a04a2d498ac3a6350b9f65cbee520f135747896b1f9997eba93f66d46e449
    threshold: 0.02
    diff_path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-fixed-monthly-people.png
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
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-fixed-monthly-people.png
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

- [x] compare-observations — account-fixed-monthly-panel

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-projects-scenes--billing-account-fixed-monthly
  comparison:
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
    actual_query:
      reference: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/references/3bc156072b65cbc5/53b4b99aeab26327
      package: component
      subjects:
        - account-fixed-monthly-panel
      states:
        - fixed-monthly
      views:
        - desktop
      fingerprint: bdedf5551e6874de12d2276bf3ed3af47c670714a79012d8a34a03648c721b1f
    threshold: 0.02
    diff_path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-fixed-monthly-panel.png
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
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-fixed-monthly-panel.png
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

- [x] compare-observations — account-non-billable-header

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-projects-scenes--billing-account-non-billable
  comparison:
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
    actual_query:
      reference: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/references/6ca849e30ec34ab5/b92c98e0d676ba17
      package: component
      subjects:
        - account-non-billable-header
      states:
        - non-billable
      views:
        - desktop
      fingerprint: 98a1166511f3c3ed9276db277d4fd31c5a8743e27c82956788f2a60a0a27a98c
    threshold: 0.02
    diff_path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-non-billable-header.png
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
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-non-billable-header.png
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

- [x] compare-observations — account-non-billable-figures

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-projects-scenes--billing-account-non-billable
  comparison:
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
    actual_query:
      reference: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/references/6ca849e30ec34ab5/b92c98e0d676ba17
      package: component
      subjects:
        - account-non-billable-figures
      states:
        - non-billable
      views:
        - desktop
      fingerprint: b5b6d6592efc66983487234a0b9c55ab8c663c3354dd18575a309d779977d17e
    threshold: 0.02
    diff_path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-non-billable-figures.png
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
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-non-billable-figures.png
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

- [x] compare-observations — account-non-billable-months

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-projects-scenes--billing-account-non-billable
  comparison:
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
    actual_query:
      reference: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/references/6ca849e30ec34ab5/b92c98e0d676ba17
      package: component
      subjects:
        - account-non-billable-months
      states:
        - non-billable
      views:
        - desktop
      fingerprint: cb663899fefdf1503ea06303716d93b712fc6edb9e20a8ec2285404d07f85397
    threshold: 0.02
    diff_path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-non-billable-months.png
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
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-non-billable-months.png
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

- [x] compare-observations — account-non-billable-people

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-projects-scenes--billing-account-non-billable
  comparison:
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
    actual_query:
      reference: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/references/6ca849e30ec34ab5/b92c98e0d676ba17
      package: component
      subjects:
        - account-non-billable-people
      states:
        - non-billable
      views:
        - desktop
      fingerprint: c923ce16ea5fd76684cc4e1e7eabb7f330bca7804c5dded9bb147d45f85b50b3
    threshold: 0.02
    diff_path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-non-billable-people.png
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
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-non-billable-people.png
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

- [x] compare-observations — account-non-billable-panel

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-projects-scenes--billing-account-non-billable
  comparison:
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
    actual_query:
      reference: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/references/6ca849e30ec34ab5/b92c98e0d676ba17
      package: component
      subjects:
        - account-non-billable-panel
      states:
        - non-billable
      views:
        - desktop
      fingerprint: 83f4ee20ade35e84cc0db3ee8d0334eac9b87e1e832e66a606666037d2cdb073
    threshold: 0.02
    diff_path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-non-billable-panel.png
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
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-non-billable-panel.png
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

- [x] compare-observations — account-fixed-milestones-header

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-projects-scenes--billing-account-fixed-milestones
  comparison:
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
    actual_query:
      reference: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/references/a9041b448dd3a6e5/231f4419e2dbe622
      package: component
      subjects:
        - account-fixed-milestones-header
      states:
        - fixed-milestones
      views:
        - desktop
      fingerprint: 7054c32c72b7129137e7f19ec08dfe08df832ba46c40be3f38f82f0c3682c1e4
    threshold: 0.02
    diff_path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-fixed-milestones-header.png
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
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-fixed-milestones-header.png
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

- [x] compare-observations — account-fixed-milestones-figures

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-projects-scenes--billing-account-fixed-milestones
  comparison:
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
    actual_query:
      reference: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/references/a9041b448dd3a6e5/231f4419e2dbe622
      package: component
      subjects:
        - account-fixed-milestones-figures
      states:
        - fixed-milestones
      views:
        - desktop
      fingerprint: d5f4d0f9134448c72b8a6a4639d88bf0a13696f1e7006bb73c6b2ee19ba493cd
    threshold: 0.02
    diff_path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-fixed-milestones-figures.png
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
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-fixed-milestones-figures.png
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

- [x] compare-observations — account-fixed-milestones-milestones

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-projects-scenes--billing-account-fixed-milestones
  comparison:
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
    actual_query:
      reference: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/references/a9041b448dd3a6e5/231f4419e2dbe622
      package: component
      subjects:
        - account-fixed-milestones-milestones
      states:
        - fixed-milestones
      views:
        - desktop
      fingerprint: ed3f87531a5ccebf17d8ae765dddd7f5e04f68f82e465d43ec638868237acc87
    threshold: 0.02
    diff_path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-fixed-milestones-milestones.png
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
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-fixed-milestones-milestones.png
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

- [x] compare-observations — account-fixed-milestones-chart

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-projects-scenes--billing-account-fixed-milestones
  comparison:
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
    actual_query:
      reference: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/references/a9041b448dd3a6e5/231f4419e2dbe622
      package: component
      subjects:
        - account-fixed-milestones-chart
      states:
        - fixed-milestones
      views:
        - desktop
      fingerprint: 5e8785dfe36eed9646a95ad79000e7ce4eb4cc15c7929b8177534ce04469b4e7
    threshold: 0.02
    diff_path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-fixed-milestones-chart.png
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
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-fixed-milestones-chart.png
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

- [x] compare-observations — account-fixed-milestones-people

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-projects-scenes--billing-account-fixed-milestones
  comparison:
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
    actual_query:
      reference: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/references/a9041b448dd3a6e5/231f4419e2dbe622
      package: component
      subjects:
        - account-fixed-milestones-people
      states:
        - fixed-milestones
      views:
        - desktop
      fingerprint: 7874cc84bf3d5f4b14a67070f7782e61e1eaaac5a4d368451fb3908f1a2f8d9a
    threshold: 0.02
    diff_path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-fixed-milestones-people.png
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
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-fixed-milestones-people.png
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

- [x] compare-observations — account-fixed-milestones-panel

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-projects-scenes--billing-account-fixed-milestones
  comparison:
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
    actual_query:
      reference: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/references/a9041b448dd3a6e5/231f4419e2dbe622
      package: component
      subjects:
        - account-fixed-milestones-panel
      states:
        - fixed-milestones
      views:
        - desktop
      fingerprint: 2896f06e103d7d162155ffc1d96df5e37ebaca419a1fbaa00f54b9332fff63b6
    threshold: 0.02
    diff_path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-fixed-milestones-panel.png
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
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-fixed-milestones-panel.png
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

- [x] compare-observations — account-fixed-single-header

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-projects-scenes--billing-account-fixed-single
  comparison:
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
    actual_query:
      reference: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/references/4ff7ce5b3ecff88d/07044a93f14c293c
      package: component
      subjects:
        - account-fixed-single-header
      states:
        - fixed-single
      views:
        - desktop
      fingerprint: e942a1ffe857916489d551986dc6b7e1dc2f7b4e625fff677d9c9d3ca24ebb93
    threshold: 0.02
    diff_path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-fixed-single-header.png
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
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-fixed-single-header.png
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

- [x] compare-observations — account-fixed-single-figures

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-projects-scenes--billing-account-fixed-single
  comparison:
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
    actual_query:
      reference: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/references/4ff7ce5b3ecff88d/07044a93f14c293c
      package: component
      subjects:
        - account-fixed-single-figures
      states:
        - fixed-single
      views:
        - desktop
      fingerprint: e2d9d05c497c00f86e46de3d56de6a5760783623db3965e6575207466650562c
    threshold: 0.02
    diff_path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-fixed-single-figures.png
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
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-fixed-single-figures.png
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

- [x] compare-observations — account-fixed-single-fee

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-projects-scenes--billing-account-fixed-single
  comparison:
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
    actual_query:
      reference: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/references/4ff7ce5b3ecff88d/07044a93f14c293c
      package: component
      subjects:
        - account-fixed-single-fee
      states:
        - fixed-single
      views:
        - desktop
      fingerprint: 696e156a214ea47d7d94e1e89f82c114da7a81b9938498945ac71e8e53acb1ad
    threshold: 0.02
    diff_path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-fixed-single-fee.png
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
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-fixed-single-fee.png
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

- [x] compare-observations — account-fixed-single-chart

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-projects-scenes--billing-account-fixed-single
  comparison:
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
    actual_query:
      reference: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/references/4ff7ce5b3ecff88d/07044a93f14c293c
      package: component
      subjects:
        - account-fixed-single-chart
      states:
        - fixed-single
      views:
        - desktop
      fingerprint: d892a268ca4d6f9c9f170ab126cfc640a775b5dae8cddcf0355fd724ef3b345a
    threshold: 0.02
    diff_path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-fixed-single-chart.png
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
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-fixed-single-chart.png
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

- [x] compare-observations — account-fixed-single-people

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-projects-scenes--billing-account-fixed-single
  comparison:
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
    actual_query:
      reference: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/references/4ff7ce5b3ecff88d/07044a93f14c293c
      package: component
      subjects:
        - account-fixed-single-people
      states:
        - fixed-single
      views:
        - desktop
      fingerprint: 05a1d6102c53522d4dc3df230cf405612cc994d85c5b7a02f0b3fb76bac4e124
    threshold: 0.02
    diff_path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-fixed-single-people.png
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
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-fixed-single-people.png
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

- [x] compare-observations — account-fixed-single-panel

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-projects-scenes--billing-account-fixed-single
  comparison:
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
    actual_query:
      reference: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/references/4ff7ce5b3ecff88d/07044a93f14c293c
      package: component
      subjects:
        - account-fixed-single-panel
      states:
        - fixed-single
      views:
        - desktop
      fingerprint: 57907f7693f8827b5537fc7bf3a35ebe19d92c27d56ddefbafc78c9ccbb621d5
    threshold: 0.02
    diff_path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-fixed-single-panel.png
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
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-fixed-single-panel.png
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

- [x] compare-observations — account-time-and-materials-header

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-projects-scenes--billing-account-time-and-materials
  comparison:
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
    actual_query:
      reference: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/references/4a02a211ab79cec1/d757aaeef8a3781d
      package: component
      subjects:
        - account-time-and-materials-header
      states:
        - time-and-materials
      views:
        - desktop
      fingerprint: 3938ac129b3c0d9a81c365d220bf13913b4877e4ec9dddf0e50abf0524abc415
    threshold: 0.02
    diff_path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-time-and-materials-header.png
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
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-time-and-materials-header.png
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

- [x] compare-observations — account-time-and-materials-figures

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-projects-scenes--billing-account-time-and-materials
  comparison:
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
    actual_query:
      reference: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/references/4a02a211ab79cec1/d757aaeef8a3781d
      package: component
      subjects:
        - account-time-and-materials-figures
      states:
        - time-and-materials
      views:
        - desktop
      fingerprint: 80ffb4eb37f80c7723d5b40789f09e0bb3f7c4960e9f629014ff9fb5e1444572
    threshold: 0.02
    diff_path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-time-and-materials-figures.png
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
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-time-and-materials-figures.png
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

- [x] compare-observations — account-time-and-materials-chart

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-projects-scenes--billing-account-time-and-materials
  comparison:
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
    actual_query:
      reference: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/references/4a02a211ab79cec1/d757aaeef8a3781d
      package: component
      subjects:
        - account-time-and-materials-chart
      states:
        - time-and-materials
      views:
        - desktop
      fingerprint: 609e441291b68cfdbf0525e25d23b1314f67b6da3ded68a6c7c6c05381820e86
    threshold: 0.02
    diff_path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-time-and-materials-chart.png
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
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-time-and-materials-chart.png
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

- [x] compare-observations — account-time-and-materials-months

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-projects-scenes--billing-account-time-and-materials
  comparison:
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
    actual_query:
      reference: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/references/4a02a211ab79cec1/d757aaeef8a3781d
      package: component
      subjects:
        - account-time-and-materials-months
      states:
        - time-and-materials
      views:
        - desktop
      fingerprint: 6dc675076f0b8cbe1de06b30b143803ca12d7c3827f614d8368743f990be949f
    threshold: 0.02
    diff_path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-time-and-materials-months.png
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
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-time-and-materials-months.png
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

- [x] compare-observations — account-time-and-materials-people

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-projects-scenes--billing-account-time-and-materials
  comparison:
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
    actual_query:
      reference: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/references/4a02a211ab79cec1/d757aaeef8a3781d
      package: component
      subjects:
        - account-time-and-materials-people
      states:
        - time-and-materials
      views:
        - desktop
      fingerprint: c55e4d2932ac8bb50fbe3409c8744b5cb4d755f4295ec6855662dc46cf390360
    threshold: 0.02
    diff_path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-time-and-materials-people.png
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
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-time-and-materials-people.png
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

- [x] compare-observations — account-time-and-materials-panel

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-projects-scenes--billing-account-time-and-materials
  comparison:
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
    actual_query:
      reference: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/references/4a02a211ab79cec1/d757aaeef8a3781d
      package: component
      subjects:
        - account-time-and-materials-panel
      states:
        - time-and-materials
      views:
        - desktop
      fingerprint: 6570eb38ab4d2aeefc29e226318ca83ae6535b9543a36b97965922aebb405748
    threshold: 0.02
    diff_path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-time-and-materials-panel.png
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
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-698-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-698-design-verify/diff-account-time-and-materials-panel.png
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

- [x] triage — billing account

  Instruction: task:triage

  #### Params
  ```yaml
  story_id: designbook-sections-projects-scenes--billing-account-fixed-monthly
  issues:
    - id: issue-001
      story_id: designbook-sections-projects-scenes--billing-account-fixed-monthly
      checkKey: account-fixed-monthly-header
      severity: minor
      check: content
      file_hint: ticket
      description: 'Planned differences: no "Create billing sheet", no tabs, no panel dropdowns, sample shell sidebar.'
      details: 'ACCEPTED: planned by the ticket.'
    - id: issue-002
      story_id: designbook-sections-projects-scenes--billing-account-fixed-monthly
      checkKey: account-fixed-monthly-header
      severity: minor
      check: visual
      file_hint: measurement
      description: Pixel diff 0.0246 is over the threshold 0.02; the tool rates it major. The actual is one region, the reference the whole page.
      details: 'FRAMING: the number does not measure the region. Content and structure were compared by eye.'
    - id: issue-003
      story_id: designbook-sections-projects-scenes--billing-account-fixed-monthly
      checkKey: account-fixed-monthly-figures
      severity: minor
      check: visual
      file_hint: measurement
      description: Pixel diff 0.024399999999999998 is over the threshold 0.02; the tool rates it major. The actual is one region, the reference the whole page.
      details: 'FRAMING: the number does not measure the region. Content and structure were compared by eye.'
    - id: issue-004
      story_id: designbook-sections-projects-scenes--billing-account-fixed-monthly
      checkKey: account-fixed-monthly-months
      severity: major
      check: typography
      file_hint: components/table
      description: '"December 2026" is weight 400 while the other months are weight 600, so the current month looks less important than the past ones; reference shows all months bold.'
      details: 'OPEN: first line of a two-line row header needs weight 600.'
    - id: issue-005
      story_id: designbook-sections-projects-scenes--billing-account-fixed-monthly
      checkKey: account-fixed-monthly-months
      severity: minor
      check: typography
      file_hint: components/table
      description: 'Total row: recorded €21,890 is weight 400 next to totals in weight 600.'
      details: 'OPEN: first line of a two-line total needs weight 600.'
    - id: issue-006
      story_id: designbook-sections-projects-scenes--billing-account-fixed-monthly
      checkKey: account-fixed-monthly-months
      severity: minor
      check: visual
      file_hint: measurement
      description: Pixel diff 0.0301 is over the threshold 0.02; the tool rates it major. The actual is one region, the reference the whole page.
      details: 'FRAMING: the number does not measure the region. Content and structure were compared by eye.'
    - id: issue-007
      story_id: designbook-sections-projects-scenes--billing-account-fixed-monthly
      checkKey: account-fixed-monthly-people
      severity: minor
      check: visual
      file_hint: measurement
      description: Pixel diff 0.024399999999999998 is over the threshold 0.02; the tool rates it major. The actual is one region, the reference the whole page.
      details: 'FRAMING: the number does not measure the region. Content and structure were compared by eye.'
    - id: issue-008
      story_id: designbook-sections-projects-scenes--billing-account-fixed-monthly
      checkKey: account-fixed-monthly-panel
      severity: minor
      check: visual
      file_hint: measurement
      description: Pixel diff 0.0248 is over the threshold 0.02; the tool rates it major. The actual is one region, the reference the whole page.
      details: 'FRAMING: the number does not measure the region. Content and structure were compared by eye.'
    - id: issue-009
      story_id: designbook-sections-projects-scenes--billing-account-non-billable
      checkKey: account-non-billable-header
      severity: minor
      check: content
      file_hint: ticket
      description: 'Planned differences: no tabs, no panel dropdowns, English name, sample shell sidebar.'
      details: 'ACCEPTED: planned by the ticket.'
    - id: issue-010
      story_id: designbook-sections-projects-scenes--billing-account-non-billable
      checkKey: account-non-billable-figures
      severity: minor
      check: layout
      file_hint: stat row
      description: Three figures spread over the full width; reference keeps the four-column grid and leaves the fourth place empty.
      details: 'OPEN: use four columns also for three figures.'
    - id: issue-011
      story_id: designbook-sections-projects-scenes--billing-account-non-billable
      checkKey: account-non-billable-months
      severity: minor
      check: layout
      file_hint: components/table
      description: Hours and Of budget stretch to the right edge; reference keeps them near the month and leaves the right side empty.
      details: 'OPEN: confirm or set the column widths.'
    - id: issue-012
      story_id: designbook-sections-projects-scenes--billing-account-fixed-milestones
      checkKey: account-fixed-milestones-header
      severity: minor
      check: content
      file_hint: ticket
      description: 'Planned differences: no "Create billing sheet", no tabs, no panel dropdowns, no "Harvest: …" lines, "Release" instead of "Planned", English names, sample shell sidebar, chart to scale with the budget line.'
      details: 'ACCEPTED: planned by the ticket.'
    - id: issue-013
      story_id: designbook-sections-projects-scenes--billing-account-fixed-milestones
      checkKey: account-fixed-milestones-header
      severity: minor
      check: visual
      file_hint: measurement
      description: Pixel diff 0.0861 is over the threshold 0.02; the tool rates it major. The actual is one region, the reference the whole page.
      details: 'FRAMING: the number does not measure the region. Content and structure were compared by eye.'
    - id: issue-014
      story_id: designbook-sections-projects-scenes--billing-account-fixed-milestones
      checkKey: account-fixed-milestones-figures
      severity: minor
      check: visual
      file_hint: measurement
      description: Pixel diff 0.08560000000000001 is over the threshold 0.02; the tool rates it major. The actual is one region, the reference the whole page.
      details: 'FRAMING: the number does not measure the region. Content and structure were compared by eye.'
    - id: issue-015
      story_id: designbook-sections-projects-scenes--billing-account-fixed-milestones
      checkKey: account-fixed-milestones-milestones
      severity: minor
      check: typography
      file_hint: components/table
      description: 'Total row: recorded €105,930 is weight 400 next to totals in weight 600.'
      details: 'OPEN: first line of a two-line total needs weight 600.'
    - id: issue-016
      story_id: designbook-sections-projects-scenes--billing-account-fixed-milestones
      checkKey: account-fixed-milestones-milestones
      severity: minor
      check: visual
      file_hint: measurement
      description: Pixel diff 0.09179999999999999 is over the threshold 0.02; the tool rates it major. The actual is one region, the reference the whole page.
      details: 'FRAMING: the number does not measure the region. Content and structure were compared by eye.'
    - id: issue-017
      story_id: designbook-sections-projects-scenes--billing-account-fixed-milestones
      checkKey: account-fixed-milestones-chart
      severity: minor
      check: layout
      file_hint: components/threshold-chart
      description: The €140,000 grid line runs through the "Budget €133,760" label.
      details: 'OPEN: same fix as for the time-and-materials chart label.'
    - id: issue-018
      story_id: designbook-sections-projects-scenes--billing-account-fixed-milestones
      checkKey: account-fixed-milestones-chart
      severity: minor
      check: visual
      file_hint: measurement
      description: Pixel diff 0.0888 is over the threshold 0.02; the tool rates it major. The actual is one region, the reference the whole page.
      details: 'FRAMING: the number does not measure the region. Content and structure were compared by eye.'
    - id: issue-019
      story_id: designbook-sections-projects-scenes--billing-account-fixed-milestones
      checkKey: account-fixed-milestones-people
      severity: minor
      check: visual
      file_hint: measurement
      description: Pixel diff 0.0859 is over the threshold 0.02; the tool rates it major. The actual is one region, the reference the whole page.
      details: 'FRAMING: the number does not measure the region. Content and structure were compared by eye.'
    - id: issue-020
      story_id: designbook-sections-projects-scenes--billing-account-fixed-milestones
      checkKey: account-fixed-milestones-panel
      severity: minor
      check: layout
      file_hint: properties panel
      description: '"Next to release" wraps to two lines; reference keeps it on one.'
      details: 'OPEN: widen the label column or the panel.'
    - id: issue-021
      story_id: designbook-sections-projects-scenes--billing-account-fixed-milestones
      checkKey: account-fixed-milestones-panel
      severity: minor
      check: visual
      file_hint: measurement
      description: Pixel diff 0.0862 is over the threshold 0.02; the tool rates it major. The actual is one region, the reference the whole page.
      details: 'FRAMING: the number does not measure the region. Content and structure were compared by eye.'
    - id: issue-022
      story_id: designbook-sections-projects-scenes--billing-account-fixed-single
      checkKey: account-fixed-single-header
      severity: minor
      check: content
      file_hint: ticket
      description: 'Planned differences: no "Create billing sheet", no tabs, no panel dropdowns, sample shell sidebar, chart to scale with the fee line.'
      details: 'ACCEPTED: planned by the ticket.'
    - id: issue-023
      story_id: designbook-sections-projects-scenes--billing-account-fixed-single
      checkKey: account-fixed-single-header
      severity: minor
      check: visual
      file_hint: measurement
      description: Pixel diff 0.0217 is over the threshold 0.02; the tool rates it major. The actual is one region, the reference the whole page.
      details: 'FRAMING: the number does not measure the region. Content and structure were compared by eye.'
    - id: issue-024
      story_id: designbook-sections-projects-scenes--billing-account-fixed-single
      checkKey: account-fixed-single-figures
      severity: minor
      check: visual
      file_hint: measurement
      description: Pixel diff 0.021400000000000002 is over the threshold 0.02; the tool rates it major. The actual is one region, the reference the whole page.
      details: 'FRAMING: the number does not measure the region. Content and structure were compared by eye.'
    - id: issue-025
      story_id: designbook-sections-projects-scenes--billing-account-fixed-single
      checkKey: account-fixed-single-fee
      severity: minor
      check: typography
      file_hint: components/table
      description: '"Project fee" is weight 400; reference shows it bold like every first column.'
      details: 'OPEN: first line of a two-line row header needs weight 600, as in one-line row headers.'
    - id: issue-026
      story_id: designbook-sections-projects-scenes--billing-account-fixed-single
      checkKey: account-fixed-single-fee
      severity: minor
      check: visual
      file_hint: measurement
      description: Pixel diff 0.0231 is over the threshold 0.02; the tool rates it major. The actual is one region, the reference the whole page.
      details: 'FRAMING: the number does not measure the region. Content and structure were compared by eye.'
    - id: issue-027
      story_id: designbook-sections-projects-scenes--billing-account-fixed-single
      checkKey: account-fixed-single-chart
      severity: minor
      check: visual
      file_hint: measurement
      description: Pixel diff 0.024300000000000002 is over the threshold 0.02; the tool rates it major. The actual is one region, the reference the whole page.
      details: 'FRAMING: the number does not measure the region. Content and structure were compared by eye.'
    - id: issue-028
      story_id: designbook-sections-projects-scenes--billing-account-fixed-single
      checkKey: account-fixed-single-people
      severity: minor
      check: visual
      file_hint: measurement
      description: Pixel diff 0.0217 is over the threshold 0.02; the tool rates it major. The actual is one region, the reference the whole page.
      details: 'FRAMING: the number does not measure the region. Content and structure were compared by eye.'
    - id: issue-029
      story_id: designbook-sections-projects-scenes--billing-account-fixed-single
      checkKey: account-fixed-single-panel
      severity: minor
      check: visual
      file_hint: measurement
      description: Pixel diff 0.0218 is over the threshold 0.02; the tool rates it major. The actual is one region, the reference the whole page.
      details: 'FRAMING: the number does not measure the region. Content and structure were compared by eye.'
    - id: issue-030
      story_id: designbook-sections-projects-scenes--billing-account-time-and-materials
      checkKey: account-time-and-materials-header
      severity: minor
      check: shape
      file_hint: components/badge
      description: 'Type badge is filled #f0e9dc without an outline; reference shows an outlined pill without fill.'
      details: 'OPEN: use the outlined pill appearance.'
    - id: issue-031
      story_id: designbook-sections-projects-scenes--billing-account-time-and-materials
      checkKey: account-time-and-materials-header
      severity: minor
      check: layout
      file_hint: page header
      description: 'Header is compact: breadcrumb separator is a slash instead of a chevron, Edit is 30px high instead of 44px and sits lower, content starts 16px under the header line.'
      details: 'OPEN: house header, breadcrumb and button styles.'
    - id: issue-032
      story_id: designbook-sections-projects-scenes--billing-account-time-and-materials
      checkKey: account-time-and-materials-header
      severity: minor
      check: content
      file_hint: ticket
      description: 'Planned differences: no "Create billing sheet", no tabs, no panel dropdowns, no "(flat 264 h)", sample shell sidebar, chart to scale.'
      details: 'ACCEPTED: planned by the ticket.'
    - id: issue-033
      story_id: designbook-sections-projects-scenes--billing-account-time-and-materials
      checkKey: account-time-and-materials-header
      severity: minor
      check: visual
      file_hint: measurement
      description: Pixel diff 0.035699999999999996 is over the threshold 0.02; the tool rates it major. The actual is one region, the reference the whole page.
      details: 'FRAMING: the number does not measure the region. Content and structure were compared by eye.'
    - id: issue-034
      story_id: designbook-sections-projects-scenes--billing-account-time-and-materials
      checkKey: account-time-and-materials-figures
      severity: minor
      check: color
      file_hint: components/stat-tile, components/threshold-chart
      description: 'Critical red differs within the page: stat tile and chart message #8a2a1b, header badge and fixed-monthly table #c8432f. Reference uses one brighter red for all.'
      details: 'OPEN: use one critical text token in all places.'
    - id: issue-035
      story_id: designbook-sections-projects-scenes--billing-account-time-and-materials
      checkKey: account-time-and-materials-figures
      severity: minor
      check: typography
      file_hint: components/stat-tile
      description: Stat value is 24px, visibly larger than in the reference (about 20px).
      details: 'OPEN: house tile size; confirm or reduce.'
    - id: issue-036
      story_id: designbook-sections-projects-scenes--billing-account-time-and-materials
      checkKey: account-time-and-materials-figures
      severity: minor
      check: visual
      file_hint: measurement
      description: Pixel diff 0.0351 is over the threshold 0.02; the tool rates it major. The actual is one region, the reference the whole page.
      details: 'FRAMING: the number does not measure the region. Content and structure were compared by eye.'
    - id: issue-037
      story_id: designbook-sections-projects-scenes--billing-account-time-and-materials
      checkKey: account-time-and-materials-chart
      severity: minor
      check: content
      file_hint: components/threshold-chart
      description: '"Budget exceeded by €1,018" is shown again above the chart; the header already says it and the reference chart has no message.'
      details: 'OPEN: leave the message out of the chart on this page.'
    - id: issue-038
      story_id: designbook-sections-projects-scenes--billing-account-time-and-materials
      checkKey: account-time-and-materials-chart
      severity: minor
      check: layout
      file_hint: components/threshold-chart
      description: The "Budget €58,080" label sits on the €60,000 grid line, which runs through the text.
      details: 'OPEN: place the label below the threshold line or give it a surface background.'
    - id: issue-039
      story_id: designbook-sections-projects-scenes--billing-account-time-and-materials
      checkKey: account-time-and-materials-chart
      severity: minor
      check: content
      file_hint: components/threshold-chart
      description: Adds an "Exact values" disclosure and more height; space before the section is larger than between the other sections.
      details: 'OPEN: the disclosure is the text alternative of the house chart; keep it, align the section spacing.'
    - id: issue-040
      story_id: designbook-sections-projects-scenes--billing-account-time-and-materials
      checkKey: account-time-and-materials-chart
      severity: minor
      check: visual
      file_hint: measurement
      description: Pixel diff 0.0382 is over the threshold 0.02; the tool rates it major. The actual is one region, the reference the whole page.
      details: 'FRAMING: the number does not measure the region. Content and structure were compared by eye.'
    - id: issue-041
      story_id: designbook-sections-projects-scenes--billing-account-time-and-materials
      checkKey: account-time-and-materials-months
      severity: minor
      check: shape
      file_hint: components/table
      description: Table header has a tinted band and cells are inset 12px; reference has a plain header with a dark line and flush cells. The total row has a bottom line the reference lacks.
      details: 'OPEN: house table style, all five scenes.'
    - id: issue-042
      story_id: designbook-sections-projects-scenes--billing-account-time-and-materials
      checkKey: account-time-and-materials-months
      severity: minor
      check: shape
      file_hint: components/badge
      description: 'Status badges have a 7px radius, 20px height and muted ink #63584a on #e6ddcd; reference shows full pills with dark ink on a lighter fill.'
      details: 'OPEN: use the pill appearance, all scenes with a status column.'
    - id: issue-043
      story_id: designbook-sections-projects-scenes--billing-account-time-and-materials
      checkKey: account-time-and-materials-months
      severity: minor
      check: visual
      file_hint: measurement
      description: Pixel diff 0.038900000000000004 is over the threshold 0.02; the tool rates it major. The actual is one region, the reference the whole page.
      details: 'FRAMING: the number does not measure the region. Content and structure were compared by eye.'
    - id: issue-044
      story_id: designbook-sections-projects-scenes--billing-account-time-and-materials
      checkKey: account-time-and-materials-people
      severity: minor
      check: visual
      file_hint: measurement
      description: Pixel diff 0.0356 is over the threshold 0.02; the tool rates it major. The actual is one region, the reference the whole page.
      details: 'FRAMING: the number does not measure the region. Content and structure were compared by eye.'
    - id: issue-045
      story_id: designbook-sections-projects-scenes--billing-account-time-and-materials
      checkKey: account-time-and-materials-panel
      severity: minor
      check: typography
      file_hint: properties panel
      description: External ID value is dark and medium weight; reference shows it muted. Panel is 320px wide instead of 344px.
      details: 'OPEN: mute the External ID value.'
    - id: issue-046
      story_id: designbook-sections-projects-scenes--billing-account-time-and-materials
      checkKey: account-time-and-materials-panel
      severity: minor
      check: visual
      file_hint: measurement
      description: Pixel diff 0.0358 is over the threshold 0.02; the tool rates it major. The actual is one region, the reference the whole page.
      details: 'FRAMING: the number does not measure the region. Content and structure were compared by eye.'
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

- [x] outtake--design — billing account

  Instruction: task:outtake--design

  #### Params
  ```yaml
  story_id: designbook-sections-projects-scenes--billing-account-fixed-monthly
  issues:
    - id: issue-001
      story_id: designbook-sections-projects-scenes--billing-account-fixed-monthly
      checkKey: account-fixed-monthly-header
      severity: minor
      check: content
      file_hint: ticket
      description: 'Planned differences: no "Create billing sheet", no tabs, no panel dropdowns, sample shell sidebar.'
      details: 'ACCEPTED: planned by the ticket.'
    - id: issue-002
      story_id: designbook-sections-projects-scenes--billing-account-fixed-monthly
      checkKey: account-fixed-monthly-header
      severity: minor
      check: visual
      file_hint: measurement
      description: Pixel diff 0.0246 is over the threshold 0.02; the tool rates it major. The actual is one region, the reference the whole page.
      details: 'FRAMING: the number does not measure the region. Content and structure were compared by eye.'
    - id: issue-003
      story_id: designbook-sections-projects-scenes--billing-account-fixed-monthly
      checkKey: account-fixed-monthly-figures
      severity: minor
      check: visual
      file_hint: measurement
      description: Pixel diff 0.024399999999999998 is over the threshold 0.02; the tool rates it major. The actual is one region, the reference the whole page.
      details: 'FRAMING: the number does not measure the region. Content and structure were compared by eye.'
    - id: issue-004
      story_id: designbook-sections-projects-scenes--billing-account-fixed-monthly
      checkKey: account-fixed-monthly-months
      severity: major
      check: typography
      file_hint: components/table
      description: '"December 2026" is weight 400 while the other months are weight 600, so the current month looks less important than the past ones; reference shows all months bold.'
      details: 'OPEN: first line of a two-line row header needs weight 600.'
    - id: issue-005
      story_id: designbook-sections-projects-scenes--billing-account-fixed-monthly
      checkKey: account-fixed-monthly-months
      severity: minor
      check: typography
      file_hint: components/table
      description: 'Total row: recorded €21,890 is weight 400 next to totals in weight 600.'
      details: 'OPEN: first line of a two-line total needs weight 600.'
    - id: issue-006
      story_id: designbook-sections-projects-scenes--billing-account-fixed-monthly
      checkKey: account-fixed-monthly-months
      severity: minor
      check: visual
      file_hint: measurement
      description: Pixel diff 0.0301 is over the threshold 0.02; the tool rates it major. The actual is one region, the reference the whole page.
      details: 'FRAMING: the number does not measure the region. Content and structure were compared by eye.'
    - id: issue-007
      story_id: designbook-sections-projects-scenes--billing-account-fixed-monthly
      checkKey: account-fixed-monthly-people
      severity: minor
      check: visual
      file_hint: measurement
      description: Pixel diff 0.024399999999999998 is over the threshold 0.02; the tool rates it major. The actual is one region, the reference the whole page.
      details: 'FRAMING: the number does not measure the region. Content and structure were compared by eye.'
    - id: issue-008
      story_id: designbook-sections-projects-scenes--billing-account-fixed-monthly
      checkKey: account-fixed-monthly-panel
      severity: minor
      check: visual
      file_hint: measurement
      description: Pixel diff 0.0248 is over the threshold 0.02; the tool rates it major. The actual is one region, the reference the whole page.
      details: 'FRAMING: the number does not measure the region. Content and structure were compared by eye.'
    - id: issue-009
      story_id: designbook-sections-projects-scenes--billing-account-non-billable
      checkKey: account-non-billable-header
      severity: minor
      check: content
      file_hint: ticket
      description: 'Planned differences: no tabs, no panel dropdowns, English name, sample shell sidebar.'
      details: 'ACCEPTED: planned by the ticket.'
    - id: issue-010
      story_id: designbook-sections-projects-scenes--billing-account-non-billable
      checkKey: account-non-billable-figures
      severity: minor
      check: layout
      file_hint: stat row
      description: Three figures spread over the full width; reference keeps the four-column grid and leaves the fourth place empty.
      details: 'OPEN: use four columns also for three figures.'
    - id: issue-011
      story_id: designbook-sections-projects-scenes--billing-account-non-billable
      checkKey: account-non-billable-months
      severity: minor
      check: layout
      file_hint: components/table
      description: Hours and Of budget stretch to the right edge; reference keeps them near the month and leaves the right side empty.
      details: 'OPEN: confirm or set the column widths.'
    - id: issue-012
      story_id: designbook-sections-projects-scenes--billing-account-fixed-milestones
      checkKey: account-fixed-milestones-header
      severity: minor
      check: content
      file_hint: ticket
      description: 'Planned differences: no "Create billing sheet", no tabs, no panel dropdowns, no "Harvest: …" lines, "Release" instead of "Planned", English names, sample shell sidebar, chart to scale with the budget line.'
      details: 'ACCEPTED: planned by the ticket.'
    - id: issue-013
      story_id: designbook-sections-projects-scenes--billing-account-fixed-milestones
      checkKey: account-fixed-milestones-header
      severity: minor
      check: visual
      file_hint: measurement
      description: Pixel diff 0.0861 is over the threshold 0.02; the tool rates it major. The actual is one region, the reference the whole page.
      details: 'FRAMING: the number does not measure the region. Content and structure were compared by eye.'
    - id: issue-014
      story_id: designbook-sections-projects-scenes--billing-account-fixed-milestones
      checkKey: account-fixed-milestones-figures
      severity: minor
      check: visual
      file_hint: measurement
      description: Pixel diff 0.08560000000000001 is over the threshold 0.02; the tool rates it major. The actual is one region, the reference the whole page.
      details: 'FRAMING: the number does not measure the region. Content and structure were compared by eye.'
    - id: issue-015
      story_id: designbook-sections-projects-scenes--billing-account-fixed-milestones
      checkKey: account-fixed-milestones-milestones
      severity: minor
      check: typography
      file_hint: components/table
      description: 'Total row: recorded €105,930 is weight 400 next to totals in weight 600.'
      details: 'OPEN: first line of a two-line total needs weight 600.'
    - id: issue-016
      story_id: designbook-sections-projects-scenes--billing-account-fixed-milestones
      checkKey: account-fixed-milestones-milestones
      severity: minor
      check: visual
      file_hint: measurement
      description: Pixel diff 0.09179999999999999 is over the threshold 0.02; the tool rates it major. The actual is one region, the reference the whole page.
      details: 'FRAMING: the number does not measure the region. Content and structure were compared by eye.'
    - id: issue-017
      story_id: designbook-sections-projects-scenes--billing-account-fixed-milestones
      checkKey: account-fixed-milestones-chart
      severity: minor
      check: layout
      file_hint: components/threshold-chart
      description: The €140,000 grid line runs through the "Budget €133,760" label.
      details: 'OPEN: same fix as for the time-and-materials chart label.'
    - id: issue-018
      story_id: designbook-sections-projects-scenes--billing-account-fixed-milestones
      checkKey: account-fixed-milestones-chart
      severity: minor
      check: visual
      file_hint: measurement
      description: Pixel diff 0.0888 is over the threshold 0.02; the tool rates it major. The actual is one region, the reference the whole page.
      details: 'FRAMING: the number does not measure the region. Content and structure were compared by eye.'
    - id: issue-019
      story_id: designbook-sections-projects-scenes--billing-account-fixed-milestones
      checkKey: account-fixed-milestones-people
      severity: minor
      check: visual
      file_hint: measurement
      description: Pixel diff 0.0859 is over the threshold 0.02; the tool rates it major. The actual is one region, the reference the whole page.
      details: 'FRAMING: the number does not measure the region. Content and structure were compared by eye.'
    - id: issue-020
      story_id: designbook-sections-projects-scenes--billing-account-fixed-milestones
      checkKey: account-fixed-milestones-panel
      severity: minor
      check: layout
      file_hint: properties panel
      description: '"Next to release" wraps to two lines; reference keeps it on one.'
      details: 'OPEN: widen the label column or the panel.'
    - id: issue-021
      story_id: designbook-sections-projects-scenes--billing-account-fixed-milestones
      checkKey: account-fixed-milestones-panel
      severity: minor
      check: visual
      file_hint: measurement
      description: Pixel diff 0.0862 is over the threshold 0.02; the tool rates it major. The actual is one region, the reference the whole page.
      details: 'FRAMING: the number does not measure the region. Content and structure were compared by eye.'
    - id: issue-022
      story_id: designbook-sections-projects-scenes--billing-account-fixed-single
      checkKey: account-fixed-single-header
      severity: minor
      check: content
      file_hint: ticket
      description: 'Planned differences: no "Create billing sheet", no tabs, no panel dropdowns, sample shell sidebar, chart to scale with the fee line.'
      details: 'ACCEPTED: planned by the ticket.'
    - id: issue-023
      story_id: designbook-sections-projects-scenes--billing-account-fixed-single
      checkKey: account-fixed-single-header
      severity: minor
      check: visual
      file_hint: measurement
      description: Pixel diff 0.0217 is over the threshold 0.02; the tool rates it major. The actual is one region, the reference the whole page.
      details: 'FRAMING: the number does not measure the region. Content and structure were compared by eye.'
    - id: issue-024
      story_id: designbook-sections-projects-scenes--billing-account-fixed-single
      checkKey: account-fixed-single-figures
      severity: minor
      check: visual
      file_hint: measurement
      description: Pixel diff 0.021400000000000002 is over the threshold 0.02; the tool rates it major. The actual is one region, the reference the whole page.
      details: 'FRAMING: the number does not measure the region. Content and structure were compared by eye.'
    - id: issue-025
      story_id: designbook-sections-projects-scenes--billing-account-fixed-single
      checkKey: account-fixed-single-fee
      severity: minor
      check: typography
      file_hint: components/table
      description: '"Project fee" is weight 400; reference shows it bold like every first column.'
      details: 'OPEN: first line of a two-line row header needs weight 600, as in one-line row headers.'
    - id: issue-026
      story_id: designbook-sections-projects-scenes--billing-account-fixed-single
      checkKey: account-fixed-single-fee
      severity: minor
      check: visual
      file_hint: measurement
      description: Pixel diff 0.0231 is over the threshold 0.02; the tool rates it major. The actual is one region, the reference the whole page.
      details: 'FRAMING: the number does not measure the region. Content and structure were compared by eye.'
    - id: issue-027
      story_id: designbook-sections-projects-scenes--billing-account-fixed-single
      checkKey: account-fixed-single-chart
      severity: minor
      check: visual
      file_hint: measurement
      description: Pixel diff 0.024300000000000002 is over the threshold 0.02; the tool rates it major. The actual is one region, the reference the whole page.
      details: 'FRAMING: the number does not measure the region. Content and structure were compared by eye.'
    - id: issue-028
      story_id: designbook-sections-projects-scenes--billing-account-fixed-single
      checkKey: account-fixed-single-people
      severity: minor
      check: visual
      file_hint: measurement
      description: Pixel diff 0.0217 is over the threshold 0.02; the tool rates it major. The actual is one region, the reference the whole page.
      details: 'FRAMING: the number does not measure the region. Content and structure were compared by eye.'
    - id: issue-029
      story_id: designbook-sections-projects-scenes--billing-account-fixed-single
      checkKey: account-fixed-single-panel
      severity: minor
      check: visual
      file_hint: measurement
      description: Pixel diff 0.0218 is over the threshold 0.02; the tool rates it major. The actual is one region, the reference the whole page.
      details: 'FRAMING: the number does not measure the region. Content and structure were compared by eye.'
    - id: issue-030
      story_id: designbook-sections-projects-scenes--billing-account-time-and-materials
      checkKey: account-time-and-materials-header
      severity: minor
      check: shape
      file_hint: components/badge
      description: 'Type badge is filled #f0e9dc without an outline; reference shows an outlined pill without fill.'
      details: 'OPEN: use the outlined pill appearance.'
    - id: issue-031
      story_id: designbook-sections-projects-scenes--billing-account-time-and-materials
      checkKey: account-time-and-materials-header
      severity: minor
      check: layout
      file_hint: page header
      description: 'Header is compact: breadcrumb separator is a slash instead of a chevron, Edit is 30px high instead of 44px and sits lower, content starts 16px under the header line.'
      details: 'OPEN: house header, breadcrumb and button styles.'
    - id: issue-032
      story_id: designbook-sections-projects-scenes--billing-account-time-and-materials
      checkKey: account-time-and-materials-header
      severity: minor
      check: content
      file_hint: ticket
      description: 'Planned differences: no "Create billing sheet", no tabs, no panel dropdowns, no "(flat 264 h)", sample shell sidebar, chart to scale.'
      details: 'ACCEPTED: planned by the ticket.'
    - id: issue-033
      story_id: designbook-sections-projects-scenes--billing-account-time-and-materials
      checkKey: account-time-and-materials-header
      severity: minor
      check: visual
      file_hint: measurement
      description: Pixel diff 0.035699999999999996 is over the threshold 0.02; the tool rates it major. The actual is one region, the reference the whole page.
      details: 'FRAMING: the number does not measure the region. Content and structure were compared by eye.'
    - id: issue-034
      story_id: designbook-sections-projects-scenes--billing-account-time-and-materials
      checkKey: account-time-and-materials-figures
      severity: minor
      check: color
      file_hint: components/stat-tile, components/threshold-chart
      description: 'Critical red differs within the page: stat tile and chart message #8a2a1b, header badge and fixed-monthly table #c8432f. Reference uses one brighter red for all.'
      details: 'OPEN: use one critical text token in all places.'
    - id: issue-035
      story_id: designbook-sections-projects-scenes--billing-account-time-and-materials
      checkKey: account-time-and-materials-figures
      severity: minor
      check: typography
      file_hint: components/stat-tile
      description: Stat value is 24px, visibly larger than in the reference (about 20px).
      details: 'OPEN: house tile size; confirm or reduce.'
    - id: issue-036
      story_id: designbook-sections-projects-scenes--billing-account-time-and-materials
      checkKey: account-time-and-materials-figures
      severity: minor
      check: visual
      file_hint: measurement
      description: Pixel diff 0.0351 is over the threshold 0.02; the tool rates it major. The actual is one region, the reference the whole page.
      details: 'FRAMING: the number does not measure the region. Content and structure were compared by eye.'
    - id: issue-037
      story_id: designbook-sections-projects-scenes--billing-account-time-and-materials
      checkKey: account-time-and-materials-chart
      severity: minor
      check: content
      file_hint: components/threshold-chart
      description: '"Budget exceeded by €1,018" is shown again above the chart; the header already says it and the reference chart has no message.'
      details: 'OPEN: leave the message out of the chart on this page.'
    - id: issue-038
      story_id: designbook-sections-projects-scenes--billing-account-time-and-materials
      checkKey: account-time-and-materials-chart
      severity: minor
      check: layout
      file_hint: components/threshold-chart
      description: The "Budget €58,080" label sits on the €60,000 grid line, which runs through the text.
      details: 'OPEN: place the label below the threshold line or give it a surface background.'
    - id: issue-039
      story_id: designbook-sections-projects-scenes--billing-account-time-and-materials
      checkKey: account-time-and-materials-chart
      severity: minor
      check: content
      file_hint: components/threshold-chart
      description: Adds an "Exact values" disclosure and more height; space before the section is larger than between the other sections.
      details: 'OPEN: the disclosure is the text alternative of the house chart; keep it, align the section spacing.'
    - id: issue-040
      story_id: designbook-sections-projects-scenes--billing-account-time-and-materials
      checkKey: account-time-and-materials-chart
      severity: minor
      check: visual
      file_hint: measurement
      description: Pixel diff 0.0382 is over the threshold 0.02; the tool rates it major. The actual is one region, the reference the whole page.
      details: 'FRAMING: the number does not measure the region. Content and structure were compared by eye.'
    - id: issue-041
      story_id: designbook-sections-projects-scenes--billing-account-time-and-materials
      checkKey: account-time-and-materials-months
      severity: minor
      check: shape
      file_hint: components/table
      description: Table header has a tinted band and cells are inset 12px; reference has a plain header with a dark line and flush cells. The total row has a bottom line the reference lacks.
      details: 'OPEN: house table style, all five scenes.'
    - id: issue-042
      story_id: designbook-sections-projects-scenes--billing-account-time-and-materials
      checkKey: account-time-and-materials-months
      severity: minor
      check: shape
      file_hint: components/badge
      description: 'Status badges have a 7px radius, 20px height and muted ink #63584a on #e6ddcd; reference shows full pills with dark ink on a lighter fill.'
      details: 'OPEN: use the pill appearance, all scenes with a status column.'
    - id: issue-043
      story_id: designbook-sections-projects-scenes--billing-account-time-and-materials
      checkKey: account-time-and-materials-months
      severity: minor
      check: visual
      file_hint: measurement
      description: Pixel diff 0.038900000000000004 is over the threshold 0.02; the tool rates it major. The actual is one region, the reference the whole page.
      details: 'FRAMING: the number does not measure the region. Content and structure were compared by eye.'
    - id: issue-044
      story_id: designbook-sections-projects-scenes--billing-account-time-and-materials
      checkKey: account-time-and-materials-people
      severity: minor
      check: visual
      file_hint: measurement
      description: Pixel diff 0.0356 is over the threshold 0.02; the tool rates it major. The actual is one region, the reference the whole page.
      details: 'FRAMING: the number does not measure the region. Content and structure were compared by eye.'
    - id: issue-045
      story_id: designbook-sections-projects-scenes--billing-account-time-and-materials
      checkKey: account-time-and-materials-panel
      severity: minor
      check: typography
      file_hint: properties panel
      description: External ID value is dark and medium weight; reference shows it muted. Panel is 320px wide instead of 344px.
      details: 'OPEN: mute the External ID value.'
    - id: issue-046
      story_id: designbook-sections-projects-scenes--billing-account-time-and-materials
      checkKey: account-time-and-materials-panel
      severity: minor
      check: visual
      file_hint: measurement
      description: Pixel diff 0.0358 is over the threshold 0.02; the tool rates it major. The actual is one region, the reference the whole page.
      details: 'FRAMING: the number does not measure the region. Content and structure were compared by eye.'
  ```

  #### Contract
  ```yaml
  outputs: {}
  ```

  #### Results
  <!-- done -->

