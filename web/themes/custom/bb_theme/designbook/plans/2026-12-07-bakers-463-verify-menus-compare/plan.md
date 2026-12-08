# Plan: design-verify
<!-- digest: eb7a813907ed133490ad89f1d23e2e2adf6634fa943e7de3c7af7b2198b2c1bf -->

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

- [x] compare-observations — ticket-detail-more-menu-header

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-more-menu
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-more-menu
      states:
        - default
      views:
        - desktop
      fingerprint: e7482ab68abbabecd1ef7d8e9f17f76853277a6e0ff3f95614a8b7f0a9756a5b
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/c2bd9dfe4552e9b2/860ae0959581a823
      package: component
      subjects:
        - ticket-detail-more-menu-header
      states:
        - default
      views:
        - desktop
      fingerprint: 04221b01b32ea242c9ab79624878d8a34fbf578225c4d3ba1d388b07db17045c
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-more-menu-header.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-more-menu-header.png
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

- [x] compare-observations — ticket-detail-more-menu-main

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-more-menu
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-more-menu
      states:
        - default
      views:
        - desktop
      fingerprint: e7482ab68abbabecd1ef7d8e9f17f76853277a6e0ff3f95614a8b7f0a9756a5b
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/c2bd9dfe4552e9b2/860ae0959581a823
      package: component
      subjects:
        - ticket-detail-more-menu-main
      states:
        - default
      views:
        - desktop
      fingerprint: c9ae84a7441de6a93b1a5fc46d30aa29ca2d13c4c3be23cb616657f623326289
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-more-menu-main.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-more-menu-main.png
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

- [x] compare-observations — ticket-detail-more-menu-inspector-properties

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-more-menu
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-more-menu
      states:
        - default
      views:
        - desktop
      fingerprint: e7482ab68abbabecd1ef7d8e9f17f76853277a6e0ff3f95614a8b7f0a9756a5b
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/c2bd9dfe4552e9b2/860ae0959581a823
      package: component
      subjects:
        - ticket-detail-more-menu-inspector-properties
      states:
        - default
      views:
        - desktop
      fingerprint: 812ab3c35c8455d2f487e2d444f714a6e806cd4d0db3aa35a1bc060dfbd505a2
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-more-menu-inspector-properties.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-more-menu-inspector-properties.png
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

- [x] compare-observations — ticket-detail-more-menu-inspector-links

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-more-menu
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-more-menu
      states:
        - default
      views:
        - desktop
      fingerprint: e7482ab68abbabecd1ef7d8e9f17f76853277a6e0ff3f95614a8b7f0a9756a5b
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/c2bd9dfe4552e9b2/860ae0959581a823
      package: component
      subjects:
        - ticket-detail-more-menu-inspector-links
      states:
        - default
      views:
        - desktop
      fingerprint: 26d1d417f605b5aa48fa0c17648d049d37f3e5eb5c4d860e9ca00d6c8f0397eb
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-more-menu-inspector-links.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-more-menu-inspector-links.png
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

- [x] compare-observations — ticket-detail-more-menu-inspector-relations

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-more-menu
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-more-menu
      states:
        - default
      views:
        - desktop
      fingerprint: e7482ab68abbabecd1ef7d8e9f17f76853277a6e0ff3f95614a8b7f0a9756a5b
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/c2bd9dfe4552e9b2/860ae0959581a823
      package: component
      subjects:
        - ticket-detail-more-menu-inspector-relations
      states:
        - default
      views:
        - desktop
      fingerprint: ea2c820c068bd12a83cca3c1b8e8fd1ff4eb182870753214ad3ee8eae8b0eac1
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-more-menu-inspector-relations.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-more-menu-inspector-relations.png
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

- [x] compare-observations — ticket-detail-more-menu-inspector-related

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-more-menu
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-more-menu
      states:
        - default
      views:
        - desktop
      fingerprint: e7482ab68abbabecd1ef7d8e9f17f76853277a6e0ff3f95614a8b7f0a9756a5b
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/c2bd9dfe4552e9b2/860ae0959581a823
      package: component
      subjects:
        - ticket-detail-more-menu-inspector-related
      states:
        - default
      views:
        - desktop
      fingerprint: 298bc37eb01bf70082779030a530ff56b2276fba5d82347ba49a678ba74add5b
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-more-menu-inspector-related.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-more-menu-inspector-related.png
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

