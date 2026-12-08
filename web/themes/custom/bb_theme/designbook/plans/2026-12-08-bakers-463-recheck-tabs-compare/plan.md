# Plan: design-verify
<!-- digest: f6f75792b756977884355ddc01d5b17e6d2b95283b6d8021607fa9b6cbbdb5fb -->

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

- [x] compare-observations — ticket-detail-comments-header

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-comments
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-comments
      states:
        - default
      views:
        - desktop
      fingerprint: 1ac7e3a0e81c2bb63504aea4911cf46a225773c91405f3aa0868e0a2a7af6026
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/83f7f0636e41e595/5036b86b6665c56a
      package: component
      subjects:
        - ticket-detail-comments-header
      states:
        - default
      views:
        - desktop
      fingerprint: a3f56bc7579a4c27d0864d37b942255681f61cb358f812d2bb38dde0a19ec80d
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-comments-header.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-comments-header.png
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

- [x] compare-observations — ticket-detail-comments-content

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-comments
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-comments
      states:
        - default
      views:
        - desktop
      fingerprint: 1ac7e3a0e81c2bb63504aea4911cf46a225773c91405f3aa0868e0a2a7af6026
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/83f7f0636e41e595/5036b86b6665c56a
      package: component
      subjects:
        - ticket-detail-comments-content
      states:
        - default
      views:
        - desktop
      fingerprint: 0287417d17677437e819e4963ca19b19662a930b21b00696f151dbe7d614f036
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-comments-content.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-comments-content.png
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

- [x] compare-observations — ticket-detail-comments-inspector-properties

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-comments
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-comments
      states:
        - default
      views:
        - desktop
      fingerprint: 1ac7e3a0e81c2bb63504aea4911cf46a225773c91405f3aa0868e0a2a7af6026
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/83f7f0636e41e595/5036b86b6665c56a
      package: component
      subjects:
        - ticket-detail-comments-inspector-properties
      states:
        - default
      views:
        - desktop
      fingerprint: ca00aefe41bb3ae2103aa8238f0030143a89ac10858b82f7a83f2bcfd5102eaa
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-comments-inspector-properties.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-comments-inspector-properties.png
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

- [x] compare-observations — ticket-detail-comments-inspector-links

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-comments
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-comments
      states:
        - default
      views:
        - desktop
      fingerprint: 1ac7e3a0e81c2bb63504aea4911cf46a225773c91405f3aa0868e0a2a7af6026
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/83f7f0636e41e595/5036b86b6665c56a
      package: component
      subjects:
        - ticket-detail-comments-inspector-links
      states:
        - default
      views:
        - desktop
      fingerprint: e7ad3984119fa6f3f5a021517e5da3d7ff23e4b42e90ab3760e97f0ecb6819d1
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-comments-inspector-links.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-comments-inspector-links.png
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

- [x] compare-observations — ticket-detail-comments-inspector-relations

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-comments
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-comments
      states:
        - default
      views:
        - desktop
      fingerprint: 1ac7e3a0e81c2bb63504aea4911cf46a225773c91405f3aa0868e0a2a7af6026
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/83f7f0636e41e595/5036b86b6665c56a
      package: component
      subjects:
        - ticket-detail-comments-inspector-relations
      states:
        - default
      views:
        - desktop
      fingerprint: 322f2b23fb336d359b891449674f1e3bdbbb7d769ea0894bee3bb1e07e5031a8
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-comments-inspector-relations.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-comments-inspector-relations.png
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

- [x] compare-observations — ticket-detail-comments-inspector-related

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-comments
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-comments
      states:
        - default
      views:
        - desktop
      fingerprint: 1ac7e3a0e81c2bb63504aea4911cf46a225773c91405f3aa0868e0a2a7af6026
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/83f7f0636e41e595/5036b86b6665c56a
      package: component
      subjects:
        - ticket-detail-comments-inspector-related
      states:
        - default
      views:
        - desktop
      fingerprint: 586b0687884bed59f3630bf3541c38370dc301b366445a6b5404d0e12c161518
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-comments-inspector-related.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-comments-inspector-related.png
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

