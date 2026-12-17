# Plan: css-generate
<!-- digest: 4bace1e7dd552ef67ec663b32a9c9e31fd5d9b295d0ddb03333030a3fa86c0aa -->

## Schemas
```yaml
definitions:
  CssGenerationPlan:
    type: object
    title: CSS Generation Plan
    description: Complete plan emitted by intake for JSONata generation, token CSS outputs, and font assets.
    required:
      - framework
      - mode
      - reasons
      - paths
      - jsonata
      - fonts
    properties:
      framework:
        type: string
        description: Active CSS framework resolved from the workspace configuration.
        examples:
          - tailwind
      mode:
        type: string
        description: Overall intake decision for the workflow run.
        enum:
          - create
          - reuse
          - refresh
      reasons:
        type: array
        description: Machine-readable reasons explaining why intake selected the current mode.
        items:
          type: string
      paths:
        type: object
        required:
          - jsonata_dir
          - tokens_dir
          - fonts_dir
          - font_css_path
          - index_css_path
        properties:
          jsonata_dir:
            type: string
            description: Workspace-relative directory that stores generated JSONata files for the active CSS framework.
            examples:
              - designbook/designbook-css-tailwind
          tokens_dir:
            type: string
            description: Workspace-relative directory for generated token CSS files.
            examples:
              - css/tokens
          fonts_dir:
            type: string
            description: Workspace-relative directory that stores downloaded font binaries referenced by generated CSS.
            examples:
              - css/fonts
          font_css_path:
            type: string
            description: Workspace-relative stylesheet path for generated @font-face declarations.
            examples:
              - css/tokens/google-fonts.src.css
          index_css_path:
            type: string
            description: Workspace-relative stylesheet path for the token CSS barrel file.
            examples:
              - css/tokens/index.src.css
      jsonata:
        type: object
        required:
          - strategy
          - artifacts
        properties:
          strategy:
            type: string
            description: Whether intake wants to create new JSONata files, reuse existing ones, or refresh them in place.
            enum:
              - create
              - reuse
              - refresh
          existing_files:
            type: array
            description: Existing JSONata files discovered in the framework directory before intake made its decision.
            items:
              type: string
          artifacts:
            type: array
            description: Ordered list of JSONata/CSS outputs that downstream stages should manage.
            items:
              type: object
              required:
                - group
                - prefix
                - wrap
                - token_path
                - jsonata_path
                - css_path
                - config_output_path
              properties:
                group:
                  type: string
                  description: Group identifier used in filenames and workflow task titles.
                  examples:
                    - primitive-color
                    - typography
                prefix:
                  type: string
                  description: CSS custom property prefix used when rendering declarations.
                  examples:
                    - color
                    - text
                    - container
                wrap:
                  type: string
                  description: CSS wrapper construct emitted by the JSONata template.
                  examples:
                    - '@theme'
                    - '@layer theme'
                token_path:
                  type: string
                  description: Dotted token path read from design-tokens.yml.
                  examples:
                    - primitive.color
                    - semantic.typography
                resolve:
                  type: string
                  description: Optional reference-resolution mode for the generated expression.
                  examples:
                    - var
                expand:
                  type: string
                  description: Optional composite-expansion mode for the generated expression.
                  examples:
                    - typography
                jsonata_path:
                  type: string
                  description: Workspace-relative path where the generated JSONata file is written.
                  examples:
                    - designbook/designbook-css-tailwind/generate-color.jsonata
                css_path:
                  type: string
                  description: Workspace-relative CSS file produced when this JSONata expression runs.
                  examples:
                    - css/tokens/color.src.css
                config_output_path:
                  type: string
                  description: Output path written into the JSONata @config block, relative to the JSONata file itself.
                  examples:
                    - ../../css/tokens/color.src.css
      fonts:
        type: object
        required:
          - strategy
          - fonts_dir
          - font_css_path
        properties:
          strategy:
            type: string
            description: Whether intake wants to create, reuse, refresh, or skip generated font assets. `reuse` only when the existing stylesheet covers every planned family with local woff2 files at URLs relative to the compiled stylesheet; otherwise `refresh`.
            enum:
              - create
              - reuse
              - refresh
              - skip
          existing:
            type: boolean
            description: True when intake detected existing font assets that may be reused.
          fonts_dir:
            type: string
            description: Workspace-relative directory that stores downloaded font binaries.
            examples:
              - css/fonts
          font_css_path:
            type: string
            description: Workspace-relative stylesheet path for generated @font-face declarations.
            examples:
              - css/tokens/google-fonts.src.css
          detected_files:
            type: array
            description: Existing font files or stylesheets intake found while scanning the workspace.
            items:
              type: string
          families:
            type: array
            description: Font-family names intake expects the prepare-fonts stage to manage.
            items:
              type: string
  GoogleFontsCss:
    type: string
    title: Google Fonts Stylesheet
    description: '@font-face declarations generated for downloaded font assets.'
  CssArtifactPlan:
    type: object
    title: CSS Artifact Plan
    description: One generated JSONata expression plus its target CSS output.
    required:
      - group
      - prefix
      - wrap
      - token_path
      - jsonata_path
      - css_path
      - config_output_path
    properties:
      group:
        type: string
        description: Group identifier used in filenames and workflow task titles.
        examples:
          - primitive-color
          - typography
      prefix:
        type: string
        description: CSS custom property prefix used when rendering declarations.
        examples:
          - color
          - text
          - container
      wrap:
        type: string
        description: CSS wrapper construct emitted by the JSONata template.
        examples:
          - '@theme'
          - '@layer theme'
      token_path:
        type: string
        description: Dotted token path read from design-tokens.yml.
        examples:
          - primitive.color
          - semantic.typography
      resolve:
        type: string
        description: Optional reference-resolution mode for the generated expression.
        examples:
          - var
      expand:
        type: string
        description: Optional composite-expansion mode for the generated expression.
        examples:
          - typography
      jsonata_path:
        type: string
        description: Workspace-relative path where the generated JSONata file is written.
        examples:
          - designbook/designbook-css-tailwind/generate-color.jsonata
      css_path:
        type: string
        description: Workspace-relative CSS file produced when this JSONata expression runs.
        examples:
          - css/tokens/color.src.css
      config_output_path:
        type: string
        description: Output path written into the JSONata @config block, relative to the JSONata file itself.
        examples:
          - ../../css/tokens/color.src.css
      theme:
        type: string
        description: Set when this artifact is a theme/mode override (see the css-mapping blueprint's Theme / Mode Overrides section) rather than a base group. The theme's key under design-tokens.yml's top-level `themes:` map.
        examples:
          - cozy
          - dark
          - hyperstructure
      selector_attr:
        type: string
        description: Attribute name wrapping a theme override's declarations, derived per the css-mapping blueprint's Selector attribute derivation rules. Only present when `theme` is set.
        examples:
          - data-theme
          - data-mode
          - data-layout
      selector_value:
        type: string
        description: Attribute value wrapping a theme override's declarations. Only present when `theme` is set.
        examples:
          - dark
          - cozy
          - hyperstructure
  Jsonata:
    type: string
    title: JSONata Expression
    description: JSONata program source that will be executed to generate CSS.
  CompiledCss:
    type: string
    title: Compiled Application Stylesheet
    description: Framework-compiled stylesheet on disk in which token @theme variables are resolved to :root custom properties, consumed by the guard-css probe.
  IndexCss:
    type: string
    title: CSS Token Index
    description: Barrel file source that imports the generated token CSS files in cascade order.
```