- [x] compare-observations — ticket-detail-more-menu-inspector-code

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-more-menu
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-more-menu
      states:
        - default
      views:
        - desktop
      fingerprint: e7482ab68abbabecd1ef7d8e9f17f76853277a6e0ff3f95614a8b7f0a9756a5b
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/c2bd9dfe4552e9b2/860ae0959581a823
      package: component
      subjects:
        - ticket-detail-more-menu-inspector-code
      states:
        - default
      views:
        - desktop
      fingerprint: 990b2958d86822ddc3b7630811cf49b096048735737ab11b3664eb877019015b
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-more-menu-inspector-code.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-more-menu-inspector-code.png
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

- [x] compare-observations — ticket-detail-more-menu-inspector-billing

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-more-menu
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-more-menu
      states:
        - default
      views:
        - desktop
      fingerprint: e7482ab68abbabecd1ef7d8e9f17f76853277a6e0ff3f95614a8b7f0a9756a5b
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/c2bd9dfe4552e9b2/860ae0959581a823
      package: component
      subjects:
        - ticket-detail-more-menu-inspector-billing
      states:
        - default
      views:
        - desktop
      fingerprint: 33dc690329dee4579d8a5939cf4af93e0b5fbc41ed2a4bbe871ae0febe93bedb
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-more-menu-inspector-billing.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-more-menu-inspector-billing.png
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

- [x] compare-observations — ticket-detail-more-menu-menu

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-more-menu
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-more-menu
      states:
        - default
      views:
        - desktop
      fingerprint: e7482ab68abbabecd1ef7d8e9f17f76853277a6e0ff3f95614a8b7f0a9756a5b
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/c2bd9dfe4552e9b2/860ae0959581a823
      package: component
      subjects:
        - ticket-detail-more-menu-menu
      states:
        - default
      views:
        - desktop
      fingerprint: 8942ea5c4fcd26678f9c1506dcb0f533369ca68ad3589b2d4531b74bea71e8f2
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-more-menu-menu.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-more-menu-menu.png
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

- [x] compare-observations — ticket-detail-addons-dialog-header

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-addons-dialog
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-addons-dialog
      states:
        - default
      views:
        - desktop
      fingerprint: 3cabe637c46a320e1694b6af59553c8c859ed890bf9ba850cb8297d1af3afef1
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/a14e4f82a5cc436e/6a97c091328f7347
      package: component
      subjects:
        - ticket-detail-addons-dialog-header
      states:
        - default
      views:
        - desktop
      fingerprint: 04c0ce76d3b215f476b772adc7c03c5e14731a43c1ae36d3211fab4200b63b7b
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-addons-dialog-header.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-addons-dialog-header.png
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

- [x] compare-observations — ticket-detail-addons-dialog-main

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-addons-dialog
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-addons-dialog
      states:
        - default
      views:
        - desktop
      fingerprint: 3cabe637c46a320e1694b6af59553c8c859ed890bf9ba850cb8297d1af3afef1
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/a14e4f82a5cc436e/6a97c091328f7347
      package: component
      subjects:
        - ticket-detail-addons-dialog-main
      states:
        - default
      views:
        - desktop
      fingerprint: 4cc3eac0cc86fe85502cd92549ba137fda466042d0060852ae302ab80420de0f
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-addons-dialog-main.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-addons-dialog-main.png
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

- [x] compare-observations — ticket-detail-addons-dialog-inspector-properties

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-addons-dialog
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-addons-dialog
      states:
        - default
      views:
        - desktop
      fingerprint: 3cabe637c46a320e1694b6af59553c8c859ed890bf9ba850cb8297d1af3afef1
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/a14e4f82a5cc436e/6a97c091328f7347
      package: component
      subjects:
        - ticket-detail-addons-dialog-inspector-properties
      states:
        - default
      views:
        - desktop
      fingerprint: 31d1d017772cbe3fc71e6d88261dbed55684caa059ebe32fd0cbcfd3feaa5546
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-addons-dialog-inspector-properties.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-addons-dialog-inspector-properties.png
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