- [x] compare-observations — ticket-detail-comments-inspector-code

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-comments
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-comments
      states:
        - default
      views:
        - desktop
      fingerprint: 1ac7e3a0e81c2bb63504aea4911cf46a225773c91405f3aa0868e0a2a7af6026
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/83f7f0636e41e595/5036b86b6665c56a
      package: component
      subjects:
        - ticket-detail-comments-inspector-code
      states:
        - default
      views:
        - desktop
      fingerprint: fbc8dc67f1aa6423e56504054b6d309f3f46845b73aeccb2c93e5c2f57bb875b
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-comments-inspector-code.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-comments-inspector-code.png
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

- [x] compare-observations — ticket-detail-comments-inspector-billing

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-comments
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-comments
      states:
        - default
      views:
        - desktop
      fingerprint: 1ac7e3a0e81c2bb63504aea4911cf46a225773c91405f3aa0868e0a2a7af6026
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/83f7f0636e41e595/5036b86b6665c56a
      package: component
      subjects:
        - ticket-detail-comments-inspector-billing
      states:
        - default
      views:
        - desktop
      fingerprint: f6124c5ae48b2e52e9adcda1f8c89d2017d6169077d38bd9351d4f468c2950e2
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-comments-inspector-billing.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-comments-inspector-billing.png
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

- [x] compare-observations — ticket-detail-runs-header

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-runs
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-runs
      states:
        - default
      views:
        - desktop
      fingerprint: ffc217f84b1eee6a5a6d18b94ba662a1a40d987f29e1e666c5ad6cea677f662e
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/501577ba844570e7/d0ee57e9214731c8
      package: component
      subjects:
        - ticket-detail-runs-header
      states:
        - default
      views:
        - desktop
      fingerprint: 57795c1c88cc0d8b01c622cde9da86ad763d972d5e7d439195fc72da670d7581
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-runs-header.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-runs-header.png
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

- [x] compare-observations — ticket-detail-runs-content

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-runs
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-runs
      states:
        - default
      views:
        - desktop
      fingerprint: ffc217f84b1eee6a5a6d18b94ba662a1a40d987f29e1e666c5ad6cea677f662e
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/501577ba844570e7/d0ee57e9214731c8
      package: component
      subjects:
        - ticket-detail-runs-content
      states:
        - default
      views:
        - desktop
      fingerprint: d7d209144077fb954ae3279760c78b5b5e59f6d0a4ef8195bad8e29f4397734e
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-runs-content.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-runs-content.png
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

- [x] compare-observations — ticket-detail-runs-inspector-properties

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-runs
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-runs
      states:
        - default
      views:
        - desktop
      fingerprint: ffc217f84b1eee6a5a6d18b94ba662a1a40d987f29e1e666c5ad6cea677f662e
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/501577ba844570e7/d0ee57e9214731c8
      package: component
      subjects:
        - ticket-detail-runs-inspector-properties
      states:
        - default
      views:
        - desktop
      fingerprint: 3e410111b1bda30d69daf16e4a72ee8a5c75918a56dbd4ab32ac29392ab953d5
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-runs-inspector-properties.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-runs-inspector-properties.png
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

- [x] compare-observations — ticket-detail-runs-inspector-links

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-runs
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-runs
      states:
        - default
      views:
        - desktop
      fingerprint: ffc217f84b1eee6a5a6d18b94ba662a1a40d987f29e1e666c5ad6cea677f662e
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/501577ba844570e7/d0ee57e9214731c8
      package: component
      subjects:
        - ticket-detail-runs-inspector-links
      states:
        - default
      views:
        - desktop
      fingerprint: 0f33c978751b7550c58899b959a83b08891098c882c0ddbcb3f084966f4f4e03
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-runs-inspector-links.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-runs-inspector-links.png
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

- [x] compare-observations — ticket-detail-runs-inspector-relations

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-runs
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-runs
      states:
        - default
      views:
        - desktop
      fingerprint: ffc217f84b1eee6a5a6d18b94ba662a1a40d987f29e1e666c5ad6cea677f662e
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/501577ba844570e7/d0ee57e9214731c8
      package: component
      subjects:
        - ticket-detail-runs-inspector-relations
      states:
        - default
      views:
        - desktop
      fingerprint: 1618ce6b558bcd933ec0dcc3ccf5a1036352105c3c20cac916b5604ad2562607
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-runs-inspector-relations.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-runs-inspector-relations.png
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

