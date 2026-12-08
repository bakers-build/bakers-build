# Plan: sync-to
<!-- digest: 8c7649adaa04a93ea737401d19368777f4f841f9f6facded63e5bd794d12c14b -->

## Schemas
```yaml
definitions:
  SyncUnit:
    type: object
    title: Sync Unit
    description: |
      One output file of a backend sync together with the data-model context needed to author it. Emitted at intake (the active backend's sync-unit rule defines the expansion) and consumed by transform (one result per unit).
    required:
      - name
      - path
    additionalProperties: false
    properties:
      name:
        type: string
        description: |
          Unit id — dot-separated lowercase segments naming the backend object the file defines (e.g. node.type.article, field.field.node.article.field_body, post_type.recipe).
        pattern: ^[a-z0-9_-]+(\.[a-z0-9_-]+)+$
      path:
        type: string
        description: Output file relative to the sync target directory, with its extension.
        examples:
          - node.type.article.yml
          - plugins/acme-content/post-types/recipe.php
      entity_type:
        type: string
        description: Entity type key from the data model. Present for content-derived units.
        examples:
          - node
          - post
          - term
      bundle:
        type: string
        description: Bundle key within the entity type. Present for content-derived units.
        examples:
          - article
          - recipe
          - image
      field_name:
        type: string
        description: Field name. Present for per-field units.
        examples:
          - field_body
          - prep_minutes
      config_key:
        type: string
        description: |
          Original dot-separated config key from data_model.config. Present for config-slice-derived units (e.g. "views.listing", "image_style.hero").
        pattern: ^[a-z0-9_]+(\.[a-z0-9_]+)*$
      def:
        type: object
        description: |
          The relevant definition object from the data model — bundle def (fields, view_modes, purpose, etc.) for content-derived units, or config def for config-slice units. Used by the generator to author the transform.
      builder:
        type: string
        description: |
          Page build form for a Scene-derived unit — the presentation surface the page's output is authored against. Taken (not guessed) from the full view-mode `builder` of the page bundle in the data model, on the same backend-neutral `builder` axis as view- and form-mode builders: a free string whose allowed values come from `entity_mapping.builders` in `designbook.config.yml`, with the concrete technology behind each value set by the active `backend` — not enum-fixed here. The `builder → output` mapping (the *how* of each form) lives in the backend integration's data-mapping blueprints. Absent on config/data-model-derived units.
  SyncResult:
    type: object
    title: Sync Result
    description: |
      Outcome of applying the generated output to the live backend with `backend_cmd.import`.
    required:
      - summary
      - applied
      - ok
    properties:
      summary:
        type: string
        description: Full stdout/stderr of the import command, captured verbatim.
      applied:
        type: array
        description: Unit names the import reported as applied, parsed from its output.
        items:
          type: string
          description: Unit name, e.g. "node.type.article".
          pattern: ^[a-z0-9_-]+(\.[a-z0-9_-]+)+$
      ok:
        type: boolean
        const: true
        description: True when the import command exited 0.
  ExportSummary:
    type: object
    title: Export Summary
    description: |
      Summary of the backend files written in one sync run. Produced by the outtake stage from the transform stage results.
    required:
      - unit_names
      - count
    properties:
      unit_names:
        type: array
        description: Sorted list of the unit names whose output file this run wrote.
        items:
          type: string
          description: Unit name, e.g. "node.type.article" or "post_type.recipe".
          pattern: ^[a-z0-9_-]+(\.[a-z0-9_-]+)+$
      count:
        type: integer
        description: Total number of output files written.
      theme_templates:
        type: array
        description: |
          Paths of the theme template files this run wrote — one per surface (`builder: theme`) whose presentation the display config cannot express. Empty when every surface was declaratively bindable (`builder: entity-binding`). The concrete markup form and path are a backend concern — the paths here are opaque.
        items:
          type: string
          description: Path of one written theme template.
      uncovered_units:
        type: array
        description: |
          Unit names that reached blueprint-precedence stage 4 (authored with no matching blueprint). Empty in the normal case. A non-empty list is the reported, visible signal that a new unit kind needs a blueprint; it never fails the run silently.
        items:
          type: string
          description: Unit name that hit stage 4.
          pattern: ^[a-z0-9_-]+(\.[a-z0-9_-]+)+$
      page_url:
        type: string
        description: |
          Reachable URL of the synced page, present only on the scene branch (absent for a config/data-model run). Resolved at outtake time through `backend_cmd.page_url_cmd` and expected to answer HTTP 200.
        examples:
          - https://site.ddev.site/landing
```

## Context
### task:sync (task, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/skills/sync-to/tasks/sync.md)
````
---
title: "Sync to backend"
trigger:
  steps: [sync-to:sync]
