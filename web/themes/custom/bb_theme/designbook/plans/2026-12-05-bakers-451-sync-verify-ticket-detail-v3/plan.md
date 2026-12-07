# Plan: sync-verify
<!-- digest: a3946a8b3a5ec06683e5af0cc4dbffdaac592d6caff375b2373a9cbab6abf2bb -->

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
  VerifyResult:
    type: object
    title: Verify Result
    description: |
      One verify-capture run's measurement. `score` is the severity sum (critical×3 + major×2 + minor×1) over all checks — lower is better, 0 = perfect. Pixel diff and per-check breakdown sit alongside so callers see both structural and visual fidelity.
    required:
      - score
      - checks
    properties:
      score:
        type: integer
        minimum: 0
        examples:
          - 17
        description: Σ(critical×3 + major×2 + minor×1) over all checks. 0 = perfect.
      avg_diff_percent:
        type: number
        examples:
          - 0.21
        description: Mean pixel deviation ratio across checks.
      max_diff_percent:
        type: number
        examples:
          - 0.44
        description: Worst-case pixel deviation across checks.
      passed:
        type: integer
        examples:
          - 2
        description: Checks that passed their threshold.
      total:
        type: integer
        examples:
          - 4
        description: Total checks.
      issues:
        type: object
        description: Aggregate issue counts by severity over all checks.
        properties:
          critical:
            type: integer
            examples:
              - 2
          major:
            type: integer
            examples:
              - 4
          minor:
            type: integer
            examples:
              - 3
      checks:
        type: array
        description: Per-check breakdown for an observed native view or an explicitly mapped responsive breakpoint.
        items:
          type: object
          required:
            - element
            - score
            - passed
          anyOf:
            - required:
                - view
            - required:
                - breakpoint
          properties:
            view:
              type: string
              description: Actual native view identity for an observation comparison.
            breakpoint:
              $ref: '#/definitions/BreakpointId'
            element:
              $ref: '#/definitions/ElementId'
            score:
              type: integer
              minimum: 0
            passed:
              type: boolean
            diff_percent:
              type: number
            critical:
              type: integer
            major:
              type: integer
            minor:
              type: integer
      tokens:
        type: object
        description: This run's agent-reported LLM tokens. Best-effort; absent on headless runs.
        properties:
          input:
            type: integer
          output:
            type: integer
  ScoreReport:
    type: object
    title: Score Report
    description: |
      A design-verify run: first_shot (before any fix) and final (after the single verify-fix pass), each a full VerifyResult. delta = first_shot.score − final.score (positive = improvement; lower score is better).
    required:
      - first_shot
      - final
      - delta
    properties:
      first_shot:
        $ref: '#/definitions/VerifyResult'
      final:
        $ref: '#/definitions/VerifyResult'
      delta:
        type: integer
        examples:
          - 11
        description: first_shot.score − final.score.
      tokens:
        type: object
        description: LLM tokens summed across the capture + fix subagents. Best-effort.
        properties:
          input:
            type: integer
          output:
            type: integer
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

### task:triage-config (task, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/design/tasks/triage-config.md)
````
---
name: designbook:design:triage-config
title: "Triage Config: {{ story_id }}"
trigger:
  steps: [triage-config]
domain: [sync-verify]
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

# Triage Config

Sync-verify triage: reads all draft issues from the compare stage, consolidates duplicates
and overlapping issues, rewrites descriptions as work instructions, and passes the
consolidated `issues` array as workflow params for the polish stage.

