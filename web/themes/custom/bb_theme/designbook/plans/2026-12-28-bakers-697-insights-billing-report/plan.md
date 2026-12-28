# Plan: design-screen
<!-- digest: 1d9e231d3f63507d0546f3f1a589a8d6dab19a0a43fa45787d71ed4ab6755711 -->

## Schemas
```yaml
definitions:
  ComponentPropsSchema:
    type: object
    title: Component props JSON Schema
    description: |
      JSON Schema object describing the component's props. Reuses SDC's native prop representation. Extra JSON Schema keywords (items, $defs, and similar) are allowed on this object. The empty contract is `{type: object, properties: {}, required: [], additionalProperties: false}`.
    required:
      - type
      - properties
      - required
      - additionalProperties
    additionalProperties: true
    properties:
      type:
        const: object
        description: Props are always a JSON Schema object.
      properties:
        type: object
        description: Per-prop JSON Schema, including item/property schemas for collections.
        additionalProperties: true
      required:
        type: array
        items:
          type: string
        description: Required prop names. Empty when every prop is optional.
      additionalProperties:
        const: false
        description: Unknown props are rejected.
  ComponentSlot:
    type: object
    title: Component slot
    description: One named slot in the component contract.
    required:
      - description
      - required
    properties:
      description:
        type: string
        description: What the slot receives.
        examples:
          - Rendered child entities
          - Heading text
      required:
        type: boolean
        description: Whether the slot must be filled.
  DesignHint:
    type: object
    properties:
      landmark:
        type: string
      rows:
        type: array
        items:
          type: object
          properties:
            bg:
              type: string
            height:
              type: string
            layout:
              type: string
            gap:
              type: string
            padding:
              type: string
            content:
              type: string
      fonts:
        type: object
      interactive:
        type: array
        items:
          type: object
          properties:
            element:
              type: string
            bg:
              type: string
            color:
              type: string
            border_radius:
              type: string
            padding:
              type: string
            box_shadow:
              type: string
      tokens:
        type: object
  Variant:
    type: object
    required:
      - id
    properties:
      id:
        type: string
        pattern: ^[A-Za-z_][A-Za-z0-9_]*$
        description: |
          Variant identifier in snake_case. Used as the story filename segment (`<component>.<id>.story.yml`) and as the key in `.component.yml` `variants:`. Hyphens are forbidden — the segment becomes a JS export name in the generated story (`mark-only` → `export const Mark-only`, a SyntaxError) and must satisfy the same identifier pattern as prop/slot keys.
        examples:
          - main
          - footer
          - vertical
          - horizontal
          - mark_only
      title:
        type: string
        description: Human-readable variant label shown in Storybook.
      description:
        type: string
        description: One-sentence summary of the variant's distinguishing visual or behavioural trait.
  Component:
    type: object
    title: Component
    description: Planned component identity and typed prop/slot contract.
    required:
      - component
      - group
      - props
      - slots
    properties:
      component:
        type: string
        pattern: ^[a-z][a-z0-9_-]*$
        description: |
          Bare component name — NO `provider:` namespace prefix (e.g. `hero`, `content_card`, `active-filters`; never `test_integration_drupal:hero`). Becomes the component directory and file basename (`components/<component>/<component>.component.yml`), so a namespace colon produces an invalid directory and breaks import resolution. The provider namespace is configured separately and is not part of this name.
          A HYPHEN IS ALLOWED, and it was forbidden here by mistake until 2026-09-04. The colon is the hazard this pattern exists for; the hyphen ban was carried over from `Variant.id`, where it IS load-bearing because a variant id becomes a JS export name in the generated story (`mark-only` -> `export const Mark-only`, a SyntaxError). A component name becomes a directory, a file basename and a Storybook TITLE — never a JS identifier — so the same reasoning does not reach it.
          Measured on 2026-09-04, against a theme shipping ten hyphenated components: Drupal's own SDC metadata schema admits `^[a-zA-Z0-9_-]+$`; `ComponentPluginManager` normalises nothing, so `gaia_theme:active-filters` resolves and `gaia_theme:active_filters` raises `ComponentNotFoundException`; and all sixteen stories of those ten rendered in a real browser with zero console errors. The old pattern therefore locked ten working components out of every workflow in this skill, with no defect to show for it.
        examples:
          - hero
          - content_card
          - stage_teaser
          - active-filters
      props:
        $ref: '#/definitions/ComponentPropsSchema'
      slots:
        type: object
        description: |
          Slot contract keyed by slot name. Empty object is a valid empty contract. Each value is a ComponentSlot.
        additionalProperties:
          $ref: '#/definitions/ComponentSlot'
        propertyNames:
          pattern: ^[A-Za-z_][A-Za-z0-9_]*$
      group:
        type: string
        description: Storybook group / directory family for the component.
        examples:
          - layout
          - content
          - navigation
      description:
        type: string
        description: Purpose of the component. Variants and design_hint stay alongside.
      design_hint:
        $ref: '#/definitions/DesignHint'
      variants:
        type: array
        default: []
        items:
          $ref: '#/definitions/Variant'
  PropertyNode:
    type: object
    title: Property Node
    description: One visible element from the captured source. Source-agnostic — a future Figma walker would return the same shape.
    required:
      - id
      - child_ids
      - label
      - kind
      - bbox
      - style
      - source
    properties:
      id:
        type: string
        description: Deterministic node ID. Walker-chosen (DOM uses hash of dom_path + bbox).
        examples:
          - n_8a3f21bc
      parent_id:
        type: string
        description: ID of this node's parent PropertyNode. Absent for the root — walkers MUST omit the key for the root node rather than emit null.
        examples:
          - n_8a3f21bc
      child_ids:
        type: array
        description: Child node IDs in reading / visual order.
        items:
          type: string
      label:
        type: string
        description: Human-readable name. Heading text, layer name, ARIA label, or text content.
        examples:
          - Site Header
          - Buy now
          - Pricing
      kind:
        type: string
        description: Coarse element category — drives consumer reasoning even when specific style fields are missing.
        enum:
          - section
          - container
          - text
          - heading
          - image
          - icon
          - button
          - input
          - link
          - list
          - list-item
          - form
          - media
      role:
        type: string
        description: Normalized semantic role. Strong for DOM (HTML5 landmarks + ARIA). Optional.
        enum:
          - banner
          - navigation
          - main
          - contentinfo
          - search
          - form
          - complementary
          - region
      heading_context:
        type: string
        description: Nearest preceding section / heading text. The strongest source-agnostic anchor for region matching.
        examples:
          - Pricing
          - Frequently asked questions
      bbox:
        type: object
        description: Pixel coordinates relative to the viewport.
        required:
          - x
          - 'y'
          - width
          - height
        properties:
          x:
            type: number
            description: Left edge in px
          'y':
            type: number
            description: Top edge in px
          width:
            type: number
            description: Width in px
          height:
            type: number
            description: Height in px
      text:
        type: string
        description: Visible text content, trimmed, max 200 chars.
      href:
        type: string
        description: Absolute or root-relative URL for link nodes.
      src:
        type: string
        description: Asset URL or path for media nodes.
      alt:
        type: string
        description: Alt text or accessible name.
      style:
        type: object
        title: Curated Style
        description: Source-agnostic curated style block. Walkers map their native properties (CSS computed style, Figma layout/fills/typography) onto this shape.
        required:
          - padding
          - margin
          - background
          - foreground
        properties:
          layout:
            type: string
            description: Layout primitive.
            enum:
              - flex-row
              - flex-col
              - grid
              - stack
              - absolute
              - none
          main_axis_align:
            type: string
            description: Main-axis alignment.
            enum:
              - start
              - center
              - end
              - space-between
              - space-around
              - space-evenly
          cross_axis_align:
            type: string
            description: Cross-axis alignment.
            enum:
              - start
              - center
              - end
              - stretch
              - baseline
          gap:
            type: string
            description: Gap between flex / grid items, normalized in px.
            examples:
              - 16px
              - 8px 24px
          padding:
            type: string
            description: Normalized "<top> <right> <bottom> <left>" or shorthand.
            examples:
              - 0 32 0 32
              - '16'
          margin:
            type: string
            description: Same normalization as padding.
          border:
            type: string
            description: Border shorthand.
            examples:
              - '1px solid #e5e7eb'
          border_radius:
            type: string
            examples:
              - 4px
              - 9999px
          background:
            type: string
            description: Resolved hex color, or url() / image ref.
            examples:
              - '#ffffff'
              - linear-gradient(...)
              - url(/hero.jpg)
          foreground:
            type: string
            description: Text or icon color (resolved hex).
            examples:
              - '#111111'
          font_family:
            type: string
            examples:
              - Inter, sans-serif
          font_size:
            type: string
            examples:
              - 16px
              - 1.125rem
          font_weight:
            type: string
            examples:
              - '400'
              - '600'
          line_height:
            type: string
            examples:
              - '1.5'
              - 24px
              - normal
          letter_spacing:
            type: string
            examples:
              - normal
              - 0.02em
              - 0.5px
          text_transform:
            type: string
            enum:
              - uppercase
              - lowercase
              - capitalize
      source:
        type: object
        title: Source Locator
        description: Walker-specific identification. `locator` is opaque to consumers; `raw` carries the unmapped native data when deep dives are needed.
        required:
          - locator
        properties:
          locator:
            type: string
            description: Walker-defined — DOM path for the URL walker.
            examples:
              - body > header
          raw:
            type: object
            description: Walker-specific extra fields. Opaque to consumers — only loaded when explicitly requested. Keys vary by walker.
            additionalProperties: true
      overrides:
        type: object
        description: |
          Per-breakpoint deviations from the mobile-first base. Each key is a breakpoint name (e.g. `sm`, `xl`); values list what changes at that breakpoint. Absent when the node is identical across breakpoints. Consume as responsive utilities: base `style` → base classes, `overrides.<bp>` → the matching `<bp>:` prefix.
        additionalProperties:
          type: object
          properties:
            hidden:
              type: boolean
              description: Element not rendered at this breakpoint; `false` on a base-hidden node means it is revealed here.
            style:
              type: object
              description: Only the style properties that differ from the base `style` at this breakpoint.
            bbox:
              type: object
              description: Bounding box at this breakpoint when it differs from the base.
              properties:
                x:
                  type: number
                  description: Left edge in px
                'y':
                  type: number
                  description: Top edge in px
                width:
                  type: number
                  description: Width in px
                height:
                  type: number
                  description: Height in px
        examples:
          - xl:
              hidden: false
              style:
                layout: flex-row
  RegionProperties:
    type: object
    title: Region Properties
    description: |
      Authoritative element properties for the region the current task covers.
      Produced by the region-properties code resolver from the rendered DOM.
      When `matched_via !== "none"`, `style` values are ground truth — markup
      and CSS MUST use them where present. Falls back to the state's source dump
      plus design hints only for properties not in the bag.
    required:
      - matched_via
      - nodes
    properties:
      matched_via:
        type: string
        description: Which heuristic located the region root.
        enum:
          - role
          - heading
          - label
          - bbox
          - none
      root_id:
        type: string
        description: ID of the region root inside `nodes`. Absent when matched_via === "none".
        examples:
          - n_8a3f21bc
      base_breakpoint:
        type: string
        description: |
          Smallest captured breakpoint — the mobile-first base for node `style`. Larger-breakpoint deltas live in each node's `overrides`. Absent for single-viewport captures.
        examples:
          - sm
      nodes:
        type: array
        description: All PropertyNodes in the region subtree. Hierarchy via parent_id / child_ids. Empty when matched_via === "none".
        items:
          $ref: '#/definitions/PropertyNode'
  SdcComponent:
    title: SDC Component Metadata
    description: |
      The `.component.yml` file declaring an SDC component's metadata, props, slots and variants to Drupal and the Storybook addon.

      NAMING — directory name equals file base name; always kebab-case (`button/button.component.yml`, `nav-main/nav-main.component.yml`). Components are visually descriptive, never domain-specific: `card` ✅, `article-card` ❌; `grid` ✅, `article-teaser-grid` ❌.

      YAML QUOTING — all string values use double quotes (`"`). Single quotes cause parser errors in the SDC Storybook addon.

      STORIES LIVE IN SEPARATE FILES — never declare stories inside `.component.yml`. Every component MUST set `thirdPartySettings.sdcStorybook.disableBasicStory: true`. Story files (`<component>.<story-name>.story.yml`) are not part of the SDC schema itself, but in designbook they are required: every component always ships at least `<component>.default.story.yml` so it has a Storybook entry and can be visually verified.

      VARIANTS — when two components share the same props and slots but differ only in layout or visual arrangement, implement them as variants of a single component. Each variant listed here needs a matching `<component>.<variant-id>.story.yml`. Never declare a `variant` prop under `props.properties` when `variants:` is populated — the `variants:` block is the canonical source.

      CO-LOCATED ASSETS — `<name>.css` and `<name>.js` placed next to `<name>.twig` are auto-discovered by the SDC addon. Never declare them in `.component.yml`. Use `libraryDependencies` / `libraryOverrides` only when the component pulls in an external library (slider, lightbox, chart) or extends another component's library.
    type: object
    required:
      - name
      - status
      - group
    properties:
      $schema:
        type: string
        const: https://git.drupalcode.org/project/drupal/-/raw/HEAD/core/assets/schemas/v1/metadata.schema.json
        description: Path to the SDC JSON Schema. Always this exact URL.
      name:
        type: string
        description: Human-readable display name shown in Storybook navigation. Title case, free-form.
        examples:
          - Button
          - Card
          - Navigation
      status:
        type: string
        enum:
          - stable
          - experimental
          - deprecated
        description: Lifecycle state. `stable` for production-ready; `experimental` for in-development; `deprecated` for scheduled removal.
      group:
        type: string
        examples:
          - Action
          - Data Display
          - Form
          - Navigation
          - Layout
          - Shell
        description: |
          Top-level Storybook category. Also the middle segment of the derived CSF story id after sanitize (see sdc-components story-address rule). Reuse an existing group when one fits; the examples are suggestions, not a closed list.
      description:
        type: string
        description: One-sentence summary of the component's purpose and typical usage context.
      provider:
        type: string
        description: |
          Drupal SDC namespace (module/theme name) that owns the component. Maps to a Twig namespace in `.storybook/main.js`. Resolve the literal `COMPONENT_NAMESPACE` placeholder to the concrete provider from config at generation time — never leave the placeholder in the written file.
        examples:
          - test_integration_drupal
          - designbook_design
      props:
        type: object
        description: |
          JSON Schema object describing the component's typed props. Always `type: object` with `properties:` and optional `required:`. Type mapping — `string` → `type: string`, `boolean` → `type: boolean`, `number` → `type: number` or `type: integer`, `array` → `type: array`, `object` → `type: object`. Enums are declared with `enum:` on the prop. Never declare a `variant` prop when the top-level `variants:` block exists. Omit the entire `props:` section when there are no props.
        properties:
          type:
            type: string
            const: object
            description: Always literally `object` — props are declared as a JSON Schema object type.
          properties:
            type: object
            description: |
              Map of prop-name to JSON Schema type definition. Prop names MUST match `^[A-Za-z_][A-Za-z0-9_]*$` (snake_case or camelCase). Hyphens are forbidden — Twig cannot read `{{ my-prop }}` and the SDC addon emits unquoted JS identifiers from these keys.
            propertyNames:
              pattern: ^[A-Za-z_][A-Za-z0-9_]*$
          required:
            type: array
            description: Names of required props that MUST be passed for the component to render correctly. Omit when empty.
            items:
              type: string
      slots:
        type: object
        description: |
          Map of slot-name to slot metadata (`title`, `description`). Slots receive pre-rendered content from the caller. Slot names MUST match `^[A-Za-z_][A-Za-z0-9_]*$` — snake_case preferred (`main_content` ✅, `mainContent` ⚠️, `main-content` ❌). Hyphens are forbidden: slots become Twig `{% block <name> %}` tags, and Twig identifiers cannot contain hyphens. Omit the `slots:` section when the component has none.
        propertyNames:
          pattern: ^[A-Za-z_][A-Za-z0-9_]*$
        additionalProperties:
          type: object
          properties:
            title:
              type: string
              description: Human-readable slot label.
            description:
              type: string
              description: One-sentence summary of what content belongs in this slot.
      variants:
        type: object
        description: |
          Map of variant-id to variant metadata. Variant IDs MUST match `^[A-Za-z_][A-Za-z0-9_]*$` (snake_case or camelCase). Hyphens are forbidden: the Storybook SDC addon emits `export const ${capitalize(variantId)} = …` and `Mark-only` is not a valid JS identifier. Each variant must have a matching `<component>.<variant-id>.story.yml`. Omit the `variants:` section when the component has none.
        propertyNames:
          pattern: ^[A-Za-z_][A-Za-z0-9_]*$
        additionalProperties:
          type: object
          properties:
            title:
              type: string
              description: Human-readable variant label shown in Storybook.
            description:
              type: string
              description: One-sentence summary of the variant's distinguishing visual or behavioural trait.
      libraryDependencies:
        type: array
        description: |
          External Drupal library handles loaded together with this component (`module/library`). Use only for third-party widgets (slider, lightbox, chart) or to depend on another component's library. Omit when the component only uses its auto-discovered `<name>.css` / `<name>.js`.
        items:
          type: string
      libraryOverrides:
        type: object
        description: |
          Overrides for the component's auto-generated library. Use only when augmenting or replacing the asset wiring the SDC addon derives from `<name>.css` / `<name>.js`. Omit when the auto-discovered assets are sufficient.
      thirdPartySettings:
        type: object
        description: |
          Vendor-specific settings. The `sdcStorybook.disableBasicStory: true` entry is MANDATORY for every component — it suppresses the auto-generated basic story so the explicit `.story.yml` files are used instead.
        required:
          - sdcStorybook
        properties:
          sdcStorybook:
            type: object
            required:
              - disableBasicStory
            properties:
              disableBasicStory:
                type: boolean
                const: true
                description: Always `true`. Suppresses Drupal's auto-generated basic story so the explicit `.story.yml` files drive Storybook.
  SdcTemplate:
    title: SDC Twig Template
    description: |
      The `<component>.twig` file that renders an SDC component. Not JSON — this schema describes structural and rendering constraints the AI must honour when generating Twig markup.

      ONE FILE PER COMPONENT — a single `.twig` file holds all variants inline via `{% if variant == '...' %}` branches (or class-set patterns). Never create partial/sub twig files per variant.

      SINGLE ROOT ELEMENT — each template has exactly one root element. No fragments.

      `attributes` ON ROOT — the root element MUST include the Drupal `attributes` object so classes merge correctly:
        `<div{{ attributes.addClass([...]) }}>`


      SLOT RENDERING — render slots directly, no wrapper unless the content requires one:
        `{% if content %}{{ content }}{% endif %}`


      LAYOUT COMPONENTS — for layout components (`container`, `section`, `grid`, and any component whose `group` is `Layout`), every slot MUST be wrapped in `{% block <slotname> %}` tags. This is required for `{% embed %}` compatibility; without `{% block %}` tags, embedding templates cannot override the slot and content silently disappears. Applies to ALL slots including optional ones (`background`, `header`).

      VARIANT CONDITIONALS — use `{% if variant == '<id>' %}` blocks or conditional class sets. Example:
        `{% set card_classes = variant == 'horizontal' ? ['card', 'card-side'] : ['card'] %}`


      NAMESPACE RESOLUTION — never leave the literal `COMPONENT_NAMESPACE` token in generated twig. Resolve to the concrete provider (e.g. `test_integration_drupal`) at generation time.

      SHELL COMPONENTS — header, footer and page templates are full UI components with real HTML, not structural slot-only wrappers. They live alongside other components under `$DESIGNBOOK_HOME/components/`.

      NO HARDCODED COLORS — never hardcode color values in Twig. Use design-token CSS custom properties (`color: var(--color-primary)`, `background: var(--color-surface)`) or utility classes derived from them.
    type: string
  SdcStoryNode:
    title: SDC Story Node
    description: |
      A single content item in a story slot. The `type` field (required) selects one of three shapes below.

      IMAGE URLS — images in story files MUST use placeholder service URLs (e.g. `https://placehold.co/600x400`). Local file paths do not exist in Storybook and will not render.
    type: object
    required:
      - type
    properties:
      type:
        type: string
        enum:
          - element
          - component
          - image
        description: |
          Discriminator — picks which shape applies (see `oneOf` below):
          - `element` → renders inline HTML. Requires `value`. Optional: `tag`, `attributes`.
          - `component` → nests another SDC component. Requires `component` (fully qualified `<provider>:<name>`). Optional: `props`, `slots`.
          - `image` → embeds a placeholder image. Requires `uri` (external URL). Optional: `attributes`.
    oneOf:
      - title: Element Node
        description: |
          Renders inline HTML. MUST use `value:` for text — the key `content:` is NOT supported and causes `undefined` to render.
        required:
          - type
          - value
        properties:
          type:
            type: string
            const: element
          value:
            type: string
            description: Text or HTML to render. Use `value:` — never `content:`.
            examples:
              - Hello World
              - <strong>Bold text</strong>
          tag:
            type: string
            description: HTML wrapper tag. Defaults to `div` when omitted.
            examples:
              - p
              - h2
              - div
              - span
              - button
          attributes:
            type: object
            description: HTML attributes applied to the wrapper tag (e.g. `class`, `id`).
      - title: Component Node
        description: Nests another SDC component inside a slot.
        required:
          - type
          - component
        properties:
          type:
            type: string
            const: component
          component:
            type: string
            description: Fully qualified component reference in `<provider>:<component-name>` format.
            examples:
              - test_integration_drupal:navigation
              - designbook_design:card
          props:
            type: object
            description: Prop overrides for the nested component. Keys must match `^[A-Za-z_][A-Za-z0-9_]*$` (snake_case or camelCase, no hyphens).
            propertyNames:
              pattern: ^[A-Za-z_][A-Za-z0-9_]*$
          slots:
            type: object
            description: Slot content overrides for the nested component (same `SdcStoryNode` array format). Slot-name keys must match `^[A-Za-z_][A-Za-z0-9_]*$`.
            propertyNames:
              pattern: ^[A-Za-z_][A-Za-z0-9_]*$
      - title: Image Node
        description: Embeds an image into a slot.
        required:
          - type
          - uri
        properties:
          type:
            type: string
            const: image
          uri:
            type: string
            description: Placeholder image URL — MUST be an external placeholder service. Never a local path.
            examples:
              - https://placehold.co/600x400
              - https://placehold.co/1200x630/png
          attributes:
            type: object
            description: HTML attributes for the image element (e.g. `class`, `alt`).
  SdcStory:
    title: SDC Story File
    description: |
      A `<component>.<story-name>.story.yml` file describing one visually distinct rendering of a component.

      FLAT FORMAT — top-level keys are `component`, `name`, `variant`, `props`, `slots`. Select a declared variant via the top-level `variant` field — never `props.variant`. There is no `stories:` wrapper.

      ONE STORY PER FILE — never combine multiple stories via `---` YAML document separators. Each meaningful story gets its own file.

      FILENAME PATTERN — `[component-name].[story-name].story.yml` with a mandatory name segment. Use `default` as the story name for the primary/single story (`footer.default.story.yml`). Variant stories use the variant id as the name segment (`card.vertical.story.yml`, `card.horizontal.story.yml`).

      YAML QUOTING — always double quotes.

      VISUAL DISTINCTNESS — every story should demonstrate a visually distinct state. Good candidates: one file per layout variant, content-length extremes, state variations (empty slots, missing optional props), context/page scenarios. Avoid stories that look identical but differ only in invisible props.
    type: object
    required:
      - component
    properties:
      component:
        type: string
        description: |
          Fully qualified component reference in `<provider>:<component-name>` format. The `<provider>` prefix is mandatory. Look up the concrete provider from the target component's own `.component.yml` → `provider:` field. The provider maps to a Twig namespace configured in `.storybook/main.js` → `sdcStorybookOptions.namespaces`; without it the SDC addon cannot resolve the component path.
        examples:
          - test_integration_drupal:header
          - designbook_design:entity-article
      name:
        type: string
        description: Story name shown in Storybook. Use `Default` for the primary story.
      variant:
        type: string
        description: Selects one of the component's declared `variants:` IDs for this story. This is the story's variant-selection channel — never re-declare the choice as `props.variant`.
      props:
        type: object
        description: Prop overrides for this story. Keys match prop names declared in the component's `.component.yml` (snake_case or camelCase, no hyphens). Never a `variant` key — variant selection uses the story's top-level `variant` field.
        propertyNames:
          pattern: ^[A-Za-z_][A-Za-z0-9_]*$
      slots:
        type: object
        description: |
          Slot content for this story. Each key is a slot name (snake_case, matching `.component.yml`); each value is an array of `SdcStoryNode` objects. Slot names MUST match `^[A-Za-z_][A-Za-z0-9_]*$` — hyphens are forbidden because the component's slots map to Twig `{% block <name> %}` tags.
        propertyNames:
          pattern: ^[A-Za-z_][A-Za-z0-9_]*$
        additionalProperties:
          type: array
          items:
            $ref: '#/definitions/SdcStoryNode'
  StorybookBuild:
    type: object
    title: Successful Storybook build evidence
    required:
      - command
      - cwd
      - exitCode
      - stdout
    properties:
      command:
        type: string
        minLength: 1
        description: Actual build command.
      cwd:
        type: string
        minLength: 1
        description: Absolute Storybook application directory.
      exitCode:
        type: integer
        const: 0
        description: Successful process exit code.
      stdout:
        type: string
        minLength: 1
        description: Captured build output.
  StorybookIndex:
    type: array
    title: Refreshed Storybook entries
    description: |
      Actual index entries for the story IDs fixed during intake (derived CSF ids for written components plus exact live-index ids for retained stories), captured after the component build.
    minItems: 1
    items:
      type: object
      required:
        - id
      properties:
        id:
          type: string
          minLength: 1
          description: Story ID returned by the refreshed Storybook index.
      additionalProperties: true
      description: Preserves the index entry fields supplied by Storybook, such as title, name and importPath.
  BundleRef:
    type: object
    description: One entity_type + bundle pair — the each-binding that scopes a create-sample-data task to a single data/ file.
    required:
      - entity_type
      - bundle
    properties:
      entity_type:
        type: string
        description: Entity type key from the data model (e.g. node, taxonomy_term, media, view).
        examples:
          - node
          - taxonomy_term
          - media
      bundle:
        type: string
        description: Bundle key under the entity type (e.g. topic, event, image, recent_articles).
        examples:
          - topic
          - event
          - image
  PlannedSampleRecord:
    type: object
    title: Planned sample record
    description: One record the sample-data task will write or update.
    required:
      - id
      - summary
      - values
    properties:
      id:
        type: string
        description: Unique record identifier within the bundle.
        examples:
          - signage-1
          - item-a
      summary:
        type: string
        description: Short intended content for fields not listed in values.
      values:
        type: object
        description: |
          Concrete fields needed by planned bindings, references, and composition. Keys are field machine names. A field whose data-model type is `component_tree` holds a ComponentNode[] tree (see scenes ComponentNode).
        additionalProperties: true
  SampleDataBundle:
    type: array
    description: Bare record array for one entity_type.bundle file under data/; every record carries a __designbook block
    items:
      type: object
      required:
        - id
      properties:
        id:
          type: string
          description: Unique record identifier within the bundle.
          examples:
            - '1'
            - '2'
            - shelter-1
        __designbook:
          type: object
          required:
            - section
          properties:
            section:
              description: 'Section tag used by JSONata `in` operator in scene select: expressions. A record may belong to one section (string) or multiple sections (array of strings). Use ''$["my-section" in __designbook.section]'' — works for both forms.'
              oneOf:
                - type: string
                - type: array
                  items:
                    type: string
  EntityMapping:
    type: object
    title: Entity mapping identity
    description: Entity type, bundle and concrete view or form mode for one mapping task.
    required:
      - entity_type
      - bundle
    properties:
      entity_type:
        type: string
        description: Entity type key from the data model.
        examples:
          - paragraph
          - node
      bundle:
        type: string
        description: Bundle key under the entity type.
        examples:
          - signage
          - article
      mode_kind:
        type: string
        enum:
          - view
          - form
        default: view
        description: |
          Which half of the bundle this mapping builds — `view` (reading half, written to entity-mapping/) or `form` (editing half, written to form-mapping/). Defaults to `view` so a caller that omits it (e.g. design-screen) is unchanged.
      view_mode:
        type: string
        description: View mode machine name; required and non-empty when mode_kind is view.
        examples:
          - full
          - teaser
          - default
      form_mode:
        type: string
        description: Form mode machine name; required and non-empty when mode_kind is form.
        examples:
          - default
          - inline
    allOf:
      - if:
          properties:
            mode_kind:
              const: form
          required:
            - mode_kind
        then:
          required:
            - form_mode
          properties:
            form_mode:
              type: string
              minLength: 1
        else:
          required:
            - view_mode
          properties:
            view_mode:
              type: string
              minLength: 1
  MappingChildEntity:
    type: object
    title: Referenced child entity
    description: Child entity rendered into a reference slot, including its view mode.
    required:
      - entity_type
      - bundle
      - view_mode
    properties:
      entity_type:
        type: string
        description: Child entity type from the data model.
        examples:
          - paragraph
          - node
          - media
      bundle:
        type: string
        description: Child bundle from the data model.
        examples:
          - signage_item
          - article
          - image
      view_mode:
        type: string
        minLength: 1
        description: View mode used to render each referenced child.
        examples:
          - full
          - teaser
  MappingWrap:
    type: object
    title: Wrapper component
    description: |
      Wraps a slot binding's field in a component node. Each level names exactly one of `prop` or `slot`: it takes the nested `wrap` when present, else the binding's field. Image and reference fields go into the innermost level's `slot`.
    required:
      - component
    additionalProperties: false
    properties:
      component:
        type: string
        description: Qualified wrapper component ID with a contract.
        examples:
          - ns:list_cell
      props:
        type: object
        description: |
          Props of the wrapper; each key is a wrapper prop. A value `{ field, path? }` reads that field of the mapped bundle (never an image or reference field); any other value is a literal matching the prop's type.
        additionalProperties: true
        examples:
          - caption: Versions
          - tone: neutral
            label:
              field: field_status
      prop:
        type: string
        description: Wrapper prop that takes the nested wrap or the field value. Exclusive with slot.
        pattern: ^[A-Za-z_][A-Za-z0-9_]*$
        examples:
          - value
      slot:
        type: string
        description: Wrapper slot that takes the nested wrap or the field value. Exclusive with prop.
        pattern: ^[A-Za-z_][A-Za-z0-9_]*$
        examples:
          - content
      slots:
        type: object
        description: |
          Literal string content per wrapper slot, emitted before this level's own slot. A key equal to this level's slot is invalid.
        additionalProperties:
          type: string
        examples:
          - label: Run history
      wrap:
        $ref: '#/definitions/MappingWrap'
        description: Inner wrapper placed into this level's prop or slot.
  MappingLiteralNode:
    type: object
    title: Literal component node
    description: A component node with literal props and literal string slot content only, used as a fallback.
    required:
      - component
    additionalProperties: false
    properties:
      component:
        type: string
        description: Qualified component ID with a contract.
        examples:
          - ns:empty_state
      props:
        type: object
        description: Literal prop values; each key is a prop of the component and matches its type.
        additionalProperties: true
        examples:
          - message: No comments yet
      slots:
        type: object
        description: Literal string content per slot of the component.
        additionalProperties:
          type: string
        examples:
          - heading: Origin
  MappingBinding:
    type: object
    title: Field binding
    description: |
      One source field bound to one component prop or slot. A prop takes one binding; several slot bindings fill the same slot in binding order. A `path` array selects a structured-field member. `entity` is present only on a reference slot. `wrap` places the field inside a wrapper component on a slot binding.
    required:
      - field
    additionalProperties: false
    properties:
      field:
        type: string
        description: Data-model field machine name.
        examples:
          - field_title
          - field_signage_item
          - field_downloads
      path:
        type: array
        description: Optional path within a structured field. The first field remains a real model field.
        items:
          type: string
        examples:
          - - value
      prop:
        type: string
        description: Target prop name. Exclusive with slot.
        pattern: ^[A-Za-z_][A-Za-z0-9_]*$
        examples:
          - title
          - style
      slot:
        type: string
        description: Target slot name. Exclusive with prop. Several bindings may name the same slot.
        pattern: ^[A-Za-z_][A-Za-z0-9_]*$
        examples:
          - items
          - image
          - meta
      entity:
        $ref: '#/definitions/MappingChildEntity'
      wrap:
        $ref: '#/definitions/MappingWrap'
      fallback:
        $ref: '#/definitions/MappingLiteralNode'
        description: |
          Slot bindings only. Node placed into the slot instead of the binding's content when the binding's field is empty (missing, null, "", [], {}, false or 0).
    oneOf:
      - required:
          - prop
        not:
          required:
            - slot
      - required:
          - slot
        not:
          required:
            - prop
  MappingNode:
    type: object
    title: Top-level mapping node
    description: |
      One top-level component node of an entity-binding mapping; nodes render in list order. Node props and literal slots come before the node's bindings.
    required:
      - component
    additionalProperties: false
    properties:
      component:
        type: string
        description: Qualified component ID with a contract.
        examples:
          - ns:zone
      props:
        type: object
        description: |
          Props of the node; a value `{ field, path? }` reads that field of the mapped bundle (never an image or reference field); any other value is a literal matching the prop's type.
        additionalProperties: true
        examples:
          - tone: info
            title:
              field: field_title
      slots:
        type: object
        description: Literal string content per slot; a slot here takes no binding.
        additionalProperties:
          type: string
        examples:
          - heading: Origin
      bindings:
        type: array
        description: Field bindings of this node's props and slots.
        items:
          $ref: '#/definitions/MappingBinding'
      when:
        type: object
        description: |
          Presence condition: the node renders only when this field (at `path`) is non-empty.
        required:
          - field
        additionalProperties: false
        properties:
          field:
            type: string
            description: Data-model field machine name.
            examples:
              - field_error
          path:
            type: array
            items:
              type: string
            description: Optional structured-field path.
            examples:
              - - value
      fallback:
        $ref: '#/definitions/MappingLiteralNode'
        description: Node rendered instead when `when` is false. Requires `when`.
  ComponentNode:
    type: object
    required:
      - component
    description: Render a UI component directly.
    properties:
      component:
        type: string
        description: provider:component-name format (e.g. $COMPONENT_NAMESPACE:card)
      props:
        type: object
        description: |
          Data/configuration values passed to the component. Keys must match `^[A-Za-z_][A-Za-z0-9_]*$` (snake_case or camelCase) — they map directly to SDC component props, which Twig cannot read when hyphenated.
        propertyNames:
          pattern: ^[A-Za-z_][A-Za-z0-9_]*$
      slots:
        type: object
        description: |
          Named content slots. Values can be: string, SceneNode, or array of SceneNode. Slot-name keys must match `^[A-Za-z_][A-Za-z0-9_]*$` — hyphens are forbidden because slots become Twig `{% block <name> %}` tags in the underlying SDC component.
        propertyNames:
          pattern: ^[A-Za-z_][A-Za-z0-9_]*$
        additionalProperties:
          oneOf:
            - type: string
            - $ref: '#/definitions/SceneNode'
            - type: array
              items:
                oneOf:
                  - type: string
                  - $ref: '#/definitions/SceneNode'
      story:
        type: string
        description: Load args from an existing story variant.
  EntityNode:
    type: object
    required:
      - entity
    description: |
      Render an entity from sample data via JSONata mapping. The same node type addresses two things, distinguished by the value's prefix: a single entity (`entity_type.bundle`) or a View — a listing of several contents (`view.<id>`).
    properties:
      entity:
        type: string
        description: |
          A single entity as `entity_type.bundle` (e.g. `node.article`), or a View — a listing — as `view.<id>` (e.g. `view.landing_teasers`). `view.<id>` is the address for any listing of multiple contents; the renderer resolves the view's rows.
        examples:
          - node.article
          - view.landing_teasers
      view_mode:
        type: string
        description: Which view mode to use for entity mapping.
      record:
        type: integer
        default: 0
        description: Sample data record index.
      records:
        type: array
        items:
          type: integer
        description: |
          Demo-only shorthand. Expands to separate entries per index. Do NOT use for listing pages — use view.* entities instead.
  SceneRefNode:
    type: object
    required:
      - scene
    description: Embed another scene and fill its $variable placeholders.
    properties:
      scene:
        type: string
        description: source:sceneName format (e.g. design-system:shell)
      with:
        type: object
        description: |
          Fills $variable placeholders in the referenced scene. Keys are variable names (without $), values are SceneNode arrays or strings. Keys MUST match `^[A-Za-z_][A-Za-z0-9_]*$` — they become `$variable` placeholders resolved via JSONata, which rejects hyphens in identifiers.
        propertyNames:
          pattern: ^[A-Za-z_][A-Za-z0-9_]*$
        additionalProperties:
          oneOf:
            - type: string
            - type: array
              items:
                $ref: '#/definitions/SceneNode'
  ImageNode:
    type: object
    required:
      - image
    description: |
      Render an image using a named image style from config.image_style in data-model.yml. Resolved by imageStyleBuilder into a designbook:image ComponentNode.
    properties:
      image:
        type: string
        description: Name of an image style bundle defined under config.image_style in data-model.yml (e.g. hero, "16_9", "4_3").
      alt:
        type: string
        description: Alt text for the image.
      src:
        type: string
        description: |
          Optional custom image path. When omitted, the configured image provider generates a placeholder URL. When provided, CSS aspect-ratio is applied instead.
  SceneNode:
    description: |
      Duck-typed by its identifying key. Exactly one of: component (ComponentNode), entity (EntityNode), scene (SceneRefNode), image (ImageNode).
    oneOf:
      - $ref: '#/definitions/ComponentNode'
      - $ref: '#/definitions/EntityNode'
      - $ref: '#/definitions/SceneRefNode'
      - $ref: '#/definitions/ImageNode'
  SceneDef:
    type: object
    required:
      - name
      - items
    properties:
      name:
        type: string
        description: Display name in Storybook sidebar.
      docs:
        type: string
      section:
        type: string
        description: Section ID for data loading.
      group:
        type: string
      theme:
        type: string
      items:
        type: array
        items:
          $ref: '#/definitions/SceneNode'
  SceneFile:
    type: object
    required:
      - id
      - title
    properties:
      id:
        type: string
        description: Section/shell identifier for Designbook overview pages.
      title:
        type: string
        description: Human-readable title for overview page.
      description:
        type: string
        description: Section description for overview page.
      status:
        type: string
        enum:
          - planned
          - in-progress
          - done
      order:
        type: integer
        description: Display order in Storybook sidebar.
      group:
        type: string
        description: |
          Bare story group, e.g. `Designbook/Sections/Wayfinding`. The indexer titles scene exports `<group>/Scenes`, so the group itself never ends in `/Scenes`. Falls back to name.
        examples:
          - Designbook/Sections/Wayfinding
        not:
          pattern: /Scenes$
      scenes:
        type: array
        items:
          $ref: '#/definitions/SceneDef'
  SceneId:
    type: string
    description: |
      Unique scene identifier. References `SceneDef.name` in a scenes.yml file. Used by capture, verify, and triage tasks to address a single scene.
    examples:
      - shell
      - hero
      - footer
      - article-detail
  ElementId:
    type: string
    description: |
      Stable label for the comparison subject, used in filenames and scores. Name the rendered surface, not the capture area: entity stories use `entity-<entity_type>-<bundle>-<view_mode>` (for example `entity-paragraph-signage-full`, where `full` is the view mode), scene regions use names such as `scene-header` or `scene-footer`, and components use `component-<name>`. Use `selector: ""` to capture the isolated story root; do not encode that capture mode as `id: full`. A trailing `full` in an entity id is valid when it is the entity view mode.
  ObservationLocator:
    type: object
    title: Native source locator
    additionalProperties: false
    required:
      - kind
      - value
    properties:
      kind:
        type: string
        minLength: 1
        description: Integration-defined locator kind such as css or figma-node.
      value:
        type: string
        minLength: 1
        description: Exact native identity; a Figma node is not a CSS selector.
  BreakpointId:
    type: string
    description: |
      Viewport breakpoint identifier from `design-tokens.yml` (sm, md, lg, xl, ...). Determines the viewport width for capture/verify operations.
    examples:
      - sm
      - md
      - lg
      - xl
  ReferenceStructure:
    type: object
    title: Observed source structure
    additionalProperties: false
    required:
      - roots
      - nodes
    description: Observed hierarchy with native locators. Target component structure belongs in the plan.
    properties:
      roots:
        type: array
        minItems: 1
        uniqueItems: true
        description: Ordered observed root node IDs.
        items:
          type: string
          minLength: 1
      nodes:
        type: array
        minItems: 1
        description: Reachable observed nodes; IDs and ordered children preserve source relationships.
        items:
          type: object
          additionalProperties: false
          required:
            - id
            - kind
            - locator
            - children
          properties:
            id:
              type: string
              minLength: 1
              description: Unique local observed node ID.
            kind:
              type: string
              minLength: 1
              description: Observed native or normalized node category.
            locator:
              $ref: '#/definitions/ObservationLocator'
            children:
              type: array
              uniqueItems: true
              description: Ordered child node IDs, empty for leaves.
              items:
                type: string
                minLength: 1
  ReferenceMaterial:
    type: object
    title: Observed properties
    description: Measured source values keyed by their native or normalized property names. Contains observed facts, not planned implementation decisions.
    additionalProperties: true
  ReferenceDependencies:
    type: object
    title: Exact observation dependencies
    additionalProperties: false
    required:
      - parent_ids
      - asset_ids
      - font_families
    properties:
      parent_ids:
        type: array
        uniqueItems: true
        description: Exact observed ancestor layout IDs.
        items:
          type: string
          minLength: 1
      asset_ids:
        type: array
        uniqueItems: true
        description: Exact images[].url identities required by this sample.
        items:
          type: string
          minLength: 1
      font_families:
        type: array
        uniqueItems: true
        description: Exact fonts[].family identities required by this sample.
        items:
          type: string
          minLength: 1
  ReferenceSample:
    type: object
    title: Observed subject condition
    additionalProperties: false
    required:
      - view
      - state
      - structure
      - observations
      - dependencies
      - unavailable
    properties:
      view:
        type: string
        minLength: 1
        description: Exact selected view identity.
      state:
        type: string
        minLength: 1
        description: Exact observed state identity.
      breakpoint:
        $ref: '#/definitions/BreakpointId'
      structure:
        $ref: '#/definitions/ReferenceStructure'
      observations:
        type: object
        additionalProperties: false
        description: Measured facts only; raw unmapped properties remain available for targeted inspection.
        properties:
          layout:
            $ref: '#/definitions/ReferenceMaterial'
          typography:
            type: array
            description: Observed text treatments.
            items:
              $ref: '#/definitions/ReferenceMaterial'
          content:
            type: array
            description: Observed content in reading order.
            items:
              $ref: '#/definitions/ReferenceMaterial'
          interactions:
            type: array
            description: Observed interaction evidence; absent states are recorded as unavailable.
            items:
              $ref: '#/definitions/ReferenceMaterial'
          properties:
            $ref: '#/definitions/ReferenceMaterial'
      dependencies:
        $ref: '#/definitions/ReferenceDependencies'
      unavailable:
        type: array
        description: Explicit observation gaps; a required gap blocks publication.
        items:
          type: object
          additionalProperties: false
          required:
            - property
            - reason
            - required
          properties:
            property:
              type: string
              minLength: 1
              description: Missing observation identity.
            reason:
              type: string
              minLength: 1
              description: Why the selected source cannot supply it.
            required:
              type: boolean
              description: Whether the agreed capture scope requires this information.
  ReferenceSubject:
    type: object
    title: Exact observed subject
    additionalProperties: false
    required:
      - id
      - locator
      - samples
    properties:
      id:
        $ref: '#/definitions/ElementId'
      locator:
        $ref: '#/definitions/ObservationLocator'
      samples:
        type: array
        minItems: 1
        description: One sample for each selected view and state; duplicate cells are invalid.
        items:
          $ref: '#/definitions/ReferenceSample'
  ReferenceParentSample:
    type: object
    title: Observed ancestor condition
    additionalProperties: false
    required:
      - view
      - state
      - layout
      - asset_ids
      - font_families
    properties:
      view:
        type: string
        minLength: 1
        description: Exact selected view identity.
      state:
        type: string
        minLength: 1
        description: Exact observed state identity.
      layout:
        $ref: '#/definitions/ReferenceMaterial'
      asset_ids:
        type: array
        uniqueItems: true
        description: Exact images[].url dependencies.
        items:
          type: string
          minLength: 1
      font_families:
        type: array
        uniqueItems: true
        description: Exact fonts[].family dependencies.
        items:
          type: string
          minLength: 1
  ReferenceParent:
    type: object
    title: Observed ancestor layout
    additionalProperties: false
    required:
      - id
      - samples
    properties:
      id:
        type: string
        minLength: 1
        description: Exact observed dependency identity.
      parent:
        type: string
        minLength: 1
        description: Exact ancestor dependency identity when needed.
      samples:
        type: array
        minItems: 1
        description: Observed ancestor layout for the selected view and state.
        items:
          $ref: '#/definitions/ReferenceParentSample'
  ObservationCapture:
    type: object
    title: Captured visual evidence
    additionalProperties: false
    required:
      - subject
      - view
      - state
      - path
      - width
      - height
    properties:
      subject:
        $ref: '#/definitions/ElementId'
      view:
        type: string
        minLength: 1
        description: Exact selected view identity.
      state:
        type: string
        minLength: 1
        description: Exact observed state identity.
      path:
        type: string
        minLength: 1
        description: Screenshot path relative to the CLI-owned revision directory.
      width:
        type: number
        exclusiveMinimum: 0
        description: Actual image width in pixels.
      height:
        type: number
        exclusiveMinimum: 0
        description: Actual image height in pixels.
  DesignReference:
    type: object
    title: Shared captured observations
    additionalProperties: false
    description: Source and actual observations only. The design plan separately owns target structure, styling and implementation decisions.
    required:
      - subjects
      - parents
      - images
      - fonts
      - captures
    properties:
      subjects:
        type: array
        minItems: 1
        description: Selected subjects, each with observations for its declared views and states.
        items:
          $ref: '#/definitions/ReferenceSubject'
      parents:
        type: array
        description: Observed ancestor layout dependencies; empty when none.
        items:
          $ref: '#/definitions/ReferenceParent'
      captures:
        type: array
        minItems: 1
        description: Exact screenshot associations for selected subject, view and state cells.
        items:
          $ref: '#/definitions/ObservationCapture'
      fonts:
        type: array
        description: |
          Web fonts the reference renders text with. Each family that is not a Google/system font must be downloaded — see `files[]`. Metadata alone (family/weights) is insufficient: a self-hosted family with no `files[]` leaves downstream CSS with an unresolvable family and a silent serif fallback. This is the concrete failure mode `files[]` exists to prevent.
        items:
          type: object
          required:
            - family
            - source
          properties:
            family:
              type: string
              description: Exact font-family name as used in @font-face / CSS (e.g. "Reef", "Inter").
            source:
              type: string
              description: |
                Where the font is served from. `self-hosted` and `adobe`/`other` families MUST be downloaded into `files[]`; `google` also needs local binaries for offline execution; `system` needs no download.
              enum:
                - self-hosted
                - google
                - adobe
                - system
                - other
            weights:
              type: array
              items:
                type: number
              description: Distinct numeric weights observed (e.g. [400, 700]).
            styles:
              type: array
              items:
                type: string
              description: Distinct styles observed (e.g. [normal, italic]).
            files:
              type: array
              description: |
                Downloaded font binaries for this family. Required when `source` is not `system`; frozen packages require offline binaries. Empty only when the font could not be downloaded.
              items:
                type: object
                required:
                  - local_path
                properties:
                  weight:
                    type: number
                    description: Weight this file provides.
                  style:
                    type: string
                    description: Style this file provides (normal, italic).
                    examples:
                      - normal
                      - italic
                  format:
                    type: string
                    description: Font format.
                    examples:
                      - woff2
                      - woff
                      - ttf
                  src_url:
                    type: string
                    description: Resolved absolute URL the binary was downloaded from.
                  local_path:
                    type: string
                    description: |
                      Path (relative to the reference folder, typically under `{assets_dir}/fonts/`) where the binary was written.
                    examples:
                      - assets/fonts/Reef-Regular.woff2
      images:
        type: array
        description: Static images and brand assets detected in the design reference (logos, icons, illustrations).
        items:
          type: object
          required:
            - url
            - role
          properties:
            reference_path:
              type: string
              minLength: 1
              description: Downloaded asset path relative to the reference folder. Required by offline packages that reference this image's exact url identity; distinct from its public local_path URL.
              examples:
                - assets/logo.svg
            url:
              type: string
              description: Source URL or path of the image.
            role:
              type: string
              description: Visual role of the image.
              enum:
                - logo
                - icon
                - hero
                - background
                - illustration
                - avatar
                - other
            alt:
              type: string
              description: Alt text or accessible label if present.
            location:
              type: string
              description: 'Where the image appears: header, footer, main, sidebar.'
            width:
              type: string
              description: Rendered width (px or CSS value).
            height:
              type: string
              description: Rendered height (px or CSS value).
            local_path:
              type: string
              description: |
                Path (relative to the Storybook `public/` or configured static dir) where the asset has been downloaded. Empty if the asset could not be downloaded or is decorative-only. Scenes and components MUST reference this path (e.g. `<img src="/logo.svg">`) instead of text placeholders when it is set.
              examples:
                - /logo.svg
                - /assets/partner-bmbf.svg
  CompositionComponentSnapshot:
    type: object
    title: Frozen component snapshot
    description: Existing component contract copied into the sealed plan.
    required:
      - id
      - contract
      - source
      - hash
    properties:
      id:
        type: string
        description: Qualified component ID (namespace:name).
        examples:
          - test_integration_vue:signage
      contract:
        $ref: '#/definitions/Component'
      source:
        type: string
        description: Source path of the existing artifact.
      hash:
        type: string
        description: Content hash of the frozen source.
  CompositionMappingSnapshot:
    type: object
    title: Frozen mapping snapshot
    description: Existing mapping reused by the plan, with its declared binding contract.
    required:
      - identity
      - source
      - hash
    properties:
      identity:
        type: object
        description: Entity type, bundle and mode that identify the mapping file.
        required:
          - entity_type
          - bundle
        properties:
          entity_type:
            type: string
            description: Entity type key.
          bundle:
            type: string
            description: Bundle key.
          mode_kind:
            type: string
            enum:
              - view
              - form
            description: View or form half.
          view_mode:
            type: string
            description: View mode when mode_kind is view.
          form_mode:
            type: string
            description: Form mode when mode_kind is form.
      component:
        type: string
        description: Qualified target component ID of an entity-binding mapping. Omitted when the bundle has a component_tree field.
      bindings:
        type: array
        description: Declared field bindings of an entity-binding mapping. Omitted when the bundle has a component_tree field.
        items:
          $ref: '#/definitions/MappingBinding'
      nodes:
        type: array
        description: Top-level nodes of an entity-binding mapping, given instead of component and bindings.
        items:
          $ref: '#/definitions/MappingNode'
      source:
        type: string
        description: Source path of the existing mapping expression.
      hash:
        type: string
        description: Content hash of the frozen source.
  CompositionSampleSnapshot:
    type: object
    title: Frozen sample pool
    description: Ordered sample records for one bundle, used to resolve scene and reference indexes.
    required:
      - entity_type
      - bundle
      - records
    properties:
      entity_type:
        type: string
        description: Entity type of the pool.
      bundle:
        type: string
        description: Bundle of the pool.
      records:
        type: array
        description: Ordered records after planned writes are applied.
        items:
          type: object
          required:
            - id
          properties:
            id:
              type: string
              description: Record identifier within the bundle.
            summary:
              type: string
              description: Short remaining content.
            values:
              type: object
              description: |
                Concrete field values. Extra keys are field names from the data model. A `component_tree` field holds a ComponentNode[] tree.
              additionalProperties: true
  CompositionSceneSnapshot:
    type: object
    title: Frozen scene file
    description: Parsed baseline scene file used for sibling preservation and substitutions.
    required:
      - path
      - file
    properties:
      path:
        type: string
        description: Scene file path relative to DESIGNBOOK_DATA.
      file:
        $ref: '#/definitions/SceneFile'
      hash:
        type: string
        description: Content hash of the frozen source.
  CompositionInputs:
    type: object
    title: Frozen composition inputs
    description: |
      Baseline artifacts needed to validate and render a writing design plan. Arrays are empty when nothing is reused. Foundation workflows omit this object.
    required:
      - components
      - mappings
      - samples
      - scenes
      - data_model
    properties:
      components:
        type: array
        description: Existing component contracts in the reachable set.
        items:
          $ref: '#/definitions/CompositionComponentSnapshot'
      mappings:
        type: array
        description: Existing mapping descriptors in the reachable set.
        items:
          $ref: '#/definitions/CompositionMappingSnapshot'
      samples:
        type: array
        description: Existing sample pools in the reachable set.
        items:
          $ref: '#/definitions/CompositionSampleSnapshot'
      scenes:
        type: array
        description: Existing scene files in the reachable set.
        items:
          $ref: '#/definitions/CompositionSceneSnapshot'
      data_model:
        type: object
        description: |
          Parsed data-model.yml. Bundles live under content.<entity_type>.<bundle> (config entities under config.<entity_type>.<bundle>); image styles under config.image_style. Extra keys are the file's own sections.
        additionalProperties: true
      namespace:
        type: string
        description: |
          Configured component namespace. `plan build` seals it from `component.namespace`; it qualifies bare planned component writes.
        examples:
          - test_integration_drupal
      data_dir:
        type: string
        description: Configured Designbook data root, sealed by plan build to resolve scene filesystem aliases from frozen snapshots.
```

## Composition
```yaml
components:
  - id: bb_theme:account_switcher
    contract:
      component: account_switcher
      group: Shell
      description: 'Head-of-rail workspace switcher, the retired workspace_switcher kept under this name because the sidebar addresses it from its `workspace` slot. A disclosure button that opens the workspace list — but only when there is more than one workspace to switch to (`multiple`); with a single workspace it renders as a plain, non-interactive label with no chevron and no panel, the same way the signed-in account never was a switcher. The account is NOT rendered by this component: it sits at the rail foot, in the sidebar''s `actions` slot, as a plain `bb_theme:person` avatar. Collapsed this reduces to the mark alone, so the 56px rail keeps it reachable.'
      props:
        type: object
        properties:
          workspace_label:
            type: string
            title: Workspace name
          workspace_initials:
            type: string
            title: Workspace mark initials
          workspace_color:
            type: string
            title: Workspace mark colour key
            enum:
              - running
              - attention
              - unassigned
              - lease
              - offline
          workspace_picture:
            type: string
            title: Workspace picture URL
            description: 'Optional image URL for the current workspace''s mark, shown whole (`image_fit: contain`). Empty or absent: the initials circle.'
          multiple:
            type: boolean
            title: Multiple workspaces
            description: There is more than one workspace to switch to. Renders the disclosure button and panel; false renders a plain label with no chevron and no panel. Default true.
            default: true
          id:
            type: string
            title: Id
            description: Base id; the workspace panel derives its id from it.
        required:
          - workspace_label
        additionalProperties: false
      slots:
        workspace_panel:
          title: Workspace panel
          description: The disclosed workspace list.
          required: false
    source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/components/account_switcher/account_switcher.component.yml
    hash: 7edd9f10f4b070dffcd65e06b9f5cd799557a08fc437d2f4a80c5c515413ccbe
  - id: bb_theme:badge
    contract:
      component: badge
      group: Data Display
      description: |-
        ONE badge. A short piece of labelled data — a state name, a count, a taxonomy label, a priority, a lease holder, a refresh state — rendered as one span tinted by `tone`. It absorbed four components that were each a badge with one detail added: `status-pill` (a dot before the label), `claim-badge` (a lock glyph and a mono machine id), `refresh_indicator` (a relative time after the label) and `status-dot` (the dot alone, with no props and no story of its own). Those four details are now `dot`, `icon` and `suffix`, which is why there is one tint table in the theme instead of four copies that agreed by hand. The four old variants (`state`, `token`, `label`, `priority`) and the `priority` prop collapsed into `tone`: they encoded a colour and a weight, never a different kind of thing, and a priority is now simply `{ label: P2, tone: neutral }`.

        `mono` AND `mine` ARE A DELIBERATE, HUMAN-APPROVED DEPARTURE from the one-badge contract's `label` + `tone` + optional dot (human, 2026-08-22). The first absorption pass mapped the lease badge onto `tone: neutral` + `icon: lock` and lost three things it carried, and two of them are not decoration. The indigo tint came back as `tone: lease`, which the token layer already had a tint/ink pair for and no tone reached. `mono` came back because a lease is held by a MACHINE ID, and a machine id set in the body face is a machine id a reader mistakes for prose. `mine` came back because the outline answered a question no tone can answer: not what state this badge is in, but WHOSE lease it is — your own session's hold on a thing versus somebody else's, which is the difference between "wait" and "act". A boolean that changes the answer to a question is data, and dropping it to keep the prop list short would have made the badge shorter and the screen less true.
      props:
        type: object
        properties:
          label:
            type: string
            title: Label
            description: The badge's text. Required — a badge that says nothing is a decoration, and a screen reader gets nothing from it.
          tone:
            type: string
            enum:
              - running
              - attention
              - wait
              - critical
              - lease
              - idle
              - stale
              - offline
              - neutral
            title: Tone
            description: |-
              The colour vocabulary, and the only one. `running`/`attention`/`wait`/`critical`/`lease` are the five tones that reach a tint/ink token pair; `stale` and `offline` are hollow-ring dots with no tint pair of their own, and `idle` has no token at all — all three therefore read on the quiet surface. Default `neutral`.

              `critical` and `wait` share the red pair on purpose and are still two tones, because they are two statements. `wait` says nobody is acting on this; `critical` says this one is first. The absorbed `priority` variant rendered P1 through that red pair, and after the absorption P1 borrowed `wait` — visually right and semantically false, since a P1 somebody is actively working is not waiting for anybody. `critical` is the name for the red that ranks rather than the red that stalls, and it maps onto the pair that already exists rather than asking the token layer for a colour nobody chose.

              `lease` is the indigo pair `--color-state-lease-tint`/`--color-state-lease-ink`, which the token layer has always carried and which no tone reached until the claim badge was folded in here.
            default: neutral
          dot:
            type: boolean
            title: Leading dot
            description: Draws the tone as a dot before the label. The dot is `aria-hidden`, because the label beside it already says what the colour means — which is what the old bare dot could not do.
            default: false
          run:
            type: boolean
            title: Run status dot
            description: 'The dot states a RUN''s status rather than a ticket''s: `running` draws in the `run-running` colour and `wait`/`critical` (failed) in `run-attention`, the colours the run list uses. `appearance: outline` (a run status chip) implies it. Off, the dot keeps the ticket-state colours.'
            default: false
          icon:
            type: string
            title: Icon name
            description: 'An icon from the `bakers` sprite, drawn before the label — `lock` for a held lease. Decorative: the label carries the meaning.'
          size:
            type: string
            enum:
              - md
              - lg
            title: Size
            description: '`md` is the inline badge. `lg` is the state pill that leads a header sub-line: taller, fully rounded, item-title type and a small icon, so the one state a screen is about outweighs the facts beside it.'
            default: md
          plain:
            type: boolean
            title: Plain
            description: 'Drops the tint: no background and no padding, the label as plain text beside its dot. For a state that qualifies the line it sits in rather than leading it, such as a ticket''s run state after its state pill. A red tone (`wait`, `critical`) keeps its colour on the label, because "failed" in body text would otherwise read as calm as "running".'
            default: false
          outlined:
            type: boolean
            title: Outlined
            description: 'With `size: lg`, a hairline border on the page instead of the tint: a flag beside the state pill (frozen, blocked), so it never reads as a second state. Ignored on `md` and `plain`.'
            default: false
          mono:
            type: boolean
            title: Monospaced
            description: 'Sets the whole badge in the mono face, for a label that is a MACHINE NAME rather than a word — a machine id holding a lease, a branch, a key. It is not a style knob: the face is what tells a reader that the string is to be matched character by character rather than read, which is the one thing the absorbed claim badge carried that neither `tone` nor `icon` could say.'
            default: false
          sizer:
            type: string
            title: Width of
            description: 'Text the label is at least as wide as. It is laid invisibly under the label in the same grid cell, so a row of chips that all get the longest label (a shipment''s ticket identifiers) share one width in any face, with no fixed size. Empty: the badge fits its own label.'
            default: ''
          mine:
            type: boolean
            title: Held by the reader
            description: 'Draws a thin outline in the tone''s own colour, for a badge that names something belonging to the READER rather than to somebody else. It exists for exactly one question the absorbed claim badge answered and no tone can: whose lease this is. Your own session''s hold and another machine''s hold are the same state and demand opposite responses, so the difference is data and not decoration. Pair it with `tone: lease`; on any other tone the outline states nothing.'
            default: false
          suffix:
            type: string
            title: Suffix
            description: A quiet trailing value the label qualifies — a relative time, a count. Rendered in sans with tabular figures at the smallest step, faint, so it reads as an annotation of the label rather than a second label. Mono is for machine values only.
          suffix_datetime:
            type: string
            title: Suffix instant, ISO 8601
            description: Set when the suffix is a point in time; the suffix then renders as `bb_theme:time` with its exact date on hover.
          suffix_title:
            type: string
            title: Suffix full date shown on hover
          list_item:
            type: boolean
            title: Is a list item
            description: 'Emits `role="listitem"`. It is a prop and not a guess because a badge cannot know whether it is a direct child of a `role="list"` container, and `role="list"`/`role="listitem"` must be direct parent and child or a browser drops both. The caller that sets `bb_theme:zone`''s `list: true` around a set of badges sets this too. IT HAS NO CONSUMING SURFACE LEFT: the labels surface used to be the one, and it is a `list` node now — a real `<ul>` of `<li>`, with the badges as cells — so nothing in the theme pairs this prop with a `role="list"` container any more. It is still set by the label mapping, which renders one label standalone and cannot know its container, and it still has a story of its own; removing it is therefore a change to those two as well and belongs to whoever retires them. This is the prop that exists only until a container owns its own items, and the container now does.'
            default: false
          pulse:
            type: boolean
            title: Pulse
            description: The dot pulses like run-sign (running runs), drawn in the run-running colour; static under prefers-reduced-motion. Implies the dot.
            default: false
          appearance:
            type: string
            title: Appearance
            description: '`outline`: the neutral run status chip (surface-2, full radius, text colour, 28 px), shaped like the state chip; only the dot (a run dot) or the icon carries the tone. `soft` keeps the tint. `dashed`: a dashed hairline without a ground, for something that does not exist yet.'
            enum:
              - soft
              - outline
              - dashed
            default: soft
        required:
          - label
        additionalProperties: false
      slots: {}
    source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/components/badge/badge.component.yml
    hash: a7ab860feb56475b697d142cffcc7205c7407c02ed32e797917341b69b17129b
  - id: bb_theme:brand
    contract:
      component: brand
      group: Shell
      description: 'The bakers.build logo with wordmark: the 200px mark at the top left of the gate''s band, so a gate page''s message rather than its mark is the dominant element. It is a plain image, leaving the screen its h1; its width comes from `component.brand.compact.width` and does not follow the layout density.'
      props:
        type: object
        properties: {}
        required: []
        additionalProperties: false
      slots: {}
    source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/components/brand/brand.component.yml
    hash: c72bdbdc8a9aef460cbd41cd0c81ee4e82724eda97e8be0787a4fabd665b51c1
  - id: bb_theme:button
    contract:
      component: button
      group: Action
      description: Atomic action control with an optional leading icon slot. Renders an anchor when href is set and a button otherwise. Distinct from the submit component, which is form-bound.
      props:
        type: object
        properties:
          label:
            type: string
            title: Label
          href:
            type: string
            title: Href
            description: When set the control renders as an anchor instead of a button.
          type:
            type: string
            title: Button type attribute
            enum:
              - button
              - submit
          disabled:
            type: boolean
            title: Disabled
          icon_only:
            type: boolean
            title: Icon only
            description: Render the icon alone and move the label into aria-label.
          pressed:
            type: boolean
            title: Pressed
            description: Makes the control a TOGGLE and says whether it is on. A `<button>` carries `aria-pressed` true or false; a link (a filter that navigates, such as an assignee avatar on the Board filter bar) carries `aria-current="true"` while it is on, because a link cannot be pressed. On, it takes the primary look, the house look of an active filter chip. Absent, the control is not a toggle and renders as before.
          aria_label:
            type: string
            title: Accessible name
            description: 'Overrides the accessible name when the visible content does not say enough, such as an avatar and a count: "Christian Wiedemann, 18 tickets" for a toggle that shows "CW 18". Wins over the `icon_only` name.'
        required:
          - label
        additionalProperties: false
      slots:
        icon:
          title: Icon
          description: Optional leading icon rendered before the label.
          required: false
      variants:
        - id: neutral
          title: Neutral
          description: White surface, dark text and a subtle border for authentication actions.
        - id: primary
          title: Primary
          description: Dominant weight, used for the New ticket call to action.
        - id: ghost
          title: Ghost
          description: No border, no background — the sidebar collapse toggle and other icon-only controls.
        - id: danger
          title: Danger
          description: Quiet outline in the semantic danger role — transparent background, danger border and text, a danger tint on hover. For intervention actions that stop or end work (Cancel ticket, Cancel run); there is deliberately no filled danger.
    source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/components/button/button.component.yml
    hash: 7c3ec7f557758c9073f503cbe41ce7fd5400ddf021e0145f1aec255d8c6479b0
  - id: bb_theme:canvas
    contract:
      component: canvas
      group: Layout
      description: 'The work surface of the app — the ONE layout component a screen puts into the shell''s `content` slot, and the only place the relation between a screen''s header, its filters, its main region and its inspector is written down. Renamed and generalised from `detail_layout` (BB-378 D9/D12): it is no longer the detail view''s layout but every screen''s. `header` spans the full width; below it a grid places `filters` on the leading edge (236px, sticky), `main` (`minmax(0,1fr)`) and `inspector` (320px), collapsing to a single column below `lg`. Each aside drops out of the grid template entirely when its slot is empty, so a screen that fills only `main` renders one column with no empty gutter — exactly as `detail_layout` already did. It is NOT a scroll container (`items-start`, and no clipping declaration anywhere): a scrolling ancestor here would take the sticky `inspector` and the sticky `filters` their stick and would clip every absolutely positioned picker panel a `meta_row` or a facet control opens (D6, D12, BB-332 R9). THE DEFAULT STORY IS DELIBERATELY THE TWO-REGION CASE — a header, a main region and an inspector, with no `filters` aside — so the reference render is the one that shows the 236px track dropping out of the grid template rather than rendering an empty gutter; `with_filters` is the three-region render. BELOW `lg` A DISCLOSURE `inspector` RENDERS FIRST (BAKERS-57): `max-lg:has-data-inspector-disclosure:order-first` on that flex item puts a closed `inspector` disclosure (one with a `label`, which carries `data-inspector-disclosure`) above `main` on a phone; any other inspector, a full property panel, stays after `main`. From `lg` up the order is unchanged. Order only, no overflow and no scroll container. Below `lg` the `filters` region is also `display: contents` (`max-lg:contents`), so a `filters` panel whose only phone content is its closed sheet dialog (`opener: false`) adds no empty flex item and no gap; from `lg` up the region is unchanged.'
      props:
        type: object
        properties: {}
        required: []
        additionalProperties: false
      slots:
        header:
          title: Header
          description: Full-width region above the grid — normally a `page_header`, which owns the screen's single `<h1>` and, on an entity place, its tabs.
          required: false
        filters:
          title: Filters
          description: 'Leading 236px aside, sticky and absent when unfilled — normally a `filters` component. It is a region of the canvas rather than a layout of its own, so a list screen and a detail screen share one grid (D8). BEING STICKY MAKES IT A STACKING CONTEXT, which is why it also carries a `z-index` above the content grid (`lg:z-40`, below `dialog`''s 50): without one, `main`''s positioned table cells paint over every panel a facet control in this aside opens, and the panel becomes unclickable while staying reachable by keyboard (BB-413 R8). The cure is the `z-index` rather than dropping the stick or clipping the aside — a facet opened low in a long list must be able to open past this aside''s own bottom edge.'
          required: false
        main:
          title: Main
          description: 'The main region — `minmax(0,1fr)`, so it can shrink beside its asides instead of forcing the grid wider. It carries the screen''s route-bearing content: the entity, the view''s rows, the board. It is a vertical stack with a `space-5` gap, so the region owns the rhythm between its children; a single child stretches to the full width.'
          required: false
        inspector:
          title: Inspector
          description: 'Trailing 320px column, sticky and absent when unfilled — normally an `inspector` of `meta_row` properties. Named for its canonical filler, as `header` is for `page_header`. The `sticky` sits on the grid ITEM, as `filters`'' does, so its containing block is the full-height grid area rather than a cell `self-start` has shrunk to its content (BB-414). WHEN A STORY COMPOSES THIS SLOT, the inspector''s rail is ONE `list` node: a container owns its items, so two properties are two ITEMS of one list rather than two entry components. That is a fact about `list` and `inspector`, not about this component — `canvas` is unchanged by it; only what a story composes into the slot is.'
          required: false
    source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/components/canvas/canvas.component.yml
    hash: ec1fc74080599cc1cc3088648afa0cffb7eddc6b1310cef45020e2e1ca3683f7
  - id: bb_theme:gate
    contract:
      component: gate
      group: Shell
      description: 'The product''s second chrome, and the peer of `shell` rather than a variant of it: a flat butter band with the product mark and the slogan beside the page''s own title and content, framing everything standing BEFORE the product (sign-in, workspace choice and create, device sign-in, OAuth, errors), on a surface that is by definition outside every workspace. It carries no navigation and no link out — the rail is workspace-ambient and would render a menu whose entries lead nowhere — and it shares no slot with `shell`. From `lg` the band and the content sit side by side in one rounded frame of about 1100×640px centred on the page; below that the band stacks on top.'
      props:
        type: object
        properties:
          title:
            type: string
            title: Title
            description: The page's heading, its single `h1`. A prop rather than a slot because it is a scalar the page layout supplies once for every screen this chrome frames.
          description:
            type: string
            title: Description
            description: 'One sentence under the heading, naming what this gate is for. Optional: a chooser whose list speaks for itself needs none.'
          claim:
            type: string
            title: Claim
            description: 'The slogan under the mark in the band, plain text and never a heading: the page''s title is its single `h1`. Defaults to the owner''s call to action, "Knead it. Ship it."'
          explanation:
            type: string
            title: Explanation
            description: Optional plain text in the band, continuing the sentence above it, saying why this page asks. A multi-step flow such as onboarding sets one per step; sign-in and the other gates leave it out and render unchanged.
          progress:
            type: string
            title: Progress
            description: The reader's position in a multi-step flow, such as "Step 3 of 4", above the title. It carries `aria-current="step"`. Optional.
          steps:
            type: array
            title: Steps
            description: 'The steps of a multi-step flow, drawn as one segment each above the title. Each has a label and a state: `done`, `current` or `upcoming`. Optional; sign-in and the other gates leave it out.'
            items:
              type: object
              properties:
                label:
                  type: string
                state:
                  type: string
                  enum:
                    - done
                    - current
                    - upcoming
              required:
                - label
                - state
          title_in_band:
            type: boolean
            title: Title in band
            description: Puts the heading and its sentence in the band instead of the slogan, leaving the right side for the form alone. For a multi-step form such as onboarding; off by default.
          focus_title:
            type: boolean
            title: Focus title
            description: Moves keyboard focus to the heading when the gate renders. For a flow that swaps its steps in place, so a screen reader announces the new step; off by default.
        required: []
        additionalProperties: false
      slots:
        mark:
          title: Mark
          description: The product mark above the slogan in the band. A slot and not a prop because a mark is rendered content — an icon component or an image — and props carry scalar data only.
          required: false
        content:
          title: Content
          description: 'The one region a screen fills. A scene opens with `scene: "design-system:gate"` and fills exactly this, the same way a product screen fills `shell`''s `content`.'
          required: false
    source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/components/gate/gate.component.yml
    hash: a47366c2f088046abed2da7a7567815d15c9af70f02e7859616a8496c678c62d
  - id: bb_theme:icon
    contract:
      component: icon
      group: Media
      description: Renders the bakers UI Icons pack through the Drupal Icon API. Storybook provides a preview implementation of icon().
      props:
        type: object
        properties:
          name:
            type: string
            title: Name
            description: Icon id = sprite symbol / source file name (user, team, project, dashboard, eye, arrow-right, lock, alert-triangle, x-circle, info-circle, plus).
          size:
            type: string
            title: Size
            enum:
              - xs
              - sm
              - md
              - lg
              - xl
            default: md
            description: xs 12 · sm 14 · md 16 · lg 20 · xl 24 (px).
        required:
          - name
        additionalProperties: false
      slots: {}
    source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/components/icon/icon.component.yml
    hash: 7dcb6785f511b07e4803281d7efa75e36ba12c0dcdad8d768109448fbcf1eb61
  - id: bb_theme:menu_item
    contract:
      component: menu_item
      group: Shell
      description: One link row of a disclosed menu panel (`role="menu"`), such as the workspace list in `account_switcher`'s `workspace_panel` slot. The current row is set bold and carries `aria-current`, so an open panel names where the reader already is.
      props:
        type: object
        properties:
          label:
            type: string
            title: Label
          url:
            type: string
            title: URL
          current:
            type: boolean
            title: Current
            description: The row is the reader's current location.
            default: false
          mark:
            type: object
            title: Mark
            description: 'Optional leading mark, rendered as a compact `person` (`sm`, image shown whole): the entry''s image, else its initials.'
            properties:
              initials:
                type: string
                title: Initials
              color:
                type: string
                enum:
                  - running
                  - attention
                  - unassigned
                  - lease
                  - offline
                title: Colour key
              picture:
                type: string
                title: Picture URL
          description:
            type: string
            title: Description
            description: Optional secondary text beneath the label, its line breaks kept; absent when empty.
        required:
          - label
          - url
        additionalProperties: false
      slots: {}
    source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/components/menu_item/menu_item.component.yml
    hash: b59452b551ceaa27543c81fb06c2303ea9b4cb8e661dc597faac843821fbd83e
  - id: bb_theme:mode_toggle
    contract:
      component: mode_toggle
      group: Action
      description: 'Appearance picker: Light, Dark or System, where System follows the operating system''s colour scheme. Persists the choice locally through the synchronous mode bootstrap (js/skin.src.js).'
      props:
        type: object
        properties:
          align:
            type: string
            enum:
              - start
              - end
            title: Align
            description: 'Where the panel opens: `start` (default) up from the bottom left, as in the rail''s footer; `end` down from the top right, for a toggle standing in a page corner.'
          label:
            type: string
            title: Accessible label
            description: aria-label for the button.
        required: []
        additionalProperties: false
      slots: {}
    source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/components/mode_toggle/mode_toggle.component.yml
    hash: a7990ce9bcb5346aed7b4443e13434a907dce8527cf004000be25408b5270de3
  - id: bb_theme:nav
    contract:
      component: nav
      group: Navigation
      description: 'The menu tree (renamed from `navigation` — BB-378 D9; short because its container, `sidebar`, is named). Renders the tree from an items array through a recursive Twig macro. Entries are never hardcoded. An entry is a link by default; setting heading makes it a GROUP HEADING — a single disclosure button spanning the row, with no href, because a heading has no destination. A row may carry a mark instead of an icon (a team, rendered through `person`), one create action and one dot menu, each an object and never an array: the dot menu IS the overflow, so an unbounded control strip inside a 28px row has nothing to be. Every open/closed state is an accessible attribute — a disclosure trigger carries aria-expanded and aria-controls, the panel carries the matching id and starts hidden — and no CSS class ever carries state.'
      props:
        type: object
        properties:
          items:
            type: array
            title: Items
            description: Menu tree. A link entry carries title, url, icon and in_active_trail; a group heading carries title and heading, and may carry icon. Any entry may carry open, mark, action, menu and below.
            items:
              type: object
              properties:
                title:
                  type: string
                  title: Title
                url:
                  type: string
                  title: Url
                  description: The destination. A group heading has none.
                full_page:
                  type: boolean
                  title: Full page
                  description: Disable inherited HTMX boost for a full document navigation.
                  default: false
                at_end:
                  type: boolean
                  title: At end
                  description: Start a group anchored at the bottom of the available navigation space.
                  default: false
                icon:
                  type: string
                  title: Icon
                  description: Sprite symbol id rendered before the label. Replaced by mark when both are set.
                in_active_trail:
                  type: boolean
                  title: In active trail
                heading:
                  type: boolean
                  title: Group heading
                  description: 'Render the whole row as one disclosure button rather than as a link: no href, no aria-current, and the children are not indented.'
                open:
                  type: boolean
                  title: Open
                  description: Per-entry disclosure state. Overrides the coarse expanded prop, which is what makes "Workspace and Teams open, Settings closed" expressible.
                mark:
                  type: object
                  title: Mark
                  description: An initials mark rendered through `person` in place of the icon. What distinguishes a team or favorite project row from an icon-led entry, in the collapsed rail too. `picture` replaces the initials with the entity image, contained; empty keeps them.
                  properties:
                    initials:
                      type: string
                    picture:
                      type: string
                    color:
                      type: string
                      enum:
                        - running
                        - attention
                        - unassigned
                        - lease
                        - offline
                action:
                  type: object
                  title: Row action
                  description: One create affordance, rendered as the button component in its ghost + icon_only variant. Earned only by a row that IS the list receiving the addition; a row that merely links to a screen carries none.
                  properties:
                    icon:
                      type: string
                    label:
                      type: string
                    href:
                      type: string
                      title: Href
                      description: Optional destination. Renders the existing action control as a link when set.
                    attributes:
                      title: Attributes
                      description: Optional Drupal Attribute object forwarded to the action control, including dialog request attributes.
                menu:
                  type: object
                  title: Dot menu
                  description: 'One overflow menu: a disclosure over a ul[role=menu] of role=menuitem links. Deliberately not option_picker/option_list, whose role=option would announce an action as a selectable value.'
                  properties:
                    label:
                      type: string
                    open:
                      type: boolean
                    items:
                      type: array
                      items:
                        type: object
                        properties:
                          label:
                            type: string
                          url:
                            type: string
                below:
                  type: array
                  title: Children
                current:
                  type: boolean
                  title: Current page
                  description: 'The item is the current page itself: a white (`bg-surface`) box with a 1 px border, radius-md, medium weight, `aria-current="page"`. Only one item per nav is current; an `in_active_trail` ancestor only gets medium weight.'
          expanded:
            type: boolean
            title: Sub-navigation disclosed
            description: Coarse default for every disclosure. Defaults to false; an entry in the active trail is disclosed regardless, and a per-entry open wins over both.
          id:
            type: string
            title: Id
            description: Base id; every disclosure panel derives its id from it.
          label:
            type: string
            title: Accessible label for the navigation landmark
        required: []
        additionalProperties: false
      slots: {}
      variants:
        - id: main
          title: Main
          description: The navigation with the Settings sub-navigation closed.
        - id: current_in_trail
          title: Current in trail
          description: Projects › project › Tickets where only Tickets is current.
    source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/components/nav/nav.component.yml
    hash: 03c64fe51314032b0fffcb1f251cf87a477eecf2d5b9cef7f952829c040fb314
  - id: bb_theme:option_list
    contract:
      component: option_list
      group: Action
      description: 'The shared checkable option list — one panel markup with two consumers: the property pills inside a create or edit dialog, and the inline edit control on a detail screen. Without input_name it is presentational and accessible only: a listbox whose rows carry aria-selected, with the check icon as the selected marker, holding no form state and emitting no input — the hidden inputs of the form-bound case belong to option_picker, because only the picker knows whether the pick writes now or when the form does. WITH input_name every row carries a real form control of that name at the marker''s own position, checked from the same selected data, so the list SELECTS rather than only displaying a selection; that control is what makes a facet operable with JavaScript disabled, the same standard the panel''s native <details> is held to. Clearing is the FIRST ROW of this list, marked when nothing else is, rather than a button above it or a native option — so "no runner" reads as a value the operator chose. It is the one row that carries NO form control: an empty submitted value is a constraint a search backend matches nothing against rather than the absence of one, so clearing is an ADDRESS (clear_url, rendered as a link) and not a value. Without clear_url the row is the presentational marker only, which is the right reading when nothing is chosen. Creating is its mirror image and therefore the LAST row: clearing picks a value, creating performs an action, which is also why the create row is a button in a presentational row rather than a listbox option. WITH submit_name every row IS a named submit trigger of the enclosing form instead, which is the third mode and the one an inline edit control needs: the inline picker emits no hidden inputs because the pick is the write, so there is no later submit for a carried value to reach, and the row therefore submits now. The three modes are exclusive and submit_name wins. The selected marker sits on the RIGHT of each row, so every label starts at the same left edge and a scanned list stays calm. Part of the pattern written in designbook/design-system/action-pattern.md. A filter panel adds per-row counts, team groups and person marks, a Select all / Clear row, a live `<k> of <m> selected` summary and an Apply submit (Figma 95:1096, 95:1947); every addition is a presentational row inside the listbox, like the create row. The summary row (`<k> of <m> selected`, with Apply) is pinned to the bottom of a scrolling panel, so it stays visible however long the list is. The same footer carries the quick choices and their Clear (Figma 102:13055, "Only open states"). A keyed picker (the ticket Parent facet) adds a key column, a heading with the live match count and a keyboard hint.'
      props:
        type: object
        properties:
          clearable:
            type: boolean
            title: Clearable
            description: Prepend the clear row as the first row of the list. It carries the same marker as every other row and shows the checkmark when nothing else is selected, which is what makes "cleared" a value the operator picks rather than an absence they have to produce.
          clear_label:
            type: string
            title: Clear row label
            description: 'Label of the clear row. Defaults to an em-dashed none marker: — none —. Name the field''s own empty state where it reads better ("No runner").'
          clear_url:
            type: string
            title: Clear row address
            description: 'The address this list would be at with nothing chosen. Given one, the clear row becomes a LINK to it — which is how a facet is reset without submitting anything. The row carries no form control of its own, deliberately: an empty submitted value in a GET query is a real constraint to a search backend rather than the absence of one, so a control here narrowed the result set to nothing instead of widening it. Omit it where clearing is a no-op, i.e. where nothing is chosen; the row then stays the presentational marker that says so. A caller that holds no address renders no link rather than a dead one.'
          clear_control:
            type: boolean
            title: Clear row is a form control
            description: Default false. When true on a single-value control list with `clearable` and no `clear_url`, the clear row is a radio of the same name posting "", so a form can empty the field. Opt-in, because for a facet an empty value matches nothing. Ignored for a multi-value list.
          creatable:
            type: boolean
            description: Append a create row as the LAST row of the panel, so a picker can offer to create the thing being looked for without leaving the dialog. It is a button in a presentational row rather than a listbox option, because an action is not a value. Rendered and reachable; it writes nothing here.
            title: Creatable
          create_label:
            type: string
            title: Create row noun
            description: 'The thing being created, as it reads in the invitation: "label" gives "+ New label". The disclosure handler replaces the invitation with the typed query when there is one.'
          input_name:
            type: string
            title: Form control name
            description: When set, every row carries a real form control of this name, so the list SELECTS rather than merely displaying a selection. Without it the rows stay presentational, which is what every caller before the facets needed. The control is what makes a facet operable with JavaScript disabled — the same standard the panel's native <details> is held to.
          submit_name:
            type: string
            title: Submit trigger name
            description: 'When set, every option row IS a named submit trigger of the enclosing form — `<button type="submit">` carrying this name and the row''s own value — so picking a value and submitting it are one act. This is the shape an `option_picker` in its `inline` variant needs, and it is what makes that variant''s contract honest instead of worked around: the inline variant emits no hidden inputs "because the pick is the write", so there is no later submit for a value-carrying input to reach. On the server the `name=value` pair identifies which row was pressed — several controls sharing one name and distinguished by value, which is the mechanism a form''s ordinary buttons already use — so reading the pick back needs nothing new. Exclusive with `input_name`, and this one wins: a row cannot be both a value to carry and the submission of that value, and a caller stating both has stated the write-now intention too. Every submit row carries `formnovalidate`, because this control submits ONE field''s value while sitting in a form that may hold another field''s constraint, and the browser refuses a submit for an empty required field before any script sees the event. The clear row and the create row are untouched by this mode: clearing is an ADDRESS and carries no control at all, and creating is already a real button.'
          input_type:
            type: string
            enum:
              - checkbox
              - radio
            title: Control kind
            description: 'Follows the field, not the styling: `checkbox` for a field that holds several values, `radio` for one. Paired with `multiple`, which is the ARIA half of the same fact.'
          multiple:
            type: boolean
            title: Multiple
            description: Mark the listbox multi-selectable. It paints no marker box; in every mode unselected rows show no marker at all and selected rows show only the checkmark, while the marker keeps its fixed space so labels never shift.
          name:
            type: string
            title: Field name
            description: The field this list belongs to. Carried as a data attribute so the disclosure handler and a later write can find the rows of one field.
          options:
            type: array
            title: Options
            description: The rows, in the order they are offered.
            items:
              type: object
              properties:
                value:
                  type: string
                label:
                  type: string
                selected:
                  type: boolean
                description:
                  type: string
                count:
                  type: string
                  title: Count
                  description: A preformatted figure shown at the row's trailing edge, e.g. the tickets an entry stands for (`214`).
                group:
                  type: string
                  title: Group
                  description: The heading the row is listed under. A heading row is drawn whenever the group differs from the previous row's, so rows of one group must be adjacent.
                initials:
                  type: string
                  title: Initials
                  description: Up to two letters for a person mark in front of the label; the row of a person.
                color:
                  type: string
                  enum:
                    - running
                    - attention
                    - unassigned
                    - lease
                    - offline
                  title: Mark colour
                  description: The person mark's colour key, as `person` declares them.
                key:
                  type: string
                  title: Key
                  description: A mono key column before the label, e.g. a ticket key; part of the label, so the picker search matches it too.
                avatar:
                  type: string
                  title: Avatar URL
                  description: Optional 20 px avatar image before the label; falls back to initials/color.
          bulk_actions:
            type: boolean
            title: Bulk actions
            description: A control list with several values gets a `Select all` and a `Clear` action above its rows. Both act on the rows still visible after a search, change only the checkboxes and submit nothing; the enclosing form applies them.
          summary:
            type: boolean
            title: Summary
            description: A control list with several values ends with `<k> of <m> selected`, kept current as rows are checked.
          apply_label:
            type: string
            title: Apply label
            description: When set, the list ends with a primary submit button of this label for the enclosing form, so nothing changes before it is pressed.
          auto_apply:
            type: boolean
            title: Auto apply
            description: The enclosing form applies every change by itself when scripting runs (e.g. an htmx GET on change), so the Apply button is only rendered for a visitor without JavaScript; with scripting it is removed. The summary row stays pinned to the bottom of a scrolling panel in every mode.
          quick_choices:
            type: array
            title: Quick choices
            description: Named selections a control list with several values offers in its pinned footer, beside a Clear action ("Only open states"). A choice checks exactly its values and unchecks every other row; Clear unchecks every row. Both act on all rows, hidden by a search or not, report the change and leave submitting to the enclosing form, like Select all. A value the list has no row for is ignored.
            items:
              type: object
              properties:
                label:
                  type: string
                  title: Label
                  description: What the choice is called, e.g. `Only open states`.
                values:
                  type: array
                  title: Values
                  description: The option values the choice selects.
                  items:
                    type: string
          heading:
            type: string
            title: Heading
            description: Names the rows above them, followed by the count of rows the picker search leaves ("Parent tickets · 3 matches"). Absent renders no heading.
          hint:
            type: string
            title: Hint
            description: A quiet last row, such as the keyboard hint of a searchable picker ("↑↓ select · Enter apply · Esc close"). Absent renders none.
        required: []
        additionalProperties: false
      slots: {}
    source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/components/option_list/option_list.component.yml
    hash: 9e98fdbd83777e34fc85051706b34bfce48175ecf7ad0d5397e6bd8f68b844a2
  - id: bb_theme:option_picker
    contract:
      component: option_picker
      group: Action
      description: 'A trigger plus an option_list popover, in three variants over ONE component. facet is a labeled, full-width list filter. field is the PROPERTY PILL of an add or edit surface — a small rounded chip of icon plus text in the form''s pills row beneath the text lines — which carries hidden inputs and writes when the form does; inline makes the displayed value itself the trigger and writes on pick, because for a reversible field the pick IS the write. They are one component deliberately: the dialog pattern and the inline pattern have to be one agreed pattern rather than two that happen to look alike. The pill renders BOTH the field name and the value once one is set — "Runner · cw-framework" — and the field name alone when nothing is: it used to swap one string for the other, and a bare value cannot be told apart from the field''s own name, so a pill reading "backend, ui" could as easily have been a field called that. The inline variant does not repeat the field name, because it sits in a labelled meta_row and the same word twice on one line reads as two fields. SEVERAL selected values render as the first value plus a +N count, which is what fits a 28px pill without wrapping the row it sits in; the panel is left to option_list, which already owns multi-select properly, so nothing of it is duplicated here. An OVER-LONG value is bounded and truncated so one long term cannot stretch a pill row off the surface, and its full text stays reachable in the title attribute and in the state-carrying aria-label, while the panel may grow with its content up to a ceiling so a long term is legible where it is actually chosen. Each of those three is a second-iteration change (C17, C18, C19), made after the human read the rendered screens; this is the one pre-existing component the no-modification boundary was lifted for. The control carries a state-carrying aria-label in both variants, because the surface has no visible labels and the accessible name is therefore the only name the control has. role=combobox plus aria-haspopup=listbox say what the pill is; the focus management and aria-activedescendant that a combobox owes its user belong to the ticket that makes these dialogs interactive (spec D14). Clearing is NOT here — it is the first row of the option_list in the panel. searchable renders a search input at the top of the panel and the handler really filters the rows that are rendered; where the candidates come from is still a boundary, and belongs to whichever ticket gives that field real candidates. The open state is aria-expanded on the trigger plus hidden on the panel, both rendered from the open prop, so the states are readable with JavaScript disabled. Which fields may be inline-edited at all is decided in designbook/design-system/action-pattern.md. BAKERS-520: an empty value shows empty_label ("None") in the meta colour instead of the field label or a dash; the panel is the white surface with the shadow-3 elevation, and an inline picker''s panel opens downward from the trigger''s start without flipping.'
      props:
        type: object
        properties:
          label:
            type: string
            title: Field name
            description: The field's own name. Shown ON the pill both when nothing is set and beside the value when something is, and used to derive the accessible name when aria_label is not given — so a pill can never be read as a value nor come out nameless. The inline variant omits it visibly, because its row already carries it.
          value_label:
            type: string
            title: Current value label
            description: The displayed value, for a field that holds ONE. Rendered beside the field name on a pill, and it IS the trigger on the inline variant. For several values use value_labels instead — a pre-joined string still renders, as one long value with no count.
          value_labels:
            type: array
            title: Current value labels
            description: 'The selected values as a list, which is what a multi-value field passes. Rendered as the first value plus a `+N` count, so the pill states how many are set instead of hiding it: `multiple` used to be visible only as the `[]` on a submitted input name. The full list still reaches the operator through the title attribute and the accessible name.'
            items:
              type: string
          aria_label:
            type: string
            title: Accessible name
            description: The state-carrying accessible name, in the form "Change runner. Currently no runner is set." Rendered for both variants, because with no visible label this is the only name the control has. Derived from label and value_label when omitted, so it is never empty.
          icon:
            type: string
            title: Leading icon
            description: Sprite symbol drawn before the text. A pill is icon plus text; the icon is what makes a row of pills scannable at a glance.
          compact:
            type: boolean
            title: Compact facet
            description: 'A facet in a toolbar row: its label is read by assistive technology but not shown, and the picker keeps its own width instead of filling the row. Ignored outside the facet variant.'
          prominent:
            type: boolean
            title: Prominent
            description: Render this pill visually heavier, for a property that is not a peer of the others in its row. Use it for at most one pill — on the create dialog that is workflow, which decides the ticket's whole state flow and cannot be changed cheaply afterwards. Ignored by the inline variant.
          bare:
            type: boolean
            title: Bare
            description: 'The inline variant without a control border, background or icon: the value and a chevron, a plus without a ring beside chips. For a rail whose label column already says the value is a property. Ignored outside the inline variant.'
          chevron:
            type: boolean
            title: Trailing chevron
            description: 'A field pill ends in a chevron instead of starting with an icon: the filter row of a listing (BAKERS-466), where every pill reads "State ⌄". Ignored by the facet variant, which has its own, and by the inline variant, which always has one. Such a pill with a value is drawn filled, so a narrowed list reads as narrowed at a glance.'
            default: false
          mono:
            type: boolean
            title: Monospaced value
            description: Sets the trigger's value in the mono face, for a machine identifier such as a runner's name.
            default: false
          value_markups:
            type: object
            title: Value markups
            description: 'Rendered values keyed by value, such as a person''s avatar and name. A bare trigger and its chips show them in place of the label; the label stays the accessible name and the title. An entry may instead be a mapping of `bb_theme:person` props (it has a `display_name`), which renders that person: a story cannot pass rendered markup.'
          open:
            type: boolean
            title: Panel open
            description: Drives aria-expanded on the trigger and hidden on the panel. The disclosure handler flips the same two attributes at runtime.
          multiple:
            type: boolean
            title: Multiple
            description: 'The field holds several values at once. Two things follow, and until the second iteration only the first existed: the hidden inputs submit under `name[]` rather than `name`, AND the trigger renders the selection as the first of value_labels plus a `+N` count instead of pretending there is one value. The panel''s side of multi-select belongs to option_list (aria-multiselectable, a marker box per row) and is deliberately not duplicated here.'
          searchable:
            type: boolean
            title: Searchable
            description: Render a search input at the top of the panel. The disclosure handler filters the rendered rows on input, hiding non-matching ones with the hidden attribute. It does not FETCH candidates — that half is still a boundary.
          selected_chips:
            type: boolean
            title: Selected chips
            description: Opt-in. Render each selected value as its own removable chip beside the trigger, identified by value rather than by label index, so two accounts that share a display name can be removed independently. Other pickers keep the first-value-plus-count trigger. A chip's remove control is a type=button and does not submit the enclosing form.
          selected:
            type: array
            title: Selected identities
            description: The currently selected values as `{value, label, url?}` rows. Used when selected_chips is on so a removal names the account it will drop. A row with `url` renders its chip label as a link to that page, beside the trigger.
            items:
              type: object
              properties:
                value:
                  type: string
                label:
                  type: string
                url:
                  type: string
          autosave:
            type: boolean
            title: Autosave
            description: 'The pick is the write: a pick that changes the checked options submits the enclosing form, whose answer replaces it. An unchanged pick or a dismissal submits nothing. An open multi-select panel stays open across the answer, with its search text and the toggled row focused; removing a chip leaves it closed. A request that fails or is aborted says "Not saved." at the field. Used by the inline variant on a ticket''s Details, where the form keeps its Save only without JavaScript. Default false.'
          status:
            type: string
            title: Field status
            description: 'What the last write of this field did, said beside the value: "Saved", or the error that refused it. Rendered with autosave, as a status region the trigger is described by; a new pick clears it.'
          invalid:
            type: boolean
            title: Refused
            description: 'The status is an error: the trigger is marked aria-invalid and the status is an alert in the attention ink, the state carried by the status''s data-invalid attribute.'
          save_state:
            type: string
            title: Save state
            enum:
              - saving
              - saved
              - refused
            description: 'The last write as a state, rendered with save-status at the start of the status region: a spinner while saving, a check once saved, an error mark when refused. `status` stays the visible text after it, so a refusal names its reason; `refused` marks the field invalid as `invalid` does. Omitted, the region shows `status` alone.'
          search_url:
            type: string
            title: Server search URL
            description: With searchable set, the search box fetches option_list rows for the typed text from this URL (as the `q` parameter) and swaps them into the panel instead of filtering the rendered rows, so candidates beyond the first rendered page are found. Unset keeps the local filter.
          search_label:
            type: string
            description: Accessible name of the search box. Defaults to the placeholder, because a placeholder is not a reliable accessible name on its own and this control must have one.
            title: Search field accessible name
          search_placeholder:
            type: string
            title: Search placeholder
          name:
            type: string
            title: Field name
            description: The name the hidden inputs of the field variant submit under.
          values:
            type: array
            title: Selected values
            description: The values the field variant submits as hidden inputs. The inline variant emits none, because the pick is the write.
            items:
              type: string
          id:
            type: string
            title: Id
            description: Base id; the panel derives its id from it unless panel_id is given.
          panel_id:
            type: string
            title: Panel id
            description: Explicit id for the panel, which the trigger points its aria-controls at.
          empty_label:
            type: string
            title: Empty label
            description: Text shown as the value when nothing is selected, also before the "+" of selected_chips. Default "None".
            default: None
        required: []
        additionalProperties: false
      slots:
        options:
          title: Options
          description: The panel's option rows — normally an option_list component.
          required: false
      variants:
        - id: facet
          title: Facet
          description: A labeled full-width filter using the existing option list and form submission behavior.
        - id: field
          title: Field
          description: The property pill of an add or edit surface — a rounded outline chip of icon plus text in the form's pills row, carrying hidden inputs; the value is written when the form is submitted.
        - id: inline
          title: Inline
          description: The displayed value is the trigger and there are no hidden inputs, because the pick is the write. It carries a persistent edit affordance at rest — a control border and a trailing chevron — so a property reads as editable without hovering. Only reversible fields may use it.
        - id: row
          title: Row
          description: 'A menu row inside another picker''s panel — the field name, its value (or "Any") and a chevron — whose own panel covers that panel and leads with a back control naming the field. For a stack of filters behind one pill ("More filters", BAKERS-466): the list drills in instead of opening a popover on a popover.'
        - id: empty_none
          title: Empty (None)
          description: Inline picker with no value showing "None".
    source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/components/option_picker/option_picker.component.yml
    hash: 2c84e9aa9be9cf8e421b76069d3482137934eb25be644d6dd269a233c02c8acb
  - id: bb_theme:page_header
    contract:
      component: page_header
      group: Layout
      description: 'The header of a SCREEN (renamed from `content_header` — BB-378 D9/D13, after Ant Design, Primer and Atlassian, which all ship a `PageHeader` for exactly this): what the screen is, what can be done to it, and — on an entity place — which of its faces you are looking at. It fills `canvas.header` and owns the screen''s single `<h1>` (D5); every further heading on the screen is a `zone` heading and renders `<h2>`. It exists because the add action is owned by the screen that can receive the addition rather than by the shell chrome — a global "Add entity" button in a top bar cannot know whether the screen under it accepts additions, so it either shows an action that sometimes lies or hides one that sometimes puzzles. The actions slot is right-aligned by this component, so every screen puts its actions in the same place. Filling nothing is the supported case: a screen that cannot add renders no action at all, rather than a hidden or disabled one. The tabs of an entity place live here too rather than in a chrome component of their own (D7). The rule is written in designbook/design-system/action-pattern.md. The description line carries the fixed id `page-header-description` (one page header per page), so an htmx swap can refresh it out of band.'
      props:
        type: object
        properties:
          title:
            type: string
            title: Screen title
            description: What this screen is. Rendered as the region's h1 on up to two lines; a longer title is clamped and shows in full on hover.
          editing:
            type: boolean
            title: Editing the title
            description: 'With a filled `heading` slot holding a labelled title field: the field runs across the header''s width and the heading sets its label at item-title size instead of the page title''s (BAKERS-520).'
            default: false
          description:
            type: string
            title: Sub-line
            description: One line of context beneath the title, where the screen needs it. Its plain text is also the line's hover title when the `subline` slot is filled.
        required: []
        additionalProperties: false
      slots:
        breadcrumb:
          title: Breadcrumb
          description: Optional trail ABOVE the title row, still inside this header. Normally a `breadcrumb` component. Empty is the normal case and renders no extra row — Default and With tabs stay one title row. Not a Drupal breadcrumb region.
          required: false
        leading:
          title: Leading
          description: Optional mark to the left of the title — a project logo beside the name. Renders in the title row, outside the h1, so the mark is not part of the heading's accessible name. Filling nothing is the normal case and the title row is unchanged.
          required: false
        heading:
          title: Heading
          description: 'Replaces the `title` prop''s plain text INSIDE the h1, for the case where a screen''s heading is the thing being edited. A screen that shows one object — the workspace screen — carries that object''s name as its heading, and the name is a reversible field, so it is edited in place: the heading holds a `bb_theme:form_input` (BB-420 Task 31; formerly the bespoke `text_line`) rather than a string. Filling nothing is the normal case and renders the `title` prop exactly as before. The h1 is kept rather than swapped for a div: an editable heading is still the region''s heading, and a text input contributes its value to the heading''s accessible name.'
          required: false
        subline:
          title: Sub-line markup
          description: 'Replaces the `description` prop''s plain text INSIDE the sub-line, for a line that carries markup: a ticket''s "created by X · 3 weeks ago", whose age is a `time` element with the exact date on hover. Filling nothing is the normal case and renders the `description` prop exactly as before.'
          required: false
        actions:
          title: Actions
          description: Right-aligned actions this screen owns — typically the icon-only primary add action. Leave it empty on a screen that cannot add, and the affordance is then absent rather than disabled.
          required: false
        links:
          title: Links
          description: The ticket's link strip under the sub-line — normally a `link-strip` component. Renders as its own row below the title row and above the tabs. Empty renders no row.
          required: false
        tabs:
          title: Tabs
          description: The faces of an entity place, rendered BELOW the title row and above this header's bottom border so the active tab reads as attached to the body it reveals — normally a `tabs` component. D7 folds them in here rather than into a second chrome component whose only content would be a header and a tab row. Empty on every screen that is not an entity place, and the header then renders exactly one row.
          required: false
    source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/components/page_header/page_header.component.yml
    hash: 8cc99f45ba61876c5e49b84f9028197848bad7cdcaf816006a7c7e73907ec5a8
  - id: bb_theme:period-range
    contract:
      component: period-range
      group: Data Display
      description: 'Harvest-style period switch for a statistics page: a kind dropdown (Today, Yesterday, Week, Month, Quarter, Year, All time, Custom; Today and Yesterday select the day kind on that UTC date, labelled "Today · 19 Nov 2026 (UTC)"), previous/next buttons around the period label that opens a picker popover, an optional "Return to this <kind>" link, and the comparison text "vs. <previous period>". A GET form carrying hidden <name>[period|date|start|end] inputs; with `action` set every navigation submits it, without `action` (Storybook) it only updates in place. Date math and labels come from the pure functions exported by period-range.src.js (periodOf, shift, comparisonOf, labelOf); the Alpine component `periodRange` from the same file drives the markup. The component formats nothing on the server and fetches nothing.'
      props:
        type: object
        properties:
          kind:
            type: string
            enum:
              - day
              - week
              - month
              - quarter
              - year
              - all
              - custom
            title: Period kind
          date:
            type: string
            pattern: ^[0-9]{4}-[0-9]{2}-[0-9]{2}$
            title: Anchor date
            description: The selected day, or any day inside the selected week/month/quarter/year (YYYY-MM-DD). Defaults to today.
          start:
            type: string
            pattern: ^[0-9]{4}-[0-9]{2}-[0-9]{2}$
            title: Custom start
            description: First day of a custom range (YYYY-MM-DD), inclusive.
          end:
            type: string
            pattern: ^[0-9]{4}-[0-9]{2}-[0-9]{2}$
            title: Custom end
            description: Last day of a custom range (YYYY-MM-DD), inclusive.
          today:
            type: string
            pattern: ^[0-9]{4}-[0-9]{2}-[0-9]{2}$
            title: Today
            description: The day treated as today (YYYY-MM-DD). Fixed in stories for deterministic output; defaults to the real UTC today.
          action:
            type: string
            title: Form action
            description: 'URL the GET form submits to. Empty: no submit, the control only updates itself (Storybook).'
          name:
            type: string
            title: Parameter prefix
            default: filter
            description: 'Prefix of the hidden inputs: <name>[period], <name>[date], <name>[start], <name>[end].'
          params:
            type: array
            title: Kept parameters
            description: Further query parameters the form submits unchanged, e.g. other filters of the page, as hidden inputs.
            items:
              type: object
              properties:
                name:
                  type: string
                value:
                  type: string
              required:
                - name
                - value
        required:
          - kind
        additionalProperties: false
      slots: {}
    source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/components/period-range/period-range.component.yml
    hash: 4cfee2462163b56b7deab67be8f597a4f612899a2d16d568c3290a0835312cb2
  - id: bb_theme:person
    contract:
      component: person
      group: Data Display
      description: 'ONE identity, rendered the same way everywhere: the initials circle, the display name, and the mail address beneath it. It exists because four different rows of the organisation surface name a person — a workspace or project member, a group''s owner, a project''s owner, a team''s owner — and a fragment repeated four times drifts in four directions. The initials circle is this component''s own markup rather than a component of its own: it had one, and once every direct caller was repointed here the only thing composing it was this file, which is the single-caller component the theme forbids. It is also the mapping target of `user.user.compact`, so a person read out of the sample data and a person written into a story render identically. An app account has no mail address; the line is then absent rather than blank, because a dash where an address belongs reads as a missing value rather than as a kind of account that has none. `placeholder` draws the dashed empty avatar of an unassigned ticket.'
      props:
        type: object
        properties:
          variant:
            type: string
            enum:
              - full
              - compact
              - profile
            title: Variant
            description: '`full` is the circle with the name and the mail beneath it — an identity that is the subject of its row. `compact` is one line and no mail, for an identity that is a control or a cell: the circle plus the name where a name is given, and the circle alone where it is not. `profile` is the subject of a whole page — the account overview: a large mark centred above the name in the display type role, with `subtitle` beneath and no mail. Default `full`.'
            default: full
          display_name:
            type: string
            title: Display name
            description: The person's own name. `user.display_name` in the model, which is computed. Optional in `compact`, where a caller that already renders its own label wants the circle alone.
          initials:
            type: string
            title: Initials
            description: The two or three letters drawn in the circle. The one required prop — a circle with nothing in it identifies nobody. Rendered whenever `picture` is absent.
          picture:
            type: string
            title: Profile picture URL
            description: 'A rendered image URL for the circle, e.g. `user.user_picture` (BB-507). Optional: initials are the fallback for any account without one, which is why initials stays the required prop.'
          image_fit:
            type: string
            enum:
              - cover
              - contain
            title: Image fit
            description: How `picture` fills the mark. `cover` crops it to the circle, the right fit for a profile picture. `contain` centres the whole image inside the circle without cropping, for a project or group image of any aspect ratio. Default `cover`.
            default: cover
          subtitle:
            type: string
            title: Subtitle
            description: One secondary line beneath the name, e.g. the developer title. Rendered in `full` and `profile`, omitted when empty; `compact` has no room for it.
          subtitle_datetime:
            type: string
            title: Subtitle instant, ISO 8601
            description: Set when the subtitle is a point in time (a review's date); the subtitle then renders as `bb_theme:time` with its full date on hover.
          subtitle_title:
            type: string
            title: Subtitle full date shown on hover
          mail:
            type: string
            title: Email
            description: Rendered beneath the name, and only in `full`. Omit it for an app account, which has none.
          color:
            type: string
            enum:
              - running
              - attention
              - unassigned
              - lease
              - offline
            title: Colour key
            description: 'Which token tints the circle. PASSED IN, NEVER DERIVED: a deterministic per-user colour is a decision about a user, not about a span, so whoever knows the user picks the key and this template only maps it onto a token.'
          size:
            type: string
            enum:
              - sm
              - md
            title: Size
            description: The circle's scale. `md` for a member list, where the row is the person; `sm` for an owner cell, where the person is one column of something else.
          url:
            type: string
            title: Url
            description: Optional destination. When set, the identity is a link — the signed-in account in the rail foot points at the account's own profile.
          placeholder:
            type: boolean
            title: Placeholder
            description: 'A dashed empty circle at the avatar size instead of initials or a picture: an unassigned ticket. The display name (e.g. "Unassigned") renders grey.'
        required:
          - initials
        additionalProperties: false
      slots: {}
    source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/components/person/person.component.yml
    hash: 53ee3a87bb5afb5533eebe3c441a862076a8c7986e9393c26db47275b0b9dab8
  - id: bb_theme:segmented_control
    contract:
      component: segmented_control
      group: Action
      description: A horizontal group of mutually exclusive positions. List filters are links, exactly one active and marked aria-current="page". In-page filters pass items[].value plus `state` (an ancestor Alpine key) and render buttons with aria-pressed. With `name` it is a form field that submits the chosen item's value. It is not page navigation and not an entity tab — that is `tabs`, bound to `page_header`'s `tabs` slot, which switches the subject of an entity page.
      props:
        type: object
        properties:
          label:
            type: string
            title: Accessible name
            description: aria-label for the segmented control group (e.g. Closed rows); the visible field label when `name` is set.
          state:
            type: string
            title: Alpine state key
            description: Ancestor Alpine data key for in-page buttons. When set, items with `value` render as buttons that assign this key.
          items:
            type: array
            title: Positions
            description: Ordered mutually exclusive positions. Link filters set url and exactly one active true. In-page filters set value and the sibling `state` prop.
            items:
              type: object
              properties:
                label:
                  type: string
                  title: Label
                  description: Position text.
                url:
                  type: string
                  title: URL
                value:
                  type: string
                  title: Value
                  description: In-page filter value assigned to `state` on click, or the value the form field submits.
                active:
                  type: boolean
                  title: Active
                  description: Selected link position, rendered as aria-current=page; the initial choice of a form field.
                count:
                  type: integer
                  title: Count
                  description: How many rows the position holds, set apart from the label.
              required:
                - label
          initial:
            type: string
            title: Initial value
            description: 'In-page filter only: the value selected first. When set, the control holds `state` in its own Alpine scope instead of reading it from an ancestor.'
          name:
            type: string
            title: Field name
            description: Makes the control a form field that submits the chosen item's `value`; `label` is then shown above it and `active` marks the initial choice. Wins over `state`.
        required: []
        additionalProperties: false
      slots: {}
    source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/components/segmented_control/segmented_control.component.yml
    hash: 72d31ad2462db7fba4193354b67a99097a3ea311804a7fdcbb8c8f7ad0eeeda3
  - id: bb_theme:shell
    contract:
      component: shell
      group: Shell
      description: 'The application shell — declared once and inherited by every screen scene, never re-composed per screen. BB-503 removes the header entirely: the shell is now a collapsible navigation rail beside a main column that holds the screen content, with an overlay layer last for dialogs. `content` is the one region a screen fills, and it is deliberately NOT a scroll container: a scrolling ancestor here would take a sticky `inspector` and a sticky `filters` their stick and clip every absolutely positioned picker panel. Every region renders only when its slot is filled, so a screen that supplies content alone renders exactly as before.'
      props:
        type: object
        properties: {}
        required: []
        additionalProperties: false
      slots:
        sidebar:
          title: Sidebar
          description: The shell's navigation landmark — normally the sidebar component, which carries the workspace switcher at its head, the primary navigation, and the signed-in account at its foot.
          required: false
        content:
          title: Content
          description: Main content area where screens and section scenes inject their content.
          required: false
        overlay:
          title: Overlay
          description: Overlay layer stacked above the shell — the dialog surface.
          required: false
    source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/components/shell/shell.component.yml
    hash: b5e42c94b8bc608b027a1c426b29b453d2c51f97db7c1929e28760aaa3a26d88
  - id: bb_theme:sidebar
    contract:
      component: sidebar
      group: Shell
      description: 'Linear-style left navigation rail: workspace switcher on top, the primary navigation below it, a collapse toggle on the rail''s right edge and an actions area at the foot. Collapsed it keeps the icons and drops the labels; the toggle drives the state and its accessible attributes at runtime.'
      props:
        type: object
        properties:
          id:
            type: string
            title: Id
            description: Base id for the rail; the collapsible body derives its id from it.
          label:
            type: string
            title: Accessible label for the rail landmark
        required: []
        additionalProperties: false
      slots:
        workspace:
          title: Workspace
          description: Workspace switcher at the head of the rail.
          required: false
        navigation:
          title: Navigation
          description: Primary navigation — the rail is the navigation landmark.
          required: false
        actions:
          title: Actions
          description: Optional actions at the foot of the rail.
          required: false
      variants:
        - id: collapsed
          title: Collapsed
          description: 'Collapsed rail: workspace mark, toggle beneath it, icon-only nav.'
    source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/components/sidebar/sidebar.component.yml
    hash: c733bf2d204a65fe2133dfe1275aa766aa0db0b8fffe2d0e2f7586586c816cb4
  - id: bb_theme:stat-tile
    contract:
      component: stat-tile
      group: Data Display
      description: 'One figure, named and attributed: a value, what it counts, and the source it is read from. The source is a required prop rather than an optional footnote because BB-333 D11 makes every figure on a dashboard name the entity and field behind it — a number whose provenance is invisible is a number nobody can check, and one of the five figures these dashboards want has no source at all yet, which only shows if every tile is asked the question. The tile knows no scope and no screen: it never resolves a query, never formats a count and never decides which window it is showing, so the same component carries a per-state count, a 24-hour total and a per-person capacity figure without a branch. The kpi size lays the same figure out as the Insights answer strip (Figma 84:226): label and info on top, value and unit, comparison chip and previous value, detail line; abbreviated values carry their exact value on hover and focus (Figma 90:1104).'
      props:
        type: object
        properties:
          value:
            type: string
            title: Value
            description: The figure itself, already formatted by the caller. A string rather than a number so a tile can read "3" or "—" or "1.4k" without the component owning a number format.
          label:
            type: string
            title: Label
            description: What the value counts. The tile's accessible name is built from label and value together.
          source:
            type: string
            title: Source
            description: Where the figure is read from — an `entity_type.field`, an endpoint, or the file whose flag decides the set. Rendered as the tile's faint footnote (BB-333 D11/C3).
          window:
            type: string
            title: Window
            description: The period the figure covers, where it has one (`last 24 h`, `rolling 30 d`). A tile that counts a present state carries none.
          tone:
            type: string
            enum:
              - neutral
              - attention
              - muted
              - critical
            title: Tone
            description: 'Optional accent on the value. Never the only carrier of meaning: the label and the value say the same thing in text, so the tile stays readable in greyscale (BB-333 C2). `muted` greys the value for a figure withheld as a small sample (shown as —). `critical` colours the value and the `detail` line of a figure that is past its limit.'
          size:
            type: string
            enum:
              - default
              - kpi
            title: Size
            description: '`default` is the dashboard tile. `kpi` is the Insights answer-strip tile: the label with its info trigger on top, the value with its unit, the comparison chip with the previous value, and the detail line; the source moves into the info disclosure.'
            default: default
          comparison:
            type: object
            title: Comparison
            description: The same figure for the comparison period, all strings preformatted by the caller (FigureRenderer::tiles()); the tile does no arithmetic. direction picks the arrow; the delta text always names the change, so direction is never colour-only.
            properties:
              value:
                type: string
                title: Previous value
              label:
                type: string
                title: Comparison label
                description: Already prefixed, e.g. "vs. Q3 2026".
              delta:
                type: string
                title: Change
                description: e.g. "+14 %", "-9 %", "0 %", "—".
              direction:
                type: string
                enum:
                  - up
                  - down
                  - flat
                title: Direction
              exact:
                type: string
                title: Exact previous value
                description: The unabbreviated previous value and its calculation. Shown when the value is hovered or focused, dismissed with Escape; the value becomes focusable when set.
            required:
              - value
              - label
              - delta
              - direction
          unit:
            type: string
            title: Unit
            description: What the value is counted in, set beside it in the kpi layout (`closed`, `tokens`, `of 5, job rating`).
          detail:
            type: string
            title: Detail
            description: One preformatted line under the comparison in the kpi layout, e.g. `236 created · backlog +22` or `n = 3 closed tickets · needs 5`.
          info:
            type: string
            title: Info
            description: What the figure counts, behind a focusable info trigger beside the label; shown on hover and on keyboard focus, and the trigger's accessible description.
          exact:
            type: string
            title: Exact value
            description: The unabbreviated value and its calculation, e.g. `28,412,553,104 tokens — Sum of run tokens by run start, UTC`. Shown when the value is hovered or focused; the value becomes focusable when set.
          detail_exact:
            type: string
            title: Exact detail value
            description: The unabbreviated figure in the detail line and its calculation, e.g. `132,768,940 tokens per closed ticket — Run tokens ÷ closed tickets`. Shown when the value is hovered or focused, dismissed with Escape; the value becomes focusable when set.
          grouped:
            type: boolean
            title: Tile of a band
            description: 'Drops the tile''s own surface, border and radius, for a tile inside a band that draws one border and the dividers between its tiles (zone `direction: band`).'
            default: false
          url:
            type: string
            title: Link
            description: Where the figure leads, such as the Board filtered to the unhealthy tickets. The whole tile becomes the link target through a stretched anchor named after the figure; the info and exact-value triggers stay reachable above it.
        required:
          - value
          - label
          - source
        additionalProperties: false
      slots: {}
    source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/components/stat-tile/stat-tile.component.yml
    hash: b7e553bb075872aacc379c1e0025e17894e9ef254471eff2d6fa87c1f85fdbf5
  - id: bb_theme:table
    contract:
      component: table
      group: Data Display
      description: |-
        A listing WITH COLUMNS, and it owns its rows. `columns` is the ordered column set and `rows` is the data; a `<td>` is emitted per COLUMN and addressed by that column's `key`, so a row cannot carry a cell for a column that does not exist and a column with no cell renders an empty `<td>` instead of shifting every value one place left. That keying is the whole point: it is what a container of rendered row components could never do, and it is why three headers over nine cells is no longer expressible. A header cell may be SORTABLE, which is what makes this a table rather than a list with lines: the cell then carries `aria-sort` and its label becomes the link that re-sorts, the shape Drupal's own views-view-table renders. A Drupal view drives this through `click_sort_column` on the field, so the affordance belongs to the header — it never belonged to a row. `rows` is a PROP and not a slot because a cell is plain data: a slot is how the previous architecture injected an already-rendered row. A cell is rendered by the `cell()` macro this template declares, which `list` imports, so a badge in a table cell and a badge in a list item are one code path and not two that agree. THE MACRO IS ALSO REACHABLE FROM PHP by component id, which is what lets a Drupal field formatter produce a cell face without a second copy of it. EVERY TABLE VIEW IN THIS THEME BINDS THIS COMPONENT, and it binds it from ONE GLOBAL style template — `views-view-table.html.twig`, with no per-view suffix — which maps Views' own `header` onto `columns` and each row's rendered field output onto a `rendered` cell keyed by the field id. So a table view gets this component by existing: the ticket list's nine real Views fields and the delivered team members screen arrive here through the same file, and there is NO PER-VIEW PHP AT ALL — no preprocess hook, and nothing to alter per view. What that template cannot derive from Views' variables it asks of the ROW ENTITY, AND IT ASKS WITHOUT AN INTERFACE: this sentence named `BbTableRowInterface` until 2026-09-04 and that class is DELETED — the human's instruction was that it "must be gone" and `TableRowFaceTest` fails if it returns. The binding asks the entity for its phase and lets `|default('')` absorb a missing method, so an entity that cannot answer declines and declining needs no contract. That is why the team screen's `og_membership` rows render with no accent while a ticket's rows carry one, from one template. The ROW TARGET went with the interface: no view fills `url` any more, measured before deleting the ask — nothing in this theme read `data-row-url` except the tests asserting it. That absence of a per-view seam is the property worth stating in the component rather than only in the binding, because it is exactly what a later “just add a preprocess” would quietly destroy while every gate stayed green. PHONE DELTA (BAKERS-57): The exact-value tooltip is removed from layout at rest (hidden unless hovered or focused; !hidden while dismissed), so it no longer widens a 390px page; hover/focus/Escape behaviour unchanged. PHONE TOUCH DELTA (BAKERS-57, AC-15): below md, a `link` cell anchor and the timesheet input cell's Details link measure at least the `touch` size (44px) in both dimensions; the Details link leaves the input's corner and sits below the input instead. md and up are unchanged, so the 36px `md` row of My time holds. PHONE TOUCH DELTA (AC-15): below md, a sortable header link, a linked badge chip and any link a formatter puts in a `rendered` cell also measure at least the `touch` size (44px); a `contents` wrapper around `rendered` markup carries that rule and keeps the cell layout; md and up are unchanged. PHONE TOUCH DELTA (AC-15): below md, the tree disclosure link is the `touch` size (44px) and its placeholder as wide, so row names stay aligned; md and up are unchanged. PHONE TOUCH DELTA (AC-15): the `rendered` cell touch rule addresses only direct-child links (`[&>a]`), so the prose selectors stay with rich-text and a nested formatter markup keeps its own layout; md and up are unchanged.
        BAKERS-520 delta: Listing `lg` rows: the row_header (title) cell wraps and is clamped to 2 lines (`line-clamp-2`, `whitespace-normal`, `min-w-0`), never `whitespace-nowrap`; other listing cells may stay nowrap. The table fits its container: no horizontal scroll at a 1321 px content width (table-layout with a flexible title column, fixed State/Assignee/Updated widths). `lg` row height 76 px (`py-3`, title 15/22 semibold + one 13 px meta line). Runner sub-line: mono runner name, then " · " and the status in `text-run-attention` (stalled/offline/failed). `run_detail` variant: header row neutral (`bg-transparent`, bottom hairline, meta-coloured 13 px labels, no `bg-app`); the detail (failure) line is one line, `truncate`, full text in `title`.
      props:
        type: object
        properties:
          live_sums:
            type: boolean
            title: Live sums
            description: 'Totals follow typing: `text` cells with a `sum` show their `seconds` plus every change typed into the `input` cells naming that key, before the form is saved. For an editable timesheet.'
          stack:
            type: boolean
            title: Stack below lg
            description: 'Below `lg` every row becomes a wrapping line: the row header on its own line, no longer sticky, and each non-empty value after it with its column label; the header row is visually hidden but kept for assistive technology. For a sheet whose columns cannot fit a phone (Submission review). From `lg` up the table is unchanged. Not with column `actions`: the hidden header would hide them, so such a table scrolls.'
          columns:
            type: array
            title: Columns
            description: 'The column set, in render order. It replaces the old `headers` array, and the difference is the `key`: a header without one cannot be keyed against a cell, which is how a three-column table came to render nine-cell rows. The columns are the TABLE''S order — a row does not get to choose one.'
            items:
              type: object
              properties:
                key:
                  type: string
                  title: Column key
                  description: The key a row addresses this column's cell by. Unique within the column set; a row's `cells` map is keyed by it.
                label:
                  type: string
                  title: Header label
                  description: The header text. An action column carries an empty label, like every other action column here.
                sort:
                  type: string
                  enum:
                    - none
                    - asc
                    - desc
                  title: Sort state
                  description: Present on a SORTABLE column, absent on one that cannot be sorted — never `none` as a way of saying "not sortable", which would render a sort link that sorts nothing. `none` means this column can be sorted and currently is not; `asc`/`desc` mean it is the column the list is ordered by. Rendered as `aria-sort` on the cell, so the state is readable without seeing the indicator.
                url:
                  type: string
                  title: Sort URL
                  description: Where the header link points — the query the view re-sorts with. A Drupal view supplies it; in the designbook it is a rendered, reachable, inert href like every other action here.
                num:
                  type: boolean
                  title: Numeric
                  description: Right-aligned and tabular, for a column of numbers or durations that is read down rather than across.
                sublabel:
                  type: string
                  title: Header sublabel
                  description: 'A second header line under `label`, aligned like the column: the recorded total of a day above that day''s hours in a week grid. Absent renders the label alone, as before.'
                sublabel_note:
                  type: string
                  title: Sublabel note
                  description: Regular-weight text after `sublabel`, e.g. "of 8:00".
                sum:
                  type: string
                  title: Live sum of the sublabel
                  description: 'With `live_sums`: the total key `sublabel` shows while the reader types.'
                seconds:
                  type: integer
                  title: Sublabel seconds
                  description: Stored seconds behind `sublabel`, the base of `sum`.
                zero:
                  type: string
                  title: Zero text
                  description: What a live sublabel shows at zero, e.g. "—" on a day off. Default "0:00".
                note:
                  type: string
                  title: Header note
                  description: One more quiet header line, e.g. "4:45 proposed".
                note_value:
                  type: string
                  title: Note value
                  description: A duration before `note`, e.g. "4:45" before "proposed".
                note_sum:
                  type: string
                  title: Live sum of the note
                  description: The total key `note_value` shows.
                note_seconds:
                  type: integer
                  title: Note seconds
                  description: Stored seconds behind `note_value`.
                current:
                  type: boolean
                  title: Current column
                  description: A dot before the label, announced as "Today".
                actions:
                  type: array
                  title: Header actions
                  description: '`action` cells under the header lines, such as Save and Discard of a day. Not with `stack`: its header is hidden below lg.'
                  items:
                    type: object
                row_header:
                  type: boolean
                  title: Row header
                  description: The column whose cell names its row, such as the person or project of a week grid. Its body cell renders as a row header (`<th scope="row">`), so a screen reader announces every other cell of the row with it, and it stays in view at the left edge when the table scrolls sideways.
                fit:
                  type: boolean
                  title: Fit content
                  description: The column takes only its content width (the 40 px run-sign column); the other columns share the rest.
          row_height:
            type: string
            enum:
              - default
              - md
              - lg
            title: Row height
            description: Height of a single-line body row. `default` is the `row` token (34px) every table has had; `md` is the dense data-table row (36px) of a timesheet such as My time. Cozy density adds 6px to each. Absent means `default`, so no existing table changes. `lg` is the 76 px listing row of the ticket list (BAKERS-466), with 32 px content margin; below `md` it shows only its first two columns and lets the row header wrap.
          rows:
            type: array
            title: Rows
            description: The rows, as DATA. Each row is an optional link target, an optional status accent and a map of cells keyed by column key — never a rendered row, which is what the removed `body` slot used to take.
            items:
              type: object
              properties:
                url:
                  type: string
                  title: Row target
                  description: 'Where this row points, carried as `data-row-url` on the `<tr>` rather than rendered as an anchor: a `<tr>` cannot be wrapped in a link, and inventing one inside a cell would add a `<td>` no column asked for. NO CALLER IN THE PRODUCT FILLS IT, and that is the state of it rather than a defect. `views-view-table.html.twig` used to ask the row entity for a target through `BbTableRowInterface`; the interface is deleted and the ask went with it, measured first — no JavaScript and no CSS in this theme read the attribute, and its only readers were the tests asserting it. The prop stays because the component''s contract is not the binding''s: hand a row a `url` and the attribute is still emitted, which `table.delivery.story.yml` and `table.unassigned.story.yml` show. The VISIBLE affordance of a row remains a `link` cell in a column of its own, which is what every live surface uses.'
                accent:
                  type: string
                  enum:
                    - running
                    - attention
                    - wait
                    - critical
                    - idle
                  title: Status accent
                  description: The leading status rail on the row's first cell. `wait` and `critical` additionally tint the whole row, because a thing that needs a person is the one state the deleted row components made loud, and the tint is what a `wait` or `critical` badge's `-ink` colour is legible against.
                depth:
                  type: integer
                  minimum: 0
                  maximum: 3
                  title: Tree depth
                  description: 'Makes the row a TREE ROW: its row-header cell is indented one step per level (0 is the top) and reserves a disclosure slot, so the names of rows with and without children line up. Absent on an ordinary table, which then renders exactly as before.'
                disclosure:
                  type: object
                  title: Disclosure
                  description: 'A tree row with children: a chevron link before the row name that shows or hides them. It is a plain link to `href` — the page keeps which rows are open in the address — so it works without script; `expanded` sets `aria-expanded` and the "Expand"/"Collapse" accessible name.'
                  properties:
                    href:
                      type: string
                      title: Toggle URL
                    expanded:
                      type: boolean
                      title: Expanded
                detail:
                  type: string
                  title: Detail line
                  description: One mono line in the critical colour beneath the row, spanning every column, e.g. the failure of a run.
                errors:
                  type: array
                  title: Error lines
                  description: One line per error beneath the row, spanning every column. An `input` cell names its line through `described_by`.
                  items:
                    type: object
                    properties:
                      id:
                        type: string
                        title: Element ID
                      text:
                        type: string
                        title: Error text
                    required:
                      - id
                      - text
                group:
                  type: string
                  title: Group name
                  description: Makes the row a quiet heading over the rows after it, across the full width. Its other keys are ignored.
                badges:
                  type: array
                  title: Name badges
                  description: Badges after a tree row's name, such as "default account". Only a tree row (`depth` set) renders them.
                  items:
                    type: object
                    properties:
                      label:
                        type: string
                        title: Label
                      tone:
                        type: string
                        title: Badge tone
                cells:
                  type: object
                  title: Cells
                  description: 'The row''s values, keyed by column key. A cell is plain data with a `kind` — `text` | `mono` | `link` | `badge` | `person` | `picker` | `masked` | `action` | `rendered` | `status` — and one macro renders all ten. An unknown or absent `kind` renders the value as plain text, so a mapping mistake shows up as unstyled content rather than as an empty cell; plain text keeps its value''s line breaks. A value shape the kinds cannot express is the signal to add a new kind DELIBERATELY, never to reintroduce a slot — and that rule has now been exercised twice. `action` was the eighth: the first seven all render a value the record HOLDS, none of them was a control, and a row action had nowhere to go. `rendered` is the ninth, and it arrived when the ticket list was bound through core''s own `table` views style over nine real Views FIELDS, each rendering itself through its own formatter — so what reaches the cell is markup another layer already produced and whose face this component did not decide. A slot would be the wrong answer for it for the same reason it was the wrong answer for a row: a slot lets a caller inject a whole `<td>` and escape the keying this container exists to enforce, while a `rendered` cell is still ADDRESSED BY ITS COLUMN and still emits exactly the one `<td>` that column asked for. SIX OF A CELL''S FIELDS ARE OPTIONAL STRINGS the macro hands straight to a composed component — `icon`, `suffix`, `mail`, `clear_label`, `create_label` and `picker_id`. Omitting any of them is legal and renders nothing: `cell()` passes an empty string rather than the NULL a composed component types as a string and core''s validator rejects. The `bare` story is what covers that, because a guard nothing renders is closed but not covered. `meter` is a load against a capacity (BAKERS-55 Active runners): a 120 px bar filled to `share` and the caller''s `label` ("2 / 3 tickets"); without `share` only the label ("Unknown capacity"). `stack` is the eleventh: several facts of one column on lines of their own, such as a ticket''s title and stall badge above its identifier, owner and runs. Each part is a cell of another kind, so a stack adds layout and no new face.'
                  additionalProperties:
                    type: object
                    properties:
                      kind:
                        type: string
                        enum:
                          - text
                          - mono
                          - link
                          - badge
                          - person
                          - picker
                          - masked
                          - action
                          - rendered
                          - time
                          - status
                          - input
                          - meter
                          - stack
                          - run_sign
                          - state_chip
                          - entries
                        title: Cell kind
                      value:
                        type: string
                        title: Value
                        description: The value of a `text`, `mono`, `link` or `masked` cell.
                      exact:
                        type: string
                        title: Exact value
                        description: 'A `text` cell whose value is abbreviated: the unabbreviated value and its calculation. Shown when the value is hovered or focused, dismissed with Escape; the value becomes focusable when set. On an `entries` cell: the tooltip line, e.g. "2 entries · 0:45 + 0:15 · click to edit".'
                      working:
                        type: boolean
                        title: Working
                        description: 'A `status` cell: TRUE draws a filled disc (the row is in working), FALSE or absent draws an empty dashed ring. The cell''s `label` (the exact state) is its tooltip and accessible name. The rail, not this glyph, carries occupancy and review.'
                      name_hidden:
                        type: boolean
                        title: Name hidden
                        description: A `person` cell rendered as the circle alone, e.g. a list row's right-hand assignee. The `display_name` becomes the tooltip and the accessible name instead of visible text. Ignored when `mail` makes the cell a full identity.
                      emphasis:
                        type: string
                        enum:
                          - default
                          - faint
                          - strong
                          - critical
                        title: Text emphasis
                        description: The three emphases the five deleted row templates carried between them, for `text` cells.
                      url:
                        type: string
                        title: Link target
                        description: 'The address of a `link` cell, or — on a `badge` cell — what makes the badge a LINKED CHIP: the badge is wrapped in an anchor to this address (focus ring on the pill, dimmed on hover). Related tickets render this way, one `badge` cell per ticket with `mono: true` and `tone: neutral`, so the chips wrap side by side. Without it a badge is not a link. `full_load` applies to both.'
                      mono:
                        type: boolean
                        title: Monospaced
                        description: 'A `link` or a `badge` whose text is a machine name — an identifier, a branch, a key, the machine holding a lease. The face is the information: it says the string is to be matched character by character rather than read.'
                      sizer:
                        type: string
                        title: Badge width of
                        description: 'A `badge` cell''s `sizer`: text the badge is at least as wide as, so chips given the longest label share one width.'
                      full_load:
                        type: boolean
                        title: Full document load
                        description: 'A `link` or `action` cell whose target must be reached as a WHOLE DOCUMENT rather than swapped in, emitted as `data-hx-boost="false"` on the anchor. It is for a link that points at a FORM PAGE inside a boosted island: an island fragment does not run the response pipeline that replaces a form''s `#action` placeholder, so a boosted navigation would render the form with an unreplaced `form_action_p_…` action that posts to a 404. The joinable row on the workspace overview is the case — it links to the join confirm form. Omitted or false keeps the row inside the island''s boosted navigation, which is right for every link that targets another rendered row rather than a form. An `action` that downloads a file, such as a run''s Log, sets it too: a boosted request would swap the file into the island instead of saving it.'
                      external:
                        type: boolean
                        title: External address
                        description: A `link` cell whose target lies outside bakers.build — a preview or tunnel address an addon reports. It reads as a link in prose (`text-link`, underlined) rather than as a row affordance, and opens in a new tab with `noopener`.
                      label:
                        type: string
                        title: Label
                        description: 'The text of a `badge`, the exact state of a `status`, the field name of a `picker`, or the name of an `action`. On an icon-only `action` it is the accessible name and is expected to be a SENTENCE naming the effect, because `button` moves it into `aria-label`. On an `entries` cell: the accessible name with day, row, sum, count and "edit".'
                      tone:
                        type: string
                        enum:
                          - running
                          - attention
                          - wait
                          - critical
                          - lease
                          - idle
                          - stale
                          - offline
                          - neutral
                        title: Badge tone
                      dot:
                        type: boolean
                        title: Badge dot
                      icon:
                        type: string
                        title: Icon name
                        description: The sprite name of a `badge`'s leading icon, a `picker`'s trigger icon or an `action`'s icon. On a `picker` it is `option_picker`'s own prop — the icon sits on the trigger, which is why the field goes there and the clear/create fields go to `option_list`.
                      suffix:
                        type: string
                        title: Badge suffix
                        description: The trailing count or duration on a `badge` — "14m" beside a running state. Optional; an omitted suffix renders nothing.
                      suffix_datetime:
                        type: string
                        title: Badge suffix instant
                        description: ISO 8601 of a suffix that is a point in time; the suffix then renders as `bb_theme:time`.
                      suffix_title:
                        type: string
                        title: Badge suffix full date on hover
                      mine:
                        type: boolean
                        title: Held by the reader
                        description: 'Outlines a `badge` cell that names something belonging to the READER rather than to somebody else — a lease your own session holds. Whose, not what: the same state demands opposite responses depending on the answer, so it is data. Pairs with `tone: lease`.'
                      display_name:
                        type: string
                        title: Person name
                      initials:
                        type: string
                        title: Person initials
                      color:
                        type: string
                        title: Person colour key
                      mail:
                        type: string
                        title: Person mail
                        description: 'A `person` cell''s mail address, and the field the cell''s VARIANT is derived from: a cell handed one is the subject of its row and renders `full`, one without it is a control or a cell and renders `compact`. Optional; omitting it is how a table row asks for the compact identity.'
                      picture:
                        type: string
                        title: Person picture URL
                        description: Optional image URL for a `person` cell's mark; the initials stay the fallback.
                      image_fit:
                        type: string
                        enum:
                          - cover
                          - contain
                        title: Person picture fit
                        description: 'How the picture fills the mark (`person`''s `image_fit`): `cover` crops, `contain` centres the whole image. Default `cover`.'
                      size:
                        type: string
                        enum:
                          - sm
                          - md
                        title: Person mark size
                        description: Overrides the size derived from `mail`; a listing row's leading avatar asks for `md` without a mail.
                      value_labels:
                        type: array
                        title: Picked values
                        description: The selected values of a `picker` cell, rendered as the first plus a `+N` count.
                        items:
                          type: string
                      options:
                        type: array
                        title: Picker options
                        description: The option rows the picker offers, as plain data. The macro renders them through `option_list`, so the panel markup exists in one place only.
                        items:
                          type: object
                          properties:
                            value:
                              type: string
                            label:
                              type: string
                            selected:
                              type: boolean
                            description:
                              type: string
                      multiple:
                        type: boolean
                        title: Several values at once
                        description: 'The field a `picker` cell edits holds several values. It is carried rather than derived from how many values are picked, because `aria-multiselectable` is a statement about the FIELD: a multi-value field currently holding one value would otherwise be announced as a single choice, and a single-value field would grow checkable rows. Default `false`.'
                      searchable:
                        type: boolean
                        title: Panel search box
                        description: Forwarded to `option_picker`. Default false, so existing pickers stay a closed list.
                      selected_chips:
                        type: boolean
                        title: Removable selected chips
                        description: Opt-in. Forwards to `option_picker` so a multi-value field can show each selected identity as a chip. Default false.
                      selected:
                        type: array
                        title: Selected identities
                        description: '`{value, label}` rows for selected_chips, so a removal names the account rather than a label index.'
                        items:
                          type: object
                          properties:
                            value:
                              type: string
                            label:
                              type: string
                      autosave:
                        type: boolean
                        title: Pick saves itself
                        description: 'Forwarded to `option_picker`: a `picker` cell''s pick submits its form. Default false, so a picker writes with its form''s Save.'
                      status:
                        type: string
                        title: Field status
                        description: 'Forwarded to `option_picker`: "Saved" after this field was just written, or the error that refused it.'
                      invalid:
                        type: boolean
                        title: Refused
                        description: 'Forwarded to `option_picker`: the `status` is an error.'
                      save_state:
                        type: string
                        title: Save state
                        enum:
                          - saving
                          - saved
                          - refused
                        description: 'Forwarded to `option_picker` when set: the last write drawn as a save-status mark before `status`, which then carries a refusal''s reason.'
                      picker_id:
                        type: string
                        title: Picker id
                        description: The picker's base id, which its panel derives its own id from. One per cell — two pickers sharing an id would open together.
                      open:
                        type: boolean
                        title: Picker open
                        description: 'The panel''s open state, as a prop rather than a click: Storybook never calls `Drupal.attachBehaviors`, and a closed picker renders identically to a missing one.'
                      clearable:
                        type: boolean
                        title: The field can be emptied
                        description: 'A `picker` panel opens with a CLEAR ROW as its first option, which is the only way this design lets a field be unset — `option_list` argues it at length: the row belongs to the listbox, so "no runner" reads as a value the operator chose rather than as an absence they must produce. Without it a rail can set a field and never empty it, which is a lost capability and not a lost decoration. Declared by `option_list`, which is where the cell passes it.'
                      clear_label:
                        type: string
                        title: Clear row label
                        description: What the clear row says — "Unassigned", "No priority", "No runner", "No labels". It is per FIELD and never a generic word, because the sentence a reader picks is about that field; `option_list` falls back to `— none —` only where nothing was said.
                      creatable:
                        type: boolean
                        title: A value can be created from the panel
                        description: A `picker` panel ends with a create row — a real `<button>`, not a `role="option"`, because an action is not a selectable value. Rendered and reachable; it creates nothing until these pickers have an endpoint. Declared by `option_list`.
                      create_label:
                        type: string
                        title: Created noun
                        description: The noun the create row invites — "+ New label". Singular, and the thing being created rather than the field it goes into.
                      variant:
                        type: string
                        enum:
                          - primary
                          - neutral
                          - ghost
                          - danger
                        title: Action weight
                        description: 'An `action` cell''s weight, from `button`''s own variants. Default `ghost`: a row action is secondary to the row it sits on, and a listing where every item carries a primary-weight control emphasises nothing. `danger` is the quiet outline for an intervention on the row''s record — Cancel run on a running run.'
                      type:
                        type: string
                        enum:
                          - button
                          - submit
                        title: Action type
                        description: An `action` cell's button type. A `submit` with a `name` posts that name with the cell's `value`. Default `button`.
                      aria_label:
                        type: string
                        title: Action accessible name
                        description: 'An `action` cell''s accessible name when its label does not say enough: "Save Mon 14" for a "Save" under a day.'
                      icon_only:
                        type: boolean
                        title: Icon-only action
                        description: An `action` renders its icon alone and `button` moves the `label` into `aria-label`. This is what lets a row action be a sentence-long accessible name without printing that sentence on every item — the reason a `text` cell was the wrong answer for it.
                      name:
                        type: string
                        title: Submitted field name
                        description: 'A `picker` cell''s form field name — the key its value is POSTED under. Optional; absent, the macro derives a name from `label|lower` and renders no form control, which is right for an inert scene only. Set, `option_picker` receives it and `option_list` receives it as `input_name` too, so every option row carries a real radio (single) or checkbox (`name[]`, `multiple`) checked from `selected` — the same `name` / `name[]` input shape a `property_pill` posts, with a native `change` event for an autosaving form. The inline picker itself still writes no hidden input, so nothing posts twice. It also sets `option_list`''s `clear_control`: on a single-value field the clear row is a radio of the same name with the value "" (checked when nothing is selected), so the field can be emptied by posting; on a multi-value field the clear row unchecks every box. The accessible name keeps reading `label`.'
                      href:
                        type: string
                        title: Action address
                        description: An `action` cell's address. Optional; set, the action renders as `button`'s anchor form (`<a href>`), so it works without JavaScript — the dialog route's plain, non-wrapper URL. Absent, the action is the `<button type="button">` it always was.
                      hx:
                        type: object
                        title: Action htmx request
                        description: 'An `action` cell''s htmx request, as the attribute set a create trigger carries (`CreateActionSource`): each key that is set becomes a `data-hx-<key>` attribute on the control, so a row action can open a dialog — `get` the wrapper-format dialog URL, `target` the overlay (`#bakers-overlay`), `select` `dialog`, `swap` `innerHTML`. Normally paired with `href`. An `input` cell uses the same set on its corner entry link, paired with `url`. An `entries` cell uses it on the whole cell, paired with `url`.'
                        additionalProperties: false
                        properties:
                          get:
                            type: string
                            title: hx-get
                          target:
                            type: string
                            title: hx-target
                          select:
                            type: string
                            title: hx-select
                          swap:
                            type: string
                            title: hx-swap
                      revealed:
                        type: boolean
                        title: Revealed
                        description: A `masked` cell shows its value instead of the dots. Normally no value reaches this component at all — masking happens upstream in the formatter that reads the field, so there is nothing sensitive in the render context to leak.
                      error:
                        type: string
                        title: Input error
                        description: An `input` cell's field error, shown under the input and tied to it with aria-describedby; the input is marked invalid.
                      look:
                        type: string
                        enum:
                          - recorded
                          - proposed
                          - empty
                          - day_off
                          - error
                        title: Input look
                        description: 'What an `input` cell''s value is, drawn by its border: recorded solid, proposed dashed, empty faint, day_off faint and filled, error red and marked invalid. Proposed and day off are also said in the accessible name. Absent, the input is drawn as before. On a cell of another kind only error applies: it draws the red border around the cell. An `entries` cell draws recorded, proposed and error the same way.'
                      described_by:
                        type: string
                        title: Input described by
                        description: The `id` of the row's error line that explains an `input` cell, or any other cell with the error look.
                      hint:
                        type: string
                        title: Input hint
                        description: An `input` cell's state marker, e.g. Proposed.
                      url_label:
                        type: string
                        title: Input link label
                        description: Accessible name of an `input` cell's corner `url` icon link; defaults to Details.
                      hidden:
                        type: object
                        title: Hidden inputs
                        description: An `input` cell's hidden name => value pairs, e.g. the entry id and version a save checks for staleness.
                        additionalProperties:
                          type: string
                      time:
                        type: string
                        title: Time input
                        enum:
                          - duration
                          - clock
                        description: 'An `input` cell that takes a time typed as whole hours or H:MM. On blur a valid value is completed: `duration` rewrites a bare whole hour to H:00 (`8` → `8:00`); `clock` rewrites a bare hour or H:MM to zero-padded HH:MM (`8` → `08:00`, `8:30` → `08:30`). Other input stays as typed.'
                      autofocus:
                        type: boolean
                        title: Focus this input
                        description: An `input` cell that receives focus, e.g. the first invalid cell.
                      stored:
                        type: integer
                        title: Stored seconds
                        description: An `input` cell's stored value in seconds, the base its typed change is measured against.
                      sums:
                        type: array
                        title: Live total keys
                        description: The `sum` keys of the totals an `input` cell's typed change moves while `live_sums` is on.
                        items:
                          type: string
                      sum:
                        type: string
                        title: Live total key
                        description: A `text` cell that shows a live total; inputs naming this key move it.
                      seconds:
                        type: integer
                        title: Total base seconds
                        description: A live total `text` cell's stored seconds.
                      zero:
                        type: string
                        title: Zero text
                        description: What a `text` cell with a `sum` shows at zero, e.g. "—". Default "0:00".
                      markup:
                        type: string
                        title: Rendered markup
                        description: 'The already-rendered markup of a `rendered` cell. DECLARED `string`, BUT THE VALUE MUST BE A `MarkupInterface` OBJECT, and that pair is measured rather than stylistic. SDC''s class-type escape hatch — a prop whose `type` names a class — is TOP-LEVEL ONLY: `ComponentValidator::getClassProps()` loops `props.properties` once and never recurses, so a field at `rows[].cells.<key>.markup` cannot be typed as `MarkupInterface` at all. It does not need to be: `MarkupInterface extends \JsonSerializable` and the validator sees props through a json round-trip, so the object arrives as its string and satisfies `string`. What makes the object MANDATORY is Twig — it prints a `MarkupInterface` unescaped and exactly once, and it ESCAPES a plain string — so a caller handing over a string prints tag soup at the reader, and `|raw` on a string would be blind unescaping of content this component never inspected. A render ARRAY is rejected outright, and that rejection is load-bearing: it is what forces a Views field handler''s output to be rendered before it is mapped.'
                      datetime:
                        type: string
                        title: Machine-readable stamp
                        description: A `time` cell's ISO 8601 stamp; its `label` is the displayed text.
                      title:
                        type: string
                        title: Full date and time
                        description: A `time` cell's absolute stamp, shown on hover.
                      share:
                        type: integer
                        title: Share
                        description: 'A `meter` cell: the filled share of the bar, 0 to 100, computed by the caller. Absent, the cell shows its label alone (faint): an unknown capacity is not zero.'
                      lines:
                        type: array
                        title: Stacked lines
                        description: 'For `stack`: the cell''s lines, each a list of cells of the other kinds rendered side by side. The first line names the row (its link and badges); every further line is quieter meta.'
                        items:
                          type: array
                          items:
                            type: object
                      state:
                        type: string
                        enum:
                          - qualification
                          - plan
                          - working
                          - review
                          - done
                          - cancelled
                        title: State
                        description: 'A `state_chip` cell: the state, rendered by `bb_theme:state-chip` with the cell `label`. A `run_sign` cell uses `tone` (running|attention) and `label` and renders `bb_theme:run-sign`.'
                      outlined:
                        type: boolean
                        title: Outlined
                        description: 'A `badge` cell: passes `outlined` to the badge, for the frozen and blocked flag chips.'
                      appearance:
                        type: string
                        enum:
                          - soft
                          - outline
                          - dashed
                        title: Badge appearance
                        description: 'A `badge` cell: passes `appearance` to the badge; `outline` is the neutral run status chip of a runs table.'
                      pulse:
                        type: boolean
                        title: Badge pulse
                        description: 'A `badge` cell: passes `pulse` to the badge, the pulsing dot of a running run.'
                      placeholder:
                        type: boolean
                        title: Placeholder avatar
                        description: 'A `person` cell: the dashed empty avatar of an unassigned ticket.'
                      count:
                        type: integer
                        title: Entry count
                        description: 'An `entries` cell: how many entries `value` sums up, drawn as the bubble at the corner.'
        required: []
        additionalProperties: false
      slots: {}
      variants:
        - id: ticket_list
          title: Ticket list
          description: Four-column ticket listing with a long wrapping title, 76 px rows and runner status line.
        - id: run_detail
          title: Run detail
          description: Run history table with a neutral header row and one-line truncated failure text.
    source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/components/table/table.component.yml
    hash: 9ed39d94a3d84ac770008d6e646ea55b787a3a9e00008083ccde5b14cebb1b60
  - id: bb_theme:tabs
    contract:
      component: tabs
      group: Navigation
      description: Horizontal entity tabs, rendered inside `page_header`'s `tabs` slot (IA D12, BB-378 D7). Switches the subject of the page inside one entity place — not app-level navigation (that is the rail). Each item is a `tab`, a lightweight destination link; exactly one is active and carries a thin underline. From md up the row wraps; below md it stays on one line and scrolls sideways inside itself, opening on the current tab (BAKERS-57). Used on project, team, group, user (View/Edit), My work and settings rows.
      props:
        type: object
        properties:
          label:
            type: string
            title: Accessible name
            description: aria-label for the tab list (e.g. Project sections).
          items:
            type: array
            title: Tabs
            description: Ordered tabs, each rendered as `tab`. One item should set active true. Not used when `tab_items` is given.
            items:
              type: object
              properties:
                label:
                  type: string
                  title: Label
                  description: Tab text. Named label (not title) so sample data cannot be mistaken for rail navigation titles.
                url:
                  type: string
                  title: URL
                active:
                  type: boolean
                  title: Active
                  description: Selected tab; rendered as aria-current=page.
              required:
                - label
                - url
        required: []
        additionalProperties: false
      slots:
        tab_items:
          title: Tab items
          description: Already rendered `tab` entries (Drupal's local-task primary or secondary row), printed whole instead of `items`.
          required: false
    source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/components/tabs/tabs.component.yml
    hash: f0bafdc0a4de36a86ef45686ad925644d01ef77fa814cf1613eb152b1fd8121f
  - id: bb_theme:text
    contract:
      component: text
      group: Data Display
      description: 'One run of plain text in one of the theme''s typographic roles: a paragraph, a heading, an inline span, or a link. The element (`as`) serves the document outline and the role (`size`, `tone`) the look, independently, so a page''s h1 can read at the section-title role. It is for copy a form or controller supplies as a single string; rich or multi-part content belongs in a component with slots.'
      props:
        type: object
        properties:
          text:
            type: string
            title: Text
            description: The copy, printed escaped; its line breaks are kept.
          as:
            type: string
            enum:
              - p
              - span
              - h1
            title: Element
            description: The HTML element. Ignored when `href` is set. Default `p`.
            default: p
          size:
            type: string
            enum:
              - body
              - meta
              - section-title
              - page-title
              - prose
            title: Size
            description: 'Typographic role from the design tokens: body, meta, section-title, page-title (the Bricolage page title) or prose (running text). Default `body`.'
            default: body
          tone:
            type: string
            enum:
              - default
              - light
              - faint
              - strong
            title: Tone
            description: 'Text colour role: the default text colour, the lighter secondary one, the faint tertiary one, or `strong`, the text colour at medium weight for a name inside a faint line. Ignored when `href` is set.'
            default: default
          align:
            type: string
            enum:
              - start
              - center
            title: Alignment
            default: start
          href:
            type: string
            title: Link URL
            description: Renders the run as a link in the link colour.
        required:
          - text
        additionalProperties: false
      slots: {}
    source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/components/text/text.component.yml
    hash: a43fbcf50ac65a3d986f5719a91f1f3e78287cb6ceff78485413b07306e0c5b2
  - id: bb_theme:time
    contract:
      component: time
      group: Data Display
      description: 'ONE displayed point in time: `<time datetime title>label</time>`. The label is the readable form ("2 hours ago", "15 Jun, 13:30", "15 Jun 2025"), the `datetime` the ISO 8601 stamp and the `title` the full absolute date and time, so the exact moment is one hover away. All three come from `Drupal\bb_core\Time\BbDate`, the single product formatting path; a template never formats a date itself. Tabular figures, never mono: a date is read, not matched character by character.'
      props:
        type: object
        properties:
          label:
            type: string
            title: Label
            description: The displayed text.
          datetime:
            type: string
            title: Machine-readable stamp
            description: ISO 8601, as the `datetime` attribute.
          title:
            type: string
            title: Full date and time
            description: The absolute stamp in the reader's timezone, shown on hover.
        required:
          - label
        additionalProperties: false
      slots: {}
    source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/components/time/time.component.yml
    hash: 785b7ba196c62cc96bb0469e8f98c700aba8ddd67f91d0647d47911f4cca94ef
  - id: bb_theme:zone
    contract:
      component: zone
      group: Layout
      description: 'A body region inside a screen — the IA document''s own word for it (D9.3 "Zones", D10.1/D10.2 "Board / Delivery / Runs zone"). It is what a screen puts inside `canvas.main`: an optional heading, optional right-aligned actions, and a content grid whose direct children are the cells. It supersedes `section` in every scene (BB-378 D14) and deliberately arrives with three of that component''s concerns dropped. `padding_x`/`padding_y` are replaced by ONE `inset`, because on `section` the same word meant two sizes — `sm` was 10px horizontally and 8px vertically (F7) — which is a trap rather than a feature. `justify_items` is replaced by `direction: row`, which wraps and keeps its children''s intrinsic widths: the only thing `justify_items: start` was ever used for was stopping a grid cell blockifying an `inline-flex` pill, and a wrapping row does that by construction. `header_style` does not come along at all: a zone heading has ONE style, so a scene cannot make two adjacent zones disagree about what a zone heading looks like. `inset` and `gap` resolve to `space-*` tokens only — spacing here is configuration on a measured scale, never a hard pixel value (D16). The heading renders `<h2>`, because `page_header` owns the screen''s only `<h1>` (D5); a zone with no heading renders none, not an empty one. A ZONE WITH NOTHING TO SHOW RENDERS NOTHING AT ALL (BB-414) — no `<section>`, no heading, no empty grid. `content` and `actions` are what count as something to show; a heading alone does not, because a heading is a label for something and a label over nothing is a promise the screen does not keep. Two surfaces on the ticket detail forced it and both used to render as a heading over an empty box: the About zone on a ticket whose `description` is empty, and the Run history zone on a ticket whose runs are all invisible to the reader. THE TEST STRIPS TAGS AND COMMENTS FIRST, which is measured rather than defensive: with `twig.config.debug` on — every DDEV site — SDC wraps every component in `<!-- Component start/end -->` markers, so a child that rendered nothing still arrives as 91 bytes, and a naive emptiness test would keep the zone in development and drop it in production. `|striptags` removes both, and its allow-list keeps the void elements (`img`, `svg`, `input`, …) that are content without carrying text. Actions count as content on purpose: a zone with an empty list but an add affordance is the only place a reader can put the first item into it. THE HONEST LIMIT: hiding the Run history zone removes a misleading sight, it does not make the runs visible. Run rows are filtered by `view` access and `bb_run`''s admin permission is `administer bakers`, so a reader without it now sees no trace of run history at all rather than an empty box. That is an accepted trade, not a fix — the permission model is a separate decision and a separate ticket. BB-414''s second review gate corrected the gate twice more. `description` NOW COUNTS as something to show: it is a prop rather than a slot, so it is not part of the content capture, and a zone carrying a heading and a description but no content used to drop the description with everything else — prose the reader was meant to read, gone with the box it explained. A description is a sentence, not a label for something absent, so unlike a heading it keeps the zone. And `drupal-render-placeholder` is NOW IN THE ALLOW-LIST: anything Drupal defers — a lazy builder, a form, a cached block, the messages area — arrives here as that one element and nothing else, carries no text and no void element, and was therefore measured as empty and dropped moments before Drupal would have replaced it with the real markup. Content that has not been built yet is still content.'
      props:
        type: object
        properties:
          heading_size:
            type: string
            enum:
              - section
              - display
            title: Heading size
            description: Use display for a peer section matching the page title; defaults to section.
          rule:
            type: boolean
            title: Rule
            description: 'A divider above the zone, with the group space below it: one block of a panel after another, as the inspector separates its own blocks.'
          inset:
            type: string
            enum:
              - none
              - sm
              - md
              - lg
            title: Inset
            description: 'Padding on the VERTICAL axis only, from the spacing roles: `none` = 0, `sm` = `py-stack`, `md` = `py-group` (the default), `lg` = `py-gutter`. A zone never pads its left or right edge: the horizontal edge belongs to the `canvas` / `page_header` (`px-group`, `xl:px-gutter`), or to the `surface_card` a carded zone sits in (it has its own `p-group`), so a zone never adds a second left edge inside them.'
          gap:
            type: string
            enum:
              - none
              - sm
              - md
              - lg
              - section
            title: Gap
            description: 'Distance between the cells of the content grid, from `component.zone.gap.*`, which point at the space scale: `none` = 0, `sm` = `space-3` (12px, 16px cozy), `md` = `space-5` (20px, 24px cozy, the default), `lg` = `space-6` (24px, 32px cozy). `section` is the spacing role between headed zones (32px), for a grid whose cells are zones with their own headings.'
          direction:
            type: string
            enum:
              - column
              - row
              - fill
              - split
              - band
            title: Direction
            description: '`band` is one bordered strip of equal cells with a hairline between them, on the wide measure — the Result figures of a closed ticket as grouped stat tiles. It stacks below `sm`. `split` is a toolbar row: the cells keep their intrinsic widths on one line, the first at the left edge and the last at the right (a filter and its sort), wrapping when they do not fit. `fill` is one row for a single field and its submit (or a search and its sort): the first cell takes the remaining width, every later cell keeps its intrinsic width on one line, and all cells align to the bottom edge, so a button lines up with the input rather than with the field label. It wraps only when the row cannot fit — below the first cell''s basis the later cells move to a new line, capped at the row width — so a narrow column never overflows. How the content is arranged. `column` (the default) is the `columns`-wide grid. `row` is a WRAPPING row whose children keep their intrinsic widths — which is what `section`''s `justify_items: start` was working around: a grid cell blockifies its child, so an `inline-flex` badge became a full-width rounded rectangle and a list of labels rendered as a column of them instead of as pills (F9). In `row`, `columns` has nothing to do and is ignored.'
          align:
            type: string
            enum:
              - start
              - center
            title: Alignment
            description: '`center` centres the heading, the description and the cells, for a short standalone result — a heading, a sentence and one action inside a card. Default `start`.'
            default: start
          columns:
            type: integer
            enum:
              - 1
              - 2
              - 3
              - 4
            title: Columns
            description: Number of columns the content grid renders at `lg` and above, narrowing to two at `md` and one below it. Only meaningful when `direction` is `column`. Defaults to 1.
          description:
            type: string
            title: Description
            description: 'The block''s sub-line, rendered below the `<h2>` in the same treatment `page_header` gives the screen''s sub-line — one level of type smaller and recessive. It exists because ten block headers in the delivered scenes needed one and `zone` had none (BB-378 D14 did not think of it), so they were written as block-level `<span>`s with inline styles inside the `heading` slot — scene YAML sits outside the CSS build''s source paths, so a utility class written there is never compiled and inline styles were the only thing that worked. A prop is the better answer: it is reviewable, it is styled once here, and it keeps the heading slot for the heading. Omitted means no element, never an empty one. It does NOT truncate: a block sub-line is a sentence and wraps, where a screen sub-line is an identity line on one row.'
          description_inline:
            type: boolean
            title: Description beside the heading
            description: The sub-line sits on the heading's own line, after it, instead of below it — a provenance note such as "from qualification · 3 days ago" (BAKERS-520). It still wraps under the heading on a narrow line.
            default: false
          list:
            type: boolean
            title: Content is an ARIA list
            description: 'Opt-in, default `false`, so a zone that says nothing renders a plain content grid. When true the content container itself (never the outer `<section>`) gets `role="list"`. A stack of plain `<div>` rows otherwise gives a screen reader neither a table nor a list — no item count and no way to navigate the members as a set. This is deliberately ARIA rather than a `<ul>`/`<li>` rewrite of a layout primitive used across the whole theme. A caller that sets this is responsible for giving each direct child of the content slot `role="listitem"` (`badge` takes a `list_item` prop for exactly this) — `role="list"`/`role="listitem"` must be direct parent/child in the accessibility tree, or a browser drops both roles. NO SURFACE IN THIS THEME SETS IT ANY MORE: every listing that did is a `list` node now, which renders a real `<ul>` of `<li>` and needs none of this arrangement. The prop stays because the pairing is still the only answer for a caller that has no container to reach for, and because removing it is a change to `zone`, which this listing work does not touch.'
          heading_style:
            type: string
            title: Heading style
            description: '`divider`: the heading is a small 12 px meta label on a hairline (day groups such as "Today"); `section` keeps the current heading.'
            enum:
              - section
              - divider
            default: section
        required: []
        additionalProperties: false
      slots:
        heading:
          title: Heading
          description: The zone's heading, rendered as `<h2>` in the one style a zone heading has. Plain text is the normal case; rich markup (an icon, a count badge) is supported and inherits the same style. Leave it empty and no heading element is rendered at all.
          required: false
        actions:
          title: Actions
          description: Actions this zone owns, right-aligned on the heading row — an add affordance for the list the zone holds. Empty means the zone owns no action, and nothing is rendered rather than something disabled.
          required: false
        content:
          title: Content
          description: The zone's body. Each direct child becomes a cell of the content grid, or an item of the wrapping row when `direction` is `row`.
          required: false
    source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/components/zone/zone.component.yml
    hash: 79ea4b356b13a69838d1e983072cf3906549e54b1c52d486a4a1767b93aeef2f
mappings: []
samples: []
scenes:
  - path: design-system/design-system.scenes.yml
    file:
      id: debo-design-system
      title: Design System
      description: 'The bakers.build application shell: a collapsible left navigation rail beside a main column that holds the screen content, with the overlay layer for dialogs. BB-332''s action-pattern scenes used to sit here too, because the pattern crosses every section; BB-335 moved every TICKET scene of them into `sections/tickets/tickets.section.scenes.yml`, where the surfaces they demonstrate live. The written rule stayed put: `design-system/action-pattern.md` is still the single copy, and it still binds every section. What is left here is the shell itself — including the deliberate absence of an add action in the chrome, which is a fact about the CHROME rather than about any screen. BB-341 then replaced the navigation this shell carries with the decided information architecture; Groups later joined as its own leaf, so the rail order is My work · Groups · Projects · Settings · Teams. Team row overflow menus and the Team settings dialog were retired: open the team, use the Members tab (IA D12). BB-378 made this file the ONLY place the shell is declared: every screen scene in every section starts with `scene: "design-system:shell"` and fills `content` through `with:`, so the rail exists once. BB-503 removed the header/top bar entirely — the shell has no top chrome at all — and moved identity into the rail, where it SPLITS: the workspace switcher (the new `account_switcher`, replacing the retired `workspace_switcher`) at the rail HEAD, and the signed-in account at the rail FOOT as a plain `bb_theme:person` avatar, replacing the retired `user_menu`. The layout rules those screens obey are written in `designbook/design-system/layout.md`.'
      status: planned
      order: 0
      group: Designbook/Design System
      scenes:
        - name: shell
          group: Shell
          section: shell
          docs: |-
            THE ONE SHELL. This scene is what every screen inherits: a section scene opens with `scene: "design-system:shell"` and fills `content` through `with:`, so the rail is declared here and nowhere else (BB-378 D1). Before that they were retyped in all four scene files, and commit a60bb0e7 — "align sections with product IA (four places)" — is the receipt for what that cost.
            Its `content` slot is therefore the `$content` PLACEHOLDER rather than a screen, and its `overlay` carries a second one, `$overlay`. Rendered as its own story neither marker has anything to substitute and both show as literal text: that is the injection point made visible, not a rendering fault. What a screen puts in `content` is exactly one `canvas` (D2); what it puts in `$overlay` is its create or confirm surface, or the empty string when it opens none. Both are written up in `designbook/design-system/layout.md`.
            BB-503 REMOVED THE HEADER ENTIRELY. There is no top bar and no `header` slot: neither `shell.component.yml` nor `shell.twig` declares one. The search affordance and its command palette are retired with it and return in a later ticket with a trigger of their own. Identity splits across the rail: the workspace switcher, `account_switcher`, stays at the rail HEAD, filling the sidebar's `workspace` slot — the same position the retired `workspace_switcher` held. It is a disclosure control only when `multiple` is true — with a single workspace it is a plain label, chevron and panel both dropped, because a switcher with nothing to switch to is not a control. The signed-in account moved to the rail FOOT, filling `actions`, as a plain, non-interactive avatar (`bb_theme:person` compact) — there is nothing to switch about it, so it carries no chevron and no panel either.
            The bakers.build application shell with the sidebar expanded, carrying the information architecture the IA target (docs/specs/ia-home-nav-roles-decisions.md) decided, with Groups as its own leaf: My work, Groups, Projects, Settings (workspace entity + Labels on one screen; no separate Labels rail entry; workspace has no members surface), and Teams (with create affordance and one row per team).
            READ HERE (BB-341 C1/C2/C3, Groups inserted as a sibling leaf). Top-level order: My work, Groups, Projects, then Settings as a leaf, then Teams as a GROUP HEADING (disclosure, no destination). Neither heading nor leaves indent children — a team row sits at rail level and is told apart by its MARK. A team row does not expand further. Teams is open here (shell demo default); Settings is closed by default. Groups and Projects are separate destinations; neither is a child of the other.
            The `[+]` on Teams is not a hole in BB-332's rule but the same rule one surface further in. The chrome carries no entity-add action — there is no top bar and the rail's foot carries only identity — because the chrome cannot know whether the screen under it accepts an addition. The Teams row is not generic chrome: it IS the list of teams, its target is the rows directly beneath it, and it never speaks for the screen under it. The false side of that conditional is this chrome itself: nothing in the rail carries an entity-add action, and the injection point below it is empty, so nothing here promises an addition on behalf of a screen it cannot see. The positive side is a screen that owns its own plus — `ticket-list (add action)` in the tickets section.
            NOT SHOWN, deliberately. Nothing binds to a real team: teams do not exist in code yet, so every row, mark and menu target here is sample data. My work is the home (open tickets assigned to the current user; see docs/specs/ia-home-nav-roles-decisions.md). And no JavaScript runs in Storybook, so every disclosure is a markup observation rather than an interaction — which is exactly why each state is a prop rendered as an attribute.
            ONE ISLAND BOUNDARY CROSSES THIS SHELL, AND STORYBOOK RENDERS NONE OF IT (BB-396 D15, amended BB-503). An island is a render array contributed by `IslandWrapper` at request time, so this scene cannot render one and must not pretend to: what follows names the boundary so a reader of the design knows where it falls, and nothing here simulates a swap, a boost or a fragment request. Storybook has no htmx and gets none.
            WHERE IT FALLS, read off the shipped `display_builder_page_layout.page_layout.bb_shell` and not invented here. The `sidebar` slot below is wrapped by `island-rail`, whose swap target is `#island-content`. The `content` slot — the `$content` placeholder every screen fills — is wrapped by `island-content`, and by D1 that is the page's ONE swap target, addressed by its DOM id rather than by a class or a `closest` selector. `header` and `footer` no longer exist; `overlay` stays outside both boundaries: a dialog is never replaced.
            SO THE ASYMMETRY IN THIS SCENE'S OWN PROSE IS AN ISLAND FACT (D3, module fact F6). `island-rail` names `#island-content` as its target and does NOT ride along — it sits outside the boundary it points at, so a navigation replaces the content and leaves the rail's active entry as it was. That is the mechanism behind "THE RAIL SHOWS THE SHELL'S OWN STATE" which the screen scenes state from the other side: in Storybook the trail is a prop, in Drupal it is the route, and after a swap it is simply stale. Buying a correct trail would mean re-rendering the whole menu tree on every click.
            AND `island-content` RUNS IN CONFIGURATION MODE, which is a declared deviation the human chose to keep rather than a gap. Its `swap_target` is EMPTY — `IslandBoost::to(NULL)`, "the container itself", because it is already the main fragment and cannot ride along with itself. Configuration mode means the container is built from the page layout and resolves to no island plugin, so the server never re-renders it alone: a boosted navigation is answered with the ORDINARY WHOLE PAGE and the client narrows it to this boundary with `hx-select`. That is enough for a container that only ever RENDERS, and it is not enough for one that mutates — an island that changes content needs a plugin.
            KNOWN DIVERGENCE (BB-503). `island.profile.bb_shell.yml` still places `bb_theme:topbar` in `shell_topbar`; this ticket deliberately leaves that live config untouched, so a `recipe-test` world built from this branch fails to render the shell until the follow-up `designbook-to-config` ticket reconciles it.
          items:
            - component: bb_theme:shell
              slots:
                sidebar:
                  component: bb_theme:sidebar
                  props:
                    label: Workspace navigation
                  slots:
                    workspace:
                      component: bb_theme:account_switcher
                      props:
                        workspace_label: keytec
                        workspace_initials: KT
                        workspace_color: running
                        multiple: true
                        workspace_picture: /themes/custom/bb_theme/logo.svg
                      slots:
                        workspace_panel:
                          - component: bb_theme:menu_item
                            props:
                              label: keytec
                              url: /keytec/tickets
                              current: true
                              mark:
                                initials: KE
                                color: running
                                picture: /themes/custom/bb_theme/logo.svg
                          - component: bb_theme:menu_item
                            props:
                              label: bakers.build
                              url: /bakers/tickets
                              current: false
                              mark:
                                initials: GA
                                color: attention
                                picture: ''
                    navigation:
                      component: bb_theme:nav
                      props:
                        variant: main
                        label: Primary
                        items:
                          - title: My work
                            url: /bakers/work
                            icon: ticket
                            in_active_trail: true
                            below: []
                          - title: Groups
                            url: /bakers/group
                            icon: dashboard
                            in_active_trail: false
                            below: []
                          - title: Projects
                            url: /bakers/project
                            icon: project
                            in_active_trail: false
                            below: []
                          - title: Settings
                            url: /bakers/settings
                            icon: settings
                            in_active_trail: false
                            below: []
                          - title: Teams
                            heading: true
                            icon: team
                            open: true
                            action:
                              icon: plus
                              label: New team
                            below:
                              - title: Team A
                                url: /bakers/team/team-a
                                in_active_trail: false
                                mark:
                                  initials: TA
                                  color: attention
                              - title: Team B
                                url: /bakers/team/team-b
                                in_active_trail: false
                                mark:
                                  initials: TB
                                  color: lease
                    actions:
                      - component: bb_theme:person
                        props:
                          variant: compact
                          display_name: cw
                          initials: CW
                          color: running
                          size: md
                      - component: bb_theme:mode_toggle
                        props:
                          label: Choose appearance
                content: $content
                overlay: $overlay
        - name: shell collapsed
          group: Shell
          section: shell
          docs: |-
            The same shell with the sidebar collapsed. Every navigation surface the expanded rail reaches is still reachable: the link rows stay as their icons and the TEAM ROWS STAY AS THEIR MARKS — ticket, dashboard, project, settings, the two team marks. Hiding the teams would have made a surface unreachable in one of the two delivered states, which is the one thing a 56px rail must not do.
            What goes is what a 56px rail cannot honour: the labels, the two group heading rows and the Teams create affordance (no per-team overflow menu). A heading is a label with a chevron and has nothing left when the label goes, and a control whose target is a hidden list is a control that lies. Each of them carries `data-collapse-hidden`, the sidebar's own generic contract, so the rail never has to know what the navigation is made of.
            Projects is an OPEN link-row group here, with one favorite below it. Its sub-navigation panel carries `data-collapse-hidden` as well, so the collapsed rail shows only the Projects icon, whatever the group's stored open state. That state stays stored; expanding shows the group open again.
            BB-503: there is no top bar to keep unchanged any more. The account switcher at the rail head reduces to the mark alone, label and chevron dropped, the same way the retired workspace switcher reduced to its mark. The signed-in account at the rail foot reduces to its mark the same way. Content and overlay boundary are unchanged. Its `content` is the same `$content` injection point the expanded shell carries: this is the collapsed state of the ONE shell, not a second one.
            The collapse is client state: the rail toggle sets `html[data-sidebar-collapsed]` in the browser, and the server always renders the expanded markup, so this scene renders that markup too.
          items:
            - component: bb_theme:shell
              slots:
                sidebar:
                  component: bb_theme:sidebar
                  props:
                    label: Workspace navigation
                  slots:
                    workspace:
                      component: bb_theme:account_switcher
                      props:
                        workspace_label: keytec
                        workspace_initials: KT
                        workspace_color: running
                        multiple: true
                    navigation:
                      component: bb_theme:nav
                      props:
                        variant: main
                        label: Primary
                        items:
                          - title: My work
                            url: /bakers/work
                            icon: ticket
                            in_active_trail: true
                            below: []
                          - title: Groups
                            url: /bakers/group
                            icon: dashboard
                            in_active_trail: false
                            below: []
                          - title: Projects
                            url: /bakers/project
                            icon: project
                            in_active_trail: false
                            open: true
                            below:
                              - title: bakers.build Platform
                                url: /bakers/project/bakers-build-platform
                                in_active_trail: false
                                below: []
                          - title: Settings
                            url: /bakers/settings
                            icon: settings
                            in_active_trail: false
                            below: []
                          - title: Teams
                            heading: true
                            icon: team
                            open: true
                            action:
                              icon: plus
                              label: New team
                            below:
                              - title: Team A
                                url: /bakers/team/team-a
                                in_active_trail: false
                                mark:
                                  initials: TA
                                  color: attention
                              - title: Team B
                                url: /bakers/team/team-b
                                in_active_trail: false
                                mark:
                                  initials: TB
                                  color: lease
                    actions:
                      - component: bb_theme:person
                        props:
                          variant: compact
                          initials: CW
                          color: running
                          size: md
                      - component: bb_theme:mode_toggle
                        props:
                          label: Choose appearance
                content: $content
                overlay: $overlay
        - name: gate
          group: Shell
          section: shell
          docs: |-
            THE SECOND CHROME, and the peer of the shell above rather than a state of it (BB-415 D6). It frames everything that stands BEFORE the product — a surface that is, by definition, outside every workspace — and its first and only inhabitant is the workspace chooser, in `sections/gate/gate.section.scenes.yml`.

            WHY A SCREEN OUTSIDE EVERY WORKSPACE CANNOT USE THE SHELL. The rail is workspace-ambient: its workspace links (`WorkspaceMenuLink`) are denied on a route that carries no workspace, so the shell here would render a navigation whose entries lead nowhere. That reads as a defect rather than as a state, and no amount of prop-setting on the shell fixes it — the absence is in the ROUTE, not in the props.

            IT IS DECLARED HERE FOR EXACTLY THE REASON THE SHELL IS. BB-378 made this file the only place a chrome may be declared, so that a screen scene opens with `scene: "design-system:<chrome>"` and fills `content` rather than retyping the frame. Two chromes now means two declarations in one file, not two files.

            ITS `content` IS THE `$content` PLACEHOLDER, the same injection point the shell carries, so the substitution mechanism is identical and a reader who knows one knows the other. Rendered as its own story the marker has nothing to substitute and shows as literal text: that is the injection point made visible, not a rendering fault.

            NO OVERLAY, NO SEARCH, NO STATUS BAR, and each absence is a decision rather than an omission. Search reaches tickets, runs and runners — all workspace-scoped, none of them reachable from a page whose whole point is that no workspace has been chosen yet. So when search returns in its own ticket (BB-503 retired the `command_palette` component together with its only trigger), the gate is the one surface that must still not carry it. And `action-pattern.md` puts every create or confirm surface in the shell's `$overlay`; a gate opens none, because the one action it offers is choosing, and choosing is a navigation.

            NO ISLAND BOUNDARY CROSSES IT EITHER, which is the other half of what makes it small. The shell's `island-rail` and `island-content` exist so a navigation can replace the content and leave the rail as it was; a gate has no rail to leave, and every link on it leaves the gate entirely. Storybook renders no island in any case (BB-396 D15) and this scene simulates none.

            THE TITLE IS THE PRODUCT NAME AND NOT THE SCREEN'S QUESTION, which is a correction made while the
            chooser was being built rather than a preference. One page layout matches `/home` and therefore
            frames BOTH of the controller's 200 answers — the chooser and the named absence — so a chrome
            titled "Choose a workspace" would have told an operator who belongs to no workspace to choose one.
            The chrome says who is asking; the content says what is being asked. A screen's own sentence
            belongs in `content`, exactly where its data does.
          items:
            - component: bb_theme:gate
              props:
                title: ''
              slots:
                mark:
                  component: bb_theme:brand
                content: $content
        - name: onboarding
          group: Shell
          section: shell
          docs: |-
            THE ONBOARDING WIZARD CHROME is the gate: the same split frame as sign-in,
            with the step's explanation under the slogan in the left band. Screens
            open with `scene: "design-system:onboarding"` and fill `content`, `title`,
            `description` and `explanation`.
          items:
            - component: bb_theme:gate
              props:
                title: $title
                description: $description
                explanation: $explanation
                title_in_band: true
              slots:
                mark:
                  component: bb_theme:brand
                content: $content
        - name: team-create-action
          group: Shell
          items:
            - component: bb_theme:shell
              slots:
                sidebar:
                  component: bb_theme:sidebar
                  props:
                    label: Workspace navigation
                  slots:
                    navigation:
                      component: bb_theme:nav
                      props:
                        items:
                          - title: Teams
                            heading: true
                            icon: team
                            open: true
                            action:
                              label: New team
                              icon: plus
                              href: /bakers/team/create
                            below: []
                content: $content
        - name: account-shell
          group: Shell
          section: shell
          docs: 'Own-account rail: Account, Runners and Machines stay at the top. Workspaces (/home) and Log out form a bottom group, in that order, above the footer identity. Both use full-page navigation and remain reachable collapsed or in a short viewport.'
          items:
            - component: bb_theme:shell
              slots:
                sidebar:
                  component: bb_theme:sidebar
                  props:
                    label: Account navigation
                  slots:
                    workspace:
                      component: bb_theme:account_switcher
                      props:
                        workspace_label: Workspaces
                        workspace_initials: ''
                        workspace_color: running
                        multiple: true
                      slots:
                        workspace_panel:
                          - component: bb_theme:menu_item
                            props:
                              label: keytec
                              url: /keytec/tickets
                              current: true
                              mark:
                                initials: KE
                                color: running
                                picture: /themes/custom/bb_theme/logo.svg
                          - component: bb_theme:menu_item
                            props:
                              label: bakers.build
                              url: /bakers/tickets
                              current: false
                              mark:
                                initials: GA
                                color: attention
                                picture: ''
                    navigation:
                      component: bb_theme:nav
                      props:
                        variant: main
                        label: Primary
                        items:
                          - title: Account
                            url: /?path=/story/designbook-sections-user-scenes--account-overview
                            icon: settings
                            in_active_trail: true
                            below: []
                          - title: Runners
                            url: /user/1/runners
                            icon: conductor
                            in_active_trail: false
                            below: []
                          - title: Machines
                            url: /user/1/machines
                            icon: machine
                            in_active_trail: false
                            below: []
                          - title: Workspaces
                            url: /home
                            icon: dashboard
                            full_page: true
                            at_end: true
                          - title: Log out
                            url: /user/logout/confirm
                            icon: log-out
                            in_active_trail: false
                            below: []
                            full_page: true
                    actions:
                      - component: bb_theme:person
                        props:
                          variant: compact
                          display_name: cw
                          initials: CW
                          color: running
                          size: md
                      - component: bb_theme:mode_toggle
                        props:
                          label: Choose appearance
                content: $content
                overlay: $overlay
    hash: 5c8c7c1cd4656cd741dc6f191a785d41a18790d603713383fc26fae83c95a006
data_model:
  content:
    bb_project:
      bb_project:
        title: bakers.build project
        purpose: 'The work unit: key, next_number, repository, environments. BB-462 D7 REVERSES what this field used to say: the project carries NO membership or role of its own any more — it is deregistered from og.settings entirely, and its three roles (non-member, member, lead) are deleted from both config paths. Visibility now comes from bb_project.teams (D4): a project is visible to the members of a team it names, or to a workspace admin. The two levels that grant rights are the workspace (create/edit/delete rights, via bb_workspace-bb_workspace-{contributor,lead}) and, per-project, its teams (visibility only — a team carries no rights of its own, BB-462 D3). A screen must not offer a permission control on the project.'
        view_modes:
          teaser:
            builder: entity-binding
          full:
            builder: entity-binding
          epics:
            builder: entity-binding
            label: Epics
          list_item:
            builder: entity-binding
            label: List item
        fields:
          created:
            type: datetime
            title: Created
            required: false
            multiple: false
          changed:
            type: datetime
            title: Changed
            required: false
            multiple: false
          group_id:
            type: reference
            title: Group
            required: true
            multiple: false
            reference: bb_group
          name:
            type: string
            title: Name
            required: true
            multiple: false
          description:
            type: string
            title: Description
            description: Optional plain text, one or two sentences, at most 280 characters; rendered beneath the listing row's meta line and absent when empty.
            required: false
            multiple: false
          image:
            type: image
            title: Image
            description: Optional single image (png, gif, jpg, webp; 2 MB), stored privately under project-images, shown uncropped as the listing row's leading avatar; initials when absent.
            required: false
            multiple: false
          repository:
            type: object
            title: Repository
            description: 'The project repository (URL, default branch, branch naming convention). Single-valued: a project has at most one repository.'
            required: false
            multiple: false
            settings:
              properties:
                url: string
                default_branch: string
                branch_convention: string
          coder_config:
            type: object
            title: Coder config
            required: false
            multiple: false
          env_vars:
            type: text
            title: Environment variables
            description: Project defaults supplied to hooks and the agent on every run, as .env-style KEY=value lines. A parent ticket and the ticket itself override a key set here. Readable by anyone who can view this project.
            required: false
            multiple: false
          teams:
            type: reference
            title: Teams
            description: 'The teams this project belongs to. A project belongs to AT LEAST ONE team, so the field is required and multi-valued. The assignment is STRUCTURE and confers no rights: it makes the team the project''s structural parent, and team membership is not a source of ticket visibility. Visibility stays at direct project membership or workspace see-all (BB-419, which deliberately left BbWorkspaceReadScope untouched).'
            required: true
            multiple: true
            reference: bb_team
          key:
            type: string
            title: Identifier prefix
            description: Ticket identifier prefix, e.g. BB in BB-328. A change applies only to tickets created afterwards.
            required: false
            multiple: false
          next_number:
            type: integer
            title: Next number
            description: Next per-project ticket number; floors to max(number)+1 on allocation.
            required: false
            multiple: false
          owner_user_id:
            type: reference
            title: Owner
            required: false
            multiple: false
            reference: user
          environments:
            type: reference
            title: Environments
            description: Managed environments belonging to this project.
            required: false
            multiple: true
            reference: bb_environment
            computed: true
            readonly: true
          open_tickets:
            type: integer
            title: Open tickets
            description: 'Computed, internal: the project''s tickets not yet closed. The listing row shows it as a ticket badge.'
            required: false
            multiple: false
            computed: true
            readonly: true
          conductor_tickets:
            type: integer
            title: Runner tickets
            description: 'Computed, internal: the project''s tickets a runner currently holds. The listing row shows it as a runner badge.'
            required: false
            multiple: false
            computed: true
            readonly: true
          closed_tickets:
            type: integer
            title: Closed tickets
            description: 'Computed, internal: the project''s closed tickets. The listing row shows it as a check badge.'
            required: false
            multiple: false
            computed: true
            readonly: true
          visibility:
            type: string
            title: Visibility
            description: 'Computed, internal: `private` for a project without a team, empty otherwise. The listing row and the page header show it as a "Private" badge.'
            required: false
            multiple: false
            computed: true
            readonly: true
          initials:
            type: string
            title: Initials
            description: 'Design-only. Not a Drupal field: the bb_entity_avatar formatter draws the initials from the name. Present so the avatar component has a prop.'
            required: false
            multiple: false
            computed: true
            readonly: true
          avatar_color:
            type: string
            title: Avatar colour
            description: 'Design-only. Not a Drupal field: Drupal keys the avatar colour on the project id. Present so the avatar component has a prop.'
            required: false
            multiple: false
            computed: true
            readonly: true
          avatar_picture:
            type: string
            title: Avatar picture
            description: 'Design-only. Not a Drupal field: the URL Drupal derives from `image` in the avatar image style; empty for initials. Present so the avatar component has a prop.'
            required: false
            multiple: false
            computed: true
            readonly: true
        omitted:
          id: Entity key, not a modelled field.
          uuid: Entity key.
    bb_comment:
      bb_comment:
        title: bakers.build comment
        view_modes:
          full:
            builder: entity-binding
          teaser:
            builder: entity-binding
          acceptance:
            builder: entity-binding
            label: Acceptance criteria
          document:
            builder: entity-binding
            label: Document
        fields:
          created:
            type: datetime
            title: Created
            required: false
            multiple: false
          changed:
            type: datetime
            title: Changed
            required: false
            multiple: false
          ticket_id:
            type: reference
            title: Ticket
            required: true
            multiple: false
            reference: bb_ticket
          author:
            type: reference
            title: Author
            required: true
            multiple: false
            reference: user
          body:
            type: text
            title: Body
            required: true
            multiple: false
          type:
            type: string
            title: Type
            description: Free text, not an enum (BB-227). Values in use include comment, qualification, spec, test and acceptance, so a screen must render an unknown value rather than assume a closed set.
            required: true
            multiple: false
          author_name:
            type: string
            title: Author name
            required: false
            multiple: false
            computed: true
            readonly: true
          author_initials:
            type: string
            title: Author initials
            required: false
            multiple: false
            computed: true
            readonly: true
          author_color:
            type: string
            title: Author colour
            required: false
            multiple: false
            computed: true
            readonly: true
          tag:
            type: string
            title: Tag
            description: 'Event tag: the comment type, empty for a plain comment.'
            required: false
            multiple: false
            design_only: true
          comment_links:
            type: string
            title: Comment links
            description: 'link-group links: the canonical comment link {url, title, target}.'
            required: false
            multiple: true
            design_only: true
          clamp:
            type: boolean
            title: Clamp
            description: 'Design-only: true on a summary, whose teaser BbCommentTeaserSource clamps so the summary band stays compact.'
            required: false
            multiple: false
            design_only: true
          clamp_lines:
            type: integer
            title: Clamp lines
            description: 'Design-only: 2 on a summary, the lines its clamped teaser body shows before Show more.'
            required: false
            multiple: false
            design_only: true
          lead_inline:
            type: boolean
            title: Lead inline
            description: 'Design-only: true on a summary, whose teaser BbCommentTeaserSource lays out with the lead beside the body so the summary band stays compact.'
            required: false
            multiple: false
            design_only: true
        omitted:
          id: Entity key, not a modelled field.
          uuid: Entity key.
      review:
        title: bakers.build review comment
        purpose: A private review of a ticket. Drafts stay with the assigned author; submitted reviews wait for the current assignee; accepted reviews publish into the ordinary comment timeline. Rejected reviews stay unpublished. The Boolean published flag is server-owned.
        view_modes:
          full:
            builder: entity-binding
          teaser:
            builder: entity-binding
        fields:
          created:
            type: datetime
            title: Created
            required: false
            multiple: false
          changed:
            type: datetime
            title: Changed
            required: false
            multiple: false
          ticket_id:
            type: reference
            title: Ticket
            required: true
            multiple: false
            reference: bb_ticket
          author:
            type: reference
            title: Author
            required: true
            multiple: false
            reference: user
          body:
            type: text
            title: Body
            required: true
            multiple: false
          type:
            type: string
            title: Type
            required: true
            multiple: false
          status:
            type: boolean
            title: Published
            required: false
            multiple: false
          review_state:
            type: string
            title: Review state
            required: false
            multiple: false
            settings:
              allowed_values:
                draft: Draft
                submitted: Submitted
                accepted: Accepted
                rejected: Rejected
          submitted_at:
            type: datetime
            title: Submitted at
            required: false
            multiple: false
          decided_at:
            type: datetime
            title: Decided at
            required: false
            multiple: false
          decided_by:
            type: reference
            title: Decided by
            required: false
            multiple: false
            reference: user
          author_name:
            type: string
            title: Author name
            required: false
            multiple: false
            computed: true
            readonly: true
          author_initials:
            type: string
            title: Author initials
            required: false
            multiple: false
            computed: true
            readonly: true
          author_color:
            type: string
            title: Author colour
            required: false
            multiple: false
            computed: true
            readonly: true
        omitted:
          id: Entity key, not a modelled field.
          uuid: Entity key.
    bb_activity:
      bb_activity:
        title: bakers.build activity
        purpose: 'One persisted ticket event per row: `created` when a ticket is created, `status_changed` per state change (with the step''s summary comment, and with the run it closed and that run''s runner when an agent did the work), `claimed` only for the first run outside qualification, and `run_ended` when a run ends failed, expired or cancelled without moving the ticket. Writes come only from the bb_activity kinds, called where the change happens. Each row is this bundle''s `full` view mode (`bb_theme:event` with a structured lead); there is no second activity view mode.'
        view_modes:
          full:
            builder: entity-binding
        fields:
          created:
            type: datetime
            title: Created
            required: false
            multiple: false
          ticket_id:
            type: reference
            title: Ticket
            required: true
            multiple: false
            reference: bb_ticket
          kind:
            type: string
            title: Kind
            description: '`created`, `status_changed`, `claimed` or `run_ended`. Tags: created, status, started (claimed) and the run outcome for run_ended.'
            required: true
            multiple: false
            settings:
              allowed_values:
                - created
                - status_changed
                - claimed
                - run_ended
          actor:
            type: reference
            title: Actor
            required: false
            multiple: false
            reference: user
          workflow:
            type: string
            title: Workflow
            required: false
            multiple: false
          previous_state:
            type: string
            title: Previous state
            required: false
            multiple: false
          new_state:
            type: string
            title: New state
            required: false
            multiple: false
          step:
            type: string
            title: Step
            description: The run's state_at_start for claimed and run_ended rows. Unused for created and status rows.
            required: false
            multiple: false
          run_id:
            type: reference
            title: Run
            required: false
            multiple: false
            reference: bb_run
            description: The run a claimed or run_ended row reports, or the run a status change closed. Empty for created rows and human status changes; its presence makes the row an agent row.
          conductor_id:
            type: reference
            title: Runner
            required: false
            multiple: false
            reference: bb_conductor
            description: The runner of the referenced run.
          comment_id:
            type: reference
            title: Summary comment
            description: The ticket's summary comment published since the ticket entered the state a status row leaves. Empty when none.
            required: false
            multiple: false
            reference: bb_comment
          claim_key:
            type: string
            title: Claim key
            required: false
            multiple: false
            description: The claimed run's UUID; unique, guards a second claimed row for the same run. NULL on other kinds.
          ticket_identifier:
            type: string
            title: Ticket identifier
            description: Computed from ticket_id.identifier so the event body can name the ticket without the mapping joining collections.
            required: false
            multiple: false
            computed: true
            readonly: true
          author_name:
            type: string
            title: Author name
            required: false
            multiple: false
            computed: true
            readonly: true
            description: The run's model (else harness, else agent) on rows with a viewable run; otherwise the actor's display name.
          author_initials:
            type: string
            title: Author initials
            required: false
            multiple: false
            computed: true
            readonly: true
          author_color:
            type: string
            title: Author colour
            required: false
            multiple: false
            computed: true
            readonly: true
          conductor_label:
            type: string
            title: Runner label
            description: Computed from conductor_id.label.
            required: false
            multiple: false
            computed: true
            readonly: true
          run_harness:
            type: string
            title: Run harness
            description: Computed from run_id.harness; shown beside the model on agent rows.
            required: false
            multiple: false
            computed: true
            readonly: true
          run_duration:
            type: string
            title: Run duration
            description: Computed from run_id duration_s (or started_at to the row time), formatted.
            required: false
            multiple: false
            computed: true
            readonly: true
          run_outcome:
            type: string
            title: Run outcome
            description: 'Computed from run_id.state on run_ended rows: failed, expired or cancelled.'
            required: false
            multiple: false
            computed: true
            readonly: true
          run_error_line:
            type: string
            title: Run error line
            description: Computed first non-empty line of a failed run's error log.
            required: false
            multiple: false
            computed: true
            readonly: true
          event_tag:
            type: string
            title: Event tag
            description: 'Design-only: the event tag BbActivityEventSource derives from kind (created, started, the run outcome, or status).'
            required: false
            multiple: false
            design_only: true
          statement:
            type: string
            title: Statement
            description: 'Design-only: the sentence after the subject, as BbActivityEventSource words it ("started work in working", "plan → working").'
            required: false
            multiple: false
            design_only: true
          event_role:
            type: string
            title: Event role
            description: 'Design-only: agent when the activity belongs to a run, human for a status change without one, else empty.'
            required: false
            multiple: false
            design_only: true
          subject_url:
            type: string
            title: Subject URL
            description: 'Design-only: the ticket link of the event subject.'
            required: false
            multiple: false
            design_only: true
          event_facts:
            type: string
            title: Event facts
            description: 'Design-only: the run harness, runner label and duration that are set, in that order.'
            required: false
            multiple: true
            design_only: true
          event_links:
            type: string
            title: Event links
            description: 'Design-only: the Summary and Run links {title, url} the event shows.'
            required: false
            multiple: true
            design_only: true
        omitted:
          id: Entity key, not a modelled field.
          uuid: Entity key.
          changed: Activity rows are immutable; nothing writes a changed stamp.
    bb_conductor:
      bb_conductor:
        title: bakers.build runner
        view_modes:
          full:
            builder: entity-binding
          list_item:
            builder: entity-binding
            label: List item
          list_item_board:
            builder: entity-binding
            label: Board list item
          list_item_machine:
            builder: entity-binding
            label: Machine list item
        fields:
          created:
            type: datetime
            title: Created
            required: false
            multiple: false
          changed:
            type: datetime
            title: Changed
            required: false
            multiple: false
          machine_id:
            type: string
            title: Machine ID
            required: true
            multiple: false
          label:
            type: string
            title: Label
            required: false
            multiple: false
          owner_user_id:
            type: reference
            title: Owner
            required: false
            multiple: false
            reference: user
          status:
            type: string
            title: Status
            required: false
            multiple: false
            settings:
              allowed_values:
                online: Online
                offline: Offline
          project_id:
            type: reference
            title: Project
            required: true
            multiple: false
            reference: bb_project
          states:
            type: string
            title: States
            description: The claimable ticket states this runner picks up.
            required: false
            multiple: true
            settings:
              allowed_values:
                - qualification
                - plan
                - working
                - review
          workspace_root:
            type: string
            title: Workspace root
            required: false
            multiple: false
          active:
            type: boolean
            title: Active
            description: Whether the runner may be assigned and claim work; separate from online/offline status.
            required: false
            multiple: false
          max_parallel:
            type: integer
            title: Max parallel
            required: false
            multiple: false
          current_load:
            type: integer
            title: Current load
            required: false
            multiple: false
          last_seen:
            type: datetime
            title: Last seen
            required: false
            multiple: false
          lease_expires_at:
            type: datetime
            title: Lease expires at
            required: false
            multiple: false
          conductor_name:
            type: string
            title: Runner name
            description: The config-file stem `--runner <name>` selects.
            required: false
            multiple: false
          last_pid:
            type: integer
            title: Last PID
            description: Reported by the serve loop that owns the process; used by a verified stop.
            required: false
            multiple: false
          node_status:
            type: string
            title: Node status
            description: running | stale | offline — the shared liveness vocabulary.
            required: false
            multiple: false
            computed: true
            readonly: true
          node_states_label:
            type: string
            title: Claimed states
            required: false
            multiple: false
            computed: true
            readonly: true
          node_load_label:
            type: string
            title: Load
            required: false
            multiple: false
            computed: true
            readonly: true
          last_seen_label:
            type: string
            title: Last seen
            required: false
            multiple: false
            computed: true
            readonly: true
          reported_load:
            type: integer
            title: Reported load
            description: The load the runner reported on its last poll. The listing row shows it as a run badge.
            required: false
            multiple: false
            computed: true
            readonly: true
          owner_label:
            type: string
            title: Owner
            description: 'Design-only. Not a Drupal field: the entity_reference_label formatter prints the owner''s display name. Present so the row has a value for the Owner cell.'
            required: false
            multiple: false
            computed: true
            readonly: true
          status_label:
            type: string
            title: Status label
            description: 'Design-only. Not a Drupal field: the bb_status_badge formatter labels the status from its allowed values. Present so the badge component has a prop.'
            required: false
            multiple: false
            computed: true
            readonly: true
          status_tone:
            type: string
            title: Status tone
            description: 'Design-only. Not a Drupal field: the bb_status_badge formatter keys the tone on the status (online running, offline offline). Present so the badge component has a prop.'
            required: false
            multiple: false
            computed: true
            readonly: true
          open_tickets:
            type: integer
            title: Open tickets
            description: The runner's open tickets, counted for the page in one query. The board row shows it as a ticket badge ("5 open tickets") and renders nothing for none.
            required: false
            multiple: false
            computed: true
            readonly: true
          open_tickets_label:
            type: string
            title: Open tickets label
            description: 'Design-only. Not a Drupal field: the bb_integer_badge formatter words the count ("1 open ticket", "5 open tickets"). Present so the badge component has a label prop.'
            required: false
            multiple: false
            computed: true
            readonly: true
          node_load_share:
            type: integer
            title: Load share
            description: 'Design-only. Not a Drupal field: the bb_conductor_utilization formatter fills the meter to taken / max parallel tickets, 0 to 100, and omits it when the capacity is unknown. Present so the meter component has a prop.'
            required: false
            multiple: false
            computed: true
            readonly: true
          project_label:
            type: string
            title: Project name
            description: 'Design-only. Not a Drupal field: the entity_reference_label formatter prints the project''s name, unlinked, in the machine row. Present so the row has the text.'
            required: false
            multiple: false
            computed: true
            readonly: true
        omitted:
          id: Entity key, not a modelled field.
          uuid: Entity key.
    bb_machine:
      bb_machine:
        title: bakers.build machine
        purpose: 'Host capacity for tickets, owned by one user account. Capacity (tickets_taken / max_parallel) belongs to the machine, not to each per-project runner; a runner links its machine. host_key is the machine-context stem, not the composed runner registration key. Machines are not in the workspace read scope: the owner sees them under the account Machines listing, a service account''s machine is also on its teams'' Machines tab, and the full view is the machine page /user/{user}/machine/{bb_machine}.'
        view_modes:
          full:
            builder: entity-binding
          list_item:
            builder: entity-binding
            label: List item
          list_item_team:
            builder: entity-binding
            label: Team list item
        fields:
          created:
            type: datetime
            title: Created
            required: false
            multiple: false
          changed:
            type: datetime
            title: Changed
            required: false
            multiple: false
          name:
            type: string
            title: Name
            required: true
            multiple: false
          host_key:
            type: string
            title: Host key
            description: Machine-context machine_id stem, unique per machine.
            required: true
            multiple: false
          max_parallel:
            type: integer
            title: Max parallel
            description: Tickets this machine takes on at once; default 5.
            required: false
            multiple: false
          current_load:
            type: integer
            title: Current load
            description: Runs currently claimed on this machine; default 0.
            required: false
            multiple: false
          tickets_taken:
            type: integer
            title: Tickets taken
            description: 'Computed: the tickets that hold one of the machine''s places, from their first claim until they are closed or frozen.'
            required: false
            multiple: false
            computed: true
            readonly: true
          owner_user_id:
            type: reference
            title: Owner
            required: false
            multiple: false
            reference: user
            settings:
              target_type: user
          owner_label:
            type: string
            title: Owner label
            description: Display name of the owner, read through owner_user_id; the machine page shows it.
            required: false
            multiple: false
            computed: true
            readonly: true
          last_run:
            type: datetime
            title: Last run
            description: 'Computed, internal: when the machine last started a run. The listing row shows it relative, captioned "Last run".'
            required: false
            multiple: false
            computed: true
            readonly: true
          runner_status:
            type: string
            title: Status
            description: 'Computed, internal: online while any runner of the machine is online, else offline. The team row shows it as a badge.'
            required: false
            multiple: false
            computed: true
            readonly: true
          status_label:
            type: string
            title: Status label
            description: 'Design-only. Not a Drupal field: the bb_status_badge formatter labels runner_status. Present so the badge component has a prop.'
            required: false
            multiple: false
            computed: true
            readonly: true
          status_tone:
            type: string
            title: Status tone
            description: 'Design-only. Not a Drupal field: the bb_status_badge formatter keys the tone on runner_status. Present so the badge component has a prop.'
            required: false
            multiple: false
            computed: true
            readonly: true
          ssh_command:
            type: string
            title: SSH command
            description: 'Design-only. Not a Drupal field: the bb_ssh_command formatter derives it from the connection address; empty without an SSH address.'
            required: false
            multiple: false
            computed: true
            readonly: true
        omitted:
          id: Entity key, not a modelled field.
          uuid: Entity key.
    bb_group:
      bb_group:
        title: bakers.build group
        purpose: The customer. Bundles projects and carries the cost centre for re-invoicing. Carries NO permissions and is NOT an OG group — og.settings registers only bb_workspace and bb_team since BB-462 D7 deregisters bb_project — it is not a rights level, so no screen may offer a permission control on it.
        view_modes:
          teaser:
            builder: entity-binding
          full:
            builder: entity-binding
          list_item:
            builder: entity-binding
            label: List item
        fields:
          created:
            type: datetime
            title: Created
            required: false
            multiple: false
          changed:
            type: datetime
            title: Changed
            required: false
            multiple: false
          name:
            type: string
            title: Name
            required: true
            multiple: false
          description:
            type: string
            title: Description
            description: Optional plain text, one or two sentences, at most 280 characters; rendered beneath the listing row's meta line and absent when empty.
            required: false
            multiple: false
          image:
            type: image
            title: Image
            description: Optional single image (png, gif, jpg, webp; 2 MB), stored privately under group-images, shown uncropped as the listing row's leading avatar; initials when absent.
            required: false
            multiple: false
          billing_profile:
            type: object
            title: Billing profile
            description: 'The customer COST CENTRE for re-invoicing. Same field type and name as bb_workspace.billing_profile, deliberately, and a different meaning: contract or subscription at the top, customer cost centre below. Both exist; neither replaces the other.'
            required: false
            multiple: false
          owner_user_id:
            type: reference
            title: Owner
            required: false
            multiple: false
            reference: user
          workspace_id:
            type: reference
            title: Workspace
            description: The tenant this customer belongs to. Built by BB-316; on feat/bb-315-multi-workspace, not yet on develop.
            required: false
            multiple: false
            reference: bb_workspace
          projects:
            type: integer
            title: Projects
            description: 'Computed, internal: the number of the group''s projects the reader may view. The listing row shows it as a project badge.'
            required: false
            multiple: false
            computed: true
            readonly: true
          initials:
            type: string
            title: Initials
            description: 'Design-only. Not a Drupal field: the bb_entity_avatar formatter draws the initials from the name. Present so the avatar component has a prop.'
            required: false
            multiple: false
            computed: true
            readonly: true
          avatar_color:
            type: string
            title: Avatar colour
            description: 'Design-only. Not a Drupal field: Drupal keys the avatar colour on the group id. Present so the avatar component has a prop.'
            required: false
            multiple: false
            computed: true
            readonly: true
          avatar_picture:
            type: string
            title: Avatar picture
            description: 'Design-only. Not a Drupal field: the URL Drupal derives from `image` in the avatar image style; empty for initials. Present so the avatar component has a prop.'
            required: false
            multiple: false
            computed: true
            readonly: true
        omitted:
          id: Entity key, not a modelled field.
          uuid: Entity key.
    bb_ticket:
      bb_ticket:
        title: bakers.build ticket
        view_modes:
          teaser:
            builder: entity-binding
          full:
            builder: entity-binding
          list_item_compact:
            builder: entity-binding
            label: List item (compact)
        fields:
          created:
            type: datetime
            title: Created
            required: false
            multiple: false
          changed:
            type: datetime
            title: Changed
            required: false
            multiple: false
          project_id:
            type: reference
            title: Project
            required: false
            multiple: false
            reference: bb_project
          identifier:
            type: string
            title: Identifier
            required: true
            multiple: false
          workflow:
            type: string
            title: Workflow
            required: false
            multiple: false
            settings:
              allowed_values:
                - bb_work
          title:
            type: string
            title: Title
            required: true
            multiple: false
          description:
            type: text
            title: Description
            required: false
            multiple: false
          state:
            type: string
            title: State
            description: One of the ticket's workflow states; which subset applies is decided by `workflow`. `human_input` is not a state.
            required: false
            multiple: false
            settings:
              allowed_values:
                - qualification
                - plan
                - working
                - review
                - done
                - cancelled
          ticket_type:
            type: reference
            title: Type
            description: The ticket's type term (vocabulary `type`). A ticket whose type term is named `epic` is an epic.
            required: false
            multiple: false
            reference: bb_term
          recipe:
            type: reference
            title: Recipe
            description: The ticket's recipe term (vocabulary `recipe`).
            required: false
            multiple: false
            reference: bb_term
          labels:
            type: reference
            title: Labels
            required: false
            multiple: true
            reference: bb_term
            description: The ticket's label terms (vocabulary `label`).
          assignee_user_id:
            type: reference
            title: Assignee user
            required: false
            multiple: false
            reference: user
          reviewers:
            type: reference
            title: Reviewers
            required: false
            multiple: true
            reference: user
          priority:
            type: integer
            title: Priority
            required: false
            multiple: false
            settings:
              allowed_values:
                '1': High
                '2': Medium
                '3': Low
          parent_id:
            type: reference
            title: Parent ticket
            required: false
            multiple: false
            reference: bb_ticket
          blocked_by:
            type: reference
            title: Blocked by
            required: false
            multiple: true
            reference: bb_ticket
          origin:
            type: string
            title: Origin URL
            required: false
            multiple: false
          links:
            type: link
            title: Links
            description: Typed links (uri, title, options.bakers.kind); kind is server-derived.
            required: false
            multiple: true
          comments:
            type: reference
            title: Comments
            required: false
            multiple: true
            reference: bb_comment
            computed: true
            readonly: true
          pending_reviews:
            type: reference
            title: Pending reviews
            description: Submitted reviews awaiting a decision by the current assignee (computed; never writable). Private; not part of the ordinary comment timeline.
            required: false
            multiple: true
            reference: bb_comment
            computed: true
            readonly: true
          branch_name:
            type: string
            title: Branch name
            required: false
            multiple: false
          closed:
            type: boolean
            title: Closed
            required: false
            multiple: false
          frozen:
            type: boolean
            title: Frozen
            description: Operator hold. A frozen ticket is not claimable; an active run is left running.
            required: false
            multiple: false
          frozen_at:
            type: datetime
            title: Frozen at
            description: When the operator hold started. Server-stamped, cleared on unfreeze.
            required: false
            multiple: false
            readonly: true
          closed_date:
            type: datetime
            title: Closed date
            required: false
            multiple: false
          number:
            type: integer
            title: Number
            description: Per-project running number, allocated once on first save and frozen.
            required: false
            multiple: false
            readonly: true
          conductor_id:
            type: reference
            title: Runner
            description: Assigning a runner is what starts a run.
            required: false
            multiple: false
            reference: bb_conductor
          time_estimate:
            type: integer
            title: Estimated time
            description: Estimated effort in SECONDS, proposed at qualification, confirmed by a human.
            required: false
            multiple: false
          time_spent:
            type: integer
            title: Spent time
            description: Accounted effort in SECONDS, proposed at review, confirmed by a human.
            required: false
            multiple: false
          referenced_tickets:
            type: reference
            title: Referenced tickets
            description: Tickets carried by this deployment (the release batch).
            required: false
            multiple: true
            reference: bb_ticket
          environments:
            type: reference
            title: Environments
            description: The managed environments this ticket concerns.
            required: false
            multiple: true
            reference: bb_environment
          env_vars:
            type: text
            title: Environment variables
            description: .env-style KEY=value lines. Inherited by sub-tickets. Readable by anyone who can view this ticket.
            required: false
            multiple: false
          metrics:
            type: object
            title: Metrics
            description: Named success metrics for this ticket.
            required: false
            multiple: true
            settings:
              properties:
                name: string
                value: string
                unit: string
                recorded: datetime
          cleaned_up:
            type: boolean
            title: Cleaned up
            description: The herdr worktree has been torn down. Distinct from `closed`.
            required: false
            multiple: false
          owner_user_id:
            type: reference
            title: Owner
            required: false
            multiple: false
            reference: user
          base_branch:
            type: string
            title: Base branch
            description: Parent's branch, else the first project repo default_branch, else "main".
            required: false
            multiple: false
            computed: true
            readonly: true
          effective_env_vars:
            type: text
            title: Effective environment variables
            description: env_vars resolved along the parent chain (child wins).
            required: false
            multiple: false
            computed: true
            readonly: true
          sub_tickets:
            type: reference
            title: Sub-tickets
            description: Reverse reference; parent_id is the source of truth.
            required: false
            multiple: true
            reference: bb_ticket
            computed: true
            readonly: true
          runs:
            type: reference
            title: Runs
            description: Reverse reference; bb_run.ticket_id is the source of truth.
            required: false
            multiple: true
            reference: bb_run
            computed: true
            readonly: true
          derived_status:
            type: string
            title: Derived status
            description: idle | running | … — derived from the ticket's active runs.
            required: false
            multiple: false
            computed: true
            readonly: true
          stall_reason:
            type: string
            title: Stall reason
            description: 'Why this ticket is standing still: frozen, blocked, no runner, or failing. Empty for a moving or closed ticket.'
            required: false
            multiple: false
            computed: true
            readonly: true
          claim_machine:
            type: string
            title: Claim machine
            required: false
            multiple: false
            computed: true
            readonly: true
          since_label:
            type: string
            title: Since
            description: Humanised age of the current state, e.g. "3 minutes".
            required: false
            multiple: false
            computed: true
            readonly: true
          assignee_initials:
            type: string
            title: Assignee initials
            required: false
            multiple: false
            computed: true
            readonly: true
          assignee_name:
            type: string
            title: Assignee name
            required: false
            multiple: false
            computed: true
            readonly: true
          assignee_color:
            type: string
            title: Assignee colour
            required: false
            multiple: false
            computed: true
            readonly: true
          state_flow:
            type: string
            title: State flow
            description: Comma-separated states of the ticket's workflow, in order.
            required: false
            multiple: false
            computed: true
            readonly: true
          edit_url:
            type: url
            title: Edit URL
            required: false
            multiple: false
            computed: true
            readonly: true
          row_accent:
            type: string
            title: Row accent
            description: 'Computed, internal: the listing row''s accent rail and run dot, attention for a run or runner problem (stalled, offline, failed, no access, failing), running while a run of the ticket runs, otherwise none.'
            required: false
            multiple: false
            computed: true
            readonly: true
          run_summary:
            type: string
            title: Run summary
            description: 'Computed, internal: the run count and the latest run''s state, as the bb_run_summary formatter''s badge label ("5 runs · last running").'
            required: false
            multiple: false
            computed: true
            readonly: true
          run_summary_tone:
            type: string
            title: Run summary tone
            description: 'Design-only. Not a Drupal field: bb_run_summary keys the badge tone on the latest run''s state. Present so the badge has a prop.'
            required: false
            multiple: false
            computed: true
            readonly: true
          run_summary_suffix:
            type: string
            title: Run summary time
            description: 'Design-only. Not a Drupal field: bb_run_summary appends the latest run''s relative time. Present so the badge has a prop.'
            required: false
            multiple: false
            computed: true
            readonly: true
          stall_suffix:
            type: string
            title: Stall time
            description: 'Design-only. Not a Drupal field: bb_stall_reason appends how long a frozen ticket has been frozen. Present so the badge has a prop.'
            required: false
            multiple: false
            computed: true
            readonly: true
          identifier_link:
            type: string
            title: Identifier link
            description: 'Design-only. Not a Drupal field: bb_ticket_identifier_cell renders `identifier` as a mono link to the ticket, while the compact row prints it plain. The value is the identifier; its `_formatted` companion carries the link.'
            required: false
            multiple: false
            computed: true
            readonly: true
          priority_label:
            type: string
            title: Priority label
            description: 'Design-only. Not a Drupal field: bb_ticket_priority_cell labels the priority from its allowed values. Present so the badge has a prop.'
            required: false
            multiple: false
            computed: true
            readonly: true
          priority_tone:
            type: string
            title: Priority tone
            description: 'Design-only. Not a Drupal field: bb_ticket_priority_cell marks the highest priority critical. Present so the badge has a prop.'
            required: false
            multiple: false
            computed: true
            readonly: true
          conductor_label:
            type: string
            title: Runner label
            description: 'Design-only. Not a Drupal field: bb_ticket_conductor_cell prints the runner''s label as a mono lease badge. Present so the badge has a prop.'
            required: false
            multiple: false
            computed: true
            readonly: true
          conductor_mine:
            type: boolean
            title: Runner is the reader's
            description: 'Design-only. Not a Drupal field: bb_ticket_conductor_cell marks the badge when the runner belongs to the reader. Present so the badge has a prop.'
            required: false
            multiple: false
            computed: true
            readonly: true
          owner_name:
            type: string
            title: Owner name
            description: 'Design-only. Not a Drupal field: bb_ticket_owner_cell draws the owner as a person cell. Present so the person component has a prop.'
            required: false
            multiple: false
            computed: true
            readonly: true
          owner_initials:
            type: string
            title: Owner initials
            description: 'Design-only. Not a Drupal field: the owner''s person initials. Present so the person component has a prop.'
            required: false
            multiple: false
            computed: true
            readonly: true
          owner_color:
            type: string
            title: Owner colour
            description: 'Design-only. Not a Drupal field: the owner''s person colour. Present so the person component has a prop.'
            required: false
            multiple: false
            computed: true
            readonly: true
          ticket_runs:
            type: reference
            title: View ticket_runs
            description: 'Design-only: the id of the view.ticket_runs record the full display embeds, which is this ticket''s id (Drupal passes it as the contextual argument).'
            required: false
            multiple: false
            reference: view
            design_only: true
          ticket_comments:
            type: reference
            title: View ticket_comments
            description: 'Design-only: the id of the view.ticket_comments record the full display embeds (documents), which is this ticket''s id.'
            required: false
            multiple: false
            reference: view
            design_only: true
        omitted:
          id: Entity key, not a modelled field; sample data carries it as the record key.
          uuid: Entity key; the designbook model addresses records by `id`.
    bb_term:
      type:
        title: bakers.build ticket type
        view_modes:
          teaser:
            builder: entity-binding
          full:
            builder: entity-binding
        fields:
          name:
            type: string
            title: Name
            required: true
            multiple: false
          description:
            type: string
            title: Description
            description: A plain string_long with no text format, so a screen must not offer rich-text rendering for it.
            required: false
            multiple: false
          weight:
            type: integer
            title: Weight
            required: false
            multiple: false
          owner_user_id:
            type: reference
            title: Owner
            required: false
            multiple: false
            reference: user
        omitted:
          id: Entity key, not a modelled field.
          uuid: Entity key.
          vid: The bundle key. The vocabulary IS the bb_term bundle; no screen renders it as an object of its own, and the file name data/bb_term.<bundle>.yml already carries it.
          langcode: Entity key; bakers.build terms are single-language and no screen renders a language.
          created: bb_term extends ContentEntityBase directly and has no created/changed timestamps.
          changed: bb_term extends ContentEntityBase directly and has no created/changed timestamps.
      recipe:
        title: bakers.build recipe
        view_modes:
          teaser:
            builder: entity-binding
          full:
            builder: entity-binding
        fields:
          name:
            type: string
            title: Name
            required: true
            multiple: false
          description:
            type: string
            title: Description
            description: A plain string_long with no text format, so a screen must not offer rich-text rendering for it.
            required: false
            multiple: false
          weight:
            type: integer
            title: Weight
            required: false
            multiple: false
          owner_user_id:
            type: reference
            title: Owner
            required: false
            multiple: false
            reference: user
        omitted:
          id: Entity key, not a modelled field.
          uuid: Entity key.
          vid: The bundle key. The vocabulary IS the bb_term bundle; no screen renders it as an object of its own, and the file name data/bb_term.<bundle>.yml already carries it.
          langcode: Entity key; bakers.build terms are single-language and no screen renders a language.
          created: bb_term extends ContentEntityBase directly and has no created/changed timestamps.
          changed: bb_term extends ContentEntityBase directly and has no created/changed timestamps.
      label:
        title: bakers.build label
        view_modes:
          teaser:
            builder: entity-binding
          full:
            builder: entity-binding
        fields:
          name:
            type: string
            title: Name
            required: true
            multiple: false
          description:
            type: string
            title: Description
            description: A plain string_long with no text format, so a screen must not offer rich-text rendering for it.
            required: false
            multiple: false
          weight:
            type: integer
            title: Weight
            required: false
            multiple: false
          owner_user_id:
            type: reference
            title: Owner
            required: false
            multiple: false
            reference: user
        omitted:
          id: Entity key, not a modelled field.
          uuid: Entity key.
          vid: The bundle key. The vocabulary IS the bb_term bundle; no screen renders it as an object of its own, and the file name data/bb_term.<bundle>.yml already carries it.
          langcode: Entity key; bakers.build terms are single-language and no screen renders a language.
          created: bb_term extends ContentEntityBase directly and has no created/changed timestamps.
          changed: bb_term extends ContentEntityBase directly and has no created/changed timestamps.
    bb_run:
      ticket:
        title: bakers.build run
        view_modes:
          full:
            builder: entity-binding
          overlay:
            builder: entity-binding
          teaser:
            builder: entity-binding
          list_item:
            builder: entity-binding
            label: List item
        fields:
          created:
            type: datetime
            title: Created
            required: false
            multiple: false
          changed:
            type: datetime
            title: Changed
            required: false
            multiple: false
          ticket_id:
            type: reference
            title: Ticket
            required: false
            multiple: false
            reference: bb_ticket
          conductor_id:
            type: reference
            title: Runner
            required: false
            multiple: false
            reference: bb_conductor
          state:
            type: string
            title: Run state
            required: true
            multiple: false
            settings:
              allowed_values:
                - claimed
                - running
                - done
                - expired
                - failed
                - cancelled
          claim_expires_at:
            type: datetime
            title: Claim expires at
            required: false
            multiple: false
          state_at_start:
            type: string
            title: Ticket state at start
            required: false
            multiple: false
          started_at:
            type: datetime
            title: Started at
            required: false
            multiple: false
          heartbeat:
            type: datetime
            title: Heartbeat
            required: false
            multiple: false
          worktree_path:
            type: string
            title: Worktree path
            required: false
            multiple: false
          log:
            type: text
            title: Log
            required: false
            multiple: false
          closed:
            type: boolean
            title: Closed
            required: false
            multiple: false
          closed_date:
            type: datetime
            title: Closed date
            required: false
            multiple: false
          owner_user_id:
            type: reference
            title: Owner
            description: The run's owning account — comes from the runner, never the session.
            required: false
            multiple: false
            reference: user
          agent:
            type: string
            title: Agent
            required: false
            multiple: false
          harness:
            type: string
            title: Harness
            description: Id of the agent harness package that drove the session, e.g. claude or codex.
            required: false
            multiple: false
          model:
            type: string
            title: Model
            description: The candidate's configured model, or the raw transcript model id when unconfigured. Empty only when both are unresolved.
            required: false
            multiple: false
          model_version:
            type: string
            title: Model version
            description: The candidate's configured exact version, or the raw transcript model id when unconfigured. Empty only when both are unresolved.
            required: false
            multiple: false
          error_log:
            type: text
            title: Error log
            description: Cause of a terminal dispatch/setup failure (state `failed`).
            required: false
            multiple: false
          tokens:
            type: integer
            title: Tokens
            description: First of the six per-run footprint fields (BB-132), written by the run-owning runner at close. Not the ticket's `time_spent`.
            required: false
            multiple: false
          duration_s:
            type: integer
            title: Duration in seconds
            required: false
            multiple: false
          agent_turns:
            type: integer
            title: Agent turns
            required: false
            multiple: false
          tool_calls:
            type: integer
            title: Tool calls
            required: false
            multiple: false
          user_prompts:
            type: integer
            title: User prompts
            required: false
            multiple: false
          user_prompt_words:
            type: integer
            title: User prompt words
            required: false
            multiple: false
          state_flow:
            type: string
            title: State flow
            required: false
            multiple: false
            computed: true
            readonly: true
          duration:
            type: string
            title: Duration
            description: Humanised closed_date − started_at, e.g. "1m 12s".
            required: false
            multiple: false
            computed: true
            readonly: true
          ticket_identifier:
            type: string
            title: Ticket identifier
            description: 'Design-only. Not a Drupal field: the row reaches the ticket''s identifier through ticket_id, rendered by bb_ticket_identifier_cell as a mono link to the ticket. Present so the headline cell has a value.'
            required: false
            multiple: false
            computed: true
            readonly: true
          state_label:
            type: string
            title: State label
            description: 'Design-only. Not a Drupal field: bb_ticket_state_cell labels the run state from the bb_run workflow. Present so the badge has a prop.'
            required: false
            multiple: false
            computed: true
            readonly: true
          state_tone:
            type: string
            title: State tone
            description: 'Design-only. Not a Drupal field: bb_ticket_state_cell keys the tone on the state (BbRun::STATE_MARKS). Present so the badge has a prop.'
            required: false
            multiple: false
            computed: true
            readonly: true
          conductor_label:
            type: string
            title: Runner label
            description: 'Design-only. Not a Drupal field: bb_ticket_conductor_cell prints the runner''s label as a mono lease badge. Present so the badge has a prop.'
            required: false
            multiple: false
            computed: true
            readonly: true
          conductor_mine:
            type: boolean
            title: Runner is the reader's
            description: 'Design-only. Not a Drupal field: bb_ticket_conductor_cell marks the badge when the runner belongs to the reader. Present so the badge has a prop.'
            required: false
            multiple: false
            computed: true
            readonly: true
          teaser_items:
            type: string
            title: Teaser items
            description: The run row as list items (accent and cells), as BbRunRowSource builds it.
            required: false
            multiple: true
            design_only: true
          overlay_items:
            type: string
            title: Overlay hero items
            description: 'The overlay hero line as list items: state, from-state and duration.'
            required: false
            multiple: true
            design_only: true
          origin_items:
            type: string
            title: Origin items
            description: 'Label/value list items: agent, runner, worktree.'
            required: false
            multiple: true
            design_only: true
          measurement_items:
            type: string
            title: Measurement items
            description: Label/value list items of the six run measurements that are set.
            required: false
            multiple: true
            design_only: true
          timeline_items:
            type: string
            title: Timeline items
            description: 'Label/value list items: created, started, heartbeat, closed.'
            required: false
            multiple: true
            design_only: true
          ticket_comments:
            type: reference
            title: View ticket_comments
            description: 'Design-only: the id of the view.ticket_comments record the full display embeds as the latest ticket summary, which is the run''s ticket id (Drupal reads it from ticket_id).'
            required: false
            multiple: false
            reference: view
            design_only: true
          activities:
            type: reference
            title: View activities
            description: 'Design-only: the id of the view.activities record the full display embeds as the run''s activity, which is this run''s id.'
            required: false
            multiple: false
            reference: view
            design_only: true
        omitted:
          id: Entity key, not a modelled field.
          uuid: Entity key.
    bb_environment:
      bb_environment:
        title: bakers.build environment
        purpose: A managed deployment target of a project — the thing a ship ticket stamps and a verification ticket verifies against.
        view_modes:
          teaser:
            builder: entity-binding
          full:
            builder: entity-binding
        fields:
          created:
            type: datetime
            title: Created
            required: false
            multiple: false
          changed:
            type: datetime
            title: Changed
            required: false
            multiple: false
          name:
            type: string
            title: Name
            required: true
            multiple: false
          project_id:
            type: reference
            title: Project
            required: true
            multiple: false
            reference: bb_project
          base_url:
            type: url
            title: Base URL
            required: false
            multiple: false
          tier:
            type: string
            title: Tier
            required: false
            multiple: false
            settings:
              allowed_values:
                production: Production
                staging: Staging
                development: Development
                other: Other
          branch:
            type: string
            title: Branch
            description: The git branch this environment deploys from.
            required: false
            multiple: false
          owner_user_id:
            type: reference
            title: Owner
            required: false
            multiple: false
            reference: user
        omitted:
          id: Entity key, not a modelled field.
          uuid: Entity key.
    user:
      user:
        title: User
        purpose: A person or app account. Modelled as the entity type `user` with its single bundle, because that is what every reference in this model targets.
        view_modes:
          full:
            builder: entity-binding
          compact:
            builder: entity-binding
            label: Compact
        form_modes:
          default:
            builder: entity-binding
        fields:
          user_picture:
            type: image
            title: Profile picture
            description: Core image field; also switches on social_auth's own avatar download at login (BB-507 D3).
            required: false
            multiple: false
          field_full_name:
            type: string
            title: Full name
            description: Additive (BB-507 D4) — does not replace or derive display_name.
            required: false
            multiple: false
          name:
            type: string
            title: Username
            required: true
            multiple: false
          mail:
            type: string
            title: Email
            required: false
            multiple: false
          status:
            type: boolean
            title: Active
            required: false
            multiple: false
          roles:
            type: string
            title: Roles
            description: Machine names, e.g. bb_session.
            required: false
            multiple: true
          created:
            type: datetime
            title: Created
            required: false
            multiple: false
          access:
            type: datetime
            title: Last access
            required: false
            multiple: false
          login:
            type: datetime
            title: Last login
            required: false
            multiple: false
          timezone:
            type: string
            title: Timezone
            required: false
            multiple: false
          display_name:
            type: string
            title: Display name
            required: false
            multiple: false
            computed: true
            readonly: true
          initials:
            type: string
            title: Initials
            description: 'Design-only. Not a Drupal field: the ticket and comment entities expose assignee_initials / author_initials instead. Present so an avatar component has a prop.'
            required: false
            multiple: false
            computed: true
            readonly: true
        omitted:
          id: Entity key, not a modelled field.
          uuid: Entity key.
          pass: Authentication internal; no bakers.build screen renders or edits a password hash.
          init: Authentication internal (initial email); never rendered.
          preferred_langcode: Localisation internal; bakers.build is English-only.
          preferred_admin_langcode: Localisation internal; bakers.build is English-only.
          default_langcode: Entity key for translations; bakers.build users are single-language.
          changed: Drupal's user entity has no `changed` field; `access` and `login` carry recency.
    bb_profile:
      bb_profile:
        title: bakers.build profile
        purpose: 'What a person tells bakers.build about themselves, one per user and workspace (unique on uid + workspace_id): their position, their background handed to AI assistants as context, and their favorite projects. Replaces the user fields field_developer_title and field_bb_background. Edited on the Profile tab /user/{user}/profile for the workspace in context; the entity has no view display.'
        form_modes:
          default:
            builder: entity-binding
        fields:
          uid:
            type: reference
            title: Owner
            required: true
            multiple: false
            reference: user
          workspace_id:
            type: reference
            title: Workspace
            required: true
            multiple: false
            reference: bb_workspace
          position:
            type: string
            title: Position
            description: Free text, at most 255 characters; placeholder "e.g. Product Lead".
            required: false
            multiple: false
          background:
            type: text
            title: What should bakers.build know about your background?
            description: Optional long text (string_long) handed to AI assistants as context, e.g. "Drupal developer, confident with PHP; little DevOps experience."
            required: false
            multiple: false
          favorite_projects:
            type: reference
            title: Favorite projects
            description: Projects this person marked as favorite in this workspace; not on the form.
            required: false
            multiple: true
            reference: bb_project
        omitted:
          id: Entity key, not a modelled field.
          uuid: Entity key.
    bb_workspace:
      bb_workspace:
        title: bakers.build workspace
        purpose: 'The tenancy root: the object that says this data belongs to operator X and not operator Y. It holds all people and decides WHICH RIGHTS an account holds — BB-462 makes the workspace the ONLY level that carries rights: admin/contributor/guest (D2). Visibility of a project is a separate, per-team question (D4) that carries no rights of its own. Is an OG group (registered in og.settings) with the roles non-member, member, contributor, lead (labelled "Admin") and guest — five, not six: `owner`/`admin` were already consolidated into `lead` by BB-359 D12, and the machine principal `app` is GONE (BB-462 D9, its rank is answered entirely from OAuth scope now). Built by BB-316; the role set is BB-462''s.'
        view_modes:
          full:
            builder: entity-binding
        fields:
          created:
            type: datetime
            title: Created
            required: false
            multiple: false
          changed:
            type: datetime
            title: Changed
            required: false
            multiple: false
          name:
            type: string
            title: Name
            required: true
            multiple: false
          description:
            type: string
            title: Description
            description: Optional plain text, one or two sentences, at most 280 characters; shown under the workspace's name in the switcher panel and on the join screen, absent when empty.
            required: false
            multiple: false
          image:
            type: image
            title: Image
            description: Optional single image (png, gif, jpg, webp; 2 MB), stored privately and shown uncropped as the workspace's mark in the switcher and on the join screen; initials when absent.
            required: false
            multiple: false
          billing_profile:
            type: object
            title: Billing profile
            description: 'The CONTRACT or SUBSCRIPTION this tenant is served under. Same field type and name as bb_group.billing_profile, deliberately, and a different meaning: contract or subscription at the top, customer cost centre below. There is no `contract` field and there will not be one — the billing profile IS the contract level.'
            required: false
            multiple: false
          owner_user_id:
            type: reference
            title: Owner
            required: false
            multiple: false
            reference: user
        omitted:
          id: Entity key, not a modelled field.
          uuid: Entity key.
    bb_team:
      bb_team:
        title: bakers.build team
        purpose: 'The stable crew, cutting across customer projects, and since BB-419 also their structural parent: a project is assigned to teams n:m through bb_project.teams and belongs to at least one. BB-462 D4 REVERSES what this field used to say: the assignment now DECIDES VISIBILITY — an account sees exactly the projects of the teams it belongs to (or every project, if it holds the workspace admin tier) — while still granting no RIGHTS of its own; a team answers "what do you see", the workspace alone answers "what may you do" (D2/D3). Is an OG group (registered in og.settings) with the roles non-member, member, lead (BB-456 D9, team-scoped statistics visibility) and owner (BB-462 D3, manages the team itself — who may join it and its own settings). The implicit member rank stays empty by design: team membership is a visibility fact, not a rights tier.'
        view_modes:
          full:
            builder: entity-binding
        fields:
          created:
            type: datetime
            title: Created
            required: false
            multiple: false
          changed:
            type: datetime
            title: Changed
            required: false
            multiple: false
          name:
            type: string
            title: Name
            required: true
            multiple: false
          workspace_id:
            type: reference
            title: Workspace
            required: true
            multiple: false
            reference: bb_workspace
          image:
            type: image
            title: Image
            description: Optional single image (png, gif, jpg, webp; 2 MB), stored privately under team-images, square-cropped on the team's Settings form and shown in the team page header and the rail's team row; initials when absent.
            required: false
            multiple: false
          projects:
            type: reference
            title: Projects
            description: The projects assigned to this team. Derived from bb_project.teams and never stored here, so the two directions cannot disagree.
            required: false
            multiple: true
            reference: bb_project
            computed: true
            readonly: true
          owner_user_id:
            type: reference
            title: Owner
            required: false
            multiple: false
            reference: user
    og_membership:
      default:
        title: OG membership
        purpose: 'Membership is ONE mechanism, modelled once: a user x group row reused by workspace and team rather than re-invented per level. This is NOT a bakers.build invention — it is contrib Organic Groups'' own og_membership entity, whose only bundle is `default` (og.og_membership_type.default). BB-462 D7 REVERSES what this field used to say: og.settings now registers only bb_workspace and bb_team as OG groups — bb_project is deregistered entirely, and every membership row anchored on a project is deleted by that ticket''s migration. BB-318 bridges the remaining rows into bakers.build''s query access. A screen reads membership here, never from a field on the group.'
        view_modes:
          teaser:
            builder: entity-binding
          full:
            builder: entity-binding
        fields:
          created:
            type: datetime
            title: Created
            required: false
            multiple: false
          changed:
            type: datetime
            title: Changed
            required: false
            multiple: false
          type:
            type: string
            title: Membership type
            description: OG's bundle key — in code an entity reference to the og_membership_type config entity. Modelled as its value set rather than as a reference because bakers.build ships exactly one instance, og.og_membership_type.default, and no screen renders or chooses it.
            required: false
            multiple: false
            settings:
              allowed_values:
                - default
          uid:
            type: reference
            title: User
            description: The member. OG's own field name — not `user_id`.
            required: true
            multiple: false
            reference: user
          entity_type:
            type: string
            title: Group entity type
            description: Which level this membership is in. A workspace or project membership grants rights; a team membership does not, because the team carries no permissions.
            required: false
            multiple: false
            settings:
              allowed_values:
                - bb_workspace
                - bb_project
                - bb_team
          entity_bundle:
            type: string
            title: Group bundle
            description: Bundle of the group entity. Each of the three types has one bundle of its own name.
            required: false
            multiple: false
          entity_id:
            type: string
            title: Group entity ID
            description: Id of the group named by entity_type. A plain STRING in OG, not a reference, because the target entity type varies per row — so no screen can rely on an entity-reference widget here.
            required: false
            multiple: false
          state:
            type: string
            title: State
            description: Defaults to active. Only an active membership grants what its roles carry.
            required: true
            multiple: false
            settings:
              allowed_values:
                - active
                - pending
                - blocked
          roles:
            type: reference
            title: Roles
            description: 'MULTI-VALUE (OG sets cardinality unlimited) and a reference to og_role config objects by their full id, e.g. bb_workspace-bb_workspace-lead. The `member` role is never stored: OgMembership::preSave() revokes it and getRoles() prepends it on read, so a row that looks role-less is still a member.'
            required: false
            multiple: true
            reference: og_role
        omitted:
          id: Entity key, not a modelled field.
          uuid: Entity key.
          language: Entity key; bakers.build memberships are single-language and no screen renders a language.
    bb_addon:
      bb_addon:
        title: bakers.build addon
        purpose: An addon definition at one version (name@version), registered by the runners that run it. Entity access is admin-only; workspace leads see the addons in the workspace Settings › Addons tab, one row per name at its newest version with all its versions and the runners of the current workspace that run each version. The definition is immutable once registered and may carry an inline SVG icon. Read-only on every screen.
        view_modes:
          list_item:
            builder: entity-binding
            label: List item
        fields:
          name:
            type: string
            title: Name
            description: Machine name of the addon, e.g. ports. Together with version it forms the name@version key.
            required: true
            multiple: false
          version:
            type: string
            title: Version
            description: Semantic version string, e.g. 1.2.3.
            required: true
            multiple: false
          contract:
            type: integer
            title: Contract
            description: Version of the addon definition contract the addon implements, e.g. 1.
            required: true
            multiple: false
          definition:
            type: text
            title: Definition
            description: 'Immutable JSON addon definition: label, views, actions and an optional inline SVG icon. The Settings › Addons tab shows only its label and icon.'
            required: true
            multiple: false
          conductors:
            type: reference
            title: Runners
            description: Runners that registered (run) this addon version.
            required: false
            multiple: true
            reference: bb_conductor
            settings:
              target_type: bb_conductor
          created:
            type: datetime
            title: Created
            required: false
            multiple: false
          label:
            type: string
            title: Label
            description: 'Design-only. Not a Drupal field: the bb_addon_definition formatter prints the definition''s label. Present so the headline cell has a value.'
            required: false
            multiple: false
            computed: true
            readonly: true
          versions_label:
            type: string
            title: Versions
            description: 'Design-only. Not a Drupal field: the bb_addon_definition formatter lists every version of the name once, newest first. Present so the Versions cell has a value.'
            required: false
            multiple: false
            computed: true
            readonly: true
          initials:
            type: string
            title: Initials
            description: 'Design-only. Not a Drupal field: the bb_addon_definition formatter draws the initials of the label. Present so the avatar has a prop.'
            required: false
            multiple: false
            computed: true
            readonly: true
          avatar_color:
            type: string
            title: Avatar colour
            description: 'Design-only. Not a Drupal field: the bb_addon_definition formatter keys the avatar colour on the addon id. Present so the avatar has a prop.'
            required: false
            multiple: false
            computed: true
            readonly: true
          conductor_badges:
            type: string
            title: Runners
            description: 'Design-only. Not a Drupal field: the bb_addon_conductors formatter renders `conductors` as one dotted badge per runner and version ("<runner> <version>", running when online, offline otherwise), or "No runner in this workspace". The value lists the badges as text; its `_formatted` companion carries the rendered badges.'
            required: false
            multiple: false
            computed: true
            readonly: true
          avatar_picture:
            type: string
            title: Avatar picture
            description: 'Design-only. Not a Drupal field: the bb_addon_definition formatter turns the definition''s inline SVG icon into a data URI; empty for initials. Present so the avatar has a prop.'
            required: false
            multiple: false
            computed: true
            readonly: true
        omitted:
          id: Entity key, not a modelled field.
          uuid: Entity key.
  config:
    image_style:
      avatar:
        aspect_ratio: '1:1'
    omitted:
      bb_core.bb_vocabulary: The vocabulary IS the bb_term bundle; no screen renders it as an object of its own.
    og_role:
      og_role:
        title: OG role
        purpose: 'The role vocabulary of the OG groups — what a Settings screen assigns a person on a workspace or a team. Contrib Organic Groups'' own config entity. AS-IS, MEASURED IN config/sync AT BB-462: NINE objects, not ten — bb_project carries no role at all any more (D7 deregisters it as an OG group entirely). Five for bb_workspace (non-member, member, contributor, lead, guest) and four for bb_team (non-member, member, lead, owner). `app` is GONE (D9: a runner''s OAuth identity is bound to its owning user, so it sees exactly what that user''s own rank sees — no separate machine rank exists to list here). `owner` is NEW (D3): governs the team itself, who may join it and its own settings. The key is the Drupal config-name PREFIX, so this is one entry per config entity TYPE; the instances live in sample data. Three facts a screen must not get wrong. First, `permissions` is NOT an empty list on every role: bb_workspace-lead and -contributor carry real permission strings (create/edit/delete rights), bb_workspace-guest carries read-only, and bb_team-owner carries `manage members`/`update group`. It IS empty on exactly four: the three non-member roles and bb_team-bb_team-member — the implicit member rank is deliberately emptied everywhere (D1: OG ranks are additive and cannot be narrowed, so any right left on an implicit rank is inherited by every membership including guests). Second, `is_admin` is FALSE on all nine. Third, "a workspace admin sees every project of their workspace" (D4) is a VISIBILITY rule computed from the rank id, never an OG admin flag or a project-level role — there is no project-level role left to read at all. TARGET: product roles are OG ranks only; team ownership is the one new rank this ticket adds.'
        fields:
          id:
            type: string
            title: Machine name
            description: Composed as <group_type>-<group_bundle>-<role name>, e.g. bb_workspace-bb_workspace-lead. This full id is what og_membership.roles references.
            required: true
            multiple: false
          label:
            type: string
            title: Label
            description: The human name a Settings screen shows, e.g. "Administrator".
            required: true
            multiple: false
          weight:
            type: integer
            title: Weight
            description: Display order within a group type; 0 for non-member, rising to 5 for the workspace app role.
            required: false
            multiple: false
          is_admin:
            type: boolean
            title: Is admin
            description: FALSE on every shipped role — measured in config/sync at BB-435 across all ten og.og_role objects, and the role it used to name does not exist. Read the role id, never this flag. See the purpose above.
            required: false
            multiple: false
          permissions:
            type: string
            title: Permissions
            description: OG permission strings. Empty in exactly four of the ten shipped roles — the three non-member roles and bb_team-bb_team-member — see the purpose above before designing anything that edits this.
            required: false
            multiple: true
          group_type:
            type: string
            title: Group entity type
            required: true
            multiple: false
            settings:
              allowed_values:
                - bb_workspace
                - bb_project
                - bb_team
          group_bundle:
            type: string
            title: Group bundle
            required: true
            multiple: false
          role_type:
            type: string
            title: Role type
            description: '`required` for the two roles OG creates for every group (non-member, member); `standard` for the roles bakers.build adds. A screen must not offer to delete a required role.'
            required: true
            multiple: false
            settings:
              allowed_values:
                - required
                - standard
        omitted:
          uuid: Config entities carry a uuid that is not part of the modelled key set and is never rendered.
          group_id: Null in all ten shipped roles. OG sets it only for a role scoped to one single group instance, which bakers.build ships none of, so no screen renders it.
    view:
      addons:
        title: Addons
        purpose: Lists every registered addon once, at its newest version, with the runners of the routed workspace that run any of its versions.
        base_table: bb_addon
        items_per_page: 50
        columns:
          - icon
          - label
          - name
          - versions
          - contract
          - conductors
        displays:
          default:
            plugin: default
          settings:
            plugin: page
            path: /_workspace/%bb_workspace/settings/addons
        view_modes:
          default:
            builder: list-binding
        fields:
          rows:
            type: view_rows
            title: Rows
            description: bb_addon records the View lists; Drupal renders each row as the addon in its `list_item` view mode.
            required: true
            multiple: true
          items_per_page:
            type: integer
            title: Items per page
            required: false
            multiple: false
          empty:
            type: text
            title: Empty
            description: 'Drupal empty area: bb_empty.'
            required: false
            multiple: false
      conductors:
        title: Runners
        purpose: |-
          Two listings of bb_conductor. The user-area rail item (user_list) is the
          runners assigned to the account in the URL, any workspace. The project
          tab (project_list) is that project's runners, any owner. Both walk
          project_id then group_id because bb_conductor carries no workspace field
          of its own. Both joins are INNER: a runner whose project or group is
          gone has no workspace to be listed under.
        base_table: bb_conductor
        items_per_page: 50
        columns:
          - conductor_id
          - label
          - status
          - reported_load
          - owner_user_id
          - last_seen
        displays:
          default:
            plugin: default
          project_list:
            plugin: page
            path: /_workspace/%bb_workspace/project/%bb_project/runners
          user_list:
            plugin: page
            path: /user/%user/runners
          board:
            plugin: block
          machine_conductors:
            plugin: block
        view_modes:
          default:
            builder: list-binding
          board:
            builder: list-binding
            label: Board
        fields:
          rows:
            type: view_rows
            title: Rows
            description: bb_conductor records the View lists; Drupal renders each row as the runner in its `list_item` view mode, on the Board in `list_item_board` and on a machine page in `list_item_machine`.
            required: true
            multiple: true
          items_per_page:
            type: integer
            title: Items per page
            required: false
            multiple: false
          empty:
            type: text
            title: Empty
            description: 'Drupal empty area: text_custom.'
            required: false
            multiple: false
      conductor_tickets:
        title: Runner tickets
        purpose: |-
          Tickets occupying one runner, or holding a place on one machine. The
          occupancy source supplies explicit numeric ticket ids; this view never
          lists by ticket conductor_id and has no page route.
        base_table: bb_ticket
        columns:
          - identifier
          - title
        displays:
          default:
            plugin: default
          machine_places:
            plugin: embed
          occupancy:
            plugin: embed
        view_modes:
          default:
            builder: list-binding
        fields:
          rows:
            type: view_rows
            title: Rows
            description: bb_ticket records the View lists; Drupal renders each row as the ticket in its `list_item_compact` view mode, for a machine in `attention_item`.
            required: true
            multiple: true
          empty:
            type: text
            title: Empty
            description: 'Drupal empty area: text_custom.'
            required: false
            multiple: false
      groups:
        title: Groups
        purpose: Lists the groups of the routed workspace. The Groups page owns the create-group action. A group organizes customer and cost-centre data; it grants no permissions.
        base_table: bb_group
        items_per_page: 50
        columns:
          - name_avatar
          - name
          - description
          - projects
          - changed
        displays:
          default:
            plugin: default
          workspace_list:
            plugin: page
            path: /_workspace/%bb_workspace/groups
        view_modes:
          default:
            builder: list-binding
        fields:
          rows:
            type: view_rows
            title: Rows
            description: bb_group records the View lists; Drupal renders each row as the group in its `list_item` view mode.
            required: true
            multiple: true
          items_per_page:
            type: integer
            title: Items per page
            required: false
            multiple: false
          empty:
            type: text
            title: Empty
            description: 'Drupal empty area: bb_empty.'
            required: false
            multiple: false
      machines:
        title: Machines
        purpose: |-
          The user-area rail item (user_list) is the machines assigned to the
          account in the URL, any workspace; a team's Machines tab (team_machines) is
          the machines of its service accounts.
        base_table: bb_machine
        items_per_page: 50
        columns:
          - name
          - max_parallel
          - tickets_taken
          - owner_user_id
          - last_run
        displays:
          default:
            plugin: default
          user_list:
            plugin: page
            path: /user/%user/machines
          team_machines:
            plugin: page
            path: /_workspace/%bb_workspace/team/%bb_team/machines
        view_modes:
          default:
            builder: list-binding
          team:
            builder: list-binding
            label: Team
        fields:
          rows:
            type: view_rows
            title: Rows
            description: bb_machine records the View lists; Drupal renders each row as the machine in its `list_item` view mode, on a team page in `list_item_team`.
            required: true
            multiple: true
          items_per_page:
            type: integer
            title: Items per page
            required: false
            multiple: false
          empty:
            type: text
            title: Empty
            description: 'Drupal empty area: text_custom.'
            required: false
            multiple: false
      project_board:
        title: Project board
        purpose: |-
          Four-column project board of bb_ticket on the tickets Search API
          index. The page display owns the route. Each lifecycle column is a
          bb_board_column attachment with its own mini pager. Column membership is the indexed work_state value.
          Parent focus applies to every display; the page header summarizes the whole matching selection.
        base_table: search_api_index_bb_tickets
        items_per_page: 10
        columns:
          - identifier
        displays:
          default:
            plugin: default
          backlog:
            plugin: bb_board_column
          done:
            plugin: bb_board_column
          intake:
            plugin: bb_board_column
          project_board:
            plugin: page
            path: /_workspace/%bb_workspace/project/%bb_project/board
          working:
            plugin: bb_board_column
        view_modes:
          default:
            builder: list-binding
        fields:
          rows:
            type: view_rows
            title: Rows
            description: bb_ticket records the View lists; Drupal renders each row with the `fields` row plugin.
            required: true
            multiple: true
          items_per_page:
            type: integer
            title: Items per page
            required: false
            multiple: false
      projects:
        title: Projects
        purpose: |-
          The projects of the workspace named in the URL, five columns. A LISTING IS A
          VIEW: the row this replaced was a bb_project.bb_project.teaser view mode,
          and BB-389 removed it because a list row was never a view mode.

          THE ROWS COME FROM THE URL, and that is this view's own argument rather than the
          query-access layer's doing. BbWorkspaceReadScope resolves an ACCOUNT's scope —
          the union of every OG membership, with no workspace parameter — so for a user
          who belongs to several workspaces it admits more rows than the URL asked for.
          The `workspace_id` argument narrows to the one workspace, walking the group_id
          relationship because bb_project carries no workspace field of its own. Its
          `default_action` is `access denied` rather than a fallback to all: a view that
          listed every workspace the moment a route stopped supplying the parameter is how
          ambient scoping turns into a disclosure. Query access stays the floor
          underneath — the two layers answer two different questions.

          THE TWO RELATIONSHIPS DISAGREE ABOUT `required` ON PURPOSE. owner_user_id is a
          LEFT JOIN, and the reason stated here used to be that BbProject::owner_user_id
          is not setRequired(TRUE). That is now FALSE — the field has carried
          setRequired(TRUE) since 66780aa93 — and the LEFT JOIN is still right, so only
          the rationale is corrected. setRequired() is a VALIDATION constraint on a write
          to the project; it is not delete protection on the account referenced. bb_core
          guards that nowhere — no preDelete, no cascade, no reference constraint — so a
          stored project can still be left pointing at a deleted user, and an inner join
          on it drops the whole project from this listing the moment that happens: no
          message, no empty cell, no row. group_id stays an INNER JOIN, and for a positive
          reason rather than the same one: it carries the workspace argument, so a project
          whose group is gone has no workspace to be listed under, and the honest answer
          is no workspace rather than every workspace. That the referenced rows can vanish
          at all is a data-integrity gap, not this listing's to paper over.

          TWO DESIGNED COLUMNS ARE ABSENT, NAMED HERE RATHER THAN LEFT TO AN EMPTY SPACE.
          Teams is absent, and the reason stated here used to be that bb_project carries
          no `teams` field at all. That is now FALSE, in the same way the owner_user_id
          sentence above was: BB-419 added `teams` as a required, unlimited-cardinality
          entity_reference (BbProject.php), so the n:m assignment DOES exist and the
          cancelled BB-356 no longer describes the state of the field. What is true is
          that this listing still renders no teams column, and no decision has been
          recorded that it should not — so this is an open question about the listing
          rather than a structural impossibility, and it is named as one here instead of
          being justified by a field that is gone from the reasoning. Environments is
          absent for a reason that does still hold: it is a COUNT over a multi-value
          entity reference and core views has no field for that; a column showing the
          first referenced environment instead of the count would be a different and
          wrong value.

          IT COMPOSES A CANVAS WHOSE HEADING LIVES IN THE SHELL. The screen title,
          tabs and New-project action are the `page_header` island on
          `island.profile.bb_shell`. This display's tree is `bb_theme:canvas`
          with a `bb_theme:zone` in `main` wrapping `view_rows` plus `view_pager`.
          The `empty` area is untouched, because ui_patterns' own `view_rows` source
          renders a view's empty areas when it has no rows.

          THE ROWS ARE STILL CORE'S `table` WITH `row: type: fields`, AND NOT FOR THE
          REASON D1 GAVE. D1 priced the alternative as a bespoke ui_patterns Source, and that
          is not what it costs: a PRESENTER TEMPLATE — a markup-free template that
          transforms what views handed it and include()s the component, reached by core's
          own theme suggestion (ViewExecutable::buildThemeFunctions() emits
          views_view_table__projects) — needs no plugin and would leave this file exactly
          as it is. What IS true is that site building cannot do it: `rows` is a PROP
          holding an array of objects, and no shipped ui_patterns source serves such a
          prop type — ui_patterns_views's view_rows declares `prop_types: [slot]`, and
          across all 22 shipped sources the prop types are attributes, boolean, enum,
          enum_list, enum_set, identifier, links, list, number, slot, string, url and
          variant. That absence is the condition under which a presenter is the right
          answer rather than a trick. BB-413 owns that template; when it lands this
          listing renders through bb_theme:table with no change here.
        base_table: bb_project
        items_per_page: 50
        columns:
          - name_avatar
          - name
          - key
          - description
          - open_tickets
          - conductor_tickets
          - closed_tickets
          - created
        displays:
          default:
            plugin: default
          workspace_list:
            plugin: page
            path: /_workspace/%bb_workspace/projects
        view_modes:
          default:
            builder: list-binding
        fields:
          rows:
            type: view_rows
            title: Rows
            description: bb_project records the View lists; Drupal renders each row as the project in its `list_item` view mode.
            required: true
            multiple: true
          items_per_page:
            type: integer
            title: Items per page
            required: false
            multiple: false
          empty:
            type: text
            title: Empty
            description: 'Drupal empty area: bb_empty.'
            required: false
            multiple: false
      runs:
        title: Runs
        base_table: search_api_index_bb_runs
        items_per_page: 10
        columns:
          - identifier
          - state
          - state_at_start
          - conductor_id
          - agent
          - started_at
          - duration_s
        displays:
          default:
            plugin: default
          project_runs:
            plugin: page
            path: /_workspace/%bb_workspace/project/%bb_project/runs
          team_runs:
            plugin: page
            path: /_workspace/%bb_workspace/team/%bb_team/runs
        view_modes:
          default:
            builder: list-binding
        fields:
          rows:
            type: view_rows
            title: Rows
            description: bb_run records the View lists; Drupal renders each row as the run in its `list_item` view mode.
            required: true
            multiple: true
          items_per_page:
            type: integer
            title: Items per page
            required: false
            multiple: false
          header:
            type: text
            title: Header
            description: 'Drupal header area: views_filters_summary.'
            required: false
            multiple: false
          empty:
            type: text
            title: Empty
            description: 'Drupal empty area: bb_contextual_empty.'
            required: false
            multiple: false
      tickets:
        title: Tickets
        base_table: search_api_index_bb_tickets
        items_per_page: 10
        columns:
          - title
          - state
          - conductor
          - assignee
          - changed
        displays:
          default:
            plugin: default
          my_work:
            plugin: page
            path: /_workspace/%bb_workspace/tickets
          page_1:
            plugin: page
            path: /_workspace/%bb_workspace/tickets/all
          project_tickets:
            plugin: page
            path: /_workspace/%bb_workspace/project/%bb_project/tickets
          team_tickets:
            plugin: page
            path: /_workspace/%bb_workspace/team/%bb_team/tickets
        view_modes:
          default:
            builder: entity-binding
        fields:
          rows:
            type: view_rows
            title: Rows
            description: bb_ticket records the View lists; Drupal renders them with the core table style, one row per ticket.
            required: true
            multiple: true
          items_per_page:
            type: integer
            title: Items per page
            required: false
            multiple: false
          header:
            type: text
            title: Header
            description: 'Drupal header area: views_filters_summary.'
            required: false
            multiple: false
          empty:
            type: text
            title: Empty
            description: 'Drupal empty area: bb_contextual_empty.'
            required: false
            multiple: false
          table_columns:
            type: string
            title: Table columns
            required: false
            multiple: true
            design_only: true
            description: 'Design-only: the table header as views-view-table builds it, one column per Views column (key, label, sort); My work has no Assignee.'
          table_rows:
            type: string
            title: Table rows
            required: false
            multiple: true
            design_only: true
            description: 'Design-only: each listed ticket as views-view-table builds the row (accent and cells keyed by column), the cell faces the Views field formatters render.'
      ticket_runs:
        title: Ticket runs
        purpose: A ticket's runs, newest first, each as the run in its `teaser` view mode; the ticket full display embeds it under Run history.
        base_table: bb_run
        displays:
          default:
            plugin: default
          ticket_runs:
            plugin: block
        view_modes:
          default:
            builder: entity-binding
        fields:
          rows:
            type: view_rows
            title: Rows
            description: The ticket's bb_run records; Drupal renders each in its `teaser` view mode.
            required: true
            multiple: true
      ticket_comments:
        title: Ticket comments
        purpose: A ticket's published comments. The ticket full display embeds the newest document of the selected kind (documents); the run full display embeds the newest summary of the run's ticket (run_latest_summary). Each row is the comment in its `teaser` view mode.
        base_table: bb_comment
        displays:
          default:
            plugin: default
          handoffs:
            plugin: block
          latest_summary:
            plugin: block
          run_latest_summary:
            plugin: block
          documents:
            plugin: block
        view_modes:
          default:
            builder: entity-binding
          handoffs:
            builder: entity-binding
            label: Handoffs
          latest_summary:
            builder: entity-binding
            label: Latest summary
          run_latest_summary:
            builder: entity-binding
            label: 'Run: latest summary'
          documents:
            builder: entity-binding
            label: Documents
        fields:
          rows:
            type: view_rows
            title: Rows
            description: The ticket's published bb_comment records, oldest first; Drupal renders each in its `teaser` view mode.
            required: true
            multiple: true
          handoffs_rows:
            type: view_rows
            title: Handoff rows
            required: false
            multiple: true
            design_only: true
            description: 'Design-only: the rows of the handoffs display, the comments that are not summaries.'
          latest_summary_rows:
            type: view_rows
            title: Latest summary rows
            required: false
            multiple: true
            design_only: true
            description: 'Design-only: the rows of the latest_summary and run_latest_summary displays, the newest summary (at most one).'
          empty:
            type: text
            title: Empty
            description: 'Drupal empty area: bb_empty, "No ticket summary".'
            required: false
            multiple: false
          documents_rows:
            type: view_rows
            title: Document rows
            required: false
            multiple: true
            design_only: true
            description: 'Design-only: the rows of the documents display, the newest comment of the selected kind (at most one) in its `document` view mode.'
      activities:
        title: Activities
        purpose: 'Activity of one subject. Only the run_latest display is modelled: a run''s newest activity, as the activity in its `full` view mode, embedded by the run full display. The runner, group, machine, project and team displays are out of scope.'
        base_table: bb_activity
        displays:
          default:
            plugin: default
          run_latest:
            plugin: block
        view_modes:
          default:
            builder: entity-binding
          run_latest:
            builder: entity-binding
            label: 'Run: latest'
        fields:
          rows:
            type: view_rows
            title: Rows
            description: The run's newest bb_activity record; Drupal renders it in its `full` view mode.
            required: true
            multiple: true
          empty:
            type: text
            title: Empty
            description: 'Drupal empty area: bb_empty, "No activity for this run".'
            required: false
            multiple: false
      bb_environments:
        title: Project environments
        purpose: 'The project Environments tab: the environments of the project in the URL, by name. Each row opens the environment''s edit form in the dialog.'
        base_table: bb_environment
        items_per_page: 50
        columns:
          - name
          - project_id
          - tier
          - base_url
          - branch
        displays:
          default:
            plugin: default
          project_list:
            plugin: page
            path: /_workspace/%bb_workspace/project/%bb_project/environments
        view_modes:
          default:
            builder: entity-binding
        fields:
          rows:
            type: view_rows
            title: Rows
            required: true
            multiple: true
            description: bb_environment records of the project the View lists; Drupal renders them with the bb_list style.
          items_per_page:
            type: integer
            title: Items per page
            required: false
            multiple: false
          empty:
            type: text
            title: Empty
            required: false
            multiple: false
            description: 'Drupal empty area: bb_contextual_empty, ''This project has no environments yet.'''
          list_items:
            type: string
            title: List items
            required: false
            multiple: true
            design_only: true
            description: 'Design-only: each listed environment as views-view-bb-list builds the item, the cells keyed by field and the faces the Views field formatters render.'
namespace: bb_theme
data_dir: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/designbook
```

## Context
### task:write-component (task, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/components/tasks/write-component.md)
```
---
title: Write Component {{ component.component }}
domain: [components]
trigger:
  steps:
    - write-component
filter:
  frameworks.component: sdc
params:
  type: object
  required:
    - component
  properties:
    component:
      $ref: designbook/design/schemas.yml#/Component
    design_tokens:
      path: $DESIGNBOOK_DATA/design-system/design-tokens.yml
      workflow: debo-design-tokens
      type: object
    region_properties:
      $ref: designbook/design/schemas.yml#/RegionProperties
result:
  type: object
  required:
    - component-yml
    - component-twig
    - component-story
  properties:
    component-yml:
      path: ${DESIGNBOOK_HOME}/components/{{ component.component }}/{{ component.component }}.component.yml
      $ref: designbook-drupal/components/schemas.yml#/SdcComponent
    component-twig:
      path: ${DESIGNBOOK_HOME}/components/{{ component.component }}/{{ component.component }}.twig
      $ref: designbook-drupal/components/schemas.yml#/SdcTemplate
    component-story:
      path: ${DESIGNBOOK_HOME}/components/{{ component.component }}/{{ component.component }}.default.story.yml
      $ref: designbook-drupal/components/schemas.yml#/SdcStory
    component-js:
      path: ${DESIGNBOOK_HOME}/components/{{ component.component }}/{{ component.component }}.js
---

# Write Component

Produce the complete artifacts for the selected component and requested delta. `component.props` and `component.slots` are the typed interface written into those artifacts. Existing content is the baseline for a change; blueprint defaults apply to new structure only.

## Result: component-yml

Retain the component identity, unrelated variants, props, slots, dependencies and library declarations. A requested prop or slot rename is complete only when every affected consumer declared by intake uses the new contract.

## Result: component-twig

Preserve unrelated rendering and interaction behavior while implementing the selected delta.

## Result: component-story

Preserve the default story identity and unrelated examples. Every affected non-default story has its exact path and the shared story schema declared as an output in the saved definition, using the variant-story building block where appropriate. Preserve unaffected story files.

## Result: component-js

Include scripting when the selected outcome requires a change or new behavior. Retain existing unrelated handlers and library wiring. Existing scripts that need no edit remain preserved inputs.

Completion: all declared artifacts express the requested delta and preserve the intake inventory; all required consumer edits have declared producing tasks. Build and browser verification are separate planned tasks for every declared variant and affected consumer.

```

### task:create-variant-story (task, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/components/tasks/create-variant-story.md)
```
---
name: designbook-drupal:components:create-variant-story
title: Create Variant Story {{ component.component }}.{{ variant.id }}
trigger:
  steps:
    - write-component
filter:
  frameworks.component: sdc
priority: 10
params:
  type: object
  required:
    - component
    - variant
  properties:
    component:
      $ref: designbook/design/schemas.yml#/Component
    variant:
      $ref: designbook/design/schemas.yml#/Variant
result:
  type: object
  required:
    - variant-story
  properties:
    variant-story:
      path: >-
        ${DESIGNBOOK_HOME}/components/{{ component.component }}/{{ component.component }}.{{ variant.id
        }}.story.yml
      glob: ${DESIGNBOOK_HOME}/components/*/*.!(default).story.yml
      $ref: designbook-drupal/components/schemas.yml#/SdcStory
---


```

### task:refresh-components (task, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/design/tasks/refresh-components.md)
```
---
title: Refresh built components
trigger:
  steps: [refresh-components]
params:
  type: object
  required: [command, cwd, index_url, story_ids]
  properties:
    command: {type: string, description: Storybook build command resolved during intake.}
    cwd: {type: string, description: Absolute Storybook application directory.}
    index_url: {type: string, description: Absolute live Storybook index URL resolved during intake.}
    story_ids:
      type: array
      minItems: 1
      description: >
        CSF story ids for the frozen component+variant selection. For components
        written in this run, derive each id from namespace + group + component +
        variant via the active component-framework story-address rule. For retained
        existing stories, copy the exact id from the live index. The list is the
        fixed scope checklist for those identities.
      items: {type: string}
result:
  type: object
  required: [build, index]
  properties:
    build:
      $ref: ../schemas.yml#/StorybookBuild
    index:
      $ref: ../schemas.yml#/StorybookIndex
---

# Refresh built components

Produce successful build evidence and refreshed index entries for every selected `story_ids` value after the declared component writes. The live Storybook instance reflects those writes before dependent mappings or scenes are produced.

`story_ids` is the fixed scope checklist for this run: the union of (1) CSF ids **derived** from each written component’s frozen identity (`namespace` + `group` + `component` + `variant`) under the active component-framework story-address rule, and (2) exact live-index ids for any retained existing stories. Selection stays that identity set; the refresh proves those addresses exist after the build.

Completion: `build` contains the actual successful command result, and `index` contains every selected story from the refreshed live inventory. Missing selected stories block the task; target selection stays fixed.

```

### task:create-scene-file (task, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/scenes/tasks/create-scene-file.md)
```
---
title: 'Create Scene File: {{ section.id }}'
trigger:
  steps:
    - create-scene-file
params:
  type: object
  required:
    - section
    - vision
  properties:
    section:
      type: object
      description: >
        SceneFile-top-level metadata for the file being created (id, title, description, status, order,
        group).
      $ref: ../schemas.yml#/SceneFile
    vision:
      path: $DESIGNBOOK_DATA/vision.yml
      workflow: /debo-vision
      type: object
    sections_dir:
      path: $DESIGNBOOK_DATA/sections/
      type: string
    scene_path:
      type: string
      description: Exact missing SceneFile path selected during intake.
      resolve: scene_path
      from: section.id
result:
  type: object
  required:
    - scene-file
    - scene_id
  properties:
    scene-file:
      path: $DESIGNBOOK_DATA/{{ scene_path }}
      type: object
      validators:
        - scene
      $ref: ../schemas.yml#/SceneFile
    scene_id:
      $ref: ../schemas.yml#/SceneId
---

# Create Scene File

Produce an initial SceneFile with the complete metadata supplied by intake and an empty scene array. Intake selects this initializer only for a missing file, before its declared scene write. Existing files remain intact.

Completion: the new file preserves the supplied section or canonical shell identity and is ready for its dependent write. The scene ID identifies the primary target selected during intake.

```

### task:write-scene (task, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/scenes/tasks/write-scene.md)
```
---
title: 'Write Scene: {{ scene_name }}'
trigger:
  steps:
    - write-scene
domain:
  - components
  - scenes
params:
  type: object
  required:
    - scene_path
    - components_dir
    - scene_name
    - scene_scope
    - items
  properties:
    scene_name:
      type: string
      description: Exact SceneDef.name selected during intake; unique within scene_path.
    scene_scope:
      type: string
      enum: [screen, shell, standalone]
      description: Actual target role, including consumer writes originating in another domain intake.
    items:
      type: array
      description: Planned SceneNode tree for the selected scene, same schema as the written result.
      items:
        $ref: ../schemas.yml#/SceneNode
    scene_path:
      type: string
      description: >
        File path (relative to $DESIGNBOOK_DATA) of the target SceneFile. Supplied by the calling workflow via
        the scene_path resolver.
    components_dir:
      path: $DESIGNBOOK_DIRS_COMPONENTS
      type: string
      description: Components directory — location resolved by the active framework skill.
    components:
      type: array
      resolve: components_index
      description: >
        Component IDs fixed during intake, with artifact data from any declared build predecessor. Every `component:` field in the scene
        result MUST match one of these ids — the compiled schema enum enforces this automatically.
      items:
        type: object
        required:
          - id
        properties:
          id:
            type: string
            description: Fully qualified component ID fixed during intake.
          import_path:
            type: string
            description: Known component import path.
          story_id:
            type: string
            description: Known Storybook story ID.
    reference:
      type: object
      $ref: ../../design/schemas.yml#/DesignReference
    design_scenes:
      path: $DESIGNBOOK_DATA/design-system/design-system.scenes.yml
      type: object
      $ref: ../schemas.yml#/SceneFile
    data_model:
      path: $DESIGNBOOK_DATA/data-model.yml
      type: object
    section_scenes:
      path: $DESIGNBOOK_DATA/{{ scene_path }}
      type: object
      $ref: ../schemas.yml#/SceneFile
result:
  type: object
  required:
    - scene-file
  properties:
    scene-file:
      path: $DESIGNBOOK_DATA/{{ scene_path }}
      glob: $DESIGNBOOK_DATA/**/*.scenes.yml
      validators:
        - scene
      $ref: ../schemas.yml#/SceneFile
---

# Write Scene

## Result: scene-file

Produce the complete SceneFile for the selected `scene_path` and `scene_name` from `section_scenes` plus the requested delta. The selected scene's `items` match the declared SceneNode tree. A uniquely matching name replaces only the selected scene's requested content in its current array position. An absent name adds exactly one entry. Multiple matches or conflicting selectors block execution and require corrected intake.

Preserve sibling scenes and their order, unrelated selected-scene fields, and unrelated file metadata. Preserve the file and scene identities unless intake explicitly declared a rename and every reference edit. Repeating the same delta leaves one target entry and the same semantic result.

The target role is `scene_scope`, regardless of the originating workflow. Applicable rules use this parameter for screen, shell or standalone constraints. The existing file comes from intake or a declared `create-scene-file` predecessor for an absent file.

Completion: exactly one selected entry expresses the requested delta; all preserved content matches the baseline. Every necessary dependent edit and build/render check is already declared in the saved definition.

```

### ctx:cli-surface (rule, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/workflow/rules/cli-surface.md)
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

### ctx:variant-transport (rule, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/design/rules/variant-transport.md)
```
---
trigger:
  steps: [write-component, refresh-components, validate, create-scene-file, write-scene, map-entity]
  domain: [components, scenes]
---

# Variant Transport

`variants:` in a component's definition is the **single declaration site** for a
component's variant set — the enumerated set of variant IDs a component supports.
No render path re-declares that set. Selecting *among* the declared variants happens
through exactly one channel per render path; a render path never carries two competing
variant-selection channels at once.

## Render-Path Matrix

| Render path | Selection channel | Notes |
|---|---|---|
| Story file (`<component>.<variant>.story.yml`) | Top-level `variant` field | The story identity already encodes the variant in its filename; the top-level `variant` field is the single selection channel for that file. A `variant` key nested under `props` is a second, competing declaration and is forbidden. |
| Scene/mapping node (a scene, entity view-mode, or shell composition placing a component instance) | `props.variant` | The renderer forwards only a node's `props` to the component; a top-level `variant:` key on a scene/mapping node is silently ignored. `props.variant` is the correct — and only — selection channel here. |
| Backend-driven selection (`variant_id`) | The `variant_id` field of the backend's own component-selection mechanism | `variant_id` is a backend transport detail carrying an already-resolved variant choice into the render call. It does not create a second source of truth alongside `variants:`, and it is a different field name from both `variant` (story) and `props.variant` (scene node) — do not conflate the three. |

A component's `.component.yml` never declares a `variant` (or `*_variant`) property
under `props.properties` — that would create a second, competing declaration of the
variant set alongside `variants:`. This constraint is independent of the render-path
matrix above: it governs the component's own schema, not how a consumer selects among
the variants that schema declares.

## Checks

| ID | Severity | What to verify | Where |
|---|---|---|---|
| VARIANT-01 | error | A `.component.yml`'s `props`/`props.properties` never declares a `variant` or `*_variant` property when `variants:` is populated | body |
| VARIANT-02 | error | A `.story.yml` file selects its variant via the top-level `variant` field, never via a `variant` key nested under `props` | body |

```

### ctx:typed-component-boundary (rule, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/design/rules/typed-component-boundary.md)
````
---
trigger:
  steps: [write-component, refresh-components, validate, create-scene-file, write-scene, map-entity]
  domain: [components, scenes]
---

# Typed Component Boundary

A component varies only through named typed props or declared variants — never through
an open-ended prop that hands a caller raw styling material to fill in. A caller selects
*what* the component is (a variant) or supplies *typed values* (a size enum, a color
token, a boolean flag); it never supplies *how* the component looks by injecting a class
string, style string, or similar free-form styling payload.

## Permitted: Attribute/Class Merge at the Component's Own Root Element

A component may merge caller-supplied HTML attributes (including a `class` attribute)
onto **its own root element**, for the caller's own integration needs (test hooks,
layout-context spacing utilities applied by the parent that owns that spacing decision).
This is attribute passthrough at the boundary the component itself controls — the
component's internal structure and its own variation are untouched by what comes through.

## Forbidden: An Open `class`/`classes` Prop the Caller Fills In

A component must not declare a `class` or `classes` prop in its own schema as the
mechanism through which a caller selects the component's appearance. If a caller can put
arbitrary layout, color, size, or spacing classes into that prop and have the component
render differently as a result, the prop has become an undeclared, untyped variant
channel — every distinct value is an undocumented variant the component's schema never
enumerates.

**Wrong** (open prop used to steer the component's own appearance):

```yaml
props:
  properties:
    classes:
      type: string
      description: Additional classes for color and spacing
```

```
{{ classes }}  <!-- caller decides: bg-blue-500 px-4 py-2, or bg-red-500 px-8 py-1, ... -->
```

**Correct** (typed props / declared variants for anything the component varies by):

```yaml
props:
  properties:
    size:
      type: string
      enum: [sm, md, lg]
    tone:
      type: string
      enum: [neutral, accent]
variants: [default, compact]
```

## Checks

| ID | Severity | What to verify | Where |
|---|---|---|---|
| TYPED-01 | error | A component's `props`/`props.properties` does not declare a `class` or `classes` property used to inject layout classes (spacing, positioning, grid/flex placement) that a caller fills in to change the component's own layout | body |
| TYPED-02 | error | A component's `props`/`props.properties` does not declare a `class` or `classes` property used to inject color, size, or padding variation that a caller fills in to steer the component's appearance | body |
| TYPED-03 | error | A component's `props`/`props.properties` does not declare a new open `class`/`classes` prop as a general styling escape hatch; appearance variation is expressed via named typed props or `variants:` instead | body |

````

### ctx:story-image-node-renderer (rule, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/design/rules/story-image-node-renderer.md)
```
---
trigger:
  steps: [write-component, create-sample-data]
  domain: [components, sample-data]
  paths: ['$DESIGNBOOK_HOME/components/**/*.story.yml']
---

# Component Stories Need Their Own ImageNode Renderer

A designbook ImageNode (`{ image: <style>, src, alt }`) is turned into rendered
image markup by the entity-mapping pipeline's image builder. That builder runs
only for the **entity/record-driven stories** generated from a mapping plus
sample data — not for a component's own **standalone/docs story** (a plain
`*.story.yml` slot value written by hand or by the component-authoring stage).

A bare ImageNode placed directly in a component story's slot therefore falls
through every built-in story-node renderer (component reference, element,
markup, plain image-by-URL) and gets serialized as an opaque object — the
component story shows the raw object literal where the image should be, instead
of an `<img>`.

## The fix — register a custom story-node renderer once

Register one additional story-node renderer, globally, in the Storybook
configuration used by the SDC/component-story addon. Match any value shaped like
a designbook ImageNode (has an `image` key, is not itself a component/element
node) and render a plain `<img>` from its `src`/`alt`, falling back to the
project's shared placeholder image when `src` is absent. This also needs to fire
for an ImageNode nested inside another component's slot (e.g. a wrapper
component that composes an image with surrounding chrome).

Notes:

- The renderer's output must be a string the addon can embed directly into the
  generated story markup (e.g. return a JSON-stringified HTML string, mirroring
  how the addon's other built-in node renderers return their markup).
- This is a one-time addon-configuration change — it covers every component's
  image slots. Do not work around the broken rendering by editing each story
  file individually.
- The entity/record-driven story remains the authoritative visual surface (it
  runs the real image-rendering pipeline); the component story's `<img>` is a
  lightweight preview stand-in.

## Checks

| ID | Severity | What to verify | Where |
|---|---|---|---|
| SIMG-01 | error | No component/docs story renders a raw serialized object where an image slot should be | rendered component story |
| SIMG-02 | warning | A custom story-node renderer for the designbook ImageNode shape is registered in the Storybook/addon configuration | Storybook config |

```

### ctx:region-properties (rule, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/design/rules/region-properties.md)
```
---
name: designbook:design:region-properties
trigger:
  steps: [write-component]
---

# Region Properties

Implement the planner's explicit target structure and token mappings. Each
responsive change, asset choice and interaction behavior belongs in the saved
work order. Source measurements from the bound observation package support
verification of those decisions; they are not an invitation for the worker to
redesign the target.

Visual properties use classes and declared design tokens according to the
selected integration. Required token changes are explicit predecessors. A missing
target structure, token mapping or responsive decision blocks the step.

```

### ctx:referenced-content-view-mode (rule, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/design/rules/referenced-content-view-mode.md)
```
---
trigger:
  steps: [write-component, map-entity]
  domain: [components, data-mapping]
---

# Referenced Content Renders ONLY via Its Own View Mode

Reinforces [entity-reference-rendering.md](entity-reference-rendering.md): a parent
must never reach through an entity/record reference and render the child's fields
(title, image, link, text) inside its own or a bespoke item markup. Every resolved
reference is rendered by the **referenced bundle's own view mode**, and the parent
only supplies the **slot** where that rendered output lands.

## The rule

1. **Emit one referenced-entity render node per item**, placed into a parent slot.
   The mapping/rendering engine resolves the referenced bundle's own
   entity-mapping/view-mode and self-renders the child; the parent's own mapping
   never reads the child's field values.

2. **No bespoke per-item component exists solely to render a referenced child's
   fields.** A component whose entire purpose is repeating a referenced child's
   title/image/link inside a parent-owned wrapper is the anti-pattern this rule
   removes. That markup belongs to the **referenced bundle's own view-mode
   component + mapping**, not a sibling component the parent inlines.

3. **Different markup for the same reference → a dedicated view mode, still
   entity-rendered.** When a reference needs to render differently from an
   existing view mode, do not hand-roll the alternate markup in the parent.
   Add the new view-mode display and its own entity-mapping to the appropriate
   component, and reference it by name. The parent still only renders the slot.

4. **Reuse an existing shared view-mode component** for any reference that already
   has a suitable rendering; introduce a new view-mode component only when the
   markup is genuinely distinct from what already exists.

5. **This applies to any referenceable child**, not just top-level content
   entities — a referenced sub-record (paragraph, block, fragment) is rendered the
   same way: through its own bundle's view-mode render node, with the parent
   (tab strip, grid, carousel chrome) supplying only the slot.

6. **Sample data for a referenced-entity render node lives in that bundle's own
   sample-data record**, keyed for lookup by the rendering engine — never inlined
   into the parent's sample-data record as embedded child field values.

## Checks

| ID | Severity | What to verify | Where |
|---|---|---|---|
| RVM-01 | error | A multi-value entity/record reference renders each child as its own render node in a slot — the parent does not render child fields itself | parent mapping + markup |
| RVM-02 | error | No bespoke component exists solely to render a referenced child's fields; that markup lives in the referenced bundle's own view-mode component | components |
| RVM-03 | error | Distinct reference markup has its own dedicated view mode + entity-mapping; it is not hand-rolled in the parent | view-mode config + entity-mapping |
| RVM-04 | warning | A reference that already has a suitable shared view-mode component reuses it instead of introducing a new one | mapping |
| RVM-05 | warning | Referenced-entity sample data lives in that bundle's own sample-data record, not inlined in the parent's record | sample-data |

```

### ctx:presenter-composition (rule, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/design/rules/presenter-composition.md)
```
---
trigger:
  steps: [map-entity, write-scene]
  domain: [data-mapping, components, scenes]
---

# Presenter Composition

A presenter — an entity-mapping, form-mapping, or scene/mapping node — owns the *decisions*
around a render: which entity/record feeds it, whether and how many times a component
appears, and which slot or variant it lands in. It never owns the *visible* result of those
decisions. Anything a viewer can see — a run of markup, a layout structure, a repeated
visual pattern — is a component's output, addressed by the presenter, not authored inside it.

## What a presenter owns

- **Data flow** — reading fields off the mapped entity/record and routing values into a
  component's `props`.
- **Conditions** — branching on field values or entity state to pick a component, a variant,
  or a slot.
- **Loops** — iterating a multi-value field or referenced collection into repeated slot
  items (see [entity-reference-rendering.md](entity-reference-rendering.md) for how
  referenced entities are resolved and placed).
- **Render metadata** — view-mode/form-mode selection, `EntityNode`/record references, and
  other bookkeeping the renderer consumes, never visual output itself.
- **Slots** — routing rendered entities/components into a parent component's declared
  slots.
- **Variant selection** — choosing among a target component's declared `variants:` via
  `props.variant`, per [variant-transport.md](variant-transport.md).

## What a presenter must not own

New visible, reusable markup. If a render needs something the viewer sees that no existing
component already produces, that something is a component — the presenter only decides
*whether* and *with what data* it appears. A presenter that inlines markup to avoid
creating or extending a component has taken over a component's job; the visual result then
exists nowhere a component boundary can validate, vary, or reuse it.

## Component inventory check is mandatory before new markup

Before a presenter/mapping introduces anything a viewer would see that is not already the
addressing of an existing component (a prop, a slot assignment, a variant choice), check
the current component inventory (the built/refreshed Storybook index) for a component that
already satisfies the need. Record the outcome of that check — which existing component
was reused, or why none satisfied the need and a new/extended component was required —
alongside the change (e.g. in the task's completion notes or the change's commit/PR
description). Skipping the check, or introducing new markup without recording the
decision, is not a shortcut — it is exactly the failure this rule exists to catch.

## Checks

| ID | Severity | What to verify | Where |
|---|---|---|---|
| COMPOSE-01 | error | An entity-mapping/form-mapping/scene-mapping node does not emit visible markup (raw HTML/text structure) itself — every visual result is addressed through a `component` reference, its `props`, and its `slots` | body |
| COMPOSE-02 | error | A presenter/mapping expresses data flow, conditions, loops, render metadata, slot routing, and variant selection only — not new component-equivalent presentation structure | body |
| COMPOSE-03 | warning | Before new visible markup is introduced, the component inventory was checked and the reuse decision (reused vs. new/extended component, and why) is recorded alongside the change | change record |

```

### ctx:markup-derivation (rule, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/design/rules/markup-derivation.md)
```
---
trigger:
  steps: [write-component, write-scene]
  domain: [components, scenes]
---

# Build the planned target structure

Build the concrete hierarchy, component IDs, slots, props, content, styling and
interaction behavior fixed in the task's work order. The planner owns these
implementation decisions. The selected reference package supplies observed
source evidence for targeted checks; observed node IDs and source locators are
not instructions to duplicate the source tree as target markup.

Every visible region, repeated item, form, image, text treatment and interactive
state in the declared acceptance scope needs an explicit implementation mapping
in the plan. Preserve the declared content order, semantic relationships,
responsive changes and accessibility behavior. Use the specified downloaded
assets and font binaries with the planned public paths. A missing asset mapping,
layout value, state behavior or component decision blocks the step with the exact
missing decision; execution does not inspect the live source or choose a new
component architecture.

Text-only requests use their complete planned appearance, behavior and responsive
criteria. Captured reference and actual Storybook structure remain separate from
the target structure so verification can compare explicit correspondences.

```

### ctx:local-image-assets (rule, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/design/rules/local-image-assets.md)
```
---
trigger:
  steps: [write-component, map-entity, create-sample-data]
  domain: [components, data-mapping, sample-data]
---

# Story and Sample Images Are Local, Committed Assets

A component story or sample-data record renders in a headless preview (Storybook)
with no access to a live backend. An image `src` pointing at a production/staging
URL, a CDN, or a backend-internal file path (e.g. a Drupal `public://` or
`/sites/default/files/…` style path) 404s there, depends on an external host being
reachable, and does not reflect how the real backend actually renders the field.

## The rule

1. **Render path stays the same as production.** A story or sample record still
   emits an ImageNode/EntityNode through the project's normal image-rendering path
   (see the backend integration's own image-field rule). Only the `src` value
   changes for preview purposes — never hardcode an `<img>` tag to work around a
   broken image path.

2. **`src` in a story or sample record is a LOCAL, committed asset.** Download the
   real reference image once into the project's static asset directory (the
   directory the preview server serves at its root), and reference it with a
   root-relative local path. Never an absolute/external URL, never a
   backend-internal storage path, never an invented filename that does not exist
   on disk.

3. **When no real content asset exists yet**, use the project's shared placeholder
   image mechanism instead of inventing a new per-file external URL (a public
   placeholder-image service, a random CDN link, etc.). A project typically already
   has an image-provider fallback for this case — reach for it before adding a new
   external dependency.

## Responsive support with a single downloaded original

- A single downloaded original still supports per-breakpoint aspect-ratio
  responsiveness when the image-rendering path derives it from style/breakpoint
  configuration rather than from the file itself.
- Multi-resolution `srcset` generally requires multiple source files. If a case
  genuinely needs it, download several sizes into the asset directory and build the
  `srcset` explicitly — this is an opt-in extension, not the default expectation for
  every image.

## Checks

| ID | Severity | What to verify | Where |
|---|---|---|---|
| LIMG-01 | error | No image `src` in any story/sample-data file is an absolute/external URL, a CDN link, or a backend-internal storage path | story files, sample-data files |
| LIMG-02 | error | Every image still renders through the project's normal image-rendering node (ImageNode/EntityNode) — no hardcoded `<img>` added to work around a broken path | component markup + mapping |
| LIMG-03 | warning | Story/sample `src` values point at a committed local asset that exists on disk under the preview server's static root | static asset directory |
| LIMG-04 | warning | A missing real content asset uses the project's shared placeholder mechanism rather than a newly invented external URL | story files, sample-data files |

```

### ctx:icon-sprite (rule, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/design/rules/icon-sprite.md)
```
---
trigger:
  domain: components
---

# Icon Sprite Rendering

A design system that renders icons through a shared icon component backed by a
generated SVG sprite gets that rendering consistent, cacheable, and colorable via
`currentColor`. Every icon consumption goes through that shared component — never
a hand-written inline `<svg><use>`.

## Consumption — always the shared icon component

Render an icon by including the shared icon component, never by hand-writing a
`<svg><use href=…>` inline in a component's own markup:

- The icon identifier is the sprite symbol id (typically the source filename).
- Size is expressed through a token from the component's own sizing scale, never a
  hand-written width/height utility pair. An unconstrained size on an `<svg>` inside a
  flex or grid ancestor can blow past its intended box — pick the token instead of
  hand-sizing.
- Color follows `currentColor`; set it on an ancestor via a text-color utility or
  token rather than styling the `<svg>` fill directly.
- Extra styling passes through the component's own class-merge mechanism, not
  ad hoc markup on the `<svg>`.

The shared icon component's own template is the only place a raw
`<use href="…">` reference may appear.

## Generation — a build step, not a hand-maintained file

The sprite is assembled at build time from individual tracked SVG source files (one
file per symbol); the assembled sprite itself is a generated artifact:

- **Source of truth:** the tracked per-symbol SVG files. Add or edit an icon there.
- **Generated output:** the sprite file. Do not hand-edit it — any manual edit is
  overwritten by the next build. It MAY be gitignored as a build artifact; when it
  is, a fresh checkout has no sprite until the first build runs.
- **Serving:** the dev/build/preview server MUST serve the generated sprite at the
  exact URL the icon component references it by. A static-file configuration gap
  here is a common, silent failure: the icon `<svg>` renders at its sized
  dimensions but shows nothing, because the `<use href>` target 404s — no console
  error, no visibly broken markup, just an empty box.
  **Verify after any icon work:** fetch the sprite URL directly and confirm a 200
  response, not a 404.

### Adding or changing an icon

1. Add or edit the per-symbol source SVG file.
2. Run the build (or its watch mode) to regenerate the sprite.
3. Reference the new symbol id from the shared icon component.

Icon SVGs heavy with gradients or `<defs>` can have their ids collapsed or dropped
by SVG optimization during the build — verify the symbol actually survived in the
generated sprite after adding one.

## Checks

| ID | Severity | What to verify | Where |
|---|---|---|---|
| ICON-01 | error | Icons render via the shared icon component, not a hand-written `<svg><use>` outside that component's own template | component markup |
| ICON-02 | error | The referenced icon id exists as a per-symbol source file the sprite build consumes | icon source directory |
| ICON-03 | warning | Icon size is set via a sizing-scale token, not a hand-written width/height utility pair; color resolves through `currentColor` set on an ancestor | component markup |
| ICON-04 | warning | New icons are added as source files, never by hand-editing the generated sprite | icon source directory |
| ICON-05 | error | The dev/build/preview server serves the generated sprite at 200, not 404, at the URL the icon component references | server static-file config |

```

### ctx:component-contract-index (rule, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/design/rules/component-contract-index.md)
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

### ctx:token-backed-utilities (rule, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook-css-tailwind/rules/token-backed-utilities.md)
```
---
trigger:
  domain: components
filter:
  frameworks.css: tailwind
---

# Token-Backed Utility Scale

When porting a design reference into a component, every styling effect in the
markup MUST be expressed using the established utility scale — snapping values to
the existing spacing/sizing/color/typography steps — never an arbitrary value and
never a component-specific dimension-token alias invented to pixel-match the
reference.

## The Twig/markup IS the stylesheet

A correct port carries the component's entire look in its markup `class`
attributes — a reviewer must see how the component looks by reading the markup
alone, not a parallel component-scoped stylesheet that re-declares the same
properties the utilities already express.

A component-scoped partial that re-declares the ported styling verbatim (raw
`display`/`padding`/`margin`/`background`/`border`/`color`/`font`/`gap`/`flex`/`grid`
declarations keyed on carried-over source class names) is the explicit failure
this rule exists to prevent — it relocates the styling, it does not convert it.
"Ported into a partial" is not done; the work is done only when the styling lives
in utilities.

None of the following are an escape hatch for reaching outside the utility scale:
a media query (use the project's named breakpoints), a descendant element (put the
utility on that element directly in markup), a pseudo-class/element (use named
variants). Every arbitrary utility value — including an arbitrary `var(...)` form
or an optical nudge — is prohibited. When no existing named utility and no central
token fit, record the missing token as a finding; do not substitute a literal or
arbitrary value to make progress.

## Scale wins on collision — do not clone the reference's raw pixels

A design reference's own spacing/sizing scale does not necessarily equal the
project's Tailwind scale, and class names can collide numerically between the two
systems even when they look similar. **The project's Tailwind scale is the source
of truth for the new design system — it always wins on collision.**

- Map a reference class to the **same-intent Tailwind utility** and accept the
  Tailwind scale's value. Do not reproduce the reference's raw pixel value with an
  arbitrary utility just to pixel-match the source.
- Where no clean same-name match exists, snap to the nearest standard Tailwind
  utility that fits the intent, rather than an arbitrary px value.
- Use established spacing/sizing steps directly. Do not introduce dimension tokens
  or component-specific utilities for ordinary padding, margins, gaps, sizes, or
  offsets — snap to the nearest existing step instead of inventing a new one.
  A newer Tailwind version accepting additional numeric/fractional classes does not
  make them part of this project's established scale.
- Do not reproduce a component's old measurements as a family of narrowly named
  tokens. First use standard spacing, sizing, radius, typography, and responsive
  layout utilities. Central tokens are for shared design decisions, not aliases for
  individual pixel offsets.
- There are no arbitrary-value exceptions — not brand hex values, not exact grid
  tracks, not optical alignment. A genuinely reusable value goes into the project's
  maintained central token source and is exposed as a named utility through the
  project's token workflow; it never lands directly in markup, an inline style, or a
  component partial.
- Consequence: a ported component's spacing may differ from the design reference
  by named token steps. That difference is expected and accepted by visual
  comparison tooling — do not chase it with arbitrary px values.

## Constraints

- **Forbid** emitting any utility class with no backing CSS declaration — an
  invented, approximated, or unresolved class name is a hard error.
- **Forbid** carrying the design reference's own custom class names directly into
  the markup without resolving them to actual CSS and expressing that CSS as
  utilities.
- **Forbid** carrying over a source CSS-framework's utility class names (from
  Bootstrap or similar) directly; resolve them to CSS and re-express as this
  project's utilities.
- Use existing semantic or primitive color tokens by name; never a literal color
  value or an arbitrary `var(...)` utility at a component call site.

## Existing central tokens — do not regenerate curated CSS

A named utility only resolves if its token already exists in the committed
token CSS. Never invent a token name or an arbitrary `var(...)` utility. When the
ported styling needs a value with no matching central token:

1. For ordinary dimensions, select the nearest established step instead of adding
   a token. Only a genuinely shared design decision — absent from the existing
   scale — justifies introducing a meaningful new central token, added through the
   project's maintained token-update path.
2. If the safe update path is unavailable, leave the finding open until a central
   token and named utility are added. Do not move a literal into markup, an inline
   style, or a partial as a stopgap.

After any token change, rebuild the compiled CSS so the named utility and token
actually land in the built stylesheet — editing a markup `class` or a partial has
zero visual effect until that rebuild runs. Verify both the preview surface and
the production runtime after rebuilding, rather than assuming either the source or
the compiled CSS alone is authoritative.

## Escape hatch — narrow

Utilities-in-markup is the default. A component-scoped partial exists only for a
narrow effect a class-on-element utility genuinely cannot reach:

- JS-toggled state-class combinations on the same element (a class a behavior
  script flips at runtime, styled in combination with a base state). Express the
  base state with utilities in the markup; the partial carries only the toggled
  delta.
- `@keyframes` definitions.
- Uncontrolled raw markup (an unescaped HTML blob the component does not own) is
  not an automatic exception — record it as a conflict; do not add a descendant
  selector to reach into it.

When a partial is unavoidable:

- One partial per component.
- Use the utility-application directive (e.g. `@apply <utility>`) for every
  declaration that has a utility equivalent; raw CSS only for the truly
  unexpressible remainder.
- The partial is imported into the project's compiled entrypoint per the project's
  own build wiring.
- A one-line comment per rule states which narrow reason above justifies it.
- A component that needs no escape-hatch rule has no partial — do not create an
  empty or redundant one.

## Checks

| ID | Severity | What to verify | Where |
|---|---|---|---|
| TBU-01 | error | Every utility class in the markup has a resolved CSS declaration; no invented or unevaluated class names | component markup |
| TBU-02 | error | No design-reference custom class names or source-framework utility class names appear unresolved in the markup | component markup |
| TBU-03 | error | A component-scoped partial, when present, is wired into the project's compiled entrypoint per its own build convention | build entrypoint |
| TBU-04 | error | Colors use existing semantic or primitive named tokens; no literal or arbitrary `var(...)` utility appears at a call site | component markup / partial |
| TBU-05 | error | The component's static look lives in utility classes in the markup, not in a partial; a partial re-declaring utility-expressible properties is a violation | component markup / partial |
| TBU-06 | error | A partial contains only narrow escape-hatch rules (JS-state combinations or `@keyframes`); media queries, pseudo-classes, controllable descendants, and uncontrolled-markup substitutions are not in the partial | partial |
| TBU-07 | error | Reference-scale spacing/sizing classes map to same-intent utilities on this project's scale, with no arbitrary-value cloning of the reference's raw pixels | component markup |

```

### ctx:region-properties-2 (rule, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook-css-tailwind/rules/region-properties.md)
```
---
trigger:
  steps: [write-component]
filter:
  frameworks.css: tailwind
---

# Region Properties — Tailwind output

Apply captured-style derivations only when intake supplied `region_properties`; text-only changes use the saved criteria and preserved structure.

Materialize `region_properties.style` as inline Tailwind utility classes on the
element, following `component-styling.md`. Utilities are the styling surface —
do not emit component CSS rules or `@apply` blocks in `${DESIGNBOOK_CSS_APP}`
for region styling.

- Map captured values to token-backed utilities: `bg-<token>`, `text-<token>`,
  `py-[var(--layout-spacing-…)]`, `max-w-[var(--container-…)]`. Reuse design
  tokens; add a token before falling back to an arbitrary value.
- Arbitrary values (`bg-[#…]`, `min-h-[60px]`) are a last resort, only when the
  design reference needs a value with no matching token.
- Dimensional anchors derived from `bbox` (e.g. `min-h-[…]`) are allowed only
  when no spacing/sizing token fits.
- The sole case for an external rule is a complex effect Tailwind cannot express
  (e.g. a multi-stop gradient) — and then per `component-styling.md`, not a
  per-region `@apply` block in the shared app CSS.

## Responsive utilities (mobile-first)

Map the mobile-first `region_properties` to Tailwind's mobile-first utilities:

- `style` → unprefixed base utilities.
- `overrides[<bp>].style` → `<bp>:`-prefixed utilities for only the changed
  properties (e.g. base `flex-col` + `overrides.xl.layout=flex-row` → `flex-col xl:flex-row`).
- `overrides[<bp>].hidden === true` → `<bp>:hidden`; `hidden === false` on a
  node hidden at base → `hidden <bp>:flex` (or the appropriate display).

```

### ctx:font-availability (rule, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook-css-tailwind/rules/font-availability.md)
```
---
trigger:
  domain: components
filter:
  frameworks.css: tailwind
---

# Font Availability

A `font-*` utility may only be emitted when the font it resolves to is actually loadable. Using a typography utility whose underlying token is unresolved produces no error — the browser silently falls back to a serif/system font, and the compare stage cannot recover the lost typography. This rule makes that condition blocking instead of silent.

Before a component emits any `font-*` utility (e.g. a token-backed `font-heading`, `font-body`, or an arbitrary `font-[var(--font-…)]`):

- The `--font-*` token it maps to MUST resolve to a concrete family name. A token value that still contains an unresolved alias placeholder (a `{…}` segment) is not a family — it is a generation defect upstream.
- A matching `@font-face` declaration MUST exist for that family, or the family MUST be a generic/system family (`sans-serif`, `serif`, `monospace`, `system-ui`, …).

When neither holds, the font is unavailable. Treat that as a blocking defect of
the same weight as a missing component: leave the current task pending, append
the exact why to the execution [problems sidecar](../../designbook/resources/workflow-execution.md)
beside the plan, and continue other tasks — never mark the check passed via a
silent system-font fallback. The token and `@font-face` are owned by the
`css-generate` workflow; a missing self-hosted family is sourced from the design
reference's downloaded font binaries. When the sealed plan has no task that can
repair the face, record that ownership gap in the problems entry and keep going.

```

### ctx:component-styling (rule, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook-css-tailwind/rules/component-styling.md)
```
---
trigger:
  domain: components
filter:
  frameworks.css: tailwind
---

# Tailwind Component Styling

Use Tailwind utility classes as the default styling surface for component output.

Prefer utilities generated from Designbook tokens:

- Standard Tailwind namespaces use token-backed utilities directly, such as `bg-primary`, `text-on-surface`, `font-heading`, and `rounded-pill`.
- Non-standard namespaces use arbitrary values that reference token variables, such as `max-w-[var(--container-xl)]`, `gap-[var(--grid-md)]`, and `py-[var(--layout-spacing-md)]`.
- Exact arbitrary values are allowed when the design reference requires a value that has no token yet. Prefer creating or reusing a token when the value is part of the design system.

Do not create external component stylesheet rules for ordinary layout, spacing, color, typography, border, radius, or responsive behavior when Tailwind utilities can express the design.

External CSS is reserved for:

- Tailwind and token infrastructure such as imports, `@theme`, and `@source`.
- Reusable Tailwind-native `@utility` abstractions.
- Complex effects that Tailwind cannot express clearly.

Do not invent BEM or semantic component class names for styling in Tailwind projects. Stable hook classes are allowed only when needed for behavior, testing, or third-party integration, and they must not carry styling responsibility.

```

### ctx:component-source (rule, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook-css-tailwind/rules/component-source.md)
````
---
trigger:
  domain: components
filter:
  frameworks.css: tailwind
---

# Tailwind Component Source Registration

Tailwind's JIT compiler must see every file that uses utility classes. The current blueprint uses a single **wildcard** `@source` in `$DESIGNBOOK_CSS_APP` that covers all components at once:

```css
/* In $DESIGNBOOK_CSS_APP (e.g. app.src.css) */
@source "../components/**/*.{twig,js,yml}";
```

## When this rule is satisfied automatically

- The wildcard directive above is already present in `$DESIGNBOOK_CSS_APP`.
- The new component was created inside `components/<name>/` with `.twig`, `.js`, or `.yml` extensions.

In that case **no edit is required** — the new component is picked up on the next build.

## When an explicit `@source` is required

Only add a per-component directive if the wildcard does not apply, e.g.:

- The component lives outside `components/**` (custom path).
- The component uses a non-standard extension not matched by the wildcard.
- A narrower scan is intentionally configured (no wildcard in `$DESIGNBOOK_CSS_APP`).

```css
/* Only if wildcard does not cover the component */
@source "../custom-path/new-component";
```

## Verification

After creating the component, confirm one of the following holds before ending the stage:

1. `$DESIGNBOOK_CSS_APP` contains a wildcard `@source` that matches the new component's directory, **or**
2. `$DESIGNBOOK_CSS_APP` contains an explicit `@source` entry for the new component's directory.

Without a matching directive, Tailwind utility classes used in the component's template will not be compiled into the output CSS.

````

### ctx:navigation (rule, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/shell/rules/navigation.md)
```
---
trigger:
  domain: components.layout
filter:
  backend: drupal
---

# Navigation in Shell Components

Header and footer must always include a navigation component as a required slot — never hardcode nav items directly.

Breadcrumb is a separate standalone component and must not be implemented as a navigation variant.

```

### ctx:slot-rendering (rule, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/components/rules/slot-rendering.md)
````
---
trigger:
  domain: components
filter:
  backend: drupal
  frameworks.component: sdc
---

# Twig `embed … only` Drops Slot Variables — Forward Them Explicitly

A component that wraps its content in `{% embed 'namespace:container' … only %}`
uses the `only` keyword to cut the embedded template off from the parent's
variables. A bare `{{ my_slot }}` referenced **inside** the embed body then
resolves to empty even though the slot was actually passed into the wrapping
component — no Twig error, the markup just renders without that slot's content.

Symptom: the component renders its shell and wrapper elements, but one or more
slot blocks inside an `embed … only` are empty.

## The fix — forward the slot variables into the embed

```twig
{% embed 'namespace:container' with { max_width: 'xl', logo: logo, search: search,
                                       navigation: navigation, actions: actions } only %}
  {% block content %}
    <div class="header__logo">{{ logo }}</div>
    <div class="header__nav-end">{{ search }}{{ navigation }}{{ actions }}</div>
  {% endblock %}
{% endembed %}
```

Slots are exposed as top-level component variables — a bare `{{ my_slot }}` at
the component's **top level** (outside any embed) already works without
forwarding. Only the `only`-embed boundary drops them, because `only` intentionally
scopes the embedded template to just what `with { … }` explicitly supplies.

A `{% block name %}{{ name }}{% endblock %}` nested inside an embed, relying on
the variable still being in scope, is unreliable — the explicit
`with { name: name }` forward at the embed call site is the deterministic fix.

For genuinely fixed content that should always render regardless of what a
caller passes (a required brand mark, a footer credit line), render it
**internally** in the component's own Twig — overridable via its slot — rather
than depending on every caller to remember to forward it through an embed
boundary.

## Checks

| ID | Severity | What to verify | Where |
|---|---|---|---|
| SLOT-01 | error | Slot variables referenced inside `{% embed … only %}` are forwarded via `with { slot: slot }` at the embed call site | component twig |
| SLOT-02 | warning | Fixed/always-present content that should not depend on caller forwarding is rendered internally in the component's own Twig, not solely through an embed-forwarded slot | component twig |

````

### ctx:sdc-components (rule, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/components/rules/sdc-components.md)
````
---
trigger:
  steps: [write-component, refresh-components, validate]
  paths: ['$DESIGNBOOK_HOME/components/**/*.component.yml']
filter:
  frameworks.component: sdc
---

# SDC Component Rules

Format and logic constraints for the three SDC artefacts. Build patterns and markup
templates live in [schemas.yml](../schemas.yml) and [blueprints/](../blueprints/).

## Global

### Naming

- Component directory + file basenames: **kebab-case** (`nav-main/nav-main.*`).
- **Slot keys and prop keys: snake_case**. Story field names and Twig variable references mirror these exactly — hyphens silently break Twig (`{{ main-content }}` parses as subtraction and falls back to empty).
- Filename matches directory name.
- Components visually descriptive, never domain-specific: `card` not `article-card`.

### group

`group:` required. Reuse an existing group when one fits; suggested groups: `Action`, `Data Display`, `Form`, `Navigation`, `Layout`, `Shell`.

### Storybook story address

Freeze identity in the plan as `namespace` + `group` + `component` + `variant`. Derive every CSF story id and story URL from that identity.

The SDC Storybook addon builds:

```text
title = {namespace}/{group}/{name}
id    = sanitize(title)--sanitize(variant)
```

`sanitize` lowercases and turns spaces/underscores/other non-alphanumerics into `-` (CSF `toId`). Examples:

| namespace | group | component `name` / dir | variant | CSF story id |
|---|---|---|---|---|
| `test_integration_drupal` | `Shell` | `Header` / `header` | `default` | `test-integration-drupal-shell-header--default` |
| `test_integration_drupal` | `Action` | `Button` / `button` | `primary` | `test-integration-drupal-action-button--primary` |
| `test_integration_drupal` | `Data Display` | `Icon` / `icon` | `default` | `test-integration-drupal-data-display-icon--default` |

`group: Shell` → segment `shell`. `group: Data Display` → segment `data-display`. The middle segment is always the declared `group`.

When `group` is absent, the addon falls back to title group `SDC` → segment `sdc`. That fallback applies only to retained existing stories that already lack `group` in the live index. Every new or rewritten component declares `group:` and therefore uses the group-derived segment above.

`refresh-components.story_ids` and every `validate` / capture story address for components written in this run use these derived ids. Retained fixture stories keep the exact id already present in the live index.

### File Set

Required artefacts per component, all kebab-case:

- `<name>.component.yml` — metadata + schema
- `<name>.twig` — markup, one file, all variants inline
- `<name>.<variant>.story.yml` — one file per variant. SDC itself does not require this, but designbook does: every component always ships at least `<name>.default.story.yml` so it has a Storybook entry and can be visually verified.

Co-located assets (auto-discovered — do **not** declare them in `.component.yml`):

- `<name>.css` — component-scoped styles (optional)
- `<name>.js` — the component's JavaScript. Co-located `<name>.js` is the **default, auto-discovered integration point for any component JS** — interaction, progressive enhancement, third-party widget wiring, whatever the component needs. Picked up by filename and active in Storybook — Drupal behaviors are attached after each render, both in the component's own story and in the designbook-generated scene and entity view-mode stories the component is placed into. The JS approach is not fixed: the `js-behavior` blueprint offers a `Drupal.behaviors` starting point, but a project may use another (Alpine, vanilla, …) — blueprints are overridable. Add it when the component needs scripting; omit when it doesn't.

`libraryDependencies` / `libraryOverrides` in `.component.yml` is only required when the component pulls in an **external** library (third-party widget like a slider, lightbox, chart) or extends another component's library. For plain co-located `<name>.css` / `<name>.js`, the SDC addon picks them up by filename — no YAML wiring.

### YAML Quoting

Always double quotes (`"`) in every YAML file. Single quotes break the SDC Storybook addon parser.

### Namespace Substitution

`DESIGNBOOK_COMPONENT_NAMESPACE` is a literal placeholder — replace with the resolved namespace value before writing the file.

## .component.yml

- `thirdPartySettings.sdcStorybook.disableBasicStory: true` mandatory on every component — disables auto-generated basic stories since explicit `.story.yml` files are always provided.
- `variants:` is the canonical source for variant definitions. Never declare `variant` under `props.properties` when `variants:` is already defined top-level.
- Empty `variants`, `props`, or `slots` are omitted entirely — never written as empty blocks.
- Same props + same slots, different markup → single component with variants.
- Different props or slots → separate components.
- Stories never live inside `.component.yml`.

## .twig

- **One root element** with `attributes.addClass`: `<div{{ attributes.addClass(['name']) }}>`. No fragments.
- **Filter the class array, not the `attributes` object.** A filter applied to the `addClass(...)` return value runs against the `Attribute` object and stringifies it to `[object map]`, emitting broken markup like `<header[object map]>` that breaks tag nesting. Filter the array *inside* the call.
  - ❌ `{{ attributes.addClass(['a', cond ? 'b'])|filter(c => c) }}` → `[object map]`
  - ✅ `{{ attributes.addClass(['a', cond ? 'b']|filter(c => c)) }}`
- **One `.twig` file per component**. Variants inline with `{% if variant == '…' %}` blocks. Never `<name>--<variant>.twig` — the SDC addon imports every `.twig` in the directory and partials collide.
- **Slot rendering conditional**: `{% if slot %}{{ slot }}{% endif %}`. No wrapper unless the surrounding markup requires it.
- **Layout components** (`container`, `section`, `grid`) wrap each slot in `{% block <slot> %}…{% endblock %}` for `{% embed %}` compatibility. Non-layout components do not.
- **No hardcoded colors** — use CSS custom properties from design tokens or utility classes derived from them.
- **CSS framework routing**: read `@designbook-css-$DESIGNBOOK_FRAMEWORK_CSS/SKILL.md` for class names. It is the single source of truth — do not invent class naming.
- **Slots over inline markup**: when markup contains other components or interactive elements (buttons, links, icons), use slots — never inline component markup that could be a slot.

## .story.yml

- **One file per variant**: `<name>.<variant>.story.yml`. Default story is `<name>.default.story.yml`. The name segment is mandatory — never `<name>.story.yml`.
- **Flat format** — top-level keys are `component`, `name`, `props`, `slots`. Select a declared variant through the story file's own selection channel (its filename/story identity), never by placing `variant` under `props`. See [variant-transport.md](../../../designbook/design/rules/variant-transport.md) for the full render-path matrix. No `stories:` wrapper.
- **One story per file** — never combine multiple stories using `---` YAML document separators.
- **Story node `type:`** ∈ `element`, `component`, `image`.
- **Placeholder images** use service URLs (`https://placehold.co/600x400`). Local file paths are not served by Storybook.
- **Component refs include provider prefix**: `<namespace>:<name>`. The provider maps to a Twig namespace configured in `.storybook/main.js` → `sdcStorybookOptions.namespaces`. Without it, the SDC addon cannot resolve the component path.
- **Visually distinct states** — every story file must show a meaningful visual difference. Stories that look identical (differ only in invisible props) are not allowed.

````

### ctx:region-properties-3 (rule, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/components/rules/region-properties.md)
```
---
trigger:
  steps: [write-component]
filter:
  frameworks.component: sdc
---

# Region Properties — SDC / Twig output

Apply captured-style derivations only when intake supplied `region_properties`; text-only changes use the saved criteria and preserved structure.

How to materialize `region_properties` into SDC Twig templates. See the
core `designbook:design:region-properties` rule for the integration-
independent constraints (no inline styles, tokens first, drop noise).

- Apply classes via `{{ attributes.addClass([...]) }}` on the root element.
  `attributes` is the only attribute interface in SDC.
- Slot content goes through `{% block <slot> %}{{ <slot> }}{% endblock %}`.
- If the matched root carries a vendor / framework custom-element tag
  (e.g. `app-site-header` from an Angular source), translate to the
  semantically correct HTML tag (`<header>`, `<footer>`, `<nav>`) on the
  generated component.

```

### ctx:reference-field-semantics (rule, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/components/rules/reference-field-semantics.md)
```
---
trigger:
  steps: [write-component]
filter:
  frameworks.component: sdc
---

# Reference Field Semantics

SDC templates MUST render Drupal field props according to the visual treatment observed in
the design reference, not according to the raw field name or storage value.

## Raw Values Are Not UI

Do not render raw field storage values when the reference shows a richer treatment:

- icon-ish values render as icon treatments, not visible text labels.
- link fields render as the observed link or CTA treatment, not debug text.
- auth/user action fields render only when the reference shows them in the captured state.
- HTML-like field strings are parsed or normalized into structured props before rendering;
  templates must not depend on stringifying raw markup.

## Interactive Treatment Wins

When multiple fields could become an action, choose the field whose label and placement match
the reference-visible interactive element. Do not render every link/button-ish field just
because it exists in the entity record.

Examples:

- A card with one visible filled CTA gets one rendered action, even if the entity also has
  anonymous/authenticated variants.
- A reference that shows a text link gets a text-link treatment, not a filled button.
- A reference that shows a filled CTA gets button-like markup, not an underlined body link.

## Story Data Contract

Default stories must use the same prop shapes that entity mappings produce:

- links are arrays of objects with `title`/`url` (or equivalent label/url keys).
- buttons/actions are objects with `title`/`url`.
- icon props carry the icon identifier only; the Twig template is responsible for rendering
  the visual icon treatment.

If the generated story shows raw icon names, placeholder `Link` labels, duplicate action
buttons, or auth-only actions that are absent from the reference state, the component is not
complete.

## Field-Rendered Content Maps to a Slot, Not a Scalar Prop

A Drupal field whose formatter output is markup/content — rich text, body, and single-value
`title` and `link`/CTA — maps to a **slot** (a `field_block` in its slot region), never to a
scalar prop. Rationale: a scalar prop can carry only an escaped string, so a field piped through
a prop loses its formatter markup (link wrappers, rich-text structure, cache metadata); a slot /
`field_block` renders the field through its formatter and preserves that output.

Reserve **props** for values that are not field-rendered content:

- non-field control values — a variant key, a sprite/icon id, a boolean toggle;
- attribute-only values — an image `src`/`alt`, or a link `url` fed into a nested component's
  attribute prop (the `url` is an attribute, not the rendered link markup).

This holds regardless of cardinality: a single-value `title` or `link` still renders through a
formatter, so it is a slot, not a prop.

## Field Cardinality Boundary

Drupal multi-value fields keep a field-level rendering boundary. If a component
receives a multi-value field, render it through a repeated field treatment,
field-level component, slot, or Twig loop that preserves the full item list.
Do not silently render only the first value as if it were a single scalar.

Single-value fields may expose inner values directly as component **props** only when the value
is a genuinely atomic, non-markup control or attribute value — one icon identifier, one boolean
toggle, or one image `src`/`alt`. A single-value field whose formatter renders markup/content —
including one `title` or one `link`/CTA — still maps to a **slot** (`field_block`), not a scalar
prop: see *Field-Rendered Content Maps to a Slot, Not a Scalar Prop* above.

Entity reference fields follow the same rule. A multi-value reference slot must
render every resolved child entity in the field list. The parent component must
not reach through the reference and render child fields such as title, icon, or
link itself; the referenced bundle's component and mapping own that markup.
Every resolved reference is rendered with the referenced bundle's own view mode;
the parent component only provides the slot where that rendered output appears.

```

### ctx:layout-constraints (rule, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/components/rules/layout-constraints.md)
```
---
trigger:
  domain: components.layout
filter:
  backend: drupal
---

# Layout Constraints

## Grid exclusivity

Never create domain-specific layout components (e.g., `article-grid`, `product-grid`). Always use the generic `grid` component for any columnar arrangement.

## Container exclusivity

No other component may apply its own `max-width` or horizontal browser-edge padding. Always delegate width control to `container` (or `section`, which wraps `container` internally).

```

### ctx:js-behavior (rule, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/components/rules/js-behavior.md)
````
---
trigger:
  domain: components
filter:
  backend: drupal
---

# Component JS — a Built Drupal Behavior

When a component needs scripting (a toggle, a slider, any interaction), the JS is
a Drupal behavior that the build step compiles and the Storybook SDC addon
auto-loads. Do not hand-write the final compiled `<name>.js` directly.

## Source file naming

Name the JS source with the project's dedicated source-file convention (e.g.
`<name>.src.js`), distinct from the compiled output filename. A build tool's
entry glob typically only picks up the source-suffixed file — a plain
`<name>.js` dropped straight into the component directory is neither built nor
loaded by the pipeline, and silently does nothing. This is a common "the JS is
missing" cause: verify the source file uses the project's actual source-file
convention, not the compiled filename.

## Interaction wiring for entity/record-driven stories

An interaction that must also work in **entity/record-driven stories** (stories
generated from a mapping + sample data, not from a component's own story file)
needs to survive the addon's asset-loading model for that story type:

- The addon typically loads a **component-driven** story's own assets, and the
  assets of any child explicitly referenced as a component node in its slots —
  but an entity/record-driven story renders children through the mapping as
  render nodes, not as explicit component-node slot references, and a nested
  child's JS may not be loaded there at all.
- Verify empirically whether `Drupal.attachBehaviors` actually runs for the
  story type in question in the addon version this project uses. If it does not,
  a `Drupal.behaviors` registration alone never fires there.

When either gap is confirmed in the current addon version, the defensive
pattern is a **load-time, document-delegated listener guarded by a global flag**,
installed alongside the `Drupal.behaviors` registration (not instead of it):

```js
(function (Drupal) {
  "use strict";
  function bind() {
    if (window.__myBehaviorBound) return;   // global guard → one listener
    window.__myBehaviorBound = true;
    document.addEventListener("click", function (event) {
      const trigger = event.target.closest("[data-my-behavior-trigger]");
      if (!trigger) return;
      /* … toggle state … */
    });
  }
  bind();                                       // runs immediately, covers gaps above
  if (Drupal && Drupal.behaviors) {
    Drupal.behaviors.myBehavior = { attach: bind };  // production + re-attach
  }
})(typeof Drupal !== "undefined" ? Drupal : undefined);
```

If a **child-only** interaction needs to work in an entity/record-driven story
that doesn't load the child's own JS, place the same behavior in the
**parent/top-level** component's source file too (the global guard de-dupes when
both copies load), so the interaction works in the entity story, the parent's own
component story, and the child's standalone story alike.

## Build and serve

- The build step compiles the source file into the component's served/co-located
  JS asset (the filename the addon auto-discovers). If the compiled output is
  gitignored, commit the source file only.
- The Storybook SDC addon imports a storied component's own assets and the
  assets of any nested component explicitly referenced as a component node in the
  story's slots/props.

## Checks

| ID | Severity | What to verify | Where |
|---|---|---|---|
| JS-01 | error | Component JS lives in the project's dedicated source-file convention (build-compiled), never a hand-written compiled-filename JS file | component dir |
| JS-02 | warning | An interaction needed in entity/record-driven stories has been verified against the addon's actual asset-loading and `attachBehaviors` behavior for that story type, with a load-time delegated fallback added if either gap is confirmed | src.js |
| JS-03 | warning | A child-only interaction needed in an entity/record-driven story also lives in the parent/top-level component's source file (guarded so it de-dupes) | src.js |
| JS-04 | warning | The compiled JS output is gitignored when the project's convention gitignores build output; only the source file is committed | .gitignore |

````

### ctx:static-assets (blueprint, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/design/blueprints/static-assets.md)
````
---
type: blueprint
name: static-assets
trigger:
  steps: [write-scene, write-component, design-shell:intake, design-screen:intake]
---

# Blueprint: Static Assets

Describes how static assets (logos, icons, SVGs, favicons) from the design reference are downloaded and referenced in components and scenes.

## Storage Location

Place assets in the Storybook `public/` directory. Vite's default `publicDir`
serves that folder at the root path in both `storybook dev` and
`build-storybook`. Use `staticDirs` only for extra directories outside `public/`;
listing `public/` there duplicates Vite's copy.

```
public/
  logo.svg
  logo-secondary.png
  favicon.ico
```

These are then available at `/logo.svg`, `/logo-secondary.png`, etc.

## When to Download

During **intake**, identify required visual assets from the supplied reference or text request and declare exact download outputs as prerequisites of scene/component writes. Execution downloads only those selected assets. Existing sufficient assets remain unchanged.

Assets to download:
- Brand logos (site logo, partner logos, institutional marks)
- SVG icons used in navigation or UI elements (see Icons section below)
- Static images that are part of the shell (not content images)

Assets to skip:
- Content images (use placeholder service or `src` field in data.yml)
- Icons from icon fonts (FontAwesome, Material Icons, etc.)
- CSS-only decorations (gradients, borders, box-shadows)

## Icons

SVG icons require special handling — projects often use build plugins (SVG sprites, icon loaders) that expect icons in a specific directory.

**Before placing icon SVGs**, scan the project's build config to determine the icon pipeline:

1. Read `vite.config.*` or `webpack.config.*` for SVG-related plugins (e.g. `vite-plugin-svg-sprite`, `svg-sprite-loader`, `vite-svg-loader`, `svgr`)
2. If a plugin is found, determine its source directory (e.g. `src/icons/`, `assets/icons/`) and place icons there
3. If no SVG plugin is configured, fall back to `public/` like other static assets

```bash
# Example: vite-plugin-svg-sprite configured with src/icons/
curl -sL "<url>" -o "src/icons/<icon-name>.svg"

# No SVG plugin found — use public/
curl -sL "<url>" -o "public/<icon-name>.svg"
```

## How to Download

Use Playwright to extract asset URLs from the reference site, then download via `curl`:

```bash
# Extract image src from a specific element
npx playwright-cli eval '<selector>' 'el => el.src || el.querySelector("img")?.src'

# For inline SVGs, extract the markup directly
npx playwright-cli eval '<selector>' 'el => el.outerHTML'

# Download to public/
curl -sL -A "Mozilla/5.0" -e "<reference-page-url>" "<url>" -o "public/<filename>"
```

Many sites reject asset requests without a browser `User-Agent` and same-origin `Referer` (a bare `curl` gets `403`/`404`). Always pass `-A "Mozilla/5.0"` and `-e "<reference-page-url>"`; add cookies from the open Playwright session if the asset is gated.

For inline SVGs that are embedded directly in the page HTML, extract the SVG markup and write it to a `.svg` file rather than downloading.

## Referencing in Scenes

Assets in `public/` are served at the root path:

```yaml
slots:
  logo: '<img src="/logo.svg" alt="Site Logo" style="height:47px;width:auto;">'
```

## Referencing in Templates

How component templates reference static assets depends on the framework integration. The integration skill (e.g. `designbook-drupal`) may provide its own conventions for asset path resolution in templates.

````

### ctx:section (blueprint, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/components/blueprints/section.md)
````
---
type: component
name: section
priority: 10
trigger:
  domain: components.layout
  steps: [create-tokens]
extends:
  DesignTokens:
    properties:
      component:
        required: [section]
        properties:
          section:
            type: object
            required: [padding-y]
            properties:
              padding-y:
                type: object
                $extensions:
                  designbook:
                    renderer: spacing
filter:
  frameworks.component: sdc
---

# Blueprint: Section

A page-builder adapter that combines container + grid with fixed named column slots. Delegates internally to the `container` component.

**Use for:** Layout Builder, Layout Paragraphs, or any page builder that requires fixed, named column slots.

> For manual template usage, prefer composing `container` and `grid` directly.

## Structure

- Delegates to [`container`](container.md) for max-width, padding, background, and theme
- Uses [`grid`](grid.md) internally to arrange columns

## Props
- max_width: enum [sm, md, lg, xl, full] — passed to container
- padding_top: enum [auto, none, sm, md, lg] (default: "auto") — passed to container
- padding_bottom: enum [auto, none, sm, md, lg] (default: "auto") — passed to container
- display_header: boolean (default: true) — passed to container
- theme: string (optional) — passed to container
- columns: enum [1..8] (default: 1) — passed to grid
- gap: enum [none, sm, md, lg] (default: "md") — passed to grid

## Slots
- header, background — passed to container
- column_1..column_8 — named column slots rendered as grid items

## Twig Slot Pattern

All slots MUST be wrapped in `{% block %}` tags for `{% embed %}` compatibility:

```twig
{% block content %}
  {% if content %}{{ content }}{% endif %}
{% endblock %}
```

````

### ctx:pager (blueprint, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/components/blueprints/pager.md)
```
---
type: component
name: pager
priority: 10
embeds: []
trigger:
  domain: components
filter:
  frameworks.component: sdc
---

# Blueprint: Pager

A pager component renders the page-link controls for a paginated result set — previous/next
navigation, an enumerated page-link list, and the current-page indicator. It is composed by its
own theme template (see `data-mapping/blueprints/pager.md`); it never reconstructs its links
from raw view output itself.

**Use for:** Any paginated result set's navigation controls — a view's default pager, a mini pager,
or an infinite-scroll "load more" control.

## Components

### pager

Root pager component. Renders the previous/next controls and, for a standard pager, the enumerated
page-link list with the current page indicated.

#### Props
- variant: enum [standard, mini, infinite-scroll] — which pager configuration this instance renders
- current: number — the current page index
- heading_id: string — id for the pager's accessible heading/label

#### Slots
- previous — previous-page link (present unless on the first page)
- next — next-page link (present unless on the last page)
- pages — enumerated page-link items (standard variant only; omitted for mini/infinite-scroll)
- load_more — the load-more control (infinite-scroll variant only)

#### Composition
- `variant: standard` renders `pages` alongside `previous`/`next`
- `variant: mini` renders only `previous`/`next`; `pages` stays empty
- `variant: infinite-scroll` renders `load_more` instead of `pages`; `previous`/`next` are unused
- A slot with no incoming link (e.g. `previous` on the first page) renders nothing — the component
  never fabricates a disabled placeholder link
- No prop carries a total item/page count — the component renders only from the page-link items and
  current indicator it is given; it never displays a "page X of Y" string unless that data is
  explicitly passed in

---

### pager_item

A single page-link entry inside the `pages` slot.

#### Props
- href: string — the target URL for this page
- label: string — the visible page number or label (e.g. "1", "…")
- is_current: boolean — whether this item is the current page

#### Composition
- The current item (`is_current: true`) renders without a link, or with an active/current state
- An ellipsis entry carries no `href` — it renders as a static label between page-link groups

## Twig Slot Pattern

All slots MUST be wrapped in `{% block %}` tags — see the `SdcTemplate` schema in
`components/schemas.yml` for the full constraint and examples.

```

### ctx:page (blueprint, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/components/blueprints/page.md)
```
---
type: component
name: page
priority: 10
trigger:
  domain: components.shell
filter:
  frameworks.component: sdc
---

# Blueprint: Page

Top-level page wrapper that composes header, content, and footer regions.

**Use for:** The outermost page shell that arranges the three main regions vertically.

## Slots
- header — site header region (required)
- content — main content area (required)
- footer — site footer region (required)

```

### ctx:navigation-2 (blueprint, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/components/blueprints/navigation.md)
````
---
type: component
name: navigation
priority: 10
trigger:
  domain: components
filter:
  frameworks.component: sdc
---

# Blueprint: Navigation

Renders a Drupal menu tree. Supports variants for different placement contexts.

**Use for:** Primary site navigation in the header, footer link groups, or any Drupal menu tree.

## Props
- variant: enum [main, footer] (default: "main")
- items: array of Drupal `MenuLinkTreeElement` items

### Drupal Menu Item Structure

Each item in the `items` array:

```yaml
- title: string        # link text
  url: string          # href value (Drupal Url::toString())
  in_active_trail: boolean  # true if this item or a child is the current page
  below: []            # nested child items (same structure, recursive)
```

> **Naming rules:**
> - Use `items` (not `links`, `menu_items`, or `nav_items`) — matches Drupal's `menu.html.twig`
> - Use `in_active_trail` (not `active`) — Drupal distinguishes between active page and ancestor trail
> - Use `below` for nested children (not `children` or `submenu`)

## Structure

- Uses a recursive Twig macro for nested `below` items
- Shell stories typically use a flat list (1 level)

## Collapsible / mobile variant

When the reference collapses the navigation behind a trigger at smaller viewports,
the markup must ship the toggleable panel — not just the trigger button. The trigger
carries `aria-controls` (the panel id), `aria-expanded`, and a `data-behavior` hook;
the panel carries the id and starts `hidden`. Which viewport shows the trigger vs. the
inline list is a CSS-utility concern; the open/closed toggle is component behavior, so
the variant ships a co-located `<name>.js`. Provide a story showing the opened panel so
the expanded state is visible and verifiable, not only the collapsed default.

````

### ctx:logo (blueprint, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/components/blueprints/logo.md)
```
---
type: component
name: logo
priority: 10
trigger:
  domain: components
filter:
  frameworks.component: sdc
---

# Blueprint: Logo

Brand mark or wordmark used in header, footer, or authentication contexts.

**Use for:** Any instance where the site's visual identity appears as a clickable or static mark. Never hardcode the image path or alt text in this blueprint — those are per-design content.

## Variants

- `full` — wordmark plus symbol (default for header)
- `mark-only` — symbol without text (compact contexts)
- `inverse` — light-on-dark variant for dark backgrounds

## Props

- `variant` — string, enum above
- `href` — string, optional (default `/` when the logo is clickable)
- `alt` — string, required when `media` slot is empty

## Slots

- `media` — `image` or `element` node providing the actual mark. No default image.

```

### ctx:link (blueprint, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/components/blueprints/link.md)
```
---
type: component
name: link
priority: 10
trigger:
  domain: components
filter:
  frameworks.component: sdc
---

# Blueprint: Link

Inline text anchor. Distinct from `button` — links navigate; buttons trigger actions.

**Use for:** Footer legal rows, inline body-text links, external references. Never for primary CTAs — use `button.md` with `href:` instead.

## Variants

- `default` — inherits colour, underlined on hover
- `subtle` — neutral colour (for secondary navigation)
- `external` — renders an external-link icon after the label

## Props

- `label` — string, required
- `url` — string, required
- `variant` — string, enum above

## Slots

- `icon` — optional trailing icon (ignored when `variant: external`)

```

### ctx:js-behavior-2 (blueprint, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/components/blueprints/js-behavior.md)
````
---
type: pattern
name: js-behavior
trigger:
  domain: components
filter:
  backend: drupal
---

# Blueprint: Component JS Behavior

The **default** starting point for the JavaScript of a component that has interaction
(a `behavior` on its `interactive[]` entry): a toggle/disclosure/overlay/menu that
opens, closes, or activates a target. This is one approach — `<name>.js` holds any
component JS, and a project may script it differently (Alpine, vanilla, a web
component); as a blueprint this is overridable. The Drupal route is the default
because it runs unchanged in Drupal and Storybook — the SDC Storybook addon ships the
Drupal JS runtime and auto-discovers `<name>.js`, and `Drupal.attachBehaviors` runs
after each render — both in the component's own story and in the designbook-generated
scene and entity view-mode stories the component is placed into — so a `Drupal.behaviors`
toggle stays live wherever the component appears, without extra wiring.

## Pattern

Attach with `Drupal.behaviors` + `once()` so re-attaches (and Storybook re-renders)
don't double-bind. Drive an accessible attribute, not a CSS class, as the source of
truth for the open state, and reflect it on the controlled target:

```js
(function (Drupal, once) {
  Drupal.behaviors.<name> = {
    attach(context) {
      once('<name>', '[data-behavior="<name>"]', context).forEach((trigger) => {
        const target = document.getElementById(trigger.getAttribute('aria-controls'));
        trigger.addEventListener('click', () => {
          const open = trigger.getAttribute('aria-expanded') === 'true';
          trigger.setAttribute('aria-expanded', String(!open));
          if (target) target.hidden = open;
        });
      });
    },
  };
})(Drupal, once);
```

The markup side: the trigger carries `aria-controls="<target-id>"`, `aria-expanded`
(initial `"false"`), and a stable `data-behavior` hook; the target carries the id and
starts `hidden`. Responsive visibility (which breakpoint shows the trigger vs. the
inline element) stays in CSS utilities — only the open/closed toggle is JS.

## Native alternative

For a plain show/hide of static content with no overlay or focus semantics (e.g. a
footer column that collapses on small viewports), `<details>/<summary>` is a
no-JS option. Anything with an overlay, focus trap, or off-canvas surface uses the
JS pattern above.

````

### ctx:icon (blueprint, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/components/blueprints/icon.md)
```
---
type: component
name: icon
priority: 10
trigger:
  domain: components
filter:
  frameworks.component: sdc
---

# Blueprint: Icon

Non-text symbol — social glyphs, search affordances, toggle indicators.

**Use for:** Purely decorative or semantically labelled symbols that are not interactive on their own. Icons inside buttons go into the button's `icon` slot, not as a standalone component.

## Props

- `name` — string, required (e.g. `search`, `menu`, `chevron-right`, `instagram`)
- `size` — enum `[sm, md, lg]`, optional (default `md`)
- `label` — string, optional (used as `aria-label` when the icon is decorative-but-meaningful)

## Slots

None.

```

### ctx:header (blueprint, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/components/blueprints/header.md)
```
---
type: component
name: header
priority: 10
trigger:
  domain: components.shell
filter:
  frameworks.component: sdc
---

# Blueprint: Header

Site header that composes logo, navigation, and optional actions.

**Use for:** The primary site header region.

## Structure

- Wraps its content in a [`container`](container.md) component for consistent edge spacing and max-width
- Contains a [`navigation`](navigation.md) component (variant: main) as a required slot

## Props
- sticky: boolean (default: false)

## Slots
- logo — site logo / brand mark (recommended)
- navigation — navigation component (recommended — see `navigation.md` rule for enforcement)
- Additional slots as determined by the design reference

## Layout

Headers vary per design: a single bar, stacked rows (brand strip + navigation), or more.
Derive the row/region count, heights, padding, and stacking from the design reference
(extract.json landmarks) — do not assume a fixed shape. Preserve every visually distinct
landmark region as its own stacked element rather than collapsing them into one row.

```

### ctx:grid (blueprint, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/components/blueprints/grid.md)
````
---
type: component
name: grid
priority: 10
trigger:
  domain: components.layout
  steps: [create-tokens]
extends:
  DesignTokens:
    properties:
      component:
        required: [grid]
        properties:
          grid:
            type: object
            required: [gap]
            properties:
              gap:
                type: object
                $extensions:
                  designbook:
                    renderer: gap
filter:
  frameworks.component: sdc
---

# Blueprint: Grid

A responsive grid that arranges items into columns with breakpoint-aware presets.

**Use for:** Card grids, teaser lists, multi-column content — any columnar arrangement.

## Props
- columns: enum [1, 2, 3, 4] (default: 1)
- gap: enum [none, sm, md, lg] (default: "md")

## Slots
- items — grid cells
- content — free-form alternative (use either items or content)

## Twig Slot Pattern

All slots MUST be wrapped in `{% block %}` tags for `{% embed %}` compatibility:

```twig
{% block content %}
  {% if content %}{{ content }}{% endif %}
{% endblock %}
```

## Responsive Column Presets

| `columns` | Mobile | Tablet (md) | Desktop (lg) |
|-----------|--------|-------------|---------------|
| `1` | 1 col | 1 col | 1 col |
| `2` | 1 col | 2 cols | 2 cols |
| `3` | 1 col | 2 cols | 3 cols |
| `4` | 1 col | 2 cols | 4 cols |

## Token Integration

Gap values should come from design tokens (`--grid-gap-sm`, `--grid-gap-md`, `--grid-gap-lg`) — see `layout-constraints.md` rule for enforcement details.

````

### ctx:form (blueprint, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/components/blueprints/form.md)
```
---
type: component
name: form
priority: 10
embeds: []
trigger:
  domain: components
filter:
  frameworks.component: sdc
---

# Blueprint: Form

A complete form component system consisting of a universal wrapper (form_element), label, and input types. The form_element wrapper provides consistent structure for label, description, error display, and the actual input element. Inputs themselves are lean and render only their HTML element.

**Use for:** Any Drupal form rendering — contact forms, login, registration, settings, search, filters.

## Composition Pattern

Two markup patterns determine wrapper structure:

- **Text-like** (input, select, textarea): form_element with `label_display: before`
- **Check-like** (checkbox, radio): form_element with `label_display: after`
- **Groups** (checkboxes, radios): collect multiple check-like elements

## Components

### form_element

Universal wrapper around label and form input. Provides consistent structure for label, description, prefix/suffix, and error display.

**Use for:** Every single form field — wraps the respective input type.

#### Props
- type: string — Drupal form element type (textfield, email, checkbox, select, etc.)
- label_display: enum [before, after, invisible] (default: "before")
- description_display: enum [before, after, invisible] (default: "after")
- description: object { content: string, attributes: object }

#### Slots
- label — label component
- prefix — content before the input
- suffix — content after the input
- errors — error message
- children — the actual input

#### Composition
- Type determines CSS pattern: text-like → form-input wrapper, check-like → form-check wrapper
- label_display controls order: before/invisible → label before children, after → label after children
- Error display after the input with alert role
- Description position controlled via description_display

---

### label

Form label component used inside form_element's label slot.

**Use for:** Label rendering for all form elements.

#### Props
- title_display: enum [before, after, invisible, hidden] (default: "before")

#### Slots
- title — the label text

---

### input

Lean input for text-based entries. Type is controlled via the HTML type attribute.

**Use for:** textfield, email, password, number, tel, url, search, date, file, color, range

#### Props
- pattern: string — HTML pattern attribute for validation (regex)

#### Slots
- children — optional additional elements

#### Composition
- Always embedded in form_element as children slot
- Input type (email, tel, etc.) is controlled via HTML attributes, not component props

---

### select

Dropdown selection.

#### Props
- options: array — array of option objects { value, label, selected }

#### Slots
- option_elements — custom HTML options (overrides options prop)
- children — fallback for raw HTML

#### Composition
- Embedded in form_element as children slot
- form_element.type = "select"

---

### textarea

Multi-line text field.

#### Props
- value: string (default: "")

#### Slots
- children — raw HTML (overrides value prop)

#### Composition
- Embedded in form_element as children slot

---

### checkbox

Single checkbox. Renders only the input element.

#### Props
- (no own props — state via HTML attributes: checked, disabled, value)

#### Slots
- children — optional additional elements

#### Composition
- Embedded in form_element as children slot
- form_element.type = "checkbox", label_display = "after"

---

### radio

Single radio button. Renders only the input element.

#### Props
- (no own props — state via HTML attributes: checked, disabled, value, name)

#### Slots
- children — optional additional elements

#### Composition
- Embedded in form_element as children slot
- form_element.type = "radio", label_display = "after"

---

### checkboxes

Group container for multiple checkboxes.

#### Slots
- children — array of checkbox components (each wrapped in its own form_element)

#### Composition
- Embedded in form_element as children slot
- form_element.type = "checkboxes"
- Each child is a form_element with checkbox as children

---

### radios

Group container for multiple radio buttons.

#### Slots
- children — array of radio components (each wrapped in its own form_element)

#### Composition
- Embedded in form_element as children slot
- form_element.type = "radios"
- All radios share the same name attribute value

---

### submit

Submit button for forms.

#### Props
- (value and state via HTML attributes: value, disabled)

#### Composition
- Stands alone, not wrapped in form_element

## Twig Slot Pattern

All slots MUST be wrapped in `{% block %}` tags — see the `SdcTemplate` schema in `components/schemas.yml` for the full constraint and examples.

## Covered Drupal Form Element Types

| Drupal type | Blueprint component | Notes |
|---|---|---|
| textfield, email, password, number, tel, url, search | input | type via HTML attribute |
| date, file, color, range | input | type via HTML attribute |
| select | select | own component for options array |
| textarea | textarea | own component |
| checkbox | checkbox + form_element | label_display: after |
| radio | radio + form_element | label_display: after |
| checkboxes | checkboxes + form_element | groups checkbox instances |
| radios | radios + form_element | groups radio instances |
| submit | submit | without form_element wrapper |

> Specialized admin types (machine_name, password_confirm, path_element, vertical_tabs, item) are not covered — these require project-specific solutions.

```

### ctx:footer (blueprint, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/components/blueprints/footer.md)
```
---
type: component
name: footer
priority: 10
trigger:
  domain: components.shell
filter:
  frameworks.component: sdc
---

# Blueprint: Footer

Site footer that composes brand area, navigation, and copyright.

**Use for:** The page footer region.

## Structure

- Wraps its content in a `container` component for consistent edge spacing and max-width
- Contains a `navigation` component (variant: footer) as a required slot

## Props
- copyright: string (optional)

## Slots
- navigation — footer navigation component (required)
- Additional slots as determined by the design reference

## Multi-Section Structure

Footers often consist of multiple distinct visual sections, each with its own background color. Each section wraps its content in a `container` embed to maintain consistent edge spacing. The outer section `<div>` carries its own background color and optional border.

The number of sections, their background colors, slots, and content are determined by the design reference — not prescribed here.

```

### ctx:container (blueprint, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/components/blueprints/container.md)
```
---
type: component
name: container
priority: 10
trigger:
  domain: components
  steps: [create-tokens]
extends:
  DesignTokens:
    required: [component]
    properties:
      component:
        required: [container]
        properties:
          container:
            type: object
            required: [max-width]
            properties:
              max-width:
                type: object
                $extensions:
                  designbook:
                    renderer: container
filter:
  frameworks.component: sdc
---

# Blueprint: Container

A universal structural wrapper that constrains content width, provides horizontal browser-edge padding, and optionally renders a header, background layer, and theme.

**Use for:** Page sections, header/footer wrappers, hero areas, modals — anywhere you need max-width.

## Props
- max_width: enum [sm, md, lg, xl, full] (default: "md")
- padding_top: enum [auto, none, sm, md, lg] (default: "auto")
- padding_bottom: enum [auto, none, sm, md, lg] (default: "auto")
- display_header: boolean (default: true)
- theme: string (optional)

## Slots
- header — optional header content
- background — decorative background layer
- content (required)

## Token Integration

Container max-width values should come from design tokens (`--container-sm`, `--container-md`, etc.).

When the design reference uses a wider wrapper than the default token set provides, add a new size tier (e.g. `2xl`) to both the token file and the container's `max_width` enum.


```

### ctx:component-template (blueprint, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/components/blueprints/component-template.md)
```
---
type: blueprint
name: component-template
trigger:
  steps: [write-component]
  paths: ['$DESIGNBOOK_HOME/components/**/*.twig']
filter:
  frameworks.component: sdc
---

# Component Template

For new structure, use `component.design_hint.markup` as the starting Twig sketch when supplied, and the component-family blueprint otherwise. Translate its props and slots into the SDC schema; map `atoms_used` to component includes and library dependencies. Generate a default story exercising the declared slots and prop defaults. Use the configured component namespace for references.

Render child entities through the parent's slots, leaving their field rendering to their own mappings.

```

### ctx:button (blueprint, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/components/blueprints/button.md)
```
---
type: component
name: button
priority: 10
trigger:
  domain: components
filter:
  frameworks.component: sdc
---

# Blueprint: Button

Atomic interactive control for primary and secondary actions.

**Use for:** Any clickable or tappable call-to-action that performs an action or navigates to a distinct destination. Never for inline text links — use `link.md` for those.

## Variants

Declare a `variant` enum that is shared across every button on the design; never encode per-design defaults in the blueprint:

- `primary` — dominant visual weight, brand colour background
- `outline` — border-only, transparent background
- `ghost` — no border, no background, inherits colour
- `default` — neutral weight, used when variant is omitted

## Props

- `label` — string, required
- `variant` — string, enum above
- `size` — enum `[sm, md, lg]`, optional (default unset; theme decides)
- `disabled` — boolean, optional
- `href` — string, optional (renders `<a>` when present; otherwise `<button>`)

## Slots

- `icon` — optional leading icon (render before the label)

```

### ctx:theme-2 (rule, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/skills/data-model/rules/theme.md)
```
---
trigger:
  domain: [data-model]
---

# Rule: Theme Builder vs Declarative Builder

A view mode or form mode's `builder` selects how the entity is presented. Every builder is one of
two kinds, and which kind a mode needs is **decidable** — never a per-case judgement:

- A **declarative builder** renders the mode through display **config** the backend interprets:
  the presentation is expressed as data — component bindings, props, slots — that a declarative
  display layer resolves. This is the normal case.
- The **theme builder** (`builder: theme`) renders the mode through generated
  **backend-native presentation markup** (a theme template) for a presentation the config layer
  cannot express. It stands **beside** the declarative builders — a peer kind, not a replacement.

## The decision (deterministic)

For each view mode / form mode, ask one question: **can this mode's presentation be expressed as
declarative display config?**

- **Yes → a declarative builder** (config only). The mode carries a declarative builder value
  and generates no theme template.
- **No — the presentation binds only through backend-native markup → `builder: theme`.** A
  theme template is generated for the mode.

Which surfaces are declaratively bindable and which are markup-only is the concrete criterion of
the active backend integration — its rules name the bindable surfaces and the markup-only ones.
The two-kinds split and the one-question decision above hold regardless of backend, so for every
bundle and every mode the answer is determined, not guessed.

## Where the theme template is generated

The data model only **declares** `builder: theme`. The theme template artifact itself is
produced when the model is synced to the backend — the sync writes it alongside the mode's display
config — and its concrete form and location are the backend integration's concern. Declaring
`theme` is authoring-time; generating the markup is sync-time.

```

### ctx:scenes-constraints (rule, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/design/rules/scenes-constraints.md)
````
---
trigger:
  steps: [create-scene-file, write-scene, map-entity]
  paths: ['$DESIGNBOOK_DATA/**/*.scenes.yml']
---

# Scenes Critical Constraints

Intake fixes the component identities used by scene and mapping outputs (`namespace` + `group` + `component` + `variant`) and the CSF story ids **derived** from them. If this run writes components, the saved graph includes `refresh-components` after those writes and before dependent scene or mapping work. Every dependent task consumes that predecessor’s refreshed `index` result through an explicit input. A refresh supplies artifact data for those declared (derived) IDs only; newly discovered scope blocks the run. Every prerequisite is an explicit task, never a runtime preflight added by this rule.

> Full `*.scenes.yml` format and `SceneNode` types: see [scenes/schemas.yml](../../scenes/schemas.yml).

> ⛔ **`component:` values MUST always use `provider:component` format.**
> Resolve the provider from the saved configuration before submission.
> Use the concrete literal (e.g. `test_integration_drupal:header`), never just
> `header` or an environment placeholder. `done` does not substitute variables.

```yaml
# ✅ Correct — provider prefix on every component, including nested slots
- component: "$DESIGNBOOK_COMPONENT_NAMESPACE:card"
  slots:
    media:
      - component: "$DESIGNBOOK_COMPONENT_NAMESPACE:image"
        props:
          src: https://placehold.co/400x300

# ❌ Wrong — missing provider prefix
- component: card
  slots:
    media:
      - component: image
```

> ⛔ **No `type: element` in scenes.** Use plain strings/markup for text content. `type: element` is only valid in `*.story.yml` files.

Slots accept three value types:
1. **Component references** — objects with a `component` property
2. **Plain strings / markup** — rendered as raw HTML/text content, **only as the direct scalar slot value**. ⛔ A string placed as an *array element* is passed to the component renderer (which expects a component node) and silently becomes `null` — the text just disappears. Put text in a scalar slot value, or wrap it in a component/element node when it must sit in an array alongside components.
3. **`$content` / `$variable`** — special placeholder variables

```yaml
# ✅ Correct — plain string in slot
- component: "$DESIGNBOOK_COMPONENT_NAMESPACE:heading"
  slots:
    text: "Welcome to the Blog"

# ❌ Wrong — string as an ARRAY element silently renders as null
- component: "$DESIGNBOOK_COMPONENT_NAMESPACE:header"
  slots:
    logo:
      - "Designbook"        # disappears — array items go through the component renderer

# ✅ Correct — text as a scalar slot value, components in the array
- component: "$DESIGNBOOK_COMPONENT_NAMESPACE:nav"
  slots:
    brand: "Home"           # scalar string renders
    items:
      - component: "$DESIGNBOOK_COMPONENT_NAMESPACE:link"
        props:
          href: "/about"

# ❌ Wrong — type: element is story-only
- component: "$DESIGNBOOK_COMPONENT_NAMESPACE:heading"
  slots:
    text:
      - type: element
        tag: span
        value: "Welcome to the Blog"
```

> ⛔ **Rendered content belongs in slots — never props.** Markup strings, component
> reference nodes, and entity reference nodes (`{ entity, view_mode, record }`) MUST be
> slot values. `props` carry scalar data only (strings, numbers, booleans, plain data
> objects/arrays) — never markup, never component/entity nodes. The renderer resolves
> component and entity references only inside `slots` (and at the top level of a scene /
> mapping); a reference placed in `props` is passed through verbatim and never resolved,
> so the component receives `{ entity, … }` objects instead of rendered content and
> renders empty. This applies identically to `*.scenes.yml` and to `map-entity` `.jsonata`
> output — a mapping output is a scene node tree.

```yaml
# ✅ Correct — entity ref in a slot → resolved into the parent's rendered output
- component: "$DESIGNBOOK_COMPONENT_NAMESPACE:signage"
  props: { overlapping: true }
  slots:
    items:
      - { entity: "paragraph.signage_item", view_mode: "full", record: 0 }

# ❌ Wrong — entity ref in a prop → never resolved, renders empty
- component: "$DESIGNBOOK_COMPONENT_NAMESPACE:signage"
  props:
    items:
      - { entity: "paragraph.signage_item", view_mode: "full", record: 0 }
```

> ⛔ **Select a component variant via `props.variant` only.** The renderer passes
> only a node's `props` to the component — a top-level `variant:` key on a scene/story
> node is silently ignored and the component renders its default. Put the variant id
> under `props`.

```yaml
# ✅ Correct — variant chosen via props
- component: "$DESIGNBOOK_COMPONENT_NAMESPACE:button"
  props:
    variant: primary

# ❌ Wrong — top-level variant is ignored, renders default
- component: "$DESIGNBOOK_COMPONENT_NAMESPACE:button"
  variant: primary
```

> ⛔ **Shell scenes: inline all slots.** Header and footer MUST inline ALL sub-component slots — never use `story: default` alone.

## Slot HTML: Inline Styles Only

> ⛔ **Slot HTML in scene files MUST use inline `style=""` attributes — never CSS framework utility classes.**

Scene YAML files are not included in CSS build tool source paths. Utility classes written in slot HTML will not be compiled and will have no effect at runtime.

```yaml
# ✅ Correct — inline styles always work
slots:
  logo: '<img src="/logo.png" alt="Logo" style="height:47px;width:auto;">'

# ❌ Wrong — utility classes are not compiled from scene YAML
slots:
  logo: '<img src="/logo.png" alt="Logo" class="h-12 w-auto">'
```

This applies to all markup strings in slot values. Props never carry markup (see the
rendered-content rule above). Component templates can use utility classes freely since
they are in configured source paths.


````

### ctx:scenes-constraints-2 (rule, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook-css-tailwind/rules/scenes-constraints.md)
```
---
trigger:
  steps: [create-scene-file, write-scene]
filter:
  frameworks.css: tailwind
---

# Tailwind Scene Constraints

## `@source` Coverage

Tailwind's JIT compiler only scans files listed in `@source` directives. Scene YAML files are never included in `@source` — the core `scenes-constraints` rule enforces inline `style=""` for this reason.

When adding new component directories, ensure they are covered by an `@source` directive in the CSS entry point (see `component-source` rule). Scene files do not need coverage.

```

### ctx:theme-surfaces (rule, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/data-model/rules/theme-surfaces.md)
```
---
trigger:
  domain: [data-model]
filter:
  backend: drupal
---

# Rule: Which Drupal Surfaces Are Theme Surfaces

This is the concrete criterion behind the backend-neutral theme builder decision: for a
Drupal project it names which surfaces bind declaratively (config) and which bind only through
theme methods (a theme template). The decision stays deterministic — never a per-mode
judgement.

## Declaratively bindable → a declarative builder (config)

A surface whose presentation can be expressed through **UI Patterns 2** display config is
declaratively bindable and uses a declarative builder — `entity-binding` for field-driven content.
Field-rendered content reaches its component through UI-Patterns slots (a `field_block` in its
slot region), attributes and control values through props. This is the normal case for a bundle's
read displays.

## Theme-methods-only → `builder: theme`

A surface whose presentation can be produced **only** by Drupal theme markup — not by UI-Patterns
display config — is a theme surface and uses `builder: theme`. The clearest case
is an **edit form** (a `form_mode` display reached over an edit route): Drupal renders forms through
the form builder and theme layer, not through UI-Patterns display config.

A mode that is a theme surface carries `builder: theme`; `sync-to` then generates its
theme template (the Twig *how* is the theme template blueprint) alongside the display
config that binds it.

## The view build-form matrix

A view is not a blanket theme surface — whether it has a view theme template at all, and
whether its pager and exposed filter are theme surfaces, depends on its `builder`: the same
backend-neutral value every surface's `builder` resolves against, sourced from
`entity_mapping.builders`.

| `builder` | View wrapper | Pager / exposed filter |
|---|---|---|
| A Display Builder form | No view theme template. The view binds directly through the Display Builder page config — a single config owner covers the wrapper, rows, pager, and exposed filter. | Expressed inside that same config owner, not as a separate theme surface. |
| Any other form | The view wrapper **is** a theme template (theme-methods-only, same as an edit form). | Rendered separately and passed into the wrapper as slots — still theme surfaces on their own binding. |

Resolving `builder` first is what decides the branch; a view is never assigned
`builder: theme` independent of that resolution.

## Field content stays in slots, unchanged

Choosing `theme` for a form/wrapper/pager/exposed-filter surface does not move field-rendered
content out of slots: the field→slot mapping for read displays is unchanged. A theme template
renders the theme-methods-only chrome around fields; the fields themselves still render through
their formatter into slots.

## Checks

| ID | Severity | What to verify | Where |
|---|---|---|---|
| PTS-01 | error | A view whose `builder` is a Display Builder form has no separate view theme template — its wrapper, rows, pager, and exposed filter all resolve through the single Display Builder config owner | body |
| PTS-02 | error | Exactly one container owns the space beneath the view entity — the Display Builder config owner in that branch, or the theme template wrapper in the other; never both, never a second wrapper around either | body |

```

### ctx:media-image-styles (rule, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/data-model/rules/media-image-styles.md)
````
---
trigger:
  domain: data-model
filter:
  backend: drupal
---

# Rule: Media View Modes Match Image Styles

In Drupal, media entity view modes typically correspond to image styles. When creating the data model, align media view mode names with image style bundle names.

## How to Apply

For each media bundle with image fields (e.g. `media.image`):
- Create a view mode for each image style that media will be displayed in
- Name the view mode the same as the image style bundle (e.g. view mode `ratio_16_9` uses image style `ratio_16_9`)

## Example

```yaml
content:
  media:
    image:
      view_modes:
        ratio_16_9:
          builder: entity-binding
        ratio_4_3:
          builder: entity-binding
        ratio_1_1:
          builder: entity-binding
      fields:
        field_media_image:
          type: image
          required: true

config:
  image_style:
    ratio_16_9:
      aspect_ratio: 16:9
    ratio_4_3:
      aspect_ratio: 4:3
    ratio_1_1:
      aspect_ratio: 1:1
```

## Rules

- Media view mode names SHOULD match the image style bundle they render with
- This convention allows entity mappings to connect media display with the correct aspect ratio
- Semantic image styles (e.g. `hero`) do NOT need a matching media view mode — they are applied at the scene level, not at the media entity level

````

### ctx:form-modes (rule, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/data-model/rules/form-modes.md)
```
---
trigger:
  domain: data-model
filter:
  backend: drupal
---

# Rule: Form Modes

A bundle's `form_modes` are the **editing** half of the bundle, symmetric to `view_modes` (the reading
half). Each form mode maps to a Drupal `core.entity_form_display.<et>.<bundle>.<form_mode>`, reached over
an edit route. `default` is the form mode every bundle always has.

## `label` required for non-default form modes

`label` is required on every **non-default** form mode. `sync-to` emits a
`core.entity_form_mode.<et>.<form_mode>` definition for each non-default mode, and that definition carries
the human-readable name from `label` — with no `label` there is nothing to name it. The `default` form
mode is built in and needs no `label`. This mirrors the same requirement on non-standard `view_modes`.

## Edit routes

Form displays render over an edit route, not as a placed block:

- `/node/add/{type}` and `/node/{node}/edit` — the node add/edit form
- `/user/{user}/edit` — the user edit form
- `/user/register` — the user `register` form mode
- `comment/reply/{entity_type}/{entity}/{field_name}` — the comment reply form

## Comment form

The comment form belongs here, not with placed blocks. A `comment` field in the host bundle's
`core.entity_view_display.*` renders the reply form through
`core.entity_form_display.comment.<bundle>.default`. Drupal core ships no comment-form block plugin, and
none is needed — model the comment form as a `form_modes` entry on the `comment` bundle.

## Not a goal — field selection and widgets

Scope is **which component renders the form**. The full `core.entity_form_display` field semantics — which
fields appear, in what order, and each field's widget configuration — are out of scope. Do not add a
`widgets:` or field-selection member to a form mode; a form mode carries only `builder`, `label`, and
`settings`, the same shape as a view mode.

## Multiple form modes are core reality

More than one form mode per bundle is normal, not an edge case. Drupal core ships
`core/modules/user/config/install/core.entity_form_mode.user.register.yml` (the `register` mode on the
`user` bundle) and `core/modules/media_library/config/install/core.entity_form_mode.media.media_library.yml`
as stock non-default form modes.

```

### ctx:field-type-constraints (rule, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/data-model/rules/field-type-constraints.md)
```
---
trigger:
  domain: data-model
filter:
  backend: drupal
---

# Rule: Drupal Field Type Constraints

`DataModel.content.*.*.fields.*.type` must be one of the nine types that the
`field-types` blueprint serializes to Drupal config. Any other value has no
`$fieldToStorage` / `$fieldToInstance` mapping and will cause the export stage
to fail.

## Merge engine limitation

The `constrains:` mechanism intersects enum values by navigating named
`properties` paths.  `DataModel.content` uses `additionalProperties` wildcards
at the entity-type and bundle levels, not named `properties` keys.  Because the
merge engine cannot recurse through `additionalProperties`, there is no
`properties`-only path to `content.*.*.fields.*.type`.  The enum constraint
therefore cannot be expressed in `constrains:` frontmatter and is enforced here
as guidance.  If the merge engine gains `additionalProperties`-aware descent in
a future release, migrate the constraint below into `constrains:` frontmatter
and remove this prose.

## Enforced field type enum

`fields.*.type` must be one of:

| Value | Drupal storage type | Module |
|---|---|---|
| `string` | `string` | `text` |
| `text` | `text_long` | `text` |
| `text_with_summary` | `text_with_summary` | `text` |
| `formatted_text` | `text_long` | `text` |
| `integer` | `integer` | `core` |
| `boolean` | `boolean` | `core` |
| `link` | `link` | `link` |
| `image` | `image` | `image` |
| `reference` | `entity_reference` | `core` |

Any other value is invalid for the Drupal backend and must be rejected.

## Per-type required settings

These requirements also cannot be expressed via `constrains:` (no `if/then/else`
conditional support in the merge engine).  They are hard constraints enforced
here as guidance:

- **`image`** — `settings.image_style` is **required**.  Without it the storage
  config omits the style and Drupal falls back to the `_original` style
  silently.
- **`reference`** — `settings.target_type` is **required**.  Without it the
  `entity_reference` storage record has no `target_type` and Drupal config
  import fails.

All other field types accept an empty or absent `settings` object.

## Fields used by mappings

Declare every field consumed by a view-mode mapping under the bundle's `fields`,
including Drupal base fields such as taxonomy `name` and `description`. Use the
entity-type blueprint's `base_fields` definitions for their types. The sealed
composition resolves fields from the model; blueprint defaults alone are not
part of that model.

```

### ctx:drupal-views (rule, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/data-model/rules/drupal-views.md)
```
---
trigger:
  domain: data-model
filter:
  backend: drupal
---

# Rule: Drupal Views Config Entities

`view` is a config entity type (defined in `entity-types/view.md`). Base fields and placement are defined there.

## Rules

- Set `view_modes.default.builder` to the view's build form, resolved by the view build-form matrix; the listed rows render through their row bundle's view mode, never through the view's template
- `rows` is generated at sample data time — do NOT set row values in the data model

```

### ctx:drupal-config (rule, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/data-model/rules/drupal-config.md)
```
---
trigger:
  domain: data-model
filter:
  backend: drupal
---

# Rule: Drupal Config Name Format

## config_name format

Every `config_name` value MUST match the pattern `^[a-z0-9_]+(\.[a-z0-9_]+)+$`
(dot-separated lowercase/digit/underscore segments). This mirrors the Drupal
config/sync filename convention (the `.yml` extension is excluded).

```

### ctx:block-decision (rule, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/data-model/rules/block-decision.md)
```
---
trigger:
  domain: [data-model]
filter:
  backend: drupal
---

# Rule: How a Scene Block Is Typed — and When It Cannot Be

## Which node this rule types

This rule types the **block** nodes of a page; it never decides which node is the main content.
Which nodes are blocks comes from the scene kind:

- A **screen scene** (built by `design-screen`) names exactly one route-bearing **main content**
  (an entity or a View); **every other node in the `content` slot is a block** (see the core
  screen-scene constraints). The main content is never a block.
- A **page-content scene** synced by `sync-to` (a Layout-Builder / `page_layout` page, where the
  page node is **implicit** — its display carries the blocks) is not gated by the screen-scene
  constraints, so no main-content node is designated. There **every** node in the `content` slot is
  a block placed into the page's sections.

Either way, once a node is a block, its type is read **from the data model** — never from a
per-node judgement and never from a family hint. The data model is the source; the scene points at
what it declares.

## The decision

For each block node, in this order (first match wins, so two runs never diverge):

- The data model carries a **`block_plugin` entry** for it → **`block_plugin`** (a plugin
  placement: a `views_block` — e.g. a View rendered as a block — an exposed-filter block, a
  user-login block, a placed content block, or any contrib/custom block plugin). This wins even
  when a `block_content` bundle also backs it: the bundle *defines* the content once, the
  `block_plugin` entry *places* it (see `block_plugin.md` — content blocks as plugins).
- Otherwise its bundle is a **`block_content` bundle** → **`block_content`** (a content block: a
  bundle with fields, editorially maintained).
- Otherwise it is a **component node** (`component:`) with no block backing → **no separate
  block**: an inline component in the page's layout/`page_layout` config.

**Matching a node to its entry.** A block node names what it renders (a `component:`, or an
`entity: <type>.<bundle>` / `entity: view.<id>` address); it maps to the **one** `block_plugin`
entry (or `block_content` bundle) that places/backs exactly that plugin, component, or view. If the
model offers **no** matching entry, or **more than one**, the block is undeterminable — reported,
not guessed (below). The match is by what the entry places, never by proximity or ordering, so two
runs agree.

## `suggests` stays a hint

The `component_by_family` suggestions in `block_plugin.md` are a discovery signal only. They never
decide the block type, and an explicit data-model declaration always wins. A family hint is not a
substitute for the declaration.

## An undeterminable block is reported, not guessed

An **entity** block node (`entity: <type>.<bundle>`) becomes a block only through the data model: a
`block_plugin` entry names it, or its bundle is a `block_content` bundle. If **neither** types it,
the block is undeterminable — the run **reports the node and stops for that unit** rather than
guessing (silently choosing a content vs. plugin block). The fix is to make the data model declare
how that entity becomes a block; the source, not the sync, decides. Guessing here would let two runs
over one scene produce different config.

```

### ctx:image_style (blueprint, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/skills/data-model/blueprints/image_style.md)
````
---
type: entity-type
name: image_style
priority: 5
trigger:
  domain: data-model
---

# Entity Type: image_style

```yaml
entity_type: image_style
section: config
bundle_properties:
  aspect_ratio:
    type: string
    format: "W:H"
    required: true
  breakpoints:
    type: object
    required: false
    description: >
      Named breakpoints with width and optional aspect_ratio override.
      Breakpoint names are arbitrary labels — not tied to CSS breakpoints.
    properties:
      width:
        type: integer
        required: true
      aspect_ratio:
        type: string
        format: "W:H"
        required: false
```

## Drupal Config Export Pattern

The concrete `.jsonata` is authored per config-name task against the prepare-fetched schema.
The pattern below describes the mapping intent for authoring that transform.

**Input:** `{ key, def: { aspect_ratio: "W:H", breakpoints?: { <name>: { width: <n>, aspect_ratio?: "W:H" } } } }`

**Output config-name units:**
- `image.style.<key>` — one image style entity; keys include `name`, `label` (both from `key`), module dependency `["image"]`, and an `effects` map
- Effect key: `"scale_and_crop_" + key` — used for both the map key and `uuid`; deterministic so repeated sync runs stay idempotent (Drupal uses config-name as primary key, not uuid)
- Effect `id`: `"image_scale_and_crop"`, `weight: 1`, `anchor: "center-center"`, `upscale: false`
- Effect `data.width` / `data.height`: parse `aspect_ratio` as `"W:H"` → multiply each component by 100 (e.g. `16:9` → width 1600, height 900)

All emitted units carry `langcode: "en"`, `status: true`, and a `dependencies` object.

## Naming Convention

**Ratio-based names** — when the aspect ratio is the same across all viewports. Use `ratio_` prefix followed by the ratio with underscores. The prefix avoids YAML parsing numeric-looking keys as integers:

```yaml
image_style:
  ratio_16_9:
    aspect_ratio: 16:9
  ratio_4_3:
    aspect_ratio: 4:3
  ratio_1_1:
    aspect_ratio: 1:1
```

**Semantic names** — when the ratio changes per viewport (responsive breakpoints). Name describes the usage context:

```yaml
image_style:
  hero:
    aspect_ratio: 21:9
    breakpoints:
      xl: { width: 1200 }
      md: { width: 768, aspect_ratio: 16:9 }
      sm: { width: 480, aspect_ratio: 4:3 }
  card:
    aspect_ratio: 4:3
    breakpoints:
      sm: { width: 480, aspect_ratio: 1:1 }
```

Use ratio-based names by default. Switch to semantic names only when breakpoints override the ratio.

## Rules

- `image_style` lives under `config:` in data-model.yml — NOT under `content:`
- Bundles do NOT use `fields` — properties (`aspect_ratio`, `breakpoints`) are direct bundle keys
- `aspect_ratio` is required on every bundle, format `W:H` (e.g. `16:9`, `4:3`, `1:1`)
- Breakpoint names are arbitrary labels; the `width` value determines the media query threshold
- Breakpoints without `aspect_ratio` inherit the bundle's default ratio

````

### ctx:view (blueprint, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/data-model/blueprints/view.md)
````
---
type: entity-type
name: view
priority: 10
trigger:
  domain: data-model
filter:
  backend: drupal
---

# Entity Type: view

```yaml
entity_type: view
section: config
base_fields:
  rows:
    type: view_rows
    required: true
  items_per_page:
    type: integer
    required: false
  header:
    type: text
    required: false
  footer:
    type: text
    required: false
  empty:
    type: text
    required: false
view_modes:
  required: true
```

## Drupal Config Export Pattern

The concrete `.jsonata` is authored per config-name task against the prepare-fetched schema.
The pattern below describes the mapping intent for authoring that transform.

**Input:** `{ key, def: { items_per_page?, view_modes?: [<string>] } }`

**Output config-name units:**
- `views.view.<key>` — a single Views config entity; keys include `id`, `label` (both from `key`), `base_table: "node_field_data"`, `base_field: "nid"`, module dependency `["views"]`, and a `display` map with a `"default"` display entry
- The default display's pager uses `items_per_page` from `def.items_per_page` (falls back to `10`); access type `"none"`, cache type `"tag"`

All emitted units carry `langcode: "en"`, `status: true`, and a `dependencies` object.

## Rules

- `rows` is generated at sample data time from context (entity_type, bundle, view_mode of the targeted content) — do NOT manually declare row values in the data model
- Every view bundle MUST declare at least one `view_modes` entry
- `view` lives under `config:` in data-model.yml — NOT under `content:`

````

### ctx:taxonomy_term (blueprint, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/data-model/blueprints/taxonomy_term.md)
````
---
type: entity-type
name: taxonomy_term
priority: 10
trigger:
  domain: data-model
filter:
  backend: drupal
---

# Entity Type: taxonomy_term

```yaml
entity_type: taxonomy_term
section: content
base_fields:
  name:
    type: string
    required: true
  description:
    type: text
    required: false
  weight:
    type: integer
    required: false
```

## Drupal Config Export Pattern

The concrete `.jsonata` is authored per config-name task against the prepare-fetched schema.
The pattern below describes the mapping intent for authoring that transform.

**Input:** `{ bundle, def: { fields: { <name>: { type, required?, multiple?, settings? } } } }`

**Output config-name units:**
- `taxonomy.vocabulary.<bundle>` — the vocabulary entity (note: config name uses `taxonomy.vocabulary.*`, NOT `taxonomy_term.type.*`); keys include `name`, `vid` (both from `bundle`), `description` (from `def.purpose`), `hierarchy: 0`, `weight: 0`
- `field.storage.taxonomy_term.<name>` — one per field (entity type key is `taxonomy_term`), via the field-types serialization pattern
- `field.field.taxonomy_term.<bundle>.<name>` — one per field, via the field-types serialization pattern
  - The bundle config dependency in `field.field.*` is `taxonomy.vocabulary.<bundle>`, not `taxonomy_term.type.<bundle>`

All emitted units carry `langcode: "en"`, `status: true`, and a `dependencies` object.
Field configs are serialized using `$fieldToStorage` / `$fieldToInstance` — see `field-types.md` for the mapping.

````

### ctx:node (blueprint, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/data-model/blueprints/node.md)
````
---
type: entity-type
name: node
priority: 10
trigger:
  domain: data-model
filter:
  backend: drupal
---

# Entity Type: node

```yaml
entity_type: node
section: content
base_fields:
  title:
    type: string
    required: true
  body:
    type: text_with_summary
    required: false
```

## Drupal Config Export Pattern

The concrete `.jsonata` is authored per config-name task against the prepare-fetched schema.
The pattern below describes the mapping intent for authoring that transform.

**Input:** `{ bundle, def: { fields: { <name>: { type, required?, multiple?, title?, description?, settings? } } } }`

**Output config-name units:**
- `node.type.<bundle>` — the bundle entity; keys include `name`, `type`, `description` (from `def.purpose`), `new_revision`, `preview_mode`, `display_submitted`
- `field.storage.node.<name>` — one per field, via the field-types serialization pattern
- `field.field.node.<bundle>.<name>` — one per field, via the field-types serialization pattern

All emitted units carry `langcode: "en"`, `status: true`, and a `dependencies` object.
Field configs are serialized using `$fieldToStorage` / `$fieldToInstance` — see `field-types.md` for the mapping.

````

### ctx:media (blueprint, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/data-model/blueprints/media.md)
````
---
type: entity-type
name: media
priority: 10
trigger:
  domain: data-model
filter:
  backend: drupal
suggests:
  source:
    type: string
    default: "image"
    description: >
      Drupal media source plugin ID for the bundle (e.g. "image", "file", "video_file",
      "oembed:video"). Defaults to "image" — override in project-specific configuration.
---

# Entity Type: media

```yaml
entity_type: media
section: content
base_fields:
  name:
    type: string
    required: true
```

## Drupal Config Export Pattern

The concrete `.jsonata` is authored per config-name task against the prepare-fetched schema.
The pattern below describes the mapping intent for authoring that transform.

**Input:** `{ bundle, def: { fields: { <name>: { type, required?, multiple?, settings? } }, source? } }`

**Output config-name units:**
- `media.type.<bundle>` — the bundle entity; keys include `name`, `id`, `description` (from `def.purpose`), `source` (defaults to `"image"` if not set), `source_configuration: {}`, `field_map: {}`; module dependency: `["media"]`
- `field.storage.media.<name>` — one per field, via the field-types serialization pattern
- `field.field.media.<bundle>.<name>` — one per field, via the field-types serialization pattern

All emitted units carry `langcode: "en"`, `status: true`, and a `dependencies` object.
Field configs are serialized using `$fieldToStorage` / `$fieldToInstance` — see `field-types.md` for the mapping.

````

### ctx:field-types (blueprint, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/data-model/blueprints/field-types.md)
```
---
type: field-types
name: field-types
priority: 10
trigger:
  domain: data-model
filter:
  backend: drupal
extends:
  DataModel:
    properties:
      content:
        additionalProperties:
          additionalProperties:
            properties:
              fields:
                additionalProperties:
                  properties:
                    settings:
                      type: object
                      additionalProperties: true
suggests:
  field_type_enum:
    enum:
      - string
      - text
      - text_with_summary
      - formatted_text
      - integer
      - boolean
      - link
      - image
      - reference
    description: >
      Recognised Designbook field types for Drupal backend. Reference fields map to
      entity_reference in Drupal storage. Image fields require settings.image_style.
      Reference fields require settings.target_type.
  image_settings:
    type: object
    description: Required settings for image-type fields.
    required: [image_style]
    properties:
      image_style:
        type: string
        description: Machine name of the Drupal image style to apply (e.g. "thumbnail", "hero").
  reference_settings:
    type: object
    description: Required settings for reference-type fields.
    required: [target_type]
    properties:
      target_type:
        type: string
        description: Drupal entity type the field references (e.g. "user", "node", "media").
      handler:
        type: string
        description: Selection handler machine name (default "default").
---

# Blueprint: Field Types

Shared serialization pattern for Drupal config export. Describes how to map a Designbook
field definition into a `field.storage.*` record and a `field.field.*` record, following the
config-name/data shape used by the sync transform stage.

The concrete `.jsonata` per config-name is authored against the prepare-fetched schema.
This blueprint provides the mapping rules an AI uses when authoring that transform.

## Field-type mapping

| Designbook type | Drupal storage type | Module dependency |
|---|---|---|
| `string` | `string` | `text` |
| `text` | `text_long` | `text` |
| `text_with_summary` | `text_with_summary` | `text` |
| `formatted_text` | `text_long` | `text` |
| `integer` | `integer` | `core` |
| `boolean` | `boolean` | `core` |
| `link` | `link` | `link` |
| `image` | `image` | `image` |
| `reference` | `entity_reference` | `core` |

## Special cases

- **image**: `settings.image_style` is required. The storage type is `image`; the
  `image` module must be listed as a dependency.
- **reference**: `settings.target_type` is required (Drupal entity type). The storage
  type is `entity_reference`. Optionally `settings.handler` overrides the selection
  handler (default `"default"`).

## Field serialization pattern

The transform produces two config-name/data units per field — one `field.storage.*` and one
`field.field.*` — using the type mapping table above.

**`field.storage.<et>.<name>` shape:**
- `config_name`: `"field.storage." + et + "." + name`
- `data.type`: Drupal storage type from the mapping table
- `data.module`: module from the mapping table; omit from `dependencies` if `"core"`
- `data.settings`: `{ target_type }` for `reference` fields; `{}` otherwise
- `data.cardinality`: `-1` if `field.multiple = true`, else `1`
- `data.id`: `et + "." + name`; `data.field_name`: `name`; `data.entity_type`: `et`
- Always: `langcode: "en"`, `status: true`, `locked: false`, `translatable: true`, `indexes: {}`

**`field.field.<et>.<bundle>.<name>` shape:**
- `config_name`: `"field.field." + et + "." + bundle + "." + name`
- `data.dependencies.config`: sorted array containing `"field.storage.<et>.<name>"` and the
  bundle config name (e.g. `node.type.<bundle>`, `media.type.<bundle>`, `block_content.type.<bundle>`,
  `taxonomy.vocabulary.<bundle>`); omit bundle dep for entity types without a bundle config (e.g. `user`)
- `data.dependencies.module`: module if not `"core"`
- `data.settings` special cases:
  - `image`: `{ image_style: field.settings.image_style }`
  - `reference`: `{ handler: field.settings.handler ?? "default", handler_settings: { target_bundles: null } }`
  - all others: `{}`
- `data.field_type`: Drupal storage type from the mapping table
- `data.label`: `field.title ?? name`; `data.required`: `field.required === true`
- Always: `langcode: "en"`, `status: true`, `translatable: true`, `default_value: []`

```

### ctx:block_plugin (blueprint, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/data-model/blueprints/block_plugin.md)
````
---
type: entity-type
name: block_plugin
priority: 10
trigger:
  domain: data-model
filter:
  backend: drupal
suggests:
  component_by_family:
    description: >
      Soft per-family starting component for a block_plugin entry. These are a
      discovery signal only — never merged into validation; an explicit `component`
      on the entry always wins over the hint.
    properties:
      views_block:
        default: block
        description: A view rendered as a block.
      views_exposed_filter_block:
        default: filter
        description: The exposed-filter form of a view's display.
      user_login_block:
        default: login-form
        description: The core user-login form.
      block_content:
        default: block
        description: A reusable content block placed as a plugin.
---

# Entity Type: block_plugin

A `block_plugin` entry is a named plugin-block instance — a block that reaches a page
as a **Block** rather than through a route. It is the home for every plugin block that
has **no** `block_content` backing (`views_block`, `views_exposed_filter_block`,
`user_login_block`, `system_menu_block`, and any contrib/custom block plugin) and it
also accepts a content block referenced by its plugin form (`block_content:<uuid>`). Its
`plugin` ID identifies the Drupal block plugin: it is what the render `component` is
chosen for, and it is the key Drupal resolves the block's own `settings` schema against
when the config is applied to a site.

```yaml
entity_type: block_plugin
section: config
```

A `block_plugin` entry is an **open config entry** — exactly like every other config
type (`view`, `canvas_page`, `block_content`, `media`), it carries **no** authoring-time
schema and no enforced per-entry shape; `config.block_plugin` falls back to the core
config model's open `additionalProperties: true`, accepting arbitrary keys per type. An
entry typically names the block `plugin` ID and the render `component`, and may carry a
render `layout` or a providing `module` — but none of these is a hard contract checked
here. This body describes only the surrounding intent, export behaviour, the
authoring-time vs. runtime split, dependencies, and non-goals.

## Authoring-time vs. runtime

The Drupal block-plugin space is open, and Drupal resolves each block's `settings` schema
dynamically per plugin (`block.settings.[%parent.plugin]`). Nothing about an entry is
enforced while authoring — without a site there is no schema to check a `block_plugin`
entry against, so the whole entry (including its plugin-specific `settings`) stays
free-form here. Everything that needs the actual Drupal install is deferred to when the
modelled config is exported and applied to a live target (the `sync-verify` round-trip),
where Drupal's own config schema resolves:

- whether the named `plugin` actually exists on the target,
- whether `settings` matches Drupal's real `block.settings.<plugin>`,
- whether a referenced view carries its exposed-filter block (see Dependencies).

A hand-maintained enumeration of a few plugin families is deliberately **not** used: it
would reject every legitimate contrib/custom plugin and drift from the installed Drupal.

## Render component

An entry typically names the SDC that renders the block. The `component_by_family`
suggestions in this blueprint's frontmatter offer a per-family starting point for
discovery, but they are a soft signal only — never merged into validation. An explicit
`component` on the entry always wins, and there is no hidden plugin-to-component lookup at
export time.

## Drupal Config Export Pattern

A `block_plugin` entry emits **no** `block.block.*` placement entity of its own. Placement
stays owned by the page that hosts the block:

- On the Canvas path, the `canvas_page` `component_tree` node references the entry.
- On the Layout Builder path, the `layout_builder__layout` tree node references the entry.

The hosting tree node carries the plugin ID and the block settings; the `block_plugin`
entry is the reusable definition those nodes point at by its key. Nothing about the block
is exported twice.

## Dependencies

- **Exposed filters.** A `views_exposed_filter_block:*` entry depends on the view display
  it exposes having its exposed-filter block turned on. That flag lives with the view
  (`views.view.*`) and stays owned there — the entry only declares a dependency on the
  view key, and a `--with-deps` export pulls the referenced view alongside the block. The
  flag is never re-modelled on the block entry.
- **Providing module.** A core-provided plugin (e.g. views, user, block_content, system)
  needs no module entry. A block from a non-core provider must name its providing `module`;
  a non-core plugin left without one is a `sync-verify` failure, not a silently empty block.

## Content blocks as plugins

A reusable content block is referenced here by its `block_content:<uuid>` plugin value.
The block-content bundle, its fields, and its view modes stay defined once as content in
`block_content.md` — a `block_plugin` entry never re-declares them, it only points at the
placed block.

## Non-goals

- **Entity form displays are out of scope.** A form that reaches a page through a route
  rather than as a block belongs to `form_modes` (DESIGNBOOK-31), not here.
- **No widget-to-SDC mapping.** A `block_plugin` entry carries no `widgets:` field; the
  widget-to-SDC mapping stays the single responsibility of `components/blueprints/form.md`.

````

### ctx:shell-scene-constraints (rule, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/design/rules/shell-scene-constraints.md)
````
---
trigger:
  steps: [write-scene]
---

# Shell Scene Constraints

Apply only when the task parameter `scene_scope = shell`, including consumer writes originating in another workflow. Other scene scopes skip this rule.

## Rules

- **`$content` injection point** -- exactly one slot in the root component MUST be set to `$content`. This is where section scenes inject their content.
- **Inline everything** -- all sub-component slots must be fully expanded with props and content. Never use `story: default` alone.
- **`group:`** must be `"Designbook/Design System"`
- **`id:`** must be `debo-design-system`
- **Scene name** -- the shell scene MUST be named `shell`
- **No main content** -- the shell scene marks the injection point with the `$content` placeholder and holds no route-bearing main content of its own. The screen-scene main-content rule (`screen-scene-constraints.md`) is a screen concern and is out of scope for the shell.

### Planned structure and observed evidence

The planner supplies the shell's target hierarchy, reading order, asset bindings,
responsive behavior and component choices in the step work order. Implement each
specified band, navigation entry, form and content injection point exactly. The
bound observation query supplies source evidence for targeted verification;
source node kinds and IDs do not prescribe target component names or markup.
Missing implementation decisions block the step for a new planning decision.

## Output Structure

```yaml
id: debo-design-system
title: Design System
description: [layout description]
status: planned
order: 0

group: "Designbook/Design System"
scenes:
  - name: shell
    items:
      - component: "$DESIGNBOOK_COMPONENT_NAMESPACE:page"
        slots:
          header:
            - component: "$DESIGNBOOK_COMPONENT_NAMESPACE:header"
              slots:
                # fully inline all header sub-components
          content: $content
          footer:
            - component: "$DESIGNBOOK_COMPONENT_NAMESPACE:footer"
              slots:
                # fully inline all footer sub-components
```

````

### ctx:screen-scene-constraints (rule, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/design/rules/screen-scene-constraints.md)
````
---
trigger:
  steps: [write-scene]
---

# Screen Scene Constraints

Apply only when the task parameter `scene_scope = screen`, including consumer writes originating in another workflow. Other scene scopes skip this rule.

## Rules

- **Shell inheritance** -- scene items MUST start with `scene: design-system:<shell_name>` (normally `scene: design-system:shell`) and fill the `content` slot via `with:`. The ref source is the literal `design-system` — the location of the shell scenes file — **NOT** the shell SceneFile's `id:` (`debo-design-system`). Using the `id` as the source (`debo-design-system:shell`) fails to resolve and the screen renders empty.
- **`group:`** must be `"Designbook/Sections/{{ section_title }}"`
- **`id:`** must match `{{ section_id }}`
- ⛔ **Scene `name:` must NOT be `overview`** (case-insensitive). `overview` is reserved: every scenes file already exports an `overview` story (the section overview/management page). A scene named `overview` produces a second `export const overview` in the same module, collides with the reserved one, and silently renders the section page instead of the scene. Name scenes meaningfully — by the section or screen purpose (e.g. the `{{ section_id }}` or `default`) — **never** the screen *type* word `overview`. (Enforced by the `scene` validator.)

## Main content — the route-bearer

A screen scene answers one question: *what is this page?* Exactly one node in the page
`content` slot answers it. That node is the **main content**, and it carries the route.

- The page `content` slot carries **exactly one** route-bearing **main content**. Zero main
  content is an error — the page bears no route. Two is an error — the route is ambiguous.
- The main content is a single **Entity** (a route-bearing content entity, addressed as
  `entity: "<entity_type>.<bundle>"`) **or** a **View** (a listing that owns a route, addressed
  as `entity: "view.<id>"`). A component or decorative widget is never the main content — it
  bears no route.
- Every other node in `content` is a **block** — beiwerk that carries no route and stands beside
  the main content, never in place of it. This rule decides only *which* node is a block; **how a
  block is realized and typed on the backend is a backend concern** — the backend's block rules
  read the data model to type each block, and may report a block whose type the model does not
  determine.
- A listing of several contents is a **View**. The sole exception is a listing that runs under an
  entity through an entity-reference field: there the parent entity renders its own references
  (see [entity-reference-rendering.md](entity-reference-rendering.md)), and the items live inside
  the entity's own subtree, not as siblings in `content`.
- `records:` is a demo shorthand that repeats one entity across sample indices; a real listing is
  a **View**. (The schema states the same at `EntityNode.records` — this is the rule that governs
  the scene build.)
- A direct **entity** node — the single-entity main content, or any entity used as a block — MUST
  select its sample record with `record:` (an index) or `select:` (a predicate). Without either,
  the node evaluates its mapping against an **empty context** and renders blank: every field the
  mapping reads is undefined, so the component appears with empty slots. This empty-context path is
  reserved for a self-contained **View** node, which enumerates its own rows and therefore takes no
  `record`. A single entity is never self-contained — omitting its record is the entity-main
  equivalent of the view fallstrick, and is forbidden.
- The originating intake labels the main content in its structure preview, so the user
  approves which node bears the route before the scene is built.

## Output Structure

```yaml
id: {{ section_id }}
title: {{ section_title }}
description: {{ section_description }}
status: planned
order: [number]

group: "Designbook/Sections/{{ section_title }}"
scenes:
  - name: "[screen-name — meaningful, NOT 'overview'; e.g. the section id or 'default']"
    items:
      - scene: "design-system:shell"
        with:
          content:
            # exactly one route-bearing main content — an Entity …
            - entity: "[ENTITY_TYPE].[ENTITY_BUNDLE]"   # the route-bearer
              view_mode: "[VIEW_MODE]"
              record: 0                                 # a direct entity MUST pick its record (or use `select:`)
            # … or a View (entity: "view.[VIEW_ID]") — never both; a View is self-contained, no record
            # every further node is a block beside the main content — an entity block picks a record too
            - entity: "[BLOCK_ENTITY_TYPE].[BLOCK_BUNDLE]"
              view_mode: "[VIEW_MODE]"
              record: 0
            # … or a component block:
            - component: "$DESIGNBOOK_COMPONENT_NAMESPACE:some-block-component"
              slots: ...
```

````

### ctx:entity-reference-rendering (rule, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook/design/rules/entity-reference-rendering.md)
````
---
trigger:
  steps: [design-screen:intake, design-entity:intake, design-component:intake, design-shell:intake, create-sample-data, map-entity, write-scene]
---

# Entity Reference Rendering

Entity references render as entities in scene, mapping, and sample-data planning output.
They are not component props and they are not inline child data. Components may expose
slots that receive rendered child entities, but component generation does not resolve
entity references.

## Renderable Entity Closure

When a workflow produces `entity_mappings` and `sample_data_bundles`, those results MUST
contain the full renderable entity closure:

- Start with every entity the workflow explicitly renders.
- Recursively traverse each rendered bundle's `type: reference` fields whose target exists
  under `data_model.content`.
- Add every reached bundle to `entity_mappings` with the view mode used for that render.
- Add every reached `{ entity_type, bundle }` pair to `sample_data_bundles`.
- Order referenced child bundles before parents.

A field whose own data-model `type` is `image` may emit an ImageNode directly. A field
whose data-model `type` is `reference` is never that image shortcut, even when it targets a
media bundle.

If any task reaches a renderable `type: reference` target that is missing from
`entity_mappings` or `sample_data_bundles`, stop and repair the planning result before
generating files. Do not compensate by inlining the child record data into the parent.

## Sample Data Output

Sample data for a `type: reference` field stores references to target records, not embedded
target records. For content entities, the field value is the target record id (or an array
of target record ids for multi-value fields). The referenced bundle's own data file contains
the target fields.

```yaml
field_items:
  - "1"
  - "2"
```

```yaml
# Wrong: referenced child records are embedded in the parent record.
field_items:
  - field_title: "Child title"
```

## Mapping Output

JSONata mapping output MUST place rendered entity references in slots or as top-level
items. A mapping MUST NOT read fields from a referenced record through the parent record
and MUST NOT pass referenced entities through `props`.

```jsonata
{
  "component": "$DESIGNBOOK_COMPONENT_NAMESPACE:parent",
  "slots": {
    "items": [
      { "entity": "paragraph.item", "view_mode": "full", "record": 0 }
    ]
  }
}
```

The referenced entity's own mapping is responsible for its fields and component choice.
Use the parent reference field value only to select the target record index/id for the
EntityNode.

````

### ctx:scenes-constraints-3 (rule, source: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.21.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_0e96461d767e6915ad010b37d87f3202/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/scenes/rules/scenes-constraints.md)
````
---
trigger:
  domain: scenes
  paths: ['$DESIGNBOOK_DATA/**/*.scenes.yml']
filter:
  backend: drupal
---

# Drupal Scene Constraints

## Main Content vs. Block — Drupal Vocabulary

The abstract screen-scene rule names one route-bearing **main content** (an Entity or a View) in
the page `content` slot, with everything else a **block**. In Drupal terms:

- A route-bearing main **Entity** is a content entity — typically a **node**.
- A route-bearing main **View** is a view **page display** (it owns a route).
- **Blocks** (beiwerk, no route) are: a view **block** (`views_block:*`), menus, local tabs, special
  widgets, `block_content` entities, and `block_plugin` blocks. The same view is main content as a
  page display and a block as a view block — its **display type** decides the role.

A listing of several contents is a view; the one exception is a listing rendered inside an entity
through an entity-reference field (the parent node renders its own referenced children).

## Image Node Format

> ⛔ **Image nodes use the duck-typed `image:` key referencing a config entity.**
> The `image` value MUST match a bundle name under `config.image_style` in `data-model.yml`.
> Ratio-based style names use the `ratio_` prefix (e.g. `ratio_16_9`) to avoid YAML numeric parsing issues.

```yaml
# ✅ Correct — image node with named style
- image: hero
  alt: "Modern architecture building"

# ✅ Correct — ratio-based style with ratio_ prefix
- image: ratio_16_9
  alt: "Landscape photo"

# ✅ Correct — image node with custom source (CSS aspect-ratio mode)
- image: card
  alt: "Team photo"
  src: "/images/team.jpg"

# ❌ Wrong — old format with type: image
- type: image
  image_style: hero
  alt: "Some image"

# ❌ Wrong — using component instead of image node
- component: "$COMPONENT_NAMESPACE:image"
  props:
    src: "https://picsum.photos/800/600"
```

## Entity Reference Format

> ⛔ **Entity references use a two-part `entity` string plus a separate `view_mode` key.**

```yaml
# ✅ Correct — entity is "entity_type.bundle", view_mode is a separate field
- entity: "[entity_type].[bundle]"
  view_mode: "full"
  record: 0

# ❌ Wrong — view_mode embedded in entity string causes double-dot path
- entity: "[entity_type].[bundle].full"
  record: 0
```

The renderer loads: `$DESIGNBOOK_DATA/entity-mapping/{entity_type}.{bundle}.{view_mode}.jsonata`

The `entity` string provides `entity_type` (part 0) and `bundle` (part 1). `view_mode` is read from its own key — if omitted, the path becomes `[entity_type].[bundle]..jsonata` (double dot, file not found).

`record:` is an optional integer (default: 0) — selects which record from `data.yml` to use.


````

## Steps

### Step: write-component
Context: [ctx:cli-surface, ctx:variant-transport, ctx:typed-component-boundary, ctx:story-image-node-renderer, ctx:region-properties, ctx:referenced-content-view-mode, ctx:presenter-composition, ctx:markup-derivation, ctx:local-image-assets, ctx:icon-sprite, ctx:component-contract-index, ctx:token-backed-utilities, ctx:region-properties-2, ctx:font-availability, ctx:component-styling, ctx:component-source, ctx:navigation, ctx:slot-rendering, ctx:sdc-components, ctx:region-properties-3, ctx:reference-field-semantics, ctx:layout-constraints, ctx:js-behavior, ctx:static-assets, ctx:section, ctx:pager, ctx:page, ctx:navigation-2, ctx:logo, ctx:link, ctx:js-behavior-2, ctx:icon, ctx:header, ctx:grid, ctx:form, ctx:footer, ctx:container, ctx:component-template, ctx:button]

- [ ] write-component — stat-tile

  Instruction: task:write-component

  #### Params
  ```yaml
  component:
    component: stat-tile
    group: Data Display
    description: 'One figure, named and attributed: a value, what it counts, and the source it is read from. The source is a required prop rather than an optional footnote because BB-333 D11 makes every figure on a dashboard name the entity and field behind it — a number whose provenance is invisible is a number nobody can check, and one of the five figures these dashboards want has no source at all yet, which only shows if every tile is asked the question. The tile knows no scope and no screen: it never resolves a query, never formats a count and never decides which window it is showing, so the same component carries a per-state count, a 24-hour total and a per-person capacity figure without a branch. The kpi size lays the same figure out as the Insights answer strip (Figma 84:226): label and info on top, value and unit, comparison chip and previous value, detail line; abbreviated values carry their exact value on hover and focus (Figma 90:1104). BAKERS-697 delta: size `plain` renders label (text-label, text-text-light), value (text-stat-value) and detail (text-meta) one under the other, with no surface, border, radius or padding, and does not print the source; provenance stays reachable through `exact`, which works as in kpi (hover, focus, Escape). default and kpi render unchanged.'
    props:
      type: object
      properties:
        value:
          type: string
          title: Value
          description: The figure itself, already formatted by the caller. A string rather than a number so a tile can read "3" or "—" or "1.4k" without the component owning a number format.
        label:
          type: string
          title: Label
          description: What the value counts. The tile's accessible name is built from label and value together.
        source:
          type: string
          title: Source
          description: Where the figure is read from — an `entity_type.field`, an endpoint, or the file whose flag decides the set. Rendered as the tile's faint footnote (BB-333 D11/C3).
        window:
          type: string
          title: Window
          description: The period the figure covers, where it has one (`last 24 h`, `rolling 30 d`). A tile that counts a present state carries none.
        tone:
          type: string
          enum:
            - neutral
            - attention
            - muted
            - critical
          title: Tone
          description: 'Optional accent on the value. Never the only carrier of meaning: the label and the value say the same thing in text, so the tile stays readable in greyscale (BB-333 C2). `muted` greys the value for a figure withheld as a small sample (shown as —). `critical` colours the value and the `detail` line of a figure that is past its limit.'
        size:
          type: string
          enum:
            - default
            - kpi
            - plain
          title: Size
          description: '`default` is the dashboard tile. `kpi` is the Insights answer-strip tile: the label with its info trigger on top, the value with its unit, the comparison chip with the previous value, and the detail line; the source moves into the info disclosure. `plain` is the figure of a report header without a surface: label, value, detail.'
          default: default
        comparison:
          type: object
          title: Comparison
          description: The same figure for the comparison period, all strings preformatted by the caller (FigureRenderer::tiles()); the tile does no arithmetic. direction picks the arrow; the delta text always names the change, so direction is never colour-only.
          properties:
            value:
              type: string
              title: Previous value
            label:
              type: string
              title: Comparison label
              description: Already prefixed, e.g. "vs. Q3 2026".
            delta:
              type: string
              title: Change
              description: e.g. "+14 %", "-9 %", "0 %", "—".
            direction:
              type: string
              enum:
                - up
                - down
                - flat
              title: Direction
            exact:
              type: string
              title: Exact previous value
              description: The unabbreviated previous value and its calculation. Shown when the value is hovered or focused, dismissed with Escape; the value becomes focusable when set.
          required:
            - value
            - label
            - delta
            - direction
        unit:
          type: string
          title: Unit
          description: What the value is counted in, set beside it in the kpi layout (`closed`, `tokens`, `of 5, job rating`).
        detail:
          type: string
          title: Detail
          description: One preformatted line under the comparison in the kpi layout, e.g. `236 created · backlog +22` or `n = 3 closed tickets · needs 5`.
        info:
          type: string
          title: Info
          description: What the figure counts, behind a focusable info trigger beside the label; shown on hover and on keyboard focus, and the trigger's accessible description.
        exact:
          type: string
          title: Exact value
          description: The unabbreviated value and its calculation, e.g. `28,412,553,104 tokens — Sum of run tokens by run start, UTC`. Shown when the value is hovered or focused; the value becomes focusable when set.
        detail_exact:
          type: string
          title: Exact detail value
          description: The unabbreviated figure in the detail line and its calculation, e.g. `132,768,940 tokens per closed ticket — Run tokens ÷ closed tickets`. Shown when the value is hovered or focused, dismissed with Escape; the value becomes focusable when set.
        grouped:
          type: boolean
          title: Tile of a band
          description: 'Drops the tile''s own surface, border and radius, for a tile inside a band that draws one border and the dividers between its tiles (zone `direction: band`).'
          default: false
        url:
          type: string
          title: Link
          description: Where the figure leads, such as the Board filtered to the unhealthy tickets. The whole tile becomes the link target through a stretched anchor named after the figure; the info and exact-value triggers stay reachable above it.
      required:
        - value
        - label
        - source
      additionalProperties: false
    slots: {}
  ```

  #### Contract
  ```yaml
  outputs:
    component-yml:
      required: true
      schema:
        $ref: '#/definitions/SdcComponent'
      submission: data
      validators: []
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/components/stat-tile/stat-tile.component.yml
      glob: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/components/*/*.component.yml
    component-twig:
      required: true
      schema:
        $ref: '#/definitions/SdcTemplate'
      submission: data
      validators: []
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/components/stat-tile/stat-tile.twig
      glob: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/components/*/*.twig
    component-story:
      required: true
      schema:
        $ref: '#/definitions/SdcStory'
      submission: data
      validators: []
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/components/stat-tile/stat-tile.default.story.yml
      glob: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/components/*/*.default.story.yml
    component-js:
      required: false
      schema: {}
      submission: data
      validators: []
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/components/stat-tile/stat-tile.js
      glob: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/components/*/*.js
  ```

  #### Results
  <!-- pending -->

- [ ] write-component — table

  Instruction: task:write-component

  #### Params
  ```yaml
  component:
    component: table
    group: Data Display
    description: |-
      A listing WITH COLUMNS, and it owns its rows. `columns` is the ordered column set and `rows` is the data; a `<td>` is emitted per COLUMN and addressed by that column's `key`, so a row cannot carry a cell for a column that does not exist and a column with no cell renders an empty `<td>` instead of shifting every value one place left. That keying is the whole point: it is what a container of rendered row components could never do, and it is why three headers over nine cells is no longer expressible. A header cell may be SORTABLE, which is what makes this a table rather than a list with lines: the cell then carries `aria-sort` and its label becomes the link that re-sorts, the shape Drupal's own views-view-table renders. A Drupal view drives this through `click_sort_column` on the field, so the affordance belongs to the header — it never belonged to a row. `rows` is a PROP and not a slot because a cell is plain data: a slot is how the previous architecture injected an already-rendered row. A cell is rendered by the `cell()` macro this template declares, which `list` imports, so a badge in a table cell and a badge in a list item are one code path and not two that agree. THE MACRO IS ALSO REACHABLE FROM PHP by component id, which is what lets a Drupal field formatter produce a cell face without a second copy of it. EVERY TABLE VIEW IN THIS THEME BINDS THIS COMPONENT, and it binds it from ONE GLOBAL style template — `views-view-table.html.twig`, with no per-view suffix — which maps Views' own `header` onto `columns` and each row's rendered field output onto a `rendered` cell keyed by the field id. So a table view gets this component by existing: the ticket list's nine real Views fields and the delivered team members screen arrive here through the same file, and there is NO PER-VIEW PHP AT ALL — no preprocess hook, and nothing to alter per view. What that template cannot derive from Views' variables it asks of the ROW ENTITY, AND IT ASKS WITHOUT AN INTERFACE: this sentence named `BbTableRowInterface` until 2026-09-04 and that class is DELETED — the human's instruction was that it "must be gone" and `TableRowFaceTest` fails if it returns. The binding asks the entity for its phase and lets `|default('')` absorb a missing method, so an entity that cannot answer declines and declining needs no contract. That is why the team screen's `og_membership` rows render with no accent while a ticket's rows carry one, from one template. The ROW TARGET went with the interface: no view fills `url` any more, measured before deleting the ask — nothing in this theme read `data-row-url` except the tests asserting it. That absence of a per-view seam is the property worth stating in the component rather than only in the binding, because it is exactly what a later “just add a preprocess” would quietly destroy while every gate stayed green. PHONE DELTA (BAKERS-57): The exact-value tooltip is removed from layout at rest (hidden unless hovered or focused; !hidden while dismissed), so it no longer widens a 390px page; hover/focus/Escape behaviour unchanged. PHONE TOUCH DELTA (BAKERS-57, AC-15): below md, a `link` cell anchor and the timesheet input cell's Details link measure at least the `touch` size (44px) in both dimensions; the Details link leaves the input's corner and sits below the input instead. md and up are unchanged, so the 36px `md` row of My time holds. PHONE TOUCH DELTA (AC-15): below md, a sortable header link, a linked badge chip and any link a formatter puts in a `rendered` cell also measure at least the `touch` size (44px); a `contents` wrapper around `rendered` markup carries that rule and keeps the cell layout; md and up are unchanged. PHONE TOUCH DELTA (AC-15): below md, the tree disclosure link is the `touch` size (44px) and its placeholder as wide, so row names stay aligned; md and up are unchanged. PHONE TOUCH DELTA (AC-15): the `rendered` cell touch rule addresses only direct-child links (`[&>a]`), so the prose selectors stay with rich-text and a nested formatter markup keeps its own layout; md and up are unchanged.
      BAKERS-520 delta: Listing `lg` rows: the row_header (title) cell wraps and is clamped to 2 lines (`line-clamp-2`, `whitespace-normal`, `min-w-0`), never `whitespace-nowrap`; other listing cells may stay nowrap. The table fits its container: no horizontal scroll at a 1321 px content width (table-layout with a flexible title column, fixed State/Assignee/Updated widths). `lg` row height 76 px (`py-3`, title 15/22 semibold + one 13 px meta line). Runner sub-line: mono runner name, then " · " and the status in `text-run-attention` (stalled/offline/failed). `run_detail` variant: header row neutral (`bg-transparent`, bottom hairline, meta-coloured 13 px labels, no `bg-app`); the detail (failure) line is one line, `truncate`, full text in `title`.

      BAKERS-697 delta: variant `report`: neutral header row like run_detail (no bg-app, `border-border` rule), body rows `h-13 py-0`, first column without left padding in header and body; below md its row-header cell is `static`, not sticky, so the name column never covers the figures while the table scrolls in its own container. New optional props `caption`, row `total` (bg-app on the row and its sticky cell), badge `size` and `outlined`, cell `identifier` (font-mono text-data text-text-light, a text space before the value). A caller that passes none of them renders byte-identical markup.
    props:
      type: object
      properties:
        live_sums:
          type: boolean
          title: Live sums
          description: 'Totals follow typing: `text` cells with a `sum` show their `seconds` plus every change typed into the `input` cells naming that key, before the form is saved. For an editable timesheet.'
        stack:
          type: boolean
          title: Stack below lg
          description: 'Below `lg` every row becomes a wrapping line: the row header on its own line, no longer sticky, and each non-empty value after it with its column label; the header row is visually hidden but kept for assistive technology. For a sheet whose columns cannot fit a phone (Submission review). From `lg` up the table is unchanged. Not with column `actions`: the hidden header would hide them, so such a table scrolls.'
        columns:
          type: array
          title: Columns
          description: 'The column set, in render order. It replaces the old `headers` array, and the difference is the `key`: a header without one cannot be keyed against a cell, which is how a three-column table came to render nine-cell rows. The columns are the TABLE''S order — a row does not get to choose one.'
          items:
            type: object
            properties:
              key:
                type: string
                title: Column key
                description: The key a row addresses this column's cell by. Unique within the column set; a row's `cells` map is keyed by it.
              label:
                type: string
                title: Header label
                description: The header text. An action column carries an empty label, like every other action column here.
              sort:
                type: string
                enum:
                  - none
                  - asc
                  - desc
                title: Sort state
                description: Present on a SORTABLE column, absent on one that cannot be sorted — never `none` as a way of saying "not sortable", which would render a sort link that sorts nothing. `none` means this column can be sorted and currently is not; `asc`/`desc` mean it is the column the list is ordered by. Rendered as `aria-sort` on the cell, so the state is readable without seeing the indicator.
              url:
                type: string
                title: Sort URL
                description: Where the header link points — the query the view re-sorts with. A Drupal view supplies it; in the designbook it is a rendered, reachable, inert href like every other action here.
              num:
                type: boolean
                title: Numeric
                description: Right-aligned and tabular, for a column of numbers or durations that is read down rather than across.
              sublabel:
                type: string
                title: Header sublabel
                description: 'A second header line under `label`, aligned like the column: the recorded total of a day above that day''s hours in a week grid. Absent renders the label alone, as before.'
              sublabel_note:
                type: string
                title: Sublabel note
                description: Regular-weight text after `sublabel`, e.g. "of 8:00".
              sum:
                type: string
                title: Live sum of the sublabel
                description: 'With `live_sums`: the total key `sublabel` shows while the reader types.'
              seconds:
                type: integer
                title: Sublabel seconds
                description: Stored seconds behind `sublabel`, the base of `sum`.
              zero:
                type: string
                title: Zero text
                description: What a live sublabel shows at zero, e.g. "—" on a day off. Default "0:00".
              note:
                type: string
                title: Header note
                description: One more quiet header line, e.g. "4:45 proposed".
              note_value:
                type: string
                title: Note value
                description: A duration before `note`, e.g. "4:45" before "proposed".
              note_sum:
                type: string
                title: Live sum of the note
                description: The total key `note_value` shows.
              note_seconds:
                type: integer
                title: Note seconds
                description: Stored seconds behind `note_value`.
              current:
                type: boolean
                title: Current column
                description: A dot before the label, announced as "Today".
              actions:
                type: array
                title: Header actions
                description: '`action` cells under the header lines, such as Save and Discard of a day. Not with `stack`: its header is hidden below lg.'
                items:
                  type: object
              row_header:
                type: boolean
                title: Row header
                description: The column whose cell names its row, such as the person or project of a week grid. Its body cell renders as a row header (`<th scope="row">`), so a screen reader announces every other cell of the row with it, and it stays in view at the left edge when the table scrolls sideways.
              fit:
                type: boolean
                title: Fit content
                description: The column takes only its content width (the 40 px run-sign column); the other columns share the rest.
        row_height:
          type: string
          enum:
            - default
            - md
            - lg
          title: Row height
          description: Height of a single-line body row. `default` is the `row` token (34px) every table has had; `md` is the dense data-table row (36px) of a timesheet such as My time. Cozy density adds 6px to each. Absent means `default`, so no existing table changes. `lg` is the 76 px listing row of the ticket list (BAKERS-466), with 32 px content margin; below `md` it shows only its first two columns and lets the row header wrap.
        rows:
          type: array
          title: Rows
          description: The rows, as DATA. Each row is an optional link target, an optional status accent and a map of cells keyed by column key — never a rendered row, which is what the removed `body` slot used to take.
          items:
            type: object
            properties:
              url:
                type: string
                title: Row target
                description: 'Where this row points, carried as `data-row-url` on the `<tr>` rather than rendered as an anchor: a `<tr>` cannot be wrapped in a link, and inventing one inside a cell would add a `<td>` no column asked for. NO CALLER IN THE PRODUCT FILLS IT, and that is the state of it rather than a defect. `views-view-table.html.twig` used to ask the row entity for a target through `BbTableRowInterface`; the interface is deleted and the ask went with it, measured first — no JavaScript and no CSS in this theme read the attribute, and its only readers were the tests asserting it. The prop stays because the component''s contract is not the binding''s: hand a row a `url` and the attribute is still emitted, which `table.delivery.story.yml` and `table.unassigned.story.yml` show. The VISIBLE affordance of a row remains a `link` cell in a column of its own, which is what every live surface uses.'
              accent:
                type: string
                enum:
                  - running
                  - attention
                  - wait
                  - critical
                  - idle
                title: Status accent
                description: The leading status rail on the row's first cell. `wait` and `critical` additionally tint the whole row, because a thing that needs a person is the one state the deleted row components made loud, and the tint is what a `wait` or `critical` badge's `-ink` colour is legible against.
              depth:
                type: integer
                minimum: 0
                maximum: 3
                title: Tree depth
                description: 'Makes the row a TREE ROW: its row-header cell is indented one step per level (0 is the top) and reserves a disclosure slot, so the names of rows with and without children line up. Absent on an ordinary table, which then renders exactly as before.'
              disclosure:
                type: object
                title: Disclosure
                description: 'A tree row with children: a chevron link before the row name that shows or hides them. It is a plain link to `href` — the page keeps which rows are open in the address — so it works without script; `expanded` sets `aria-expanded` and the "Expand"/"Collapse" accessible name.'
                properties:
                  href:
                    type: string
                    title: Toggle URL
                  expanded:
                    type: boolean
                    title: Expanded
              detail:
                type: string
                title: Detail line
                description: One mono line in the critical colour beneath the row, spanning every column, e.g. the failure of a run.
              errors:
                type: array
                title: Error lines
                description: One line per error beneath the row, spanning every column. An `input` cell names its line through `described_by`.
                items:
                  type: object
                  properties:
                    id:
                      type: string
                      title: Element ID
                    text:
                      type: string
                      title: Error text
                  required:
                    - id
                    - text
              group:
                type: string
                title: Group name
                description: Makes the row a quiet heading over the rows after it, across the full width. Its other keys are ignored.
              badges:
                type: array
                title: Name badges
                description: Badges after a tree row's name, such as "default account". Only a tree row (`depth` set) renders them.
                items:
                  type: object
                  properties:
                    label:
                      type: string
                      title: Label
                    tone:
                      type: string
                      title: Badge tone
                    size:
                      type: string
                      enum:
                        - md
                        - lg
                      title: Badge size
                      description: Forwarded to `badge`. Default `md`.
                    outlined:
                      type: boolean
                      title: Badge outlined
                      description: 'Forwarded to `badge`; with `size: lg` a hairline pill.'
              cells:
                type: object
                title: Cells
                description: 'The row''s values, keyed by column key. A cell is plain data with a `kind` — `text` | `mono` | `link` | `badge` | `person` | `picker` | `masked` | `action` | `rendered` | `status` — and one macro renders all ten. An unknown or absent `kind` renders the value as plain text, so a mapping mistake shows up as unstyled content rather than as an empty cell; plain text keeps its value''s line breaks. A value shape the kinds cannot express is the signal to add a new kind DELIBERATELY, never to reintroduce a slot — and that rule has now been exercised twice. `action` was the eighth: the first seven all render a value the record HOLDS, none of them was a control, and a row action had nowhere to go. `rendered` is the ninth, and it arrived when the ticket list was bound through core''s own `table` views style over nine real Views FIELDS, each rendering itself through its own formatter — so what reaches the cell is markup another layer already produced and whose face this component did not decide. A slot would be the wrong answer for it for the same reason it was the wrong answer for a row: a slot lets a caller inject a whole `<td>` and escape the keying this container exists to enforce, while a `rendered` cell is still ADDRESSED BY ITS COLUMN and still emits exactly the one `<td>` that column asked for. SIX OF A CELL''S FIELDS ARE OPTIONAL STRINGS the macro hands straight to a composed component — `icon`, `suffix`, `mail`, `clear_label`, `create_label` and `picker_id`. Omitting any of them is legal and renders nothing: `cell()` passes an empty string rather than the NULL a composed component types as a string and core''s validator rejects. The `bare` story is what covers that, because a guard nothing renders is closed but not covered. `meter` is a load against a capacity (BAKERS-55 Active runners): a 120 px bar filled to `share` and the caller''s `label` ("2 / 3 tickets"); without `share` only the label ("Unknown capacity"). `stack` is the eleventh: several facts of one column on lines of their own, such as a ticket''s title and stall badge above its identifier, owner and runs. Each part is a cell of another kind, so a stack adds layout and no new face.'
                additionalProperties:
                  type: object
                  properties:
                    kind:
                      type: string
                      enum:
                        - text
                        - mono
                        - link
                        - badge
                        - person
                        - picker
                        - masked
                        - action
                        - rendered
                        - time
                        - status
                        - input
                        - meter
                        - stack
                        - run_sign
                        - state_chip
                        - entries
                      title: Cell kind
                    value:
                      type: string
                      title: Value
                      description: The value of a `text`, `mono`, `link` or `masked` cell.
                    exact:
                      type: string
                      title: Exact value
                      description: 'A `text` cell whose value is abbreviated: the unabbreviated value and its calculation. Shown when the value is hovered or focused, dismissed with Escape; the value becomes focusable when set. On an `entries` cell: the tooltip line, e.g. "2 entries · 0:45 + 0:15 · click to edit".'
                    working:
                      type: boolean
                      title: Working
                      description: 'A `status` cell: TRUE draws a filled disc (the row is in working), FALSE or absent draws an empty dashed ring. The cell''s `label` (the exact state) is its tooltip and accessible name. The rail, not this glyph, carries occupancy and review.'
                    name_hidden:
                      type: boolean
                      title: Name hidden
                      description: A `person` cell rendered as the circle alone, e.g. a list row's right-hand assignee. The `display_name` becomes the tooltip and the accessible name instead of visible text. Ignored when `mail` makes the cell a full identity.
                    emphasis:
                      type: string
                      enum:
                        - default
                        - faint
                        - strong
                        - critical
                      title: Text emphasis
                      description: The three emphases the five deleted row templates carried between them, for `text` cells.
                    url:
                      type: string
                      title: Link target
                      description: 'The address of a `link` cell, or — on a `badge` cell — what makes the badge a LINKED CHIP: the badge is wrapped in an anchor to this address (focus ring on the pill, dimmed on hover). Related tickets render this way, one `badge` cell per ticket with `mono: true` and `tone: neutral`, so the chips wrap side by side. Without it a badge is not a link. `full_load` applies to both.'
                    mono:
                      type: boolean
                      title: Monospaced
                      description: 'A `link` or a `badge` whose text is a machine name — an identifier, a branch, a key, the machine holding a lease. The face is the information: it says the string is to be matched character by character rather than read.'
                    sizer:
                      type: string
                      title: Badge width of
                      description: 'A `badge` cell''s `sizer`: text the badge is at least as wide as, so chips given the longest label share one width.'
                    full_load:
                      type: boolean
                      title: Full document load
                      description: 'A `link` or `action` cell whose target must be reached as a WHOLE DOCUMENT rather than swapped in, emitted as `data-hx-boost="false"` on the anchor. It is for a link that points at a FORM PAGE inside a boosted island: an island fragment does not run the response pipeline that replaces a form''s `#action` placeholder, so a boosted navigation would render the form with an unreplaced `form_action_p_…` action that posts to a 404. The joinable row on the workspace overview is the case — it links to the join confirm form. Omitted or false keeps the row inside the island''s boosted navigation, which is right for every link that targets another rendered row rather than a form. An `action` that downloads a file, such as a run''s Log, sets it too: a boosted request would swap the file into the island instead of saving it.'
                    external:
                      type: boolean
                      title: External address
                      description: A `link` cell whose target lies outside bakers.build — a preview or tunnel address an addon reports. It reads as a link in prose (`text-link`, underlined) rather than as a row affordance, and opens in a new tab with `noopener`.
                    label:
                      type: string
                      title: Label
                      description: 'The text of a `badge`, the exact state of a `status`, the field name of a `picker`, or the name of an `action`. On an icon-only `action` it is the accessible name and is expected to be a SENTENCE naming the effect, because `button` moves it into `aria-label`. On an `entries` cell: the accessible name with day, row, sum, count and "edit".'
                    tone:
                      type: string
                      enum:
                        - running
                        - attention
                        - wait
                        - critical
                        - lease
                        - idle
                        - stale
                        - offline
                        - neutral
                      title: Badge tone
                    dot:
                      type: boolean
                      title: Badge dot
                    icon:
                      type: string
                      title: Icon name
                      description: The sprite name of a `badge`'s leading icon, a `picker`'s trigger icon or an `action`'s icon. On a `picker` it is `option_picker`'s own prop — the icon sits on the trigger, which is why the field goes there and the clear/create fields go to `option_list`.
                    suffix:
                      type: string
                      title: Badge suffix
                      description: The trailing count or duration on a `badge` — "14m" beside a running state. Optional; an omitted suffix renders nothing.
                    suffix_datetime:
                      type: string
                      title: Badge suffix instant
                      description: ISO 8601 of a suffix that is a point in time; the suffix then renders as `bb_theme:time`.
                    suffix_title:
                      type: string
                      title: Badge suffix full date on hover
                    mine:
                      type: boolean
                      title: Held by the reader
                      description: 'Outlines a `badge` cell that names something belonging to the READER rather than to somebody else — a lease your own session holds. Whose, not what: the same state demands opposite responses depending on the answer, so it is data. Pairs with `tone: lease`.'
                    display_name:
                      type: string
                      title: Person name
                    initials:
                      type: string
                      title: Person initials
                    color:
                      type: string
                      title: Person colour key
                    mail:
                      type: string
                      title: Person mail
                      description: 'A `person` cell''s mail address, and the field the cell''s VARIANT is derived from: a cell handed one is the subject of its row and renders `full`, one without it is a control or a cell and renders `compact`. Optional; omitting it is how a table row asks for the compact identity.'
                    picture:
                      type: string
                      title: Person picture URL
                      description: Optional image URL for a `person` cell's mark; the initials stay the fallback.
                    image_fit:
                      type: string
                      enum:
                        - cover
                        - contain
                      title: Person picture fit
                      description: 'How the picture fills the mark (`person`''s `image_fit`): `cover` crops, `contain` centres the whole image. Default `cover`.'
                    size:
                      type: string
                      enum:
                        - sm
                        - md
                      title: Person mark size
                      description: Overrides the size derived from `mail`; a listing row's leading avatar asks for `md` without a mail.
                    value_labels:
                      type: array
                      title: Picked values
                      description: The selected values of a `picker` cell, rendered as the first plus a `+N` count.
                      items:
                        type: string
                    options:
                      type: array
                      title: Picker options
                      description: The option rows the picker offers, as plain data. The macro renders them through `option_list`, so the panel markup exists in one place only.
                      items:
                        type: object
                        properties:
                          value:
                            type: string
                          label:
                            type: string
                          selected:
                            type: boolean
                          description:
                            type: string
                    multiple:
                      type: boolean
                      title: Several values at once
                      description: 'The field a `picker` cell edits holds several values. It is carried rather than derived from how many values are picked, because `aria-multiselectable` is a statement about the FIELD: a multi-value field currently holding one value would otherwise be announced as a single choice, and a single-value field would grow checkable rows. Default `false`.'
                    searchable:
                      type: boolean
                      title: Panel search box
                      description: Forwarded to `option_picker`. Default false, so existing pickers stay a closed list.
                    selected_chips:
                      type: boolean
                      title: Removable selected chips
                      description: Opt-in. Forwards to `option_picker` so a multi-value field can show each selected identity as a chip. Default false.
                    selected:
                      type: array
                      title: Selected identities
                      description: '`{value, label}` rows for selected_chips, so a removal names the account rather than a label index.'
                      items:
                        type: object
                        properties:
                          value:
                            type: string
                          label:
                            type: string
                    autosave:
                      type: boolean
                      title: Pick saves itself
                      description: 'Forwarded to `option_picker`: a `picker` cell''s pick submits its form. Default false, so a picker writes with its form''s Save.'
                    status:
                      type: string
                      title: Field status
                      description: 'Forwarded to `option_picker`: "Saved" after this field was just written, or the error that refused it.'
                    invalid:
                      type: boolean
                      title: Refused
                      description: 'Forwarded to `option_picker`: the `status` is an error.'
                    save_state:
                      type: string
                      title: Save state
                      enum:
                        - saving
                        - saved
                        - refused
                      description: 'Forwarded to `option_picker` when set: the last write drawn as a save-status mark before `status`, which then carries a refusal''s reason.'
                    picker_id:
                      type: string
                      title: Picker id
                      description: The picker's base id, which its panel derives its own id from. One per cell — two pickers sharing an id would open together.
                    open:
                      type: boolean
                      title: Picker open
                      description: 'The panel''s open state, as a prop rather than a click: Storybook never calls `Drupal.attachBehaviors`, and a closed picker renders identically to a missing one.'
                    clearable:
                      type: boolean
                      title: The field can be emptied
                      description: 'A `picker` panel opens with a CLEAR ROW as its first option, which is the only way this design lets a field be unset — `option_list` argues it at length: the row belongs to the listbox, so "no runner" reads as a value the operator chose rather than as an absence they must produce. Without it a rail can set a field and never empty it, which is a lost capability and not a lost decoration. Declared by `option_list`, which is where the cell passes it.'
                    clear_label:
                      type: string
                      title: Clear row label
                      description: What the clear row says — "Unassigned", "No priority", "No runner", "No labels". It is per FIELD and never a generic word, because the sentence a reader picks is about that field; `option_list` falls back to `— none —` only where nothing was said.
                    creatable:
                      type: boolean
                      title: A value can be created from the panel
                      description: A `picker` panel ends with a create row — a real `<button>`, not a `role="option"`, because an action is not a selectable value. Rendered and reachable; it creates nothing until these pickers have an endpoint. Declared by `option_list`.
                    create_label:
                      type: string
                      title: Created noun
                      description: The noun the create row invites — "+ New label". Singular, and the thing being created rather than the field it goes into.
                    variant:
                      type: string
                      enum:
                        - primary
                        - neutral
                        - ghost
                        - danger
                      title: Action weight
                      description: 'An `action` cell''s weight, from `button`''s own variants. Default `ghost`: a row action is secondary to the row it sits on, and a listing where every item carries a primary-weight control emphasises nothing. `danger` is the quiet outline for an intervention on the row''s record — Cancel run on a running run.'
                    type:
                      type: string
                      enum:
                        - button
                        - submit
                      title: Action type
                      description: An `action` cell's button type. A `submit` with a `name` posts that name with the cell's `value`. Default `button`.
                    aria_label:
                      type: string
                      title: Action accessible name
                      description: 'An `action` cell''s accessible name when its label does not say enough: "Save Mon 14" for a "Save" under a day.'
                    icon_only:
                      type: boolean
                      title: Icon-only action
                      description: An `action` renders its icon alone and `button` moves the `label` into `aria-label`. This is what lets a row action be a sentence-long accessible name without printing that sentence on every item — the reason a `text` cell was the wrong answer for it.
                    name:
                      type: string
                      title: Submitted field name
                      description: 'A `picker` cell''s form field name — the key its value is POSTED under. Optional; absent, the macro derives a name from `label|lower` and renders no form control, which is right for an inert scene only. Set, `option_picker` receives it and `option_list` receives it as `input_name` too, so every option row carries a real radio (single) or checkbox (`name[]`, `multiple`) checked from `selected` — the same `name` / `name[]` input shape a `property_pill` posts, with a native `change` event for an autosaving form. The inline picker itself still writes no hidden input, so nothing posts twice. It also sets `option_list`''s `clear_control`: on a single-value field the clear row is a radio of the same name with the value "" (checked when nothing is selected), so the field can be emptied by posting; on a multi-value field the clear row unchecks every box. The accessible name keeps reading `label`.'
                    href:
                      type: string
                      title: Action address
                      description: An `action` cell's address. Optional; set, the action renders as `button`'s anchor form (`<a href>`), so it works without JavaScript — the dialog route's plain, non-wrapper URL. Absent, the action is the `<button type="button">` it always was.
                    hx:
                      type: object
                      title: Action htmx request
                      description: 'An `action` cell''s htmx request, as the attribute set a create trigger carries (`CreateActionSource`): each key that is set becomes a `data-hx-<key>` attribute on the control, so a row action can open a dialog — `get` the wrapper-format dialog URL, `target` the overlay (`#bakers-overlay`), `select` `dialog`, `swap` `innerHTML`. Normally paired with `href`. An `input` cell uses the same set on its corner entry link, paired with `url`. An `entries` cell uses it on the whole cell, paired with `url`.'
                      additionalProperties: false
                      properties:
                        get:
                          type: string
                          title: hx-get
                        target:
                          type: string
                          title: hx-target
                        select:
                          type: string
                          title: hx-select
                        swap:
                          type: string
                          title: hx-swap
                    revealed:
                      type: boolean
                      title: Revealed
                      description: A `masked` cell shows its value instead of the dots. Normally no value reaches this component at all — masking happens upstream in the formatter that reads the field, so there is nothing sensitive in the render context to leak.
                    error:
                      type: string
                      title: Input error
                      description: An `input` cell's field error, shown under the input and tied to it with aria-describedby; the input is marked invalid.
                    look:
                      type: string
                      enum:
                        - recorded
                        - proposed
                        - empty
                        - day_off
                        - error
                      title: Input look
                      description: 'What an `input` cell''s value is, drawn by its border: recorded solid, proposed dashed, empty faint, day_off faint and filled, error red and marked invalid. Proposed and day off are also said in the accessible name. Absent, the input is drawn as before. On a cell of another kind only error applies: it draws the red border around the cell. An `entries` cell draws recorded, proposed and error the same way.'
                    described_by:
                      type: string
                      title: Input described by
                      description: The `id` of the row's error line that explains an `input` cell, or any other cell with the error look.
                    hint:
                      type: string
                      title: Input hint
                      description: An `input` cell's state marker, e.g. Proposed.
                    url_label:
                      type: string
                      title: Input link label
                      description: Accessible name of an `input` cell's corner `url` icon link; defaults to Details.
                    hidden:
                      type: object
                      title: Hidden inputs
                      description: An `input` cell's hidden name => value pairs, e.g. the entry id and version a save checks for staleness.
                      additionalProperties:
                        type: string
                    time:
                      type: string
                      title: Time input
                      enum:
                        - duration
                        - clock
                      description: 'An `input` cell that takes a time typed as whole hours or H:MM. On blur a valid value is completed: `duration` rewrites a bare whole hour to H:00 (`8` → `8:00`); `clock` rewrites a bare hour or H:MM to zero-padded HH:MM (`8` → `08:00`, `8:30` → `08:30`). Other input stays as typed.'
                    autofocus:
                      type: boolean
                      title: Focus this input
                      description: An `input` cell that receives focus, e.g. the first invalid cell.
                    stored:
                      type: integer
                      title: Stored seconds
                      description: An `input` cell's stored value in seconds, the base its typed change is measured against.
                    sums:
                      type: array
                      title: Live total keys
                      description: The `sum` keys of the totals an `input` cell's typed change moves while `live_sums` is on.
                      items:
                        type: string
                    sum:
                      type: string
                      title: Live total key
                      description: A `text` cell that shows a live total; inputs naming this key move it.
                    seconds:
                      type: integer
                      title: Total base seconds
                      description: A live total `text` cell's stored seconds.
                    zero:
                      type: string
                      title: Zero text
                      description: What a `text` cell with a `sum` shows at zero, e.g. "—". Default "0:00".
                    markup:
                      type: string
                      title: Rendered markup
                      description: 'The already-rendered markup of a `rendered` cell. DECLARED `string`, BUT THE VALUE MUST BE A `MarkupInterface` OBJECT, and that pair is measured rather than stylistic. SDC''s class-type escape hatch — a prop whose `type` names a class — is TOP-LEVEL ONLY: `ComponentValidator::getClassProps()` loops `props.properties` once and never recurses, so a field at `rows[].cells.<key>.markup` cannot be typed as `MarkupInterface` at all. It does not need to be: `MarkupInterface extends \JsonSerializable` and the validator sees props through a json round-trip, so the object arrives as its string and satisfies `string`. What makes the object MANDATORY is Twig — it prints a `MarkupInterface` unescaped and exactly once, and it ESCAPES a plain string — so a caller handing over a string prints tag soup at the reader, and `|raw` on a string would be blind unescaping of content this component never inspected. A render ARRAY is rejected outright, and that rejection is load-bearing: it is what forces a Views field handler''s output to be rendered before it is mapped.'
                    datetime:
                      type: string
                      title: Machine-readable stamp
                      description: A `time` cell's ISO 8601 stamp; its `label` is the displayed text.
                    title:
                      type: string
                      title: Full date and time
                      description: A `time` cell's absolute stamp, shown on hover.
                    share:
                      type: integer
                      title: Share
                      description: 'A `meter` cell: the filled share of the bar, 0 to 100, computed by the caller. Absent, the cell shows its label alone (faint): an unknown capacity is not zero.'
                    lines:
                      type: array
                      title: Stacked lines
                      description: 'For `stack`: the cell''s lines, each a list of cells of the other kinds rendered side by side. The first line names the row (its link and badges); every further line is quieter meta.'
                      items:
                        type: array
                        items:
                          type: object
                    state:
                      type: string
                      enum:
                        - qualification
                        - plan
                        - working
                        - review
                        - done
                        - cancelled
                      title: State
                      description: 'A `state_chip` cell: the state, rendered by `bb_theme:state-chip` with the cell `label`. A `run_sign` cell uses `tone` (running|attention) and `label` and renders `bb_theme:run-sign`.'
                    outlined:
                      type: boolean
                      title: Outlined
                      description: 'A `badge` cell: passes `outlined` to the badge, for the frozen and blocked flag chips.'
                    appearance:
                      type: string
                      enum:
                        - soft
                        - outline
                        - dashed
                      title: Badge appearance
                      description: 'A `badge` cell: passes `appearance` to the badge; `outline` is the neutral run status chip of a runs table.'
                    pulse:
                      type: boolean
                      title: Badge pulse
                      description: 'A `badge` cell: passes `pulse` to the badge, the pulsing dot of a running run.'
                    placeholder:
                      type: boolean
                      title: Placeholder avatar
                      description: 'A `person` cell: the dashed empty avatar of an unassigned ticket.'
                    count:
                      type: integer
                      title: Entry count
                      description: 'An `entries` cell: how many entries `value` sums up, drawn as the bubble at the corner.'
                    identifier:
                      type: string
                      title: Identifier
                      description: 'A `text` cell: a machine name before the value in the mono face, such as the ticket key.'
              total:
                type: boolean
                title: Total row
                description: Tints the row as the total over the rows above, sticky cell included.
        caption:
          type: string
          title: Caption
          description: Names the table for assistive technology when no visible heading does. Rendered as a visually hidden `<caption>`.
      required: []
      additionalProperties: false
    slots: {}
    variants:
      - id: ticket_list
        title: Ticket list
        description: Four-column ticket listing with a long wrapping title, 76 px rows and runner status line.
      - id: run_detail
        title: Run detail
        description: Run history table with a neutral header row and one-line truncated failure text.
      - id: report
        title: Report
        description: 'Tree table of a report page: neutral header, 52 px rows, first column flush with the page edge.'
  ```

  #### Contract
  ```yaml
  outputs:
    component-yml:
      required: true
      schema:
        $ref: '#/definitions/SdcComponent'
      submission: data
      validators: []
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/components/table/table.component.yml
      glob: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/components/*/*.component.yml
    component-twig:
      required: true
      schema:
        $ref: '#/definitions/SdcTemplate'
      submission: data
      validators: []
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/components/table/table.twig
      glob: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/components/*/*.twig
    component-story:
      required: true
      schema:
        $ref: '#/definitions/SdcStory'
      submission: data
      validators: []
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/components/table/table.default.story.yml
      glob: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/components/*/*.default.story.yml
    component-js:
      required: false
      schema: {}
      submission: data
      validators: []
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/components/table/table.js
      glob: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/components/*/*.js
  ```

  #### Results
  <!-- pending -->

- [ ] create-variant-story — stat-tile-plain

  Instruction: task:create-variant-story

  #### Params
  ```yaml
  component:
    component: stat-tile
    group: Data Display
    description: 'One figure, named and attributed: a value, what it counts, and the source it is read from. The source is a required prop rather than an optional footnote because BB-333 D11 makes every figure on a dashboard name the entity and field behind it — a number whose provenance is invisible is a number nobody can check, and one of the five figures these dashboards want has no source at all yet, which only shows if every tile is asked the question. The tile knows no scope and no screen: it never resolves a query, never formats a count and never decides which window it is showing, so the same component carries a per-state count, a 24-hour total and a per-person capacity figure without a branch. The kpi size lays the same figure out as the Insights answer strip (Figma 84:226): label and info on top, value and unit, comparison chip and previous value, detail line; abbreviated values carry their exact value on hover and focus (Figma 90:1104). BAKERS-697 delta: size `plain` renders label (text-label, text-text-light), value (text-stat-value) and detail (text-meta) one under the other, with no surface, border, radius or padding, and does not print the source; provenance stays reachable through `exact`, which works as in kpi (hover, focus, Escape). default and kpi render unchanged.'
    props:
      type: object
      properties:
        value:
          type: string
          title: Value
          description: The figure itself, already formatted by the caller. A string rather than a number so a tile can read "3" or "—" or "1.4k" without the component owning a number format.
        label:
          type: string
          title: Label
          description: What the value counts. The tile's accessible name is built from label and value together.
        source:
          type: string
          title: Source
          description: Where the figure is read from — an `entity_type.field`, an endpoint, or the file whose flag decides the set. Rendered as the tile's faint footnote (BB-333 D11/C3).
        window:
          type: string
          title: Window
          description: The period the figure covers, where it has one (`last 24 h`, `rolling 30 d`). A tile that counts a present state carries none.
        tone:
          type: string
          enum:
            - neutral
            - attention
            - muted
            - critical
          title: Tone
          description: 'Optional accent on the value. Never the only carrier of meaning: the label and the value say the same thing in text, so the tile stays readable in greyscale (BB-333 C2). `muted` greys the value for a figure withheld as a small sample (shown as —). `critical` colours the value and the `detail` line of a figure that is past its limit.'
        size:
          type: string
          enum:
            - default
            - kpi
            - plain
          title: Size
          description: '`default` is the dashboard tile. `kpi` is the Insights answer-strip tile: the label with its info trigger on top, the value with its unit, the comparison chip with the previous value, and the detail line; the source moves into the info disclosure. `plain` is the figure of a report header without a surface: label, value, detail.'
          default: default
        comparison:
          type: object
          title: Comparison
          description: The same figure for the comparison period, all strings preformatted by the caller (FigureRenderer::tiles()); the tile does no arithmetic. direction picks the arrow; the delta text always names the change, so direction is never colour-only.
          properties:
            value:
              type: string
              title: Previous value
            label:
              type: string
              title: Comparison label
              description: Already prefixed, e.g. "vs. Q3 2026".
            delta:
              type: string
              title: Change
              description: e.g. "+14 %", "-9 %", "0 %", "—".
            direction:
              type: string
              enum:
                - up
                - down
                - flat
              title: Direction
            exact:
              type: string
              title: Exact previous value
              description: The unabbreviated previous value and its calculation. Shown when the value is hovered or focused, dismissed with Escape; the value becomes focusable when set.
          required:
            - value
            - label
            - delta
            - direction
        unit:
          type: string
          title: Unit
          description: What the value is counted in, set beside it in the kpi layout (`closed`, `tokens`, `of 5, job rating`).
        detail:
          type: string
          title: Detail
          description: One preformatted line under the comparison in the kpi layout, e.g. `236 created · backlog +22` or `n = 3 closed tickets · needs 5`.
        info:
          type: string
          title: Info
          description: What the figure counts, behind a focusable info trigger beside the label; shown on hover and on keyboard focus, and the trigger's accessible description.
        exact:
          type: string
          title: Exact value
          description: The unabbreviated value and its calculation, e.g. `28,412,553,104 tokens — Sum of run tokens by run start, UTC`. Shown when the value is hovered or focused; the value becomes focusable when set.
        detail_exact:
          type: string
          title: Exact detail value
          description: The unabbreviated figure in the detail line and its calculation, e.g. `132,768,940 tokens per closed ticket — Run tokens ÷ closed tickets`. Shown when the value is hovered or focused, dismissed with Escape; the value becomes focusable when set.
        grouped:
          type: boolean
          title: Tile of a band
          description: 'Drops the tile''s own surface, border and radius, for a tile inside a band that draws one border and the dividers between its tiles (zone `direction: band`).'
          default: false
        url:
          type: string
          title: Link
          description: Where the figure leads, such as the Board filtered to the unhealthy tickets. The whole tile becomes the link target through a stretched anchor named after the figure; the info and exact-value triggers stay reachable above it.
      required:
        - value
        - label
        - source
      additionalProperties: false
    slots: {}
  variant:
    id: plain
    title: Plain
    description: 'A figure of a report header: label, value and detail without a surface.'
  ```

  #### Contract
  ```yaml
  outputs:
    variant-story:
      required: true
      schema:
        $ref: '#/definitions/SdcStory'
      submission: data
      validators: []
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/components/stat-tile/stat-tile.plain.story.yml
      glob: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/components/*/*.!(default).story.yml
  ```

  #### Results
  <!-- pending -->

- [ ] create-variant-story — table-report

  Instruction: task:create-variant-story

  #### Params
  ```yaml
  component:
    component: table
    group: Data Display
    description: |-
      A listing WITH COLUMNS, and it owns its rows. `columns` is the ordered column set and `rows` is the data; a `<td>` is emitted per COLUMN and addressed by that column's `key`, so a row cannot carry a cell for a column that does not exist and a column with no cell renders an empty `<td>` instead of shifting every value one place left. That keying is the whole point: it is what a container of rendered row components could never do, and it is why three headers over nine cells is no longer expressible. A header cell may be SORTABLE, which is what makes this a table rather than a list with lines: the cell then carries `aria-sort` and its label becomes the link that re-sorts, the shape Drupal's own views-view-table renders. A Drupal view drives this through `click_sort_column` on the field, so the affordance belongs to the header — it never belonged to a row. `rows` is a PROP and not a slot because a cell is plain data: a slot is how the previous architecture injected an already-rendered row. A cell is rendered by the `cell()` macro this template declares, which `list` imports, so a badge in a table cell and a badge in a list item are one code path and not two that agree. THE MACRO IS ALSO REACHABLE FROM PHP by component id, which is what lets a Drupal field formatter produce a cell face without a second copy of it. EVERY TABLE VIEW IN THIS THEME BINDS THIS COMPONENT, and it binds it from ONE GLOBAL style template — `views-view-table.html.twig`, with no per-view suffix — which maps Views' own `header` onto `columns` and each row's rendered field output onto a `rendered` cell keyed by the field id. So a table view gets this component by existing: the ticket list's nine real Views fields and the delivered team members screen arrive here through the same file, and there is NO PER-VIEW PHP AT ALL — no preprocess hook, and nothing to alter per view. What that template cannot derive from Views' variables it asks of the ROW ENTITY, AND IT ASKS WITHOUT AN INTERFACE: this sentence named `BbTableRowInterface` until 2026-09-04 and that class is DELETED — the human's instruction was that it "must be gone" and `TableRowFaceTest` fails if it returns. The binding asks the entity for its phase and lets `|default('')` absorb a missing method, so an entity that cannot answer declines and declining needs no contract. That is why the team screen's `og_membership` rows render with no accent while a ticket's rows carry one, from one template. The ROW TARGET went with the interface: no view fills `url` any more, measured before deleting the ask — nothing in this theme read `data-row-url` except the tests asserting it. That absence of a per-view seam is the property worth stating in the component rather than only in the binding, because it is exactly what a later “just add a preprocess” would quietly destroy while every gate stayed green. PHONE DELTA (BAKERS-57): The exact-value tooltip is removed from layout at rest (hidden unless hovered or focused; !hidden while dismissed), so it no longer widens a 390px page; hover/focus/Escape behaviour unchanged. PHONE TOUCH DELTA (BAKERS-57, AC-15): below md, a `link` cell anchor and the timesheet input cell's Details link measure at least the `touch` size (44px) in both dimensions; the Details link leaves the input's corner and sits below the input instead. md and up are unchanged, so the 36px `md` row of My time holds. PHONE TOUCH DELTA (AC-15): below md, a sortable header link, a linked badge chip and any link a formatter puts in a `rendered` cell also measure at least the `touch` size (44px); a `contents` wrapper around `rendered` markup carries that rule and keeps the cell layout; md and up are unchanged. PHONE TOUCH DELTA (AC-15): below md, the tree disclosure link is the `touch` size (44px) and its placeholder as wide, so row names stay aligned; md and up are unchanged. PHONE TOUCH DELTA (AC-15): the `rendered` cell touch rule addresses only direct-child links (`[&>a]`), so the prose selectors stay with rich-text and a nested formatter markup keeps its own layout; md and up are unchanged.
      BAKERS-520 delta: Listing `lg` rows: the row_header (title) cell wraps and is clamped to 2 lines (`line-clamp-2`, `whitespace-normal`, `min-w-0`), never `whitespace-nowrap`; other listing cells may stay nowrap. The table fits its container: no horizontal scroll at a 1321 px content width (table-layout with a flexible title column, fixed State/Assignee/Updated widths). `lg` row height 76 px (`py-3`, title 15/22 semibold + one 13 px meta line). Runner sub-line: mono runner name, then " · " and the status in `text-run-attention` (stalled/offline/failed). `run_detail` variant: header row neutral (`bg-transparent`, bottom hairline, meta-coloured 13 px labels, no `bg-app`); the detail (failure) line is one line, `truncate`, full text in `title`.

      BAKERS-697 delta: variant `report`: neutral header row like run_detail (no bg-app, `border-border` rule), body rows `h-13 py-0`, first column without left padding in header and body; below md its row-header cell is `static`, not sticky, so the name column never covers the figures while the table scrolls in its own container. New optional props `caption`, row `total` (bg-app on the row and its sticky cell), badge `size` and `outlined`, cell `identifier` (font-mono text-data text-text-light, a text space before the value). A caller that passes none of them renders byte-identical markup.
    props:
      type: object
      properties:
        live_sums:
          type: boolean
          title: Live sums
          description: 'Totals follow typing: `text` cells with a `sum` show their `seconds` plus every change typed into the `input` cells naming that key, before the form is saved. For an editable timesheet.'
        stack:
          type: boolean
          title: Stack below lg
          description: 'Below `lg` every row becomes a wrapping line: the row header on its own line, no longer sticky, and each non-empty value after it with its column label; the header row is visually hidden but kept for assistive technology. For a sheet whose columns cannot fit a phone (Submission review). From `lg` up the table is unchanged. Not with column `actions`: the hidden header would hide them, so such a table scrolls.'
        columns:
          type: array
          title: Columns
          description: 'The column set, in render order. It replaces the old `headers` array, and the difference is the `key`: a header without one cannot be keyed against a cell, which is how a three-column table came to render nine-cell rows. The columns are the TABLE''S order — a row does not get to choose one.'
          items:
            type: object
            properties:
              key:
                type: string
                title: Column key
                description: The key a row addresses this column's cell by. Unique within the column set; a row's `cells` map is keyed by it.
              label:
                type: string
                title: Header label
                description: The header text. An action column carries an empty label, like every other action column here.
              sort:
                type: string
                enum:
                  - none
                  - asc
                  - desc
                title: Sort state
                description: Present on a SORTABLE column, absent on one that cannot be sorted — never `none` as a way of saying "not sortable", which would render a sort link that sorts nothing. `none` means this column can be sorted and currently is not; `asc`/`desc` mean it is the column the list is ordered by. Rendered as `aria-sort` on the cell, so the state is readable without seeing the indicator.
              url:
                type: string
                title: Sort URL
                description: Where the header link points — the query the view re-sorts with. A Drupal view supplies it; in the designbook it is a rendered, reachable, inert href like every other action here.
              num:
                type: boolean
                title: Numeric
                description: Right-aligned and tabular, for a column of numbers or durations that is read down rather than across.
              sublabel:
                type: string
                title: Header sublabel
                description: 'A second header line under `label`, aligned like the column: the recorded total of a day above that day''s hours in a week grid. Absent renders the label alone, as before.'
              sublabel_note:
                type: string
                title: Sublabel note
                description: Regular-weight text after `sublabel`, e.g. "of 8:00".
              sum:
                type: string
                title: Live sum of the sublabel
                description: 'With `live_sums`: the total key `sublabel` shows while the reader types.'
              seconds:
                type: integer
                title: Sublabel seconds
                description: Stored seconds behind `sublabel`, the base of `sum`.
              zero:
                type: string
                title: Zero text
                description: What a live sublabel shows at zero, e.g. "—" on a day off. Default "0:00".
              note:
                type: string
                title: Header note
                description: One more quiet header line, e.g. "4:45 proposed".
              note_value:
                type: string
                title: Note value
                description: A duration before `note`, e.g. "4:45" before "proposed".
              note_sum:
                type: string
                title: Live sum of the note
                description: The total key `note_value` shows.
              note_seconds:
                type: integer
                title: Note seconds
                description: Stored seconds behind `note_value`.
              current:
                type: boolean
                title: Current column
                description: A dot before the label, announced as "Today".
              actions:
                type: array
                title: Header actions
                description: '`action` cells under the header lines, such as Save and Discard of a day. Not with `stack`: its header is hidden below lg.'
                items:
                  type: object
              row_header:
                type: boolean
                title: Row header
                description: The column whose cell names its row, such as the person or project of a week grid. Its body cell renders as a row header (`<th scope="row">`), so a screen reader announces every other cell of the row with it, and it stays in view at the left edge when the table scrolls sideways.
              fit:
                type: boolean
                title: Fit content
                description: The column takes only its content width (the 40 px run-sign column); the other columns share the rest.
        row_height:
          type: string
          enum:
            - default
            - md
            - lg
          title: Row height
          description: Height of a single-line body row. `default` is the `row` token (34px) every table has had; `md` is the dense data-table row (36px) of a timesheet such as My time. Cozy density adds 6px to each. Absent means `default`, so no existing table changes. `lg` is the 76 px listing row of the ticket list (BAKERS-466), with 32 px content margin; below `md` it shows only its first two columns and lets the row header wrap.
        rows:
          type: array
          title: Rows
          description: The rows, as DATA. Each row is an optional link target, an optional status accent and a map of cells keyed by column key — never a rendered row, which is what the removed `body` slot used to take.
          items:
            type: object
            properties:
              url:
                type: string
                title: Row target
                description: 'Where this row points, carried as `data-row-url` on the `<tr>` rather than rendered as an anchor: a `<tr>` cannot be wrapped in a link, and inventing one inside a cell would add a `<td>` no column asked for. NO CALLER IN THE PRODUCT FILLS IT, and that is the state of it rather than a defect. `views-view-table.html.twig` used to ask the row entity for a target through `BbTableRowInterface`; the interface is deleted and the ask went with it, measured first — no JavaScript and no CSS in this theme read the attribute, and its only readers were the tests asserting it. The prop stays because the component''s contract is not the binding''s: hand a row a `url` and the attribute is still emitted, which `table.delivery.story.yml` and `table.unassigned.story.yml` show. The VISIBLE affordance of a row remains a `link` cell in a column of its own, which is what every live surface uses.'
              accent:
                type: string
                enum:
                  - running
                  - attention
                  - wait
                  - critical
                  - idle
                title: Status accent
                description: The leading status rail on the row's first cell. `wait` and `critical` additionally tint the whole row, because a thing that needs a person is the one state the deleted row components made loud, and the tint is what a `wait` or `critical` badge's `-ink` colour is legible against.
              depth:
                type: integer
                minimum: 0
                maximum: 3
                title: Tree depth
                description: 'Makes the row a TREE ROW: its row-header cell is indented one step per level (0 is the top) and reserves a disclosure slot, so the names of rows with and without children line up. Absent on an ordinary table, which then renders exactly as before.'
              disclosure:
                type: object
                title: Disclosure
                description: 'A tree row with children: a chevron link before the row name that shows or hides them. It is a plain link to `href` — the page keeps which rows are open in the address — so it works without script; `expanded` sets `aria-expanded` and the "Expand"/"Collapse" accessible name.'
                properties:
                  href:
                    type: string
                    title: Toggle URL
                  expanded:
                    type: boolean
                    title: Expanded
              detail:
                type: string
                title: Detail line
                description: One mono line in the critical colour beneath the row, spanning every column, e.g. the failure of a run.
              errors:
                type: array
                title: Error lines
                description: One line per error beneath the row, spanning every column. An `input` cell names its line through `described_by`.
                items:
                  type: object
                  properties:
                    id:
                      type: string
                      title: Element ID
                    text:
                      type: string
                      title: Error text
                  required:
                    - id
                    - text
              group:
                type: string
                title: Group name
                description: Makes the row a quiet heading over the rows after it, across the full width. Its other keys are ignored.
              badges:
                type: array
                title: Name badges
                description: Badges after a tree row's name, such as "default account". Only a tree row (`depth` set) renders them.
                items:
                  type: object
                  properties:
                    label:
                      type: string
                      title: Label
                    tone:
                      type: string
                      title: Badge tone
                    size:
                      type: string
                      enum:
                        - md
                        - lg
                      title: Badge size
                      description: Forwarded to `badge`. Default `md`.
                    outlined:
                      type: boolean
                      title: Badge outlined
                      description: 'Forwarded to `badge`; with `size: lg` a hairline pill.'
              cells:
                type: object
                title: Cells
                description: 'The row''s values, keyed by column key. A cell is plain data with a `kind` — `text` | `mono` | `link` | `badge` | `person` | `picker` | `masked` | `action` | `rendered` | `status` — and one macro renders all ten. An unknown or absent `kind` renders the value as plain text, so a mapping mistake shows up as unstyled content rather than as an empty cell; plain text keeps its value''s line breaks. A value shape the kinds cannot express is the signal to add a new kind DELIBERATELY, never to reintroduce a slot — and that rule has now been exercised twice. `action` was the eighth: the first seven all render a value the record HOLDS, none of them was a control, and a row action had nowhere to go. `rendered` is the ninth, and it arrived when the ticket list was bound through core''s own `table` views style over nine real Views FIELDS, each rendering itself through its own formatter — so what reaches the cell is markup another layer already produced and whose face this component did not decide. A slot would be the wrong answer for it for the same reason it was the wrong answer for a row: a slot lets a caller inject a whole `<td>` and escape the keying this container exists to enforce, while a `rendered` cell is still ADDRESSED BY ITS COLUMN and still emits exactly the one `<td>` that column asked for. SIX OF A CELL''S FIELDS ARE OPTIONAL STRINGS the macro hands straight to a composed component — `icon`, `suffix`, `mail`, `clear_label`, `create_label` and `picker_id`. Omitting any of them is legal and renders nothing: `cell()` passes an empty string rather than the NULL a composed component types as a string and core''s validator rejects. The `bare` story is what covers that, because a guard nothing renders is closed but not covered. `meter` is a load against a capacity (BAKERS-55 Active runners): a 120 px bar filled to `share` and the caller''s `label` ("2 / 3 tickets"); without `share` only the label ("Unknown capacity"). `stack` is the eleventh: several facts of one column on lines of their own, such as a ticket''s title and stall badge above its identifier, owner and runs. Each part is a cell of another kind, so a stack adds layout and no new face.'
                additionalProperties:
                  type: object
                  properties:
                    kind:
                      type: string
                      enum:
                        - text
                        - mono
                        - link
                        - badge
                        - person
                        - picker
                        - masked
                        - action
                        - rendered
                        - time
                        - status
                        - input
                        - meter
                        - stack
                        - run_sign
                        - state_chip
                        - entries
                      title: Cell kind
                    value:
                      type: string
                      title: Value
                      description: The value of a `text`, `mono`, `link` or `masked` cell.
                    exact:
                      type: string
                      title: Exact value
                      description: 'A `text` cell whose value is abbreviated: the unabbreviated value and its calculation. Shown when the value is hovered or focused, dismissed with Escape; the value becomes focusable when set. On an `entries` cell: the tooltip line, e.g. "2 entries · 0:45 + 0:15 · click to edit".'
                    working:
                      type: boolean
                      title: Working
                      description: 'A `status` cell: TRUE draws a filled disc (the row is in working), FALSE or absent draws an empty dashed ring. The cell''s `label` (the exact state) is its tooltip and accessible name. The rail, not this glyph, carries occupancy and review.'
                    name_hidden:
                      type: boolean
                      title: Name hidden
                      description: A `person` cell rendered as the circle alone, e.g. a list row's right-hand assignee. The `display_name` becomes the tooltip and the accessible name instead of visible text. Ignored when `mail` makes the cell a full identity.
                    emphasis:
                      type: string
                      enum:
                        - default
                        - faint
                        - strong
                        - critical
                      title: Text emphasis
                      description: The three emphases the five deleted row templates carried between them, for `text` cells.
                    url:
                      type: string
                      title: Link target
                      description: 'The address of a `link` cell, or — on a `badge` cell — what makes the badge a LINKED CHIP: the badge is wrapped in an anchor to this address (focus ring on the pill, dimmed on hover). Related tickets render this way, one `badge` cell per ticket with `mono: true` and `tone: neutral`, so the chips wrap side by side. Without it a badge is not a link. `full_load` applies to both.'
                    mono:
                      type: boolean
                      title: Monospaced
                      description: 'A `link` or a `badge` whose text is a machine name — an identifier, a branch, a key, the machine holding a lease. The face is the information: it says the string is to be matched character by character rather than read.'
                    sizer:
                      type: string
                      title: Badge width of
                      description: 'A `badge` cell''s `sizer`: text the badge is at least as wide as, so chips given the longest label share one width.'
                    full_load:
                      type: boolean
                      title: Full document load
                      description: 'A `link` or `action` cell whose target must be reached as a WHOLE DOCUMENT rather than swapped in, emitted as `data-hx-boost="false"` on the anchor. It is for a link that points at a FORM PAGE inside a boosted island: an island fragment does not run the response pipeline that replaces a form''s `#action` placeholder, so a boosted navigation would render the form with an unreplaced `form_action_p_…` action that posts to a 404. The joinable row on the workspace overview is the case — it links to the join confirm form. Omitted or false keeps the row inside the island''s boosted navigation, which is right for every link that targets another rendered row rather than a form. An `action` that downloads a file, such as a run''s Log, sets it too: a boosted request would swap the file into the island instead of saving it.'
                    external:
                      type: boolean
                      title: External address
                      description: A `link` cell whose target lies outside bakers.build — a preview or tunnel address an addon reports. It reads as a link in prose (`text-link`, underlined) rather than as a row affordance, and opens in a new tab with `noopener`.
                    label:
                      type: string
                      title: Label
                      description: 'The text of a `badge`, the exact state of a `status`, the field name of a `picker`, or the name of an `action`. On an icon-only `action` it is the accessible name and is expected to be a SENTENCE naming the effect, because `button` moves it into `aria-label`. On an `entries` cell: the accessible name with day, row, sum, count and "edit".'
                    tone:
                      type: string
                      enum:
                        - running
                        - attention
                        - wait
                        - critical
                        - lease
                        - idle
                        - stale
                        - offline
                        - neutral
                      title: Badge tone
                    dot:
                      type: boolean
                      title: Badge dot
                    icon:
                      type: string
                      title: Icon name
                      description: The sprite name of a `badge`'s leading icon, a `picker`'s trigger icon or an `action`'s icon. On a `picker` it is `option_picker`'s own prop — the icon sits on the trigger, which is why the field goes there and the clear/create fields go to `option_list`.
                    suffix:
                      type: string
                      title: Badge suffix
                      description: The trailing count or duration on a `badge` — "14m" beside a running state. Optional; an omitted suffix renders nothing.
                    suffix_datetime:
                      type: string
                      title: Badge suffix instant
                      description: ISO 8601 of a suffix that is a point in time; the suffix then renders as `bb_theme:time`.
                    suffix_title:
                      type: string
                      title: Badge suffix full date on hover
                    mine:
                      type: boolean
                      title: Held by the reader
                      description: 'Outlines a `badge` cell that names something belonging to the READER rather than to somebody else — a lease your own session holds. Whose, not what: the same state demands opposite responses depending on the answer, so it is data. Pairs with `tone: lease`.'
                    display_name:
                      type: string
                      title: Person name
                    initials:
                      type: string
                      title: Person initials
                    color:
                      type: string
                      title: Person colour key
                    mail:
                      type: string
                      title: Person mail
                      description: 'A `person` cell''s mail address, and the field the cell''s VARIANT is derived from: a cell handed one is the subject of its row and renders `full`, one without it is a control or a cell and renders `compact`. Optional; omitting it is how a table row asks for the compact identity.'
                    picture:
                      type: string
                      title: Person picture URL
                      description: Optional image URL for a `person` cell's mark; the initials stay the fallback.
                    image_fit:
                      type: string
                      enum:
                        - cover
                        - contain
                      title: Person picture fit
                      description: 'How the picture fills the mark (`person`''s `image_fit`): `cover` crops, `contain` centres the whole image. Default `cover`.'
                    size:
                      type: string
                      enum:
                        - sm
                        - md
                      title: Person mark size
                      description: Overrides the size derived from `mail`; a listing row's leading avatar asks for `md` without a mail.
                    value_labels:
                      type: array
                      title: Picked values
                      description: The selected values of a `picker` cell, rendered as the first plus a `+N` count.
                      items:
                        type: string
                    options:
                      type: array
                      title: Picker options
                      description: The option rows the picker offers, as plain data. The macro renders them through `option_list`, so the panel markup exists in one place only.
                      items:
                        type: object
                        properties:
                          value:
                            type: string
                          label:
                            type: string
                          selected:
                            type: boolean
                          description:
                            type: string
                    multiple:
                      type: boolean
                      title: Several values at once
                      description: 'The field a `picker` cell edits holds several values. It is carried rather than derived from how many values are picked, because `aria-multiselectable` is a statement about the FIELD: a multi-value field currently holding one value would otherwise be announced as a single choice, and a single-value field would grow checkable rows. Default `false`.'
                    searchable:
                      type: boolean
                      title: Panel search box
                      description: Forwarded to `option_picker`. Default false, so existing pickers stay a closed list.
                    selected_chips:
                      type: boolean
                      title: Removable selected chips
                      description: Opt-in. Forwards to `option_picker` so a multi-value field can show each selected identity as a chip. Default false.
                    selected:
                      type: array
                      title: Selected identities
                      description: '`{value, label}` rows for selected_chips, so a removal names the account rather than a label index.'
                      items:
                        type: object
                        properties:
                          value:
                            type: string
                          label:
                            type: string
                    autosave:
                      type: boolean
                      title: Pick saves itself
                      description: 'Forwarded to `option_picker`: a `picker` cell''s pick submits its form. Default false, so a picker writes with its form''s Save.'
                    status:
                      type: string
                      title: Field status
                      description: 'Forwarded to `option_picker`: "Saved" after this field was just written, or the error that refused it.'
                    invalid:
                      type: boolean
                      title: Refused
                      description: 'Forwarded to `option_picker`: the `status` is an error.'
                    save_state:
                      type: string
                      title: Save state
                      enum:
                        - saving
                        - saved
                        - refused
                      description: 'Forwarded to `option_picker` when set: the last write drawn as a save-status mark before `status`, which then carries a refusal''s reason.'
                    picker_id:
                      type: string
                      title: Picker id
                      description: The picker's base id, which its panel derives its own id from. One per cell — two pickers sharing an id would open together.
                    open:
                      type: boolean
                      title: Picker open
                      description: 'The panel''s open state, as a prop rather than a click: Storybook never calls `Drupal.attachBehaviors`, and a closed picker renders identically to a missing one.'
                    clearable:
                      type: boolean
                      title: The field can be emptied
                      description: 'A `picker` panel opens with a CLEAR ROW as its first option, which is the only way this design lets a field be unset — `option_list` argues it at length: the row belongs to the listbox, so "no runner" reads as a value the operator chose rather than as an absence they must produce. Without it a rail can set a field and never empty it, which is a lost capability and not a lost decoration. Declared by `option_list`, which is where the cell passes it.'
                    clear_label:
                      type: string
                      title: Clear row label
                      description: What the clear row says — "Unassigned", "No priority", "No runner", "No labels". It is per FIELD and never a generic word, because the sentence a reader picks is about that field; `option_list` falls back to `— none —` only where nothing was said.
                    creatable:
                      type: boolean
                      title: A value can be created from the panel
                      description: A `picker` panel ends with a create row — a real `<button>`, not a `role="option"`, because an action is not a selectable value. Rendered and reachable; it creates nothing until these pickers have an endpoint. Declared by `option_list`.
                    create_label:
                      type: string
                      title: Created noun
                      description: The noun the create row invites — "+ New label". Singular, and the thing being created rather than the field it goes into.
                    variant:
                      type: string
                      enum:
                        - primary
                        - neutral
                        - ghost
                        - danger
                      title: Action weight
                      description: 'An `action` cell''s weight, from `button`''s own variants. Default `ghost`: a row action is secondary to the row it sits on, and a listing where every item carries a primary-weight control emphasises nothing. `danger` is the quiet outline for an intervention on the row''s record — Cancel run on a running run.'
                    type:
                      type: string
                      enum:
                        - button
                        - submit
                      title: Action type
                      description: An `action` cell's button type. A `submit` with a `name` posts that name with the cell's `value`. Default `button`.
                    aria_label:
                      type: string
                      title: Action accessible name
                      description: 'An `action` cell''s accessible name when its label does not say enough: "Save Mon 14" for a "Save" under a day.'
                    icon_only:
                      type: boolean
                      title: Icon-only action
                      description: An `action` renders its icon alone and `button` moves the `label` into `aria-label`. This is what lets a row action be a sentence-long accessible name without printing that sentence on every item — the reason a `text` cell was the wrong answer for it.
                    name:
                      type: string
                      title: Submitted field name
                      description: 'A `picker` cell''s form field name — the key its value is POSTED under. Optional; absent, the macro derives a name from `label|lower` and renders no form control, which is right for an inert scene only. Set, `option_picker` receives it and `option_list` receives it as `input_name` too, so every option row carries a real radio (single) or checkbox (`name[]`, `multiple`) checked from `selected` — the same `name` / `name[]` input shape a `property_pill` posts, with a native `change` event for an autosaving form. The inline picker itself still writes no hidden input, so nothing posts twice. It also sets `option_list`''s `clear_control`: on a single-value field the clear row is a radio of the same name with the value "" (checked when nothing is selected), so the field can be emptied by posting; on a multi-value field the clear row unchecks every box. The accessible name keeps reading `label`.'
                    href:
                      type: string
                      title: Action address
                      description: An `action` cell's address. Optional; set, the action renders as `button`'s anchor form (`<a href>`), so it works without JavaScript — the dialog route's plain, non-wrapper URL. Absent, the action is the `<button type="button">` it always was.
                    hx:
                      type: object
                      title: Action htmx request
                      description: 'An `action` cell''s htmx request, as the attribute set a create trigger carries (`CreateActionSource`): each key that is set becomes a `data-hx-<key>` attribute on the control, so a row action can open a dialog — `get` the wrapper-format dialog URL, `target` the overlay (`#bakers-overlay`), `select` `dialog`, `swap` `innerHTML`. Normally paired with `href`. An `input` cell uses the same set on its corner entry link, paired with `url`. An `entries` cell uses it on the whole cell, paired with `url`.'
                      additionalProperties: false
                      properties:
                        get:
                          type: string
                          title: hx-get
                        target:
                          type: string
                          title: hx-target
                        select:
                          type: string
                          title: hx-select
                        swap:
                          type: string
                          title: hx-swap
                    revealed:
                      type: boolean
                      title: Revealed
                      description: A `masked` cell shows its value instead of the dots. Normally no value reaches this component at all — masking happens upstream in the formatter that reads the field, so there is nothing sensitive in the render context to leak.
                    error:
                      type: string
                      title: Input error
                      description: An `input` cell's field error, shown under the input and tied to it with aria-describedby; the input is marked invalid.
                    look:
                      type: string
                      enum:
                        - recorded
                        - proposed
                        - empty
                        - day_off
                        - error
                      title: Input look
                      description: 'What an `input` cell''s value is, drawn by its border: recorded solid, proposed dashed, empty faint, day_off faint and filled, error red and marked invalid. Proposed and day off are also said in the accessible name. Absent, the input is drawn as before. On a cell of another kind only error applies: it draws the red border around the cell. An `entries` cell draws recorded, proposed and error the same way.'
                    described_by:
                      type: string
                      title: Input described by
                      description: The `id` of the row's error line that explains an `input` cell, or any other cell with the error look.
                    hint:
                      type: string
                      title: Input hint
                      description: An `input` cell's state marker, e.g. Proposed.
                    url_label:
                      type: string
                      title: Input link label
                      description: Accessible name of an `input` cell's corner `url` icon link; defaults to Details.
                    hidden:
                      type: object
                      title: Hidden inputs
                      description: An `input` cell's hidden name => value pairs, e.g. the entry id and version a save checks for staleness.
                      additionalProperties:
                        type: string
                    time:
                      type: string
                      title: Time input
                      enum:
                        - duration
                        - clock
                      description: 'An `input` cell that takes a time typed as whole hours or H:MM. On blur a valid value is completed: `duration` rewrites a bare whole hour to H:00 (`8` → `8:00`); `clock` rewrites a bare hour or H:MM to zero-padded HH:MM (`8` → `08:00`, `8:30` → `08:30`). Other input stays as typed.'
                    autofocus:
                      type: boolean
                      title: Focus this input
                      description: An `input` cell that receives focus, e.g. the first invalid cell.
                    stored:
                      type: integer
                      title: Stored seconds
                      description: An `input` cell's stored value in seconds, the base its typed change is measured against.
                    sums:
                      type: array
                      title: Live total keys
                      description: The `sum` keys of the totals an `input` cell's typed change moves while `live_sums` is on.
                      items:
                        type: string
                    sum:
                      type: string
                      title: Live total key
                      description: A `text` cell that shows a live total; inputs naming this key move it.
                    seconds:
                      type: integer
                      title: Total base seconds
                      description: A live total `text` cell's stored seconds.
                    zero:
                      type: string
                      title: Zero text
                      description: What a `text` cell with a `sum` shows at zero, e.g. "—". Default "0:00".
                    markup:
                      type: string
                      title: Rendered markup
                      description: 'The already-rendered markup of a `rendered` cell. DECLARED `string`, BUT THE VALUE MUST BE A `MarkupInterface` OBJECT, and that pair is measured rather than stylistic. SDC''s class-type escape hatch — a prop whose `type` names a class — is TOP-LEVEL ONLY: `ComponentValidator::getClassProps()` loops `props.properties` once and never recurses, so a field at `rows[].cells.<key>.markup` cannot be typed as `MarkupInterface` at all. It does not need to be: `MarkupInterface extends \JsonSerializable` and the validator sees props through a json round-trip, so the object arrives as its string and satisfies `string`. What makes the object MANDATORY is Twig — it prints a `MarkupInterface` unescaped and exactly once, and it ESCAPES a plain string — so a caller handing over a string prints tag soup at the reader, and `|raw` on a string would be blind unescaping of content this component never inspected. A render ARRAY is rejected outright, and that rejection is load-bearing: it is what forces a Views field handler''s output to be rendered before it is mapped.'
                    datetime:
                      type: string
                      title: Machine-readable stamp
                      description: A `time` cell's ISO 8601 stamp; its `label` is the displayed text.
                    title:
                      type: string
                      title: Full date and time
                      description: A `time` cell's absolute stamp, shown on hover.
                    share:
                      type: integer
                      title: Share
                      description: 'A `meter` cell: the filled share of the bar, 0 to 100, computed by the caller. Absent, the cell shows its label alone (faint): an unknown capacity is not zero.'
                    lines:
                      type: array
                      title: Stacked lines
                      description: 'For `stack`: the cell''s lines, each a list of cells of the other kinds rendered side by side. The first line names the row (its link and badges); every further line is quieter meta.'
                      items:
                        type: array
                        items:
                          type: object
                    state:
                      type: string
                      enum:
                        - qualification
                        - plan
                        - working
                        - review
                        - done
                        - cancelled
                      title: State
                      description: 'A `state_chip` cell: the state, rendered by `bb_theme:state-chip` with the cell `label`. A `run_sign` cell uses `tone` (running|attention) and `label` and renders `bb_theme:run-sign`.'
                    outlined:
                      type: boolean
                      title: Outlined
                      description: 'A `badge` cell: passes `outlined` to the badge, for the frozen and blocked flag chips.'
                    appearance:
                      type: string
                      enum:
                        - soft
                        - outline
                        - dashed
                      title: Badge appearance
                      description: 'A `badge` cell: passes `appearance` to the badge; `outline` is the neutral run status chip of a runs table.'
                    pulse:
                      type: boolean
                      title: Badge pulse
                      description: 'A `badge` cell: passes `pulse` to the badge, the pulsing dot of a running run.'
                    placeholder:
                      type: boolean
                      title: Placeholder avatar
                      description: 'A `person` cell: the dashed empty avatar of an unassigned ticket.'
                    count:
                      type: integer
                      title: Entry count
                      description: 'An `entries` cell: how many entries `value` sums up, drawn as the bubble at the corner.'
                    identifier:
                      type: string
                      title: Identifier
                      description: 'A `text` cell: a machine name before the value in the mono face, such as the ticket key.'
              total:
                type: boolean
                title: Total row
                description: Tints the row as the total over the rows above, sticky cell included.
        caption:
          type: string
          title: Caption
          description: Names the table for assistive technology when no visible heading does. Rendered as a visually hidden `<caption>`.
      required: []
      additionalProperties: false
    slots: {}
    variants:
      - id: ticket_list
        title: Ticket list
        description: Four-column ticket listing with a long wrapping title, 76 px rows and runner status line.
      - id: run_detail
        title: Run detail
        description: Run history table with a neutral header row and one-line truncated failure text.
      - id: report
        title: Report
        description: 'Tree table of a report page: neutral header, 52 px rows, first column flush with the page edge.'
  variant:
    id: report
    title: Report
    description: 'The billing report: open account, project and ticket rows, outlined type badges, a missing external ID, the "more tickets" row and the tinted total.'
  ```

  #### Contract
  ```yaml
  outputs:
    variant-story:
      required: true
      schema:
        $ref: '#/definitions/SdcStory'
      submission: data
      validators: []
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/components/table/table.report.story.yml
      glob: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/components/*/*.!(default).story.yml
  ```

  #### Results
  <!-- pending -->

### Step: refresh-components
Context: [ctx:cli-surface, ctx:variant-transport, ctx:typed-component-boundary, ctx:component-contract-index, ctx:sdc-components]

- [ ] refresh-components — stat-tile and table

  Instruction: task:refresh-components

  #### Params
  ```yaml
  command: npx storybook build --output-dir storybook-static
  cwd: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme
  index_url: http://localhost:6006/index.json
  story_ids:
    - bb-theme-data-display-stat-tile--default
    - bb-theme-data-display-stat-tile--kpi
    - bb-theme-data-display-stat-tile--kpi-exact
    - bb-theme-data-display-stat-tile--plain
    - bb-theme-data-display-table--default
    - bb-theme-data-display-table--tree
    - bb-theme-data-display-table--run-detail
    - bb-theme-data-display-table--ticket-list
    - bb-theme-data-display-table--timesheet
    - bb-theme-data-display-table--report
  ```

  #### Contract
  ```yaml
  outputs:
    build:
      required: true
      schema:
        $ref: '#/definitions/StorybookBuild'
      submission: data
      validators: []
    index:
      required: true
      schema:
        $ref: '#/definitions/StorybookIndex'
      submission: data
      validators: []
  ```

  #### Results
  <!-- pending -->

### Step: create-scene-file
Context: [ctx:cli-surface, ctx:theme-2, ctx:variant-transport, ctx:typed-component-boundary, ctx:scenes-constraints, ctx:scenes-constraints-2, ctx:theme-surfaces, ctx:media-image-styles, ctx:form-modes, ctx:field-type-constraints, ctx:drupal-views, ctx:drupal-config, ctx:block-decision, ctx:image_style, ctx:view, ctx:taxonomy_term, ctx:node, ctx:media, ctx:field-types, ctx:block_plugin]

- [ ] create-scene-file — insights

  Instruction: task:create-scene-file

  #### Params
  ```yaml
  section:
    id: insights
    title: Insights
    group: Designbook/Sections/Insights
    status: in-progress
    order: 4
    description: '**Product place: Insights** — the workspace figures for leads: Overview, Billing report and Billing sheets. Every scene inherits the one shell and fills its `content` with exactly one `canvas`. Reference: designbook reference 17fc1ad75323cda3/f3964d96d0b7f505.'
    scenes: []
  vision:
    product_name: bakers.build
    description: bakers.build is an AI-first ticket system for working through issues. Tickets are imported from different ticket systems, then follow a canonical workflow, and are pulled and worked off by a bakers.build runner.
    problems:
      - title: Issues are scattered across many ticket systems
        solution: bakers.build imports tickets from different sources into one canonical model and workflow.
      - title: Working issues manually is slow and unfocused
        solution: 'AI-first: tickets follow a state-machine workflow and a bakers.build runner pulls and works them off automatically.'
      - title: No single view of what agents are doing
        solution: A monitoring dashboard/board shows ticket state, active runs and runner load.
    features:
      - Ticket import from multiple ticket systems into a canonical model
      - Per-ticket workflow state machine (bb_work: qualification, plan, working, review, done, cancelled)
      - bakers.build runner pulls and dispatches tickets to AI agents
      - AI agents work off issues end-to-end
      - Monitoring dashboard and board for tickets, runs and runners
    design_reference:
      type: claude_design
      url: https://claude.ai/design/p/6dc13314-59d8-44e4-b81f-dad03ff46dfa
      label: bakers.build screens (Claude Design)
    references:
      - type: brand_foundation
        url: ../../../../../docs/decisions/brand-foundation.md#current-slogan
        label: Canonical provisional slogan and production-line metaphor; clients are windows onto the line.
      - type: design_system_rule
        url: designbook/design-system/action-pattern.md
        label: The action pattern — binding for every add, edit, cancel and transition surface, without variation. States when an action is confirmed (exactly when it ends or discards the ticket) and what happens instead when a single-step action has a server-side side effect (it is named at the control). Read it before designing any surface that writes.
      - type: claude_design_mcp
        url: https://api.anthropic.com/v1/design/mcp
        label: claude_design MCP — import the bakers.build designs (auth via /design-login). project 6dc13314-59d8-44e4-b81f-dad03ff46dfa; read via get_project/list_files/get_file → screen HTMLs (Dashboard/Ticket/Login/ Logo) + bakers.build Design System.html (token source for design-tokens.yml).
  sections_dir: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/designbook/sections
  scene_path: sections/insights/insights.section.scenes.yml
  ```

  #### Contract
  ```yaml
  outputs:
    scene-file:
      required: true
      schema:
        type: object
        $ref: '#/definitions/SceneFile'
      submission: data
      validators:
        - scene
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/designbook/sections/insights/insights.section.scenes.yml
    scene_id:
      required: true
      schema:
        $ref: '#/definitions/SceneId'
      submission: data
      validators: []
  ```

  #### Results
  <!-- pending -->

### Step: write-scene
Context: [ctx:cli-surface, ctx:theme-2, ctx:variant-transport, ctx:typed-component-boundary, ctx:story-image-node-renderer, ctx:shell-scene-constraints, ctx:screen-scene-constraints, ctx:scenes-constraints, ctx:referenced-content-view-mode, ctx:presenter-composition, ctx:markup-derivation, ctx:local-image-assets, ctx:icon-sprite, ctx:entity-reference-rendering, ctx:component-contract-index, ctx:token-backed-utilities, ctx:scenes-constraints-2, ctx:font-availability, ctx:component-styling, ctx:component-source, ctx:navigation, ctx:scenes-constraints-3, ctx:theme-surfaces, ctx:media-image-styles, ctx:form-modes, ctx:field-type-constraints, ctx:drupal-views, ctx:drupal-config, ctx:block-decision, ctx:slot-rendering, ctx:layout-constraints, ctx:js-behavior, ctx:image_style, ctx:static-assets, ctx:view, ctx:taxonomy_term, ctx:node, ctx:media, ctx:field-types, ctx:block_plugin, ctx:section, ctx:pager, ctx:page, ctx:navigation-2, ctx:logo, ctx:link, ctx:js-behavior-2, ctx:icon, ctx:header, ctx:grid, ctx:form, ctx:footer, ctx:container, ctx:button]

- [ ] write-scene — billing-report

  Instruction: task:write-scene

  #### Params
  ```yaml
  scene_path: sections/insights/insights.section.scenes.yml
  components_dir: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/components
  scene_name: billing-report
  scene_scope: screen
  items:
    - scene: design-system:shell
      with:
        overlay: ''
        content:
          - component: bb_theme:canvas
            slots:
              header:
                - component: bb_theme:page_header
                  props:
                    title: Insights
                    description: Hours per billing account, project and ticket. Amounts are on the billing sheets.
                  slots:
                    tabs:
                      component: bb_theme:tabs
                      props:
                        label: Insights sections
                        items:
                          - label: Overview
                            url: '#'
                            active: false
                          - label: Billing report
                            url: /?path=/story/designbook-sections-insights-scenes--billing-report
                            active: true
                          - label: Billing sheets
                            url: '#'
                            active: false
              main:
                - component: bb_theme:zone
                  props:
                    inset: none
                    direction: split
                    gap: sm
                  slots:
                    content:
                      - component: bb_theme:zone
                        props:
                          inset: none
                          direction: row
                          gap: sm
                        slots:
                          content:
                            - component: bb_theme:period-range
                              props:
                                kind: month
                                date: '2026-12-28'
                                today: '2026-12-28'
                            - component: bb_theme:segmented_control
                              props:
                                label: Group
                                items:
                                  - label: By account
                                    url: /?path=/story/designbook-sections-insights-scenes--billing-report
                                    active: true
                                  - label: By person
                                    url: '?group=person'
                                    active: false
                      - component: bb_theme:zone
                        props:
                          inset: none
                          direction: row
                          gap: sm
                        slots:
                          content:
                            - component: bb_theme:option_picker
                              props:
                                variant: field
                                id: insights-filter-account
                                label: Account
                                value_label: All
                                multiple: true
                                searchable: true
                                open: false
                              slots:
                                options:
                                  component: bb_theme:option_list
                                  props:
                                    multiple: true
                                    input_type: checkbox
                                    input_name: filter[account]
                                    options: []
                            - component: bb_theme:option_picker
                              props:
                                variant: field
                                id: insights-filter-project
                                label: Project
                                value_label: All
                                multiple: true
                                searchable: true
                                open: false
                              slots:
                                options:
                                  component: bb_theme:option_list
                                  props:
                                    multiple: true
                                    input_type: checkbox
                                    input_name: filter[project]
                                    options: []
                - component: bb_theme:zone
                  props:
                    inset: none
                    direction: row
                    gap: section
                  slots:
                    content:
                      - component: bb_theme:stat-tile
                        props:
                          size: plain
                          label: Hours
                          value: 313.4 h
                          detail: 6 accounts · Dec 2026
                          source: bb_track_worklog.duration_seconds
                          exact: 313.40 h — Recorded and approved worklogs by work date
                      - component: bb_theme:stat-tile
                        props:
                          size: plain
                          label: Open
                          value: 243.9 h
                          detail: billable, on no sheet
                          source: bb_track_worklog.billing_status
                          exact: 243.90 h — Recorded and approved worklogs by work date
                      - component: bb_theme:stat-tile
                        props:
                          size: plain
                          label: On draft sheets
                          value: 14.5 h
                          detail: 1 draft sheet
                          source: bb_track_worklog.billing_status
                          exact: 14.50 h — Recorded and approved worklogs by work date
                      - component: bb_theme:stat-tile
                        props:
                          size: plain
                          label: Non-billable
                          value: 55.0 h
                          detail: never billed
                          source: bb_track_worklog.billing_status
                          exact: 55.00 h — Recorded and approved worklogs by work date
                - component: bb_theme:table
                  props:
                    variant: report
                    caption: Billing report
                    columns:
                      - key: label
                        label: Account / project / ticket
                        row_header: true
                        sort: none
                        url: '?sort%5Bbilling%5D=label&order%5Bbilling%5D=asc'
                      - key: external_id
                        label: External ID
                      - key: tickets
                        label: Tickets
                        num: true
                      - key: people
                        label: People
                        num: true
                      - key: hours
                        label: Hours
                        num: true
                        sort: none
                        url: '?sort%5Bbilling%5D=hours&order%5Bbilling%5D=desc'
                      - key: open
                        label: Open
                        num: true
                      - key: draft
                        label: Draft
                        num: true
                      - key: billed
                        label: Billed
                        num: true
                      - key: tokens
                        label: AI tokens
                        num: true
                        sort: none
                        url: '?sort%5Bbilling%5D=tokens&order%5Bbilling%5D=desc'
                    rows:
                      - depth: 0
                        disclosure:
                          href: '?open%5B0%5D=a1'
                          expanded: true
                        badges:
                          - label: Time & materials
                            size: lg
                            outlined: true
                        cells:
                          label:
                            kind: text
                            value: Harbour Portal (WP 5.1)
                            emphasis: strong
                          external_id:
                            kind: text
                            value: '40000101'
                          tickets:
                            kind: text
                            value: '38'
                          people:
                            kind: text
                            value: 4 people
                          hours:
                            kind: text
                            value: 130.1 h
                          open:
                            kind: text
                            value: 130.1 h
                          draft:
                            kind: text
                            value: —
                            emphasis: faint
                          billed:
                            kind: text
                            value: —
                            emphasis: faint
                          tokens:
                            kind: text
                            value: 2.4 B
                      - depth: 1
                        disclosure:
                          href: '?open%5B0%5D=a1'
                          expanded: true
                        cells:
                          label:
                            kind: text
                            value: portal
                          external_id:
                            kind: text
                            value: —
                            emphasis: faint
                          tickets:
                            kind: text
                            value: '38'
                          people:
                            kind: text
                            value: 4 people
                          hours:
                            kind: text
                            value: 130.1 h
                          open:
                            kind: text
                            value: 130.1 h
                          draft:
                            kind: text
                            value: —
                            emphasis: faint
                          billed:
                            kind: text
                            value: —
                            emphasis: faint
                          tokens:
                            kind: text
                            value: 2.4 B
                      - depth: 2
                        cells:
                          label:
                            kind: text
                            value: Export of the test protocols
                            identifier: PRT-212
                          external_id:
                            kind: text
                            value: —
                            emphasis: faint
                          tickets:
                            kind: text
                            value: —
                            emphasis: faint
                          people:
                            kind: text
                            value: DS, TM
                          hours:
                            kind: text
                            value: 14.5 h
                          open:
                            kind: text
                            value: 14.5 h
                          draft:
                            kind: text
                            value: —
                            emphasis: faint
                          billed:
                            kind: text
                            value: —
                            emphasis: faint
                          tokens:
                            kind: text
                            value: 412 M
                      - depth: 2
                        cells:
                          label:
                            kind: text
                            value: PDF import fails on umlauts
                            identifier: PRT-219
                          external_id:
                            kind: text
                            value: —
                            emphasis: faint
                          tickets:
                            kind: text
                            value: —
                            emphasis: faint
                          people:
                            kind: text
                            value: RK
                          hours:
                            kind: text
                            value: 9.0 h
                          open:
                            kind: text
                            value: 9.0 h
                          draft:
                            kind: text
                            value: —
                            emphasis: faint
                          billed:
                            kind: text
                            value: —
                            emphasis: faint
                          tokens:
                            kind: text
                            value: 1.2 B
                      - depth: 2
                        cells:
                          label:
                            kind: link
                            value: 36 more tickets
                            url: '?open%5B0%5D=a1&open%5B1%5D=p1-1&open%5B2%5D=p1-1.more'
                      - depth: 0
                        disclosure:
                          href: '?open%5B0%5D=a2'
                          expanded: false
                        badges:
                          - label: Fixed fee · Milestones
                            size: lg
                            outlined: true
                        cells:
                          label:
                            kind: text
                            value: Learning Hub (WP 1–5)
                            emphasis: strong
                          external_id:
                            kind: text
                            value: '40000102'
                          tickets:
                            kind: text
                            value: '27'
                          people:
                            kind: text
                            value: 6 people
                          hours:
                            kind: text
                            value: 40.4 h
                          open:
                            kind: text
                            value: 40.4 h
                          draft:
                            kind: text
                            value: —
                            emphasis: faint
                          billed:
                            kind: text
                            value: —
                            emphasis: faint
                          tokens:
                            kind: text
                            value: 1.1 B
                      - depth: 0
                        disclosure:
                          href: '?open%5B0%5D=a3'
                          expanded: false
                        badges:
                          - label: Fixed fee · Monthly
                            size: lg
                            outlined: true
                        cells:
                          label:
                            kind: text
                            value: Media Library – Maintenance
                            emphasis: strong
                          external_id:
                            kind: text
                            value: '40000104'
                          tickets:
                            kind: text
                            value: '21'
                          people:
                            kind: text
                            value: 3 people
                          hours:
                            kind: text
                            value: 52.1 h
                          open:
                            kind: text
                            value: 52.1 h
                          draft:
                            kind: text
                            value: —
                            emphasis: faint
                          billed:
                            kind: text
                            value: —
                            emphasis: faint
                          tokens:
                            kind: text
                            value: 0.9 B
                      - depth: 0
                        disclosure:
                          href: '?open%5B0%5D=a4'
                          expanded: false
                        badges:
                          - label: Time & materials
                            size: lg
                            outlined: true
                        cells:
                          label:
                            kind: text
                            value: D11 Updates
                            emphasis: strong
                          external_id:
                            kind: text
                            value: '40000105'
                          tickets:
                            kind: text
                            value: '12'
                          people:
                            kind: text
                            value: 2 people
                          hours:
                            kind: text
                            value: 23.0 h
                          open:
                            kind: text
                            value: 8.5 h
                          draft:
                            kind: text
                            value: 14.5 h
                          billed:
                            kind: text
                            value: —
                            emphasis: faint
                          tokens:
                            kind: text
                            value: 0.5 B
                      - depth: 0
                        disclosure:
                          href: '?open%5B0%5D=a5'
                          expanded: false
                        badges:
                          - label: Time & materials
                            size: lg
                            outlined: true
                        cells:
                          label:
                            kind: text
                            value: Clinic Website – Care
                            emphasis: strong
                          external_id:
                            kind: text
                            value: missing
                            emphasis: critical
                          tickets:
                            kind: text
                            value: '9'
                          people:
                            kind: text
                            value: 2 people
                          hours:
                            kind: text
                            value: 12.8 h
                          open:
                            kind: text
                            value: 12.8 h
                          draft:
                            kind: text
                            value: —
                            emphasis: faint
                          billed:
                            kind: text
                            value: —
                            emphasis: faint
                          tokens:
                            kind: text
                            value: 0.3 B
                      - depth: 0
                        disclosure:
                          href: '?open%5B0%5D=a6'
                          expanded: false
                        badges:
                          - label: Non-billable
                            size: lg
                            outlined: true
                        cells:
                          label:
                            kind: text
                            value: Bakers Build
                            emphasis: strong
                          external_id:
                            kind: text
                            value: —
                            emphasis: faint
                          tickets:
                            kind: text
                            value: '25'
                          people:
                            kind: text
                            value: 6 people
                          hours:
                            kind: text
                            value: 55.0 h
                          open:
                            kind: text
                            value: —
                            emphasis: faint
                          draft:
                            kind: text
                            value: —
                            emphasis: faint
                          billed:
                            kind: text
                            value: —
                            emphasis: faint
                          tokens:
                            kind: text
                            value: 0.9 B
                      - total: true
                        cells:
                          label:
                            kind: text
                            value: Total
                            emphasis: strong
                          external_id:
                            kind: text
                            value: —
                            emphasis: faint
                          tickets:
                            kind: text
                            value: '132'
                            emphasis: strong
                          people:
                            kind: text
                            value: 9 people
                            emphasis: strong
                          hours:
                            kind: text
                            value: 313.4 h
                            emphasis: strong
                          open:
                            kind: text
                            value: 243.9 h
                            emphasis: strong
                          draft:
                            kind: text
                            value: 14.5 h
                            emphasis: strong
                          billed:
                            kind: text
                            value: —
                            emphasis: faint
                          tokens:
                            kind: text
                            value: 6.1 B
                            emphasis: strong
                - component: bb_theme:text
                  props:
                    size: meta
                    tone: light
                    text: Recorded and approved worklogs; proposed time is excluded. Open means billable and on no sheet; non-billable hours are never open. AI tokens are context, never a billable quantity.
  ```

  #### Contract
  ```yaml
  outputs:
    scene-file:
      required: true
      schema:
        $ref: '#/definitions/SceneFile'
      submission: data
      validators:
        - scene
      path: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/designbook/sections/insights/insights.section.scenes.yml
      glob: /projects/bakers-build/.bakers-worktrees/feat/bakers-697-insights-billi/web/themes/custom/bb_theme/designbook/**/*.scenes.yml
  ```

  #### Results
  <!-- pending -->