- [x] compare-observations — ticket-detail-runs-inspector-related

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-runs
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-runs
      states:
        - default
      views:
        - desktop
      fingerprint: ffc217f84b1eee6a5a6d18b94ba662a1a40d987f29e1e666c5ad6cea677f662e
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/501577ba844570e7/d0ee57e9214731c8
      package: component
      subjects:
        - ticket-detail-runs-inspector-related
      states:
        - default
      views:
        - desktop
      fingerprint: 962fe78df1cefe43df976981f01e86491e093d0ef621231fad2718fb90c41fae
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-runs-inspector-related.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-runs-inspector-related.png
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

- [x] compare-observations — ticket-detail-runs-inspector-code

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-runs
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-runs
      states:
        - default
      views:
        - desktop
      fingerprint: ffc217f84b1eee6a5a6d18b94ba662a1a40d987f29e1e666c5ad6cea677f662e
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/501577ba844570e7/d0ee57e9214731c8
      package: component
      subjects:
        - ticket-detail-runs-inspector-code
      states:
        - default
      views:
        - desktop
      fingerprint: 9cac5655bc92ca30e14895b42c17722e927ca406b35d8098fc0a02066f12cb44
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-runs-inspector-code.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-runs-inspector-code.png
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

- [x] compare-observations — ticket-detail-runs-inspector-billing

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-runs
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-runs
      states:
        - default
      views:
        - desktop
      fingerprint: ffc217f84b1eee6a5a6d18b94ba662a1a40d987f29e1e666c5ad6cea677f662e
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/501577ba844570e7/d0ee57e9214731c8
      package: component
      subjects:
        - ticket-detail-runs-inspector-billing
      states:
        - default
      views:
        - desktop
      fingerprint: 680fdda3f1408c9e7143537236e267b1ac6dd9aaed668f810a240bed6acf55df
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-runs-inspector-billing.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-runs-inspector-billing.png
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

- [x] compare-observations — ticket-detail-activity-header

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-activity
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-activity
      states:
        - default
      views:
        - desktop
      fingerprint: 8143227e55c85190c3a036f0f1113c4dc2caaf6f790885440d1ca53ed2384494
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3c7972d4f89a90a8/a841cd2d947d888e
      package: component
      subjects:
        - ticket-detail-activity-header
      states:
        - default
      views:
        - desktop
      fingerprint: 0c8f6a8c447579553b9fe1edc69ffc41ff853337e58cda3bf8f23e69791352f8
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-activity-header.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-activity-header.png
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

- [x] compare-observations — ticket-detail-activity-content

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-activity
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-activity
      states:
        - default
      views:
        - desktop
      fingerprint: 8143227e55c85190c3a036f0f1113c4dc2caaf6f790885440d1ca53ed2384494
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3c7972d4f89a90a8/a841cd2d947d888e
      package: component
      subjects:
        - ticket-detail-activity-content
      states:
        - default
      views:
        - desktop
      fingerprint: 9161fab4f3eaee32446dda1d7fe035c2ac4c00ac964b560469ee69279eabfa31
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-activity-content.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-activity-content.png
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

- [x] compare-observations — ticket-detail-activity-inspector-properties

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-activity
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-activity
      states:
        - default
      views:
        - desktop
      fingerprint: 8143227e55c85190c3a036f0f1113c4dc2caaf6f790885440d1ca53ed2384494
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3c7972d4f89a90a8/a841cd2d947d888e
      package: component
      subjects:
        - ticket-detail-activity-inspector-properties
      states:
        - default
      views:
        - desktop
      fingerprint: 07476c3c4ba25bed32816f3c8c94e90746c0f0b5bbcac001d8665ce5991617d2
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-activity-inspector-properties.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-activity-inspector-properties.png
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

- [x] compare-observations — ticket-detail-activity-inspector-links

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-activity
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-activity
      states:
        - default
      views:
        - desktop
      fingerprint: 8143227e55c85190c3a036f0f1113c4dc2caaf6f790885440d1ca53ed2384494
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3c7972d4f89a90a8/a841cd2d947d888e
      package: component
      subjects:
        - ticket-detail-activity-inspector-links
      states:
        - default
      views:
        - desktop
      fingerprint: 67557d3415de77a9cf29d7db8fcf4d1bd4a15b0ab32dccdeb4aa3753bbca9db9
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-activity-inspector-links.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-activity-inspector-links.png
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

- [x] compare-observations — ticket-detail-activity-inspector-relations

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-activity
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-activity
      states:
        - default
      views:
        - desktop
      fingerprint: 8143227e55c85190c3a036f0f1113c4dc2caaf6f790885440d1ca53ed2384494
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3c7972d4f89a90a8/a841cd2d947d888e
      package: component
      subjects:
        - ticket-detail-activity-inspector-relations
      states:
        - default
      views:
        - desktop
      fingerprint: 699e673d5b73938aed87a22999b5b425c8fcd3ea7e98966d080705947a514e4d
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-activity-inspector-relations.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-activity-inspector-relations.png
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