- [x] compare-observations — ticket-detail-addons-dialog-inspector-links

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-addons-dialog
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-addons-dialog
      states:
        - default
      views:
        - desktop
      fingerprint: 3cabe637c46a320e1694b6af59553c8c859ed890bf9ba850cb8297d1af3afef1
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/a14e4f82a5cc436e/6a97c091328f7347
      package: component
      subjects:
        - ticket-detail-addons-dialog-inspector-links
      states:
        - default
      views:
        - desktop
      fingerprint: fce36247bdd16e8574f80c7470826191ad516f09efdaae4d2543a7c058dc71a5
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-addons-dialog-inspector-links.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-addons-dialog-inspector-links.png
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

- [x] compare-observations — ticket-detail-addons-dialog-inspector-relations

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-addons-dialog
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-addons-dialog
      states:
        - default
      views:
        - desktop
      fingerprint: 3cabe637c46a320e1694b6af59553c8c859ed890bf9ba850cb8297d1af3afef1
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/a14e4f82a5cc436e/6a97c091328f7347
      package: component
      subjects:
        - ticket-detail-addons-dialog-inspector-relations
      states:
        - default
      views:
        - desktop
      fingerprint: 4994e8f96428a945175f60b316d0facceda15fadbf2d8c89d0c251fcdc3d9f1e
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-addons-dialog-inspector-relations.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-addons-dialog-inspector-relations.png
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

- [x] compare-observations — ticket-detail-addons-dialog-inspector-related

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-addons-dialog
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-addons-dialog
      states:
        - default
      views:
        - desktop
      fingerprint: 3cabe637c46a320e1694b6af59553c8c859ed890bf9ba850cb8297d1af3afef1
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/a14e4f82a5cc436e/6a97c091328f7347
      package: component
      subjects:
        - ticket-detail-addons-dialog-inspector-related
      states:
        - default
      views:
        - desktop
      fingerprint: a296d31faef9447d000f00fc82ff2cd12d6c0b5ac0fe7a11a702af56892eedb0
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-addons-dialog-inspector-related.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-addons-dialog-inspector-related.png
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

- [x] compare-observations — ticket-detail-addons-dialog-inspector-code

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-addons-dialog
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-addons-dialog
      states:
        - default
      views:
        - desktop
      fingerprint: 3cabe637c46a320e1694b6af59553c8c859ed890bf9ba850cb8297d1af3afef1
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/a14e4f82a5cc436e/6a97c091328f7347
      package: component
      subjects:
        - ticket-detail-addons-dialog-inspector-code
      states:
        - default
      views:
        - desktop
      fingerprint: fb6096e27025c48e2aa3498cb1422ecdc6478e989fd0693cfde4b904fc056681
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-addons-dialog-inspector-code.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-addons-dialog-inspector-code.png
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

- [x] compare-observations — ticket-detail-addons-dialog-inspector-billing

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-addons-dialog
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-addons-dialog
      states:
        - default
      views:
        - desktop
      fingerprint: 3cabe637c46a320e1694b6af59553c8c859ed890bf9ba850cb8297d1af3afef1
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/a14e4f82a5cc436e/6a97c091328f7347
      package: component
      subjects:
        - ticket-detail-addons-dialog-inspector-billing
      states:
        - default
      views:
        - desktop
      fingerprint: b4993e17c070d8a8cdf7dfd70f6f7e9139f4a10e7fa0805ba32665fb81afa2f7
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-addons-dialog-inspector-billing.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-addons-dialog-inspector-billing.png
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

