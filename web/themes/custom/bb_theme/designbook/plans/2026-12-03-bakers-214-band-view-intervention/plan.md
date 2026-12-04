# Plan: design-entity
<!-- digest: fb0fd813d5fea7ed76de2cfb68854a5d0d349c68ca3ea4c6d559432bbab6b2b2 -->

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
  StorybookChecks:
    type: array
    title: Successful browser observations
    description: Actual browser results and observations for the concrete stories, viewports and interactions fixed during intake.
    minItems: 1
    items:
      type: object
      required:
        - url
        - result
        - observations
      properties:
        url:
          type: string
          minLength: 1
          description: Actual checked story URL.
        result:
          type: object
          description: Complete CHECK_RESULT returned by the browser check, including its measured diagnostics.
          required:
            - ok
          properties:
            ok:
              type: boolean
              const: true
              description: The real browser check succeeded.
          additionalProperties: true
        observations:
          type: object
          minProperties: 1
          description: Observed values keyed by the intake's declared appearance, behavior and responsive criteria, supported by browser logs or captures.
          additionalProperties: true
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
    source: /var/www/html/web/themes/custom/bb_theme/components/account_switcher/account_switcher.component.yml
    hash: 7edd9f10f4b070dffcd65e06b9f5cd799557a08fc437d2f4a80c5c515413ccbe
    contract:
      component: account_switcher
      group: Shell
      description: Head-of-rail workspace switcher, the retired workspace_switcher kept under this name because the sidebar addresses it from its `workspace` slot. A disclosure button that opens the workspace list — but only when there is more than one workspace to switch to (`multiple`); with a single workspace it r…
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
  - id: bb_theme:badge
    source: /var/www/html/web/themes/custom/bb_theme/components/badge/badge.component.yml
    hash: f803dcc8a5811e563d65810e8a357a0e290ffe054b0230b908854b778df86aab
    contract:
      component: badge
      group: Data Display
      description: 'ONE badge. A short piece of labelled data — a state name, a count, a taxonomy label, a priority, a lease holder, a refresh state — rendered as one span tinted by `tone`. It absorbed four components that were each a badge with one detail added: `status-pill` (a dot before the label), `claim-badge` (…'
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
          icon:
            type: string
            title: Icon name
            description: 'An icon from the `bakers` sprite, drawn before the label — `lock` for a held lease. Decorative: the label carries the meaning.'
          mono:
            type: boolean
            title: Monospaced
            description: 'Sets the whole badge in the mono face, for a label that is a MACHINE NAME rather than a word — a machine id holding a lease, a branch, a key. It is not a style knob: the face is what tells a reader that the string is to be matched character by character rather than read, which is the one thing the absorbed claim badge carried that neither `tone` nor `icon` could say.'
            default: false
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
        required:
          - label
        additionalProperties: false
      slots: {}
  - id: bb_theme:brand
    source: /var/www/html/web/themes/custom/bb_theme/components/brand/brand.component.yml
    hash: c72bdbdc8a9aef460cbd41cd0c81ee4e82724eda97e8be0787a4fabd665b51c1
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
  - id: bb_theme:button
    source: /var/www/html/web/themes/custom/bb_theme/components/button/button.component.yml
    hash: 7c3ec7f557758c9073f503cbe41ce7fd5400ddf021e0145f1aec255d8c6479b0
    contract:
      component: button
      group: Action
      description: Atomic action control with an optional leading icon slot. Renders an anchor when href is set and a button otherwise. Distinct from the submit component, which is form-bound.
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
  - id: bb_theme:canvas
    source: /var/www/html/web/themes/custom/bb_theme/components/canvas/canvas.component.yml
    hash: ec1fc74080599cc1cc3088648afa0cffb7eddc6b1310cef45020e2e1ca3683f7
    contract:
      component: canvas
      group: Layout
      description: 'The work surface of the app — the ONE layout component a screen puts into the shell''s `content` slot, and the only place the relation between a screen''s header, its filters, its main region and its inspector is written down. Renamed and generalised from `detail_layout` (BB-378 D9/D12): it is no lon…'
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
  - id: bb_theme:collapsible
    source: /var/www/html/web/themes/custom/bb_theme/components/collapsible/collapsible.component.yml
    hash: 673f5957700a5051ef058ea0eee73611dd285ef1fba4399bd4624712fc970f13
    contract:
      component: collapsible
      group: Layout
      description: 'A native <details>/<summary> collapsible, not a scripted accordion. Renamed from `disclosure` (BB-378 D9): the markup and behaviour are untouched. Storybook never calls Drupal.attachBehaviors, so a JS-driven collapse would be a dead control on this review surface — clicking it would do nothing. <de…'
      props:
        type: object
        properties:
          open:
            type: boolean
            title: Open
            default: false
            description: Whether the collapsible starts open. Rendered with `{% if open %}` gating the `open` attribute, so the closed state still renders correctly when the prop is false or absent.
        required: []
        additionalProperties: false
      slots:
        label:
          title: Label
          description: Summary content — the always-visible heading row that toggles the collapsible.
          required: false
        content:
          title: Content
          description: The collapsible content, hidden until it is opened. When it is empty the component renders nothing, using `zone`'s emptiness test.
          required: false
  - id: bb_theme:dialog
    source: /var/www/html/web/themes/custom/bb_theme/components/dialog/dialog.component.yml
    hash: 507a09a25676a33ae7d0227246cafaff0d2a39750d30b27a28eb6677e174e041
    contract:
      component: dialog
      group: Shell
      description: 'Generic centered dialog hull for every add, edit, cancel and confirm surface. It fills the page overlay slot and owns nothing but the hull: a title row with an optional ghost close button, then the message, body and actions slots in that order. The message slot sits ABOVE the body so a refusal appe…'
      props:
        type: object
        properties:
          open:
            type: boolean
            title: Open
            description: The dialog's own open state, rendered as the open attribute.
          title:
            type: string
            title: Title
            description: Rendered in the title row, and referenced by aria-labelledby unless label overrides the name.
          label:
            type: string
            title: Accessible label
            description: Overrides the accessible name when it must differ from the visible title. It replaces the aria-labelledby reference rather than sitting beside it, because aria-labelledby wins the name computation and would leave this dead.
          id:
            type: string
            title: Id
            description: Id a trigger elsewhere points its aria-controls at; the title derives its own id from it.
          dismissible:
            type: boolean
            title: Dismissible
            description: Render the ghost icon-only close button in the title row.
        required:
          - title
        additionalProperties: false
      slots:
        context:
          title: Context
          description: The head's breadcrumb segment, rendered before the title with a separator. Holds the context control — an option_picker carrying the project or team the surface acts in, pre-filled from context and changeable. It is deliberately not part of the body, because context is not a field.
          required: false
        message:
          title: Message
          description: 'Form-level refusal or note, rendered above the body: a server 422, a missing project, an empty title. Normally a message component with status error.'
          required: false
        body:
          title: Body
          description: The dialog's content — the form's fields, or the prose of a confirmation.
          required: false
        actions:
          title: Actions
          description: The action row. Exactly one submit plus cancel for a create or edit; two actions for a confirmation.
          required: false
  - id: bb_theme:empty-state
    source: /var/www/html/web/themes/custom/bb_theme/components/empty-state/empty-state.component.yml
    hash: 9c596fef0f74c52c60c0dfa72ee0688d75084caa4afb78ea440990d51e3b2e48
    contract:
      component: empty-state
      group: Data Display
      description: A NAMED absence. The message is required and must say what is not there and over what period — "no tickets closed in this window", never a bare dash — because on a dashboard an empty figure and a broken figure look identical, and only the sentence tells them apart. Usable in two places by design (B…
      props:
        type: object
        properties:
          message:
            type: string
            title: Message
            description: What is absent, and over what period. A full statement, not a placeholder.
          icon:
            type: string
            title: Icon
            description: Small decorative icon beside the existing list message; defaults to inbox.
          compact:
            type: boolean
            title: Compact
            description: Compact list usage; the existing message is preserved.
          title:
            type: string
            title: Title
            description: A heading for a PAGE-LEVEL empty state that stands in for a whole screen body, such as "No tickets yet" on the project Overview. With a title the state uses the page layout (centred, dashed outline, large icon) and the message reads as prose under the heading.
        required:
          - message
        additionalProperties: false
      slots: {}
  - id: bb_theme:event
    source: /var/www/html/web/themes/custom/bb_theme/components/event/event.component.yml
    hash: 556fbc8271d0a3ce7bfa3833de1e8fdc84fd5c82f8e85fe9aee8e280ea56490e
    contract:
      component: event
      group: Data Display
      description: |-
        One entry of an activity timeline: who, an optional tag, when, and a rich body. Read-only.

        IT KNOWS NOTHING ABOUT WHAT PRODUCED IT, and that is the whole of this contract. It used to be a comment renderer, and the shape it drew was never a comment's: a person, a tag, a timestamp and a prose body d…
      props:
        type: object
        properties:
          author_name:
            type: string
            title: Author name
          author_initials:
            type: string
            title: Author initials
          author_color:
            type: string
            enum:
              - running
              - attention
              - unassigned
              - lease
              - offline
            title: Author avatar colour key
          role:
            type: string
            enum:
              - agent
              - human
            title: Author role tag
          tag:
            type: string
            title: Tag — free text; drives the typed accent when it is a known value, otherwise renders with the neutral accent. Absent renders no tag.
          timestamp:
            type: string
            title: Posted-at label
            description: The readable label from `BbDate`.
          body:
            type: string
            title: Rendered body markup; absent when the structured lead is used
          subject_label:
            type: string
            title: Subject label, shown first and linked when subject_url is set
          subject_url:
            type: string
            title: Subject URL
          statement:
            type: string
            title: What happened, after the subject
          facts:
            type: array
            items:
              type: string
            title: Secondary facts, joined by middots
          links:
            type: array
            items:
              type: object
              properties:
                title:
                  type: string
                url:
                  type: string
            title: Links after the facts
          detail:
            type: string
            title: One preformatted line, e.g. an error
          datetime:
            type: string
            title: Posted-at ISO 8601 stamp
          timestamp_title:
            type: string
            title: Posted-at full date and time, shown on hover
          clamp:
            type: boolean
            default: false
            title: Clamp a long body
            description: 'Passed to the body''s `rich-text`: a long prose body is clamped with a `Show more` toggle. The summary band''s latest summary sets it so the band stays compact; feeds keep the full entry.'
          clamp_lines:
            type: integer
            enum:
              - 2
              - 5
            default: 5
            title: Clamped lines
            description: Lines a clamped body shows, passed to `rich-text`. Ignored unless `clamp` is true.
          lead_inline:
            type: boolean
            default: false
            title: Lead beside the body
            description: From `lg` up the author, tag and time sit at the left of the body instead of above it, and the entry drops its vertical padding, so a clamped two-line body is the whole entry's height. The summary band's latest summary sets it; feeds keep the stacked entry.
          compact:
            type: boolean
            default: false
            title: Compact row
            description: 'One 36 px line for the project Overview: a 24 px avatar and who, what, ticket, detail and when in fixed columns; no tag, no role badge, no rich body. Only the project Overview passes it; every other activity feed keeps the full entry.'
        required:
          - author_name
          - author_initials
        additionalProperties: false
      slots: {}
  - id: bb_theme:form
    source: /var/www/html/web/themes/custom/bb_theme/components/form/form.component.yml
    hash: 587bccdc1edd4aa574ad205dcb6a4149a5496f42c07d11979e2f4fe95ef555fd
    contract:
      component: form
      group: Form
      description: 'An add or edit surface, and it owns its fields. Its contract is deliberately NOT a list of fields: the widget grammar in designbook/design-system/action-pattern.md is a rule and not a style — "every add, edit and organisation surface uses it without variation" — and its first line rejects the shape…'
      props:
        type: object
        properties:
          lead_label:
            type: string
            title: The name of the lead row
            description: The accessible name of the row that holds the lead — the field name of the one property that is not a peer. A prop rather than a reading off the lead itself, because the lead is rendered by the caller. Omit it and the row carries no group role.
        required: []
        additionalProperties: false
      slots:
        lead:
          title: The one property that is not a peer
          description: The property that constrains the rest, or cannot be changed cheaply afterwards. It sits on its own row above the lines, separated by a rule, and renders heavier — a property_pill with prominent set. AT MOST ONE, a cardinality this slot cannot express and the form display enforces instead. Omit it and no lead row is rendered.
          required: false
        lines:
          title: The text lines that open the surface
          description: A large title line and a smaller description line beneath it — `bb_theme:form_input` / `bb_theme:form_textarea` (BB-420 Task 31 retired the bespoke, borderless `text_line`; every editable field is now a real form element, which costs the no-box, no-border look this surface used to have here). Each line carries its identity in its placeholder. The title is an input and the description a textarea, because a title is one line and a description is not.
          required: false
        pills:
          title: The peer properties, as ONE wrapping row
          description: Every peer property of the surface, as a property_pill in one row that wraps rather than stacks. It is one row and not a list of rows because that is the rule; a vertical stack of pills is the labelled form this grammar rejects.
          required: false
        actions:
          title: The action row
          description: 'One primary submit plus one secondary action, which is Cancel or a create-another toggle and never a second submit. Left EMPTY where the form is the body of a dialog: the hull already renders an action row of its own, and two would be two answers to "how do I finish".'
          required: false
  - id: bb_theme:gate
    source: /var/www/html/web/themes/custom/bb_theme/components/gate/gate.component.yml
    hash: a47366c2f088046abed2da7a7567815d15c9af70f02e7859616a8496c678c62d
    contract:
      component: gate
      group: Shell
      description: 'The product''s second chrome, and the peer of `shell` rather than a variant of it: a flat butter band with the product mark and the slogan beside the page''s own title and content, framing everything standing BEFORE the product (sign-in, workspace choice and create, device sign-in, OAuth, errors), on…'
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
  - id: bb_theme:inspector
    source: /var/www/html/web/themes/custom/bb_theme/components/inspector/inspector.component.yml
    hash: 17d1908cb96fc9aaad342ef073c6bf3159b9882452080904ba415c0290dfa9bc
    contract:
      component: inspector
      group: Layout
      description: 'The trailing column of editable properties — what Xcode, Figma, Unity and SwiftUI all call the inspector (BB-378 D9, renamed from `meta_rail`). It fills `canvas.inspector`: a sticky `<aside>` of `meta_row` rows that stays in view (`position: sticky; top: 0; align-self: start`) while the main region…'
      props:
        type: object
        properties:
          surface:
            type: boolean
            title: Surface
            description: 'Default false. When true the rail is ONE lifted panel (`bg-surface`, `border-border-2`, `rounded-sm`, `p-4`) and every DIRECT child of `rows` is a block: blocks are separated by exactly one quiet divider, with the block rhythm set here, and the footer is the last block behind one divider. Rows inside a block should use `list` layout `plain`, which draws no line of its own, so no line ever doubles. Without it the rail renders exactly as before.'
          label:
            type: string
            title: Disclosure label
            description: Optional. When set, below `lg` the rail collapses behind a full-width disclosure button showing this label (e.g. `Details`), closed by default; from `lg` up it is ignored and the rail shows as before. Empty leaves the rail unchanged at every width.
        required: []
        additionalProperties: false
      slots:
        rows:
          title: Rows
          description: The meta_row components, in the fixed order the caller's fields are read.
          required: false
        footer:
          title: Footer
          description: 'Optional intervention footer at the bottom of the rail, after a divider (GitHub issue-sidebar pattern): the exceptional actions a human may take on the record — a danger outline Cancel ticket — and a low-prominence More settings link. Renders nothing when empty.'
          required: false
  - id: bb_theme:link-group
    source: /var/www/html/web/themes/custom/bb_theme/components/link-group/link-group.component.yml
    hash: 95d6f731be08a25686e3eccddf32c99a8b81130858a9afe4447274ed50198ae9
    contract:
      component: link-group
      group: Data Display
      description: 'A labelled group of link rows, rendering each itself and dispatching on its `kind`: the report row for `report`, the plain row for everything else — the seam a later kind renderer plugs into with one new branch in the dispatch (D6). Both rows were components of their own until D7 folded them in: th…'
      props:
        type: object
        properties:
          label:
            type: string
            title: Label
            description: Small uppercase eyebrow header rendered above the rows.
          description:
            type: string
            title: Description
            description: One sentence under the label saying who the group is for. Optional.
          framed:
            type: boolean
            title: Framed
            description: Draws a hairline frame with padding around the group, for groups that stand side by side. Off by default.
          links:
            type: array
            title: Links
            description: 'One row per link, dispatched on `kind`: the report row (title, counts, duration) for `report`, the plain row (icon, title) otherwise. Ignored when the `rows` slot is filled.'
            items:
              type: object
              properties:
                url:
                  type: string
                  title: URL
                title:
                  type: string
                  title: Link title
                kind:
                  type: string
                  title: Link kind
                  enum:
                    - mr
                    - branch
                    - ci
                    - report
                    - ddev
                    - design
                    - doc
                    - chat
                target:
                  type: string
                  title: Link target
                  description: _blank (default) opens a new tab. _self stays in this tab for in-app pages.
                  enum:
                    - _blank
                    - _self
                passed:
                  type: integer
                  title: Passed count
                failed:
                  type: integer
                  title: Failed count
                duration:
                  type: string
                  title: Duration label
        required: []
        additionalProperties: false
      slots:
        rows:
          title: Rows
          description: Composition escape hatch — row markup the caller places itself, for a case the `kind` dispatch does not cover. Wins over the `links` prop when filled.
          required: false
  - id: bb_theme:list
    source: /var/www/html/web/themes/custom/bb_theme/components/list/list.component.yml
    hash: e23b27369d58d55e08fbf53471bdd9ed18f139cdaac26c9fd5a7f0a349209b64
    contract:
      component: list
      group: Data Display
      description: 'A listing WITHOUT COLUMNS, and it owns its items. It is `table`''s twin below the header and nothing else: the same cell, keyed by the same map, rendered by the same macro. What it does not have is the one thing that makes a table a table — a header cell that sorts — and that absence is why these ar…'
      props:
        type: object
        properties:
          pattern:
            type: object
            title: Row pattern
            description: 'Optional, and what turns an item into a LISTING ROW (BB-592): the GitLab-style row the projects, groups, tickets and runs listings share. Each region lists cell keys in display order — `avatar` (optional: a compact mark that leads the row on the left, before the text, and never shrinks), `headline` (identity and key facts, one wrapping line), `meta` (secondary facts, a faint caption line beneath), `description` (optional: one short plain-text line beneath the meta line that wraps inside the row) `right` (compact cells at the right edge) and `right_meta` (an optional faint caption line beneath them, right-aligned); the right block is a small column of those two lines that flows beneath the left block on a narrow viewport. A key whose cell is absent is skipped, so an optional fact leaves no gap; a cell no region names is not rendered. `captions` maps a key to a short visible caption shown faintly before its value ("Owner", "Took"), because a row has no header to say what a value is. A patterned item whose headline carries a link is clickable as a whole: a click on the row''s own surface (not on a control, a link or a text selection) forwards to that first headline link, declared with Alpine on the `<li>` and marked `cursor-pointer`. Without `pattern` the item renders its cells in map order, exactly as before.'
            properties:
              avatar:
                type: array
                title: Avatar keys
                items:
                  type: string
              headline:
                type: array
                title: Headline keys
                items:
                  type: string
              meta:
                type: array
                title: Meta line keys
                items:
                  type: string
              description:
                type: array
                title: Description keys
                items:
                  type: string
              right:
                type: array
                title: Right column keys
                items:
                  type: string
              captions:
                type: object
                title: Visible captions
                additionalProperties:
                  type: string
              right_meta:
                type: array
                title: Right meta keys
                items:
                  type: string
          layout:
            type: string
            enum:
              - lines
              - cards
              - plain
            title: Density
            description: 'The two densities the tree actually has, and the reason this is a prop rather than a second component: the items and the cells are identical, only the treatment differs. `lines` is dense — one line per item, a hairline between them, no surface of its own — and it is the run list. `cards` gives each item its own surface, border and radius, and it is the members list, whose entries are read one at a time rather than scanned down. `plain` is a block''s property rows — no line, hover fill or inset; the enclosing block carries the separation, the label cell takes the fixed 96px `list.plain.label-width` track and a row is at least the 32px `list.plain.row-height`, on every inspector. A row with one text, mono, link or picker value gives it the rest of the line: text is cut to one line with the full value in its title, and a picker cuts its own value. The label stays level with the first line of a taller value. Default `lines`. A listing row carries no `action` cell (it only opens its detail page); should a non-listing use place `action` cells in `lines`, they form one group at the right edge, in their own order, and the group wraps as a whole when the line is full.'
            default: lines
          spacing:
            type: string
            enum:
              - default
              - comfortable
            title: Spacing
            description: '`comfortable` gives card items more room — row gap and vertical padding at semantic spacing role 3 — for lists read person by person, such as members. Only `layout: cards` reads it. Default `default`.'
            default: default
          items:
            type: array
            title: Items
            description: The items, as DATA. Each is an optional link target, an optional status accent and a map of cells — never a rendered entry, which is what the absorbed components were.
            items:
              type: object
              properties:
                url:
                  type: string
                  title: Item target
                  description: 'Where this item points. Carried as `data-item-url` on the `<li>` rather than rendered as an anchor: an item with several cells has no single thing to wrap, and an anchor around all of them would swallow the interactive cell. The VISIBLE affordance is a `link` cell; this is the machine-readable target a later interaction layer reads.'
                accent:
                  type: string
                  enum:
                    - running
                    - attention
                    - critical
                    - wait
                    - idle
                  title: Status accent
                  description: The leading status rail. `wait` and `critical` additionally tint the whole item, because a thing that needs a person is the one state the absorbed entries made loud, and the tint is what a `wait` or `critical` badge's `-ink` colour is legible against. `critical` is the danger role of a failed run or of a Needs attention row whose reason is red; `wait` is a thing nobody is acting on.
                detail:
                  type: string
                  title: Detail line
                  description: 'One short sentence on a line of its own beneath the item''s cells, such as why a run failed or what its claim waits for. It takes the ink of the item''s accent: red for `critical` and `wait`, amber for `attention`, light text otherwise. Omitted means no line. Read by an item without `pattern`; a patterned row has its `description` region instead.'
                detail_title:
                  type: string
                  title: Detail on hover
                  description: The full text of a `detail` that was shortened, shown on hover as the line's title. Omitted when the detail is already complete.
                cells:
                  type: object
                  title: Cells
                  description: The item's values, keyed by a name of the mapping's choosing — there are no columns here, so the key names the value rather than addressing a column. The ten kinds and their fields are declared once, in `table.component.yml`, beside the one macro that renders them.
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
                          - status
                          - time
                        title: Cell kind
        required: []
        additionalProperties: false
      slots:
        rows:
          title: Rows
          description: 'The listing''s rendered rows, each one `list-item` (`<li>`): in Drupal the entities of a View in their row view mode. Filled, it wins over `items`.'
          required: false
        empty:
          title: Empty
          description: What to show when there is nothing to list — a sentence that names WHAT is absent, which is a thing a screen knows and a listing does not. It is the second slot, and it is content because a sentence is content.
          required: false
  - id: bb_theme:menu_item
    source: /var/www/html/web/themes/custom/bb_theme/components/menu_item/menu_item.component.yml
    hash: b59452b551ceaa27543c81fb06c2303ea9b4cb8e661dc597faac843821fbd83e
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
  - id: bb_theme:mode_toggle
    source: /var/www/html/web/themes/custom/bb_theme/components/mode_toggle/mode_toggle.component.yml
    hash: a7990ce9bcb5346aed7b4443e13434a907dce8527cf004000be25408b5270de3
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
  - id: bb_theme:nav
    source: /var/www/html/web/themes/custom/bb_theme/components/nav/nav.component.yml
    hash: a56bfd9d35ff1c388cfad22b28e7f4688ccd495a8eecd44c3c5d8fecb0164eda
    contract:
      component: nav
      group: Navigation
      description: The menu tree (renamed from `navigation` — BB-378 D9; short because its container, `sidebar`, is named). Renders the tree from an items array through a recursive Twig macro. Entries are never hardcoded. An entry is a link by default; setting heading makes it a GROUP HEADING — a single disclosure bu…
      variants:
        - id: main
          title: Main
          description: The navigation with the Settings sub-navigation closed.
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
  - id: bb_theme:page_header
    source: /var/www/html/web/themes/custom/bb_theme/components/page_header/page_header.component.yml
    hash: 19a9e3c131b61bd882f2ba9085ef444f34e491d2334e099b85e1b6e3b4b9a124
    contract:
      component: page_header
      group: Layout
      description: 'The header of a SCREEN (renamed from `content_header` — BB-378 D9/D13, after Ant Design, Primer and Atlassian, which all ship a `PageHeader` for exactly this): what the screen is, what can be done to it, and — on an entity place — which of its faces you are looking at. It fills `canvas.header` and …'
      props:
        type: object
        properties:
          title:
            type: string
            title: Screen title
            description: What this screen is. Rendered as the region's h1 on up to two lines; a longer title is clamped and shows in full on hover.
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
        tabs:
          title: Tabs
          description: The faces of an entity place, rendered BELOW the title row and above this header's bottom border so the active tab reads as attached to the body it reveals — normally a `tabs` component. D7 folds them in here rather than into a second chrome component whose only content would be a header and a tab row. Empty on every screen that is not an entity place, and the header then renders exactly one row.
          required: false
  - id: bb_theme:person
    source: /var/www/html/web/themes/custom/bb_theme/components/person/person.component.yml
    hash: 3eee4ed35c8a3c02ed445d6de33605da00f5a60c642696bebec4dba90306bf50
    contract:
      component: person
      group: Data Display
      description: 'ONE identity, rendered the same way everywhere: the initials circle, the display name, and the mail address beneath it. It exists because four different rows of the organisation surface name a person — a workspace or project member, a group''s owner, a project''s owner, a team''s owner — and a fragmen…'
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
        required:
          - initials
        additionalProperties: false
      slots: {}
  - id: bb_theme:rich-text
    source: /var/www/html/web/themes/custom/bb_theme/components/rich-text/rich-text.component.yml
    hash: 904e6235f3d4c476be5b12dc39e5fa4669abde6a1092b8462d01c252e27c431c
    contract:
      component: rich-text
      group: Data Display
      description: 'The typographic treatment of an already-rendered bb_rich body, and nothing else: the single owner of how Markdown OUTPUT looks in this theme. Ticket descriptions and every comment body (through `event`) render through it, and it is the only component carrying a prose declaration list (asserted by t…'
      props:
        type: object
        properties:
          body:
            type: string
            title: The processed value of one rich-text field
            description: 'Already rendered by the text format — never a raw source string, and never markup a caller assembled. What reaches this prop is what the field formatter produced, which is why it is safe to be a prop at all: it is one value of one field, not a composition. IT IS NOT `required`, AND THAT IS FORCED RATHER THAN LENIENT (BB-414). ui_patterns removes every empty prop value before SDC validates the component — `ComponentElementBuilder::isPropValueEmpty()` returns TRUE for any falsy value and drops the key from `#props` — so a required prop bound to a Drupal field can never be satisfied once the field is empty, and SDC then refuses the ENTIRE render from inside Twig: a ticket with no description answered 500 for the whole screen, not for the About zone. With the requirement gone the template renders nothing at all for an empty body, and the calling `zone` drops itself when its content comes back empty. Measured: `/bakers/ticket/GL-E2E-DROPSH` 500 → 200.'
          clamp:
            type: boolean
            title: Clamp a long body
            description: Default false. When true and Alpine runs, a prose body is clamped to `clamp_lines` lines and a `Show more` / `Show less` toggle appears only if it overflows; without JavaScript the full text shows. A body containing a table ignores clamp and always renders in full, scrolling horizontally inside the component when it is wider than the region. In clamp mode `attributes` go on a wrapper around body and toggle.
          clamp_lines:
            type: integer
            enum:
              - 2
              - 5
            default: 5
            title: Clamped lines
            description: 'Lines a clamped prose body shows before `Show more`: 5 for an About body, 2 where a band must stay compact (the ticket''s latest summary in the summary band). Ignored unless `clamp` is true.'
          label:
            type: string
            title: Accessible name of the table scroll region
            description: Used as `aria-label` when the body contains a table and the root is a keyboard-focusable region. Callers pass a name tied to the content context (About uses "Description"; a comment uses "spec by …"). When omitted or blank the component default is "Formatted content". Unused for prose-only bodies, which are not regions.
        required: []
        additionalProperties: false
      slots: {}
  - id: bb_theme:shell
    source: /var/www/html/web/themes/custom/bb_theme/components/shell/shell.component.yml
    hash: b11d65ae6c8f89b6dd4b88d59953183e6323c1718f8970a0795cbd6cb0a7c79d
    contract:
      component: shell
      group: Shell
      description: 'The application shell — declared once and inherited by every screen scene, never re-composed per screen. BB-503 removes the header entirely: the shell is now a collapsible navigation rail beside a main column that stacks the screen content and the status bar, with an overlay layer last for dialogs.…'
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
        footer:
          title: Footer
          description: Bottom bar of the shell — normally the status bar component with the auto-refresh indicator.
          required: false
        overlay:
          title: Overlay
          description: Overlay layer stacked above the shell — the dialog surface.
          required: false
  - id: bb_theme:sidebar
    source: /var/www/html/web/themes/custom/bb_theme/components/sidebar/sidebar.component.yml
    hash: 6a550b9f9e890f02125e663dde4e4c88104b761861f51319753c41dc742912a5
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
  - id: bb_theme:state-flow
    source: /var/www/html/web/themes/custom/bb_theme/components/state-flow/state-flow.component.yml
    hash: 9c04d4c539f1b390d359eb8c539cbb1573b3171a52a0e1da16b6ed4185c7a635
    contract:
      component: state-flow
      group: Data Display
      description: 'Workflow state-flow bar: ordered state pills with the current state highlighted. Shared by ticket_detail and run_row — states come from the entity''s state_machine workflow (bb_core.workflows.yml), never a hard-coded list.'
      props:
        type: object
        properties:
          states:
            type: array
            title: Ordered workflow state ids
            items:
              type: string
          current:
            type: string
            title: The currently-active state id (highlighted)
          label:
            type: string
            title: aria-label for the list
        required:
          - states
        additionalProperties: false
      slots: {}
  - id: bb_theme:status_bar
    source: /var/www/html/web/themes/custom/bb_theme/components/status_bar/status_bar.component.yml
    hash: 5c8f2b5ff0150318cf81f1965aa19a4c4557390931bb53e13a4a1e70abcc7575
    contract:
      component: status_bar
      group: Shell
      description: 'Bottom bar of the shell, filling the page footer slot. Deliberately not called footer and without a navigation slot: it is a status surface, not a site footer.'
      props:
        type: object
        properties:
          label:
            type: string
            title: Leading status text
        required: []
        additionalProperties: false
      slots:
        refresh:
          title: Refresh
          description: Auto-refresh indicator, aligned to the right.
          required: false
  - id: bb_theme:summary-band
    source: /var/www/html/web/themes/custom/bb_theme/components/summary-band/summary-band.component.yml
    hash: 7ad722e4f23e369c1082b12c0b4da0eb4d725c845cebee4512878d60eafbe9b3
    contract:
      component: summary-band
      group: Data Display
      description: |-
        A full-width band above a two-column layout, answering three questions in one glance: where does this stand, what was done, and what evidence is there. THREE SLOTS and nothing else — a `flow` in the header strip, a `summary` beneath it, and the `links` below that.

        THE THREE QUESTIONS ARE THE CONTR…
      props:
        type: object
        properties: {}
        required: []
        additionalProperties: false
      slots:
        flow:
          title: Flow
          description: 'Where the subject stands: an ordered chain with a current link, after any status badge, in one wrapping row. Renders left in the header strip.'
          required: false
        summary:
          title: Summary
          description: What was done, as one timeline entry rather than a component of this band's own, with the entry's link and action. Renders beneath the header strip; on a wide screen its parts sit side by side.
          required: false
        links:
          title: Links
          description: The evidence — what was tested and how a reader can test it. Rendered BELOW the summary as one wrapping row of groups, never beside it.
          required: false
  - id: bb_theme:text
    source: /var/www/html/web/themes/custom/bb_theme/components/text/text.component.yml
    hash: c9d4629e21b52d5670560ba25079c106683b9c45f6836f95d0327da15fbc0e57
    contract:
      component: text
      group: Data Display
      description: 'One run of plain text in one of the theme''s typographic roles: a paragraph, a heading, an inline span, or a link. The element (`as`) serves the document outline and the role (`size`, `tone`) the look, independently, so a page''s h1 can read at the section-title role. It is for copy a form or control…'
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
            title: Tone
            description: 'Text colour role: the default text colour, the lighter secondary one, or the faint tertiary one. Ignored when `href` is set.'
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
  - id: bb_theme:zone
    source: /var/www/html/web/themes/custom/bb_theme/components/zone/zone.component.yml
    hash: adde53ceb698264fd51e6e407b3883484e6a0e8a964a9812fc889bdd7dbeff79
    contract:
      component: zone
      group: Layout
      description: 'A body region inside a screen — the IA document''s own word for it (D9.3 "Zones", D10.1/D10.2 "Board / Delivery / Runs zone"). It is what a screen puts inside `canvas.main`: an optional heading, optional right-aligned actions, and a content grid whose direct children are the cells. It supersedes `se…'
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
            title: Direction
            description: '`fill` is one row for a single field and its submit (or a search and its sort): the first cell takes the remaining width, every later cell keeps its intrinsic width on one line, and all cells align to the bottom edge, so a button lines up with the input rather than with the field label. It wraps only when the row cannot fit — below the first cell''s basis the later cells move to a new line, capped at the row width — so a narrow column never overflows. How the content is arranged. `column` (the default) is the `columns`-wide grid. `row` is a WRAPPING row whose children keep their intrinsic widths — which is what `section`''s `justify_items: start` was working around: a grid cell blockifies its child, so an `inline-flex` badge became a full-width rounded rectangle and a list of labels rendered as a column of them instead of as pills (F9). In `row`, `columns` has nothing to do and is ignored.'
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
          list:
            type: boolean
            title: Content is an ARIA list
            description: 'Opt-in, default `false`, so a zone that says nothing renders a plain content grid. When true the content container itself (never the outer `<section>`) gets `role="list"`. A stack of plain `<div>` rows otherwise gives a screen reader neither a table nor a list — no item count and no way to navigate the members as a set. This is deliberately ARIA rather than a `<ul>`/`<li>` rewrite of a layout primitive used across the whole theme. A caller that sets this is responsible for giving each direct child of the content slot `role="listitem"` (`badge` takes a `list_item` prop for exactly this) — `role="list"`/`role="listitem"` must be direct parent/child in the accessibility tree, or a browser drops both roles. NO SURFACE IN THIS THEME SETS IT ANY MORE: every listing that did is a `list` node now, which renders a real `<ul>` of `<li>` and needs none of this arrangement. The prop stays because the pairing is still the only answer for a caller that has no container to reach for, and because removing it is a change to `zone`, which this listing work does not touch.'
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
mappings:
  - identity:
      entity_type: bb_ticket
      bundle: bb_ticket
      view_mode: full
      mode_kind: view
    nodes:
      - component: bb_theme:zone
        props:
          inset: none
          gap: sm
          columns: 1
        slots:
          heading: About
        bindings:
          - field: description
            slot: content
            wrap:
              component: bb_theme:rich-text
              props:
                label: Description
              prop: body
      - component: bb_theme:zone
        props:
          inset: none
          gap: sm
          columns: 1
        slots:
          heading: Run history
        when:
          field: ticket_runs
        bindings:
          - field: run_summary
            slot: actions
            wrap:
              component: bb_theme:badge
              props:
                tone:
                  field: run_summary_tone
                icon: run
                suffix:
                  field: run_summary_suffix
              prop: label
          - field: ticket_runs
            slot: content
            entity:
              entity_type: view
              bundle: ticket_runs
              view_mode: default
      - component: bb_theme:collapsible
        props:
          open: false
        slots:
          label: Handoffs — what the agents wrote
        when:
          field: ticket_comments
        bindings:
          - field: ticket_comments
            slot: content
            entity:
              entity_type: view
              bundle: ticket_comments
              view_mode: handoffs
    source: /var/www/html/web/themes/custom/bb_theme/designbook/entity-mapping/bb_ticket.bb_ticket.full.jsonata
    hash: 356dfbd7f92b70a41a838b2feda9f9cb77d3977122f4cef2d763519aeff4dc15
  - identity:
      entity_type: view
      bundle: ticket_runs
      view_mode: default
      mode_kind: view
    nodes:
      - component: bb_theme:zone
        props:
          inset: none
          gap: sm
          columns: 1
        when:
          field: rows
        bindings:
          - field: rows
            slot: content
    source: /var/www/html/web/themes/custom/bb_theme/designbook/entity-mapping/view.ticket_runs.default.jsonata
    hash: 70d74188b8c4fc06ec1b440d627d59c6cf4b2315d390bb9ca76e423e0f479669
  - identity:
      entity_type: view
      bundle: ticket_comments
      view_mode: handoffs
      mode_kind: view
    nodes:
      - component: bb_theme:zone
        props:
          inset: none
          gap: sm
          columns: 1
        when:
          field: handoffs_rows
        bindings:
          - field: handoffs_rows
            slot: content
    source: /var/www/html/web/themes/custom/bb_theme/designbook/entity-mapping/view.ticket_comments.handoffs.jsonata
    hash: ba7aa63be523727913a3b2336e19a7c65cf380494da0748ffe3c2b84d81a0da0
  - identity:
      entity_type: bb_comment
      bundle: bb_comment
      view_mode: teaser
      mode_kind: view
    nodes:
      - component: bb_theme:event
        bindings:
          - field: author_name
            prop: author_name
          - field: author_initials
            prop: author_initials
          - field: author_color
            prop: author_color
          - field: tag
            prop: tag
          - field: created
            prop: timestamp
          - field: body
            prop: body
          - field: clamp
            prop: clamp
          - field: clamp_lines
            prop: clamp_lines
          - field: lead_inline
            prop: lead_inline
      - component: bb_theme:link-group
        props:
          label: Comment
        bindings:
          - field: comment_links
            prop: links
    source: /var/www/html/web/themes/custom/bb_theme/designbook/entity-mapping/bb_comment.bb_comment.teaser.jsonata
    hash: e03489692df71ca1fad10b6a7543afa0d56340e85224cea151564c847cb1ecdc
  - identity:
      entity_type: view
      bundle: ticket_comments
      view_mode: latest_summary
      mode_kind: view
    nodes:
      - component: bb_theme:zone
        props:
          inset: none
          gap: sm
          columns: 1
        when:
          field: latest_summary_rows
        bindings:
          - field: latest_summary_rows
            slot: content
    source: /var/www/html/web/themes/custom/bb_theme/designbook/entity-mapping/view.ticket_comments.latest_summary.jsonata
    hash: d2c04ac76a8dca2fa795474639189d3ccdabd9e2d8a0faeb2334d335f2954825
samples:
  - entity_type: bb_ticket
    bundle: bb_ticket
    records:
      - id: '1'
        created: '2026-06-01T08:00:00+00:00'
        changed: '2026-06-30T16:45:00+00:00'
        project_id: '1'
        identifier: BB-142
        workflow: bb_work
        title: Add designbook entity view-mode for bb_ticket
        description: <p>We need a <strong>full</strong> view-mode render for <code>bb_ticket</code> so designers can preview ticket detail layouts without hitting live Drupal data.</p><p>Scope includes the state-flow bar, comment timeline, and reference chips for labels, parent, and blockers.</p>
        state: working
        ticket_type: '4'
        recipe: '8'
        labels:
          - '1'
          - '2'
        assignee_user_id: '1'
        reviewers:
          - '2'
          - '3'
        priority: 2
        parent_id: '2'
        blocked_by:
          - '3'
          - '5'
        origin: https://gitlab.example.com/bakers/bakers/-/issues/142
        links:
          - uri: https://gitlab.example.com/bakers/bakers/-/merge_requests/88
            title: MR !88 — designbook entity view-mode
            options:
              bakers:
                kind: mr
          - uri: https://gitlab.example.com/bakers/bakers/-/tree/bakers/bb-142-designbook-entity-view-mode
            title: bakers/bb-142-designbook-entity-view-mode
            options:
              bakers:
                kind: branch
          - uri: https://gitlab.example.com/bakers/bakers/-/pipelines/48213
            title: 'Pipeline #48213 (passed)'
            options:
              bakers:
                kind: ci
          - uri: https://bakers.example.com/docs/designbook
            title: Designbook docs
            options:
              bakers:
                kind: doc
          - uri: https://gitlab.example.com/bakers/bakers/-/jobs/48213/artifacts/file/playwright-report/index.html
            title: Playwright BDD report — 48 scenarios
            options:
              bakers:
                kind: report
                passed: 46
                failed: 2
                duration: 3m 41s
          - uri: https://bb-142.ddev.site/bakers/ticket
            title: Tickets screen on the bb-142 worktree
            options:
              bakers:
                kind: ddev
        comments:
          - '1'
          - '2'
          - '3'
        pending_reviews:
          - '9'
        branch_name: bakers/bb-142-designbook-entity-view-mode
        closed: false
        closed_date: null
        number: 142
        conductor_id: '1'
        time_estimate: 14400
        time_spent: 10800
        environments:
          - '2'
        env_vars: |
          BB_TARGET=develop
        metrics:
          - name: coverage
            value: '84.2000'
            unit: percent
            recorded: '2026-06-28T14:30:00+00:00'
        cleaned_up: true
        owner_user_id: '1'
        referenced_tickets: []
        title_formatted: <a href="/?path=/story/designbook-sections-my-work-scenes--ticket-detail">Add designbook entity view-mode for bb_ticket</a>
        identifier_link: BB-142
        identifier_link_formatted: <a class="font-mono text-data text-text no-underline max-md:inline-flex max-md:items-center max-md:min-h-touch max-md:min-w-touch hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus-ring" href="/?path=/story/designbook-sections-my-work-scenes--ticket-detail">BB-142</a>
        state_icon_formatted: <span role="img" aria-label="Working" title="Working" class="inline-flex shrink-0 items-center text-text"><svg class="icon inline-block shrink-0" width="20" height="20" aria-hidden="true" focusable="false"><use href="/themes/custom/bb_theme/dist/assets/icons/sprite.svg#status-running"></use></svg></span>
        priority_label: Medium
        priority_tone: neutral
        created_formatted: 3 days ago
        owner_name: Christian Wiedemann
        owner_initials: CW
        owner_color: attention
        assignee_name: Christian Wiedemann
        assignee_initials: CW
        assignee_color: attention
        conductor_label: cw · framework
        conductor_mine: true
        stall_reason: ''
        stall_suffix: ''
        run_summary: 6 runs · last cancelled
        run_summary_tone: stale
        run_summary_suffix: 2 hours ago
        row_accent: running
        __designbook:
          section: bb_ticket
        runs:
          - '1'
          - '2'
          - '3'
          - '5'
          - '6'
          - '7'
        ticket_runs: '1'
        ticket_comments: '1'
      - id: '2'
        created: '2026-05-10T10:00:00+00:00'
        changed: '2026-06-20T11:00:00+00:00'
        project_id: '1'
        identifier: BB-100
        number: 100
        workflow: bb_work
        title: Designbook coverage for core bakers.build entities
        description: <p>Umbrella ticket tracking design-entity workflows across ticket, project, comment, and term bundles. Hierarchy rides on parent_id/sub_tickets; there is no epic workflow.</p>
        state: qualification
        ticket_type: '7'
        recipe: '8'
        labels:
          - '1'
        assignee_user_id: '2'
        priority: 1
        parent_id: null
        blocked_by: []
        origin: https://gitlab.example.com/bakers/bakers/-/issues/100
        links: []
        comments: []
        branch_name: null
        closed: false
        closed_date: null
        title_formatted: <a href="/?path=/story/designbook-sections-my-work-scenes--ticket-detail">Designbook coverage for core bakers.build entities</a>
        identifier_link: BB-100
        identifier_link_formatted: <a class="font-mono text-data text-text no-underline max-md:inline-flex max-md:items-center max-md:min-h-touch max-md:min-w-touch hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus-ring" href="/?path=/story/designbook-sections-my-work-scenes--ticket-detail">BB-100</a>
        state_icon_formatted: <span role="img" aria-label="Qualification" title="Qualification" class="inline-flex shrink-0 items-center text-text-faint"><svg class="icon inline-block shrink-0" width="20" height="20" aria-hidden="true" focusable="false"><use href="/themes/custom/bb_theme/dist/assets/icons/sprite.svg#status-prepare"></use></svg></span>
        priority_label: High
        priority_tone: critical
        created_formatted: 2 weeks ago
        owner_name: ''
        owner_initials: ''
        owner_color: ''
        assignee_name: Sven Gruber
        assignee_initials: SG
        assignee_color: unassigned
        conductor_label: ''
        conductor_mine: false
        stall_reason: ''
        stall_suffix: ''
        run_summary: ''
        run_summary_tone: ''
        run_summary_suffix: ''
        row_accent: ''
        __designbook:
          section: bb_ticket
      - id: '3'
        created: '2026-05-20T09:30:00+00:00'
        changed: '2026-06-05T13:00:00+00:00'
        project_id: '1'
        identifier: BB-110
        number: 110
        workflow: bb_work
        title: Ship data-model schema for bb_ticket bundle
        description: <p>Formalize the field list and reference targets for <em>bb_ticket</em> in <code>designbook/data-model.yml</code>.</p>
        state: qualification
        ticket_type: '4'
        recipe: '8'
        labels:
          - '1'
        assignee_user_id: '1'
        priority: 3
        parent_id: '2'
        blocked_by: []
        origin: https://gitlab.example.com/bakers/bakers/-/issues/110
        links: []
        comments: []
        branch_name: null
        closed: false
        closed_date: null
        title_formatted: <a href="/?path=/story/designbook-sections-my-work-scenes--ticket-detail">Ship data-model schema for bb_ticket bundle</a>
        identifier_link: BB-110
        identifier_link_formatted: <a class="font-mono text-data text-text no-underline max-md:inline-flex max-md:items-center max-md:min-h-touch max-md:min-w-touch hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus-ring" href="/?path=/story/designbook-sections-my-work-scenes--ticket-detail">BB-110</a>
        state_icon_formatted: <span role="img" aria-label="Qualification" title="Qualification" class="inline-flex shrink-0 items-center text-text-faint"><svg class="icon inline-block shrink-0" width="20" height="20" aria-hidden="true" focusable="false"><use href="/themes/custom/bb_theme/dist/assets/icons/sprite.svg#status-prepare"></use></svg></span>
        priority_label: Low
        priority_tone: neutral
        created_formatted: 2 weeks ago
        owner_name: ''
        owner_initials: ''
        owner_color: ''
        assignee_name: Christian Wiedemann
        assignee_initials: CW
        assignee_color: attention
        conductor_label: ''
        conductor_mine: false
        stall_reason: ''
        stall_suffix: ''
        run_summary: ''
        run_summary_tone: ''
        run_summary_suffix: ''
        row_accent: ''
        __designbook:
          section: bb_ticket
      - id: '4'
        created: '2026-05-25T14:00:00+00:00'
        changed: '2026-06-10T09:15:00+00:00'
        project_id: '1'
        identifier: BB-118
        number: 118
        workflow: bb_work
        title: Draft ticket_detail component spec
        description: <p>Write the SDC spec for the ticket detail full-view component, covering slots for state bar and comment timeline.</p>
        state: plan
        ticket_type: '4'
        recipe: '8'
        labels:
          - '2'
        assignee_user_id: '2'
        priority: 2
        parent_id: '2'
        blocked_by: []
        origin: https://gitlab.example.com/bakers/bakers/-/issues/118
        links: []
        comments: []
        branch_name: bakers/bb-118-ticket-detail-spec
        closed: false
        closed_date: null
        owner_user_id: '1'
        title_formatted: <a href="/?path=/story/designbook-sections-my-work-scenes--ticket-detail">Draft ticket_detail component spec</a>
        identifier_link: BB-118
        identifier_link_formatted: <a class="font-mono text-data text-text no-underline max-md:inline-flex max-md:items-center max-md:min-h-touch max-md:min-w-touch hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus-ring" href="/?path=/story/designbook-sections-my-work-scenes--ticket-detail">BB-118</a>
        state_icon_formatted: <span role="img" aria-label="Plan" title="Plan" class="inline-flex shrink-0 items-center text-text-faint"><svg class="icon inline-block shrink-0" width="20" height="20" aria-hidden="true" focusable="false"><use href="/themes/custom/bb_theme/dist/assets/icons/sprite.svg#status-prepare"></use></svg></span>
        priority_label: Medium
        priority_tone: neutral
        created_formatted: 3 weeks ago
        owner_name: Christian Wiedemann
        owner_initials: CW
        owner_color: attention
        assignee_name: Sven Gruber
        assignee_initials: SG
        assignee_color: unassigned
        conductor_label: ''
        conductor_mine: false
        stall_reason: no conductor
        stall_suffix: ''
        run_summary: ''
        run_summary_tone: ''
        run_summary_suffix: ''
        row_accent: ''
        __designbook:
          section: bb_ticket
        ticket_comments: '4'
      - id: '5'
        created: '2026-05-15T08:45:00+00:00'
        changed: '2026-06-25T17:20:00+00:00'
        project_id: '1'
        identifier: BB-105
        number: 105
        workflow: bb_work
        title: Review comment-event rendering for typed comments
        description: <p>Confirm <code>spec</code>, <code>summary</code>, and plain <code>comment</code> types each render with distinct visual treatment in the timeline.</p>
        state: review
        ticket_type: '4'
        recipe: '8'
        labels:
          - '2'
          - '3'
        assignee_user_id: '1'
        priority: 2
        parent_id: '2'
        blocked_by: []
        origin: https://gitlab.example.com/bakers/bakers/-/issues/105
        links:
          - uri: https://gitlab.example.com/bakers/bakers/-/merge_requests/80
            title: MR !80 — comment-event rendering
            options:
              bakers:
                kind: mr
        comments: []
        branch_name: bakers/bb-105-comment-event-review
        closed: false
        closed_date: null
        owner_user_id: '2'
        title_formatted: <a href="/?path=/story/designbook-sections-my-work-scenes--ticket-detail">Review comment-event rendering for typed comments</a>
        identifier_link: BB-105
        identifier_link_formatted: <a class="font-mono text-data text-text no-underline max-md:inline-flex max-md:items-center max-md:min-h-touch max-md:min-w-touch hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus-ring" href="/?path=/story/designbook-sections-my-work-scenes--ticket-detail">BB-105</a>
        state_icon_formatted: <span role="img" aria-label="Review" title="Review" class="inline-flex shrink-0 items-center text-text-faint"><svg class="icon inline-block shrink-0" width="20" height="20" aria-hidden="true" focusable="false"><use href="/themes/custom/bb_theme/dist/assets/icons/sprite.svg#status-prepare"></use></svg></span>
        priority_label: Medium
        priority_tone: neutral
        created_formatted: 1 week ago
        owner_name: Sven Gruber
        owner_initials: SG
        owner_color: unassigned
        assignee_name: Christian Wiedemann
        assignee_initials: CW
        assignee_color: attention
        conductor_label: ''
        conductor_mine: false
        stall_reason: ''
        stall_suffix: ''
        run_summary: ''
        run_summary_tone: ''
        run_summary_suffix: ''
        row_accent: attention
        __designbook:
          section: bb_ticket
      - id: '6'
        created: '2026-04-01T08:00:00+00:00'
        changed: '2026-04-20T12:00:00+00:00'
        project_id: '1'
        identifier: BB-90
        number: 90
        workflow: bb_work
        title: Bootstrap bb_theme SDC scaffolding
        description: <p>Initial scaffolding for the theme's single-directory components used by designbook.</p>
        state: done
        ticket_type: '4'
        recipe: '8'
        labels:
          - '3'
        assignee_user_id: '2'
        priority: 3
        parent_id: null
        blocked_by: []
        origin: https://gitlab.example.com/bakers/bakers/-/issues/90
        links: []
        comments: []
        branch_name: bakers/bb-90-sdc-scaffolding
        closed: true
        closed_date: '2026-04-20T12:00:00+00:00'
        title_formatted: <a href="/?path=/story/designbook-sections-my-work-scenes--ticket-detail">Bootstrap bb_theme SDC scaffolding</a>
        identifier_link: BB-90
        identifier_link_formatted: <a class="font-mono text-data text-text no-underline max-md:inline-flex max-md:items-center max-md:min-h-touch max-md:min-w-touch hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus-ring" href="/?path=/story/designbook-sections-my-work-scenes--ticket-detail">BB-90</a>
        state_icon_formatted: <span role="img" aria-label="Done" title="Done" class="inline-flex shrink-0 items-center text-text-faint"><svg class="icon inline-block shrink-0" width="20" height="20" aria-hidden="true" focusable="false"><use href="/themes/custom/bb_theme/dist/assets/icons/sprite.svg#status-prepare"></use></svg></span>
        priority_label: Low
        priority_tone: neutral
        created_formatted: 2 weeks ago
        owner_name: ''
        owner_initials: ''
        owner_color: ''
        assignee_name: Sven Gruber
        assignee_initials: SG
        assignee_color: unassigned
        conductor_label: ''
        conductor_mine: false
        stall_reason: ''
        stall_suffix: ''
        run_summary: ''
        run_summary_tone: ''
        run_summary_suffix: ''
        row_accent: ''
        __designbook:
          section: bb_ticket
      - id: '7'
        created: '2026-06-15T10:00:00+00:00'
        changed: '2026-06-30T16:40:00+00:00'
        project_id: '1'
        identifier: BB-145
        number: 145
        workflow: bb_work
        title: Comment feed region in ticket_detail
        description: <p>Render the ticket comment timeline inside the full view-mode.</p>
        state: working
        ticket_type: '4'
        recipe: '8'
        labels:
          - '2'
        assignee_user_id: '1'
        priority: 2
        parent_id: '1'
        blocked_by: []
        origin: https://gitlab.example.com/bakers/bakers/-/issues/145
        links: []
        comments: []
        branch_name: bakers/bb-145-comment-feed-region
        closed: false
        closed_date: null
        owner_user_id: '1'
        title_formatted: <a href="/?path=/story/designbook-sections-my-work-scenes--ticket-detail">Comment feed region in ticket_detail</a>
        identifier_link: BB-145
        identifier_link_formatted: <a class="font-mono text-data text-text no-underline max-md:inline-flex max-md:items-center max-md:min-h-touch max-md:min-w-touch hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus-ring" href="/?path=/story/designbook-sections-my-work-scenes--ticket-detail">BB-145</a>
        state_icon_formatted: <span role="img" aria-label="Working" title="Working" class="inline-flex shrink-0 items-center text-text"><svg class="icon inline-block shrink-0" width="20" height="20" aria-hidden="true" focusable="false"><use href="/themes/custom/bb_theme/dist/assets/icons/sprite.svg#status-running"></use></svg></span>
        priority_label: Medium
        priority_tone: neutral
        created_formatted: 2 days ago
        owner_name: Christian Wiedemann
        owner_initials: CW
        owner_color: attention
        assignee_name: Christian Wiedemann
        assignee_initials: CW
        assignee_color: attention
        conductor_label: ''
        conductor_mine: false
        stall_reason: frozen
        stall_suffix: 2 hours ago
        run_summary: ''
        run_summary_tone: ''
        run_summary_suffix: ''
        row_accent: ''
        __designbook:
          section: bb_ticket
      - id: '8'
        created: '2026-06-16T09:00:00+00:00'
        changed: '2026-06-29T14:10:00+00:00'
        project_id: '1'
        identifier: BB-146
        number: 146
        workflow: bb_work
        title: Runs, sub-tickets and footprint sections
        description: <p>Add reverse/aggregate regions (runs, sub-tickets, footprint) to the full view-mode.</p>
        state: review
        ticket_type: '4'
        recipe: '8'
        labels:
          - '2'
          - '3'
        assignee_user_id: '2'
        priority: 3
        parent_id: '1'
        blocked_by: []
        origin: https://gitlab.example.com/bakers/bakers/-/issues/146
        links: []
        comments: []
        branch_name: bakers/bb-146-reverse-sections
        closed: false
        closed_date: null
        owner_user_id: '4'
        title_formatted: <a href="/?path=/story/designbook-sections-my-work-scenes--ticket-detail">Runs, sub-tickets and footprint sections</a>
        identifier_link: BB-146
        identifier_link_formatted: <a class="font-mono text-data text-text no-underline max-md:inline-flex max-md:items-center max-md:min-h-touch max-md:min-w-touch hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus-ring" href="/?path=/story/designbook-sections-my-work-scenes--ticket-detail">BB-146</a>
        state_icon_formatted: <span role="img" aria-label="Review" title="Review" class="inline-flex shrink-0 items-center text-text-faint"><svg class="icon inline-block shrink-0" width="20" height="20" aria-hidden="true" focusable="false"><use href="/themes/custom/bb_theme/dist/assets/icons/sprite.svg#status-prepare"></use></svg></span>
        priority_label: Low
        priority_tone: neutral
        created_formatted: 4 days ago
        owner_name: bakers.build agent
        owner_initials: BA
        owner_color: offline
        assignee_name: Sven Gruber
        assignee_initials: SG
        assignee_color: unassigned
        conductor_label: ''
        conductor_mine: false
        stall_reason: ''
        stall_suffix: ''
        run_summary: ''
        run_summary_tone: ''
        run_summary_suffix: ''
        row_accent: attention
        __designbook:
          section: bb_ticket
      - id: '9'
        created: '2026-06-08T09:00:00+00:00'
        changed: '2026-06-29T16:20:00+00:00'
        project_id: '2'
        identifier: NWS-80
        number: 80
        workflow: bb_work
        title: Checkout address step rewrite
        description: <p>Rebuild the address step of the checkout flow so it validates postcodes per country and keeps entered data on a failed submit.</p>
        state: working
        ticket_type: '4'
        recipe: '8'
        labels:
          - '2'
        assignee_user_id: '3'
        priority: 1
        parent_id: null
        blocked_by: []
        origin: https://gitlab.example.com/northwind/shop/-/issues/80
        links:
          - uri: https://gitlab.example.com/northwind/shop/-/merge_requests/41
            title: MR !41 — checkout address step
            options:
              bakers:
                kind: mr
        comments:
          - '4'
          - '5'
          - '6'
          - '7'
        branch_name: feat/nws-80-checkout-address-step
        closed: false
        closed_date: null
        conductor_id: '2'
        time_estimate: 21600
        time_spent: 12600
        environments:
          - '3'
        env_vars: |
          NWS_TARGET=staging
        metrics:
          - name: coverage
            value: '71.5000'
            unit: percent
            recorded: '2026-06-29T16:20:00+00:00'
        cleaned_up: false
        owner_user_id: '3'
        referenced_tickets: []
        title_formatted: <a href="/?path=/story/designbook-sections-my-work-scenes--ticket-detail">Checkout address step rewrite</a>
        identifier_link: NWS-80
        identifier_link_formatted: <a class="font-mono text-data text-text no-underline max-md:inline-flex max-md:items-center max-md:min-h-touch max-md:min-w-touch hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus-ring" href="/?path=/story/designbook-sections-my-work-scenes--ticket-detail">NWS-80</a>
        state_icon_formatted: <span role="img" aria-label="Working" title="Working" class="inline-flex shrink-0 items-center text-text"><svg class="icon inline-block shrink-0" width="20" height="20" aria-hidden="true" focusable="false"><use href="/themes/custom/bb_theme/dist/assets/icons/sprite.svg#status-running"></use></svg></span>
        priority_label: High
        priority_tone: critical
        created_formatted: 5 hours ago
        owner_name: Marieke van Dijk
        owner_initials: MV
        owner_color: lease
        assignee_name: Marieke van Dijk
        assignee_initials: MV
        assignee_color: lease
        conductor_label: mvd · shop
        conductor_mine: false
        stall_reason: ''
        stall_suffix: ''
        run_summary: 1 run · last done
        run_summary_tone: idle
        run_summary_suffix: 1 day ago
        row_accent: running
        __designbook:
          section: bb_ticket
        runs:
          - '4'
        ticket_runs: '9'
        ticket_comments: '9'
      - id: '10'
        created: '2026-06-11T10:30:00+00:00'
        changed: '2026-06-27T09:45:00+00:00'
        project_id: '2'
        identifier: NWS-81
        number: 81
        workflow: bb_work
        title: Cart total ignores per-item discounts
        description: <p>The cart summary sums list prices, so a per-item discount is applied at payment but never shown in the total the customer sees.</p>
        state: review
        ticket_type: '5'
        recipe: '8'
        labels:
          - '3'
        assignee_user_id: '4'
        priority: 1
        parent_id: null
        blocked_by: []
        origin: https://gitlab.example.com/northwind/shop/-/issues/81
        links: []
        comments: []
        branch_name: fix/nws-81-cart-total-discounts
        closed: false
        closed_date: null
        owner_user_id: '3'
        title_formatted: <a href="/?path=/story/designbook-sections-my-work-scenes--ticket-detail">Cart total ignores per-item discounts</a>
        identifier_link: NWS-81
        identifier_link_formatted: <a class="font-mono text-data text-text no-underline max-md:inline-flex max-md:items-center max-md:min-h-touch max-md:min-w-touch hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus-ring" href="/?path=/story/designbook-sections-my-work-scenes--ticket-detail">NWS-81</a>
        state_icon_formatted: <span role="img" aria-label="Review" title="Review" class="inline-flex shrink-0 items-center text-text-faint"><svg class="icon inline-block shrink-0" width="20" height="20" aria-hidden="true" focusable="false"><use href="/themes/custom/bb_theme/dist/assets/icons/sprite.svg#status-prepare"></use></svg></span>
        priority_label: High
        priority_tone: critical
        created_formatted: 6 days ago
        owner_name: Marieke van Dijk
        owner_initials: MV
        owner_color: lease
        assignee_name: bakers.build agent
        assignee_initials: BA
        assignee_color: offline
        conductor_label: ''
        conductor_mine: false
        stall_reason: ''
        stall_suffix: ''
        run_summary: ''
        run_summary_tone: ''
        run_summary_suffix: ''
        row_accent: attention
        __designbook:
          section: bb_ticket
      - id: '11'
        created: '2026-06-24T14:00:00+00:00'
        changed: '2026-06-26T08:10:00+00:00'
        project_id: '2'
        identifier: NWS-82
        number: 82
        workflow: bb_work
        title: Move the staging deploy onto the shared runner
        description: <p>Staging still builds on the retired dedicated runner. Move the pipeline to the shared runner pool and drop the runner-specific cache paths.</p>
        state: qualification
        ticket_type: '6'
        recipe: '9'
        labels:
          - '1'
        assignee_user_id: '3'
        priority: 3
        parent_id: null
        blocked_by: []
        origin: https://gitlab.example.com/northwind/shop/-/issues/82
        links: []
        comments: []
        branch_name: null
        closed: false
        closed_date: null
        environments:
          - '3'
        owner_user_id: '3'
        title_formatted: <a href="/?path=/story/designbook-sections-my-work-scenes--ticket-detail">Move the staging deploy onto the shared runner</a>
        identifier_link: NWS-82
        identifier_link_formatted: <a class="font-mono text-data text-text no-underline max-md:inline-flex max-md:items-center max-md:min-h-touch max-md:min-w-touch hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus-ring" href="/?path=/story/designbook-sections-my-work-scenes--ticket-detail">NWS-82</a>
        state_icon_formatted: <span role="img" aria-label="Qualification" title="Qualification" class="inline-flex shrink-0 items-center text-text-faint"><svg class="icon inline-block shrink-0" width="20" height="20" aria-hidden="true" focusable="false"><use href="/themes/custom/bb_theme/dist/assets/icons/sprite.svg#status-prepare"></use></svg></span>
        priority_label: Low
        priority_tone: neutral
        created_formatted: 1 week ago
        owner_name: Marieke van Dijk
        owner_initials: MV
        owner_color: lease
        assignee_name: Marieke van Dijk
        assignee_initials: MV
        assignee_color: lease
        conductor_label: ''
        conductor_mine: false
        stall_reason: ''
        stall_suffix: ''
        run_summary: ''
        run_summary_tone: ''
        run_summary_suffix: ''
        row_accent: ''
        __designbook:
          section: bb_ticket
  - entity_type: bb_comment
    bundle: bb_comment
    records:
      - id: '1'
        created: '2026-06-02T09:00:00+00:00'
        changed: '2026-06-02T09:00:00+00:00'
        ticket_id: '1'
        author: '1'
        author_name: Christian Wiedemann
        author_initials: CW
        author_color: attention
        type: spec
        body: '<p>Proposed spec: the <code>full</code> view mode renders a state-flow bar (backlog → todo → spec → coding → review → done), a metadata rail (project, priority, assignee, labels), and a comment timeline grouped by type.</p><p>Reference chips for <em>parent</em> and <em>blocked by</em> link to sibling tickets by identifier.</p>'
        __designbook:
          section: bb_ticket
        comment_links:
          - url: /comment/1
            title: Open spec comment
            target: _self
        tag: spec
      - id: '2'
        created: '2026-06-15T13:30:00+00:00'
        changed: '2026-06-15T13:30:00+00:00'
        ticket_id: '1'
        author: '2'
        author_name: Sven Gruber
        author_initials: SG
        author_color: unassigned
        type: summary
        body: <p><strong>Summary:</strong> Component scaffolding for <code>ticket_detail</code> and <code>comment_event</code> is in place. Sample data now covers all six ticket states and three comment types.</p>
        comment_links:
          - url: /comment/2
            title: Open summary comment
            target: _self
        tag: summary
        clamp: true
        clamp_lines: 2
        lead_inline: true
        __designbook:
          section: bb_ticket
      - id: '3'
        created: '2026-06-28T16:00:00+00:00'
        changed: '2026-06-28T16:00:00+00:00'
        ticket_id: '1'
        author: '1'
        author_name: Christian Wiedemann
        author_initials: CW
        author_color: attention
        type: comment
        body: <p>Looks good so far — can we also verify the blocked-by chips render correctly when a ticket has more than one blocker?</p>
        __designbook:
          section: bb_ticket
        comment_links:
          - url: /comment/3
            title: Open comment comment
            target: _self
      - id: '4'
        created: '2026-06-29T15:05:00+00:00'
        changed: '2026-06-29T15:05:00+00:00'
        ticket_id: '9'
        author: '3'
        author_name: Marieke van Dijk
        author_initials: MD
        author_color: lease
        type: spec
        body: <p>Validate the postcode per country using the shop's existing country table, and keep the entered values on a failed submit so nothing is retyped. The step order itself does not change.</p>
        __designbook:
          section: bb_ticket
        comment_links:
          - url: /comment/4
            title: Open spec comment
            target: _self
        tag: spec
      - id: '5'
        created: '2026-06-29T16:20:00+00:00'
        changed: '2026-06-29T16:20:00+00:00'
        ticket_id: '9'
        author: '4'
        author_name: bakers.build agent
        author_initials: GA
        author_color: offline
        type: summary
        body: '<p><strong>Summary:</strong> The address step is rebuilt. Postcodes now validate per country against the shop''s existing country table, and every entered value survives a failed submit, so a rejected write no longer costs the customer their typing.</p><p><strong>What changed.</strong> The step was one controller holding both the country lookup and the postcode rules, which is why adding a country meant editing the validator. The rules moved into a per-country strategy resolved from the country table, so a new country is a table row rather than a code change. The controller kept exactly one job: collect the submitted values, ask the resolved strategy whether they are acceptable, and re-render the step with them still in place when they are not.</p><p><strong>Why the values used to disappear.</strong> The step rebuilt its form from the persisted order rather than from the submitted request, so anything the customer typed after the last successful save was gone by the time the error rendered. The form now rebuilds from the request first and falls back to the order, which is the same ordering the rest of the checkout already used and the reason this was a one-line fix once it was found rather than a rewrite.</p><p><strong>What was tested.</strong> Fourteen postcode formats across nine countries, including the three that are genuinely ambiguous (Ireland''s Eircode, the Netherlands'' four-digit-plus-two-letter form, and Canada''s alternating pattern), plus the two failure paths that matter: an unknown country falling back to a permissive rule rather than refusing, and a submit rejected twice in a row keeping the typed values both times. Coverage on the checkout module is at 71.5%, up from 64.2%, and the two uncovered branches are both in the legacy address importer this ticket does not touch.</p><p><strong>What is deliberately not done.</strong> The country table is still read on every request rather than cached; measured at 0.4ms it is not worth a cache and a cache invalidation path yet, and saying so is cheaper than a reader rediscovering it. Address autocompletion was raised during the work and is not in scope — it needs a third-party provider, a contract and a failure path, so it belongs to its own ticket rather than to this one''s tail end.</p><p><strong>How to look at it.</strong> The pipeline link carries the run; the report link carries the fourteen format cases as named scenarios, which is faster to read than the diff if the question is "does it handle my country".</p>'
        comment_links:
          - url: /comment/5
            title: Open summary comment
            target: _self
        tag: summary
        clamp: true
        clamp_lines: 2
        lead_inline: true
        __designbook:
          section: bb_ticket
      - id: '6'
        created: '2026-06-29T16:35:00+00:00'
        changed: '2026-06-29T16:35:00+00:00'
        ticket_id: '9'
        author: '4'
        author_name: bakers.build agent
        author_initials: GA
        author_color: offline
        type: test
        body: '<p>Fourteen postcode formats across nine countries, each as its own named scenario rather than a table-driven loop, so a failure names the country instead of a row index. The three ambiguous formats are called out separately because they are the ones a regression would hit first: Ireland''s Eircode (no fixed length, letters and digits mixed), the Netherlands'' four digits plus two letters with an optional space, and Canada''s strict alternating letter-digit pattern.</p><p>Two failure paths are covered as deliberately as the happy ones. An unknown country falls back to a permissive rule rather than refusing the address — refusing would make the shop unreachable from any country nobody has added yet, which is a worse failure than accepting a postcode it cannot check. And a submit rejected twice in a row keeps the typed values both times, because the bug being fixed was specifically that the second rejection cleared what the first one had preserved.</p>'
        __designbook:
          section: bb_ticket
        comment_links:
          - url: /comment/6
            title: Open test comment
            target: _self
        tag: test
      - id: '7'
        created: '2026-06-29T17:05:00+00:00'
        changed: '2026-06-29T17:05:00+00:00'
        ticket_id: '9'
        author: '3'
        author_name: Marieke van Dijk
        author_initials: MD
        author_color: lease
        type: review
        body: '<p>Read the strategy resolution twice before I was happy with it. The thing I was looking for and did not find is a silent default: an unknown country resolves to the permissive rule <em>explicitly</em>, and the resolution logs which rule it picked, so "why did this postcode pass" is answerable from the log rather than by reading the table. That is the difference between a fallback and an accident.</p><p>One thing I asked to change and one I did not. The changed one: the country table lookup was inside the loop over submitted fields, so a five-field address hit it five times — hoisted. The one I left: the table is not cached. At 0.4ms it does not pay for a cache invalidation path, and the summary says so, which is what I wanted rather than the cache itself.</p>'
        __designbook:
          section: bb_ticket
        comment_links:
          - url: /comment/7
            title: Open review comment
            target: _self
        tag: review
      - id: '8'
        created: '2026-06-28T17:00:00+00:00'
        changed: '2026-06-28T17:00:00+00:00'
        ticket_id: '1'
        author: '1'
        author_name: Christian Wiedemann
        author_initials: CW
        author_color: attention
        type: handoff-v3
        body: <p>Unknown comment type fixture — the badge must still render <code>handoff-v3</code> with the neutral accent.</p>
        __designbook:
          section: bb_ticket
        comment_links:
          - url: /comment/8
            title: Open handoff-v3 comment
            target: _self
        tag: handoff-v3
      - id: '9'
        created: '2026-06-29T18:00:00+00:00'
        changed: '2026-06-29T18:00:00+00:00'
        ticket_id: '9'
        author: '4'
        author_name: bakers.build agent
        author_initials: GA
        author_color: offline
        type: spec
        body: |
          <table><thead><tr><th>Col A</th><th>Col B</th></tr></thead><tbody><tr><td>alpha</td><td>bravo</td></tr><tr><td>charlie</td><td>delta</td></tr></tbody></table>
          <p>long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad </p>
          <p>long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad </p>
          <p>long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad </p>
          <p>long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad </p>
          <p>long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad </p>
          <p>long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad </p>
          <p>long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad </p>
          <p>long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad </p>
          <p>long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad </p>
          <p>long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad </p>
          <p>long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad </p>
          <p>long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad </p>
          <p>long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad </p>
          <p>long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad </p>
          <p>long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad </p>
          <p>long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad </p>
          <p>long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad </p>
          <p>long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad </p>
          <p>long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad </p>
          <p>long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad </p>
          <p>long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad </p>
          <p>long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad </p>
          <p>long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad </p>
          <p>long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad long-handoff-pad </p>
          <p>BB-657-END-MARKER</p>
        __designbook:
          section: bb_ticket
        comment_links:
          - url: /comment/9
            title: Open spec comment
            target: _self
        tag: spec
      - id: '10'
        created: '2026-06-10T10:00:00+00:00'
        changed: '2026-06-10T10:00:00+00:00'
        ticket_id: '4'
        author: '1'
        author_name: Christian Wiedemann
        author_initials: CW
        author_color: attention
        type: comment
        body: <p>Only comment on BB-118 — canonical navigation has neither previous nor next.</p>
        __designbook:
          section: bb_ticket
        comment_links:
          - url: /comment/10
            title: Open comment comment
            target: _self
  - entity_type: view
    bundle: ticket_runs
    records:
      - id: '1'
        rows:
          - type: entity
            entity_type: bb_run
            bundle: bb_run
            view_mode: teaser
            record: 6
          - type: entity
            entity_type: bb_run
            bundle: bb_run
            view_mode: teaser
            record: 4
          - type: entity
            entity_type: bb_run
            bundle: bb_run
            view_mode: teaser
            record: 5
          - type: entity
            entity_type: bb_run
            bundle: bb_run
            view_mode: teaser
            record: 2
          - type: entity
            entity_type: bb_run
            bundle: bb_run
            view_mode: teaser
            record: 1
          - type: entity
            entity_type: bb_run
            bundle: bb_run
            view_mode: teaser
            record: 0
        __designbook:
          section: tickets
      - id: '9'
        rows:
          - type: entity
            entity_type: bb_run
            bundle: bb_run
            view_mode: teaser
            record: 3
        __designbook:
          section: tickets
  - entity_type: view
    bundle: ticket_comments
    records:
      - id: '1'
        rows:
          - type: entity
            entity_type: bb_comment
            bundle: bb_comment
            view_mode: teaser
            record: 0
          - type: entity
            entity_type: bb_comment
            bundle: bb_comment
            view_mode: teaser
            record: 1
          - type: entity
            entity_type: bb_comment
            bundle: bb_comment
            view_mode: teaser
            record: 2
          - type: entity
            entity_type: bb_comment
            bundle: bb_comment
            view_mode: teaser
            record: 7
        handoffs_rows:
          - type: entity
            entity_type: bb_comment
            bundle: bb_comment
            view_mode: teaser
            record: 0
          - type: entity
            entity_type: bb_comment
            bundle: bb_comment
            view_mode: teaser
            record: 2
          - type: entity
            entity_type: bb_comment
            bundle: bb_comment
            view_mode: teaser
            record: 7
        latest_summary_rows:
          - type: entity
            entity_type: bb_comment
            bundle: bb_comment
            view_mode: teaser
            record: 1
        empty: No ticket summary
        __designbook:
          section: tickets
      - id: '9'
        rows:
          - type: entity
            entity_type: bb_comment
            bundle: bb_comment
            view_mode: teaser
            record: 3
          - type: entity
            entity_type: bb_comment
            bundle: bb_comment
            view_mode: teaser
            record: 4
          - type: entity
            entity_type: bb_comment
            bundle: bb_comment
            view_mode: teaser
            record: 5
          - type: entity
            entity_type: bb_comment
            bundle: bb_comment
            view_mode: teaser
            record: 6
          - type: entity
            entity_type: bb_comment
            bundle: bb_comment
            view_mode: teaser
            record: 8
        handoffs_rows:
          - type: entity
            entity_type: bb_comment
            bundle: bb_comment
            view_mode: teaser
            record: 3
          - type: entity
            entity_type: bb_comment
            bundle: bb_comment
            view_mode: teaser
            record: 5
          - type: entity
            entity_type: bb_comment
            bundle: bb_comment
            view_mode: teaser
            record: 6
          - type: entity
            entity_type: bb_comment
            bundle: bb_comment
            view_mode: teaser
            record: 8
        latest_summary_rows:
          - type: entity
            entity_type: bb_comment
            bundle: bb_comment
            view_mode: teaser
            record: 4
        empty: No ticket summary
        __designbook:
          section: tickets
      - id: '4'
        rows:
          - type: entity
            entity_type: bb_comment
            bundle: bb_comment
            view_mode: teaser
            record: 9
        handoffs_rows:
          - type: entity
            entity_type: bb_comment
            bundle: bb_comment
            view_mode: teaser
            record: 9
        latest_summary_rows: []
        empty: No ticket summary
        __designbook:
          section: tickets
  - entity_type: view
    bundle: ticket_comments
    records:
      - id: '1'
        rows:
          - type: entity
            entity_type: bb_comment
            bundle: bb_comment
            view_mode: teaser
            record: 0
          - type: entity
            entity_type: bb_comment
            bundle: bb_comment
            view_mode: teaser
            record: 1
          - type: entity
            entity_type: bb_comment
            bundle: bb_comment
            view_mode: teaser
            record: 2
          - type: entity
            entity_type: bb_comment
            bundle: bb_comment
            view_mode: teaser
            record: 7
        handoffs_rows:
          - type: entity
            entity_type: bb_comment
            bundle: bb_comment
            view_mode: teaser
            record: 0
          - type: entity
            entity_type: bb_comment
            bundle: bb_comment
            view_mode: teaser
            record: 2
          - type: entity
            entity_type: bb_comment
            bundle: bb_comment
            view_mode: teaser
            record: 7
        latest_summary_rows:
          - type: entity
            entity_type: bb_comment
            bundle: bb_comment
            view_mode: teaser
            record: 1
        empty: No ticket summary
        __designbook:
          section: tickets
      - id: '9'
        rows:
          - type: entity
            entity_type: bb_comment
            bundle: bb_comment
            view_mode: teaser
            record: 3
          - type: entity
            entity_type: bb_comment
            bundle: bb_comment
            view_mode: teaser
            record: 4
          - type: entity
            entity_type: bb_comment
            bundle: bb_comment
            view_mode: teaser
            record: 5
          - type: entity
            entity_type: bb_comment
            bundle: bb_comment
            view_mode: teaser
            record: 6
          - type: entity
            entity_type: bb_comment
            bundle: bb_comment
            view_mode: teaser
            record: 8
        handoffs_rows:
          - type: entity
            entity_type: bb_comment
            bundle: bb_comment
            view_mode: teaser
            record: 3
          - type: entity
            entity_type: bb_comment
            bundle: bb_comment
            view_mode: teaser
            record: 5
          - type: entity
            entity_type: bb_comment
            bundle: bb_comment
            view_mode: teaser
            record: 6
          - type: entity
            entity_type: bb_comment
            bundle: bb_comment
            view_mode: teaser
            record: 8
        latest_summary_rows:
          - type: entity
            entity_type: bb_comment
            bundle: bb_comment
            view_mode: teaser
            record: 4
        empty: No ticket summary
        __designbook:
          section: tickets
      - id: '4'
        rows:
          - type: entity
            entity_type: bb_comment
            bundle: bb_comment
            view_mode: teaser
            record: 9
        handoffs_rows:
          - type: entity
            entity_type: bb_comment
            bundle: bb_comment
            view_mode: teaser
            record: 9
        latest_summary_rows: []
        empty: No ticket summary
        __designbook:
          section: tickets
scenes:
  - path: design-system/design-system.scenes.yml
    file:
      id: debo-design-system
      title: Design System
      description: 'The bakers.build application shell: a collapsible left navigation rail beside a main column that stacks the screen content and the status bar, with the overlay layer for dialogs. BB-332''s action-pattern scenes used to sit here too, because the pattern crosses every section; BB-335 moved every TICKET scene of them into `sections/tickets/tickets.section.scenes.yml`, where the surfaces they demonstrate live. The written rule stayed put: `design-system/action-pattern.md` is still the single copy, and it still binds every section. What is left here is the shell itself — including the deliberate absence of an add action in the chrome, which is a fact about the CHROME rather than about any screen. BB-341 then replaced the navigation this shell carries with the decided information architecture; Groups later joined as its own leaf, so the rail order is My work · Groups · Projects · Settings · Teams. Team row overflow menus and the Team settings dialog were retired: open the team, use the Members tab (IA D12). BB-378 made this file the ONLY place the shell is declared: every screen scene in every section starts with `scene: "design-system:shell"` and fills `content` through `with:`, so the rail and the status bar exist once. BB-503 removed the header/top bar entirely — the shell has no top chrome at all — and moved identity into the rail, where it SPLITS: the workspace switcher (the new `account_switcher`, replacing the retired `workspace_switcher`) at the rail HEAD, and the signed-in account at the rail FOOT as a plain `bb_theme:person` avatar, replacing the retired `user_menu`. The layout rules those screens obey are written in `designbook/design-system/layout.md`.'
      status: planned
      order: 0
      group: Designbook/Design System
      scenes:
        - name: shell
          group: Shell
          section: shell
          docs: |-
            THE ONE SHELL. This scene is what every screen inherits: a section scene opens with `scene: "design-system:shell"` and fills `content` through `with:`, so the rail and the status bar are declared here and nowhere else (BB-378 D1). Before that they were retyped in all four scene files, and commit a60bb0e7 — "align sections with product IA (four places)" — is the receipt for what that cost.
            Its `content` slot is therefore the `$content` PLACEHOLDER rather than a screen, and its `overlay` carries a second one, `$overlay`. Rendered as its own story neither marker has anything to substitute and both show as literal text: that is the injection point made visible, not a rendering fault. What a screen puts in `content` is exactly one `canvas` (D2); what it puts in `$overlay` is its create or confirm surface, or the empty string when it opens none. Both are written up in `designbook/design-system/layout.md`.
            BB-503 REMOVED THE HEADER ENTIRELY. There is no top bar and no `header` slot: neither `shell.component.yml` nor `shell.twig` declares one. The search affordance and its command palette are retired with it and return in a later ticket with a trigger of their own. Identity splits across the rail: the workspace switcher, `account_switcher`, stays at the rail HEAD, filling the sidebar's `workspace` slot — the same position the retired `workspace_switcher` held. It is a disclosure control only when `multiple` is true — with a single workspace it is a plain label, chevron and panel both dropped, because a switcher with nothing to switch to is not a control. The signed-in account moved to the rail FOOT, filling `actions`, as a plain, non-interactive avatar (`bb_theme:person` compact) — there is nothing to switch about it, so it carries no chevron and no panel either.
            The bakers.build application shell with the sidebar expanded, carrying the information architecture the IA target (docs/specs/ia-home-nav-roles-decisions.md) decided, with Groups as its own leaf: My work, Groups, Projects, Settings (workspace entity + Labels on one screen; no separate Labels rail entry; workspace has no members surface), and Teams (with create affordance and one row per team).
            READ HERE (BB-341 C1/C2/C3, Groups inserted as a sibling leaf). Top-level order: My work, Groups, Projects, then Settings as a leaf, then Teams as a GROUP HEADING (disclosure, no destination). Neither heading nor leaves indent children — a team row sits at rail level and is told apart by its MARK. A team row does not expand further. Teams is open here (shell demo default); Settings is closed by default. Groups and Projects are separate destinations; neither is a child of the other.
            The `[+]` on Teams is not a hole in BB-332's rule but the same rule one surface further in. The chrome carries no entity-add action — there is no top bar and the rail's foot carries only identity — because the chrome cannot know whether the screen under it accepts an addition. The Teams row is not generic chrome: it IS the list of teams, its target is the rows directly beneath it, and it never speaks for the screen under it. The false side of that conditional is this chrome itself: nothing in the rail carries an entity-add action, and the injection point below it is empty, so nothing here promises an addition on behalf of a screen it cannot see. The positive side is a screen that owns its own plus — `ticket-list (add action)` in the tickets section.
            NOT SHOWN, deliberately. Nothing binds to a real team: teams do not exist in code yet, so every row, mark and menu target here is sample data. My work is the home (open tickets assigned to the current user; see docs/specs/ia-home-nav-roles-decisions.md). And no JavaScript runs in Storybook, so every disclosure is a markup observation rather than an interaction — which is exactly why each state is a prop rendered as an attribute.
            ONE ISLAND BOUNDARY CROSSES THIS SHELL, AND STORYBOOK RENDERS NONE OF IT (BB-396 D15, amended BB-503). An island is a render array contributed by `IslandWrapper` at request time, so this scene cannot render one and must not pretend to: what follows names the boundary so a reader of the design knows where it falls, and nothing here simulates a swap, a boost or a fragment request. Storybook has no htmx and gets none.
            WHERE IT FALLS, read off the shipped `display_builder_page_layout.page_layout.bb_shell` and not invented here. The `sidebar` slot below is wrapped by `island-rail`, whose swap target is `#island-content`. The `content` slot — the `$content` placeholder every screen fills — is wrapped by `island-content`, and by D1 that is the page's ONE swap target, addressed by its DOM id rather than by a class or a `closest` selector. `header` no longer exists; `footer` and `overlay` stay outside both boundaries: the status bar and any dialog are never replaced.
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
                footer:
                  component: bb_theme:status_bar
                  slots:
                    refresh:
                      component: bb_theme:badge
                      props:
                        label: Auto-refresh on
                        tone: running
                        dot: true
                        suffix: updated 4s ago
                overlay: $overlay
        - name: shell collapsed
          group: Shell
          section: shell
          docs: |-
            The same shell with the sidebar collapsed. Every navigation surface the expanded rail reaches is still reachable: the link rows stay as their icons and the TEAM ROWS STAY AS THEIR MARKS — ticket, dashboard, project, settings, the two team marks. Hiding the teams would have made a surface unreachable in one of the two delivered states, which is the one thing a 56px rail must not do.
            What goes is what a 56px rail cannot honour: the labels, the two group heading rows and the Teams create affordance (no per-team overflow menu). A heading is a label with a chevron and has nothing left when the label goes, and a control whose target is a hidden list is a control that lies. Each of them carries `data-collapse-hidden`, the sidebar's own generic contract, so the rail never has to know what the navigation is made of.
            BB-503: there is no top bar to keep unchanged any more. The account switcher at the rail head reduces to the mark alone, label and chevron dropped, the same way the retired workspace switcher reduced to its mark. The signed-in account at the rail foot reduces to its mark the same way. Content, status bar and overlay boundary are unchanged. Its `content` is the same `$content` injection point the expanded shell carries: this is the collapsed state of the ONE shell, not a second one.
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
                footer:
                  component: bb_theme:status_bar
                  slots:
                    refresh:
                      component: bb_theme:badge
                      props:
                        label: Auto-refresh on
                        tone: running
                        dot: true
                        suffix: updated 4s ago
                overlay: $overlay
        - name: gate
          group: Shell
          section: shell
          docs: |-
            THE SECOND CHROME, and the peer of the shell above rather than a state of it (BB-415 D6). It frames everything that stands BEFORE the product — a surface that is, by definition, outside every workspace — and its first and only inhabitant is the workspace chooser, in `sections/gate/gate.section.scenes.yml`.

            WHY A SCREEN OUTSIDE EVERY WORKSPACE CANNOT USE THE SHELL. The rail is workspace-ambient: its workspace links (`WorkspaceMenuLink`) are denied on a route that carries no workspace, so the shell here would render a navigation whose entries lead nowhere. That reads as a defect rather than as a state, and no amount of prop-setting on the shell fixes it — the absence is in the ROUTE, not in the props.

            IT IS DECLARED HERE FOR EXACTLY THE REASON THE SHELL IS. BB-378 made this file the only place a chrome may be declared, so that a screen scene opens with `scene: "design-system:<chrome>"` and fills `content` rather than retyping the frame. Two chromes now means two declarations in one file, not two files.

            ITS `content` IS THE `$content` PLACEHOLDER, the same injection point the shell carries, so the substitution mechanism is identical and a reader who knows one knows the other. Rendered as its own story the marker has nothing to substitute and shows as literal text: that is the injection point made visible, not a rendering fault.

            NO OVERLAY, NO SEARCH, NO STATUS BAR, and each absence is a decision rather than an omission. Search reaches tickets, runs and conductors — all workspace-scoped, none of them reachable from a page whose whole point is that no workspace has been chosen yet. So when search returns in its own ticket (BB-503 retired the `command_palette` component together with its only trigger), the gate is the one surface that must still not carry it. A status bar reports an auto-refresh over data that is not being shown. And `action-pattern.md` puts every create or confirm surface in the shell's `$overlay`; a gate opens none, because the one action it offers is choosing, and choosing is a navigation.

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
          docs: 'Own-account rail: Account, Conductors and Machines stay at the top. Workspaces (/home) and Log out form a bottom group, in that order, above the footer identity. Both use full-page navigation and remain reachable collapsed or in a short viewport.'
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
                          - title: Conductors
                            url: /user/1/conductors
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
                footer:
                  component: bb_theme:status_bar
                  slots:
                    refresh:
                      component: bb_theme:badge
                      props:
                        label: Auto-refresh on
                        tone: running
                        dot: true
                        suffix: updated 4s ago
                overlay: $overlay
    hash: 78f5d3dbc1197dfcc3d5d6c19fc64f019873b6ab65dd9bb097f4bddde579f671
  - path: sections/tickets/tickets.section.scenes.yml
    file:
      id: tickets
      group: Designbook/Sections/My work
      title: My work
      description: |
        **Product place: My work** (nav home — IA D1/D5/D9). Open tickets assigned to the current user,
        plus ticket detail and ticket actions. The designbook section id stays `tickets` (scene paths and
        sample tags); the product name is **My work**.

        Global Dashboard, Board, Runs and Conductors are **not** sections here. Board lives on **project
        detail** (`projects`). Team stats live on **team** (`settings`, BB-454). Runs appear on ticket
        detail and on project/team lead zones — not as rail destinations.

        BB-335 built the ticket list/detail/action surfaces; they render in Storybook on Designbook
        sample data and are not wired into Drupal yet. Action scenes live here (not in the design system).

        **Screens**

        - `ticket-list` — **My work home (v0)** when scoped to assignee = me and non-terminal states; also
          the full find-a-ticket listing with a `filters`, `active-filters`, and one list row per ticket:
          headline identifier, title, state, priority; meta project, conductor, updated; assignee on the
          right. Sorting is a "Sort by" dropdown in the exposed form, not a column header. The identifier
          is a plain route link.
        - `project-runs-list` — the project Runs tab listing: `view.runs` as one list row per run
          (headline ticket identifier, state, from; meta conductor, agent, started; duration on the right).
        - `ticket-list (add action)` — the same screen stripped to its content header, as the positive side
          of the conditional that says the add affordance is owned by the screen which can receive it. Read
          it against `Shell`, which is the negative side.
        - `my-time` — **My work > My time** (BB-613). The page header is **My time**,
          the sub-line names recorded hours in the workspace, **Record time** is the
          plus, and the My work tabs sit in the header with My time current.
        - `ticket-detail` — **three regions of one `canvas`**, not two columns. BB-331 fixed a
          chronological two-column order and BB-335 superseded it at the design gate, because the
          developer who opens this screen reads it for four questions — what is this about · what was done ·
          what was tested · how can I test it — and not for the order the AI wrote things in. BB-378 then
          moved the arrangement itself from the view mode to the SCREEN: the scene owns the `canvas`, and
          `bb_ticket.bb_ticket.full` emits only the body (see `designbook/design-system/layout.md` § 2).
          1. `canvas.header` — `page_header` with the identifier and title, and no add action because a
             detail screen cannot add; then `ticket_status_band` at full width above the columns: the state
             flow, then the latest `summary` comment, and **below the summary** the links. They sat beside
             it in the first iteration and the human read that as two things competing for one glance.
          2. `canvas.main` — the body from the `full` view mode: About, Run history, and the handoff stream
             LAST, collapsed.
          3. `canvas.inspector` — the sticky trailing column of properties, four inline-editable fields
             first. There is no tab row; tabs hide exactly what an operator scans for.
        - `ticket-create` — ONE surface in **four states**, not four sibling scenes: `ticket-create` is the
          filled one that opens from the list, and `(empty)`, `(rejected)` and `(unresolved context)` are
          its other three. They are state variants of the same dialog, and the contract check asserts that
          the rejected body is byte-equal to the filled one and the unresolved body to the empty one — so
          "a rejected write costs the operator nothing" is a property of the file rather than of how
          carefully somebody re-typed each pill.
        - `ticket-inline-edit` — how a ticket is edited, with one picker panel open.
        - `ticket-cancel` — the one confirmed action left.

        **Layout.** Every scene here inherits the one shell (`scene: "design-system:shell"`) and fills its
        `content` with exactly one `canvas`; headings, regions and spacing follow
        `designbook/design-system/layout.md`, which is the rule document for the layout layer.

        **There is no edit dialog.** Everything is edited inline, in the inspector, where the pick IS the
        write. That is not a gap this section is waiting to fill: it is `action-pattern.md`'s own rule for
        a reversible field, and a dialog that asked for assignee, conductor, estimate, spent, priority and
        labels together was a save-button form wearing the pill grammar. The rail's four inline pickers are
        the mechanism and `ticket-inline-edit` is the reference render for them. **This contradicts this
        ticket's own description**, which names that edit dialog field by field; the human instructed it at
        the third review gate and it is recorded here as a deviation rather than reconciled.

        **There is no transition surface** either, and its absence is likewise a decision rather than an
        omission. The band carried a `Move to review` button opening a confirmation that named the agent run
        it dispatched, and the human removed both at the second review gate — twice stated, against this
        ticket's own description and its qualification handoff. So these screens **read** a ticket's state
        and never write it: the band still shows where the ticket stands, `state` is still not
        inline-editable, and whoever gives the web UI a transition again owns the confirmation rules in
        `action-pattern.md` along with it. BB-332's transition-confirmation scene was dropped rather than
        moved here, for the same reason: moving it would have reintroduced the surface. What it proved
        about the pattern — a confirmation is the `dialog` with prose in its body and two actions, never a
        `confirm_dialog` — is proved by `ticket-cancel`, which is the rule's other confirmed case.
      status: in-progress
      order: 1
      user_flows: |
        - Land on My work (home): see open tickets assigned to me; open one into ticket-detail.
        - Choose facets in the sidebar (full list), read what is chosen in the summary above the rows,
          collapse the panel once the filters are set, open a ticket, read the band first, and edit from
          the inspector.
        - Create a ticket from the list's primary action: the create dialog opens carrying the list's own
          project as its context, and saving returns to the list with the new ticket in it. Where nothing
          resolves that project the dialog asks for it instead of refusing.
        - Edit from the detail screen without leaving it: pick a value in the inspector and the pick is the
          write. Cancel from there too, and that one is confirmed, because it discards the ticket.
        - Leave My work for Projects or a Team when the question is unit load, not my plate.
      ui_requirements: |
        **Entities read**

        - `bb_ticket.bb_ticket` — full view mode for the detail; the LIST is `view.tickets`, a View that
          owns its table, and no view mode of the ticket at all — a listing row was never a view mode.
          The detail needs a place for every meta field: `state_flow`, `assignee_user_id`, `reviewers`, `conductor_id`,
          `priority`, `ticket_type`, `recipe`, `labels`, `time_estimate`, `time_spent`, `branch_name`, `base_branch`,
          `environments`, `env_vars`, `parent_id`, `sub_tickets`, `blocked_by`, `referenced_tickets`,
          `links`.
        - `bb_comment.bb_comment` — the latest `summary` in the band and the handoff stream at the
          bottom of the main region. Reads `body`, `bb_comment_type`, `author_name`, `created`.
        - `bb_comment.review` — private reviews in draft, submitted, accepted and
          rejected states. The current assignee's submitted queue is `pending_reviews`
          on the ticket, kept off the ordinary handoff stream.
        - `bb_run.bb_run` — the run history in the main region. Reads `state`, `started_at`,
          `duration`, `agent`.
        - `bb_term.type`, `bb_term.recipe`, `bb_term.label` — the Type, Recipe and Labels rows in the inspector (Type and Recipe right before Labels), the label facet, and the matching pickers on
          the create dialog.
        - `user.user` — the assignee column, the assignee facet, and the assignee picker in the rail.
        - `bb_conductor.bb_conductor` — the conductor column and the conductor control.
        - `bb_environment.bb_environment` — the environments row in the inspector.
        - `bb_project.bb_project` — the project column and filter.
        - `bb_group.bb_group` — the group filter, through `bb_project.group_id`.
        - `bb_team.bb_team` — the team column and filter, through `bb_project.teams`.

        **Filters**: `group`, `project`, `team`, `state`, `workflow`, `assignee`, `priority`, `label`

        **Not a filter**: the workspace — it switches globally in the shell (BB-327).

        **The eight facets are chosen in a collapsible sidebar, and what is chosen is stated above the
        rows.** The first iteration put them in one row of `filter-bar` pills, and the human asked for the
        reference's model instead: `filters` holds the eight controls down the leading edge — sticky,
        and deliberately not a scroll container, so a facet opened low in the list is not clipped — and
        `active-filters` states the result, one chip per chosen facet reading field, operator and values.
        That summary **sits directly above the rows**, in the results column, left-aligned with the table's
        first column: it describes the results, so it belongs above them rather than among the controls that
        produced it. It spent the third iteration at the top of the aside and moved back out at the fourth
        gate. It renders in exactly ONE place — a second copy in the aside would state the same thing twice,
        and the two would eventually disagree. The operator adapts to how many values there are: one reads
        `is`, several read `is either of`, and a field whose own vocabulary differs overrides it (`includes
        any of` for labels). The list scene no longer composes `filter-bar` at all; the position indicator
        sits in the summary's `meta` slot, beneath the chips. **Nothing is wired**: no query, no URL writing,
        and no saved views — a filter set kept as a favouritable custom view is how the reference persists
        one, and that is the wiring ticket's work.

        **The filter panel collapses**, so the eight controls can be put away once they have been set and
        the table can have the width back. The `Filters` heading is the control that does it: the panel
        composes `collapsible`, so the heading is a real `<summary>` and the controls are the content of a
        native `<details>`. That is the same mechanism the handoff stream uses and for the same measured
        reason — Storybook never calls `Drupal.attachBehaviors`, so a scripted collapse would be a dead
        control on the surface these screens are reviewed on, and a click that answers with nothing is
        worse than no affordance at all. The panel's resting state is expanded; `filters`'s
        `collapsed` prop names the deviation, and the `Collapsed` story is the render of it.

        **The three regions of the detail screen.** Two of the sixteen meta fields do not live in the meta
        column: `state_flow` and `links` are in the band, which is where they answer the questions they
        are read for. Written down here rather than left to look like an omission.

        **The links are grouped by the question each kind answers**, not by kind: Code (`mr`, `branch`),
        Test results (`ci`, `report`), Try it yourself (`ddev`, `design`), More (`doc`) — in that order,
        and a group renders only when it has rows. The grouping is read straight off the `LinkKind` enum,
        so it needs no new field and no agent convention. A `report` link renders richly — its pass/fail
        counts and duration — through the link group's own `kind` dispatch rather than through a row
        component of its own (D7), and it shows only the counts its props carry and fetches nothing. The groups sit
        **below the summary** in the band and lay out as one wrapping row across its full width.

        **The handoff comments go last**, after the run history, collapsed into a native `<details>` whose
        label names what is inside. Once the band carries the latest `summary`, the rest of what an agent
        wrote is archive. The disclosure is native rather than scripted because Storybook never calls
        `Drupal.attachBehaviors`, so a scripted accordion would be a dead control on the review surface —
        and it keeps working with JavaScript disabled entirely.

        **UI patterns**: no tabs on the detail screen. A long handoff comment must not push the inspector
        out of view, which is why that rail is `position: sticky` and deliberately not a scroll container:
        a scroll container would clip every inline picker opened low in it. Both remaining action surfaces —
        create and cancel — follow the action pattern written in
        `designbook/design-system/action-pattern.md`, without variation. The inline edits in the inspector
        commit on an explicit Save beneath them (BB-638), and `state` is deliberately not among them — a property form cannot
        carry a confirmation, and with no transition surface there is nowhere for one to live at all. Where
        a single-step choice has a server-side effect it is **named** at the field, and named quietly: the
        create dialog and the rail's conductor picker carry that sentence in a `consequence_note` rather
        than in a `message`, because `message` offers only status|warning|error and `status` reads as a
        success for something that has not happened yet.

        **A picker states its field, its count and its whole value.** `option_picker` shows the field name
        beside the value rather than swapping one for the other, so a pill reading `backend` cannot be
        mistaken for a field called that; several values render as the first plus `+N`; and an over-long
        value is bounded and truncated with its full text still reachable in the `title` attribute and the
        accessible name. It is the one pre-existing component this ticket modified, by explicit human
        exception.

        **Open for BB-335**: the sample data is tagged with an entity-type name where a section id
        belongs, so no record is tagged for this section; the scenes below pin the record ids they select.
      scenes:
        - name: ticket-list
          group: Screens
          section: tickets
          docs: |-
            The tickets list inside the shell. The content header owns the primary add action.

            The filters aside holds the My work facets in the order the app renders them: the
            Open / Closed / All switch, then Group, Project, Template, State, Parent, Workflow, Created by, Priority and Labels. State counts the open tickets
            listed below and offers the quick choice "Only open states"; Parent offers the tickets
            that have sub-tickets, with their counts (the baa8 filter states). The app's "Has
            sub-tickets" checkbox is not depicted: form_check gets its type from Drupal attributes.

            Above the rows the chosen-facet summary states what the list shows ("My open tickets")
            with the position indicator. The rows are `view.tickets` as the app's views table:
            Ticket (title, identifier, "by" owner, run summary and stall reason), State, Conductor
            and Updated, newest first. Nothing here is wired: no query runs and no filter set is saved.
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
                            title: My work
                            description: The tickets assigned to you in this workspace.
                          slots:
                            actions:
                              component: bb_theme:button
                              props:
                                variant: primary
                                icon_only: false
                                label: New ticket
                                type: button
                              slots:
                                icon:
                                  component: bb_theme:icon
                                  props:
                                    name: plus
                                    size: sm
                            tabs:
                              component: bb_theme:tabs
                              props:
                                label: My work sections
                                items:
                                  - label: Tickets
                                    url: /?path=/story/designbook-sections-my-work-scenes--ticket-list
                                    active: true
                                  - label: My time
                                    url: /?path=/story/designbook-sections-my-work-scenes--my-time
                                    active: false
                                  - label: Insights
                                    url: /?path=/story/designbook-sections-my-work-scenes--stats
                                    active: false
                      filters:
                        - component: bb_theme:filters
                          props:
                            title: Filters
                            label: Ticket facets
                          slots:
                            controls:
                              - component: bb_theme:segmented_control
                                props:
                                  label: Closed rows
                                  items:
                                    - label: Open
                                      url: '?'
                                      active: true
                                    - label: Closed
                                      url: '?closed=only'
                                      active: false
                                    - label: All
                                      url: '?closed=all'
                                      active: false
                              - component: bb_theme:option_picker
                                props:
                                  variant: facet
                                  name: group
                                  label: Group
                                  icon: settings
                                  aria_label: Filter by group. Currently any.
                                  id: filter-group
                                  open: false
                                slots:
                                  options:
                                    component: bb_theme:option_list
                                    props:
                                      multiple: false
                                      clearable: true
                                      options:
                                        - value: keytec
                                          label: keytec
                                          selected: false
                                        - value: northwind
                                          label: Northwind
                                          selected: false
                                      clear_label: Any group
                              - component: bb_theme:option_picker
                                props:
                                  variant: facet
                                  name: project
                                  label: Project
                                  icon: dashboard
                                  aria_label: Filter by project. Currently any.
                                  id: filter-project
                                  open: false
                                  searchable: true
                                  search_placeholder: Search projects
                                  search_label: Search projects
                                slots:
                                  options:
                                    component: bb_theme:option_list
                                    props:
                                      multiple: false
                                      clearable: true
                                      options:
                                        - value: bakers
                                          label: bakers.build Platform
                                          selected: false
                                        - value: northwind-shop
                                          label: Northwind Shop
                                          selected: false
                                      clear_label: Any project
                              - component: bb_theme:option_picker
                                props:
                                  variant: facet
                                  name: template
                                  label: Template
                                  aria_label: Filter by template. Currently any.
                                  id: filter-template
                                  open: false
                                  searchable: true
                                  search_placeholder: Search templates
                                  search_label: Search templates
                                slots:
                                  options:
                                    component: bb_theme:option_list
                                    props:
                                      multiple: false
                                      clearable: true
                                      options: []
                                      clear_label: Any template
                              - component: bb_theme:option_picker
                                props:
                                  variant: facet
                                  name: state
                                  label: State
                                  icon: board
                                  aria_label: Filter by state. Currently Working, Review, Plan.
                                  id: filter-state
                                  open: false
                                  multiple: true
                                  values:
                                    - working
                                    - review
                                    - plan
                                  value_labels:
                                    - Working
                                    - Review
                                    - Plan
                                slots:
                                  options:
                                    component: bb_theme:option_list
                                    props:
                                      multiple: true
                                      clearable: true
                                      options:
                                        - value: working
                                          label: Working
                                          selected: true
                                          count: '3'
                                        - value: review
                                          label: Review
                                          selected: true
                                          count: '3'
                                        - value: qualification
                                          label: Qualification
                                          selected: false
                                          count: '1'
                                        - value: plan
                                          label: Plan
                                          selected: true
                                          count: '1'
                                      input_name: state
                                      input_type: checkbox
                                      clear_label: Any state
                                      clear_url: '?closed=all'
                                      quick_choices:
                                        - label: Only open states
                                          values:
                                            - qualification
                                            - plan
                                            - working
                                            - review
                              - component: bb_theme:option_picker
                                props:
                                  variant: facet
                                  name: parent
                                  label: Parent
                                  aria_label: Filter by parent. Currently any.
                                  id: filter-parent
                                  open: false
                                  searchable: true
                                  search_placeholder: Search parents
                                  search_label: Search parents
                                slots:
                                  options:
                                    component: bb_theme:option_list
                                    props:
                                      multiple: false
                                      clearable: true
                                      heading: Parent tickets
                                      hint: ↑↓ select · Enter apply · Esc close
                                      options:
                                        - value: BB-100
                                          key: BB-100
                                          label: Designbook coverage for core bakers.build entities
                                          selected: false
                                          count: '3'
                                        - value: BB-142
                                          key: BB-142
                                          label: Add designbook entity view-mode for bb_ticket
                                          selected: false
                                          count: '2'
                                      clear_label: Any parent
                              - component: bb_theme:option_picker
                                props:
                                  variant: facet
                                  name: workflow
                                  label: Workflow
                                  icon: run
                                  aria_label: Filter by workflow. Currently any.
                                  id: filter-workflow
                                  open: false
                                slots:
                                  options:
                                    component: bb_theme:option_list
                                    props:
                                      multiple: false
                                      clearable: true
                                      options:
                                        - value: bb_work
                                          label: Plan/Work/Review
                                          selected: false
                                      clear_label: Any workflow
                              - component: bb_theme:option_picker
                                props:
                                  variant: facet
                                  name: owner
                                  label: Created by
                                  icon: user
                                  aria_label: Filter by created by. Currently any.
                                  id: filter-owner
                                  open: false
                                  searchable: true
                                  search_placeholder: Search people
                                  search_label: Search people
                                slots:
                                  options:
                                    component: bb_theme:option_list
                                    props:
                                      multiple: false
                                      clearable: true
                                      options:
                                        - value: '1'
                                          label: Christian Wiedemann
                                          selected: false
                                        - value: '2'
                                          label: Sven Gruber
                                          selected: false
                                        - value: '3'
                                          label: Marieke van Dijk
                                          selected: false
                                        - value: '4'
                                          label: bakers.build agent
                                          selected: false
                                      clear_label: Anyone
                              - component: bb_theme:option_picker
                                props:
                                  variant: facet
                                  name: priority
                                  label: Priority
                                  aria_label: Filter by priority. Currently any.
                                  id: filter-priority
                                  open: false
                                  multiple: true
                                slots:
                                  options:
                                    component: bb_theme:option_list
                                    props:
                                      multiple: true
                                      clearable: true
                                      options:
                                        - value: '1'
                                          label: P1
                                          selected: false
                                          description: High
                                        - value: '2'
                                          label: P2
                                          selected: false
                                          description: Medium
                                        - value: '3'
                                          label: P3
                                          selected: false
                                          description: Low
                                      clear_label: Any priority
                              - component: bb_theme:option_picker
                                props:
                                  variant: facet
                                  name: label
                                  label: Labels
                                  icon: tag
                                  aria_label: Filter by labels. Currently any.
                                  id: filter-label
                                  open: false
                                  multiple: true
                                slots:
                                  options:
                                    component: bb_theme:option_list
                                    props:
                                      multiple: true
                                      clearable: true
                                      options:
                                        - value: '1'
                                          label: backend
                                          selected: false
                                        - value: '2'
                                          label: ui
                                          selected: false
                                        - value: '3'
                                          label: bug
                                          selected: false
                                      clear_label: Any label
                                      creatable: true
                                      create_label: label
                      main:
                        - component: bb_theme:filters
                          props:
                            layout: bar
                            label: Search tickets
                          slots:
                            controls:
                              - component: bb_theme:zone
                                props:
                                  inset: none
                                  gap: sm
                                slots:
                                  content:
                                    - component: bb_theme:form_label
                                      props:
                                        for: edit-tickets-title
                                      slots:
                                        title: Title
                                    - component: bb_theme:form_input
                                      props:
                                        type: search
                                        id: edit-tickets-title
                                        name: title
                                        value: ''
                              - component: bb_theme:zone
                                props:
                                  inset: none
                                  gap: sm
                                slots:
                                  content:
                                    - component: bb_theme:form_label
                                      props:
                                        for: edit-sort-bef-combine
                                      slots:
                                        title: Sort by
                                    - component: bb_theme:form_select
                                      props:
                                        id: edit-sort-bef-combine
                                        name: sort_bef_combine
                                        options:
                                          - value: changed_DESC
                                            label: Updated, newest first
                                            selected: true
                                          - value: changed_ASC
                                            label: Updated, oldest first
                                          - value: identifier_ASC
                                            label: Identifier A–Z
                                          - value: identifier_DESC
                                            label: Identifier Z–A
                                          - value: state_ASC
                                            label: State ID A–Z
                                          - value: state_DESC
                                            label: State ID Z–A
                                          - value: priority_ASC
                                            label: Priority, highest first
                                          - value: priority_DESC
                                            label: Priority, lowest first
                        - component: bb_theme:active-filters
                          props:
                            label: Chosen facets
                            empty_label: My open tickets
                            facets:
                              - field: State
                                operator: is any of
                                values:
                                  - Working
                                  - Review
                                  - Plan
                                remove_url: '?'
                          slots:
                            meta:
                              component: bb_theme:collection-position
                              props:
                                from: 1
                                to: 7
                                total: 7
                                noun: tickets
                        - entity: view.tickets
                          view_mode: default
                          record: 1
        - name: ticket-list (add action)
          group: Screens
          section: tickets
          docs: |-
            The POSITIVE side of BB-332's D16 conditional, isolated: a screen that CAN add, and therefore owns the add action itself. The `+` is icon-only, primary and right-aligned in the content header, and it opens the create dialog of the four scenes below.
            It is a BUTTON, deliberately — not a link to an add route. A create surface is a dialog in the shell's overlay slot precisely because a standalone route loses the list context (action-pattern.md, "Create and edit surfaces"), so a `+` pointing at /bakers/ticket/add would contradict the pattern it is supposed to demonstrate. Like the dialog's own close control it carries no handler here: opening the dialog is runtime work and sits on the same side of the boundary as modality and focus trapping.
            Read this beside the Shell scene in design-system.scenes.yml, which is the negative side — a screen with no add action, and a shell whose chrome carries none either. A conditional shown only in its true state is not shown at all, which is why this costs a scene rather than a sentence. The negative side stayed in the design system on purpose: a shell that carries no entity-add action is a fact about the CHROME, not about tickets.
            The rule: the add affordance is owned by the screen that can receive the addition. A global add button in the chrome is Drupal's route-derived add logic wearing a toolbar — the chrome cannot know what the screen under it accepts, so it either shows an action that sometimes lies or hides one that sometimes puzzles. On a screen that cannot add, the affordance is ABSENT, not disabled and not hidden.
            Do not confuse that with the unresolved-context state below, which behaves differently: absent means this screen cannot add at all; present with unresolved context means it can add and is missing a required value the operator can supply inside the dialog.
            It carries no filters aside, which is what keeps it distinct from `ticket-list`: this scene is about the header's action and nothing else, and the rows are there so it is a list rather than a bare header. The rows are `view.tickets` — the same View the `ticket-list` screen shows, and there is no second row set to keep in step with it. The scene moved here from the design system, where it composed the Gin-era `ticket-row`; it now demonstrates no row component at all, because there is no such thing.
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
                            title: Tickets
                            description: 24 open, 3 waiting on input
                          slots:
                            actions:
                              component: bb_theme:button
                              props:
                                variant: primary
                                icon_only: true
                                label: New ticket
                                type: button
                              slots:
                                icon:
                                  component: bb_theme:icon
                                  props:
                                    name: plus
                                    size: sm
                      main:
                        - entity: view.tickets
                          view_mode: default
                          record: 0
        - name: my-time
          group: Screens
          section: tickets
          docs: 'The time calendar (BB-640): a week strip with each day''s total and the week total, then the day rows (Day) or a read-only week grid (Week). Totals come from the authorized dataset, not from one page. MY WORK > MY TIME, Day mode on Tue 2026-11-03: own entries of this workspace, Open on each own entry, Record time is the plus.'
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
                            title: My time
                            description: Your recorded hours in keytec
                          slots:
                            actions:
                              component: bb_theme:button
                              props:
                                variant: primary
                                icon_only: true
                                label: Record time
                                type: button
                              slots:
                                icon:
                                  component: bb_theme:icon
                                  props:
                                    name: plus
                                    size: sm
                            tabs:
                              component: bb_theme:tabs
                              props:
                                label: My work sections
                                items:
                                  - label: Tickets
                                    url: /?path=/story/designbook-sections-my-work-scenes--ticket-list
                                    active: false
                                  - label: My time
                                    url: /?path=/story/designbook-sections-my-work-scenes--my-time
                                    active: true
                                  - label: Insights
                                    url: /?path=/story/designbook-sections-my-work-scenes--stats
                                    active: false
                      filters:
                        - component: bb_theme:filters
                          props:
                            title: Filters
                            label: Time filters
                          slots:
                            controls:
                              - component: bb_theme:segmented_control
                                props:
                                  label: Period
                                  items:
                                    - label: Day
                                      url: '?mode=day'
                                      active: true
                                    - label: Week
                                      url: '?mode=week'
                                      active: false
                              - component: bb_theme:option_picker
                                props:
                                  label: Project
                                  name: project
                                  id: time-project
                                  icon: project
                                  open: false
                                  value_label: ''
                                  values: []
                                slots:
                                  options:
                                    component: bb_theme:option_list
                                    props:
                                      multiple: false
                                      options:
                                        - value: keytec · Time capture
                                          label: keytec · Time capture
                                          selected: false
                                        - value: keytec · Time capture two
                                          label: keytec · Time capture two
                                          selected: false
                                        - value: API home · API home
                                          label: API home · API home
                                          selected: false
                      main:
                        - component: bb_theme:active-filters
                          props:
                            label: Chosen period
                            empty_label: This week
                            facets:
                              - field: Day
                                values:
                                  - '2026-11-03'
                        - component: bb_theme:week-strip
                          props:
                            label: Days of week 2026-11-02
                            days:
                              - weekday: Mon
                                date: '02'
                                total: '0:00'
                                url: '?mode=day&date=2026-11-02'
                                active: false
                                aria_label: Mon 2026-11-02, 0:00
                              - weekday: Tue
                                date: '03'
                                total: '2:30'
                                url: '?mode=day&date=2026-11-03'
                                active: true
                                aria_label: Tue 2026-11-03, 2:30
                              - weekday: Wed
                                date: '04'
                                total: '0:00'
                                url: '?mode=day&date=2026-11-04'
                                active: false
                                aria_label: Wed 2026-11-04, 0:00
                              - weekday: Thu
                                date: '05'
                                total: '0:00'
                                url: '?mode=day&date=2026-11-05'
                                active: false
                                aria_label: Thu 2026-11-05, 0:00
                              - weekday: Fri
                                date: '06'
                                total: '0:00'
                                url: '?mode=day&date=2026-11-06'
                                active: false
                                aria_label: Fri 2026-11-06, 0:00
                              - weekday: Sat
                                date: '07'
                                total: '0:00'
                                url: '?mode=day&date=2026-11-07'
                                active: false
                                aria_label: Sat 2026-11-07, 0:00
                              - weekday: Sun
                                date: '08'
                                total: '2:00'
                                url: '?mode=day&date=2026-11-08'
                                active: false
                                aria_label: Sun 2026-11-08, 2:00
                            total_label: Week total
                            total: '4:30'
                        - component: bb_theme:text
                          props:
                            text: 'Total recorded time: 2:30'
                        - component: bb_theme:list
                          props:
                            items:
                              - cells:
                                  project:
                                    kind: link
                                    value: keytec · Time capture
                                    url: '#'
                                  description:
                                    kind: text
                                    value: Overview A P 1:15
                                  duration:
                                    kind: text
                                    value: '1:15'
                                  ticket:
                                    kind: link
                                    value: TIME-12 Capture form
                                    url: '#'
                                  open:
                                    kind: link
                                    value: Open
                                    url: '#'
                              - cells:
                                  project:
                                    kind: link
                                    value: keytec · Time capture
                                    url: '#'
                                  description:
                                    kind: text
                                    value: Overview A P 0:45
                                  duration:
                                    kind: text
                                    value: '0:45'
                                  open:
                                    kind: link
                                    value: Open
                                    url: '#'
                              - cells:
                                  project:
                                    kind: link
                                    value: keytec · Time capture two
                                    url: '#'
                                  description:
                                    kind: text
                                    value: Overview A Q 0:30
                                  duration:
                                    kind: text
                                    value: '0:30'
                                  open:
                                    kind: link
                                    value: Open
                                    url: '#'
                            pattern:
                              headline:
                                - project
                                - ticket
                              meta:
                                - person
                              description:
                                - description
                              right:
                                - duration
                                - open
        - name: my-time-week
          group: Screens
          section: tickets
          docs: 'The time calendar (BB-640): a week strip with each day''s total and the week total, then the day rows (Day) or a read-only week grid (Week). Totals come from the authorized dataset, not from one page. MY TIME in Week mode: one grid row per project and ticket; a value opens that day narrowed to the row.'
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
                            title: My time
                            description: Your recorded hours in keytec
                          slots:
                            actions:
                              component: bb_theme:button
                              props:
                                variant: primary
                                icon_only: true
                                label: Record time
                                type: button
                              slots:
                                icon:
                                  component: bb_theme:icon
                                  props:
                                    name: plus
                                    size: sm
                            tabs:
                              component: bb_theme:tabs
                              props:
                                label: My work sections
                                items:
                                  - label: Tickets
                                    url: /?path=/story/designbook-sections-my-work-scenes--ticket-list
                                    active: false
                                  - label: My time
                                    url: /?path=/story/designbook-sections-my-work-scenes--my-time
                                    active: true
                                  - label: Insights
                                    url: /?path=/story/designbook-sections-my-work-scenes--stats
                                    active: false
                      main:
                        - component: bb_theme:filters
                          props:
                            label: Time filters
                            layout: bar
                          slots:
                            controls:
                              - component: bb_theme:segmented_control
                                props:
                                  label: Period
                                  items:
                                    - label: Day
                                      url: '?mode=day'
                                      active: false
                                    - label: Week
                                      url: '?mode=week'
                                      active: true
                              - component: bb_theme:option_picker
                                props:
                                  label: Project
                                  name: project
                                  id: time-project
                                  icon: project
                                  open: false
                                  value_label: ''
                                  values: []
                                slots:
                                  options:
                                    component: bb_theme:option_list
                                    props:
                                      multiple: false
                                      options:
                                        - value: keytec · Time capture
                                          label: keytec · Time capture
                                          selected: false
                                        - value: keytec · Time capture two
                                          label: keytec · Time capture two
                                          selected: false
                                        - value: API home · API home
                                          label: API home · API home
                                          selected: false
                        - component: bb_theme:active-filters
                          props:
                            label: Chosen period
                            empty_label: This week
                            facets:
                              - field: Week
                                values:
                                  - 2026-11-02 through 2026-11-08
                        - component: bb_theme:text
                          props:
                            text: Week total 4:30
                        - component: bb_theme:table
                          props:
                            columns:
                              - key: label
                                label: Project
                                row_header: true
                              - key: '2026-11-02'
                                label: Mon 02
                                num: true
                                sublabel: '0:00'
                              - key: '2026-11-03'
                                label: Tue 03
                                num: true
                                sublabel: '2:30'
                              - key: '2026-11-04'
                                label: Wed 04
                                num: true
                                sublabel: '0:00'
                              - key: '2026-11-05'
                                label: Thu 05
                                num: true
                                sublabel: '0:00'
                              - key: '2026-11-06'
                                label: Fri 06
                                num: true
                                sublabel: '0:00'
                              - key: '2026-11-07'
                                label: Sat 07
                                num: true
                                sublabel: '0:00'
                              - key: '2026-11-08'
                                label: Sun 08
                                num: true
                                sublabel: '2:00'
                              - key: total
                                label: Total
                                num: true
                            rows:
                              - cells:
                                  label:
                                    kind: text
                                    value: keytec · Time capture
                                  '2026-11-02':
                                    kind: text
                                    value: –
                                    emphasis: faint
                                  '2026-11-03':
                                    kind: link
                                    value: '2:00'
                                    url: '?mode=day&date=2026-11-03'
                                  '2026-11-04':
                                    kind: text
                                    value: –
                                    emphasis: faint
                                  '2026-11-05':
                                    kind: text
                                    value: –
                                    emphasis: faint
                                  '2026-11-06':
                                    kind: text
                                    value: –
                                    emphasis: faint
                                  '2026-11-07':
                                    kind: text
                                    value: –
                                    emphasis: faint
                                  '2026-11-08':
                                    kind: link
                                    value: '2:00'
                                    url: '?mode=day&date=2026-11-08'
                                  total:
                                    kind: text
                                    value: '4:00'
                              - cells:
                                  label:
                                    kind: text
                                    value: keytec · Time capture two
                                  '2026-11-02':
                                    kind: text
                                    value: –
                                    emphasis: faint
                                  '2026-11-03':
                                    kind: link
                                    value: '0:30'
                                    url: '?mode=day&date=2026-11-03'
                                  '2026-11-04':
                                    kind: text
                                    value: –
                                    emphasis: faint
                                  '2026-11-05':
                                    kind: text
                                    value: –
                                    emphasis: faint
                                  '2026-11-06':
                                    kind: text
                                    value: –
                                    emphasis: faint
                                  '2026-11-07':
                                    kind: text
                                    value: –
                                    emphasis: faint
                                  '2026-11-08':
                                    kind: text
                                    value: –
                                    emphasis: faint
                                  total:
                                    kind: text
                                    value: '0:30'
                            row_height: md
        - name: my-time-empty
          group: Screens
          section: tickets
          docs: 'The time calendar (BB-640): a week strip with each day''s total and the week total, then the day rows (Day) or a read-only week grid (Week). Totals come from the authorized dataset, not from one page. MY TIME for an empty week: every total is 0:00 and the empty state names the period.'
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
                            title: My time
                            description: Your recorded hours in keytec
                          slots:
                            actions:
                              component: bb_theme:button
                              props:
                                variant: primary
                                icon_only: true
                                label: Record time
                                type: button
                              slots:
                                icon:
                                  component: bb_theme:icon
                                  props:
                                    name: plus
                                    size: sm
                            tabs:
                              component: bb_theme:tabs
                              props:
                                label: My work sections
                                items:
                                  - label: Tickets
                                    url: /?path=/story/designbook-sections-my-work-scenes--ticket-list
                                    active: false
                                  - label: My time
                                    url: /?path=/story/designbook-sections-my-work-scenes--my-time
                                    active: true
                                  - label: Insights
                                    url: /?path=/story/designbook-sections-my-work-scenes--stats
                                    active: false
                      filters:
                        - component: bb_theme:filters
                          props:
                            title: Filters
                            label: Time filters
                          slots:
                            controls:
                              - component: bb_theme:segmented_control
                                props:
                                  label: Period
                                  items:
                                    - label: Day
                                      url: '?mode=day'
                                      active: false
                                    - label: Week
                                      url: '?mode=week'
                                      active: true
                              - component: bb_theme:option_picker
                                props:
                                  label: Project
                                  name: project
                                  id: time-project
                                  icon: project
                                  open: false
                                  value_label: ''
                                  values: []
                                slots:
                                  options:
                                    component: bb_theme:option_list
                                    props:
                                      multiple: false
                                      options:
                                        - value: keytec · Time capture
                                          label: keytec · Time capture
                                          selected: false
                                        - value: keytec · Time capture two
                                          label: keytec · Time capture two
                                          selected: false
                                        - value: API home · API home
                                          label: API home · API home
                                          selected: false
                      main:
                        - component: bb_theme:active-filters
                          props:
                            label: Chosen period
                            empty_label: This week
                        - component: bb_theme:week-strip
                          props:
                            label: Days of week 2026-07-06
                            days:
                              - weekday: Mon
                                date: '06'
                                total: '0:00'
                                url: '?mode=day&date=2026-07-06'
                                active: false
                                aria_label: Mon 2026-07-06, 0:00
                              - weekday: Tue
                                date: '07'
                                total: '0:00'
                                url: '?mode=day&date=2026-07-07'
                                active: false
                                aria_label: Tue 2026-07-07, 0:00
                              - weekday: Wed
                                date: '08'
                                total: '0:00'
                                url: '?mode=day&date=2026-07-08'
                                active: false
                                aria_label: Wed 2026-07-08, 0:00
                              - weekday: Thu
                                date: '09'
                                total: '0:00'
                                url: '?mode=day&date=2026-07-09'
                                active: false
                                aria_label: Thu 2026-07-09, 0:00
                              - weekday: Fri
                                date: '10'
                                total: '0:00'
                                url: '?mode=day&date=2026-07-10'
                                active: false
                                aria_label: Fri 2026-07-10, 0:00
                              - weekday: Sat
                                date: '11'
                                total: '0:00'
                                url: '?mode=day&date=2026-07-11'
                                active: false
                                aria_label: Sat 2026-07-11, 0:00
                              - weekday: Sun
                                date: '12'
                                total: '0:00'
                                url: '?mode=day&date=2026-07-12'
                                active: false
                                aria_label: Sun 2026-07-12, 0:00
                            total_label: Week total
                            total: '0:00'
                        - component: bb_theme:text
                          props:
                            text: 'Total recorded time: 0:00'
                        - component: bb_theme:empty-state
                          props:
                            message: No time entries for this period.
                            icon: clock
                            compact: true
        - name: ticket-detail
          group: Screens
          section: tickets
          docs: |-
            The ticket detail in its THREE regions (C2), rendered from the full view mode of the pinned sample record BB-142. The content header names the ticket and owns no add action, because a detail screen cannot add; its sub-line ends with the claiming conductor as a lease badge. Beneath it the status band runs the full width and answers three of the four questions a developer opens this screen with: where the ticket stands (the state flow), what was done (the latest summary comment), and what was tested plus how to try it (the links, grouped by the question each kind answers rather than by kind).
            The links sit BELOW the summary; from lg up their groups share one row, so the band stays compact with a summary clamped to two lines (Show more opens the rest). In the first iteration they sat beside it in a 280px column, and the human read that as two things competing for the one glance the band exists to serve — with the narrow column wrapping every group label into two lines as well.
            The band offers no transition control. It carried one, opening a confirmation that named the agent run it dispatched, and the human removed the whole surface at the second review gate. So this screen reads the ticket's state and never writes it, and state is still not an inline picker in the rail.
            Only then come the two columns. The main region carries the description, the run history, and the handoff stream LAST — collapsed, recessive, and labelled with what it holds. The inspector on the right is sticky rather than a scroll container, and its five reversible fields come first as inline pickers that commit through the Save button below them.
            There is no tab row anywhere on this screen.
            IN DRUPAL THIS SCREEN RENDERS INSIDE THE SHELL'S CONTENT ISLAND, island-content (BB-414). That boundary is declared by the shipped page layout and not by anything here: the layout wraps its `content` slot in an island whose `swap_target` is empty, meaning the container itself, and the route's body is what lands in it. The screen adds no island of its own — a nested one would have to boost to NULL anyway, because `hx-select-oob` is closest-wins and a second boundary inside the first would silently stop the ancestor from updating.
            Storybook renders no island behaviour and cannot: it never calls Drupal.attachBehaviors. What you see below is the composition, never the swap. Whether a click keeps the document is observable only in a browser against Drupal, which is why the island half of this screen is held by the Playwright feature, and why every control on this scene is inert.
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
                            title: BB-142 · Add designbook entity view-mode for bb_ticket
                            description: bakers.build Platform · Plan/Work/Review · assigned to Christian Wiedemann · created by Christian Wiedemann · 1 month ago · cw · framework
                          slots:
                            subline:
                              - component: bb_theme:text
                                props:
                                  text: 'bakers.build Platform · Plan/Work/Review · assigned to Christian Wiedemann · created by Christian Wiedemann · 1 month ago · '
                                  as: span
                                  size: meta
                                  tone: faint
                              - component: bb_theme:badge
                                props:
                                  label: cw · framework
                                  tone: lease
                                  mono: true
                                  icon: lock
                        - component: bb_theme:summary-band
                          slots:
                            flow:
                              component: bb_theme:state-flow
                              props:
                                states:
                                  - backlog
                                  - qualification
                                  - plan
                                  - working
                                  - review
                                  - done
                                current: working
                                label: Workflow
                            summary:
                              entity: view.ticket_comments
                              view_mode: latest_summary
                              record: 0
                            links:
                              - component: bb_theme:link-group
                                props:
                                  label: Origin
                                  links:
                                    - url: https://gitlab.example.com/bakers/bakers/-/issues/142
                                      title: https://gitlab.example.com/bakers/bakers/-/issues/142
                                      kind: doc
                              - component: bb_theme:link-group
                                props:
                                  label: Code
                                  links:
                                    - url: https://gitlab.example.com/bakers/bakers/-/merge_requests/88
                                      title: MR !88 — designbook entity view-mode
                                      kind: mr
                                    - url: https://gitlab.example.com/bakers/bakers/-/tree/bakers/bb-142-designbook-entity-view-mode
                                      title: bakers/bb-142-designbook-entity-view-mode
                                      kind: branch
                              - component: bb_theme:link-group
                                props:
                                  label: Test results
                                  links:
                                    - url: https://gitlab.example.com/bakers/bakers/-/pipelines/48213
                                      title: 'Pipeline #48213 (passed)'
                                      kind: ci
                                    - url: https://gitlab.example.com/bakers/bakers/-/jobs/48213/artifacts/file/playwright-report/index.html
                                      title: Playwright BDD report — 48 scenarios
                                      kind: report
                                      passed: 46
                                      failed: 2
                                      duration: 3m 41s
                              - component: bb_theme:link-group
                                props:
                                  label: Try it yourself
                                  links:
                                    - url: https://bb-142.ddev.site/bakers/ticket
                                      title: Tickets screen on the bb-142 worktree
                                      kind: ddev
                              - component: bb_theme:link-group
                                props:
                                  label: More
                                  links:
                                    - url: https://bakers.example.com/docs/designbook
                                      title: Designbook docs
                                      kind: doc
                      main:
                        - entity: bb_ticket.bb_ticket
                          view_mode: full
                          select: $[id='1']
                      inspector:
                        - component: bb_theme:inspector
                          slots:
                            rows:
                              - component: bb_theme:form
                                slots:
                                  lines:
                                    - component: bb_theme:list
                                      props:
                                        layout: plain
                                        items:
                                          - cells:
                                              label:
                                                kind: text
                                                value: Assignee
                                                emphasis: faint
                                              value:
                                                kind: picker
                                                label: Assignee
                                                picker_id: meta-assignee
                                                multiple: false
                                                clearable: true
                                                clear_label: Unassigned
                                                open: false
                                                value_labels:
                                                  - Christian Wiedemann
                                                options:
                                                  - value: '1'
                                                    label: Christian Wiedemann
                                                    selected: true
                                                  - value: '2'
                                                    label: Sven Gruber
                                                    selected: false
                                                  - value: '3'
                                                    label: Marieke van Dijk
                                                    selected: false
                                          - cells:
                                              label:
                                                kind: text
                                                value: Reviewers
                                                emphasis: faint
                                              value:
                                                kind: picker
                                                label: Reviewers
                                                icon: user
                                                picker_id: meta-reviewers
                                                multiple: true
                                                searchable: true
                                                selected_chips: true
                                                clearable: true
                                                clear_label: No reviewers
                                                open: false
                                                value_labels: []
                                                selected: []
                                                options:
                                                  - value: '4'
                                                    label: Ada Lovelace
                                                    selected: false
                                                  - value: '5'
                                                    label: Alan Mathison Turing
                                                    selected: false
                                                  - value: '1'
                                                    label: Christian Wiedemann
                                                    selected: false
                                          - cells:
                                              label:
                                                kind: text
                                                value: Conductor
                                                emphasis: faint
                                              value:
                                                kind: picker
                                                label: Conductor
                                                picker_id: meta-conductor
                                                multiple: false
                                                clearable: true
                                                clear_label: No conductor
                                                open: false
                                                value_labels:
                                                  - cw-framework
                                                options:
                                                  - value: '1'
                                                    label: cw-framework
                                                    selected: true
                                                  - value: '2'
                                                    label: mvd-thinkpad
                                                    selected: false
                                          - cells:
                                              label:
                                                kind: text
                                                value: Priority
                                                emphasis: faint
                                              value:
                                                kind: picker
                                                label: Priority
                                                picker_id: meta-priority
                                                multiple: false
                                                clearable: true
                                                clear_label: No priority
                                                open: false
                                                value_labels:
                                                  - P2
                                                options:
                                                  - value: '1'
                                                    label: P1
                                                    description: High
                                                    selected: false
                                                  - value: '2'
                                                    label: P2
                                                    description: Medium
                                                    selected: true
                                                  - value: '3'
                                                    label: P3
                                                    description: Low
                                                    selected: false
                                          - cells:
                                              label:
                                                kind: text
                                                value: Labels
                                                emphasis: faint
                                              value:
                                                kind: picker
                                                label: Labels
                                                picker_id: meta-labels
                                                multiple: true
                                                clearable: true
                                                clear_label: No labels
                                                creatable: true
                                                create_label: label
                                                open: false
                                                value_labels:
                                                  - backend
                                                  - ui
                                                options:
                                                  - value: '1'
                                                    label: backend
                                                    selected: true
                                                  - value: '2'
                                                    label: ui
                                                    selected: true
                                                  - value: '3'
                                                    label: bug
                                                    selected: false
                                          - cells:
                                              label:
                                                kind: text
                                                value: Estimate
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: 4h
                                          - cells:
                                              label:
                                                kind: text
                                                value: Spent
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: 3h
                                          - cells:
                                              label:
                                                kind: text
                                                value: Branch
                                                emphasis: faint
                                              value:
                                                kind: mono
                                                value: bakers/bb-142-designbook-entity-view-mode
                                          - cells:
                                              label:
                                                kind: text
                                                value: Base branch
                                                emphasis: faint
                                              value:
                                                kind: mono
                                                value: develop
                                          - cells:
                                              label:
                                                kind: text
                                                value: Environments
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: develop
                                          - cells:
                                              label:
                                                kind: text
                                                value: Env vars
                                                emphasis: faint
                                              key:
                                                kind: mono
                                                value: BB_TARGET
                                              value:
                                                kind: masked
                                                revealed: false
                                              origin:
                                                kind: badge
                                                label: own
                                                tone: neutral
                                          - cells:
                                              label:
                                                kind: text
                                                value: Parent
                                                emphasis: faint
                                              value:
                                                kind: mono
                                                value: BB-100
                                          - cells:
                                              label:
                                                kind: text
                                                value: Sub-tickets
                                                emphasis: faint
                                              value:
                                                kind: mono
                                                value: BB-145, BB-146
                                          - cells:
                                              label:
                                                kind: text
                                                value: ''
                                                emphasis: faint
                                              value:
                                                kind: link
                                                value: Show in list →
                                                url: /?path=/story/designbook-sections-my-work-scenes--ticket-list
                                          - cells:
                                              label:
                                                kind: text
                                                value: Blocked by
                                                emphasis: faint
                                              value:
                                                kind: mono
                                                value: BB-110, BB-105
                                          - cells:
                                              label:
                                                kind: text
                                                value: Origin
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: https://gitlab.example.com/bakers/bakers/-/issues/142
                                          - cells:
                                              label:
                                                kind: text
                                                value: Referenced
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: —
                                                emphasis: faint
                                          - cells:
                                              label:
                                                kind: text
                                                value: Created by
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: Christian Wiedemann · 1 month ago
                                          - cells:
                                              label:
                                                kind: text
                                                value: Runs
                                                emphasis: faint
                                              value:
                                                kind: badge
                                                label: 6 runs · last cancelled
                                                tone: stale
                                                icon: run
                                                suffix: 2 hours ago
                                  actions:
                                    - component: bb_theme:button
                                      props:
                                        variant: primary
                                        type: submit
                                        label: Save
        - name: ticket-detail (long handoff)
          group: Screens
          section: tickets
          docs: |-
            The evidence for C6, and the reason the inspector is sticky rather than a scroll container. This is the same detail screen pointed at the pinned sample record NWS-80, whose summary body is oversized on purpose: its main region runs well past the viewport. Scroll to the bottom of the handoff collapsible and the inspector is STILL in frame, because sticky positioning pins it to the top of its own column while the page scrolls as one.
            Two alternatives were rejected for this. Giving the meta column its own overflow-y would satisfy the criterion in the first frame and then clip every inline picker opened low in the rail, because an absolutely positioned panel cannot escape a scrolling ancestor. Bounding each comment behind a "show more" control would hide the cause and hang readability on a handler that does not run in Storybook at all.
            The handoff collapsible here is closed on load, like every other one, and it is the ONE control on this review surface that genuinely works when clicked — because it is a native element and not a scripted accordion.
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
                            title: NWS-80 · Checkout address step rewrite
                            description: Northwind Shop · bb_work · mvd-thinkpad
                          slots:
                            subline:
                              - component: bb_theme:text
                                props:
                                  text: 'Northwind Shop · bb_work · '
                                  as: span
                                  size: meta
                                  tone: faint
                              - component: bb_theme:badge
                                props:
                                  label: mvd-thinkpad
                                  tone: lease
                                  mono: true
                                  icon: lock
                        - component: bb_theme:summary-band
                          slots:
                            flow:
                              component: bb_theme:state-flow
                              props:
                                states:
                                  - backlog
                                  - qualification
                                  - plan
                                  - working
                                  - review
                                  - done
                                current: working
                                label: Workflow
                            summary:
                              entity: view.ticket_comments
                              view_mode: latest_summary
                              record: 1
                            links:
                              - component: bb_theme:link-group
                                props:
                                  label: Code
                                  links:
                                    - url: https://gitlab.example.com/northwind/shop/-/merge_requests/41
                                      title: MR !41 — checkout address step
                                      kind: mr
                              - component: bb_theme:link-group
                                props:
                                  label: Test results
                                  links: []
                              - component: bb_theme:link-group
                                props:
                                  label: Try it yourself
                                  links: []
                              - component: bb_theme:link-group
                                props:
                                  label: More
                                  links: []
                      main:
                        - entity: bb_ticket.bb_ticket
                          view_mode: full
                          select: $[id='9']
                      inspector:
                        - component: bb_theme:inspector
                          slots:
                            rows:
                              - component: bb_theme:form
                                slots:
                                  lines:
                                    - component: bb_theme:list
                                      props:
                                        layout: plain
                                        items:
                                          - cells:
                                              label:
                                                kind: text
                                                value: Assignee
                                                emphasis: faint
                                              value:
                                                kind: picker
                                                label: Assignee
                                                picker_id: meta-assignee
                                                multiple: false
                                                clearable: true
                                                clear_label: Unassigned
                                                open: false
                                                value_labels:
                                                  - Marieke van Dijk
                                                options:
                                                  - value: '1'
                                                    label: Christian Wiedemann
                                                    selected: false
                                                  - value: '2'
                                                    label: Sven Gruber
                                                    selected: false
                                                  - value: '3'
                                                    label: Marieke van Dijk
                                                    selected: true
                                          - cells:
                                              label:
                                                kind: text
                                                value: Reviewers
                                                emphasis: faint
                                              value:
                                                kind: picker
                                                label: Reviewers
                                                icon: user
                                                picker_id: meta-reviewers
                                                multiple: true
                                                searchable: true
                                                selected_chips: true
                                                clearable: true
                                                clear_label: No reviewers
                                                open: false
                                                value_labels: []
                                                selected: []
                                                options:
                                                  - value: '4'
                                                    label: Ada Lovelace
                                                    selected: false
                                                  - value: '5'
                                                    label: Alan Mathison Turing
                                                    selected: false
                                                  - value: '3'
                                                    label: Marieke van Dijk
                                                    selected: false
                                          - cells:
                                              label:
                                                kind: text
                                                value: Conductor
                                                emphasis: faint
                                              value:
                                                kind: picker
                                                label: Conductor
                                                picker_id: meta-conductor
                                                multiple: false
                                                clearable: true
                                                clear_label: No conductor
                                                open: false
                                                value_labels:
                                                  - mvd-thinkpad
                                                options:
                                                  - value: '1'
                                                    label: cw-framework
                                                    selected: false
                                                  - value: '2'
                                                    label: mvd-thinkpad
                                                    selected: true
                                          - cells:
                                              label:
                                                kind: text
                                                value: Priority
                                                emphasis: faint
                                              value:
                                                kind: picker
                                                label: Priority
                                                picker_id: meta-priority
                                                multiple: false
                                                clearable: true
                                                clear_label: No priority
                                                open: false
                                                value_labels:
                                                  - P1
                                                options:
                                                  - value: '1'
                                                    label: P1
                                                    description: High
                                                    selected: true
                                                  - value: '2'
                                                    label: P2
                                                    description: Medium
                                                    selected: false
                                                  - value: '3'
                                                    label: P3
                                                    description: Low
                                                    selected: false
                                          - cells:
                                              label:
                                                kind: text
                                                value: Labels
                                                emphasis: faint
                                              value:
                                                kind: picker
                                                label: Labels
                                                picker_id: meta-labels
                                                multiple: true
                                                clearable: true
                                                clear_label: No labels
                                                creatable: true
                                                create_label: label
                                                open: false
                                                value_labels:
                                                  - ui
                                                options:
                                                  - value: '1'
                                                    label: backend
                                                    selected: false
                                                  - value: '2'
                                                    label: ui
                                                    selected: true
                                                  - value: '3'
                                                    label: bug
                                                    selected: false
                                          - cells:
                                              label:
                                                kind: text
                                                value: Estimate
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: 6h
                                          - cells:
                                              label:
                                                kind: text
                                                value: Spent
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: 3.5h
                                          - cells:
                                              label:
                                                kind: text
                                                value: Branch
                                                emphasis: faint
                                              value:
                                                kind: mono
                                                value: feat/nws-80-checkout-address-step
                                          - cells:
                                              label:
                                                kind: text
                                                value: Base branch
                                                emphasis: faint
                                              value:
                                                kind: mono
                                                value: main
                                          - cells:
                                              label:
                                                kind: text
                                                value: Environments
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: staging
                                          - cells:
                                              label:
                                                kind: text
                                                value: Env vars
                                                emphasis: faint
                                              key:
                                                kind: mono
                                                value: NWS_TARGET
                                              value:
                                                kind: masked
                                                revealed: false
                                              origin:
                                                kind: badge
                                                label: own
                                                tone: neutral
                                          - cells:
                                              label:
                                                kind: text
                                                value: Parent
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: —
                                                emphasis: faint
                                          - cells:
                                              label:
                                                kind: text
                                                value: Sub-tickets
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: —
                                                emphasis: faint
                                          - cells:
                                              label:
                                                kind: text
                                                value: Blocked by
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: —
                                                emphasis: faint
                                          - cells:
                                              label:
                                                kind: text
                                                value: Origin
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: —
                                                emphasis: faint
                                          - cells:
                                              label:
                                                kind: text
                                                value: Referenced
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: —
                                                emphasis: faint
                                  actions:
                                    - component: bb_theme:button
                                      props:
                                        variant: primary
                                        type: submit
                                        label: Save
        - name: 'ticket-detail (reviews: reviewer)'
          group: Screens
          section: tickets
          docs: 'The sidebar Reviews block above Properties, as an assigned reviewer sees it before writing anything: Write a review sits in the block actions and opens the review dialog. Without a review to show and without that button the block is absent.'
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
                            title: BB-142 · Add designbook entity view-mode for bb_ticket
                            description: bakers.build Platform · bb_work · cw-framework
                          slots:
                            subline:
                              - component: bb_theme:text
                                props:
                                  text: 'bakers.build Platform · bb_work · '
                                  as: span
                                  size: meta
                                  tone: faint
                              - component: bb_theme:badge
                                props:
                                  label: cw-framework
                                  tone: lease
                                  mono: true
                                  icon: lock
                      main:
                        - component: bb_theme:zone
                          props:
                            inset: none
                            gap: sm
                            columns: 1
                          slots:
                            heading: About
                            content:
                              - component: bb_theme:rich-text
                                props:
                                  body: <p>Map the bb_ticket full view mode in Designbook.</p>
                                  clamp: true
                                  label: Description
                      inspector:
                        - component: bb_theme:inspector
                          props:
                            surface: true
                          slots:
                            rows:
                              - component: bb_theme:zone
                                props:
                                  inset: none
                                  gap: sm
                                  columns: 1
                                slots:
                                  heading: Reviews
                                  content: []
                                  actions:
                                    - component: bb_theme:button
                                      props:
                                        label: Write a review
                                        variant: neutral
                                        type: button
                              - component: bb_theme:zone
                                props:
                                  inset: none
                                  gap: sm
                                  columns: 1
                                slots:
                                  heading: Properties
                                  content:
                                    - component: bb_theme:list
                                      props:
                                        layout: plain
                                        items:
                                          - cells:
                                              label:
                                                kind: text
                                                value: Assignee
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: Christian Wiedemann
                                          - cells:
                                              label:
                                                kind: text
                                                value: Reviewers
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: Sven Gruber
        - name: 'ticket-detail (reviews: draft)'
          group: Screens
          section: tickets
          docs: 'The author''s own draft in the sidebar Reviews block: author, the review_state widget with the one transition the author may apply (Submit), and Edit draft, which reopens the draft in the review dialog. Nobody else sees a draft.'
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
                            title: BB-142 · Add designbook entity view-mode for bb_ticket
                            description: bakers.build Platform · bb_work · cw-framework
                          slots:
                            subline:
                              - component: bb_theme:text
                                props:
                                  text: 'bakers.build Platform · bb_work · '
                                  as: span
                                  size: meta
                                  tone: faint
                              - component: bb_theme:badge
                                props:
                                  label: cw-framework
                                  tone: lease
                                  mono: true
                                  icon: lock
                      main:
                        - component: bb_theme:zone
                          props:
                            inset: none
                            gap: sm
                            columns: 1
                          slots:
                            heading: About
                            content:
                              - component: bb_theme:rich-text
                                props:
                                  body: <p>Map the bb_ticket full view mode in Designbook.</p>
                                  clamp: true
                                  label: Description
                      inspector:
                        - component: bb_theme:inspector
                          props:
                            surface: true
                          slots:
                            rows:
                              - component: bb_theme:zone
                                props:
                                  inset: none
                                  gap: sm
                                  columns: 1
                                slots:
                                  heading: Reviews
                                  content:
                                    - component: bb_theme:zone
                                      props:
                                        inset: none
                                        gap: sm
                                        columns: 1
                                      slots:
                                        content:
                                          - component: bb_theme:person
                                            props:
                                              variant: full
                                              size: sm
                                              display_name: Sven Gruber
                                              initials: SG
                                              color: attention
                                              subtitle: Tue, 30 Jun 2026 - 09:00
                                          - component: bb_theme:zone
                                            props:
                                              inset: none
                                              gap: sm
                                              direction: row
                                            slots:
                                              content:
                                                - component: bb_theme:badge
                                                  props:
                                                    label: Draft
                                                    tone: wait
                                                - component: bb_theme:button
                                                  props:
                                                    label: Submit
                                                    variant: neutral
                                                    type: submit
                                                - component: bb_theme:button
                                                  props:
                                                    label: Edit draft
                                                    variant: neutral
                                                    type: button
                                  actions:
                                    - component: bb_theme:button
                                      props:
                                        label: Write a review
                                        variant: neutral
                                        type: button
                              - component: bb_theme:zone
                                props:
                                  inset: none
                                  gap: sm
                                  columns: 1
                                slots:
                                  heading: Properties
                                  content:
                                    - component: bb_theme:list
                                      props:
                                        layout: plain
                                        items:
                                          - cells:
                                              label:
                                                kind: text
                                                value: Assignee
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: Christian Wiedemann
                                          - cells:
                                              label:
                                                kind: text
                                                value: Reviewers
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: Sven Gruber
        - name: ticket-detail (pending reviews)
          group: Screens
          section: tickets
          docs: 'A submitted review as the current assignee sees it in the sidebar Reviews block above Properties: author with the time it was submitted, then the review_state widget, whose Accept and Reject are the only decision controls. Accept publishes that same comment into the handoff stream; there is no review surface in the main column and no decision dialog. The body is read in the review itself, not in this compact list.'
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
                            title: BB-142 · Add designbook entity view-mode for bb_ticket
                            description: bakers.build Platform · bb_work · cw-framework
                          slots:
                            subline:
                              - component: bb_theme:text
                                props:
                                  text: 'bakers.build Platform · bb_work · '
                                  as: span
                                  size: meta
                                  tone: faint
                              - component: bb_theme:badge
                                props:
                                  label: cw-framework
                                  tone: lease
                                  mono: true
                                  icon: lock
                      main:
                        - component: bb_theme:zone
                          props:
                            inset: none
                            gap: sm
                            columns: 1
                          slots:
                            heading: About
                            content:
                              - component: bb_theme:rich-text
                                props:
                                  body: <p>Map the bb_ticket full view mode in Designbook.</p>
                                  clamp: true
                                  label: Description
                      inspector:
                        - component: bb_theme:inspector
                          props:
                            surface: true
                          slots:
                            rows:
                              - component: bb_theme:zone
                                props:
                                  inset: none
                                  gap: sm
                                  columns: 1
                                slots:
                                  heading: Reviews
                                  content:
                                    - component: bb_theme:zone
                                      props:
                                        inset: none
                                        gap: sm
                                        columns: 1
                                      slots:
                                        content:
                                          - component: bb_theme:person
                                            props:
                                              variant: full
                                              size: sm
                                              display_name: Sven Gruber
                                              initials: SG
                                              color: attention
                                              subtitle: Tue, 30 Jun 2026 - 11:00
                                          - component: bb_theme:zone
                                            props:
                                              inset: none
                                              gap: sm
                                              direction: row
                                            slots:
                                              content:
                                                - component: bb_theme:badge
                                                  props:
                                                    label: Submitted
                                                    tone: attention
                                                - component: bb_theme:button
                                                  props:
                                                    label: Accept
                                                    variant: neutral
                                                    type: submit
                                                - component: bb_theme:button
                                                  props:
                                                    label: Reject
                                                    variant: neutral
                                                    type: submit
                              - component: bb_theme:zone
                                props:
                                  inset: none
                                  gap: sm
                                  columns: 1
                                slots:
                                  heading: Properties
                                  content:
                                    - component: bb_theme:list
                                      props:
                                        layout: plain
                                        items:
                                          - cells:
                                              label:
                                                kind: text
                                                value: Assignee
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: Christian Wiedemann
                                          - cells:
                                              label:
                                                kind: text
                                                value: Reviewers
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: Sven Gruber
        - name: 'ticket-detail (reviews: rejected)'
          group: Screens
          section: tickets
          docs: 'A rejected review as its author sees it: the state widget shows Rejected and offers no transition. A rejected review stays private to its author and the current assignee.'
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
                            title: BB-142 · Add designbook entity view-mode for bb_ticket
                            description: bakers.build Platform · bb_work · cw-framework
                          slots:
                            subline:
                              - component: bb_theme:text
                                props:
                                  text: 'bakers.build Platform · bb_work · '
                                  as: span
                                  size: meta
                                  tone: faint
                              - component: bb_theme:badge
                                props:
                                  label: cw-framework
                                  tone: lease
                                  mono: true
                                  icon: lock
                      main:
                        - component: bb_theme:zone
                          props:
                            inset: none
                            gap: sm
                            columns: 1
                          slots:
                            heading: About
                            content:
                              - component: bb_theme:rich-text
                                props:
                                  body: <p>Map the bb_ticket full view mode in Designbook.</p>
                                  clamp: true
                                  label: Description
                      inspector:
                        - component: bb_theme:inspector
                          props:
                            surface: true
                          slots:
                            rows:
                              - component: bb_theme:zone
                                props:
                                  inset: none
                                  gap: sm
                                  columns: 1
                                slots:
                                  heading: Reviews
                                  content:
                                    - component: bb_theme:zone
                                      props:
                                        inset: none
                                        gap: sm
                                        columns: 1
                                      slots:
                                        content:
                                          - component: bb_theme:person
                                            props:
                                              variant: full
                                              size: sm
                                              display_name: Sven Gruber
                                              initials: SG
                                              color: attention
                                              subtitle: Sat, 27 Jun 2026 - 16:00
                                          - component: bb_theme:zone
                                            props:
                                              inset: none
                                              gap: sm
                                              direction: row
                                            slots:
                                              content:
                                                - component: bb_theme:badge
                                                  props:
                                                    label: Rejected
                                                    tone: critical
                                  actions:
                                    - component: bb_theme:button
                                      props:
                                        label: Write a review
                                        variant: neutral
                                        type: button
                              - component: bb_theme:zone
                                props:
                                  inset: none
                                  gap: sm
                                  columns: 1
                                slots:
                                  heading: Properties
                                  content:
                                    - component: bb_theme:list
                                      props:
                                        layout: plain
                                        items:
                                          - cells:
                                              label:
                                                kind: text
                                                value: Assignee
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: Christian Wiedemann
                                          - cells:
                                              label:
                                                kind: text
                                                value: Reviewers
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: Sven Gruber
        - name: 'ticket-detail (reviews: accepted)'
          group: Screens
          section: tickets
          docs: 'An accepted review as an ordinary reader sees it: compact in the sidebar Reviews block with its Accepted state and no actions, and in full in the handoff stream.'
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
                            title: BB-142 · Add designbook entity view-mode for bb_ticket
                            description: bakers.build Platform · bb_work · claimed by cw-framework
                      main:
                        - component: bb_theme:collapsible
                          props:
                            open: false
                          slots:
                            label: Handoffs — what the agents wrote
                            content:
                              - entity: bb_comment.review
                                view_mode: teaser
                                select: $[id='10']
                      inspector:
                        - component: bb_theme:inspector
                          props:
                            surface: true
                          slots:
                            rows:
                              - component: bb_theme:zone
                                props:
                                  inset: none
                                  gap: sm
                                  columns: 1
                                slots:
                                  heading: Reviews
                                  content:
                                    - component: bb_theme:zone
                                      props:
                                        inset: none
                                        gap: sm
                                        columns: 1
                                      slots:
                                        content:
                                          - component: bb_theme:person
                                            props:
                                              variant: full
                                              size: sm
                                              display_name: Marieke van Dijk
                                              initials: MD
                                              color: lease
                                              subtitle: Sun, 28 Jun 2026 - 12:00
                                          - component: bb_theme:zone
                                            props:
                                              inset: none
                                              gap: sm
                                              direction: row
                                            slots:
                                              content:
                                                - component: bb_theme:badge
                                                  props:
                                                    label: Accepted
                                                    tone: running
                              - component: bb_theme:zone
                                props:
                                  inset: none
                                  gap: sm
                                  columns: 1
                                slots:
                                  heading: Properties
                                  content:
                                    - component: bb_theme:list
                                      props:
                                        layout: plain
                                        items:
                                          - cells:
                                              label:
                                                kind: text
                                                value: Assignee
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: Christian Wiedemann
                                          - cells:
                                              label:
                                                kind: text
                                                value: Reviewers
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: Sven Gruber
        - name: ticket-detail (intervention layout)
          group: Screens
          section: tickets
          docs: |-
            Variant B of the ticket detail, in Operate mode: the agents drive the workflow and the human watches, configures and intervenes. It is `ticket-detail` with the transition surface left out entirely — no transition buttons and no tab row — and the INTERVENTIONS put where they act. The page header carries no buttons at all. Freeze ticket (bordered) and Cancel ticket sit in the inspector's intervention footer, below a divider, as GitHub's issue sidebar ends. A Run history row only opens its run (BAKERS-338): the state badge is the link and the whole row the hit area, and Cancel run, Retry, Re-dispatch and the log live on the run detail.

            This scene shows the ticket frozen. The operator's hold stops it from being claimed but leaves the running run running, and while it holds, the footer's Freeze ticket becomes Unfreeze ticket. The summary band's flow leads with a `frozen` badge (wait tone, with a dot) whose suffix says when the hold started ("2 minutes ago"), the page header's subline ends with the same words, and Properties opens with a Stall row carrying that badge. A ticket standing still for another reason (blocked, no conductor, failing) shows the same badge without a suffix; a moving or closed ticket shows none.

            The main region is composed here rather than taken from the `full` view mode: Run history is one composed `list` whose five items carry exactly the cells the teaser emits, each row linking to its run with no trailing action, and the handoffs are the two `event` nodes the comment mapping emits. Entity references side by side in a scene slot are what contract B5 forbids — a listing is a View or is rendered by its parent entity — so restoring the `bb_ticket` route-bearer here is the follow-up.

            The inspector is one lifted panel (`surface`) of four blocks separated by one quiet divider each, with the intervention footer as the last block: Properties — the four editable properties as inline pickers that read as editable at rest, and Created by, read-only beside the people it belongs with; then Effort, open, and Code and Relations, collapsed, each a collapsible whose small faint label carries a short summary ("Code · develop", "Relations · 5"). Rows inside a block carry no line of their own and their values start on one edge. Empty rows are simply left out. Related tickets are linked chips side by side, each going to that ticket. More settings, in the footer under Unfreeze (or Freeze) ticket and Cancel ticket, is the exception path: normally the AI configures the ticket.

            The About description is clamped to five lines with a Show more / Show less toggle once JavaScript runs; a short description shows no toggle and without JavaScript the full text renders. The main region spaces its stacked zones itself (canvas main gap).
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
                            title: BB-142 · Add designbook entity view-mode for bb_ticket
                            description: bakers.build Platform · Plan/Work/Review · assigned to Christian Wiedemann · created by Christian Wiedemann · 1 month ago · cw · framework · frozen 2 minutes ago
                          slots:
                            subline:
                              - component: bb_theme:text
                                props:
                                  text: 'bakers.build Platform · Plan/Work/Review · assigned to Christian Wiedemann · created by Christian Wiedemann · 1 month ago · '
                                  as: span
                                  size: meta
                                  tone: faint
                              - component: bb_theme:badge
                                props:
                                  label: cw · framework
                                  tone: lease
                                  mono: true
                                  icon: lock
                              - component: bb_theme:text
                                props:
                                  text: ' · frozen 2 minutes ago'
                                  as: span
                                  size: meta
                                  tone: faint
                        - component: bb_theme:summary-band
                          slots:
                            flow:
                              - component: bb_theme:badge
                                props:
                                  label: frozen
                                  tone: wait
                                  dot: true
                                  suffix: 2 minutes ago
                              - component: bb_theme:state-flow
                                props:
                                  states:
                                    - backlog
                                    - qualification
                                    - plan
                                    - working
                                    - review
                                    - done
                                  current: working
                                  label: Workflow
                            summary:
                              entity: bb_comment.bb_comment
                              view_mode: teaser
                              select: $[ticket_id='1' and type = 'summary'][-1]
                            links:
                              - component: bb_theme:link-group
                                props:
                                  label: Origin
                                  links:
                                    - url: https://gitlab.example.com/bakers/bakers/-/issues/142
                                      title: https://gitlab.example.com/bakers/bakers/-/issues/142
                                      kind: doc
                              - component: bb_theme:link-group
                                props:
                                  label: Code
                                  links:
                                    - url: https://gitlab.example.com/bakers/bakers/-/merge_requests/88
                                      title: MR !88 — designbook entity view-mode
                                      kind: mr
                                    - url: https://gitlab.example.com/bakers/bakers/-/tree/bakers/bb-142-designbook-entity-view-mode
                                      title: bakers/bb-142-designbook-entity-view-mode
                                      kind: branch
                              - component: bb_theme:link-group
                                props:
                                  label: Test results
                                  links:
                                    - url: https://gitlab.example.com/bakers/bakers/-/pipelines/48213
                                      title: 'Pipeline #48213 (passed)'
                                      kind: ci
                                    - url: https://gitlab.example.com/bakers/bakers/-/jobs/48213/artifacts/file/playwright-report/index.html
                                      title: Playwright BDD report — 48 scenarios
                                      kind: report
                                      passed: 46
                                      failed: 2
                                      duration: 3m 41s
                              - component: bb_theme:link-group
                                props:
                                  label: Try it yourself
                                  links:
                                    - url: https://bb-142.ddev.site/bakers/ticket
                                      title: Tickets screen on the bb-142 worktree
                                      kind: ddev
                              - component: bb_theme:link-group
                                props:
                                  label: More
                                  links:
                                    - url: https://bakers.example.com/docs/designbook
                                      title: Designbook docs
                                      kind: doc
                      main:
                        - component: bb_theme:zone
                          props:
                            inset: none
                            gap: sm
                            columns: 1
                          slots:
                            heading: About
                            content:
                              component: bb_theme:rich-text
                              props:
                                body: '<p>We need a <strong>full</strong> view-mode render for <code>bb_ticket</code> so designers can preview ticket detail layouts without hitting live Drupal data. The render has to stay faithful to what Drupal produces, so it is built from the same mapping the site uses rather than from a hand-written fixture.</p><p>Scope includes the state-flow bar, the comment timeline, and reference chips for labels, parent and blockers. Each of those reads a different entity, so the sample data has to cover every reference the full view mode reaches, not only the ticket itself.</p><ul><li>Render the state-flow bar from the workflow states</li><li>Group the comment timeline by type</li><li>Link every related ticket by identifier</li></ul><p>Out of scope: editing from the preview, and any run-history change. Both are tracked separately and must not be pulled in here, because the preview is read-only by design.</p>'
                                clamp: true
                        - component: bb_theme:zone
                          props:
                            inset: none
                            gap: sm
                            columns: 1
                          slots:
                            heading: Run history
                            content:
                              component: bb_theme:list
                              props:
                                layout: lines
                                items:
                                  - accent: idle
                                    url: /_workspace/1/ticket/1/run/1
                                    cells:
                                      state:
                                        kind: badge
                                        label: done
                                        tone: idle
                                        icon: check
                                        dot: true
                                        url: /_workspace/1/ticket/1/run/1
                                      from_label:
                                        kind: text
                                        value: from
                                        emphasis: faint
                                      from:
                                        kind: mono
                                        value: plan
                                      conductor:
                                        kind: badge
                                        label: srv01-bakers
                                        tone: neutral
                                        icon: conductor
                                        mono: true
                                      started_label:
                                        kind: text
                                        value: started
                                        emphasis: faint
                                      started:
                                        kind: mono
                                        value: 2026-06-02 09:00
                                      took_label:
                                        kind: text
                                        value: took
                                        emphasis: faint
                                      took:
                                        kind: mono
                                        value: 4210s
                                  - accent: attention
                                    url: /_workspace/1/ticket/1/run/2
                                    cells:
                                      state:
                                        kind: badge
                                        label: failed
                                        tone: attention
                                        icon: alert-triangle
                                        dot: true
                                        url: /_workspace/1/ticket/1/run/2
                                      from_label:
                                        kind: text
                                        value: from
                                        emphasis: faint
                                      from:
                                        kind: mono
                                        value: working
                                      conductor:
                                        kind: badge
                                        label: srv01-bakers
                                        tone: neutral
                                        icon: conductor
                                        mono: true
                                      started_label:
                                        kind: text
                                        value: started
                                        emphasis: faint
                                      started:
                                        kind: mono
                                        value: 2026-06-18 11:05
                                      took_label:
                                        kind: text
                                        value: took
                                        emphasis: faint
                                      took:
                                        kind: mono
                                        value: 2160s
                                  - accent: running
                                    url: /_workspace/1/ticket/1/run/3
                                    cells:
                                      state:
                                        kind: badge
                                        label: running
                                        tone: running
                                        icon: run
                                        dot: true
                                        url: /_workspace/1/ticket/1/run/3
                                      from_label:
                                        kind: text
                                        value: from
                                        emphasis: faint
                                      from:
                                        kind: mono
                                        value: working
                                      conductor:
                                        kind: badge
                                        label: srv01-bakers
                                        tone: neutral
                                        icon: conductor
                                        mono: true
                                      started_label:
                                        kind: text
                                        value: started
                                        emphasis: faint
                                      started:
                                        kind: mono
                                        value: 2026-06-30 15:50
                                  - accent: wait
                                    url: /_workspace/1/ticket/1/run/4
                                    cells:
                                      state:
                                        kind: badge
                                        label: claimed
                                        tone: wait
                                        icon: lock
                                        dot: true
                                        url: /_workspace/1/ticket/1/run/4
                                      from_label:
                                        kind: text
                                        value: from
                                        emphasis: faint
                                      from:
                                        kind: mono
                                        value: working
                                      conductor:
                                        kind: badge
                                        label: srv01-bakers
                                        tone: neutral
                                        icon: conductor
                                        mono: true
                                      started_label:
                                        kind: text
                                        value: started
                                        emphasis: faint
                                      started:
                                        kind: mono
                                  - accent: idle
                                    url: /_workspace/1/ticket/1/run/5
                                    cells:
                                      state:
                                        kind: badge
                                        label: expired
                                        tone: stale
                                        icon: clock
                                        dot: true
                                        url: /_workspace/1/ticket/1/run/5
                                      from_label:
                                        kind: text
                                        value: from
                                        emphasis: faint
                                      from:
                                        kind: mono
                                        value: review
                                      conductor:
                                        kind: badge
                                        label: srv01-bakers
                                        tone: neutral
                                        icon: conductor
                                        mono: true
                                      started_label:
                                        kind: text
                                        value: started
                                        emphasis: faint
                                      started:
                                        kind: mono
                                      took_label:
                                        kind: text
                                        value: took
                                        emphasis: faint
                                      took:
                                        kind: mono
                                        value: 1800s
                            actions:
                              component: bb_theme:badge
                              props:
                                label: 5 runs · last expired
                                tone: stale
                                icon: run
                        - component: bb_theme:collapsible
                          props:
                            open: false
                          slots:
                            label: 2 handoffs — spec, comment
                            content:
                              - component: bb_theme:event
                                props:
                                  author_name: bakers.build Agent
                                  author_initials: GA
                                  author_color: running
                                  role: agent
                                  timestamp: '2026-06-02T09:00:00+00:00'
                                  body: '<p>Proposed spec: the <code>full</code> view mode renders a state-flow bar (backlog → todo → spec → coding → review → done), a metadata rail (project, priority, assignee, labels), and a comment timeline grouped by type.</p><p>Reference chips for <em>parent</em> and <em>blocked by</em> link to sibling tickets by identifier.</p>'
                                  tag: spec
                              - component: bb_theme:event
                                props:
                                  author_name: Christian Wiedemann
                                  author_initials: CW
                                  author_color: unassigned
                                  role: human
                                  timestamp: '2026-06-28T16:00:00+00:00'
                                  body: <p>Looks good so far — can we also verify the blocked-by chips render correctly when a ticket has more than one blocker?</p>
                      inspector:
                        - component: bb_theme:inspector
                          slots:
                            rows:
                              - component: bb_theme:zone
                                props:
                                  inset: none
                                  gap: sm
                                  columns: 1
                                slots:
                                  heading: Properties
                                  content:
                                    component: bb_theme:form
                                    slots:
                                      lines:
                                        - component: bb_theme:list
                                          props:
                                            layout: plain
                                            items:
                                              - cells:
                                                  label:
                                                    kind: text
                                                    value: Stall
                                                    emphasis: faint
                                                  value:
                                                    kind: badge
                                                    label: frozen
                                                    tone: wait
                                                    dot: true
                                                    suffix: 2 minutes ago
                                              - cells:
                                                  label:
                                                    kind: text
                                                    value: Assignee
                                                    emphasis: faint
                                                  value:
                                                    kind: picker
                                                    label: Assignee
                                                    picker_id: meta-assignee
                                                    multiple: false
                                                    clearable: true
                                                    clear_label: Unassigned
                                                    open: false
                                                    value_labels:
                                                      - Christian Wiedemann
                                                    options:
                                                      - value: '1'
                                                        label: Christian Wiedemann
                                                        selected: true
                                                      - value: '2'
                                                        label: Sven Gruber
                                                        selected: false
                                                      - value: '3'
                                                        label: Marieke van Dijk
                                                        selected: false
                                              - cells:
                                                  label:
                                                    kind: text
                                                    value: Reviewers
                                                    emphasis: faint
                                                  value:
                                                    kind: picker
                                                    label: Reviewers
                                                    icon: user
                                                    picker_id: meta-reviewers
                                                    multiple: true
                                                    searchable: true
                                                    selected_chips: true
                                                    clearable: true
                                                    clear_label: No reviewers
                                                    open: false
                                                    value_labels:
                                                      - Ada Lovelace
                                                      - Alan Mathison Turing
                                                    selected:
                                                      - value: '4'
                                                        label: Ada Lovelace
                                                      - value: '5'
                                                        label: Alan Mathison Turing
                                                    options:
                                                      - value: '4'
                                                        label: Ada Lovelace
                                                        selected: true
                                                      - value: '5'
                                                        label: Alan Mathison Turing
                                                        selected: true
                                                      - value: '1'
                                                        label: Christian Wiedemann
                                                        selected: false
                                              - cells:
                                                  label:
                                                    kind: text
                                                    value: Conductor
                                                    emphasis: faint
                                                  value:
                                                    kind: picker
                                                    label: Conductor
                                                    picker_id: meta-conductor
                                                    multiple: false
                                                    clearable: true
                                                    clear_label: No conductor
                                                    open: false
                                                    value_labels:
                                                      - cw-framework
                                                    options:
                                                      - value: '1'
                                                        label: cw-framework
                                                        selected: true
                                                      - value: '2'
                                                        label: mvd-thinkpad
                                                        selected: false
                                              - cells:
                                                  label:
                                                    kind: text
                                                    value: Priority
                                                    emphasis: faint
                                                  value:
                                                    kind: picker
                                                    label: Priority
                                                    picker_id: meta-priority
                                                    multiple: false
                                                    clearable: true
                                                    clear_label: No priority
                                                    open: false
                                                    value_labels:
                                                      - P2
                                                    options:
                                                      - value: '1'
                                                        label: P1
                                                        description: High
                                                        selected: false
                                                      - value: '2'
                                                        label: P2
                                                        description: Medium
                                                        selected: true
                                                      - value: '3'
                                                        label: P3
                                                        description: Low
                                                        selected: false
                                              - cells:
                                                  label:
                                                    kind: text
                                                    value: Labels
                                                    emphasis: faint
                                                  value:
                                                    kind: picker
                                                    label: Labels
                                                    picker_id: meta-labels
                                                    multiple: true
                                                    clearable: true
                                                    clear_label: No labels
                                                    creatable: true
                                                    create_label: label
                                                    open: false
                                                    value_labels:
                                                      - backend
                                                      - ui
                                                    options:
                                                      - value: '1'
                                                        label: backend
                                                        selected: true
                                                      - value: '2'
                                                        label: ui
                                                        selected: true
                                                      - value: '3'
                                                        label: bug
                                                        selected: false
                                              - cells:
                                                  label:
                                                    kind: text
                                                    value: Created by
                                                    emphasis: faint
                                                  value:
                                                    kind: text
                                                    value: Christian Wiedemann · 1 month ago
                                              - cells:
                                                  label:
                                                    kind: text
                                                    value: Runs
                                                    emphasis: faint
                                                  value:
                                                    kind: badge
                                                    label: 5 runs · last expired
                                                    tone: stale
                                                    icon: run
                                      actions:
                                        - component: bb_theme:button
                                          props:
                                            variant: primary
                                            type: submit
                                            label: Save
                              - component: bb_theme:collapsible
                                props:
                                  open: true
                                slots:
                                  label:
                                    - component: bb_theme:text
                                      props:
                                        text: Effort
                                        as: span
                                        size: meta
                                        tone: faint
                                  content:
                                    - component: bb_theme:list
                                      props:
                                        layout: plain
                                        items:
                                          - cells:
                                              label:
                                                kind: text
                                                value: Estimate
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: 4h
                                          - cells:
                                              label:
                                                kind: text
                                                value: Spent
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: 3h
                              - component: bb_theme:collapsible
                                props:
                                  open: false
                                slots:
                                  label:
                                    - component: bb_theme:text
                                      props:
                                        text: Code · develop
                                        as: span
                                        size: meta
                                        tone: faint
                                  content:
                                    - component: bb_theme:list
                                      props:
                                        layout: plain
                                        items:
                                          - cells:
                                              label:
                                                kind: text
                                                value: Branch
                                                emphasis: faint
                                              value:
                                                kind: mono
                                                value: bakers/bb-142-designbook-entity-view-mode
                                          - cells:
                                              label:
                                                kind: text
                                                value: Base branch
                                                emphasis: faint
                                              value:
                                                kind: mono
                                                value: develop
                                          - cells:
                                              label:
                                                kind: text
                                                value: Environments
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: develop
                                          - cells:
                                              label:
                                                kind: text
                                                value: Env vars
                                                emphasis: faint
                                              key:
                                                kind: mono
                                                value: BB_TARGET
                                              value:
                                                kind: masked
                                                revealed: false
                                              origin:
                                                kind: badge
                                                label: own
                                                tone: neutral
                              - component: bb_theme:collapsible
                                props:
                                  open: false
                                slots:
                                  label:
                                    - component: bb_theme:text
                                      props:
                                        text: Relations · 5
                                        as: span
                                        size: meta
                                        tone: faint
                                  content:
                                    - component: bb_theme:list
                                      props:
                                        layout: plain
                                        items:
                                          - cells:
                                              label:
                                                kind: text
                                                value: Parent
                                                emphasis: faint
                                              value:
                                                kind: badge
                                                label: BB-100
                                                tone: neutral
                                                mono: true
                                                url: /_workspace/1/ticket/2
                                          - cells:
                                              label:
                                                kind: text
                                                value: Sub-tickets
                                                emphasis: faint
                                              value:
                                                kind: badge
                                                label: BB-145
                                                tone: neutral
                                                mono: true
                                                url: /_workspace/1/ticket/7
                                              value_2:
                                                kind: badge
                                                label: BB-146
                                                tone: neutral
                                                mono: true
                                                url: /_workspace/1/ticket/8
                                          - cells:
                                              label:
                                                kind: text
                                                value: ''
                                                emphasis: faint
                                              value:
                                                kind: link
                                                value: Show in list →
                                                url: /?path=/story/designbook-sections-my-work-scenes--ticket-list
                                          - cells:
                                              label:
                                                kind: text
                                                value: Blocked by
                                                emphasis: faint
                                              value:
                                                kind: badge
                                                label: BB-110
                                                tone: neutral
                                                mono: true
                                                url: /_workspace/1/ticket/3
                                              value_2:
                                                kind: badge
                                                label: BB-105
                                                tone: neutral
                                                mono: true
                                                url: /_workspace/1/ticket/5
                                          - cells:
                                              label:
                                                kind: text
                                                value: Origin
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: https://gitlab.example.com/bakers/bakers/-/issues/142
                            footer:
                              - component: bb_theme:button
                                props:
                                  variant: neutral
                                  label: Unfreeze ticket
                                  type: button
                              - component: bb_theme:button
                                props:
                                  variant: danger
                                  label: Cancel ticket
                                  type: button
                              - component: bb_theme:text
                                props:
                                  text: More settings
                                  size: meta
                                  href: /_workspace/1/ticket/1/edit
                          props:
                            surface: true
        - name: ticket-detail (intervention layout) (cancel dialog)
          group: Screens
          section: tickets
          docs: The confirmation for the inspector footer's Cancel ticket, overlaid on `ticket-detail (intervention layout)`. Cancel is one of the two actions action-pattern.md confirms, because it ends the ticket; the confirmation is the `dialog` with prose in its body and two actions, never a confirm_dialog. The prose names the consequence — the ticket becomes cancelled and cannot be reopened, and the running run stops — rather than asking whether the operator is sure. Keep ticket comes first and is the safe default; Cancel ticket carries the danger outline. The page underneath is the ticket before any hold, so its footer offers Freeze ticket (bordered) before Cancel ticket.
          items:
            - scene: design-system:shell
              with:
                overlay:
                  - component: bb_theme:dialog
                    props:
                      open: true
                      title: Cancel BB-142?
                      label: Confirm cancelling BB-142
                      id: bakers-ticket-cancel-b
                      dismissible: true
                    slots:
                      body: <p class="m-0 text-body text-text leading-normal">The ticket becomes cancelled and cannot be reopened. Run <strong>#25</strong> on <strong>srv01-bakers</strong> stops.</p>
                      actions:
                        - component: bb_theme:button
                          props:
                            variant: ghost
                            label: Keep ticket
                        - component: bb_theme:button
                          props:
                            variant: danger
                            label: Cancel ticket
                            type: submit
                content:
                  - component: bb_theme:canvas
                    slots:
                      header:
                        - component: bb_theme:page_header
                          props:
                            title: BB-142 · Add designbook entity view-mode for bb_ticket
                            description: bakers.build Platform · bb_work · cw-framework
                          slots:
                            subline:
                              - component: bb_theme:text
                                props:
                                  text: 'bakers.build Platform · bb_work · '
                                  as: span
                                  size: meta
                                  tone: faint
                              - component: bb_theme:badge
                                props:
                                  label: cw-framework
                                  tone: lease
                                  mono: true
                                  icon: lock
                        - component: bb_theme:summary-band
                          slots:
                            flow:
                              component: bb_theme:state-flow
                              props:
                                states:
                                  - backlog
                                  - qualification
                                  - plan
                                  - working
                                  - review
                                  - done
                                current: working
                                label: Workflow
                            summary:
                              entity: bb_comment.bb_comment
                              view_mode: teaser
                              select: $[ticket_id='1' and type = 'summary'][-1]
                            links:
                              - component: bb_theme:link-group
                                props:
                                  label: Origin
                                  links:
                                    - url: https://gitlab.example.com/bakers/bakers/-/issues/142
                                      title: https://gitlab.example.com/bakers/bakers/-/issues/142
                                      kind: doc
                              - component: bb_theme:link-group
                                props:
                                  label: Code
                                  links:
                                    - url: https://gitlab.example.com/bakers/bakers/-/merge_requests/88
                                      title: MR !88 — designbook entity view-mode
                                      kind: mr
                                    - url: https://gitlab.example.com/bakers/bakers/-/tree/bakers/bb-142-designbook-entity-view-mode
                                      title: bakers/bb-142-designbook-entity-view-mode
                                      kind: branch
                              - component: bb_theme:link-group
                                props:
                                  label: Test results
                                  links:
                                    - url: https://gitlab.example.com/bakers/bakers/-/pipelines/48213
                                      title: 'Pipeline #48213 (passed)'
                                      kind: ci
                                    - url: https://gitlab.example.com/bakers/bakers/-/jobs/48213/artifacts/file/playwright-report/index.html
                                      title: Playwright BDD report — 48 scenarios
                                      kind: report
                                      passed: 46
                                      failed: 2
                                      duration: 3m 41s
                              - component: bb_theme:link-group
                                props:
                                  label: Try it yourself
                                  links:
                                    - url: https://bb-142.ddev.site/bakers/ticket
                                      title: Tickets screen on the bb-142 worktree
                                      kind: ddev
                              - component: bb_theme:link-group
                                props:
                                  label: More
                                  links:
                                    - url: https://bakers.example.com/docs/designbook
                                      title: Designbook docs
                                      kind: doc
                      main:
                        - component: bb_theme:zone
                          props:
                            inset: none
                            gap: sm
                            columns: 1
                          slots:
                            heading: About
                            content:
                              component: bb_theme:rich-text
                              props:
                                body: '<p>We need a <strong>full</strong> view-mode render for <code>bb_ticket</code> so designers can preview ticket detail layouts without hitting live Drupal data. The render has to stay faithful to what Drupal produces, so it is built from the same mapping the site uses rather than from a hand-written fixture.</p><p>Scope includes the state-flow bar, the comment timeline, and reference chips for labels, parent and blockers. Each of those reads a different entity, so the sample data has to cover every reference the full view mode reaches, not only the ticket itself.</p><ul><li>Render the state-flow bar from the workflow states</li><li>Group the comment timeline by type</li><li>Link every related ticket by identifier</li></ul><p>Out of scope: editing from the preview, and any run-history change. Both are tracked separately and must not be pulled in here, because the preview is read-only by design.</p>'
                                clamp: true
                        - component: bb_theme:zone
                          props:
                            inset: none
                            gap: sm
                            columns: 1
                          slots:
                            heading: Run history
                            content:
                              component: bb_theme:list
                              props:
                                layout: lines
                                items:
                                  - accent: idle
                                    url: /_workspace/1/ticket/1/run/1
                                    cells:
                                      state:
                                        kind: badge
                                        label: done
                                        tone: idle
                                        icon: check
                                        dot: true
                                        url: /_workspace/1/ticket/1/run/1
                                      from_label:
                                        kind: text
                                        value: from
                                        emphasis: faint
                                      from:
                                        kind: mono
                                        value: plan
                                      conductor:
                                        kind: badge
                                        label: srv01-bakers
                                        tone: neutral
                                        icon: conductor
                                        mono: true
                                      started_label:
                                        kind: text
                                        value: started
                                        emphasis: faint
                                      started:
                                        kind: mono
                                        value: 2026-06-02 09:00
                                      took_label:
                                        kind: text
                                        value: took
                                        emphasis: faint
                                      took:
                                        kind: mono
                                        value: 4210s
                                  - accent: attention
                                    url: /_workspace/1/ticket/1/run/2
                                    cells:
                                      state:
                                        kind: badge
                                        label: failed
                                        tone: attention
                                        icon: alert-triangle
                                        dot: true
                                        url: /_workspace/1/ticket/1/run/2
                                      from_label:
                                        kind: text
                                        value: from
                                        emphasis: faint
                                      from:
                                        kind: mono
                                        value: working
                                      conductor:
                                        kind: badge
                                        label: srv01-bakers
                                        tone: neutral
                                        icon: conductor
                                        mono: true
                                      started_label:
                                        kind: text
                                        value: started
                                        emphasis: faint
                                      started:
                                        kind: mono
                                        value: 2026-06-18 11:05
                                      took_label:
                                        kind: text
                                        value: took
                                        emphasis: faint
                                      took:
                                        kind: mono
                                        value: 2160s
                                  - accent: running
                                    url: /_workspace/1/ticket/1/run/3
                                    cells:
                                      state:
                                        kind: badge
                                        label: running
                                        tone: running
                                        icon: run
                                        dot: true
                                        url: /_workspace/1/ticket/1/run/3
                                      from_label:
                                        kind: text
                                        value: from
                                        emphasis: faint
                                      from:
                                        kind: mono
                                        value: working
                                      conductor:
                                        kind: badge
                                        label: srv01-bakers
                                        tone: neutral
                                        icon: conductor
                                        mono: true
                                      started_label:
                                        kind: text
                                        value: started
                                        emphasis: faint
                                      started:
                                        kind: mono
                                        value: 2026-06-30 15:50
                                  - accent: wait
                                    url: /_workspace/1/ticket/1/run/4
                                    cells:
                                      state:
                                        kind: badge
                                        label: claimed
                                        tone: wait
                                        icon: lock
                                        dot: true
                                        url: /_workspace/1/ticket/1/run/4
                                      from_label:
                                        kind: text
                                        value: from
                                        emphasis: faint
                                      from:
                                        kind: mono
                                        value: working
                                      conductor:
                                        kind: badge
                                        label: srv01-bakers
                                        tone: neutral
                                        icon: conductor
                                        mono: true
                                      started_label:
                                        kind: text
                                        value: started
                                        emphasis: faint
                                      started:
                                        kind: mono
                                  - accent: idle
                                    url: /_workspace/1/ticket/1/run/5
                                    cells:
                                      state:
                                        kind: badge
                                        label: expired
                                        tone: stale
                                        icon: clock
                                        dot: true
                                        url: /_workspace/1/ticket/1/run/5
                                      from_label:
                                        kind: text
                                        value: from
                                        emphasis: faint
                                      from:
                                        kind: mono
                                        value: review
                                      conductor:
                                        kind: badge
                                        label: srv01-bakers
                                        tone: neutral
                                        icon: conductor
                                        mono: true
                                      started_label:
                                        kind: text
                                        value: started
                                        emphasis: faint
                                      started:
                                        kind: mono
                                      took_label:
                                        kind: text
                                        value: took
                                        emphasis: faint
                                      took:
                                        kind: mono
                                        value: 1800s
                        - component: bb_theme:collapsible
                          props:
                            open: false
                          slots:
                            label: 2 handoffs — spec, comment
                            content:
                              - component: bb_theme:event
                                props:
                                  author_name: bakers.build Agent
                                  author_initials: GA
                                  author_color: running
                                  role: agent
                                  timestamp: '2026-06-02T09:00:00+00:00'
                                  body: '<p>Proposed spec: the <code>full</code> view mode renders a state-flow bar (backlog → todo → spec → coding → review → done), a metadata rail (project, priority, assignee, labels), and a comment timeline grouped by type.</p><p>Reference chips for <em>parent</em> and <em>blocked by</em> link to sibling tickets by identifier.</p>'
                                  tag: spec
                              - component: bb_theme:event
                                props:
                                  author_name: Christian Wiedemann
                                  author_initials: CW
                                  author_color: unassigned
                                  role: human
                                  timestamp: '2026-06-28T16:00:00+00:00'
                                  body: <p>Looks good so far — can we also verify the blocked-by chips render correctly when a ticket has more than one blocker?</p>
                      inspector:
                        - component: bb_theme:inspector
                          slots:
                            rows:
                              - component: bb_theme:zone
                                props:
                                  inset: none
                                  gap: sm
                                  columns: 1
                                slots:
                                  heading: Properties
                                  content:
                                    component: bb_theme:form
                                    slots:
                                      lines:
                                        - component: bb_theme:list
                                          props:
                                            layout: plain
                                            items:
                                              - cells:
                                                  label:
                                                    kind: text
                                                    value: Assignee
                                                    emphasis: faint
                                                  value:
                                                    kind: picker
                                                    label: Assignee
                                                    picker_id: meta-assignee
                                                    multiple: false
                                                    clearable: true
                                                    clear_label: Unassigned
                                                    open: false
                                                    value_labels:
                                                      - Christian Wiedemann
                                                    options:
                                                      - value: '1'
                                                        label: Christian Wiedemann
                                                        selected: true
                                                      - value: '2'
                                                        label: Sven Gruber
                                                        selected: false
                                                      - value: '3'
                                                        label: Marieke van Dijk
                                                        selected: false
                                              - cells:
                                                  label:
                                                    kind: text
                                                    value: Reviewers
                                                    emphasis: faint
                                                  value:
                                                    kind: picker
                                                    label: Reviewers
                                                    icon: user
                                                    picker_id: meta-reviewers
                                                    multiple: true
                                                    searchable: true
                                                    selected_chips: true
                                                    clearable: true
                                                    clear_label: No reviewers
                                                    open: false
                                                    value_labels:
                                                      - Ada Lovelace
                                                      - Alan Mathison Turing
                                                    selected:
                                                      - value: '4'
                                                        label: Ada Lovelace
                                                      - value: '5'
                                                        label: Alan Mathison Turing
                                                    options:
                                                      - value: '4'
                                                        label: Ada Lovelace
                                                        selected: true
                                                      - value: '5'
                                                        label: Alan Mathison Turing
                                                        selected: true
                                                      - value: '1'
                                                        label: Christian Wiedemann
                                                        selected: false
                                              - cells:
                                                  label:
                                                    kind: text
                                                    value: Conductor
                                                    emphasis: faint
                                                  value:
                                                    kind: picker
                                                    label: Conductor
                                                    picker_id: meta-conductor
                                                    multiple: false
                                                    clearable: true
                                                    clear_label: No conductor
                                                    open: false
                                                    value_labels:
                                                      - cw-framework
                                                    options:
                                                      - value: '1'
                                                        label: cw-framework
                                                        selected: true
                                                      - value: '2'
                                                        label: mvd-thinkpad
                                                        selected: false
                                              - cells:
                                                  label:
                                                    kind: text
                                                    value: Priority
                                                    emphasis: faint
                                                  value:
                                                    kind: picker
                                                    label: Priority
                                                    picker_id: meta-priority
                                                    multiple: false
                                                    clearable: true
                                                    clear_label: No priority
                                                    open: false
                                                    value_labels:
                                                      - P2
                                                    options:
                                                      - value: '1'
                                                        label: P1
                                                        description: High
                                                        selected: false
                                                      - value: '2'
                                                        label: P2
                                                        description: Medium
                                                        selected: true
                                                      - value: '3'
                                                        label: P3
                                                        description: Low
                                                        selected: false
                                              - cells:
                                                  label:
                                                    kind: text
                                                    value: Labels
                                                    emphasis: faint
                                                  value:
                                                    kind: picker
                                                    label: Labels
                                                    picker_id: meta-labels
                                                    multiple: true
                                                    clearable: true
                                                    clear_label: No labels
                                                    creatable: true
                                                    create_label: label
                                                    open: false
                                                    value_labels:
                                                      - backend
                                                      - ui
                                                    options:
                                                      - value: '1'
                                                        label: backend
                                                        selected: true
                                                      - value: '2'
                                                        label: ui
                                                        selected: true
                                                      - value: '3'
                                                        label: bug
                                                        selected: false
                                              - cells:
                                                  label:
                                                    kind: text
                                                    value: Created by
                                                    emphasis: faint
                                                  value:
                                                    kind: text
                                                    value: Christian Wiedemann · 1 month ago
                                      actions:
                                        - component: bb_theme:button
                                          props:
                                            variant: primary
                                            type: submit
                                            label: Save
                              - component: bb_theme:collapsible
                                props:
                                  open: true
                                slots:
                                  label:
                                    - component: bb_theme:text
                                      props:
                                        text: Effort
                                        as: span
                                        size: meta
                                        tone: faint
                                  content:
                                    - component: bb_theme:list
                                      props:
                                        layout: plain
                                        items:
                                          - cells:
                                              label:
                                                kind: text
                                                value: Estimate
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: 4h
                                          - cells:
                                              label:
                                                kind: text
                                                value: Spent
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: 3h
                              - component: bb_theme:collapsible
                                props:
                                  open: false
                                slots:
                                  label:
                                    - component: bb_theme:text
                                      props:
                                        text: Code · develop
                                        as: span
                                        size: meta
                                        tone: faint
                                  content:
                                    - component: bb_theme:list
                                      props:
                                        layout: plain
                                        items:
                                          - cells:
                                              label:
                                                kind: text
                                                value: Branch
                                                emphasis: faint
                                              value:
                                                kind: mono
                                                value: bakers/bb-142-designbook-entity-view-mode
                                          - cells:
                                              label:
                                                kind: text
                                                value: Base branch
                                                emphasis: faint
                                              value:
                                                kind: mono
                                                value: develop
                                          - cells:
                                              label:
                                                kind: text
                                                value: Environments
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: develop
                                          - cells:
                                              label:
                                                kind: text
                                                value: Env vars
                                                emphasis: faint
                                              key:
                                                kind: mono
                                                value: BB_TARGET
                                              value:
                                                kind: masked
                                                revealed: false
                                              origin:
                                                kind: badge
                                                label: own
                                                tone: neutral
                              - component: bb_theme:collapsible
                                props:
                                  open: false
                                slots:
                                  label:
                                    - component: bb_theme:text
                                      props:
                                        text: Relations · 5
                                        as: span
                                        size: meta
                                        tone: faint
                                  content:
                                    - component: bb_theme:list
                                      props:
                                        layout: plain
                                        items:
                                          - cells:
                                              label:
                                                kind: text
                                                value: Parent
                                                emphasis: faint
                                              value:
                                                kind: badge
                                                label: BB-100
                                                tone: neutral
                                                mono: true
                                                url: /_workspace/1/ticket/2
                                          - cells:
                                              label:
                                                kind: text
                                                value: Sub-tickets
                                                emphasis: faint
                                              value:
                                                kind: badge
                                                label: BB-145
                                                tone: neutral
                                                mono: true
                                                url: /_workspace/1/ticket/7
                                              value_2:
                                                kind: badge
                                                label: BB-146
                                                tone: neutral
                                                mono: true
                                                url: /_workspace/1/ticket/8
                                          - cells:
                                              label:
                                                kind: text
                                                value: Blocked by
                                                emphasis: faint
                                              value:
                                                kind: badge
                                                label: BB-110
                                                tone: neutral
                                                mono: true
                                                url: /_workspace/1/ticket/3
                                              value_2:
                                                kind: badge
                                                label: BB-105
                                                tone: neutral
                                                mono: true
                                                url: /_workspace/1/ticket/5
                                          - cells:
                                              label:
                                                kind: text
                                                value: Origin
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: https://gitlab.example.com/bakers/bakers/-/issues/142
                            footer:
                              - component: bb_theme:button
                                props:
                                  variant: neutral
                                  label: Freeze ticket
                                  type: button
                              - component: bb_theme:button
                                props:
                                  variant: danger
                                  label: Cancel ticket
                                  type: button
                              - component: bb_theme:text
                                props:
                                  text: More settings
                                  size: meta
                                  href: /_workspace/1/ticket/1/edit
                          props:
                            surface: true
        - name: ticket-create
          group: Action
          section: tickets
          docs: |-
            The FILLED state of the create surface, and the head of its four: the other three are (empty), (rejected) and (unresolved context) below. They are one surface in four states rather than four sibling scenes — the dialog is the same dialog, and what differs is what has been typed into it and what the server said back. BB-332 demonstrated the grammar on these same four states in the design system; they moved here at the third review gate, because a scene of a ticket screen belongs to the tickets section while the written rule stays in the design system.
            This one is opened FROM THIS LIST, and that is what it adds to the grammar. Everything else is the agreed one without variation — two borderless text lines, the workflow on its own separated row above them because it decides the whole state flow, the remaining properties as one wrapping row of pills, no visible label anywhere, exactly one submit plus cancel — and what this scene adds is rule 8 doing its actual job: the context picker in the dialog head is pre-filled with bakers.build Platform, because that is the project the list behind the dialog is scoped to. Context is resolved, not routed.
            There is no assignee pill: an assignee follows from the conductor, so asking for it separately would be a redundant decision taken at the moment the operator knows least. The conductor is set here, and setting it is the web UI's agent affordance — so the side effect is NAMED beneath the pill row rather than confirmed, because the operator already chose it at the field.
          items:
            - scene: design-system:shell
              with:
                content:
                  - component: bb_theme:canvas
                    slots:
                      header:
                        - component: bb_theme:page_header
                          props:
                            title: Tickets
                            description: Every ticket in the keytec workspace
                          slots:
                            actions:
                              component: bb_theme:button
                              props:
                                variant: primary
                                icon_only: true
                                label: New ticket
                                type: button
                              slots:
                                icon:
                                  component: bb_theme:icon
                                  props:
                                    name: plus
                                    size: sm
                      main:
                        - entity: view.tickets
                          view_mode: default
                          record: 0
                overlay:
                  - component: bb_theme:dialog
                    props:
                      open: true
                      title: New ticket
                      label: New ticket
                      id: bakers-ticket-create
                      dismissible: true
                    slots:
                      body:
                        - component: bb_theme:form
                          props:
                            lead_label: Workflow
                          slots:
                            lead:
                              - component: bb_theme:property_pill
                                props:
                                  prominent: true
                                  name: workflow
                                  label: Workflow
                                  icon: board
                                  picker_id: create-workflow
                                  aria_label: Change workflow. Currently bb_work.
                                  value_label: bb_work
                                  values:
                                    - bb_work
                                  open: false
                                  options:
                                    - value: bb_work
                                      label: bb_work
                                      description: Work — plan before working
                                      selected: true
                            lines:
                              - component: bb_theme:form_input
                                props:
                                  type: text
                                  name: title
                                  id: create-title
                                  required: true
                                  placeholder: What needs to happen
                                  value: Retire the Gin-era ticket components
                              - component: bb_theme:form_textarea
                                props:
                                  name: description
                                  id: create-description
                                  rows: 3
                                  placeholder: The problem, and how the result is verified
                                  value: Repoint the Drupal routes at the new tickets screens and run sync-to, then delete ticket_detail and ticket-row.
                            pills:
                              - component: bb_theme:property_pill
                                props:
                                  name: project_id
                                  label: Project
                                  icon: dashboard
                                  picker_id: create-project
                                  aria_label: Change project. Currently bakers.build Platform.
                                  value_label: bakers.build Platform
                                  values:
                                    - bakers
                                  open: false
                                  searchable: true
                                  search_placeholder: Search projects
                                  search_label: Search projects
                                  options:
                                    - value: bakers
                                      label: bakers.build Platform
                                      selected: true
                                    - value: northwind-shop
                                      label: Northwind Shop
                                      selected: false
                              - component: bb_theme:property_pill
                                props:
                                  name: team
                                  label: Team
                                  icon: team
                                  picker_id: create-team
                                  aria_label: Change team. Currently Platform crew.
                                  value_label: Platform crew
                                  values:
                                    - platform-crew
                                  open: false
                                  options:
                                    - value: platform-crew
                                      label: Platform crew
                                      selected: true
                                    - value: ops-crew
                                      label: Ops crew
                                      selected: false
                              - component: bb_theme:property_pill
                                props:
                                  name: parent
                                  label: Parent
                                  icon: ticket
                                  picker_id: create-parent
                                  aria_label: Change parent. Currently BB-142 Add designbook entity view-mode for bb_ticket.
                                  value_label: BB-142
                                  values:
                                    - '1'
                                  open: false
                                  searchable: true
                                  search_placeholder: Search tickets
                                  search_label: Search tickets
                                  clearable: true
                                  clear_label: No parent
                                  options:
                                    - value: '1'
                                      label: BB-142 Add designbook entity view-mode for bb_ticket
                                      selected: true
                                    - value: '4'
                                      label: BB-118 Draft ticket_detail component spec
                                      selected: false
                              - component: bb_theme:property_pill
                                props:
                                  name: conductor
                                  label: Conductor
                                  icon: conductor
                                  picker_id: create-conductor
                                  aria_label: Change conductor. Currently cw-framework.
                                  value_label: cw-framework
                                  values:
                                    - cw-framework
                                  open: false
                                  clearable: true
                                  clear_label: No conductor
                                  options:
                                    - value: cw-framework
                                      label: cw-framework
                                      selected: true
                                    - value: mvd-thinkpad
                                      label: mvd-thinkpad
                                      selected: false
                              - component: bb_theme:property_pill
                                props:
                                  name: labels
                                  label: Labels
                                  icon: tag
                                  picker_id: create-labels
                                  aria_label: Change labels. Currently backend and ui are set.
                                  value_labels:
                                    - backend
                                    - ui
                                  values:
                                    - '1'
                                    - '2'
                                  open: false
                                  multiple: true
                                  clearable: true
                                  clear_label: No labels
                                  creatable: true
                                  create_label: label
                                  options:
                                    - value: '1'
                                      label: backend
                                      selected: true
                                    - value: '2'
                                      label: ui
                                      selected: true
                                    - value: '3'
                                      label: bug
                                      selected: false
                        - component: bb_theme:note
                          props:
                            lead: Set
                          slots:
                            body: This ticket is claimed at the next poll and an agent run starts on cw-framework. Clear the field to let it wait for a human.
                      actions:
                        - component: bb_theme:button
                          props:
                            variant: ghost
                            label: Cancel
                        - component: bb_theme:button
                          props:
                            variant: primary
                            label: Create ticket
                            type: submit
        - name: ticket-create (empty)
          group: Action
          section: tickets
          docs: |-
            The create dialog as it opens, centered in the shell's overlay slot (C1), on Linear's widget grammar (BB-332 D14 — the human rejected that ticket's first iteration labelled form at its own approval gate). Two borderless text lines carry the title and the description in their placeholders, and the three remaining properties sit beneath them as one wrapping row of pills: parent, conductor, labels. There are NO visible labels anywhere — each pill shows the field name, and the value beside it once one is set — so every control names itself for assistive technology through an aria-label instead.
            WORKFLOW IS NOT IN THE PILL ROW AT ALL. It sits on its own separated row directly beneath the head, above the title line, because it is not a peer of the other properties: the workflow decides the ticket's whole state flow, and it is the choice that cannot be changed cheaply once work has started. Making it merely the leading pill was tried and was not enough — first in a row still reads as "the first of these", and it is not one of these (BB-332 D16).
            It is deliberately NOT in the head breadcrumb either. bakers.build > Feature > New ticket was considered and rejected: the head already carries the context picker, and two pickers in one breadcrumb read as a single compound control rather than as two independent choices. The head says WHERE this acts; the workflow row says WHAT KIND of thing it is.
            There is NO assignee pill. An assignee follows from the conductor, so a second control for it would be a redundant decision at exactly the moment the operator has the least information. The project is likewise not a body field — but it is not static text either: it is the CONTEXT PICKER in the dialog head, pre-filled from where the operator came from and changeable there (BB-332 D15).
            Exactly one submit action plus cancel; the TUI's second submit row has no web equivalent, because it launches a local process a browser does not have, so the agent affordance is the conductor pill instead. The conductor is cleared here, which means the ticket waits for a human — and that is why this scene carries no consequence note: there is no consequence to name until a conductor is set. Three pills fit in one row, so there is deliberately no overflow control; the rule for when one appears is written in designbook/design-system/action-pattern.md, along with the rest of this grammar.
          items:
            - scene: design-system:shell
              with:
                content:
                  - component: bb_theme:canvas
                    slots:
                      header:
                        - component: bb_theme:page_header
                          props:
                            title: Tickets
                            description: Every ticket in the keytec workspace
                          slots:
                            actions:
                              component: bb_theme:button
                              props:
                                variant: primary
                                icon_only: true
                                label: New ticket
                                type: button
                              slots:
                                icon:
                                  component: bb_theme:icon
                                  props:
                                    name: plus
                                    size: sm
                      main:
                        - entity: view.tickets
                          view_mode: default
                          record: 0
                overlay:
                  - component: bb_theme:dialog
                    props:
                      open: true
                      title: New ticket
                      label: New ticket
                      id: bakers-ticket-create
                      dismissible: true
                    slots:
                      body:
                        - component: bb_theme:form
                          props:
                            lead_label: Workflow
                          slots:
                            lead:
                              - component: bb_theme:property_pill
                                props:
                                  prominent: true
                                  name: workflow
                                  label: Workflow
                                  icon: board
                                  picker_id: create-workflow
                                  aria_label: Change workflow. Currently bb_work.
                                  value_label: bb_work
                                  values:
                                    - bb_work
                                  open: false
                                  options:
                                    - value: bb_work
                                      label: bb_work
                                      description: Work — plan before working
                                      selected: true
                            lines:
                              - component: bb_theme:form_input
                                props:
                                  type: text
                                  name: title
                                  id: create-title
                                  required: true
                                  placeholder: What needs to happen
                              - component: bb_theme:form_textarea
                                props:
                                  name: description
                                  id: create-description
                                  rows: 3
                                  placeholder: The problem, and how the result is verified
                            pills:
                              - component: bb_theme:property_pill
                                props:
                                  name: project_id
                                  label: Project
                                  icon: dashboard
                                  picker_id: create-project
                                  aria_label: Change project. Currently bakers.build Platform.
                                  value_label: bakers.build Platform
                                  values:
                                    - bakers
                                  open: false
                                  searchable: true
                                  search_placeholder: Search projects
                                  search_label: Search projects
                                  options:
                                    - value: bakers
                                      label: bakers.build Platform
                                      selected: true
                                    - value: northwind-shop
                                      label: Northwind Shop
                                      selected: false
                              - component: bb_theme:property_pill
                                props:
                                  name: team
                                  label: Team
                                  icon: team
                                  picker_id: create-team
                                  aria_label: Change team. Currently Platform crew.
                                  value_label: Platform crew
                                  values:
                                    - platform-crew
                                  open: false
                                  options:
                                    - value: platform-crew
                                      label: Platform crew
                                      selected: true
                                    - value: ops-crew
                                      label: Ops crew
                                      selected: false
                              - component: bb_theme:property_pill
                                props:
                                  name: parent
                                  label: Parent
                                  icon: ticket
                                  picker_id: create-parent
                                  aria_label: Change parent. Currently no parent is set.
                                  open: false
                                  searchable: true
                                  search_placeholder: Search tickets
                                  search_label: Search tickets
                                  clearable: true
                                  clear_label: No parent
                                  options:
                                    - value: '1'
                                      label: BB-142 Add designbook entity view-mode for bb_ticket
                                      selected: false
                                    - value: '4'
                                      label: BB-118 Draft ticket_detail component spec
                                      selected: false
                              - component: bb_theme:property_pill
                                props:
                                  name: conductor
                                  label: Conductor
                                  icon: conductor
                                  picker_id: create-conductor
                                  aria_label: Change conductor. Currently no conductor is set.
                                  open: false
                                  clearable: true
                                  clear_label: No conductor
                                  options:
                                    - value: cw-framework
                                      label: cw-framework
                                      selected: false
                                    - value: mvd-thinkpad
                                      label: mvd-thinkpad
                                      selected: false
                              - component: bb_theme:property_pill
                                props:
                                  name: labels
                                  label: Labels
                                  icon: tag
                                  picker_id: create-labels
                                  aria_label: Change labels. Currently no labels are set.
                                  open: false
                                  multiple: true
                                  clearable: true
                                  clear_label: No labels
                                  creatable: true
                                  create_label: label
                                  options:
                                    - value: '1'
                                      label: backend
                                      selected: false
                                    - value: '2'
                                      label: ui
                                      selected: false
                                    - value: '3'
                                      label: bug
                                      selected: false
                      actions:
                        - component: bb_theme:button
                          props:
                            variant: ghost
                            label: Cancel
                        - component: bb_theme:button
                          props:
                            variant: primary
                            label: Create ticket
                            type: submit
        - name: ticket-create (rejected)
          group: Action
          section: tickets
          docs: |-
            The refusal state. The form is the FILLED form, byte for byte: this scene's body is emitted from the same source string as ticket-create's, so every typed value is provably still present — the title, the description and every pill value — and the contract check asserts the two bodies are identical rather than trusting the transcription. The server's refusal is rendered as a message with status error in the dialog's message slot, ABOVE the body, where the writer is looking. The dialog stays open. A rejected write must never cost the operator their typing, and any field change retires the message so a refusal never describes a form that no longer exists (action-pattern.md, level 1).
            Note which of the two notes is which. The error in the message slot is a REFUSAL — the write did not happen. The quiet consequence note beneath the pill row is a CONSEQUENCE — what will happen if the write succeeds. They are deliberately unlike each other in treatment, because reading one as the other is the mistake that made the consequence a teal status message in the previous iteration.
            The refusal shown is one this exact form can actually provoke — the chosen parent refusing a new child — and that is a requirement, not set dressing. Because the body is byte-equal to the filled one, an error like "title must not be empty" would describe a form that renders a title, i.e. an impossible state, and a story that shows an impossible refusal teaches the operator to distrust the real ones.
          items:
            - scene: design-system:shell
              with:
                content:
                  - component: bb_theme:canvas
                    slots:
                      header:
                        - component: bb_theme:page_header
                          props:
                            title: Tickets
                            description: Every ticket in the keytec workspace
                          slots:
                            actions:
                              component: bb_theme:button
                              props:
                                variant: primary
                                icon_only: true
                                label: New ticket
                                type: button
                              slots:
                                icon:
                                  component: bb_theme:icon
                                  props:
                                    name: plus
                                    size: sm
                      main:
                        - entity: view.tickets
                          view_mode: default
                          record: 0
                overlay:
                  - component: bb_theme:dialog
                    props:
                      open: true
                      title: New ticket
                      label: New ticket
                      id: bakers-ticket-create
                      dismissible: true
                    slots:
                      message:
                        component: bb_theme:message
                        props:
                          status: error
                        slots:
                          body: 'parent_id: BB-142 is closed, so it cannot take a new child. The ticket was not created.'
                      body:
                        - component: bb_theme:form
                          props:
                            lead_label: Workflow
                          slots:
                            lead:
                              - component: bb_theme:property_pill
                                props:
                                  prominent: true
                                  name: workflow
                                  label: Workflow
                                  icon: board
                                  picker_id: create-workflow
                                  aria_label: Change workflow. Currently bb_work.
                                  value_label: bb_work
                                  values:
                                    - bb_work
                                  open: false
                                  options:
                                    - value: bb_work
                                      label: bb_work
                                      description: Work — plan before working
                                      selected: true
                            lines:
                              - component: bb_theme:form_input
                                props:
                                  type: text
                                  name: title
                                  id: create-title
                                  required: true
                                  placeholder: What needs to happen
                                  value: Retire the Gin-era ticket components
                              - component: bb_theme:form_textarea
                                props:
                                  name: description
                                  id: create-description
                                  rows: 3
                                  placeholder: The problem, and how the result is verified
                                  value: Repoint the Drupal routes at the new tickets screens and run sync-to, then delete ticket_detail and ticket-row.
                            pills:
                              - component: bb_theme:property_pill
                                props:
                                  name: project_id
                                  label: Project
                                  icon: dashboard
                                  picker_id: create-project
                                  aria_label: Change project. Currently bakers.build Platform.
                                  value_label: bakers.build Platform
                                  values:
                                    - bakers
                                  open: false
                                  searchable: true
                                  search_placeholder: Search projects
                                  search_label: Search projects
                                  options:
                                    - value: bakers
                                      label: bakers.build Platform
                                      selected: true
                                    - value: northwind-shop
                                      label: Northwind Shop
                                      selected: false
                              - component: bb_theme:property_pill
                                props:
                                  name: team
                                  label: Team
                                  icon: team
                                  picker_id: create-team
                                  aria_label: Change team. Currently Platform crew.
                                  value_label: Platform crew
                                  values:
                                    - platform-crew
                                  open: false
                                  options:
                                    - value: platform-crew
                                      label: Platform crew
                                      selected: true
                                    - value: ops-crew
                                      label: Ops crew
                                      selected: false
                              - component: bb_theme:property_pill
                                props:
                                  name: parent
                                  label: Parent
                                  icon: ticket
                                  picker_id: create-parent
                                  aria_label: Change parent. Currently BB-142 Add designbook entity view-mode for bb_ticket.
                                  value_label: BB-142
                                  values:
                                    - '1'
                                  open: false
                                  searchable: true
                                  search_placeholder: Search tickets
                                  search_label: Search tickets
                                  clearable: true
                                  clear_label: No parent
                                  options:
                                    - value: '1'
                                      label: BB-142 Add designbook entity view-mode for bb_ticket
                                      selected: true
                                    - value: '4'
                                      label: BB-118 Draft ticket_detail component spec
                                      selected: false
                              - component: bb_theme:property_pill
                                props:
                                  name: conductor
                                  label: Conductor
                                  icon: conductor
                                  picker_id: create-conductor
                                  aria_label: Change conductor. Currently cw-framework.
                                  value_label: cw-framework
                                  values:
                                    - cw-framework
                                  open: false
                                  clearable: true
                                  clear_label: No conductor
                                  options:
                                    - value: cw-framework
                                      label: cw-framework
                                      selected: true
                                    - value: mvd-thinkpad
                                      label: mvd-thinkpad
                                      selected: false
                              - component: bb_theme:property_pill
                                props:
                                  name: labels
                                  label: Labels
                                  icon: tag
                                  picker_id: create-labels
                                  aria_label: Change labels. Currently backend and ui are set.
                                  value_labels:
                                    - backend
                                    - ui
                                  values:
                                    - '1'
                                    - '2'
                                  open: false
                                  multiple: true
                                  clearable: true
                                  clear_label: No labels
                                  creatable: true
                                  create_label: label
                                  options:
                                    - value: '1'
                                      label: backend
                                      selected: true
                                    - value: '2'
                                      label: ui
                                      selected: true
                                    - value: '3'
                                      label: bug
                                      selected: false
                        - component: bb_theme:note
                          props:
                            lead: Set
                          slots:
                            body: This ticket is claimed at the next poll and an agent run starts on cw-framework. Clear the field to let it wait for a human.
                      actions:
                        - component: bb_theme:button
                          props:
                            variant: ghost
                            label: Cancel
                        - component: bb_theme:button
                          props:
                            variant: primary
                            label: Create ticket
                            type: submit
        - name: ticket-create (unresolved context)
          group: Action
          section: tickets
          docs: |-
            The UNRESOLVED-CONTEXT state — and note what it is not. Until BB-332 D15 this scene was a refusal: the create action pressed with no project in scope opened a dialog that said "open a project to create a ticket" and could do nothing else, because D3 held the project as immovable context the way Drupal derives what can be added from the route.
            D15 dropped that. The reference contradicts it — Linear's own create dialog carries a Set team button AND a Change project combobox, both pre-filled from wherever you came from and both changeable on the spot — so the project is a CONTROL in the dialog, not immovable context, and this scene is the state where nothing filled it. The pill shows its own field name, Project, and asks; the message names the missing value and points at the control rather than telling the operator to navigate away.
            BB-420 TASK 34 MOVED THE CONTROL AGAIN, out of the dialog's head and into the peer pill row beside a new `team` field — "sowohl team als auch projekt soll eine pille sein" was the operator's own instruction. The state this scene depicts did not go with it: a required value can still be missing, the operator can still resolve it without leaving the dialog, and the message still names the control and points at it — only WHERE it points changed, from "the title above" to "below", because there is no longer a title holding a picker. `team` is left unset here too: it derives from the resolved project (see ticket-create's own docs), and an unresolved project resolves nothing for it either.
            The submit is disabled for a reason worth distinguishing: a REQUIRED VALUE IS MISSING, not "this action is unavailable here". The operator can resolve the first inside this dialog; the second they could only resolve by leaving it. Without a project a ticket would draw no bakers.build-nnn identifier, because allocateNumber() returns early without a project_id — which is why the value is required rather than merely nice. `team` is ALSO required, but carries no equivalent disabled-submit gate — nothing about a missing team stops a ticket from drawing its identifier, so an empty team is refused the ordinary required-field way, at submit, the same way an empty title already is.
            Read it against ticket-list (add action), which is the OTHER kind of absence: there the affordance is gone entirely, because that screen could not add at all. Here it is present and asking.
            Its body is emitted from the same source string as the empty scene's, so the two are identical but for the unresolved project pill, the team pill (also unset here, since it has nothing to derive from), the message and the disabled submit.
          items:
            - scene: design-system:shell
              with:
                content:
                  - component: bb_theme:canvas
                    slots:
                      header:
                        - component: bb_theme:page_header
                          props:
                            title: Tickets
                            description: Every ticket in the keytec workspace — no project in scope
                          slots:
                            actions:
                              component: bb_theme:button
                              props:
                                variant: primary
                                icon_only: true
                                label: New ticket
                                type: button
                              slots:
                                icon:
                                  component: bb_theme:icon
                                  props:
                                    name: plus
                                    size: sm
                      main:
                        - entity: view.tickets
                          view_mode: default
                          record: 0
                overlay:
                  - component: bb_theme:dialog
                    props:
                      open: true
                      title: New ticket
                      label: New ticket
                      id: bakers-ticket-create
                      dismissible: true
                    slots:
                      message:
                        component: bb_theme:message
                        props:
                          status: error
                        slots:
                          body: Pick a project below — a ticket needs one to draw its bakers.build-nnn identifier.
                      body:
                        - component: bb_theme:form
                          props:
                            lead_label: Workflow
                          slots:
                            lead:
                              - component: bb_theme:property_pill
                                props:
                                  prominent: true
                                  name: workflow
                                  label: Workflow
                                  icon: board
                                  picker_id: create-workflow
                                  aria_label: Change workflow. Currently bb_work.
                                  value_label: bb_work
                                  values:
                                    - bb_work
                                  open: false
                                  options:
                                    - value: bb_work
                                      label: bb_work
                                      description: Work — plan before working
                                      selected: true
                            lines:
                              - component: bb_theme:form_input
                                props:
                                  type: text
                                  name: title
                                  id: create-title
                                  required: true
                                  placeholder: What needs to happen
                              - component: bb_theme:form_textarea
                                props:
                                  name: description
                                  id: create-description
                                  rows: 3
                                  placeholder: The problem, and how the result is verified
                            pills:
                              - component: bb_theme:property_pill
                                props:
                                  name: project_id
                                  label: Project
                                  icon: dashboard
                                  picker_id: create-project
                                  aria_label: Set the project this ticket belongs to. None is resolved yet.
                                  open: false
                                  searchable: true
                                  search_placeholder: Search projects
                                  search_label: Search projects
                                  options:
                                    - value: bakers
                                      label: bakers.build Platform
                                      selected: false
                                    - value: northwind-shop
                                      label: Northwind Shop
                                      selected: false
                              - component: bb_theme:property_pill
                                props:
                                  name: team
                                  label: Team
                                  icon: team
                                  picker_id: create-team
                                  aria_label: Change team. Currently no team is set.
                                  open: false
                                  options:
                                    - value: platform-crew
                                      label: Platform crew
                                      selected: false
                                    - value: ops-crew
                                      label: Ops crew
                                      selected: false
                              - component: bb_theme:property_pill
                                props:
                                  name: parent
                                  label: Parent
                                  icon: ticket
                                  picker_id: create-parent
                                  aria_label: Change parent. Currently no parent is set.
                                  open: false
                                  searchable: true
                                  search_placeholder: Search tickets
                                  search_label: Search tickets
                                  clearable: true
                                  clear_label: No parent
                                  options:
                                    - value: '1'
                                      label: BB-142 Add designbook entity view-mode for bb_ticket
                                      selected: false
                                    - value: '4'
                                      label: BB-118 Draft ticket_detail component spec
                                      selected: false
                              - component: bb_theme:property_pill
                                props:
                                  name: conductor
                                  label: Conductor
                                  icon: conductor
                                  picker_id: create-conductor
                                  aria_label: Change conductor. Currently no conductor is set.
                                  open: false
                                  clearable: true
                                  clear_label: No conductor
                                  options:
                                    - value: cw-framework
                                      label: cw-framework
                                      selected: false
                                    - value: mvd-thinkpad
                                      label: mvd-thinkpad
                                      selected: false
                              - component: bb_theme:property_pill
                                props:
                                  name: labels
                                  label: Labels
                                  icon: tag
                                  picker_id: create-labels
                                  aria_label: Change labels. Currently no labels are set.
                                  open: false
                                  multiple: true
                                  clearable: true
                                  clear_label: No labels
                                  creatable: true
                                  create_label: label
                                  options:
                                    - value: '1'
                                      label: backend
                                      selected: false
                                    - value: '2'
                                      label: ui
                                      selected: false
                                    - value: '3'
                                      label: bug
                                      selected: false
                      actions:
                        - component: bb_theme:button
                          props:
                            variant: ghost
                            label: Cancel
                        - component: bb_theme:button
                          props:
                            variant: primary
                            label: Create ticket
                            type: submit
                            disabled: true
        - name: ticket-inline-edit
          group: Action
          section: tickets
          docs: |-
            HOW A TICKET IS EDITED: in place, in the inspector, and the pick is the write (action-pattern.md, Inline edit). The displayed VALUE is the trigger; there is no edit dialog and no Save button while JavaScript runs. A pick that changes a field submits the property form at once, and the field says beside its value what happened: "Saved" (shown on Priority), or the error that refused the write. A pick on a field someone else changed since the page loaded writes nothing and says "Someone changed this meanwhile. The page shows their value." Without JavaScript the form keeps its Save button. The rows are the inspector grid: 96px labels and 32px rows.

            This scene is the reference render for one picker OPEN, because Storybook never calls Drupal.attachBehaviors: the open state is rendered from a prop. The open panel shows a checkmark on the current value and offers the clear row as its FIRST row.

            STATE IS DELIBERATELY ABSENT from this set: by action-pattern.md a transition is confirmed, and a pick that is the write cannot carry a confirmation. CONDUCTOR is the one field here with a server-side effect, so the effect is NAMED at the field. The other fields are reversible and name nothing.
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
                            title: BB-142 · Add designbook entity view-mode for bb_ticket
                            description: Editing happens in the inspector - each pick saves itself
                      main:
                        - component: bb_theme:zone
                          props:
                            inset: none
                            gap: sm
                          slots:
                            heading: Where the edit happens
                            content: 'The inspector on the right is the detail screen''s own trailing column of properties, shown here with one picker open. There is no edit dialog and no Save button: a pick in any of these fields saves itself, and the field says "Saved" beside its value, or the error that refused the write. The operator stays on this surface. The main region is deliberately almost empty, because this scene is about the inspector; the full body is what ticket-detail shows.'
                      inspector:
                        - component: bb_theme:inspector
                          slots:
                            rows:
                              - component: bb_theme:form
                                slots:
                                  lines:
                                    - component: bb_theme:list
                                      props:
                                        layout: plain
                                        items:
                                          - cells:
                                              label:
                                                kind: text
                                                value: Assignee
                                                emphasis: faint
                                              value:
                                                kind: picker
                                                label: Assignee
                                                icon: user
                                                picker_id: inline-assignee
                                                multiple: false
                                                clearable: true
                                                clear_label: Unassigned
                                                open: false
                                                value_labels:
                                                  - Christian Wiedemann
                                                options:
                                                  - value: '1'
                                                    label: Christian Wiedemann
                                                    selected: true
                                                  - value: '2'
                                                    label: Sven Gruber
                                                    selected: false
                                                autosave: true
                                          - cells:
                                              label:
                                                kind: text
                                                value: Reviewers
                                                emphasis: faint
                                              value:
                                                kind: picker
                                                label: Reviewers
                                                icon: user
                                                picker_id: inline-reviewers
                                                multiple: true
                                                searchable: true
                                                selected_chips: true
                                                clearable: true
                                                clear_label: No reviewers
                                                open: false
                                                value_labels:
                                                  - Ada Lovelace
                                                  - Alan Mathison Turing
                                                selected:
                                                  - value: '4'
                                                    label: Ada Lovelace
                                                  - value: '5'
                                                    label: Alan Mathison Turing
                                                options:
                                                  - value: '4'
                                                    label: Ada Lovelace
                                                    selected: true
                                                  - value: '5'
                                                    label: Alan Mathison Turing
                                                    selected: true
                                                  - value: '1'
                                                    label: Christian Wiedemann
                                                    selected: false
                                                autosave: true
                                          - cells:
                                              label:
                                                kind: text
                                                value: Priority
                                                emphasis: faint
                                              value:
                                                kind: picker
                                                label: Priority
                                                picker_id: inline-priority
                                                multiple: false
                                                clearable: true
                                                clear_label: No priority
                                                open: true
                                                value_labels:
                                                  - P2
                                                options:
                                                  - value: '1'
                                                    label: P1
                                                    description: High
                                                    selected: false
                                                  - value: '2'
                                                    label: P2
                                                    description: Medium
                                                    selected: true
                                                  - value: '3'
                                                    label: P3
                                                    description: Low
                                                    selected: false
                                                autosave: true
                                                status: Saved
                                          - cells:
                                              label:
                                                kind: text
                                                value: Conductor
                                                emphasis: faint
                                              value:
                                                kind: picker
                                                label: Conductor
                                                icon: conductor
                                                picker_id: inline-conductor
                                                multiple: false
                                                clearable: true
                                                clear_label: No conductor
                                                open: false
                                                value_labels:
                                                  - cw-framework
                                                options:
                                                  - value: cw-framework
                                                    label: cw-framework
                                                    selected: true
                                                  - value: mvd-thinkpad
                                                    label: mvd-thinkpad
                                                    selected: false
                                                autosave: true
                              - component: bb_theme:note
                                props:
                                  lead: Set
                                slots:
                                  body: This ticket is claimed at the next poll and an agent run starts on cw-framework. Clear the field to let it wait for a human.
                              - component: bb_theme:list
                                props:
                                  layout: plain
                                  items:
                                    - cells:
                                        label:
                                          kind: text
                                          value: Type
                                          emphasis: faint
                                        value:
                                          kind: picker
                                          label: Type
                                          icon: tag
                                          picker_id: inline-type
                                          multiple: false
                                          clearable: true
                                          clear_label: No type
                                          open: false
                                          value_labels:
                                            - feature
                                          options:
                                            - value: '4'
                                              label: feature
                                              selected: true
                                            - value: '5'
                                              label: bug
                                              selected: false
                                            - value: '6'
                                              label: chore
                                              selected: false
                                            - value: '7'
                                              label: epic
                                              selected: false
                                          autosave: true
                                    - cells:
                                        label:
                                          kind: text
                                          value: Recipe
                                          emphasis: faint
                                        value:
                                          kind: picker
                                          label: Recipe
                                          icon: tag
                                          picker_id: inline-recipe
                                          multiple: false
                                          clearable: true
                                          clear_label: No recipe
                                          open: false
                                          value_labels:
                                            - ddev-drupal
                                          options:
                                            - value: '8'
                                              label: ddev-drupal
                                              selected: true
                                            - value: '9'
                                              label: docs-authoring
                                              selected: false
                                          autosave: true
                                    - cells:
                                        label:
                                          kind: text
                                          value: Labels
                                          emphasis: faint
                                        value:
                                          kind: picker
                                          label: Labels
                                          icon: tag
                                          picker_id: inline-labels
                                          multiple: true
                                          clearable: true
                                          clear_label: No labels
                                          creatable: true
                                          create_label: label
                                          open: false
                                          value_labels:
                                            - backend
                                            - ui
                                          options:
                                            - value: '1'
                                              label: backend
                                              selected: true
                                            - value: '2'
                                              label: ui
                                              selected: true
                                            - value: '3'
                                              label: bug
                                              selected: false
                                          autosave: true
        - name: ticket-cancel
          group: Action
          section: tickets
          docs: |-
            A confirmed action, and one of exactly two kinds the rule allows: this one DISCARDS the ticket. It is the same dialog component with prose in its body slot and two actions — there is no confirm_dialog anywhere in this theme, because a confirmation differs from a create dialog in its content and not in its structure, and a separate component would drift from the hull it was copied from.
            The prose names the concrete effect — which ticket, what happens to its run, and what survives — and never asks "are you sure?", which would tell the operator only that something will happen.
            The escape hatch is labelled "Keep ticket" rather than "Cancel". On a surface whose primary action is itself called Cancel, a ghost button labelled Cancel would ask the operator which cancel is meant. One submit plus one ghost is the invariant; the ghost's wording is pinned only where it can be.
          items:
            - scene: design-system:shell
              with:
                content:
                  - component: bb_theme:canvas
                    slots:
                      header:
                        - component: bb_theme:page_header
                          props:
                            title: BB-142 · Add designbook entity view-mode for bb_ticket
                            description: bakers.build Platform · bb_work · cw-framework
                          slots:
                            subline:
                              - component: bb_theme:text
                                props:
                                  text: 'bakers.build Platform · bb_work · '
                                  as: span
                                  size: meta
                                  tone: faint
                              - component: bb_theme:badge
                                props:
                                  label: cw-framework
                                  tone: lease
                                  mono: true
                                  icon: lock
                        - component: bb_theme:summary-band
                          slots:
                            flow:
                              component: bb_theme:state-flow
                              props:
                                states:
                                  - backlog
                                  - qualification
                                  - plan
                                  - working
                                  - review
                                  - done
                                current: working
                                label: Workflow
                            summary:
                              entity: bb_comment.bb_comment
                              view_mode: teaser
                              select: $[ticket_id='1' and type = 'summary'][-1]
                            links:
                              - component: bb_theme:link-group
                                props:
                                  label: Origin
                                  links:
                                    - url: https://gitlab.example.com/bakers/bakers/-/issues/142
                                      title: https://gitlab.example.com/bakers/bakers/-/issues/142
                                      kind: doc
                              - component: bb_theme:link-group
                                props:
                                  label: Code
                                  links:
                                    - url: https://gitlab.example.com/bakers/bakers/-/merge_requests/88
                                      title: MR !88 — designbook entity view-mode
                                      kind: mr
                                    - url: https://gitlab.example.com/bakers/bakers/-/tree/bakers/bb-142-designbook-entity-view-mode
                                      title: bakers/bb-142-designbook-entity-view-mode
                                      kind: branch
                              - component: bb_theme:link-group
                                props:
                                  label: Test results
                                  links:
                                    - url: https://gitlab.example.com/bakers/bakers/-/pipelines/48213
                                      title: 'Pipeline #48213 (passed)'
                                      kind: ci
                                    - url: https://gitlab.example.com/bakers/bakers/-/jobs/48213/artifacts/file/playwright-report/index.html
                                      title: Playwright BDD report — 48 scenarios
                                      kind: report
                                      passed: 46
                                      failed: 2
                                      duration: 3m 41s
                              - component: bb_theme:link-group
                                props:
                                  label: Try it yourself
                                  links:
                                    - url: https://bb-142.ddev.site/bakers/ticket
                                      title: Tickets screen on the bb-142 worktree
                                      kind: ddev
                              - component: bb_theme:link-group
                                props:
                                  label: More
                                  links:
                                    - url: https://bakers.example.com/docs/designbook
                                      title: Designbook docs
                                      kind: doc
                      main:
                        - entity: bb_ticket.bb_ticket
                          view_mode: full
                          select: $[id='1']
                      inspector:
                        - component: bb_theme:inspector
                          slots:
                            rows:
                              - component: bb_theme:form
                                slots:
                                  lines:
                                    - component: bb_theme:list
                                      props:
                                        layout: plain
                                        items:
                                          - cells:
                                              label:
                                                kind: text
                                                value: Assignee
                                                emphasis: faint
                                              value:
                                                kind: picker
                                                label: Assignee
                                                picker_id: meta-assignee
                                                multiple: false
                                                clearable: true
                                                clear_label: Unassigned
                                                open: false
                                                value_labels:
                                                  - Christian Wiedemann
                                                options:
                                                  - value: '1'
                                                    label: Christian Wiedemann
                                                    selected: true
                                                  - value: '2'
                                                    label: Sven Gruber
                                                    selected: false
                                                  - value: '3'
                                                    label: Marieke van Dijk
                                                    selected: false
                                          - cells:
                                              label:
                                                kind: text
                                                value: Reviewers
                                                emphasis: faint
                                              value:
                                                kind: picker
                                                label: Reviewers
                                                icon: user
                                                picker_id: meta-reviewers
                                                multiple: true
                                                searchable: true
                                                selected_chips: true
                                                clearable: true
                                                clear_label: No reviewers
                                                open: false
                                                value_labels: []
                                                selected: []
                                                options:
                                                  - value: '4'
                                                    label: Ada Lovelace
                                                    selected: false
                                                  - value: '5'
                                                    label: Alan Mathison Turing
                                                    selected: false
                                                  - value: '1'
                                                    label: Christian Wiedemann
                                                    selected: false
                                          - cells:
                                              label:
                                                kind: text
                                                value: Conductor
                                                emphasis: faint
                                              value:
                                                kind: picker
                                                label: Conductor
                                                picker_id: meta-conductor
                                                multiple: false
                                                clearable: true
                                                clear_label: No conductor
                                                open: false
                                                value_labels:
                                                  - cw-framework
                                                options:
                                                  - value: '1'
                                                    label: cw-framework
                                                    selected: true
                                                  - value: '2'
                                                    label: mvd-thinkpad
                                                    selected: false
                                          - cells:
                                              label:
                                                kind: text
                                                value: Priority
                                                emphasis: faint
                                              value:
                                                kind: picker
                                                label: Priority
                                                picker_id: meta-priority
                                                multiple: false
                                                clearable: true
                                                clear_label: No priority
                                                open: false
                                                value_labels:
                                                  - P2
                                                options:
                                                  - value: '1'
                                                    label: P1
                                                    description: High
                                                    selected: false
                                                  - value: '2'
                                                    label: P2
                                                    description: Medium
                                                    selected: true
                                                  - value: '3'
                                                    label: P3
                                                    description: Low
                                                    selected: false
                                          - cells:
                                              label:
                                                kind: text
                                                value: Labels
                                                emphasis: faint
                                              value:
                                                kind: picker
                                                label: Labels
                                                picker_id: meta-labels
                                                multiple: true
                                                clearable: true
                                                clear_label: No labels
                                                creatable: true
                                                create_label: label
                                                open: false
                                                value_labels:
                                                  - backend
                                                  - ui
                                                options:
                                                  - value: '1'
                                                    label: backend
                                                    selected: true
                                                  - value: '2'
                                                    label: ui
                                                    selected: true
                                                  - value: '3'
                                                    label: bug
                                                    selected: false
                                          - cells:
                                              label:
                                                kind: text
                                                value: Estimate
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: 4h
                                          - cells:
                                              label:
                                                kind: text
                                                value: Spent
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: 3h
                                          - cells:
                                              label:
                                                kind: text
                                                value: Branch
                                                emphasis: faint
                                              value:
                                                kind: mono
                                                value: bakers/bb-142-designbook-entity-view-mode
                                          - cells:
                                              label:
                                                kind: text
                                                value: Base branch
                                                emphasis: faint
                                              value:
                                                kind: mono
                                                value: develop
                                          - cells:
                                              label:
                                                kind: text
                                                value: Environments
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: develop
                                          - cells:
                                              label:
                                                kind: text
                                                value: Env vars
                                                emphasis: faint
                                              key:
                                                kind: mono
                                                value: BB_TARGET
                                              value:
                                                kind: masked
                                                revealed: false
                                              origin:
                                                kind: badge
                                                label: own
                                                tone: neutral
                                          - cells:
                                              label:
                                                kind: text
                                                value: Parent
                                                emphasis: faint
                                              value:
                                                kind: mono
                                                value: BB-100
                                          - cells:
                                              label:
                                                kind: text
                                                value: Sub-tickets
                                                emphasis: faint
                                              value:
                                                kind: mono
                                                value: BB-145, BB-146
                                          - cells:
                                              label:
                                                kind: text
                                                value: Blocked by
                                                emphasis: faint
                                              value:
                                                kind: mono
                                                value: BB-110, BB-105
                                          - cells:
                                              label:
                                                kind: text
                                                value: Origin
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: https://gitlab.example.com/bakers/bakers/-/issues/142
                                          - cells:
                                              label:
                                                kind: text
                                                value: Referenced
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: —
                                                emphasis: faint
                                  actions:
                                    - component: bb_theme:button
                                      props:
                                        variant: primary
                                        type: submit
                                        label: Save
                overlay:
                  - component: bb_theme:dialog
                    props:
                      open: true
                      title: Cancel this ticket?
                      label: Confirm cancelling BB-142
                      id: bakers-ticket-cancel
                      dismissible: true
                    slots:
                      body: <p class="m-0 text-body text-text leading-normal">Cancel <strong>BB-142</strong>. The ticket is discarded, its open run on <strong>cw-framework</strong> is retired, and no further agent work is dispatched for it. Its branch <code>bakers/bb-142-designbook-entity-view-mode</code> and everything already pushed to it stay where they are.</p>
                      actions:
                        - component: bb_theme:button
                          props:
                            variant: ghost
                            label: Keep ticket
                        - component: bb_theme:button
                          props:
                            variant: primary
                            label: Cancel ticket
                            type: submit
        - name: project-runs-list
          group: Screens
          section: tickets
          docs: 'The project Runs tab LISTING (BB-592), the route `view.runs.project_runs`. One list row per run through the `view.runs` mapping and the shared listing `pattern`: headline = the ticket identifier (it links to the ticket, because a run has no detail surface), the run state and the state it started from ("From"); meta = conductor, agent and start time ("Started"); right = the duration ("Took", with an explicit `s` unit — a zero duration reads "0 s", an absent one a faint dash). There is no column header: ordering is the exposed "Sort by" dropdown (Started, newest first by default), depicted in the search toolbar directly above the rows — `filters` with `layout: bar`, a Title search beside a `form_label` "Sort by" and its native `form_select` (one `sort_bef_combine` select). The run STATISTICS for the same project are `project-detail-runs` in the projects section.'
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
                            title: Project runs
                            description: bakers.build Platform · every run of this project's tickets
                          slots:
                            tabs:
                              component: bb_theme:tabs
                              props:
                                label: Project sections
                                items:
                                  - label: Overview
                                    url: /?path=/story/designbook-sections-projects-scenes--project-detail-overview
                                    active: false
                                  - label: Board
                                    url: /?path=/story/designbook-sections-projects-scenes--project-detail-board
                                    active: false
                                  - label: Tickets
                                    url: /?path=/story/designbook-sections-my-work-scenes--ticket-list
                                    active: false
                                  - label: Insights
                                    url: /?path=/story/designbook-sections-projects-scenes--project-detail-stats
                                    active: false
                                  - label: Runs
                                    url: /?path=/story/designbook-sections-my-work-scenes--project-runs-list
                                    active: true
                                  - label: Members
                                    url: /?path=/story/designbook-sections-projects-scenes--project-detail-members
                                    active: false
                                  - label: Settings
                                    url: /?path=/story/designbook-sections-projects-scenes--project-detail-settings
                                    active: false
                      main:
                        - component: bb_theme:zone
                          slots:
                            content:
                              - component: bb_theme:filters
                                props:
                                  layout: bar
                                  label: Search runs
                                slots:
                                  controls:
                                    - component: bb_theme:zone
                                      props:
                                        inset: none
                                        gap: sm
                                      slots:
                                        content:
                                          - component: bb_theme:form_label
                                            props:
                                              for: edit-runs-title
                                            slots:
                                              title: Title
                                          - component: bb_theme:form_input
                                            props:
                                              type: search
                                              id: edit-runs-title
                                              name: title
                                              value: ''
                                    - component: bb_theme:zone
                                      props:
                                        inset: none
                                        gap: sm
                                      slots:
                                        content:
                                          - component: bb_theme:form_label
                                            props:
                                              for: edit-sort-bef-combine
                                            slots:
                                              title: Sort by
                                          - component: bb_theme:form_select
                                            props:
                                              id: edit-sort-bef-combine
                                              name: sort_bef_combine
                                              options:
                                                - value: started_at_DESC
                                                  label: Started, newest first
                                                  selected: true
                                                - value: started_at_ASC
                                                  label: Started, oldest first
                                                - value: duration_s_ASC
                                                  label: Duration, shortest first
                                                - value: duration_s_DESC
                                                  label: Duration, longest first
                              - entity: view.runs
                                view_mode: default
        - name: run-detail
          group: Action
          section: tickets
          docs: |-
            The run detail overlay, opened from the Run history zone that already sits in the ticket detail's body. It is not a route and not a screen of its own section: BB-336's gate abolished the Runs surface, and this is the one thing that survived it — what lets a failed or expired run be investigated WITHOUT OPENING A TERMINAL. That is why the error log is the centre of it, and why a run is reached from its ticket rather than from a list of all runs. A run is only ever part of a ticket here.
            READ-ONLY, and structurally so. It uses the same dialog hull as the create, inline-edit and cancel surfaces beside it, but it deliberately does NOT follow their widget grammar: no property pills, no borderless text lines, no submit — and NO actions slot at all, so the hull renders no action row. designbook/design-system/action-pattern.md binds that grammar to ADD, EDIT and ORGANISATION surfaces, and a read-only overlay is none of those (C5). The head's context segment is the ticket identifier as PLAIN TEXT for the same reason: a picker there would be a control on a surface that controls nothing.
            Underneath it is the real ticket detail, and its Run history now shows all FIVE run states. That is not incidental. The five have to be tellable apart WITHOUT COLOUR (C2), and the same frame is where the view-mode split is checked (C4) — the row moved to `teaser` so `full` could become this overlay, and a wrong view mode renders an EMPTY component instead of raising, so only looking at it settles the question.
            The shell is REFERENCED rather than inlined, and the band and inspector are aliased rather than retyped, exactly as `ticket-cancel` beside it does. BB-336's D1 originally copied the chrome because a referenced scene could not take an overlay without printing a literal placeholder; BB-378 removed that constraint along with `page`, so the workaround goes with it.
            Nothing opens or closes this. `open: true` is a prop; modality, the focus trap and Escape belong to the ticket that makes these dialogs interactive.
          items:
            - scene: design-system:shell
              with:
                content:
                  - component: bb_theme:canvas
                    slots:
                      header:
                        - component: bb_theme:page_header
                          props:
                            title: BB-142 · Add designbook entity view-mode for bb_ticket
                            description: bakers.build Platform · bb_work · claimed by cw-framework
                        - component: bb_theme:ticket_status_band
                          slots:
                            flow:
                              component: bb_theme:state-flow
                              props:
                                states:
                                  - backlog
                                  - qualification
                                  - plan
                                  - working
                                  - review
                                  - done
                                current: working
                                label: Workflow
                            summary:
                              entity: bb_comment.bb_comment
                              view_mode: teaser
                              select: $[ticket_id='1' and type = 'summary'][-1]
                            links:
                              - component: bb_theme:link-group
                                props:
                                  label: Origin
                                  links:
                                    - url: https://gitlab.example.com/bakers/bakers/-/issues/142
                                      title: https://gitlab.example.com/bakers/bakers/-/issues/142
                                      kind: doc
                              - component: bb_theme:link-group
                                props:
                                  label: Code
                                  links:
                                    - url: https://gitlab.example.com/bakers/bakers/-/merge_requests/88
                                      title: MR !88 — designbook entity view-mode
                                      kind: mr
                                    - url: https://gitlab.example.com/bakers/bakers/-/tree/bakers/bb-142-designbook-entity-view-mode
                                      title: bakers/bb-142-designbook-entity-view-mode
                                      kind: branch
                              - component: bb_theme:link-group
                                props:
                                  label: Test results
                                  links:
                                    - url: https://gitlab.example.com/bakers/bakers/-/pipelines/48213
                                      title: 'Pipeline #48213 (passed)'
                                      kind: ci
                                    - url: https://gitlab.example.com/bakers/bakers/-/jobs/48213/artifacts/file/playwright-report/index.html
                                      title: Playwright BDD report — 48 scenarios
                                      kind: report
                                      passed: 46
                                      failed: 2
                                      duration: 3m 41s
                              - component: bb_theme:link-group
                                props:
                                  label: Try it yourself
                                  links:
                                    - url: https://bb-142.ddev.site/bakers/ticket
                                      title: Tickets screen on the bb-142 worktree
                                      kind: ddev
                              - component: bb_theme:link-group
                                props:
                                  label: More
                                  links:
                                    - url: https://bakers.example.com/docs/designbook
                                      title: Designbook docs
                                      kind: doc
                      main:
                        - entity: bb_ticket.bb_ticket
                          view_mode: full
                          select: $[id='1']
                      inspector:
                        - component: bb_theme:inspector
                          slots:
                            rows:
                              - component: bb_theme:list
                                props:
                                  layout: lines
                                  items:
                                    - cells:
                                        label:
                                          kind: text
                                          value: Assignee
                                          emphasis: faint
                                        value:
                                          kind: picker
                                          label: Assignee
                                          picker_id: meta-assignee
                                          multiple: false
                                          clearable: true
                                          clear_label: Unassigned
                                          open: false
                                          value_labels:
                                            - Christian Wiedemann
                                          options:
                                            - value: '1'
                                              label: Christian Wiedemann
                                              selected: true
                                            - value: '2'
                                              label: Sven Gruber
                                              selected: false
                                            - value: '3'
                                              label: Marieke van Dijk
                                              selected: false
                                    - cells:
                                        label:
                                          kind: text
                                          value: Reviewers
                                          emphasis: faint
                                        value:
                                          kind: text
                                          value: Ada Lovelace, Alan Mathison Turing
                                    - cells:
                                        label:
                                          kind: text
                                          value: Conductor
                                          emphasis: faint
                                        value:
                                          kind: picker
                                          label: Conductor
                                          picker_id: meta-conductor
                                          multiple: false
                                          clearable: true
                                          clear_label: No conductor
                                          open: false
                                          value_labels:
                                            - cw-framework
                                          options:
                                            - value: '1'
                                              label: cw-framework
                                              selected: true
                                            - value: '2'
                                              label: mvd-thinkpad
                                              selected: false
                                    - cells:
                                        label:
                                          kind: text
                                          value: Priority
                                          emphasis: faint
                                        value:
                                          kind: picker
                                          label: Priority
                                          picker_id: meta-priority
                                          multiple: false
                                          clearable: true
                                          clear_label: No priority
                                          open: false
                                          value_labels:
                                            - P2
                                          options:
                                            - value: '1'
                                              label: P1
                                              description: High
                                              selected: false
                                            - value: '2'
                                              label: P2
                                              description: Medium
                                              selected: true
                                            - value: '3'
                                              label: P3
                                              description: Low
                                              selected: false
                                    - cells:
                                        label:
                                          kind: text
                                          value: Labels
                                          emphasis: faint
                                        value:
                                          kind: picker
                                          label: Labels
                                          picker_id: meta-labels
                                          multiple: true
                                          clearable: true
                                          clear_label: No labels
                                          creatable: true
                                          create_label: label
                                          open: false
                                          value_labels:
                                            - backend
                                            - ui
                                          options:
                                            - value: '1'
                                              label: backend
                                              selected: true
                                            - value: '2'
                                              label: ui
                                              selected: true
                                            - value: '3'
                                              label: bug
                                              selected: false
                                    - cells:
                                        label:
                                          kind: text
                                          value: Estimate
                                          emphasis: faint
                                        value:
                                          kind: text
                                          value: 4h
                                    - cells:
                                        label:
                                          kind: text
                                          value: Spent
                                          emphasis: faint
                                        value:
                                          kind: text
                                          value: 3h
                                    - cells:
                                        label:
                                          kind: text
                                          value: Branch
                                          emphasis: faint
                                        value:
                                          kind: mono
                                          value: bakers/bb-142-designbook-entity-view-mode
                                    - cells:
                                        label:
                                          kind: text
                                          value: Base branch
                                          emphasis: faint
                                        value:
                                          kind: mono
                                          value: develop
                                    - cells:
                                        label:
                                          kind: text
                                          value: Environments
                                          emphasis: faint
                                        value:
                                          kind: text
                                          value: develop
                                    - cells:
                                        label:
                                          kind: text
                                          value: Env vars
                                          emphasis: faint
                                        key:
                                          kind: mono
                                          value: BB_TARGET
                                        value:
                                          kind: masked
                                          revealed: false
                                        origin:
                                          kind: badge
                                          label: own
                                          tone: neutral
                                    - cells:
                                        label:
                                          kind: text
                                          value: Parent
                                          emphasis: faint
                                        value:
                                          kind: mono
                                          value: BB-100
                                    - cells:
                                        label:
                                          kind: text
                                          value: Sub-tickets
                                          emphasis: faint
                                        value:
                                          kind: mono
                                          value: BB-145, BB-146
                                    - cells:
                                        label:
                                          kind: text
                                          value: Blocked by
                                          emphasis: faint
                                        value:
                                          kind: mono
                                          value: BB-110, BB-105
                                    - cells:
                                        label:
                                          kind: text
                                          value: Origin
                                          emphasis: faint
                                        value:
                                          kind: text
                                          value: https://gitlab.example.com/bakers/bakers/-/issues/142
                                    - cells:
                                        label:
                                          kind: text
                                          value: Referenced
                                          emphasis: faint
                                        value:
                                          kind: text
                                          value: —
                                          emphasis: faint
                overlay:
                  - component: bb_theme:dialog
                    props:
                      open: true
                      title: Run
                      label: Run detail
                      id: bakers-run-detail
                      dismissible: true
                    slots:
                      context: BB-142
                      body:
                        - entity: bb_run.bb_run
                          view_mode: overlay
                          select: $[state='failed'][0]
        - name: run-canonical
          group: Screens
          section: tickets
          docs: |-
            The ticket-relative canonical run page. It is a SCREEN, not an overlay: the scene owns the canvas, the page_header (breadcrumb, title, Overview tab) and the inspector. `bb_run.bb_run` `full` emits only the left-column body — latest ticket summary, then one newest run activity.
            Breadcrumb is Workspace → Ticket → current Run, inside the shared header, not a Drupal breadcrumb region. Linked parents, unlinked current crumb. Overlay is empty. Logs are download links only; the error log and log-viewer stay on the overlay scene.
            Sample is run id 3 (running), so Status carries Cancel run.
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
                            title: 'Run #3'
                          slots:
                            breadcrumb:
                              - component: bb_theme:breadcrumb
                                props:
                                  items:
                                    - label: keytec
                                      url: /_workspace/1
                                    - label: BB-142
                                      url: /_workspace/1/ticket/1
                                    - label: 'Run #3'
                            tabs:
                              - component: bb_theme:tabs
                                props:
                                  label: Run sections
                                  items:
                                    - label: Overview
                                      url: /?path=/story/designbook-sections-my-work-scenes--run-canonical
                                      active: true
                      main:
                        - entity: bb_run.bb_run
                          view_mode: full
                          select: $[id='3']
                      inspector:
                        - component: bb_theme:inspector
                          props:
                            surface: true
                          slots:
                            rows:
                              - component: bb_theme:zone
                                props:
                                  inset: none
                                  gap: sm
                                  columns: 1
                                slots:
                                  heading: Status
                                  content:
                                    - component: bb_theme:list
                                      props:
                                        layout: plain
                                        items:
                                          - cells:
                                              label:
                                                kind: text
                                                value: State
                                                emphasis: faint
                                              value:
                                                kind: badge
                                                label: running
                                                tone: running
                                                icon: run
                                                dot: true
                                    - component: bb_theme:button
                                      props:
                                        variant: danger
                                        label: Cancel run
                                        type: button
                              - component: bb_theme:zone
                                props:
                                  inset: none
                                  gap: sm
                                  columns: 1
                                slots:
                                  heading: Attribution
                                  content:
                                    - component: bb_theme:list
                                      props:
                                        layout: plain
                                        items:
                                          - cells:
                                              label:
                                                kind: text
                                                value: Ticket
                                                emphasis: faint
                                              value:
                                                kind: link
                                                value: BB-142
                                                url: /_workspace/1/ticket/1
                                          - cells:
                                              label:
                                                kind: text
                                                value: Conductor
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: cw-framework
                                          - cells:
                                              label:
                                                kind: text
                                                value: Agent
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: claude
                                          - cells:
                                              label:
                                                kind: text
                                                value: Harness
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: claude-code
                                          - cells:
                                              label:
                                                kind: text
                                                value: Model
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: opus
                                          - cells:
                                              label:
                                                kind: text
                                                value: Model version
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: claude-opus-4-5-20251101
                              - component: bb_theme:zone
                                props:
                                  inset: none
                                  gap: sm
                                  columns: 1
                                slots:
                                  heading: Timing
                                  content:
                                    - component: bb_theme:list
                                      props:
                                        layout: plain
                                        items:
                                          - cells:
                                              label:
                                                kind: text
                                                value: Started
                                                emphasis: faint
                                              value:
                                                kind: mono
                                                value: 30 Jun 2026, 15:50
                                          - cells:
                                              label:
                                                kind: text
                                                value: Heartbeat
                                                emphasis: faint
                                              value:
                                                kind: mono
                                                value: 30 Jun 2026, 16:45
                                          - cells:
                                              label:
                                                kind: text
                                                value: Claim expiry
                                                emphasis: faint
                                              value:
                                                kind: mono
                                                value: 30 Jun 2026, 16:54
                              - component: bb_theme:zone
                                props:
                                  inset: none
                                  gap: sm
                                  columns: 1
                                slots:
                                  heading: Downloads
                                  content:
                                    - component: bb_theme:link-group
                                      props:
                                        label: Logs
                                        links:
                                          - url: /_workspace/1/ticket/1/run/3/log
                                            title: Run log
                                            kind: doc
        - name: run-canonical (finished)
          group: Screens
          section: tickets
          docs: Canonical run page for a finished run (sample id 1, done). Same chrome as run-canonical. No Cancel run. Footprint shows stored measurements, including zeros where stored. Downloads are links only.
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
                            title: 'Run #1'
                          slots:
                            breadcrumb:
                              - component: bb_theme:breadcrumb
                                props:
                                  items:
                                    - label: keytec
                                      url: /_workspace/1
                                    - label: BB-142
                                      url: /_workspace/1/ticket/1
                                    - label: 'Run #1'
                            tabs:
                              - component: bb_theme:tabs
                                props:
                                  label: Run sections
                                  items:
                                    - label: Overview
                                      url: /?path=/story/designbook-sections-my-work-scenes--run-canonical-finished
                                      active: true
                      main:
                        - entity: bb_run.bb_run
                          view_mode: full
                          select: $[id='1']
                      inspector:
                        - component: bb_theme:inspector
                          props:
                            surface: true
                          slots:
                            rows:
                              - component: bb_theme:zone
                                props:
                                  inset: none
                                  gap: sm
                                  columns: 1
                                slots:
                                  heading: Status
                                  content:
                                    - component: bb_theme:list
                                      props:
                                        layout: plain
                                        items:
                                          - cells:
                                              label:
                                                kind: text
                                                value: State
                                                emphasis: faint
                                              value:
                                                kind: badge
                                                label: done
                                                tone: idle
                                                icon: check
                                                dot: true
                              - component: bb_theme:zone
                                props:
                                  inset: none
                                  gap: sm
                                  columns: 1
                                slots:
                                  heading: Attribution
                                  content:
                                    - component: bb_theme:list
                                      props:
                                        layout: plain
                                        items:
                                          - cells:
                                              label:
                                                kind: text
                                                value: Ticket
                                                emphasis: faint
                                              value:
                                                kind: link
                                                value: BB-142
                                                url: /_workspace/1/ticket/1
                                          - cells:
                                              label:
                                                kind: text
                                                value: Conductor
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: cw-framework
                                          - cells:
                                              label:
                                                kind: text
                                                value: Agent
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: claude
                                          - cells:
                                              label:
                                                kind: text
                                                value: Harness
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: claude-code
                                          - cells:
                                              label:
                                                kind: text
                                                value: Model
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: opus
                                          - cells:
                                              label:
                                                kind: text
                                                value: Model version
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: claude-opus-4-5-20251101
                              - component: bb_theme:zone
                                props:
                                  inset: none
                                  gap: sm
                                  columns: 1
                                slots:
                                  heading: Timing
                                  content:
                                    - component: bb_theme:list
                                      props:
                                        layout: plain
                                        items:
                                          - cells:
                                              label:
                                                kind: text
                                                value: Started
                                                emphasis: faint
                                              value:
                                                kind: mono
                                                value: 2 Jun 2026, 09:00
                                          - cells:
                                              label:
                                                kind: text
                                                value: Heartbeat
                                                emphasis: faint
                                              value:
                                                kind: mono
                                                value: 2 Jun 2026, 09:22
                              - component: bb_theme:zone
                                props:
                                  inset: none
                                  gap: sm
                                  columns: 1
                                slots:
                                  heading: Footprint
                                  content:
                                    - component: bb_theme:list
                                      props:
                                        layout: plain
                                        items:
                                          - cells:
                                              label:
                                                kind: text
                                                value: Tokens
                                                emphasis: faint
                                              value:
                                                kind: mono
                                                value: '184320'
                                          - cells:
                                              label:
                                                kind: text
                                                value: Duration
                                                emphasis: faint
                                              value:
                                                kind: mono
                                                value: 4210s
                                          - cells:
                                              label:
                                                kind: text
                                                value: Agent turns
                                                emphasis: faint
                                              value:
                                                kind: mono
                                                value: '37'
                                          - cells:
                                              label:
                                                kind: text
                                                value: Tool calls
                                                emphasis: faint
                                              value:
                                                kind: mono
                                                value: '214'
                                          - cells:
                                              label:
                                                kind: text
                                                value: User prompts
                                                emphasis: faint
                                              value:
                                                kind: mono
                                                value: '3'
                                          - cells:
                                              label:
                                                kind: text
                                                value: Prompt words
                                                emphasis: faint
                                              value:
                                                kind: mono
                                                value: '96'
                              - component: bb_theme:zone
                                props:
                                  inset: none
                                  gap: sm
                                  columns: 1
                                slots:
                                  heading: Downloads
                                  content:
                                    - component: bb_theme:link-group
                                      props:
                                        label: Logs
                                        links:
                                          - url: /_workspace/1/ticket/1/run/1/log
                                            title: Run log
                                            kind: doc
        - name: run-canonical (failed)
          group: Screens
          section: tickets
          docs: |-
            Canonical run page for a failed run (sample id 2, BB-142, failed in working). Same chrome
            as run-canonical. Status says it the way the app's run inspector does: the failed badge in
            the critical tone, the reason in words (the first line of the error log), and Retry,
            Re-dispatch and Log beside it. Run 2 records no harness or model, so Attribution omits
            those rows, as the app omits empty provenance. The body is `bb_run` `full`: the latest
            ticket summary and the run's newest activity.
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
                            title: 'Run #2'
                          slots:
                            breadcrumb:
                              - component: bb_theme:breadcrumb
                                props:
                                  items:
                                    - label: keytec
                                      url: /_workspace/1
                                    - label: BB-142
                                      url: /_workspace/1/ticket/1
                                    - label: 'Run #2'
                            tabs:
                              - component: bb_theme:tabs
                                props:
                                  label: Run sections
                                  items:
                                    - label: Overview
                                      url: /?path=/story/designbook-sections-my-work-scenes--run-canonical-failed
                                      active: true
                      main:
                        - entity: bb_run.bb_run
                          view_mode: full
                          select: $[id='2']
                      inspector:
                        - component: bb_theme:inspector
                          props:
                            surface: true
                          slots:
                            rows:
                              - component: bb_theme:zone
                                props:
                                  inset: none
                                  gap: sm
                                  columns: 1
                                slots:
                                  heading: Status
                                  content:
                                    - component: bb_theme:list
                                      props:
                                        layout: plain
                                        items:
                                          - cells:
                                              label:
                                                kind: text
                                                value: State
                                                emphasis: faint
                                              value:
                                                kind: badge
                                                label: failed
                                                tone: critical
                                                icon: alert-triangle
                                                dot: true
                                          - cells:
                                              label:
                                                kind: text
                                                value: Reason
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: 'Dispatch failed: the branch workspace already held an open tab from a previous run and could not be reused.'
                                    - component: bb_theme:zone
                                      props:
                                        inset: none
                                        gap: sm
                                        direction: row
                                      slots:
                                        content:
                                          - component: bb_theme:button
                                            props:
                                              variant: primary
                                              label: Retry
                                              type: button
                                          - component: bb_theme:button
                                            props:
                                              variant: neutral
                                              label: Re-dispatch
                                              type: button
                                          - component: bb_theme:button
                                            props:
                                              variant: ghost
                                              label: Log
                                              type: button
                              - component: bb_theme:zone
                                props:
                                  inset: none
                                  gap: sm
                                  columns: 1
                                slots:
                                  heading: Attribution
                                  content:
                                    - component: bb_theme:list
                                      props:
                                        layout: plain
                                        items:
                                          - cells:
                                              label:
                                                kind: text
                                                value: Ticket
                                                emphasis: faint
                                              value:
                                                kind: link
                                                value: BB-142
                                                url: /_workspace/1/ticket/1
                                          - cells:
                                              label:
                                                kind: text
                                                value: Conductor
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: cw-framework
                                          - cells:
                                              label:
                                                kind: text
                                                value: Agent
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: claude
                              - component: bb_theme:zone
                                props:
                                  inset: none
                                  gap: sm
                                  columns: 1
                                slots:
                                  heading: Timing
                                  content:
                                    - component: bb_theme:list
                                      props:
                                        layout: plain
                                        items:
                                          - cells:
                                              label:
                                                kind: text
                                                value: Started
                                                emphasis: faint
                                              value:
                                                kind: mono
                                                value: 18 Jun 2026, 11:05
                                          - cells:
                                              label:
                                                kind: text
                                                value: Heartbeat
                                                emphasis: faint
                                              value:
                                                kind: mono
                                                value: 18 Jun 2026, 11:41
                              - component: bb_theme:zone
                                props:
                                  inset: none
                                  gap: sm
                                  columns: 1
                                slots:
                                  heading: Footprint
                                  content:
                                    - component: bb_theme:list
                                      props:
                                        layout: plain
                                        items:
                                          - cells:
                                              label:
                                                kind: text
                                                value: Tokens
                                                emphasis: faint
                                              value:
                                                kind: mono
                                                value: '61440'
                                          - cells:
                                              label:
                                                kind: text
                                                value: Duration
                                                emphasis: faint
                                              value:
                                                kind: mono
                                                value: 2160s
                                          - cells:
                                              label:
                                                kind: text
                                                value: Agent turns
                                                emphasis: faint
                                              value:
                                                kind: mono
                                                value: '14'
                                          - cells:
                                              label:
                                                kind: text
                                                value: Tool calls
                                                emphasis: faint
                                              value:
                                                kind: mono
                                                value: '73'
                                          - cells:
                                              label:
                                                kind: text
                                                value: User prompts
                                                emphasis: faint
                                              value:
                                                kind: mono
                                                value: '1'
                                          - cells:
                                              label:
                                                kind: text
                                                value: Prompt words
                                                emphasis: faint
                                              value:
                                                kind: mono
                                                value: '22'
                              - component: bb_theme:zone
                                props:
                                  inset: none
                                  gap: sm
                                  columns: 1
                                slots:
                                  heading: Downloads
                                  content:
                                    - component: bb_theme:link-group
                                      props:
                                        label: Logs
                                        links:
                                          - url: /_workspace/1/ticket/1/run/2/log
                                            title: Run log
                                            kind: doc
        - name: run-canonical (missing content)
          group: Screens
          section: tickets
          docs: Canonical run page whose `full` mapping yields empty summary and empty activity (sample id 8, claimed, on BB-118, which has no summary yet). Missing footprint and timing values are omitted, not shown as zero. No Cancel run because the run is not running.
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
                            title: 'Run #8'
                          slots:
                            breadcrumb:
                              - component: bb_theme:breadcrumb
                                props:
                                  items:
                                    - label: keytec
                                      url: /_workspace/1
                                    - label: BB-118
                                      url: /_workspace/1/ticket/4
                                    - label: 'Run #8'
                            tabs:
                              - component: bb_theme:tabs
                                props:
                                  label: Run sections
                                  items:
                                    - label: Overview
                                      url: /?path=/story/designbook-sections-my-work-scenes--run-canonical-missing-content
                                      active: true
                      main:
                        - entity: bb_run.bb_run
                          view_mode: full
                          select: $[id='8']
                      inspector:
                        - component: bb_theme:inspector
                          props:
                            surface: true
                          slots:
                            rows:
                              - component: bb_theme:zone
                                props:
                                  inset: none
                                  gap: sm
                                  columns: 1
                                slots:
                                  heading: Status
                                  content:
                                    - component: bb_theme:list
                                      props:
                                        layout: plain
                                        items:
                                          - cells:
                                              label:
                                                kind: text
                                                value: State
                                                emphasis: faint
                                              value:
                                                kind: badge
                                                label: claimed
                                                tone: wait
                                                icon: lock
                                                dot: true
                              - component: bb_theme:zone
                                props:
                                  inset: none
                                  gap: sm
                                  columns: 1
                                slots:
                                  heading: Attribution
                                  content:
                                    - component: bb_theme:list
                                      props:
                                        layout: plain
                                        items:
                                          - cells:
                                              label:
                                                kind: text
                                                value: Ticket
                                                emphasis: faint
                                              value:
                                                kind: link
                                                value: BB-118
                                                url: /_workspace/1/ticket/4
                                          - cells:
                                              label:
                                                kind: text
                                                value: Conductor
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: cw-framework
                                          - cells:
                                              label:
                                                kind: text
                                                value: Agent
                                                emphasis: faint
                                              value:
                                                kind: text
                                                value: claude
                              - component: bb_theme:zone
                                props:
                                  inset: none
                                  gap: sm
                                  columns: 1
                                slots:
                                  heading: Timing
                                  content:
                                    - component: bb_theme:list
                                      props:
                                        layout: plain
                                        items:
                                          - cells:
                                              label:
                                                kind: text
                                                value: Heartbeat
                                                emphasis: faint
                                              value:
                                                kind: mono
                                                value: '2026-07-02T09:14:00+00:00'
                                          - cells:
                                              label:
                                                kind: text
                                                value: Claim expiry
                                                emphasis: faint
                                              value:
                                                kind: mono
                                                value: '2036-07-02T09:44:00+00:00'
        - name: comment-canonical
          group: Screens
          section: tickets
          docs: Canonical comment page inside the workspace shell. The scene owns the canvas, the page_header and the inspector. `bb_comment.bb_comment` `full` emits only the event. Ticket and previous/next sit in the inspector. Breadcrumb is Workspace → Ticket → current Comment. Overlay is empty.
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
                            title: Open summary comment
                          slots:
                            breadcrumb:
                              - component: bb_theme:breadcrumb
                                props:
                                  items:
                                    - label: keytec
                                      url: /_workspace/1
                                    - label: BB-142
                                      url: /_workspace/1/ticket/1
                                    - label: Comment
                            tabs:
                              - component: bb_theme:tabs
                                props:
                                  label: Comment sections
                                  items:
                                    - label: Overview
                                      url: /?path=/story/designbook-sections-my-work-scenes--comment-canonical
                                      active: true
                      main:
                        - entity: bb_comment.bb_comment
                          view_mode: full
                          select: $[id='2']
                      inspector:
                        - component: bb_theme:inspector
                          props:
                            surface: true
                          slots:
                            rows:
                              - component: bb_theme:zone
                                props:
                                  inset: none
                                  gap: sm
                                  columns: 1
                                slots:
                                  heading: Ticket
                                  content:
                                    - component: bb_theme:badge
                                      props:
                                        label: working
                                        tone: running
                                        dot: true
                                    - component: bb_theme:link-group
                                      props:
                                        label: Ticket
                                        links:
                                          - url: /_workspace/1/ticket/1
                                            title: BB-142
                                            target: _self
                              - component: bb_theme:zone
                                props:
                                  inset: none
                                  gap: sm
                                  columns: 1
                                slots:
                                  heading: Comments
                                  content:
                                    - component: bb_theme:link-group
                                      props:
                                        label: On this ticket
                                        links:
                                          - url: /comment/1
                                            title: 'Previous: spec'
                                            target: _self
                                          - url: /comment/3
                                            title: 'Next: comment'
                                            target: _self
        - name: comment-canonical (first)
          group: Screens
          section: tickets
          docs: Canonical comment page inside the workspace shell. The scene owns the canvas, the page_header and the inspector. `bb_comment.bb_comment` `full` emits only the event. Ticket and previous/next sit in the inspector. Breadcrumb is Workspace → Ticket → current Comment. Overlay is empty.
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
                            title: Open spec comment
                          slots:
                            breadcrumb:
                              - component: bb_theme:breadcrumb
                                props:
                                  items:
                                    - label: keytec
                                      url: /_workspace/1
                                    - label: BB-142
                                      url: /_workspace/1/ticket/1
                                    - label: Comment
                            tabs:
                              - component: bb_theme:tabs
                                props:
                                  label: Comment sections
                                  items:
                                    - label: Overview
                                      url: /?path=/story/designbook-sections-my-work-scenes--comment-canonical-first
                                      active: true
                      main:
                        - entity: bb_comment.bb_comment
                          view_mode: full
                          select: $[id='1']
                      inspector:
                        - component: bb_theme:inspector
                          props:
                            surface: true
                          slots:
                            rows:
                              - component: bb_theme:zone
                                props:
                                  inset: none
                                  gap: sm
                                  columns: 1
                                slots:
                                  heading: Ticket
                                  content:
                                    - component: bb_theme:badge
                                      props:
                                        label: working
                                        tone: running
                                        dot: true
                                    - component: bb_theme:link-group
                                      props:
                                        label: Ticket
                                        links:
                                          - url: /_workspace/1/ticket/1
                                            title: BB-142
                                            target: _self
                              - component: bb_theme:zone
                                props:
                                  inset: none
                                  gap: sm
                                  columns: 1
                                slots:
                                  heading: Comments
                                  content:
                                    - component: bb_theme:link-group
                                      props:
                                        label: On this ticket
                                        links:
                                          - url: /comment/2
                                            title: 'Next: summary'
                                            target: _self
        - name: comment-canonical (last)
          group: Screens
          section: tickets
          docs: Canonical comment page inside the workspace shell. The scene owns the canvas, the page_header and the inspector. `bb_comment.bb_comment` `full` emits only the event. Ticket and previous/next sit in the inspector. Breadcrumb is Workspace → Ticket → current Comment. Overlay is empty.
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
                            title: Open handoff-v3 comment
                          slots:
                            breadcrumb:
                              - component: bb_theme:breadcrumb
                                props:
                                  items:
                                    - label: keytec
                                      url: /_workspace/1
                                    - label: BB-142
                                      url: /_workspace/1/ticket/1
                                    - label: Comment
                            tabs:
                              - component: bb_theme:tabs
                                props:
                                  label: Comment sections
                                  items:
                                    - label: Overview
                                      url: /?path=/story/designbook-sections-my-work-scenes--comment-canonical-last
                                      active: true
                      main:
                        - entity: bb_comment.bb_comment
                          view_mode: full
                          select: $[id='8']
                      inspector:
                        - component: bb_theme:inspector
                          props:
                            surface: true
                          slots:
                            rows:
                              - component: bb_theme:zone
                                props:
                                  inset: none
                                  gap: sm
                                  columns: 1
                                slots:
                                  heading: Ticket
                                  content:
                                    - component: bb_theme:badge
                                      props:
                                        label: working
                                        tone: running
                                        dot: true
                                    - component: bb_theme:link-group
                                      props:
                                        label: Ticket
                                        links:
                                          - url: /_workspace/1/ticket/1
                                            title: BB-142
                                            target: _self
                              - component: bb_theme:zone
                                props:
                                  inset: none
                                  gap: sm
                                  columns: 1
                                slots:
                                  heading: Comments
                                  content:
                                    - component: bb_theme:link-group
                                      props:
                                        label: On this ticket
                                        links:
                                          - url: /comment/3
                                            title: 'Previous: comment'
                                            target: _self
        - name: comment-canonical (long)
          group: Screens
          section: tickets
          docs: Canonical comment page inside the workspace shell. The scene owns the canvas, the page_header and the inspector. `bb_comment.bb_comment` `full` emits only the event. Ticket and previous/next sit in the inspector. Breadcrumb is Workspace → Ticket → current Comment. Overlay is empty.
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
                            title: Open spec comment
                          slots:
                            breadcrumb:
                              - component: bb_theme:breadcrumb
                                props:
                                  items:
                                    - label: keytec
                                      url: /_workspace/1
                                    - label: NWS-80
                                      url: /_workspace/1/ticket/9
                                    - label: Comment
                            tabs:
                              - component: bb_theme:tabs
                                props:
                                  label: Comment sections
                                  items:
                                    - label: Overview
                                      url: /?path=/story/designbook-sections-my-work-scenes--comment-canonical-long
                                      active: true
                      main:
                        - entity: bb_comment.bb_comment
                          view_mode: full
                          select: $[id='9']
                      inspector:
                        - component: bb_theme:inspector
                          props:
                            surface: true
                          slots:
                            rows:
                              - component: bb_theme:zone
                                props:
                                  inset: none
                                  gap: sm
                                  columns: 1
                                slots:
                                  heading: Ticket
                                  content:
                                    - component: bb_theme:badge
                                      props:
                                        label: working
                                        tone: running
                                        dot: true
                                    - component: bb_theme:link-group
                                      props:
                                        label: Ticket
                                        links:
                                          - url: /_workspace/1/ticket/9
                                            title: NWS-80
                                            target: _self
                              - component: bb_theme:zone
                                props:
                                  inset: none
                                  gap: sm
                                  columns: 1
                                slots:
                                  heading: Comments
                                  content:
                                    - component: bb_theme:link-group
                                      props:
                                        label: On this ticket
                                        links:
                                          - url: /comment/7
                                            title: 'Previous: review'
                                            target: _self
        - name: comment-canonical (single)
          group: Screens
          section: tickets
          docs: Canonical comment page inside the workspace shell. The scene owns the canvas, the page_header and the inspector. `bb_comment.bb_comment` `full` emits only the event. Ticket and previous/next sit in the inspector. Breadcrumb is Workspace → Ticket → current Comment. Overlay is empty.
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
                            title: Open comment comment
                          slots:
                            breadcrumb:
                              - component: bb_theme:breadcrumb
                                props:
                                  items:
                                    - label: keytec
                                      url: /_workspace/1
                                    - label: BB-118
                                      url: /_workspace/1/ticket/4
                                    - label: Comment
                            tabs:
                              - component: bb_theme:tabs
                                props:
                                  label: Comment sections
                                  items:
                                    - label: Overview
                                      url: /?path=/story/designbook-sections-my-work-scenes--comment-canonical-single
                                      active: true
                      main:
                        - entity: bb_comment.bb_comment
                          view_mode: full
                          select: $[id='10']
                      inspector:
                        - component: bb_theme:inspector
                          props:
                            surface: true
                          slots:
                            rows:
                              - component: bb_theme:zone
                                props:
                                  inset: none
                                  gap: sm
                                  columns: 1
                                slots:
                                  heading: Ticket
                                  content:
                                    - component: bb_theme:badge
                                      props:
                                        label: plan
                                        tone: lease
                                        dot: true
                                    - component: bb_theme:link-group
                                      props:
                                        label: Ticket
                                        links:
                                          - url: /_workspace/1/ticket/4
                                            title: BB-118
                                            target: _self
        - name: stats
          group: Screens
          section: tickets
          docs: |-
            MY WORK > STATS (BB-481). The web mirror of the figures the `bakers ui` dashboard opens on: the signed-in user's own numbers, read server-side and rendered as markup.
            Every figure keeps the shape its `display` kind declares, and each kind is one component — `stat-windows` for three trailing totals, `stat-comparison` for the daily series, `stat-ratio` for a derived quotient, `stat-breakdown` for a per-axis split. Four strict schemas rather than one lax one, because an invalid SDC prop is dropped silently and a figure that arrives without its data must fail visibly instead of rendering an empty box.
            The ratio's values are NOT computed here. The server divides and formats them, em-dash included, so the terminal and the browser cannot drift; this scene only shows what it was handed — which is why the 24-hour quotient reads as a dash while its two factors are plainly visible.
            The figures render in configured weight order, and nothing on this screen needs JavaScript: the series uses proportional SVG bars built in the template, the breakdown composes the table component, and a reader with no scripts sees every number.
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
                            title: My work
                            description: Your own figures, as the terminal dashboard shows them
                          slots:
                            tabs:
                              component: bb_theme:tabs
                              props:
                                label: My work sections
                                items:
                                  - label: Tickets
                                    url: /?path=/story/designbook-sections-my-work-scenes--ticket-list
                                    active: false
                                  - label: My time
                                    url: /?path=/story/designbook-sections-my-work-scenes--my-time
                                    active: false
                                  - label: Insights
                                    url: /?path=/story/designbook-sections-my-work-scenes--stats
                                    active: true
                      main:
                        - component: bb_theme:zone
                          props:
                            gap: lg
                            inset: none
                            direction: column
                            columns: 2
                          slots:
                            content:
                              - component: bb_theme:stat-windows
                                props:
                                  label: My closed tickets
                                  source: bb_ticket.closed_date
                                  windows:
                                    - label: Last 24 hours
                                      value: '3'
                                    - label: Last 7 days
                                      value: '18'
                                    - label: Last 30 days
                                      value: '64'
                              - component: bb_theme:stat-windows
                                props:
                                  label: My runs
                                  source: bb_run.created
                                  windows:
                                    - label: Last 24 hours
                                      value: '4'
                                    - label: Last 7 days
                                      value: '25'
                                    - label: Last 30 days
                                      value: '116'
                              - component: bb_theme:stat-ratio
                                props:
                                  label: Closed per run
                                  source: bakers/statistics/user_closed_per_run
                                  numerator_label: My closed tickets
                                  denominator_label: My runs
                                  quotients:
                                    - label: Last 24 hours
                                      value: —
                                    - label: Last 7 days
                                      value: '0.72'
                                    - label: Last 30 days
                                      value: '0.55'
                              - component: bb_theme:stat-breakdown
                                props:
                                  label: Closed tickets per project
                                  source: bb_ticket.project_id
                                  empty: No tickets were closed in any project in the last 30 days.
                                  columns:
                                    - key: day
                                      label: 24h
                                    - key: week
                                      label: 7d
                                    - key: month
                                      label: 30d
                                  entries:
                                    - label: bakers.build
                                      counts:
                                        day: 2
                                        week: 11
                                        month: 41
                                    - label: Keytec Base
                                      counts:
                                        day: 1
                                        week: 5
                                        month: 17
                                    - label: — unattributed
                                      counts:
                                        day: 0
                                        week: 2
                                        month: 6
                              - component: bb_theme:stat-breakdown
                                props:
                                  label: Runs per project
                                  source: bb_run.ticket_id.entity.project_id
                                  empty: No runs were started in any project in the last 30 days.
                                  columns:
                                    - key: day
                                      label: 24h
                                    - key: week
                                      label: 7d
                                    - key: month
                                      label: 30d
                                  entries:
                                    - label: bakers.build
                                      counts:
                                        day: 3
                                        week: 17
                                        month: 74
                                    - label: Keytec Base
                                      counts:
                                        day: 1
                                        week: 8
                                        month: 42
    hash: cf77ac258ace3bc90ee6f3fe122b5dc6bc54c769cb2d4faae5086beb3baa29b9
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
            title: Conductor tickets
            description: 'Computed, internal: the project''s tickets a conductor currently holds. The listing row shows it as a conductor badge.'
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
        purpose: 'One persisted ticket event per row: `created` when a ticket is created, `status_changed` per state change (with the step''s summary comment, and with the run it closed and that run''s conductor when an agent did the work), `claimed` only for the first run outside qualification, and `run_ended` when a run ends failed, expired or cancelled without moving the ticket. Writes come only from the bb_activity kinds, called where the change happens. Each row is this bundle''s `full` view mode (`bb_theme:event` with a structured lead); there is no second activity view mode.'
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
            title: Conductor
            required: false
            multiple: false
            reference: bb_conductor
            description: The conductor of the referenced run.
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
            title: Conductor label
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
            description: 'Design-only: the run harness, conductor label and duration that are set, in that order.'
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
        title: bakers.build conductor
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
            description: The claimable ticket states this conductor picks up.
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
            description: Whether the conductor may be assigned and claim work; separate from online/offline status.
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
            title: Conductor name
            description: The config-file stem `--conductor <name>` selects.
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
            description: The load the conductor reported on its last poll. The listing row shows it as a run badge.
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
            description: The conductor's open tickets, counted for the page in one query. The board row shows it as a ticket badge ("5 open tickets") and renders nothing for none.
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
            description: 'Design-only. Not a Drupal field: the bb_conductor_utilization formatter fills the meter to current / max parallel runs, 0 to 100, and omits it when the capacity is unknown. Present so the meter component has a prop.'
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
        purpose: 'Host capacity for concurrent runs, owned by one user account. Capacity (max_parallel / current_load) belongs to the machine, not to each per-project conductor; a conductor links its machine. host_key is the machine-context stem, not the composed conductor registration key. Machines are not in the workspace read scope: the owner sees them under the account Machines listing, and the full view is the machine page /user/{user}/machine/{bb_machine}.'
        view_modes:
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
          host_key:
            type: string
            title: Host key
            description: Machine-context machine_id stem, unique per machine.
            required: true
            multiple: false
          max_parallel:
            type: integer
            title: Max parallel
            description: Concurrent runs this machine accepts; default 5.
            required: false
            multiple: false
          current_load:
            type: integer
            title: Current load
            description: Runs currently claimed on this machine; default 0.
            required: false
            multiple: false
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
            title: Conductor
            description: Assigning a conductor is what starts a run.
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
            description: 'Why this ticket is standing still: frozen, blocked, no conductor, or failing. Empty for a moving or closed ticket.'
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
            description: 'Computed, internal: the listing row''s accent rail, attention in the review phase, running while a conductor holds the ticket, otherwise none.'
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
            title: Conductor label
            description: 'Design-only. Not a Drupal field: bb_ticket_conductor_cell prints the conductor''s label as a mono lease badge. Present so the badge has a prop.'
            required: false
            multiple: false
            computed: true
            readonly: true
          conductor_mine:
            type: boolean
            title: Conductor is the reader's
            description: 'Design-only. Not a Drupal field: bb_ticket_conductor_cell marks the badge when the conductor belongs to the reader. Present so the badge has a prop.'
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
            description: 'Design-only: the id of the view.ticket_comments record the full display embeds (summary band and handoffs), which is this ticket''s id.'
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
      bb_run:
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
            title: Conductor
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
            description: The run's owning account — comes from the conductor, never the session.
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
            description: First of the six per-run footprint fields (BB-132), written by the run-owning conductor at close. Not the ticket's `time_spent`.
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
            title: Conductor label
            description: 'Design-only. Not a Drupal field: bb_ticket_conductor_cell prints the conductor''s label as a mono lease badge. Present so the badge has a prop.'
            required: false
            multiple: false
            computed: true
            readonly: true
          conductor_mine:
            type: boolean
            title: Conductor is the reader's
            description: 'Design-only. Not a Drupal field: bb_ticket_conductor_cell marks the badge when the conductor belongs to the reader. Present so the badge has a prop.'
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
            description: 'Label/value list items: agent, conductor, worktree.'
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
        purpose: An addon definition at one version (name@version), registered by the conductors that run it. Entity access is admin-only; workspace leads see the addons in the workspace Settings › Addons tab, one row per name at its newest version with all its versions and the conductors of the current workspace that run each version. The definition is immutable once registered and may carry an inline SVG icon. Read-only on every screen.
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
            title: Conductors
            description: Conductors that registered (run) this addon version.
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
            title: Conductors
            description: 'Design-only. Not a Drupal field: the bb_addon_conductors formatter renders `conductors` as one dotted badge per conductor and version ("<conductor> <version>", running when online, offline otherwise), or "No conductor in this workspace". The value lists the badges as text; its `_formatted` companion carries the rendered badges.'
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
        purpose: 'The role vocabulary of the OG groups — what a Settings screen assigns a person on a workspace or a team. Contrib Organic Groups'' own config entity. AS-IS, MEASURED IN config/sync AT BB-462: NINE objects, not ten — bb_project carries no role at all any more (D7 deregisters it as an OG group entirely). Five for bb_workspace (non-member, member, contributor, lead, guest) and four for bb_team (non-member, member, lead, owner). `app` is GONE (D9: a conductor''s OAuth identity is bound to its owning user, so it sees exactly what that user''s own rank sees — no separate machine rank exists to list here). `owner` is NEW (D3): governs the team itself, who may join it and its own settings. The key is the Drupal config-name PREFIX, so this is one entry per config entity TYPE; the instances live in sample data. Three facts a screen must not get wrong. First, `permissions` is NOT an empty list on every role: bb_workspace-lead and -contributor carry real permission strings (create/edit/delete rights), bb_workspace-guest carries read-only, and bb_team-owner carries `manage members`/`update group`. It IS empty on exactly four: the three non-member roles and bb_team-bb_team-member — the implicit member rank is deliberately emptied everywhere (D1: OG ranks are additive and cannot be narrowed, so any right left on an implicit rank is inherited by every membership including guests). Second, `is_admin` is FALSE on all nine. Third, "a workspace admin sees every project of their workspace" (D4) is a VISIBILITY rule computed from the rank id, never an OG admin flag or a project-level role — there is no project-level role left to read at all. TARGET: product roles are OG ranks only; team ownership is the one new rank this ticket adds.'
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
        purpose: Lists every registered addon once, at its newest version, with the conductors of the routed workspace that run any of its versions.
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
        title: Conductors
        purpose: |-
          Two listings of bb_conductor. The user-area rail item (user_list) is the
          conductors assigned to the account in the URL, any workspace. The project
          tab (project_list) is that project's conductors, any owner. Both walk
          project_id then group_id because bb_conductor carries no workspace field
          of its own. Both joins are INNER: a conductor whose project or group is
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
            path: /_workspace/%bb_workspace/project/%bb_project/conductors
          user_list:
            plugin: page
            path: /user/%user/conductors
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
            description: bb_conductor records the View lists; Drupal renders each row as the conductor in its `list_item` view mode, on the Board in `list_item_board` and on a machine page in `list_item_machine`.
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
        title: Conductor tickets
        purpose: |-
          Tickets occupying one conductor. The occupancy source supplies explicit
          numeric ticket ids; this view never lists by ticket conductor_id and has
          no page route.
        base_table: bb_ticket
        columns:
          - identifier
          - title
        displays:
          default:
            plugin: default
          occupancy:
            plugin: embed
        view_modes:
          default:
            builder: list-binding
        fields:
          rows:
            type: view_rows
            title: Rows
            description: bb_ticket records the View lists; Drupal renders each row as the ticket in its `list_item_compact` view mode.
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
          account in the URL, any workspace.
        base_table: bb_machine
        items_per_page: 50
        columns:
          - name
          - max_parallel
          - current_load
          - owner_user_id
          - last_run
        displays:
          default:
            plugin: default
          user_list:
            plugin: page
            path: /user/%user/machines
        view_modes:
          default:
            builder: list-binding
        fields:
          rows:
            type: view_rows
            title: Rows
            description: bb_machine records the View lists; Drupal renders each row as the machine in its `list_item` view mode.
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
        purpose: A ticket's published comments. The ticket full display embeds the newest summary (latest_summary) and the other comments (handoffs); the run full display embeds the newest summary of the run's ticket (run_latest_summary). Each row is the comment in its `teaser` view mode.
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
      activities:
        title: Activities
        purpose: 'Activity of one subject. Only the run_latest display is modelled: a run''s newest activity, as the activity in its `full` view mode, embedded by the run full display. The conductor, group, machine, project and team displays are out of scope.'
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
data_dir: /var/www/html/web/themes/custom/bb_theme/designbook
```

## Context
### task:write-scene (task, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook/scenes/tasks/write-scene.md)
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

### task:validate (task, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook/design/tasks/validate.md)
```
---
title: "Validate"
trigger:
  steps: [validate]
params:
  type: object
  required: [story_url]
  properties:
    story_url:
      type: string
      resolve: story_url
      from: scene_id
result:
  type: object
  required: [build, checks]
  properties:
    build:
      $ref: ../schemas.yml#/StorybookBuild
    checks:
      $ref: ../schemas.yml#/StorybookChecks
---

# Validate Story

Produce successful final build and browser evidence for `story_url` after all
declared artifact writes. The live story reflects those writes and satisfies the
appearance, interaction, responsive and preservation criteria fixed during intake.

Completion: the final build succeeds, every declared browser check passes, and
recorded observations establish the intake criteria on the current rendered story.

```

### ctx:cli-surface (rule, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook/workflow/rules/cli-surface.md)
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

### ctx:variant-transport (rule, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook/design/rules/variant-transport.md)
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

### ctx:typed-component-boundary (rule, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook/design/rules/typed-component-boundary.md)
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

### ctx:story-image-node-renderer (rule, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook/design/rules/story-image-node-renderer.md)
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

### ctx:shell-scene-constraints (rule, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook/design/rules/shell-scene-constraints.md)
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

### ctx:screen-scene-constraints (rule, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook/design/rules/screen-scene-constraints.md)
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

### ctx:scenes-constraints (rule, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook/design/rules/scenes-constraints.md)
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

### ctx:referenced-content-view-mode (rule, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook/design/rules/referenced-content-view-mode.md)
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

### ctx:presenter-composition (rule, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook/design/rules/presenter-composition.md)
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

### ctx:markup-derivation (rule, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook/design/rules/markup-derivation.md)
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

### ctx:local-image-assets (rule, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook/design/rules/local-image-assets.md)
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

### ctx:icon-sprite (rule, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook/design/rules/icon-sprite.md)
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

### ctx:entity-reference-rendering (rule, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook/design/rules/entity-reference-rendering.md)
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

### ctx:component-contract-index (rule, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook/design/rules/component-contract-index.md)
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

### ctx:token-backed-utilities (rule, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook-css-tailwind/rules/token-backed-utilities.md)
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

### ctx:scenes-constraints-2 (rule, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook-css-tailwind/rules/scenes-constraints.md)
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

### ctx:font-availability (rule, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook-css-tailwind/rules/font-availability.md)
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

### ctx:component-styling (rule, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook-css-tailwind/rules/component-styling.md)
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

### ctx:component-source (rule, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook-css-tailwind/rules/component-source.md)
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

### ctx:navigation (rule, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/shell/rules/navigation.md)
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

### ctx:scenes-constraints-3 (rule, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/scenes/rules/scenes-constraints.md)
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

### ctx:slot-rendering (rule, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/components/rules/slot-rendering.md)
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

### ctx:layout-constraints (rule, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/components/rules/layout-constraints.md)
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

### ctx:js-behavior (rule, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/components/rules/js-behavior.md)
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

### ctx:static-assets (blueprint, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook/design/blueprints/static-assets.md)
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

### ctx:section (blueprint, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/components/blueprints/section.md)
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

### ctx:pager (blueprint, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/components/blueprints/pager.md)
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

### ctx:page (blueprint, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/components/blueprints/page.md)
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

### ctx:navigation-2 (blueprint, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/components/blueprints/navigation.md)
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

### ctx:logo (blueprint, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/components/blueprints/logo.md)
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

### ctx:link (blueprint, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/components/blueprints/link.md)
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

### ctx:js-behavior-2 (blueprint, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/components/blueprints/js-behavior.md)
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

### ctx:icon (blueprint, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/components/blueprints/icon.md)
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

### ctx:header (blueprint, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/components/blueprints/header.md)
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

### ctx:grid (blueprint, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/components/blueprints/grid.md)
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

### ctx:form (blueprint, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/components/blueprints/form.md)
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

### ctx:footer (blueprint, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/components/blueprints/footer.md)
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

### ctx:container (blueprint, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/components/blueprints/container.md)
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

### ctx:button (blueprint, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/components/blueprints/button.md)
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

### ctx:playwright-validate (rule, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook/design/rules/playwright-validate.md)
```
---
name: designbook:design:playwright-validate
trigger:
  steps: [validate]
---

# Playwright Validate (Execution)

Hard constraints for verifying that a Storybook story renders. Applies to every `validate` step.

## Prerequisites

Use the concrete `story_url`, viewport, selectors and observations fixed by intake. For components written in this run, intake declares a Storybook build/restart and index refresh before dependent verification. Their results confirm known IDs; they cannot select new stories or expand scope. A missing prerequisite blocks the saved run.

## Render check

Use the Playwright CLI session skeleton documented in [`cli-playwright.md`](../../resources/cli-playwright.md#validate-story-render) (open → goto → resize → wait → eval → close), then read:

- `#storybook-root` `textContent` and element children. `innerText` of a closed `<details>` omits CSS-shown descendants; `textContent` and child elements still count.
- Overlay wrappers `.sb-errordisplay` and `#preview-loader-error`. A wrapper whose computed `display` is other than `none` is a visible render error. `#error-message` lives inside that wrapper and stays `display: block` even when the wrapper is hidden.
- Font load state: for each text descendant of `#storybook-root`, take the first name in computed `font-family`. When that name is a non-generic family, `document.fonts.check('1em "<name>"')` is true. Generic first names (`serif`, `sans-serif`, `system-ui`, …) are the resolved stack for that node.

## Pass criteria

The stage only completes when ALL are true:

- `#storybook-root` has element children, or its `textContent` is non-empty.
- Overlay wrappers `.sb-errordisplay` and `#preview-loader-error` have computed `display: none`.
- The Storybook log for the current session has no unresolved compilation errors referencing the scene or its components.
- Every non-generic first `font-family` name on a text descendant of `#storybook-root` passes `document.fonts.check`.
- Every component the scene renders that has an `interactive[]` entry with a `behavior` is functional: run the `steps` of its first non-rest state against the rendered iframe and confirm the trigger's `aria` attribute flips, or the `target` changes visibility. A trigger that does nothing when exercised is a major issue — static markup with no behavior passes the render checks above but is not done.

## Failure protocol

Record the failed check and concrete cause in the execution
[problems sidecar](../../resources/workflow-execution.md) beside the plan, leave
the task pending, and continue with the next unfinished task. Retry only within
the saved task's declared checks and prerequisites before logging. Additional
artifact targets or requirements need a new intake and definition. Completion
of a single validate task still requires the declared semantic and interaction
observations as well as a nonempty, error-free render — a logged failure is not
a pass.

```

### ctx:sdc-components (rule, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/components/rules/sdc-components.md)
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

## Steps

### Step: write-scene
Context: [ctx:cli-surface, ctx:variant-transport, ctx:typed-component-boundary, ctx:story-image-node-renderer, ctx:shell-scene-constraints, ctx:screen-scene-constraints, ctx:scenes-constraints, ctx:referenced-content-view-mode, ctx:presenter-composition, ctx:markup-derivation, ctx:local-image-assets, ctx:icon-sprite, ctx:entity-reference-rendering, ctx:component-contract-index, ctx:token-backed-utilities, ctx:scenes-constraints-2, ctx:font-availability, ctx:component-styling, ctx:component-source, ctx:navigation, ctx:scenes-constraints-3, ctx:slot-rendering, ctx:layout-constraints, ctx:js-behavior, ctx:static-assets, ctx:section, ctx:pager, ctx:page, ctx:navigation-2, ctx:logo, ctx:link, ctx:js-behavior-2, ctx:icon, ctx:header, ctx:grid, ctx:form, ctx:footer, ctx:container, ctx:button]

- [x] write-scene — ticket-detail-intervention-layout

  Instruction: task:write-scene

  #### Params
  ```yaml
  scene_path: sections/tickets/tickets.section.scenes.yml
  components_dir: /var/www/html/web/themes/custom/bb_theme/components
  scene_name: ticket-detail (intervention layout)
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
                    title: BB-142 · Add designbook entity view-mode for bb_ticket
                    description: bakers.build Platform · Plan/Work/Review · assigned to Christian Wiedemann · created by Christian Wiedemann · 1 month ago · cw · framework · frozen 2 minutes ago
                  slots:
                    subline:
                      - component: bb_theme:text
                        props:
                          text: 'bakers.build Platform · Plan/Work/Review · assigned to Christian Wiedemann · created by Christian Wiedemann · 1 month ago · '
                          as: span
                          size: meta
                          tone: faint
                      - component: bb_theme:badge
                        props:
                          label: cw · framework
                          tone: lease
                          mono: true
                          icon: lock
                      - component: bb_theme:text
                        props:
                          text: ' · frozen 2 minutes ago'
                          as: span
                          size: meta
                          tone: faint
                - component: bb_theme:summary-band
                  slots:
                    flow:
                      - component: bb_theme:badge
                        props:
                          label: frozen
                          tone: wait
                          dot: true
                          suffix: 2 minutes ago
                      - component: bb_theme:state-flow
                        props:
                          states:
                            - backlog
                            - qualification
                            - plan
                            - working
                            - review
                            - done
                          current: working
                          label: Workflow
                    summary:
                      entity: view.ticket_comments
                      view_mode: latest_summary
                      record: 0
                    links:
                      - component: bb_theme:link-group
                        props:
                          label: Origin
                          links:
                            - url: https://gitlab.example.com/bakers/bakers/-/issues/142
                              title: https://gitlab.example.com/bakers/bakers/-/issues/142
                              kind: doc
                      - component: bb_theme:link-group
                        props:
                          label: Code
                          links:
                            - url: https://gitlab.example.com/bakers/bakers/-/merge_requests/88
                              title: MR !88 — designbook entity view-mode
                              kind: mr
                            - url: https://gitlab.example.com/bakers/bakers/-/tree/bakers/bb-142-designbook-entity-view-mode
                              title: bakers/bb-142-designbook-entity-view-mode
                              kind: branch
                      - component: bb_theme:link-group
                        props:
                          label: Test results
                          links:
                            - url: https://gitlab.example.com/bakers/bakers/-/pipelines/48213
                              title: 'Pipeline #48213 (passed)'
                              kind: ci
                            - url: https://gitlab.example.com/bakers/bakers/-/jobs/48213/artifacts/file/playwright-report/index.html
                              title: Playwright BDD report — 48 scenarios
                              kind: report
                              passed: 46
                              failed: 2
                              duration: 3m 41s
                      - component: bb_theme:link-group
                        props:
                          label: Try it yourself
                          links:
                            - url: https://bb-142.ddev.site/bakers/ticket
                              title: Tickets screen on the bb-142 worktree
                              kind: ddev
                      - component: bb_theme:link-group
                        props:
                          label: More
                          links:
                            - url: https://bakers.example.com/docs/designbook
                              title: Designbook docs
                              kind: doc
              main:
                - component: bb_theme:zone
                  props:
                    inset: none
                    gap: sm
                    columns: 1
                  slots:
                    heading: About
                    content:
                      component: bb_theme:rich-text
                      props:
                        body: '<p>We need a <strong>full</strong> view-mode render for <code>bb_ticket</code> so designers can preview ticket detail layouts without hitting live Drupal data. The render has to stay faithful to what Drupal produces, so it is built from the same mapping the site uses rather than from a hand-written fixture.</p><p>Scope includes the state-flow bar, the comment timeline, and reference chips for labels, parent and blockers. Each of those reads a different entity, so the sample data has to cover every reference the full view mode reaches, not only the ticket itself.</p><ul><li>Render the state-flow bar from the workflow states</li><li>Group the comment timeline by type</li><li>Link every related ticket by identifier</li></ul><p>Out of scope: editing from the preview, and any run-history change. Both are tracked separately and must not be pulled in here, because the preview is read-only by design.</p>'
                        clamp: true
                - component: bb_theme:zone
                  props:
                    inset: none
                    gap: sm
                    columns: 1
                  slots:
                    heading: Run history
                    content:
                      component: bb_theme:list
                      props:
                        layout: lines
                        items:
                          - accent: idle
                            url: /_workspace/1/ticket/1/run/1
                            cells:
                              state:
                                kind: badge
                                label: done
                                tone: idle
                                icon: check
                                dot: true
                                url: /_workspace/1/ticket/1/run/1
                              from_label:
                                kind: text
                                value: from
                                emphasis: faint
                              from:
                                kind: mono
                                value: plan
                              conductor:
                                kind: badge
                                label: srv01-bakers
                                tone: neutral
                                icon: conductor
                                mono: true
                              started_label:
                                kind: text
                                value: started
                                emphasis: faint
                              started:
                                kind: mono
                                value: 2026-06-02 09:00
                              took_label:
                                kind: text
                                value: took
                                emphasis: faint
                              took:
                                kind: mono
                                value: 4210s
                          - accent: attention
                            url: /_workspace/1/ticket/1/run/2
                            cells:
                              state:
                                kind: badge
                                label: failed
                                tone: attention
                                icon: alert-triangle
                                dot: true
                                url: /_workspace/1/ticket/1/run/2
                              from_label:
                                kind: text
                                value: from
                                emphasis: faint
                              from:
                                kind: mono
                                value: working
                              conductor:
                                kind: badge
                                label: srv01-bakers
                                tone: neutral
                                icon: conductor
                                mono: true
                              started_label:
                                kind: text
                                value: started
                                emphasis: faint
                              started:
                                kind: mono
                                value: 2026-06-18 11:05
                              took_label:
                                kind: text
                                value: took
                                emphasis: faint
                              took:
                                kind: mono
                                value: 2160s
                          - accent: running
                            url: /_workspace/1/ticket/1/run/3
                            cells:
                              state:
                                kind: badge
                                label: running
                                tone: running
                                icon: run
                                dot: true
                                url: /_workspace/1/ticket/1/run/3
                              from_label:
                                kind: text
                                value: from
                                emphasis: faint
                              from:
                                kind: mono
                                value: working
                              conductor:
                                kind: badge
                                label: srv01-bakers
                                tone: neutral
                                icon: conductor
                                mono: true
                              started_label:
                                kind: text
                                value: started
                                emphasis: faint
                              started:
                                kind: mono
                                value: 2026-06-30 15:50
                          - accent: wait
                            url: /_workspace/1/ticket/1/run/4
                            cells:
                              state:
                                kind: badge
                                label: claimed
                                tone: wait
                                icon: lock
                                dot: true
                                url: /_workspace/1/ticket/1/run/4
                              from_label:
                                kind: text
                                value: from
                                emphasis: faint
                              from:
                                kind: mono
                                value: working
                              conductor:
                                kind: badge
                                label: srv01-bakers
                                tone: neutral
                                icon: conductor
                                mono: true
                              started_label:
                                kind: text
                                value: started
                                emphasis: faint
                              started:
                                kind: mono
                          - accent: idle
                            url: /_workspace/1/ticket/1/run/5
                            cells:
                              state:
                                kind: badge
                                label: expired
                                tone: stale
                                icon: clock
                                dot: true
                                url: /_workspace/1/ticket/1/run/5
                              from_label:
                                kind: text
                                value: from
                                emphasis: faint
                              from:
                                kind: mono
                                value: review
                              conductor:
                                kind: badge
                                label: srv01-bakers
                                tone: neutral
                                icon: conductor
                                mono: true
                              started_label:
                                kind: text
                                value: started
                                emphasis: faint
                              started:
                                kind: mono
                              took_label:
                                kind: text
                                value: took
                                emphasis: faint
                              took:
                                kind: mono
                                value: 1800s
                    actions:
                      component: bb_theme:badge
                      props:
                        label: 5 runs · last expired
                        tone: stale
                        icon: run
                - component: bb_theme:collapsible
                  props:
                    open: false
                  slots:
                    label: 2 handoffs — spec, comment
                    content:
                      - component: bb_theme:event
                        props:
                          author_name: bakers.build Agent
                          author_initials: GA
                          author_color: running
                          role: agent
                          timestamp: '2026-06-02T09:00:00+00:00'
                          body: '<p>Proposed spec: the <code>full</code> view mode renders a state-flow bar (backlog → todo → spec → coding → review → done), a metadata rail (project, priority, assignee, labels), and a comment timeline grouped by type.</p><p>Reference chips for <em>parent</em> and <em>blocked by</em> link to sibling tickets by identifier.</p>'
                          tag: spec
                      - component: bb_theme:event
                        props:
                          author_name: Christian Wiedemann
                          author_initials: CW
                          author_color: unassigned
                          role: human
                          timestamp: '2026-06-28T16:00:00+00:00'
                          body: <p>Looks good so far — can we also verify the blocked-by chips render correctly when a ticket has more than one blocker?</p>
              inspector:
                - component: bb_theme:inspector
                  slots:
                    rows:
                      - component: bb_theme:zone
                        props:
                          inset: none
                          gap: sm
                          columns: 1
                        slots:
                          heading: Properties
                          content:
                            component: bb_theme:form
                            slots:
                              lines:
                                - component: bb_theme:list
                                  props:
                                    layout: plain
                                    items:
                                      - cells:
                                          label:
                                            kind: text
                                            value: Stall
                                            emphasis: faint
                                          value:
                                            kind: badge
                                            label: frozen
                                            tone: wait
                                            dot: true
                                            suffix: 2 minutes ago
                                      - cells:
                                          label:
                                            kind: text
                                            value: Assignee
                                            emphasis: faint
                                          value:
                                            kind: picker
                                            label: Assignee
                                            picker_id: meta-assignee
                                            multiple: false
                                            clearable: true
                                            clear_label: Unassigned
                                            open: false
                                            value_labels:
                                              - Christian Wiedemann
                                            options:
                                              - value: '1'
                                                label: Christian Wiedemann
                                                selected: true
                                              - value: '2'
                                                label: Sven Gruber
                                                selected: false
                                              - value: '3'
                                                label: Marieke van Dijk
                                                selected: false
                                      - cells:
                                          label:
                                            kind: text
                                            value: Reviewers
                                            emphasis: faint
                                          value:
                                            kind: picker
                                            label: Reviewers
                                            icon: user
                                            picker_id: meta-reviewers
                                            multiple: true
                                            searchable: true
                                            selected_chips: true
                                            clearable: true
                                            clear_label: No reviewers
                                            open: false
                                            value_labels:
                                              - Ada Lovelace
                                              - Alan Mathison Turing
                                            selected:
                                              - value: '4'
                                                label: Ada Lovelace
                                              - value: '5'
                                                label: Alan Mathison Turing
                                            options:
                                              - value: '4'
                                                label: Ada Lovelace
                                                selected: true
                                              - value: '5'
                                                label: Alan Mathison Turing
                                                selected: true
                                              - value: '1'
                                                label: Christian Wiedemann
                                                selected: false
                                      - cells:
                                          label:
                                            kind: text
                                            value: Conductor
                                            emphasis: faint
                                          value:
                                            kind: picker
                                            label: Conductor
                                            picker_id: meta-conductor
                                            multiple: false
                                            clearable: true
                                            clear_label: No conductor
                                            open: false
                                            value_labels:
                                              - cw-framework
                                            options:
                                              - value: '1'
                                                label: cw-framework
                                                selected: true
                                              - value: '2'
                                                label: mvd-thinkpad
                                                selected: false
                                      - cells:
                                          label:
                                            kind: text
                                            value: Priority
                                            emphasis: faint
                                          value:
                                            kind: picker
                                            label: Priority
                                            picker_id: meta-priority
                                            multiple: false
                                            clearable: true
                                            clear_label: No priority
                                            open: false
                                            value_labels:
                                              - P2
                                            options:
                                              - value: '1'
                                                label: P1
                                                description: High
                                                selected: false
                                              - value: '2'
                                                label: P2
                                                description: Medium
                                                selected: true
                                              - value: '3'
                                                label: P3
                                                description: Low
                                                selected: false
                                      - cells:
                                          label:
                                            kind: text
                                            value: Labels
                                            emphasis: faint
                                          value:
                                            kind: picker
                                            label: Labels
                                            picker_id: meta-labels
                                            multiple: true
                                            clearable: true
                                            clear_label: No labels
                                            creatable: true
                                            create_label: label
                                            open: false
                                            value_labels:
                                              - backend
                                              - ui
                                            options:
                                              - value: '1'
                                                label: backend
                                                selected: true
                                              - value: '2'
                                                label: ui
                                                selected: true
                                              - value: '3'
                                                label: bug
                                                selected: false
                                      - cells:
                                          label:
                                            kind: text
                                            value: Created by
                                            emphasis: faint
                                          value:
                                            kind: text
                                            value: Christian Wiedemann · 1 month ago
                                      - cells:
                                          label:
                                            kind: text
                                            value: Runs
                                            emphasis: faint
                                          value:
                                            kind: badge
                                            label: 5 runs · last expired
                                            tone: stale
                                            icon: run
                              actions:
                                - component: bb_theme:button
                                  props:
                                    variant: primary
                                    type: submit
                                    label: Save
                      - component: bb_theme:collapsible
                        props:
                          open: true
                        slots:
                          label:
                            - component: bb_theme:text
                              props:
                                text: Effort
                                as: span
                                size: meta
                                tone: faint
                          content:
                            - component: bb_theme:list
                              props:
                                layout: plain
                                items:
                                  - cells:
                                      label:
                                        kind: text
                                        value: Estimate
                                        emphasis: faint
                                      value:
                                        kind: text
                                        value: 4h
                                  - cells:
                                      label:
                                        kind: text
                                        value: Spent
                                        emphasis: faint
                                      value:
                                        kind: text
                                        value: 3h
                      - component: bb_theme:collapsible
                        props:
                          open: false
                        slots:
                          label:
                            - component: bb_theme:text
                              props:
                                text: Code · develop
                                as: span
                                size: meta
                                tone: faint
                          content:
                            - component: bb_theme:list
                              props:
                                layout: plain
                                items:
                                  - cells:
                                      label:
                                        kind: text
                                        value: Branch
                                        emphasis: faint
                                      value:
                                        kind: mono
                                        value: bakers/bb-142-designbook-entity-view-mode
                                  - cells:
                                      label:
                                        kind: text
                                        value: Base branch
                                        emphasis: faint
                                      value:
                                        kind: mono
                                        value: develop
                                  - cells:
                                      label:
                                        kind: text
                                        value: Environments
                                        emphasis: faint
                                      value:
                                        kind: text
                                        value: develop
                                  - cells:
                                      label:
                                        kind: text
                                        value: Env vars
                                        emphasis: faint
                                      key:
                                        kind: mono
                                        value: BB_TARGET
                                      value:
                                        kind: masked
                                        revealed: false
                                      origin:
                                        kind: badge
                                        label: own
                                        tone: neutral
                      - component: bb_theme:collapsible
                        props:
                          open: false
                        slots:
                          label:
                            - component: bb_theme:text
                              props:
                                text: Relations · 5
                                as: span
                                size: meta
                                tone: faint
                          content:
                            - component: bb_theme:list
                              props:
                                layout: plain
                                items:
                                  - cells:
                                      label:
                                        kind: text
                                        value: Parent
                                        emphasis: faint
                                      value:
                                        kind: badge
                                        label: BB-100
                                        tone: neutral
                                        mono: true
                                        url: /_workspace/1/ticket/2
                                  - cells:
                                      label:
                                        kind: text
                                        value: Sub-tickets
                                        emphasis: faint
                                      value:
                                        kind: badge
                                        label: BB-145
                                        tone: neutral
                                        mono: true
                                        url: /_workspace/1/ticket/7
                                      value_2:
                                        kind: badge
                                        label: BB-146
                                        tone: neutral
                                        mono: true
                                        url: /_workspace/1/ticket/8
                                  - cells:
                                      label:
                                        kind: text
                                        value: ''
                                        emphasis: faint
                                      value:
                                        kind: link
                                        value: Show in list →
                                        url: /?path=/story/designbook-sections-my-work-scenes--ticket-list
                                  - cells:
                                      label:
                                        kind: text
                                        value: Blocked by
                                        emphasis: faint
                                      value:
                                        kind: badge
                                        label: BB-110
                                        tone: neutral
                                        mono: true
                                        url: /_workspace/1/ticket/3
                                      value_2:
                                        kind: badge
                                        label: BB-105
                                        tone: neutral
                                        mono: true
                                        url: /_workspace/1/ticket/5
                                  - cells:
                                      label:
                                        kind: text
                                        value: Origin
                                        emphasis: faint
                                      value:
                                        kind: text
                                        value: https://gitlab.example.com/bakers/bakers/-/issues/142
                    footer:
                      - component: bb_theme:button
                        props:
                          variant: neutral
                          label: Unfreeze ticket
                          type: button
                      - component: bb_theme:button
                        props:
                          variant: danger
                          label: Cancel ticket
                          type: button
                      - component: bb_theme:text
                        props:
                          text: More settings
                          size: meta
                          href: /_workspace/1/ticket/1/edit
                  props:
                    surface: true
  components:
    - id: bb_theme:badge
    - id: bb_theme:button
    - id: bb_theme:canvas
    - id: bb_theme:collapsible
    - id: bb_theme:event
    - id: bb_theme:form
    - id: bb_theme:inspector
    - id: bb_theme:link-group
    - id: bb_theme:list
    - id: bb_theme:page_header
    - id: bb_theme:rich-text
    - id: bb_theme:state-flow
    - id: bb_theme:summary-band
    - id: bb_theme:text
    - id: bb_theme:zone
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
      path: /var/www/html/web/themes/custom/bb_theme/designbook/sections/tickets/tickets.section.scenes.yml
      glob: /var/www/html/web/themes/custom/bb_theme/designbook/**/*.scenes.yml
  ```

  #### Results
  <!-- done -->

### Step: validate
Context: [ctx:cli-surface, ctx:variant-transport, ctx:typed-component-boundary, ctx:playwright-validate, ctx:component-contract-index, ctx:sdc-components]

- [x] validate — designbook-sections-my-work-scenes--ticket-detail-intervention-layout

  Instruction: task:validate

  #### Params
  ```yaml
  story_url: http://localhost:6006/?path=/story/designbook-sections-my-work-scenes--ticket-detail-intervention-layout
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
    checks:
      required: true
      schema:
        $ref: '#/definitions/StorybookChecks'
      submission: data
      validators: []
  ```

  #### Results
  <!-- done -->

