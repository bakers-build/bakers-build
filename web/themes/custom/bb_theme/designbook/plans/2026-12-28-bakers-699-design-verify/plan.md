# Plan: design-verify
<!-- digest: 1a695e07aae4f30eb31c6394c11414b9ea91d7c9544c50f0096dfe9cd8321f33 -->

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
### task:compare-observations (task, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-699-billing-accoun/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/design/tasks/compare-observations.md)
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

### ctx:cli-surface (rule, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-699-billing-accoun/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/workflow/rules/cli-surface.md)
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

### ctx:compare-observations (rule, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-699-billing-accoun/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/design/rules/compare-observations.md)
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

- [x] compare-observations — billing-account-dialog-time-and-materials

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-projects-scenes--billing-account-dialog-time-and-materials
  comparison:
    reference_query:
      reference: /projects/bakers-build/.bakers-worktrees/feat/bakers-699-billing-accoun/web/themes/custom/bb_theme/designbook/references/80b95f896b6ae27e/e68f98d08a0f5af6
      package: component
      subjects:
        - billing-account-dialog-time-and-materials
      states:
        - dialog-time-and-materials
      views:
        - desktop
      fingerprint: 117dab8fc65993e317f5c2f4fda182027ef4d8995c14c1b3256a45651ccfd650
    actual_query:
      reference: /projects/bakers-build/.bakers-worktrees/feat/bakers-699-billing-accoun/web/themes/custom/bb_theme/designbook/references/289057f9e2d6f7d2/6eff9bd82dfdf6d3
      package: component
      subjects:
        - billing-account-dialog-time-and-materials
      states:
        - dialog-time-and-materials
      views:
        - desktop
      fingerprint: e9a197a463b890c00b732840e96fa6f4c3636da3973aef3130d3cf41e40e23ac
    threshold: 0.02
    diff_path: /projects/bakers-build/.bakers-worktrees/feat/bakers-699-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-699-design-verify/diff-billing-account-dialog-time-and-materials.png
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
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-699-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-699-design-verify/diff-billing-account-dialog-time-and-materials.png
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

- [x] compare-observations — billing-account-dialog-fixed-single

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-projects-scenes--billing-account-dialog-fixed-single
  comparison:
    reference_query:
      reference: /projects/bakers-build/.bakers-worktrees/feat/bakers-699-billing-accoun/web/themes/custom/bb_theme/designbook/references/80b95f896b6ae27e/e68f98d08a0f5af6
      package: component
      subjects:
        - billing-account-dialog-fixed-single
      states:
        - dialog-fixed-single
      views:
        - desktop
      fingerprint: 195ef03010d69b587d02c3adfc3b1660d29d8ca3e4442a79fb8524da812f9186
    actual_query:
      reference: /projects/bakers-build/.bakers-worktrees/feat/bakers-699-billing-accoun/web/themes/custom/bb_theme/designbook/references/e0ce755b4f6b0673/02176a3b7f7af163
      package: component
      subjects:
        - billing-account-dialog-fixed-single
      states:
        - dialog-fixed-single
      views:
        - desktop
      fingerprint: becf2c350f802ddac38bdaed8551740e735da28be93f7d85700a136cf8e8afb0
    threshold: 0.02
    diff_path: /projects/bakers-build/.bakers-worktrees/feat/bakers-699-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-699-design-verify/diff-billing-account-dialog-fixed-single.png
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
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-699-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-699-design-verify/diff-billing-account-dialog-fixed-single.png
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