## Context
### task:prepare-fonts (task, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/skills/css-generate/fonts/google/tasks/prepare-fonts.md)
````
---
title: "Prepare Fonts"
trigger:
  steps: [prepare-fonts]
domain: [css]
params:
  type: object
  required: [css_generation_plan, design_tokens]
  properties:
    css_generation_plan:
      $ref: ../../../schemas.yml#/CssGenerationPlan
    design_tokens:
      path: $DESIGNBOOK_DATA/design-system/design-tokens.yml
      workflow: tokens
      type: object
result:
  type: object
  required: [google-fonts-css]
  properties:
    google-fonts-css:
      path: "{{ css_generation_plan.fonts.font_css_path }}"
      $ref: ../../../schemas.yml#/GoogleFontsCss
---

# Prepare Fonts: Download Google Fonts CSS

Prepare generated font assets according to `css_generation_plan.fonts`.

## Step 1: Read Font Families

Read `semantic.typography` tokens from `design-tokens.yml`. Extract all unique font families unless the plan already provides an explicit family list.

If the plan strategy is `reuse`, keep the existing font stylesheet and binaries in their current locations and return the current stylesheet source as-is.
If the plan strategy is `skip`, return an empty stylesheet string and do not download or modify binaries.

## Step 2: Derive Font Weights

If `semantic.typography-scale` tokens exist, extract all unique `fontWeight` values referenced in the scale. Otherwise default to `400;500;600;700`.

## Step 3: Obtain woff2 Files

When the plan strategy is `create` or `refresh`, ensure each required family has woff2 binaries in the planned font directory.

Prefer an existing local match first: if `{{ css_generation_plan.fonts.fonts_dir }}` already contains woff2 files whose names start with the family (e.g. `Reef-Bold.woff2` for family `Reef`), keep those files and skip the download for that family.

Otherwise download from Google Fonts:

```bash
npx google-font-cli download "<Font Name>" -v <w1>,<w2>,<w3> --woff2 -d {{ css_generation_plan.fonts.fonts_dir }}
```

- `<Font Name>`: exact family name (e.g. `"Inter"`, `"Space Grotesk"`)
- `-v`: comma-separated weight values sorted numerically (e.g. `400,500,600,700`)
- `--woff2`: download in woff2 format (modern, small file size)

When the family is not in the Google catalog and no local woff2 match exists, leave the family uncovered and surface that gap to `guard-css` — do not invent a system-font fallback as a pass.

## Step 4: Write CSS

Generate the planned font stylesheet with `@font-face` declarations for each downloaded woff2 file:

```css
@font-face {
  font-family: '<Font Name>';
  font-style: normal;
  font-weight: <weight>;
  font-display: swap;
  src: url("fonts/<filename>.woff2") format("woff2");
}
```

- One `@font-face` block per weight per family
- The file SHALL contain only `@font-face` declarations with local woff2 references — never remote URLs or `@import url(...)` statements

When the strategy is `reuse`, read the existing stylesheet from `css_generation_plan.fonts.font_css_path` and return its current source instead of rewriting it unnecessarily.

````

### task:generate-jsonata (task, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/skills/css-generate/tasks/generate-jsonata.md)
```
---
title: 'Generate JSONata: {{ artifact.group }}'
trigger:
  steps:
    - generate-jsonata
domain:
  - css
params:
  type: object
  required:
    - artifact
    - css_generation_plan
    - design_tokens
  properties:
    artifact:
      $ref: ../schemas.yml#/CssArtifactPlan
    css_generation_plan:
      $ref: ../schemas.yml#/CssGenerationPlan
    design_tokens:
      path: $DESIGNBOOK_DATA/design-system/design-tokens.yml
      workflow: tokens
      type: object
result:
  type: object
  required:
    - generate-jsonata
  properties:
    generate-jsonata:
      path: '{{ artifact.jsonata_path }}'
      $ref: ../schemas.yml#/Jsonata
---

# Generate JSONata Expression

Generate one `.jsonata` expression file per planned CSS artifact. The expression transforms `design-tokens.yml` into the artifact's target CSS file.

Read the `jsonata-template` blueprint for the expression format. Use the current `artifact` values for the token path, CSS prefix, wrapper, JSONata destination, and relative `@config.output` path.

The generated JSONata source must:

- keep `input` relative to the JSONata file's location
- use `artifact.config_output_path` as the `@config.output`
- preserve the active framework's mapping semantics from the blueprint

When `css_generation_plan.jsonata.strategy` is:

- `create` — write a fresh JSONata file for every artifact
- `refresh` — overwrite the existing JSONata file in place using the current artifact plan
- `reuse` — keep the existing JSONata file content if it already exists at `artifact.jsonata_path`; only regenerate missing files

If a reused JSONata file already exists and still matches the current artifact plan, submit that file unchanged as the task result instead of inventing a new variant.

```

### task:generate-css (task, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/skills/css-generate/tasks/generate-css.md)
```
---
title: "Generate CSS"
trigger:
  steps: [generate-css]
domain: [css]
params:
  type: object
  required: [css_generation_plan, design_tokens]
  properties:
    css_generation_plan:
      $ref: ../schemas.yml#/CssGenerationPlan
    design_tokens:
      path: $DESIGNBOOK_DATA/design-system/design-tokens.yml
      workflow: tokens
      type: object
---

# Generate CSS — Execute JSONata

Run the `.jsonata` expression files listed in `css_generation_plan.jsonata.artifacts`. Each file remains self-contained, and its embedded `@config` block specifies the relative input and output paths to use.

If the plan reuses existing JSONata files, execute those in place. If no JSONata artifacts are planned, stop and report that there was nothing to generate.

Report per artifact CSS output: file path and count of `--` custom property declarations. Flag any planned output that is empty or missing as error.

Execute the artifacts in plan order. For every artifact:

1. Resolve `artifact.jsonata_path`
2. Read the embedded `@config`
3. Run the JSONata transform against `design-tokens.yml`
4. Verify that the produced file lands at `artifact.css_path`

Treat any mismatch between the planned output path and the JSONata `@config.output` as an error in the run.

```

### task:compile-css (task, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook-css-tailwind/tasks/compile-css.md)
````
---
name: designbook-css:compile-css
title: "Compile CSS"
trigger:
  steps: [compile-css]
filter:
  frameworks.css: tailwind
result:
  type: object
  required: [compiled-css]
  properties:
    compiled-css:
      path: "$DESIGNBOOK_CSS_DIR/app.css"
      $ref: ../../designbook/skills/css-generate/schemas.yml#/CompiledCss
---

# Compile CSS

Compile the app stylesheet to a real file so token `@theme` variables are
emitted to `:root` (the source uses Tailwind at-rules a browser cannot resolve).

Run:

```bash
npx @tailwindcss/cli -i "$DESIGNBOOK_CSS_APP" -o "$DESIGNBOOK_CSS_DIR/app.css" --minify
```