- [x] compare-observations — ticket-detail-activity-inspector-related

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-activity
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-activity
      states:
        - default
      views:
        - desktop
      fingerprint: 8143227e55c85190c3a036f0f1113c4dc2caaf6f790885440d1ca53ed2384494
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3c7972d4f89a90a8/a841cd2d947d888e
      package: component
      subjects:
        - ticket-detail-activity-inspector-related
      states:
        - default
      views:
        - desktop
      fingerprint: 369f72c571c36780bd14999ec451a364c5876065514e002367c84967de88a470
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-activity-inspector-related.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-activity-inspector-related.png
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

- [x] compare-observations — ticket-detail-activity-inspector-code

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-activity
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-activity
      states:
        - default
      views:
        - desktop
      fingerprint: 8143227e55c85190c3a036f0f1113c4dc2caaf6f790885440d1ca53ed2384494
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3c7972d4f89a90a8/a841cd2d947d888e
      package: component
      subjects:
        - ticket-detail-activity-inspector-code
      states:
        - default
      views:
        - desktop
      fingerprint: 973ed7eff0dd5b1374de594abae42f015f6d932b9701242b230960a48e30178f
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-activity-inspector-code.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-activity-inspector-code.png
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

- [x] compare-observations — ticket-detail-activity-inspector-billing

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-activity
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-activity
      states:
        - default
      views:
        - desktop
      fingerprint: 8143227e55c85190c3a036f0f1113c4dc2caaf6f790885440d1ca53ed2384494
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3c7972d4f89a90a8/a841cd2d947d888e
      package: component
      subjects:
        - ticket-detail-activity-inspector-billing
      states:
        - default
      views:
        - desktop
      fingerprint: 87da107aad31ea783a23e5b6d529de302b49bb59cec1f09ce8dfbbd14e7d4fc1
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-activity-inspector-billing.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-activity-inspector-billing.png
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

- [x] compare-observations — ticket-detail-editing-header

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-editing
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-editing
      states:
        - default
      views:
        - desktop
      fingerprint: bdb38dce6d8ae0053fbc772ff231883be54679472058a853ebbeea4a80f7b8e5
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/5d585dd7747ca35e/2ebfbc39efa18388
      package: component
      subjects:
        - ticket-detail-editing-header
      states:
        - default
      views:
        - desktop
      fingerprint: 860128777fba5ce25a03f19eb25d2adf3c23f556259064ca70518318da935983
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-editing-header.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-editing-header.png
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

- [x] compare-observations — ticket-detail-editing-content

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-editing
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-editing
      states:
        - default
      views:
        - desktop
      fingerprint: bdb38dce6d8ae0053fbc772ff231883be54679472058a853ebbeea4a80f7b8e5
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/5d585dd7747ca35e/2ebfbc39efa18388
      package: component
      subjects:
        - ticket-detail-editing-content
      states:
        - default
      views:
        - desktop
      fingerprint: af596e085a0a86f474e88c43345b6455b9953131d831458c472ae833f4a9c318
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-editing-content.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-editing-content.png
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

- [x] compare-observations — ticket-detail-editing-inspector-properties

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-editing
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-editing
      states:
        - default
      views:
        - desktop
      fingerprint: bdb38dce6d8ae0053fbc772ff231883be54679472058a853ebbeea4a80f7b8e5
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/5d585dd7747ca35e/2ebfbc39efa18388
      package: component
      subjects:
        - ticket-detail-editing-inspector-properties
      states:
        - default
      views:
        - desktop
      fingerprint: 96105f12feac5ed40369bca2a4153aff210e2ef7e243ea83b457c4c8af44d8fc
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-editing-inspector-properties.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-editing-inspector-properties.png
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

- [x] compare-observations — ticket-detail-editing-inspector-links

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-editing
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-editing
      states:
        - default
      views:
        - desktop
      fingerprint: bdb38dce6d8ae0053fbc772ff231883be54679472058a853ebbeea4a80f7b8e5
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/5d585dd7747ca35e/2ebfbc39efa18388
      package: component
      subjects:
        - ticket-detail-editing-inspector-links
      states:
        - default
      views:
        - desktop
      fingerprint: d32b6a588b0543e5ae6ad3d9c9fe1ba47440375b3e65ef5c244ce39296932e08
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-editing-inspector-links.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-editing-inspector-links.png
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