This is design-verify's triage with the fix axis flipped. The candidate is the **backend
render**; the reference is the live **Storybook render**. Every consolidated issue names the
**backend config** (the display config for a `config` kind; the synced page's block/layout/
`page_layout` config for a `scene` kind — a Scene's content lives inline in that config) as its
fix surface, so the single `polish-config` pass adjusts what produced the render — never the
reference component.

> ⛔ The Storybook component, scene, and story are the **reference**. Never name a
> component/scene/story file as an issue's fix surface — the only fix surface is the backend
> config. The loaded subject-mapping and backend-integration rules define which backend
> surface maps to the rendered subject.

## Step 1: Read All Draft Issues

Read the `issues` array from scope — it contains all issues collected from the compare tasks via
their `result: issues` declarations.

If the `issues` array is empty, complete the task (no issues to consolidate).

## Step 2: Consolidate and Rewrite

Review the full issue list across all checks and breakpoints:

1. **Merge duplicates** — same subject + same property across different breakpoints or check
   types (e.g., markup extraction and screenshot both flag the same font-size). Keep the most
   specific description, note affected breakpoints.

2. **Group related issues** — multiple property deviations on the same subject become ONE issue
   with a combined description. This prevents several polish tasks for one config change.

   **Separation rule:** Each distinct actionable fix SHALL be a separate issue. If closing one
   deviation does not close the other, they are separate issues — even if both appear on the
   same rendered subject.

3. **Assign an ID** — each consolidated issue gets a short, stable ID: `issue-<NNN>` (zero-padded,
   sequential). Example: `issue-001`, `issue-002`. The ID is used as task identifier in the
   polish stage.

4. **Rewrite descriptions as work instructions** — each issue description is rewritten so the
   `polish-config` task can execute it without additional context:

   **Format:**
   ```
   <Subject>: <Property1> FROM → TO, <Property2> FROM → TO. Config: <config surface>. [Breakpoints: sm, xl.]
   ```

   Rules for rewriting:
   - Start with the rendered subject (from `label` or inferred from description)
   - List ALL properties with concrete FROM → TO values
   - Name the **config surface** to edit (the backend config that produced the render), never a
     component/scene/story file
   - If the issue spans multiple breakpoints, list them
   - Keep it to one line — no markdown, no bullet lists

5. **Assign priority** — `critical` before `major`. Within same severity, group by config surface
   (so one polish task can close multiple deviations on one config).

## Result: issues

Return the complete consolidated issue list with stable IDs, severity, affected targets and evidence.
Completion: every input finding is accounted for. After this check completes, its intake hands
these issues to a separate repair intake; the checking workflow's task list remains fixed.

````

### task:outtake--sync-verify (task, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/design/tasks/outtake--sync-verify.md)
```
---
name: designbook:design:outtake--sync-verify
title: "Outtake: Sync Verify"
trigger:
  steps: [sync-verify:outtake]
priority: 50
params:
  type: object
  required: [story_id]
  properties:
    story_id:
      $ref: ../../scenes/schemas.yml#/StoryId
result:
  type: object
  required: [score-report]
  properties:
    score-report: { $ref: ../schemas.yml#/ScoreReport }
---

# Check report

Assemble the declared report from this check's comparison results, supplied through explicit
predecessor input references. This run contains no correction pass: `first_shot` and `final`
are the same measurement and `delta` is zero. Preserve every issue and check result.

Completion: the report covers every declared capture/check. The intake owns the later repair
handoff; this task produces only its declared report.

```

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

### ctx:sync-verify-subject-mapping (rule, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/design/rules/sync-verify-subject-mapping.md)
```
---
name: designbook:design:sync-verify-subject-mapping
trigger:
  domain: sync-verify
---

# Sync-Verify Subject Mapping

How a `sync-verify` story maps to its Storybook reference story and its comparison subject,
per `kind`. Backend-neutral: this states which subjects are compared and each side's
selector; the concrete backend selector, preview route, and render command are supplied by
the backend integration, never here.

## kind inference (story group → kind)

`kind` is inferred from the story's Storybook group:

- `Entities/*` ⇒ **`config`** — an isolated single render.
- `Designbook/Sections/*/Scenes` or `Designbook/Design System` ⇒ **`scene`** — a whole page.

`view`/`shell` stories are also scene-kind (whole-page renders); the dispatch accepts them
without special-casing (their fixtures are out of scope). When inference is ambiguous or the
resolved `story_id` does not land on a story of the inferred kind, surface it rather than
comparing against an unrelated story.

## `kind: config` — isolated single render

The subject is a single rendered entity — one `Element` whose `id` is
`entity-<entity_type>-<bundle>-<view_mode>`. The config maps to the Storybook **entity
story** for the same `<entity_type>`, `<bundle>`, `<view_mode>` (subject id
`entity-<entity_type>-<bundle>-<view_mode>`); that story's render is the reference.

The presence of a `selector` selects the sub-mode:

### config-entity (selector present)

- **reference (Storybook) side** — `reference_selector` is `#storybook-root`: the story
  renders the entity in isolation.
- **candidate (backend) side** — `selector` isolates the same single entity subtree in the
  backend render (a full canonical page containing site chrome around the entity). The
  concrete selector is supplied by the backend integration; a missing match blocks capture because a full-page image would describe a
  different subject.

### entity-view-mapping (selector empty)

- **candidate (backend) side** — the designbook module's **preview route** renders the
  single entity in the view mode in isolation, so no isolation selector is needed: leave
  `selector` empty. The backend integration supplies the preview-route URL as the render
  command.
- **reference (Storybook) side** — `reference_selector` is `#storybook-root`: the isolated
  entity story.

Both sub-modes isolate the same subject so the screenshots share dimensions and the diff
measures the entity render, not surrounding page chrome.

## `kind: scene` — whole page, full-page capture

The subject is the whole page — one `Element` whose `id` is `scene-<scene_id>`. The scene
story maps through the same `story_id` resolver (`sources: [scenes]`); the candidate is the
**real URL of the page that `sync-to` synced** for that scene (never a preview route, never
an isolated entity render).

- **No isolation selector on either side.** Leave both `selector` and `reference_selector`
  empty so the candidate is captured **full-page** and compared against the scene story,
  which renders the same whole page (shell, header, content, footer). The empty-selector
  full-page path already exists in capture.

```

### ctx:sync-verify-render-url (rule, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/data-mapping/rules/sync-verify-render-url.md)
````
---
trigger:
  domain: sync-verify
filter:
  backend: drupal
---

# Rule: Drupal render URL + backend fix for sync-verify

Drupal is the first backend that plugs into the core `sync-verify` workflow. Core stays
backend-neutral; everything Drupal-specific is a command string or config here — no backend
code is added to core.

## renderUrlCommand (candidate render URL)

The core `render_url` resolver runs the project's `renderUrlCommand`, substituting
`{config_id}` with the sync-verify subject (the `story`), and uses the printed URL as the
backend render (candidate) side. The command MUST print only the URL (the resolver trims
stdout and fails cleanly on empty output). Which of the three candidate renders below
applies is selected by `kind` (and, within `config`, by whether a `selector` is present).

### `kind: config` — config-entity (selector present)

`{config_id}` is the `entity_view_display` id (`<entity_type>.<bundle>.<view_mode>`). Set
`renderUrlCommand` to a drush command that prints the **canonical page** URL of a
representative entity of that bundle. Template:

```
drush eval '$p = explode(".", "{config_id}"); [$type, $bundle, $viewMode] = $p; $ids = \Drupal::entityQuery($type)->accessCheck(FALSE)->condition(\Drupal::entityTypeManager()->getDefinition($type)->getKey("bundle"), $bundle)->range(0, 1)->execute(); $e = \Drupal::entityTypeManager()->getStorage($type)->load(reset($ids)); print $e->toUrl("canonical", ["absolute" => TRUE])->toString();'
```

- The canonical page renders the entity in its `full` view mode; for other view modes point
  the command at a route that renders that view mode.
- The backend-side isolation `selector` for the rendered entity (supplied to the website capture workflow)
  is the entity's rendered wrapper — e.g. `.node`, `article.node`, or the SDC/component root
  the view display renders into. Supply it as the sync-verify element `selector`; its
  presence is what selects this config-entity sub-mode.

### `kind: config` — entity-view-mapping (selector empty)

`{config_id}` is the `entity_view_display` id. The candidate is the **designbook module's
preview route**, which renders the single entity in the view mode in isolation:
`/designbook/preview/{entity_type}/{entity}/{view_mode}` (`PreviewController`). Template:

```
drush eval '$p = explode(".", "{config_id}"); [$type, $bundle, $viewMode] = $p; $ids = \Drupal::entityQuery($type)->accessCheck(FALSE)->condition(\Drupal::entityTypeManager()->getDefinition($type)->getKey("bundle"), $bundle)->range(0, 1)->execute(); print \Drupal\Core\Url::fromUri("base:/designbook/preview/" . $type . "/" . reset($ids) . "/" . $viewMode, ["absolute" => TRUE])->toString();'
```

- The preview route is already isolated, so **leave the sync-verify element `selector`
  empty** — its emptiness is what selects this entity-view-mapping sub-mode.

### `kind: scene` — real synced page (full-page)

`{config_id}` is the Scene id. The command prints the **real, canonical URL of the page that
`sync-to` synced for that Scene** — the page itself, resolved from its **config-derived
identity**, never a content uuid (a Scene sync creates no content). It is **not** a preview
route and **not** an isolated entity render. Two forms, selected by the page's build form:

- **Layout Builder** — the page's layout config lives on the full view display of the page
  bundle; the reachable page is the **canonical URL of a canonical entity of that bundle**
  (the fixture provides exactly one as a bare-entity test seed). Resolve it by bundle, not by
  uuid. `{config_id}` carries the scene id; substitute the page **bundle** into the query — a
  project whose scene id equals its page bundle can use `{config_id}` directly, otherwise it maps
  scene → bundle first. Template (`<bundle>` = the page bundle machine name):

  ```
  drush eval '$ids = \Drupal::entityQuery("node")->accessCheck(FALSE)->condition("type", "<bundle>")->range(0, 1)->execute(); print \Drupal::entityTypeManager()->getStorage("node")->load(reset($ids))->toUrl("canonical", ["absolute" => TRUE])->toString();'
  ```

- **Display Builder** — the Scene synced a `page_layout` config entity with its own route;
  the command prints that config route's absolute URL.

- **No isolation selector.** The candidate is captured **full-page** — leave the sync-verify
  element `selector` empty so the whole page (shell, header, content, footer) is compared
  against the Scene's story, which renders the same whole page. The empty-selector full-page
  path already exists in capture.
- The URL is stable across re-syncs because the config identity (bundle / `page_layout` route)
  is fixed, so the candidate URL is reproducible run to run.

## Backend fix (polish-config)

The single `polish-config` fix pass edits the **backend surface**, never the Storybook
component. Use drush config/content commands (command strings + config only).

For a `config`-kind subject the fixable surface is the **entity view display** config:

```
drush config:get core.entity_view_display.<entity_type>.<bundle>.<view_mode>
drush config:set core.entity_view_display.<entity_type>.<bundle>.<view_mode> <key> <value> -y
drush config:export -y   # persist the change to the config sync directory
```

Typical fixes that move the score: change a field's `type` (formatter), its `settings`,
`label` visibility, `weight`/ordering under `content`, or move a field to `hidden`. After the
edit, create a fresh backend capture revision and a new comparison definition;
keep the prior published captures unchanged.

For a `scene`-kind subject the fixable surface is the synced page's **config only** — the
Layout-Builder display/layout config (`core.entity_view_display.<et>.<bundle>.<full>` with its
`layout_builder.sections`) or the Display-Builder `page_layout` config. The visible content
lives inline in that config, so there is no content entity to edit. Edit it via the same drush
`config:get`/`config:set`/`config:export` commands (command strings + config only). Never touch
the Storybook component: on the scene path it is the reference the page is measured against.

````

## Steps

### Step: compare-observations
Context: [ctx:cli-surface, ctx:compare-observations]

- [x] compare-observations — scene-ticket-detail-description

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/e237007a9c1b22b6/141a2cef6b694580
      package: component
      subjects:
        - scene-ticket-detail-description
      states:
        - default
      views:
        - desktop
      fingerprint: 4c4a4fdb4897570e5081805610eed9a709d027107822054b2b390f70eff4d395
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/0962c3213bfe11bf/39191b12d16fe529
      package: component
      subjects:
        - scene-ticket-detail-description
      states:
        - default
      views:
        - desktop
      fingerprint: 9c54f62d83cf2ddb11622842cc339916b1206a7cc290ed709ae1af2bc352aa23
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/out/sv-451/scene-ticket-detail-description.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/out/sv-451/scene-ticket-detail-description.png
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

- [x] compare-observations — scene-ticket-detail-documents

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/e237007a9c1b22b6/141a2cef6b694580
      package: component
      subjects:
        - scene-ticket-detail-documents
      states:
        - default
      views:
        - desktop
      fingerprint: 653b6367fdd0c2e40f9e0b5065062c27fa56296437d32622774fec60a70d82af
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/0962c3213bfe11bf/39191b12d16fe529
      package: component
      subjects:
        - scene-ticket-detail-documents
      states:
        - default
      views:
        - desktop
      fingerprint: 65287f9cec6e07b186efcbdc6c864960e2eeb04fa789236577ccd6cea6f5af48
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/out/sv-451/scene-ticket-detail-documents.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/out/sv-451/scene-ticket-detail-documents.png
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

- [x] compare-observations — scene-ticket-detail-header

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/e237007a9c1b22b6/141a2cef6b694580
      package: component
      subjects:
        - scene-ticket-detail-header
      states:
        - default
      views:
        - desktop
      fingerprint: 2d8c7f3bcdb1cc62de40097d05d3c0993d1172f678f2a9d9e4461e64f7ae2b6b
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/0962c3213bfe11bf/39191b12d16fe529
      package: component
      subjects:
        - scene-ticket-detail-header
      states:
        - default
      views:
        - desktop
      fingerprint: b62208a0543d04c8f1bb84747dc2ec94a9b8d1b079152f6cf485a78903c6098b
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/out/sv-451/scene-ticket-detail-header.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/out/sv-451/scene-ticket-detail-header.png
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

- [x] compare-observations — scene-ticket-detail-inspector-billing

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/e237007a9c1b22b6/141a2cef6b694580
      package: component
      subjects:
        - scene-ticket-detail-inspector-billing
      states:
        - default
      views:
        - desktop
      fingerprint: eb03eccb661761631ae38ccf7fab715ac5d3eb565dd07e04158e0ac865825cc1
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/0962c3213bfe11bf/39191b12d16fe529
      package: component
      subjects:
        - scene-ticket-detail-inspector-billing
      states:
        - default
      views:
        - desktop
      fingerprint: 2c23d450e40d9cb374459ecf6237b0f5f4dd3974822c2cd609262a28bf0fa1fd
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/out/sv-451/scene-ticket-detail-inspector-billing.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/out/sv-451/scene-ticket-detail-inspector-billing.png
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

- [x] compare-observations — scene-ticket-detail-inspector-code

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/e237007a9c1b22b6/141a2cef6b694580
      package: component
      subjects:
        - scene-ticket-detail-inspector-code
      states:
        - default
      views:
        - desktop
      fingerprint: 06cb873f7620c498c036e6183679496c4855dae1528dab074edeb1a70ba85690
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/0962c3213bfe11bf/39191b12d16fe529
      package: component
      subjects:
        - scene-ticket-detail-inspector-code
      states:
        - default
      views:
        - desktop
      fingerprint: 5af82a910644dc4d960661bd928fa45ad2f42c8dd9228c39d653599261d301ff
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/out/sv-451/scene-ticket-detail-inspector-code.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/out/sv-451/scene-ticket-detail-inspector-code.png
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

- [x] compare-observations — scene-ticket-detail-inspector-links

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/e237007a9c1b22b6/141a2cef6b694580
      package: component
      subjects:
        - scene-ticket-detail-inspector-links
      states:
        - default
      views:
        - desktop
      fingerprint: 97762e66ed2c6082790521b4dc78c023f53b842e28eb1bbbce5a9613608d82f9
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/0962c3213bfe11bf/39191b12d16fe529
      package: component
      subjects:
        - scene-ticket-detail-inspector-links
      states:
        - default
      views:
        - desktop
      fingerprint: 7f1300ae3f49b800bfbdcb6b9e9d063d1b4d154c2f18e2eeffe19dcb18e8680e
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/out/sv-451/scene-ticket-detail-inspector-links.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/out/sv-451/scene-ticket-detail-inspector-links.png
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

- [x] compare-observations — scene-ticket-detail-inspector-properties

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/e237007a9c1b22b6/141a2cef6b694580
      package: component
      subjects:
        - scene-ticket-detail-inspector-properties
      states:
        - default
      views:
        - desktop
      fingerprint: 57c9fab788ae4c423dd56fcc739c3df2bb88f3ed97131c3e9344b9f35f1f4946
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/0962c3213bfe11bf/39191b12d16fe529
      package: component
      subjects:
        - scene-ticket-detail-inspector-properties
      states:
        - default
      views:
        - desktop
      fingerprint: 0fea587b8e0212d96e3a2a6f7851f3195707b44a429582bdf1e88a83108ef795
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/out/sv-451/scene-ticket-detail-inspector-properties.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/out/sv-451/scene-ticket-detail-inspector-properties.png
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

- [x] compare-observations — scene-ticket-detail-inspector-related

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/e237007a9c1b22b6/141a2cef6b694580
      package: component
      subjects:
        - scene-ticket-detail-inspector-related
      states:
        - default
      views:
        - desktop
      fingerprint: 25e11647c6dac06fca7bb6979414961701c99a13141fcef86ea3dcf7b785752e
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/0962c3213bfe11bf/39191b12d16fe529
      package: component
      subjects:
        - scene-ticket-detail-inspector-related
      states:
        - default
      views:
        - desktop
      fingerprint: 00521bb19348843a18e7a27769a3545f1d756f9267c287a18e65abea1ca6eab5
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/out/sv-451/scene-ticket-detail-inspector-related.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/out/sv-451/scene-ticket-detail-inspector-related.png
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

- [x] compare-observations — scene-ticket-detail-inspector-relations

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/e237007a9c1b22b6/141a2cef6b694580
      package: component
      subjects:
        - scene-ticket-detail-inspector-relations
      states:
        - default
      views:
        - desktop
      fingerprint: afb0238687ea291238c854b880722fdc56dec5e994b42544dc2dd7b2e624a292
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/0962c3213bfe11bf/39191b12d16fe529
      package: component
      subjects:
        - scene-ticket-detail-inspector-relations
      states:
        - default
      views:
        - desktop
      fingerprint: 9a14484fb604375a0f79611e894ce5a8755a90127c78cd9e61311d686a09725c
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/out/sv-451/scene-ticket-detail-inspector-relations.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/out/sv-451/scene-ticket-detail-inspector-relations.png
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

- [x] compare-observations — scene-ticket-detail-runs

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/e237007a9c1b22b6/141a2cef6b694580
      package: component
      subjects:
        - scene-ticket-detail-runs
      states:
        - default
      views:
        - desktop
      fingerprint: a768f6dab039276437e7f99a34d8e449d1218a77caa3efb281c1b152c6559e7c
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/0962c3213bfe11bf/39191b12d16fe529
      package: component
      subjects:
        - scene-ticket-detail-runs
      states:
        - default
      views:
        - desktop
      fingerprint: f09138eb5b9c04da8a76e86171eb49e3234762195987acd90341c1eef0581c00
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/out/sv-451/scene-ticket-detail-runs.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/out/sv-451/scene-ticket-detail-runs.png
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

- [x] compare-observations — scene-ticket-detail-sidebar

  Instruction: task:compare-observations

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail
  comparison:
    reference_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/e237007a9c1b22b6/141a2cef6b694580
      package: component
      subjects:
        - scene-ticket-detail-sidebar
      states:
        - default
      views:
        - desktop
      fingerprint: f09906e5857a02ebead6b000ef4b1fbd0ac1baf5967d879c2ec960ed8cb258f5
    actual_query:
      reference: /var/www/html/web/themes/custom/bb_theme/designbook/references/0962c3213bfe11bf/39191b12d16fe529
      package: component
      subjects:
        - scene-ticket-detail-sidebar
      states:
        - default
      views:
        - desktop
      fingerprint: 1d29c0ae459b56a0d6aa1c3061332e1e0c81fb0255ce17bf6d041c2814fecff0
    threshold: 0.02
    diff_path: /var/www/html/web/themes/custom/bb_theme/designbook/out/sv-451/scene-ticket-detail-sidebar.png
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/out/sv-451/scene-ticket-detail-sidebar.png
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

### Step: triage-config
Context: [ctx:cli-surface, ctx:sync-verify-subject-mapping, ctx:sync-verify-render-url]

- [x] triage-config — ticket detail

  Instruction: task:triage-config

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

### Step: outtake
Context: [ctx:cli-surface]

- [x] outtake--sync-verify — ticket detail

  Instruction: task:outtake--sync-verify

  #### Params
  ```yaml
  story_id: designbook-sections-my-work-scenes--ticket-detail
  ```

  #### Contract
  ```yaml
  outputs:
    score-report:
      required: true
      schema:
        $ref: '#/definitions/ScoreReport'
      submission: data
      validators: []
  ```

  #### Results
  <!-- done -->