The output is the input both for the `guard-css` probe and for any
consumer that needs a compiled stylesheet on disk.

## Font paths

Compiled CSS must resolve each local font URL from the compiled output directory.
Tailwind CLI preserves URLs from imported stylesheets; after compilation, rebase
font URLs using the original font stylesheet location in `css_generation_plan.fonts`.
Do not move or duplicate the font files. Confirm the rebased paths exist before
submitting the compiled stylesheet.

````

### task:guard-css (task, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/skills/css-generate/tasks/guard-css.md)
```
---
name: designbook:css-generate:guard-css
title: "Guard CSS — token + font presence"
trigger:
  steps: [guard-css]
result:
  type: object
  required: [guard-passed]
  properties:
    guard-passed: { type: boolean }
    missing-vars: { type: array, items: { type: string } }
    missing-fonts: { type: array, items: { type: string } }
    unresolved-placeholders:
      type: array
      description: >
        Generated token declarations whose value still contains an alias
        placeholder (a `{…}` segment) that the JSONata transform failed to
        resolve. Each entry is the offending `--var: value;` line.
      items: { type: string }
---

# Guard CSS

Prove every generated token variable and font actually reaches the rendered
frontend. Framework-independent: checks `:root` custom properties and
`document.fonts`, not utility classes.

## Steps

1. **Expected vars** — every `--<name>` declared across the generated token
   files under `$DESIGNBOOK_DIRS_CSS_TOKENS/*.css`, by its full name (e.g.
   `--text-display--weight`). These are what the design system defines and MUST
   resolve; `--tokens` in step 5 hands the directory to the CLI, which collects them.
2. **Unresolved placeholders** — scan the same generated token files for any
   declaration whose value still contains an alias placeholder (a `{…}`
   segment, e.g. `--font-heading: "{primitive.typography.reef}";`). A
   placeholder means the JSONata transform emitted the alias raw instead of
   resolving it — the declaration is syntactically valid but semantically dead
   (an invalid `font-family` silently falls back to serif). Collect each
   offending line into `unresolved-placeholders`.
3. **Expected fonts** — collect each `font-family` name from the generated
   `@font-face` blocks (the prepared font stylesheet) and each family a
   `semantic.typography` token references.
4. **Probe** — write `$DESIGNBOOK_CSS_DIR/_token-probe.html` (no markup) linking
   the compiled css relatively:
   `<!doctype html><html><head><link rel="stylesheet" href="./app.css"></head><body></body></html>`
5. **Inspect** — run the addon to capture the style env of the probe and diff
   against expected (uses `captureStyleEnv` + `collectMissing`):
   `npx storybook-addon-designbook guard-css --probe "$DESIGNBOOK_CSS_DIR/_token-probe.html" --tokens "$DESIGNBOOK_DIRS_CSS_TOKENS" --fonts <comma-list>`
   (CLI prints JSON `{ ok, vars, fonts }`.)
6. **Verdict** — submit `{"guard-passed": true}` only when `ok` AND
   `unresolved-placeholders` is empty. Otherwise FAIL the task; do not mark
   done. Report all three: missing `--vars` (token never reached `:root`, e.g.
   tree-shaken / not generated), missing fonts (no `@font-face` coverage), and
   unresolved placeholders (alias never resolved by the transform).

If Chromium or Playwright is unavailable, attempt to restore the declared browser environment. If the probe still cannot run, block the task with the command failure; an unperformed check cannot pass.

```

### task:generate-index (task, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/skills/css-generate/tasks/generate-index.md)
```
---
title: "Generate Index"
trigger:
  steps: [generate-index]
domain: [css]
params:
  type: object
  required: [css_generation_plan]
  properties:
    css_generation_plan:
      $ref: ../schemas.yml#/CssGenerationPlan
result:
  type: object
  required: [index-css]
  properties:
    index-css:
      path: "{{ css_generation_plan.paths.index_css_path }}"
      $ref: ../schemas.yml#/IndexCss
---

# Generate CSS Token Index

Generate a barrel file source that imports the token CSS files referenced by the current CSS generation plan.

List the planned token CSS outputs, excluding the index file itself, sorted alphabetically. Write one `@import` per file.

Also include `css_generation_plan.fonts.font_css_path` when the font strategy is not `skip`. The generated font stylesheet should participate in the same barrel file when the workspace manages fonts through generated CSS.

All imports must be written relative to the index file location.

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

### ctx:css-mapping (blueprint, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook-css-tailwind/blueprints/css-mapping.md)
````
---
type: css-mapping
name: tailwind
priority: 10
trigger:
  domain: css
filter:
  frameworks.css: tailwind
---

# CSS Mapping — Tailwind v4

Declares all `CssGroup` entries that the css-generate workflow may emit for a
Tailwind v4 project. Each entry maps a dotted token path inside
`design-tokens.yml` to a CSS custom-property `prefix` and a block `wrap`. The
intake task scans the tokens and **only emits groups whose `path` exists and
contains at least one leaf token** (a node carrying `$value`). Missing or
empty paths are skipped silently — no empty `@theme {}` blocks are produced.

```yaml
groups:
  # primitive layer ─ raw values, never used directly in markup
  primitive-color:    { path: primitive.color,             prefix: color,           wrap: "@theme static" }
  primitive-radius:   { path: primitive.radius,            prefix: radius,          wrap: "@theme static" }
  primitive-shadow:   { path: primitive.shadow,            prefix: shadow,          wrap: "@theme static" }
  primitive-spacing:  { path: primitive.spacing,           prefix: spacing,         wrap: "@theme static" }
  primitive-font:     { path: primitive.fontFamily,        prefix: font,            wrap: "@theme static" }
  primitive-text:     { path: primitive.fontSize,          prefix: text,            wrap: "@theme static" }
  primitive-weight:   { path: primitive.fontWeight,        prefix: font-weight,     wrap: "@theme static" }
  primitive-leading:  { path: primitive.lineHeight,        prefix: leading,         wrap: "@theme static" }

  # semantic layer ─ purpose/role tokens, reference primitives via var()
  color:              { path: semantic.color,              prefix: color,           wrap: "@theme static", resolve: var }
  radius:             { path: semantic.radius,             prefix: radius,          wrap: "@theme static", resolve: var }
  shadow:             { path: semantic.shadow,             prefix: shadow,          wrap: "@theme static", resolve: var }
  typography:         { path: semantic.typography,         prefix: text,            wrap: "@theme static", expand: typography }

  # component layer ─ component-specific tokens, often nested deeper
  layout-width:       { path: component.container.max-width, prefix: container,      wrap: "@theme static", resolve: var }
  layout-spacing:     { path: component.section.padding-y,   prefix: layout-spacing, wrap: "@theme static", resolve: var }
  grid:               { path: component.grid.gap,            prefix: grid,           wrap: "@theme static", resolve: var }
```

## Group Naming

The map key (`primitive-color`, `color`, `layout-spacing`, …) becomes the
`CssGroup.group` identifier. It must be a unique, kebab-case name; the
`generate-jsonata` and `generate-css` stages use it for filenames
(`generate-{group}.jsonata`, `{group}.src.css`).

## Path Walking

`CssGroup.path` is a **dotted, possibly hyphen-containing path** inside
`design-tokens.yml` (e.g. `primitive.color`, `component.section.padding-y`).
The `generate-jsonata` template walks this subtree **recursively** and emits
one CSS custom property per leaf node, joining nested keys with `-`:

- `primitive.color.blue.500` → `--color-blue-500`
- `primitive.fontFamily.heading` → `--font-heading`
- `component.section.padding-y.md` → `--layout-spacing-md`
- `component.container.max-width.lg` → `--container-lg`

Keys starting with `$` (DTCG metadata: `$value`, `$type`, `$extensions`) are
always skipped.

## Path Discovery (arbitrary primitive/semantic nesting)

`CssGroup.path` is a **declared, not necessarily literal**, location. A
consuming project is free to group its primitives (or its semantic/component
tokens) under an extra organizational level for its own reasons — e.g.
`primitive.layout.spacing` and `primitive.layout.radius` instead of the flat
`primitive.spacing` / `primitive.radius` shown above, or
`primitive.style.color` and `primitive.style.fontSize` instead of
`primitive.color` / `primitive.fontSize`. Intake resolves each declared path
as follows, **before** deciding whether a group is emitted:

1. **Try the literal path first.** If `path` exists in `design-tokens.yml`
   and contains at least one leaf (`$value`) anywhere in its subtree, use it
   as-is. This keeps every flat, one-level project (the common case, and
   every existing fixture) resolving exactly as before — same path, same
   output, byte-for-byte.
2. **Otherwise, search for it.** Split the declared path into its root axis
   (the first segment: `primitive`, `semantic`, or `component`) and its
   final segment (the group's own name: `color`, `spacing`, `radius`,
   `fontSize`, …, or for a multi-segment component path such as
   `component.section.padding-y`, the tail formed by everything after the
   root). Breadth-first search every descendant of the root axis for a
   subtree whose own key path ends in that final segment/tail **and** that
   contains at least one leaf token. Depth is unconstrained — one extra
   grouping level (`primitive.layout.spacing`) resolves exactly like two
   (`primitive.foo.bar.spacing`) would.
3. **Resolve ties deterministically.** If more than one subtree in the same
   root axis matches (rare — it means the project reused a group name at two
   different nesting levels), prefer the shallowest match; break remaining
   ties alphabetically by full path. This must never require a follow-up
   question — intake decides deterministically and records which path it
   picked.
4. **Record the discovered path**, not the declared one, as the artifact's
   `token_path` (`CssArtifactPlan.token_path`). `generate-jsonata` always
   walks `token_path`, so the discovery step is the only place nesting depth
   is ever reasoned about; the template itself is unchanged and already
   depth-agnostic *below* whatever root it is told to start from.
5. **Still skip silently if nothing matches.** If no subtree anywhere under
   the root axis ends in the group's final segment and carries a leaf, the
   group is skipped exactly as documented above — this is unchanged, and
   still produces no empty `@theme {}` block.

This makes `path` a **discovery key** for the group's identity (which
namespace and which final name), not a hard requirement on exactly how many
levels separate it from the root.

## Modifiers

| Field           | Effect |
|-----------------|--------|
| `resolve: var`  | DTCG references (`{primitive.color.blue.900}`) are emitted as `var(--<prefix>-<flattened-ref>)` instead of being expanded to the final value. Use for the semantic layer when it should re-reference primitives at runtime. |
| `expand: typography` | Each composite `$type: typography` token expands into three CSS custom properties: `--<prefix>-<role>`, `--<prefix>-<role>--font-weight`, `--<prefix>-<role>--line-height`. The `fontFamily` sub-value is omitted (it is already covered by the `primitive-font` group). |

## Tailwind v4 Namespace Compatibility

Tailwind v4 auto-generates utility classes for the standard namespaces
`--color-*`, `--text-*`, `--font-*`, `--font-weight-*`, `--leading-*`,
`--spacing-*`, `--radius-*`, `--shadow-*`, and `--container-*`. Non-standard
prefixes (`--layout-spacing-*`, `--grid-*`) do not auto-generate utilities and
must be referenced via `var()` in markup or `@utility` rules.

## Theme / Mode Overrides

`design-tokens.yml` may carry a top-level `themes:` map. Each key under it
(`themes.cozy`, `themes.dark`, `themes.hyperstructure`, …) is an **override
tree** shaped exactly like the base tree — its leaves live under the same
kind of path a `groups:` row already describes (`primitive.*`,
`semantic.*`, `component.*`) — but it carries only the tokens that differ
for that theme/mode, not a full copy of the design system.

Intake enumerates theme overrides in a **second pass**, after resolving the
base `groups:` artifacts:

1. For every key `<name>` under `themes.*`, and for every declared
   `groups:` row, run the same [Path Discovery](#path-discovery-arbitrary-primitivesemantic-nesting)
   algorithm scoped to `themes.<name>` as the search root instead of the
   top-level document. E.g. for the `spacing` group (declared path
   `primitive.spacing`), look for a subtree under `themes.cozy` ending in
   `spacing` — whether that is `themes.cozy.primitive.spacing` (flat) or
   `themes.cozy.primitive.layout.spacing` (nested, matching whatever depth
   the base tree itself uses for that project).
2. Emit one override artifact per `(group, theme)` pair that actually has a
   matching, non-empty subtree. Skip pairs with no match — a theme need not
   override every group. The artifact's group id is `<group>-theme-<name>`
   (matches the existing `generate-color-theme-hyperstructure.jsonata`
   naming already produced by this workflow).
3. The override artifact's CSS uses the **same prefix** as its base group,
   but wraps the declarations in a selector block instead of `@theme` — see
   the `jsonata-template` blueprint's *Theme Override Expression Template*.

### Selector attribute derivation

The attribute name and value wrapping a theme's overrides are derived from
the theme node, in this documented order — never guessed ad hoc at
generation time:

1. **Explicit metadata wins.** If `themes.<name>.$extensions.designbook.axis`
   is set, the attribute is `data-<axis>` and the value is
   `themes.<name>.$extensions.designbook.value` if present, otherwise
   `<name>` itself. This is the escape hatch for a project that wants a
   specific attribute/value pair without relying on the heuristics below.
2. **Dark mode.** If `themes.<name>.$extensions.darkMode: true`, the
   attribute is `data-mode` and the value is `dark`. Also emit the
   `prefers-color-scheme: dark` media-query companion block described in
   the template (unchanged from the existing behavior).
3. **Layout/density axis.** If every override this theme contributes
   resolves under a `primitive.*` root (i.e. the theme only re-tunes raw
   scale values such as spacing/radius, not semantic color roles — this is
   the `themes.cozy` shape), the attribute is `data-layout` and the value is
   `<name>`.
4. **Default — alternate palette/theme.** Otherwise (the theme overrides
   `semantic.*` and/or `component.*` values, e.g. an alternate brand
   palette), the attribute is `data-theme` and the value is `<name>`. This
   is the pre-existing, only previously-supported shape
   (`themes.hyperstructure`, `themes.technical-blueprint` in the
   `drupal-stitch` fixture) and stays byte-identical: neither fixture theme
   sets `$extensions.axis` or `darkMode`, and both override
   `semantic.color`, so both still resolve to rule 4 exactly as they do
   today.

## Adding a New Group

To support a new token area, add a row to `groups:` with a unique kebab-case
key, the dotted token path, the desired CSS prefix, and the block wrap. The
path is a discovery key (see above), so it does not need to match the exact
nesting depth of every consuming project. If no subtree anywhere under the
root axis ends in that path's final segment and carries a leaf token, intake
skips the row — adding rows is safe and non-breaking.

````

### ctx:jsonata-template (blueprint, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook-css-tailwind/blueprints/jsonata-template.md)
````
---
type: jsonata-template
name: tailwind
priority: 10
trigger:
  steps: [generate-jsonata]
filter:
  frameworks.css: tailwind
---

# JSONata Expression Template — Tailwind v4

Template for generating `.jsonata` expressions that transform
`design-tokens.yml` into CSS token files. The expression walks the configured
token subtree **recursively**, flattens nested keys into dash-separated CSS
variable names, skips DTCG metadata (`$value`, `$type`, `$extensions`, …), and
emits `$value` verbatim. `fontFamily` source values must already be CSS-valid
(quoted multi-word names, comma-separated fallbacks); the template does not
post-process them.

The leaf-emit branch has three variants depending on the `CssGroup` flags:

| Variant         | Condition           | Behavior |
|-----------------|---------------------|----------|
| Default         | no `resolve`/`expand` | Emit `--<prefix>-<flat>: <value>;` |
| Var-resolve     | `resolve: var`      | DTCG references → `var(--<prefix>-<flat-ref>)` |
| Typography-expand | `expand: typography` | Composite `$type: typography` → 3 properties (size/weight/line-height) |

## CSS Value Normalization

Emit hexadecimal color literals in lowercase so Stylelint/Prettier accepts the generated CSS. Preserve font-family case. Decimal values must include
a leading zero so formatter/stylelint validation passes:

- `.1` → `0.1`
- `-.25` → `-0.25`

## @config Block

The `@config` block uses paths relative to the `.jsonata` file. Intake chooses the final target directories; the `generate-jsonata` task passes the artifact's relative output path into this template.

```jsonata
/** @config
 {
   "input": "../design-system/design-tokens.yml",
   "output": "<config_output_path>"
 }
 */