params:
  type: object
  required: [backend_cmd]
  properties:
    backend_cmd:
      type: object
      resolve: backend_cmd
      description: >
        Backend command strings from designbook.config.yml. Provides import (applies the
        generated files in the sync target directory to the live backend).
      required: [import]
      properties:
        import:
          type: string
          description: >
            Complete command that applies the generated files to the live backend. The engine
            runs this string opaquely — no backend knowledge lives in this task.
result:
  type: object
  required: [sync-result]
  properties:
    sync-result:
      $ref: ../schemas.yml#/SyncResult
---

# Sync

Apply the generated units to the live backend by running:

```
{{ backend_cmd.import }}
```

Capture stdout, stderr, and the exit code.

On a non-zero exit code, retain stdout/stderr as failure evidence. Correct the cause and retry this task. If it cannot be corrected within the saved definition, block the task with the attempted correction and the command output. A failed import does not complete this task.

## Result: sync-result

- `summary`: the complete captured stdout/stderr of the import command.
- `applied`: the unit names the import reported as applied, parsed from its output.
- `ok`: `true` when the import command exited 0.

````

### task:outtake (task, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/skills/sync-to/tasks/outtake.md)
```
---
title: Outtake
trigger:
  steps: [sync-to:outtake]
params:
  type: object
  properties:
    scene:
      type: string
      default: ""
      description: >
        Scene id (SceneDef.name) of a scene run — keys the config-derived page URL
        lookup. Empty on a config/data-model run (then no page_url is emitted).
    backend_cmd:
      type: object
      resolve: backend_cmd
      description: >
        Backend command strings from designbook.config.yml. Provides page_url_cmd
        for a Scene run (substitute the scene id → prints the synced page's URL).
        Run opaquely — no backend knowledge lives in this task.
      properties:
        page_url_cmd:
          type: string
          description: >
            Command template that prints the reachable URL of a synced page; substitute the
            scene id for the `{scene}` placeholder. Used only on the Scene path — keyed by the
            scene id, since a Scene sync creates no content.
result:
  type: object
  required: [summary]
  properties:
    summary:
      $ref: ../schemas.yml#/ExportSummary
---

# Outtake

Assemble the `ExportSummary` from this workflow's own written-file results and
submit it as the task result.

## Result: summary

The written files come from the workflow's task results in scope — no params are
passed in for them:

- `unit_names` is the sorted list of unit `name` values sourced from the
  `transform` stage results (one `output-file` result per unit produced in that stage).
- `count` is the total number of files written, derived from the same `transform`
  stage results.
- `theme_templates` is the sorted list of theme template paths the `transform` stage
  wrote for `builder: theme` surfaces — empty when no surface needed one. It makes the
  contract widening (config, plus a theme template) visible in the summary.
- `uncovered_units` is the list of unit names the `transform` stage recorded as
  blueprint-precedence stage-4 hits (authored without a matching blueprint). Empty in the normal case;
  a non-empty list is the reported signal that a unit kind lacks a covering blueprint — surface
  it, do not swallow it.
- `page_url` is set only on the scene branch (`scene` is set): run `page_url_cmd` with the
  scene id substituted for the `{scene}` placeholder and record the printed URL — the reachable
  URL of the page this run synced (expected HTTP 200). Omit it on a data-model run. Also omit it
  (do not fail the stage) when the command prints nothing — the page may not exist yet on the
  first run.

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

## Steps

### Step: sync
Context: [ctx:cli-surface]

- [ ] sync — ticket-detail

  Instruction: task:sync

  #### Params
  ```yaml
  backend_cmd:
    exists_cmd: drush config:get
    schema_cmd: drush designbook:config-schema
    validate_cmd: drush designbook:config-validate
    import: drush config:import --partial -y --source=/var/www/html/config/sync
  ```

  #### Contract
  ```yaml
  outputs:
    sync-result:
      required: true
      schema:
        $ref: '#/definitions/SyncResult'
      submission: data
      validators: []
  ```

  #### Results
  <!-- pending -->

### Step: outtake
Context: [ctx:cli-surface]

- [ ] outtake — ticket-detail

  Instruction: task:outtake

  #### Params
  ```yaml
  scene: ticket-detail
  backend_cmd:
    exists_cmd: drush config:get
    schema_cmd: drush designbook:config-schema
    validate_cmd: drush designbook:config-validate
    import: drush config:import --partial -y --source=/var/www/html/config/sync
  ```

  #### Contract
  ```yaml
  outputs:
    summary:
      required: true
      schema:
        $ref: '#/definitions/ExportSummary'
      submission: data
      validators: []
  ```

  #### Results
  <!-- pending -->