- [x] compare-observations — ticket-detail-addons-dialog-dialog

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-addons-dialog
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-addons-dialog
      states:
        - default
      views:
        - desktop
      fingerprint: 3cabe637c46a320e1694b6af59553c8c859ed890bf9ba850cb8297d1af3afef1
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/a14e4f82a5cc436e/6a97c091328f7347
      package: component
      subjects:
        - ticket-detail-addons-dialog-dialog
      states:
        - default
      views:
        - desktop
      fingerprint: 793ff219da48acaff6d717f2ef9f3e692d77251d4742b73cd32009914d57b349
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-addons-dialog-dialog.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-addons-dialog-dialog.png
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

- [x] compare-observations — ticket-detail-in-review-header

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-in-review
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-in-review
      states:
        - default
      views:
        - desktop
      fingerprint: ee69d2337c0962b1e80a7a68c8021c8709d7102db725e1b36755b1e797d1f528
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/54acf908b5e02bbe/895cdbd0424a0c21
      package: component
      subjects:
        - ticket-detail-in-review-header
      states:
        - default
      views:
        - desktop
      fingerprint: 706e7e5ad1f7282ded2fdae4592f08f54d73eff121356e486678af90d273049e
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-in-review-header.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-in-review-header.png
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

- [x] compare-observations — ticket-detail-in-review-main

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-in-review
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-in-review
      states:
        - default
      views:
        - desktop
      fingerprint: ee69d2337c0962b1e80a7a68c8021c8709d7102db725e1b36755b1e797d1f528
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/54acf908b5e02bbe/895cdbd0424a0c21
      package: component
      subjects:
        - ticket-detail-in-review-main
      states:
        - default
      views:
        - desktop
      fingerprint: 53035326de5068db9d911780b29e8f55aa531d0a40d20b8662888c6672e39cf8
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-in-review-main.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-in-review-main.png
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

- [x] compare-observations — ticket-detail-in-review-inspector-properties

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-in-review
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-in-review
      states:
        - default
      views:
        - desktop
      fingerprint: ee69d2337c0962b1e80a7a68c8021c8709d7102db725e1b36755b1e797d1f528
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/54acf908b5e02bbe/895cdbd0424a0c21
      package: component
      subjects:
        - ticket-detail-in-review-inspector-properties
      states:
        - default
      views:
        - desktop
      fingerprint: 556cb6b855b4ce5e4e52203c4d54d66adbb674ee7166b1d88dab9058b3a4af78
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-in-review-inspector-properties.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-in-review-inspector-properties.png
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

- [x] compare-observations — ticket-detail-in-review-inspector-links

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-in-review
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-in-review
      states:
        - default
      views:
        - desktop
      fingerprint: ee69d2337c0962b1e80a7a68c8021c8709d7102db725e1b36755b1e797d1f528
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/54acf908b5e02bbe/895cdbd0424a0c21
      package: component
      subjects:
        - ticket-detail-in-review-inspector-links
      states:
        - default
      views:
        - desktop
      fingerprint: 16e3c77ddaa5ed3b8d231280c4fd7eb3f93f622ba64de31ee2f85c48b89d0085
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-in-review-inspector-links.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-in-review-inspector-links.png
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

- [x] compare-observations — ticket-detail-in-review-inspector-relations

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-in-review
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-in-review
      states:
        - default
      views:
        - desktop
      fingerprint: ee69d2337c0962b1e80a7a68c8021c8709d7102db725e1b36755b1e797d1f528
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/54acf908b5e02bbe/895cdbd0424a0c21
      package: component
      subjects:
        - ticket-detail-in-review-inspector-relations
      states:
        - default
      views:
        - desktop
      fingerprint: f34c6abffa311e8fe5643b5ab70464fd5dc921187ab1cd78d5fe9426ac02ae6d
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-in-review-inspector-relations.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-in-review-inspector-relations.png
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

- [x] compare-observations — ticket-detail-in-review-inspector-related

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-in-review
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-in-review
      states:
        - default
      views:
        - desktop
      fingerprint: ee69d2337c0962b1e80a7a68c8021c8709d7102db725e1b36755b1e797d1f528
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/54acf908b5e02bbe/895cdbd0424a0c21
      package: component
      subjects:
        - ticket-detail-in-review-inspector-related
      states:
        - default
      views:
        - desktop
      fingerprint: 6b7fd84c61ea98d03cc4f9dca3138e41d92c576b45b178f070579d55bda95073
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-in-review-inspector-related.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-in-review-inspector-related.png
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