- [x] compare-observations — ticket-detail-editing-inspector-relations

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-editing
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-editing
      states:
        - default
      views:
        - desktop
      fingerprint: bdb38dce6d8ae0053fbc772ff231883be54679472058a853ebbeea4a80f7b8e5
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/5d585dd7747ca35e/2ebfbc39efa18388
      package: component
      subjects:
        - ticket-detail-editing-inspector-relations
      states:
        - default
      views:
        - desktop
      fingerprint: 570a77f7edb394ef482eb1c68c0af37f46459aa94df6e23e97737930859f35d8
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-editing-inspector-relations.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-editing-inspector-relations.png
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

- [x] compare-observations — ticket-detail-editing-inspector-related

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-editing
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-editing
      states:
        - default
      views:
        - desktop
      fingerprint: bdb38dce6d8ae0053fbc772ff231883be54679472058a853ebbeea4a80f7b8e5
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/5d585dd7747ca35e/2ebfbc39efa18388
      package: component
      subjects:
        - ticket-detail-editing-inspector-related
      states:
        - default
      views:
        - desktop
      fingerprint: 6a802e7c18a3f113e4f1b3b73d0c8a10b04e9525440197e3426bfe93fc0b7d7d
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-editing-inspector-related.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-editing-inspector-related.png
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

- [x] compare-observations — ticket-detail-editing-inspector-code

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-editing
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-editing
      states:
        - default
      views:
        - desktop
      fingerprint: bdb38dce6d8ae0053fbc772ff231883be54679472058a853ebbeea4a80f7b8e5
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/5d585dd7747ca35e/2ebfbc39efa18388
      package: component
      subjects:
        - ticket-detail-editing-inspector-code
      states:
        - default
      views:
        - desktop
      fingerprint: 6061e9690d845aa4c7f21303295f4419bad38bf2968a451c9010c728b42cdf89
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-editing-inspector-code.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-editing-inspector-code.png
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

- [x] compare-observations — ticket-detail-editing-inspector-billing

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-editing
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/3a2b0e29e246a9d7/1c5206badc9ff3a3
      package: component
      subjects:
        - scene-ticket-detail-editing
      states:
        - default
      views:
        - desktop
      fingerprint: bdb38dce6d8ae0053fbc772ff231883be54679472058a853ebbeea4a80f7b8e5
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/5d585dd7747ca35e/2ebfbc39efa18388
      package: component
      subjects:
        - ticket-detail-editing-inspector-billing
      states:
        - default
      views:
        - desktop
      fingerprint: fd207491bd9b7169bc2b05c33d9511b88259d871121bbcc3ad98c6b5dc87b252
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-editing-inspector-billing.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/plans/2026-12-08-bakers-463-recheck-tabs-compare/diff-ticket-detail-editing-inspector-billing.png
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

- [x] triage — triage-ticket-detail-comments

  Instruction: task:triage

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-comments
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

- [x] triage — triage-ticket-detail-runs

  Instruction: task:triage

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-runs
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

- [x] triage — triage-ticket-detail-activity

  Instruction: task:triage

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-activity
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

- [x] triage — triage-ticket-detail-editing

  Instruction: task:triage

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-editing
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

- [x] outtake--design — outtake-ticket-detail-comments

  Instruction: task:outtake--design

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-comments
  issues: []
  reference: []
  ```

  #### Contract
  ```yaml
  outputs: {}
  ```

  #### Results
  <!-- done -->

- [x] outtake--design — outtake-ticket-detail-runs

  Instruction: task:outtake--design

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-runs
  issues: []
  reference: []
  ```

  #### Contract
  ```yaml
  outputs: {}
  ```

  #### Results
  <!-- done -->

- [x] outtake--design — outtake-ticket-detail-activity

  Instruction: task:outtake--design

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-activity
  issues: []
  reference: []
  ```

  #### Contract
  ```yaml
  outputs: {}
  ```

  #### Results
  <!-- done -->

- [x] outtake--design — outtake-ticket-detail-editing

  Instruction: task:outtake--design

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail-editing
  issues: []
  reference: []
  ```

  #### Contract
  ```yaml
  outputs: {}
  ```

  #### Results
  <!-- done -->