```

`<config_output_path>` is the artifact's CSS output path relative to the JSONata
file itself (e.g. `../../css/tokens/color.src.css`).

## Default Expression — Recursive Flatten

Use this template when the group has neither `resolve` nor `expand`. It uses
`$lookup`/`$keys` so hyphenated keys (`max-width`, `padding-y`) and arbitrary
nesting depth work without manual quoting.

```jsonata
(
  $normalizeCssValue := function($val) {
    $type($val) = "string"
      ? $replace($val, /(^|\s|:|,|\()(-?)\.(\d)/, function($m) { $m.groups[0] & $m.groups[1] & "0." & $m.groups[2] })
      : $val
  };
  $walk := function($node, $path) {
    $reduce(
      $keys($node),
      function($acc, $k) {
        $substring($k, 0, 1) != "$" ? (
          $v := $lookup($node, $k);
          $sub := $path = "" ? $k : $path & "-" & $k;
          $exists($v."$value")
            ? $append($acc, "  --<prefix>-" & $sub & ": " & $normalizeCssValue($v."$value") & ";")
            : $append($acc, $walk($v, $sub))
        ) : $acc
      },
      []
    )
  };
  $node := $reduce($split("<path>", "."), function($a, $s) { $lookup($a, $s) }, $$);
  $lines := $walk($node, "");
  $count($lines) > 0
    ? "<wrap> {\n" & $join($lines, "\n") & "\n}\n"
    : ""
)
```

Substitute:
- `<path>` — `CssGroup.path` (e.g. `primitive.color`, `component.section.padding-y`)
- `<prefix>` — `CssGroup.prefix` (e.g. `color`, `layout-spacing`)
- `<wrap>` — `CssGroup.wrap` (e.g. `@theme`)

## Var-Resolution Expression (`resolve: var`)

When the group should re-reference primitives via `var()` instead of expanding
them, replace the leaf-emit branch. The resolver translates the second segment
of the DTCG ref (the primitive type) to its CSS prefix, so refs work even when
the consuming group's prefix differs:

```jsonata
$normalizeCssValue := function($val) {
  $type($val) = "string"
    ? $replace($val, /(^|\s|:|,|\()(-?)\.(\d)/, function($m) { $m.groups[0] & $m.groups[1] & "0." & $m.groups[2] })
    : $val
};
$exists($v."$value") ? (
  $val := $v."$value";
  $resolved := $substring($val, 0, 1) = "{" ? (
    $ref := $replace($replace($val, "{", ""), "}", "");
    $parts := $split($ref, ".");
    $type := $parts[1];
    $primPrefix := $type = "fontFamily" ? "font"
      : $type = "fontSize" ? "text"
      : $type = "fontWeight" ? "font-weight"
      : $type = "lineHeight" ? "leading"
      : $type;
    "var(--" & $primPrefix & "-" & $join($filter($parts, function($p, $i) { $i >= 2 }), "-") & ")"
  ) : $normalizeCssValue($val);
  $append($acc, "  --<prefix>-" & $sub & ": " & $resolved & ";")
)
: $append($acc, $walk($v, $sub))
```

The reference `{primitive.color.blue.900}` becomes `var(--color-blue-900)`
and `{primitive.spacing.6}` becomes `var(--spacing-6)`. The first two segments
are dropped; the second segment selects the primitive layer's prefix
(`color`, `spacing`, `radius`, `text`, `font`, `font-weight`, `leading`).

## Composite Typography Expansion (`expand: typography`)

When the group expands composite `$type: typography` tokens, use a
single-level iteration (composites are flat under the configured path):

Composite sub-values are typically DTCG refs (e.g.
`{primitive.fontSize.xl}`) and must be resolved to `var()` before emission —
unresolved braces produce invalid CSS:

```jsonata
(
  $normalizeCssValue := function($val) {
    $type($val) = "string"
      ? $replace($val, /(^|\s|:|,|\()(-?)\.(\d)/, function($m) { $m.groups[0] & $m.groups[1] & "0." & $m.groups[2] })
      : $val
  };
  $resolve := function($val) {
    $substring($val, 0, 1) = "{" ? (
      $ref := $replace($replace($val, "{", ""), "}", "");
      $parts := $split($ref, ".");
      $type := $parts[1];
      $primPrefix := $type = "fontFamily" ? "font"
        : $type = "fontSize" ? "text"
        : $type = "fontWeight" ? "font-weight"
        : $type = "lineHeight" ? "leading"
        : $type;
      "var(--" & $primPrefix & "-" & $join($filter($parts, function($p, $i) { $i >= 2 }), "-") & ")"
    ) : $normalizeCssValue($val)
  };
  $node := $reduce($split("<path>", "."), function($a, $s) { $lookup($a, $s) }, $$);
  $entries := $each($node, function($v, $k) {
    $substring($k, 0, 1) != "$" and $v."$type" = "typography" ? (
      $val := $v."$value";
      "  --<prefix>-" & $k & ": " & $resolve($val.fontSize) & ";\n" &
      "  --<prefix>-" & $k & "--font-weight: " & $resolve($val.fontWeight) & ";\n" &
      "  --<prefix>-" & $k & "--line-height: " & $resolve($val.lineHeight) & ";"
    )
  });
  $lines := $filter($entries, function($e) { $e != null });
  $count($lines) > 0
    ? "<wrap> {\n" & $join($lines, "\n") & "\n}\n"
    : ""
)
```

The `fontFamily` sub-value is intentionally omitted — it is already covered
by the `primitive-font` group.

## Theme Override Expression Template

For themes declared in the `themes:` section of `design-tokens.yml`, use an
attribute selector instead of `@theme`, emitted **unlayered** (no `@layer`
wrapper). The base group it overrides is produced by Tailwind's own
`@theme static` directive, which compiles to an unlayered `:root,:host{...}`
block — CSS's cascade gives ANY unlayered declaration priority over ANY
layered declaration regardless of selector specificity or source order, so a
layered override can never win against an unlayered base. Emitting the
override unlayered keeps both sides in the same layer relationship, and the
attribute selector then wins on ordinary cascade rules: higher specificity
than `:root,:host`, and later in source order. The input is
the same `design-tokens.yml`; the expression navigates to
`$$.themes.<name>.<resolved_path>`, where `<resolved_path>` is whatever path
the `css-mapping` blueprint's Path Discovery step resolved for this
`(group, theme)` pair (e.g. `semantic.color`, or a nested
`primitive.layout.spacing` on a project that groups its primitives that
way — the override lives under the same depth as the base group it
overrides). The attribute name (`<attr>`) and value (`<attr_value>`) come
from the `css-mapping` blueprint's *Selector attribute derivation* rules
(`data-theme`/`<name>` by default — the pre-existing, only previously
supported shape — `data-mode`/`dark` for dark-mode themes, `data-layout`/
`<name>` for primitive-only density themes, or an explicit
`$extensions.designbook.axis` override). The walk below reuses the same
recursive, depth-agnostic `$walk` helper as the Default Expression so a
nested override subtree flattens exactly the way the base group would.

### Standard Theme

```jsonata
(
  $normalizeCssValue := function($val) {
    $type($val) = "string"
      ? $replace($val, /(^|\s|:|,|\()(-?)\.(\d)/, function($m) { $m.groups[0] & $m.groups[1] & "0." & $m.groups[2] })
      : $val
  };
  $walk := function($node, $path) {
    $reduce(
      $keys($node),
      function($acc, $k) {
        $substring($k, 0, 1) != "$" ? (
          $v := $lookup($node, $k);
          $sub := $path = "" ? $k : $path & "-" & $k;
          $exists($v."$value")
            ? $append($acc, "    --<prefix>-" & $sub & ": " & $normalizeCssValue($v."$value") & ";")
            : $append($acc, $walk($v, $sub))
        ) : $acc
      },
      []
    )
  };
  $node := $reduce($split("<resolved_path>", "."), function($a, $s) { $lookup($a, $s) }, $$.themes."<name>");
  $lines := $walk($node, "");
  $count($lines) > 0
    ? "[<attr>=\"<attr_value>\"] {\n" & $join($lines, "\n") & "\n}\n"
    : ""
)
```

For the pre-existing shape (a `semantic.color` override with no
`$extensions` metadata), `<resolved_path>` is `semantic.color`, `<attr>` is
`data-theme` and `<attr_value>` is `<name>` — this reproduces the previous,
non-generalized expression byte-for-byte.

### Dark Mode Theme

If the theme has `$extensions.darkMode: true`, the derivation rule selects
`<attr> = data-mode` / `<attr_value> = dark`, and the expression outputs
**both** a `prefers-color-scheme` media query and the `data-mode` selector:

```jsonata
(
  $normalizeCssValue := function($val) {
    $type($val) = "string"
      ? $replace($val, /(^|\s|:|,|\()(-?)\.(\d)/, function($m) { $m.groups[0] & $m.groups[1] & "0." & $m.groups[2] })
      : $val
  };
  $walk := function($node, $path) {
    $reduce(
      $keys($node),
      function($acc, $k) {
        $substring($k, 0, 1) != "$" ? (
          $v := $lookup($node, $k);
          $sub := $path = "" ? $k : $path & "-" & $k;
          $exists($v."$value")
            ? $append($acc, "    --<prefix>-" & $sub & ": " & $normalizeCssValue($v."$value") & ";")
            : $append($acc, $walk($v, $sub))
        ) : $acc
      },
      []
    )
  };
  $theme := $$.themes."<name>";
  $node := $reduce($split("<resolved_path>", "."), function($a, $s) { $lookup($a, $s) }, $theme);
  $lines := $walk($node, "");
  $block := $join($lines, "\n");
  $dark := $theme."$extensions".darkMode;
  $darkBlock := $dark ? "@media (prefers-color-scheme: dark) {\n  :root {\n" & $block & "\n  }\n}\n\n" : "";
  $darkBlock & "[<attr>=\"<attr_value>\"] {\n" & $block & "\n}\n"
)
```

Substitute:
- `<name>` — the theme's key under `themes:` (e.g. `cozy`, `dark`, `hyperstructure`).
- `<prefix>` — the base group's `CssGroup.prefix` (unchanged from the group it overrides).
- `<resolved_path>` — the path discovered under `themes.<name>` for this group (see the `css-mapping` blueprint's Path Discovery and Theme / Mode Overrides sections).
- `<attr>` / `<attr_value>` — from the Selector attribute derivation rules.

### @config Block for Theme Expressions

Theme expressions use the same `design-tokens.yml` as input:

```jsonata
/** @config
 {
   "input": "../design-system/design-tokens.yml",
   "output": "<theme_config_output_path>"
 }
 */
```

````

## Steps

### Step: prepare-fonts
Context: [ctx:cli-surface, ctx:css-mapping]

- [x] prepare-fonts — fonts (reused)

  Instruction: task:prepare-fonts

  #### Params
  ```yaml
  css_generation_plan:
    framework: tailwind
    mode: refresh
    reasons:
      - 'Adds the component-motion group: the durations of component.signpost become the animate-signpost-* utilities, with their @keyframes. Every other transform and token CSS file is reused unchanged.'
    paths:
      jsonata_dir: designbook/designbook-css-tailwind
      tokens_dir: css/tokens
      fonts_dir: css/fonts
      font_css_path: css/tokens/google-fonts.src.css
      index_css_path: css/tokens/index.src.css
    jsonata:
      strategy: create
      existing_files:
        - designbook/designbook-css-tailwind/generate-color-theme-dark.jsonata
        - designbook/designbook-css-tailwind/generate-color.jsonata
        - designbook/designbook-css-tailwind/generate-component-sizing.jsonata
        - designbook/designbook-css-tailwind/generate-grid.jsonata
        - designbook/designbook-css-tailwind/generate-layout-narrow.jsonata
        - designbook/designbook-css-tailwind/generate-layout-prose.jsonata
        - designbook/designbook-css-tailwind/generate-layout-spacing.jsonata
        - designbook/designbook-css-tailwind/generate-layout-width.jsonata
        - designbook/designbook-css-tailwind/generate-primitive-color.jsonata
        - designbook/designbook-css-tailwind/generate-primitive-focus-ring.jsonata
        - designbook/designbook-css-tailwind/generate-primitive-font.jsonata
        - designbook/designbook-css-tailwind/generate-primitive-leading.jsonata
        - designbook/designbook-css-tailwind/generate-primitive-radius-theme-cozy.jsonata
        - designbook/designbook-css-tailwind/generate-primitive-radius.jsonata
        - designbook/designbook-css-tailwind/generate-primitive-spacing-theme-cozy.jsonata
        - designbook/designbook-css-tailwind/generate-primitive-spacing.jsonata
        - designbook/designbook-css-tailwind/generate-primitive-text.jsonata
        - designbook/designbook-css-tailwind/generate-primitive-tracking.jsonata
        - designbook/designbook-css-tailwind/generate-primitive-weight.jsonata
        - designbook/designbook-css-tailwind/generate-semantic-radius.jsonata
        - designbook/designbook-css-tailwind/generate-semantic-shadow.jsonata
        - designbook/designbook-css-tailwind/generate-semantic-spacing.jsonata
        - designbook/designbook-css-tailwind/generate-semantic-transition.jsonata
        - designbook/designbook-css-tailwind/generate-typography.jsonata
      artifacts:
        - group: component-motion
          prefix: animate
          wrap: '@theme static'
          token_path: component.signpost
          jsonata_path: designbook/designbook-css-tailwind/generate-component-motion.jsonata
          css_path: css/tokens/component-motion.src.css
          config_output_path: ../../css/tokens/component-motion.src.css
    fonts:
      strategy: reuse
      existing: true
      fonts_dir: css/fonts
      font_css_path: css/tokens/google-fonts.src.css
  design_tokens:
    component:
      signpost:
        turn:
          $value: 3.2s
          $type: duration
          $description: One full turn of a signpost board while the way is being looked for.
        nod:
          $value: 1.2s
          $type: duration
          $description: One nod of the signpost board that has found its direction.
  ```

  #### Contract
  ```yaml
  outputs:
    google-fonts-css:
      required: true
      schema:
        $ref: '#/definitions/GoogleFontsCss'
      submission: data
      validators: []
      path: css/tokens/google-fonts.src.css
  ```

  #### Results
  <!-- done -->

### Step: generate-jsonata
Context: [ctx:cli-surface, ctx:jsonata-template, ctx:css-mapping]

- [x] generate-jsonata — component-motion

  Instruction: task:generate-jsonata

  #### Params
  ```yaml
  artifact:
    group: component-motion
    prefix: animate
    wrap: '@theme static'
    token_path: component.signpost
    jsonata_path: designbook/designbook-css-tailwind/generate-component-motion.jsonata
    css_path: css/tokens/component-motion.src.css
    config_output_path: ../../css/tokens/component-motion.src.css
  css_generation_plan:
    framework: tailwind
    mode: refresh
    reasons:
      - 'Adds the component-motion group: the durations of component.signpost become the animate-signpost-* utilities, with their @keyframes. Every other transform and token CSS file is reused unchanged.'
    paths:
      jsonata_dir: designbook/designbook-css-tailwind
      tokens_dir: css/tokens
      fonts_dir: css/fonts
      font_css_path: css/tokens/google-fonts.src.css
      index_css_path: css/tokens/index.src.css
    jsonata:
      strategy: create
      existing_files:
        - designbook/designbook-css-tailwind/generate-color-theme-dark.jsonata
        - designbook/designbook-css-tailwind/generate-color.jsonata
        - designbook/designbook-css-tailwind/generate-component-sizing.jsonata
        - designbook/designbook-css-tailwind/generate-grid.jsonata
        - designbook/designbook-css-tailwind/generate-layout-narrow.jsonata
        - designbook/designbook-css-tailwind/generate-layout-prose.jsonata
        - designbook/designbook-css-tailwind/generate-layout-spacing.jsonata
        - designbook/designbook-css-tailwind/generate-layout-width.jsonata
        - designbook/designbook-css-tailwind/generate-primitive-color.jsonata
        - designbook/designbook-css-tailwind/generate-primitive-focus-ring.jsonata
        - designbook/designbook-css-tailwind/generate-primitive-font.jsonata
        - designbook/designbook-css-tailwind/generate-primitive-leading.jsonata
        - designbook/designbook-css-tailwind/generate-primitive-radius-theme-cozy.jsonata
        - designbook/designbook-css-tailwind/generate-primitive-radius.jsonata
        - designbook/designbook-css-tailwind/generate-primitive-spacing-theme-cozy.jsonata
        - designbook/designbook-css-tailwind/generate-primitive-spacing.jsonata
        - designbook/designbook-css-tailwind/generate-primitive-text.jsonata
        - designbook/designbook-css-tailwind/generate-primitive-tracking.jsonata
        - designbook/designbook-css-tailwind/generate-primitive-weight.jsonata
        - designbook/designbook-css-tailwind/generate-semantic-radius.jsonata
        - designbook/designbook-css-tailwind/generate-semantic-shadow.jsonata
        - designbook/designbook-css-tailwind/generate-semantic-spacing.jsonata
        - designbook/designbook-css-tailwind/generate-semantic-transition.jsonata
        - designbook/designbook-css-tailwind/generate-typography.jsonata
      artifacts:
        - group: component-motion
          prefix: animate
          wrap: '@theme static'
          token_path: component.signpost
          jsonata_path: designbook/designbook-css-tailwind/generate-component-motion.jsonata
          css_path: css/tokens/component-motion.src.css
          config_output_path: ../../css/tokens/component-motion.src.css
    fonts:
      strategy: reuse
      existing: true
      fonts_dir: css/fonts
      font_css_path: css/tokens/google-fonts.src.css
  design_tokens:
    component:
      signpost:
        turn:
          $value: 3.2s
          $type: duration
          $description: One full turn of a signpost board while the way is being looked for.
        nod:
          $value: 1.2s
          $type: duration
          $description: One nod of the signpost board that has found its direction.
  ```

  #### Contract
  ```yaml
  outputs:
    generate-jsonata:
      required: true
      schema:
        $ref: '#/definitions/Jsonata'
      submission: data
      validators: []
      path: designbook/designbook-css-tailwind/generate-component-motion.jsonata
  ```

  #### Results
  <!-- done -->

### Step: generate-css
Context: [ctx:cli-surface, ctx:css-mapping]

- [x] generate-css — tokens css

  Instruction: task:generate-css

  #### Params
  ```yaml
  css_generation_plan:
    framework: tailwind
    mode: refresh
    reasons:
      - 'Adds the component-motion group: the durations of component.signpost become the animate-signpost-* utilities, with their @keyframes. Every other transform and token CSS file is reused unchanged.'
    paths:
      jsonata_dir: designbook/designbook-css-tailwind
      tokens_dir: css/tokens
      fonts_dir: css/fonts
      font_css_path: css/tokens/google-fonts.src.css
      index_css_path: css/tokens/index.src.css
    jsonata:
      strategy: create
      existing_files:
        - designbook/designbook-css-tailwind/generate-color-theme-dark.jsonata
        - designbook/designbook-css-tailwind/generate-color.jsonata
        - designbook/designbook-css-tailwind/generate-component-sizing.jsonata
        - designbook/designbook-css-tailwind/generate-grid.jsonata
        - designbook/designbook-css-tailwind/generate-layout-narrow.jsonata
        - designbook/designbook-css-tailwind/generate-layout-prose.jsonata
        - designbook/designbook-css-tailwind/generate-layout-spacing.jsonata
        - designbook/designbook-css-tailwind/generate-layout-width.jsonata
        - designbook/designbook-css-tailwind/generate-primitive-color.jsonata
        - designbook/designbook-css-tailwind/generate-primitive-focus-ring.jsonata
        - designbook/designbook-css-tailwind/generate-primitive-font.jsonata
        - designbook/designbook-css-tailwind/generate-primitive-leading.jsonata
        - designbook/designbook-css-tailwind/generate-primitive-radius-theme-cozy.jsonata
        - designbook/designbook-css-tailwind/generate-primitive-radius.jsonata
        - designbook/designbook-css-tailwind/generate-primitive-spacing-theme-cozy.jsonata
        - designbook/designbook-css-tailwind/generate-primitive-spacing.jsonata
        - designbook/designbook-css-tailwind/generate-primitive-text.jsonata
        - designbook/designbook-css-tailwind/generate-primitive-tracking.jsonata
        - designbook/designbook-css-tailwind/generate-primitive-weight.jsonata
        - designbook/designbook-css-tailwind/generate-semantic-radius.jsonata
        - designbook/designbook-css-tailwind/generate-semantic-shadow.jsonata
        - designbook/designbook-css-tailwind/generate-semantic-spacing.jsonata
        - designbook/designbook-css-tailwind/generate-semantic-transition.jsonata
        - designbook/designbook-css-tailwind/generate-typography.jsonata
      artifacts:
        - group: component-motion
          prefix: animate
          wrap: '@theme static'
          token_path: component.signpost
          jsonata_path: designbook/designbook-css-tailwind/generate-component-motion.jsonata
          css_path: css/tokens/component-motion.src.css
          config_output_path: ../../css/tokens/component-motion.src.css
    fonts:
      strategy: reuse
      existing: true
      fonts_dir: css/fonts
      font_css_path: css/tokens/google-fonts.src.css
  design_tokens:
    component:
      signpost:
        turn:
          $value: 3.2s
          $type: duration
          $description: One full turn of a signpost board while the way is being looked for.
        nod:
          $value: 1.2s
          $type: duration
          $description: One nod of the signpost board that has found its direction.
  ```

  #### Contract
  ```yaml
  outputs: {}
  ```

  #### Results
  <!-- done -->

### Step: compile-css
Context: [ctx:cli-surface]

- [x] compile-css — app css

  Instruction: task:compile-css

  #### Params
  ```yaml
  ```

  #### Contract
  ```yaml
  outputs:
    compiled-css:
      required: true
      schema:
        $ref: '#/definitions/CompiledCss'
      submission: data
      validators: []
      path: /var/www/html/web/themes/custom/bb_theme/css/app.css
      glob: /var/www/html/web/themes/custom/bb_theme/css/app.css
  ```

  #### Results
  <!-- done -->

### Step: guard-css
Context: [ctx:cli-surface]

- [x] guard-css — guard

  Instruction: task:guard-css

  #### Params
  ```yaml
  ```

  #### Contract
  ```yaml
  outputs:
    guard-passed:
      required: true
      schema:
        type: boolean
      submission: data
      validators: []
    missing-vars:
      required: false
      schema:
        type: array
        items:
          type: string
      submission: data
      validators: []
    missing-fonts:
      required: false
      schema:
        type: array
        items:
          type: string
      submission: data
      validators: []
    unresolved-placeholders:
      required: false
      schema:
        type: array
        description: |
          Generated token declarations whose value still contains an alias placeholder (a `{…}` segment) that the JSONata transform failed to resolve. Each entry is the offending `--var: value;` line.
        items:
          type: string
      submission: data
      validators: []
  ```

  #### Results
  <!-- done -->

### Step: generate-index
Context: [ctx:cli-surface, ctx:css-mapping]

- [x] generate-index — index

  Instruction: task:generate-index

  #### Params
  ```yaml
  css_generation_plan:
    framework: tailwind
    mode: refresh
    reasons:
      - 'Adds the component-motion group: the durations of component.signpost become the animate-signpost-* utilities, with their @keyframes. Every other transform and token CSS file is reused unchanged.'
    paths:
      jsonata_dir: designbook/designbook-css-tailwind
      tokens_dir: css/tokens
      fonts_dir: css/fonts
      font_css_path: css/tokens/google-fonts.src.css
      index_css_path: css/tokens/index.src.css
    jsonata:
      strategy: create
      existing_files:
        - designbook/designbook-css-tailwind/generate-color-theme-dark.jsonata
        - designbook/designbook-css-tailwind/generate-color.jsonata
        - designbook/designbook-css-tailwind/generate-component-sizing.jsonata
        - designbook/designbook-css-tailwind/generate-grid.jsonata
        - designbook/designbook-css-tailwind/generate-layout-narrow.jsonata
        - designbook/designbook-css-tailwind/generate-layout-prose.jsonata
        - designbook/designbook-css-tailwind/generate-layout-spacing.jsonata
        - designbook/designbook-css-tailwind/generate-layout-width.jsonata
        - designbook/designbook-css-tailwind/generate-primitive-color.jsonata
        - designbook/designbook-css-tailwind/generate-primitive-focus-ring.jsonata
        - designbook/designbook-css-tailwind/generate-primitive-font.jsonata
        - designbook/designbook-css-tailwind/generate-primitive-leading.jsonata
        - designbook/designbook-css-tailwind/generate-primitive-radius-theme-cozy.jsonata
        - designbook/designbook-css-tailwind/generate-primitive-radius.jsonata
        - designbook/designbook-css-tailwind/generate-primitive-spacing-theme-cozy.jsonata
        - designbook/designbook-css-tailwind/generate-primitive-spacing.jsonata
        - designbook/designbook-css-tailwind/generate-primitive-text.jsonata
        - designbook/designbook-css-tailwind/generate-primitive-tracking.jsonata
        - designbook/designbook-css-tailwind/generate-primitive-weight.jsonata
        - designbook/designbook-css-tailwind/generate-semantic-radius.jsonata
        - designbook/designbook-css-tailwind/generate-semantic-shadow.jsonata
        - designbook/designbook-css-tailwind/generate-semantic-spacing.jsonata
        - designbook/designbook-css-tailwind/generate-semantic-transition.jsonata
        - designbook/designbook-css-tailwind/generate-typography.jsonata
      artifacts:
        - group: component-motion
          prefix: animate
          wrap: '@theme static'
          token_path: component.signpost
          jsonata_path: designbook/designbook-css-tailwind/generate-component-motion.jsonata
          css_path: css/tokens/component-motion.src.css
          config_output_path: ../../css/tokens/component-motion.src.css
    fonts:
      strategy: reuse
      existing: true
      fonts_dir: css/fonts
      font_css_path: css/tokens/google-fonts.src.css
  ```

  #### Contract
  ```yaml
  outputs:
    index-css:
      required: true
      schema:
        $ref: '#/definitions/IndexCss'
      submission: data
      validators: []
      path: css/tokens/index.src.css
  ```

  #### Results
  <!-- done -->