- [x] compare-observations — ticket-detail-in-review-inspector-code

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-in-review
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-in-review
      states:
        - default
      views:
        - desktop
      fingerprint: ee69d2337c0962b1e80a7a68c8021c8709d7102db725e1b36755b1e797d1f528
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/54acf908b5e02bbe/895cdbd0424a0c21
      package: component
      subjects:
        - ticket-detail-in-review-inspector-code
      states:
        - default
      views:
        - desktop
      fingerprint: 7cd9984aa9242248334c737e478f85bb9766f63707d1cabc1b955e6d54c3474b
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-in-review-inspector-code.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-in-review-inspector-code.png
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

- [x] compare-observations — ticket-detail-in-review-inspector-billing

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-in-review
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-in-review
      states:
        - default
      views:
        - desktop
      fingerprint: ee69d2337c0962b1e80a7a68c8021c8709d7102db725e1b36755b1e797d1f528
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/54acf908b5e02bbe/895cdbd0424a0c21
      package: component
      subjects:
        - ticket-detail-in-review-inspector-billing
      states:
        - default
      views:
        - desktop
      fingerprint: 6c1dc9c7a5f59c4269ffd0949bf6eddd0b920b37ca3034563ac392116014f0d1
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-in-review-inspector-billing.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-in-review-inspector-billing.png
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

- [x] compare-observations — ticket-detail-closed-header

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-closed
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-closed
      states:
        - default
      views:
        - desktop
      fingerprint: e6a00a505487734ec2172de227bd49eec11b1869397cffb00cac060d7219aa88
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/2a80673103a9c86e/f6f8a1dc6af23801
      package: component
      subjects:
        - ticket-detail-closed-header
      states:
        - default
      views:
        - desktop
      fingerprint: 63bbf95f39723d7c01418ba1427dab27bc1f01c12a3c793235d558850d71c072
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-closed-header.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-closed-header.png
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

- [x] compare-observations — ticket-detail-closed-main

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-closed
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-closed
      states:
        - default
      views:
        - desktop
      fingerprint: e6a00a505487734ec2172de227bd49eec11b1869397cffb00cac060d7219aa88
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/2a80673103a9c86e/f6f8a1dc6af23801
      package: component
      subjects:
        - ticket-detail-closed-main
      states:
        - default
      views:
        - desktop
      fingerprint: 40e6b93e236e1e5bbad2b55fa8cf57da3a63ceaa365c0aeee4eea3998520f2a5
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-closed-main.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-closed-main.png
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

- [x] compare-observations — ticket-detail-closed-inspector-properties

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-closed
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-closed
      states:
        - default
      views:
        - desktop
      fingerprint: e6a00a505487734ec2172de227bd49eec11b1869397cffb00cac060d7219aa88
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/2a80673103a9c86e/f6f8a1dc6af23801
      package: component
      subjects:
        - ticket-detail-closed-inspector-properties
      states:
        - default
      views:
        - desktop
      fingerprint: d0182d0be944f1f118be0f1d93f3f560f95b987f5318373dcda66e5be8e542fe
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-closed-inspector-properties.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-closed-inspector-properties.png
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

- [x] compare-observations — ticket-detail-closed-inspector-links

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-closed
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-closed
      states:
        - default
      views:
        - desktop
      fingerprint: e6a00a505487734ec2172de227bd49eec11b1869397cffb00cac060d7219aa88
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/2a80673103a9c86e/f6f8a1dc6af23801
      package: component
      subjects:
        - ticket-detail-closed-inspector-links
      states:
        - default
      views:
        - desktop
      fingerprint: 081d12650900bb03efd5200871791504c40a923dfcf7e367915a9f0db634b2bd
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-closed-inspector-links.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-closed-inspector-links.png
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