- [x] compare-observations — billing-account-dialog-fixed-milestones

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-projects-scenes--billing-account-dialog-fixed-milestones
  comparison:
    reference_query:
      reference: /projects/bakers-build/.bakers-worktrees/feat/bakers-699-billing-accoun/web/themes/custom/bb_theme/designbook/references/80b95f896b6ae27e/e68f98d08a0f5af6
      package: component
      subjects:
        - billing-account-dialog-fixed-milestones
      states:
        - dialog-fixed-milestones
      views:
        - desktop
      fingerprint: d988fcc8fb55bf6189807bbb73c792ffcdd72e364f7822420d3081fc8a082aa5
    actual_query:
      reference: /projects/bakers-build/.bakers-worktrees/feat/bakers-699-billing-accoun/web/themes/custom/bb_theme/designbook/references/6ff6296b34d59997/d6e43a992c49b04c
      package: component
      subjects:
        - billing-account-dialog-fixed-milestones
      states:
        - dialog-fixed-milestones
      views:
        - desktop
      fingerprint: bfac8af1758edf57d3d0b0c2f51150a4119f16d9daaf86863ba59aff2ef9cf42
    threshold: 0.02
    diff_path: /projects/bakers-build/.bakers-worktrees/feat/bakers-699-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-699-design-verify/diff-billing-account-dialog-fixed-milestones.png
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
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-699-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-699-design-verify/diff-billing-account-dialog-fixed-milestones.png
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

- [x] compare-observations — billing-account-dialog-fixed-monthly

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-projects-scenes--billing-account-dialog-fixed-monthly
  comparison:
    reference_query:
      reference: /projects/bakers-build/.bakers-worktrees/feat/bakers-699-billing-accoun/web/themes/custom/bb_theme/designbook/references/80b95f896b6ae27e/e68f98d08a0f5af6
      package: component
      subjects:
        - billing-account-dialog-fixed-monthly
      states:
        - dialog-fixed-monthly
      views:
        - desktop
      fingerprint: 5d570b2bed2cb56df984a0dadcf0ab82fa1784dc0f65e4b1f97f9811c8a4cde2
    actual_query:
      reference: /projects/bakers-build/.bakers-worktrees/feat/bakers-699-billing-accoun/web/themes/custom/bb_theme/designbook/references/4e9cc71693d1e920/4031e5b761d60d78
      package: component
      subjects:
        - billing-account-dialog-fixed-monthly
      states:
        - dialog-fixed-monthly
      views:
        - desktop
      fingerprint: 683393e80775f1cd34d945e2a29ee5cde31051cf9870c133831dc8c53d32ad5e
    threshold: 0.02
    diff_path: /projects/bakers-build/.bakers-worktrees/feat/bakers-699-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-699-design-verify/diff-billing-account-dialog-fixed-monthly.png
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
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-699-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-699-design-verify/diff-billing-account-dialog-fixed-monthly.png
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

- [x] compare-observations — billing-account-dialog-non-billable

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-projects-scenes--billing-account-dialog-non-billable
  comparison:
    reference_query:
      reference: /projects/bakers-build/.bakers-worktrees/feat/bakers-699-billing-accoun/web/themes/custom/bb_theme/designbook/references/80b95f896b6ae27e/e68f98d08a0f5af6
      package: component
      subjects:
        - billing-account-dialog-non-billable
      states:
        - dialog-non-billable
      views:
        - desktop
      fingerprint: 1fec9727da4613196e70bd7788a8301406dd86383852101a8048a868cff4234c
    actual_query:
      reference: /projects/bakers-build/.bakers-worktrees/feat/bakers-699-billing-accoun/web/themes/custom/bb_theme/designbook/references/74d478d071dbc7d7/408117063f9810fb
      package: component
      subjects:
        - billing-account-dialog-non-billable
      states:
        - dialog-non-billable
      views:
        - desktop
      fingerprint: 5252cf4902c622b78fa1be90ae19a19f1209375b921a8372c89ea7ebcd81b847
    threshold: 0.02
    diff_path: /projects/bakers-build/.bakers-worktrees/feat/bakers-699-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-699-design-verify/diff-billing-account-dialog-non-billable.png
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
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-699-billing-accoun/web/themes/custom/bb_theme/designbook/plans/2026-12-28-bakers-699-design-verify/diff-billing-account-dialog-non-billable.png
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