- [x] compare-observations — ticket-detail-closed-inspector-relations

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-closed
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-closed
      states:
        - default
      views:
        - desktop
      fingerprint: e6a00a505487734ec2172de227bd49eec11b1869397cffb00cac060d7219aa88
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/2a80673103a9c86e/f6f8a1dc6af23801
      package: component
      subjects:
        - ticket-detail-closed-inspector-relations
      states:
        - default
      views:
        - desktop
      fingerprint: 0b8caea10f2f48e189980b330fbf86a398fa3126e8e1c02824eaaae72f1f1e4a
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-closed-inspector-relations.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-closed-inspector-relations.png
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

- [x] compare-observations — ticket-detail-closed-inspector-related

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-closed
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-closed
      states:
        - default
      views:
        - desktop
      fingerprint: e6a00a505487734ec2172de227bd49eec11b1869397cffb00cac060d7219aa88
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/2a80673103a9c86e/f6f8a1dc6af23801
      package: component
      subjects:
        - ticket-detail-closed-inspector-related
      states:
        - default
      views:
        - desktop
      fingerprint: bf4d7e3d9d0ed771323f6ac722b89af1a5988f4e8f38b9a438c632452dc235bf
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-closed-inspector-related.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-closed-inspector-related.png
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

- [x] compare-observations — ticket-detail-closed-inspector-code

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-closed
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-closed
      states:
        - default
      views:
        - desktop
      fingerprint: e6a00a505487734ec2172de227bd49eec11b1869397cffb00cac060d7219aa88
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/2a80673103a9c86e/f6f8a1dc6af23801
      package: component
      subjects:
        - ticket-detail-closed-inspector-code
      states:
        - default
      views:
        - desktop
      fingerprint: 3caca996b546652d18b460228eb5f9dd4a44a006548c46d77cb9f5169671763f
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-closed-inspector-code.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-closed-inspector-code.png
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

- [x] compare-observations — ticket-detail-closed-inspector-billing

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-closed
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-closed
      states:
        - default
      views:
        - desktop
      fingerprint: e6a00a505487734ec2172de227bd49eec11b1869397cffb00cac060d7219aa88
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/2a80673103a9c86e/f6f8a1dc6af23801
      package: component
      subjects:
        - ticket-detail-closed-inspector-billing
      states:
        - default
      views:
        - desktop
      fingerprint: 10b79813ed4b9f4635c2c0c018c18c7b3dc1a770df1a9bddd80d761e25e4949a
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-closed-inspector-billing.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-07-bakers-463-verify-menus-compare/diff-ticket-detail-closed-inspector-billing.png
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

- [x] triage — triage-ticket-detail-more-menu

  Instruction: task:triage

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-more-menu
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

- [x] triage — triage-ticket-detail-addons-dialog

  Instruction: task:triage

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-addons-dialog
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

- [x] triage — triage-ticket-detail-in-review

  Instruction: task:triage

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-in-review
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

- [x] triage — triage-ticket-detail-closed

  Instruction: task:triage

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-closed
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

- [x] outtake--design — outtake-ticket-detail-more-menu

  Instruction: task:outtake--design

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-more-menu
  issues: []
  reference: []
  ```

  #### Contract
  ```yaml
  outputs: {}
  ```

  #### Results
  <!-- done -->

- [x] outtake--design — outtake-ticket-detail-addons-dialog

  Instruction: task:outtake--design

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-addons-dialog
  issues: []
  reference: []
  ```

  #### Contract
  ```yaml
  outputs: {}
  ```

  #### Results
  <!-- done -->

- [x] outtake--design — outtake-ticket-detail-in-review

  Instruction: task:outtake--design

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-in-review
  issues: []
  reference: []
  ```

  #### Contract
  ```yaml
  outputs: {}
  ```

  #### Results
  <!-- done -->

- [x] outtake--design — outtake-ticket-detail-closed

  Instruction: task:outtake--design

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-closed
  issues: []
  reference: []
  ```

  #### Contract
  ```yaml
  outputs: {}
  ```

  #### Results
  <!-- done -->

