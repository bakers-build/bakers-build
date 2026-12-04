# Plan: sample-data
<!-- digest: c4b916c15f0f112c4b2d1d83c2ffcdb111a18ffb70b73cc20b455848a7df25a1 -->

## Schemas
```yaml
definitions:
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
```

## Context
### task:create-sample-data (task, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook/skills/sample-data/tasks/create-sample-data.md)
```
---
title: 'Create Sample Data: {{ bundle.entity_type }}.{{ bundle.bundle }}'
trigger:
  steps:
    - create-sample-data
domain:
  - sample-data
params:
  type: object
  required:
    - section_id
    - bundle
    - data_model
    - components_dir
    - records
  properties:
    section_id:
      type: string
      description: Section identifier — becomes the __designbook.section tag value on every generated record
    bundle:
      $ref: ../schemas.yml#/BundleRef
    sample_data_bundles:
      type: array
      description: >-
        The entity_type+bundle pairs to generate, supplied by intake (rendered entities + their reference
        targets). The fixed inventory from which intake declares concrete tasks.
      items:
        $ref: ../schemas.yml#/BundleRef
    entities:
      type: array
      default: []
    data_model:
      path: $DESIGNBOOK_DATA/data-model.yml
      workflow: /debo-data-model
      type: object
    components_dir:
      path: $DESIGNBOOK_DIRS_COMPONENTS
      type: string
      description: Available components — required for canvas bundle generation (rule canvas.md)
    records:
      type: array
      description: Ordered records to write or update. Length is the count; each entry names id, summary and values.
      items:
        $ref: ../schemas.yml#/PlannedSampleRecord
result:
  type: object
  required:
    - sample-data
  properties:
    sample-data:
      path: $DESIGNBOOK_DATA/data/{{ bundle.entity_type }}.{{ bundle.bundle }}.yml
      $ref: ../schemas.yml#/SampleDataBundle
      validators:
        - data
---

# Sample Data

## Result: sample-data

Produce the complete sample pool for the selected bundle. The written pool contains the declared `records` in order. Apply only the record/field changes fixed by intake; retain unrelated records and fields, stable IDs, order and existing section tags. Add the requested section tag without discarding other tags.

Reuse a sufficient pool without scheduling a write. When more samples are necessary, preserve existing records and append only the declared shortfall with unused IDs. A selected record update preserves its identity. Preserve other bundles and all unrelated model/display configuration.

Completion: every sample selector and required field recorded by intake resolves, with the preserved data unchanged. Bundles outside the selected scope remain untouched; an excluded bundle never replaces its existing pool with an empty result.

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

### ctx:match-reference-entity (rule, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook/skills/sample-data/rules/match-reference-entity.md)
```
---
trigger:
  domain: sample-data
---

# Generate Sample Data From the Published Reference Record

When a component/entity story is compared with a captured record, its sample
must carry that record's observed field values. Otherwise the comparison measures
content drift as well as appearance drift.

Use the record identity, rendered values and assets from the bound published
revision. Apply the [reference intake](../../../design/rules/reference-prerequisite.md)
when the identity or required observations are missing. Source record inspection
and rendered-DOM capture belong to that separate reference preparation.

Convert the captured values into the project's sample-data shape for the selected
`{ entity_type, bundle }`, retaining fields that its mapping renders. Resolve
embedded/inline images into the project's inline-image sample shape using the
captured asset and metadata. Preserve observed empty values; an empty title does
not invalidate the selected record.

Where stored values and rendered observations differ because of formatting or
display transforms, match the rendered observations in the bound revision.
Completion: the sample's identity, visible values and image metadata match that
revision; later source changes require a new reference revision.

## Checks

| ID | Severity | What to verify | Where |
|---|---|---|---|
| MATCH-REF-01 | error | Sample values match the bound revision's rendered observations for the selected record | sample-data record |
| MATCH-REF-02 | warning | Observed empty identifying fields are preserved for the selected record | sample-data record |
| MATCH-REF-03 | warning | Embedded/inline images use the project's inline-image sample shape and captured metadata | sample-data record |

```

### ctx:component-tree (rule, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook/skills/sample-data/rules/component-tree.md)
```
---
trigger:
  domain: sample-data
---

# Rule: Component-Tree Sample Fields

A data-model field of type `component_tree` carries its bundle's composition. The field type alone selects this contract; the field name, entity type and view-mode builder play no part. A bundle declares at most one such field.

Every planned record carries that field under its machine name as a `ComponentNode[]`; an empty array is valid. At every depth of the tree:

- each array member is a component node (`component`, optional `props`, optional `slots`); entity, scene and image nodes belong to scenes;
- each slot value is a text string or a `ComponentNode[]`;
- each `component` id is a planned component write or a frozen baseline contract, and each prop exists on that contract.

`plan build` validates every record, including records no scene selects, and `plan tree` shows each record's tree under its entity.

## Checks

| ID | Severity | What to verify | Where |
|---|---|---|---|
| CT-01 | error | Each planned record carries the bundle's single `component_tree` field as a `ComponentNode[]` | records.values |
| CT-02 | error | Every `component` id in the tree is a planned write or a frozen baseline contract, and every prop exists on that contract | records.values |
| CT-03 | error | Every slot value is a string or a `ComponentNode[]`, and every array member at any depth is a component node | records.values |

```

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

### ctx:link (rule, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/sample-data/rules/link.md)
````
---
trigger:
  steps: [create-sample-data]
filter:
  backend: drupal
---

# Sample Rule: link

Applies when a when `field_type` matching is active for `link`.

## Output Structure

Generate structured link data. Do not generate HTML anchor strings; entity mappings and
components need machine-readable labels and URLs to choose the reference-visible treatment.

```yaml
field_cta:
  title: "Learn More"
  url: "https://example.com/page"
```

Multi-value link fields are arrays of the same object shape:

```yaml
field_links:
  - title: "Learn More"
    url: "https://example.com/page"
```

````

### ctx:image (rule, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/sample-data/rules/image.md)
````
---
trigger:
  domain: sample-data
filter:
  backend: drupal
---

# Sample Rule: image

Applies to a field of type `image`.

## Output Structure

Generate an object with `alt` (required) and optionally `src`. **Do NOT generate `<img>` HTML tags** — image rendering is handled by the image style system at display time.

```yaml
field_hero_image:
  alt: "Aerial view of modern glass office building"
```

If the user has placed custom images in the project, reference them via `src`:

```yaml
field_hero_image:
  alt: "Company headquarters"
  src: "/images/headquarters.jpg"
```

When no `src` is provided, the image provider (configured in `designbook.config.yml`) generates placeholder images automatically at render time.

## Field hint

| Key    | Default | Description                                                                          |
|--------|---------|--------------------------------------------------------------------------------------|
| `hint` | —       | The field's `hint` in the data model: context for the image subject (e.g. `"hero"`, `"product thumbnail"`, `"avatar"`). Used to generate descriptive alt text. |

## Rules

- Output an object with `alt` key — never an `<img>` tag or HTML string.
- Alt text must be descriptive and derived from the `hint` or field name context.
- Each record in the same bundle should have **different, varied alt text** to show content variety.
- Never use `public://` paths, invented filenames, or placeholder service URLs in `data.yml` image fields.
- The `src` field is optional — omit it to let the image provider generate placeholders.

````

### ctx:formatted-text (rule, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook-drupal/sample-data/rules/formatted-text.md)
````
---
trigger:
  steps: [create-sample-data]
filter:
  backend: drupal
---

# Sample Rule: formatted-text

Applies when `field_type` matching is active for `formatted_text` / `text_with_summary` / `text_long`.

## Output Structure

Generate simple markup:

```yaml
body: "<p>First paragraph content.</p><p>Second paragraph with <strong>emphasis</strong>.</p>"
```



````

### ctx:sample-records (blueprint, source: /var/www/html/web/themes/custom/bb_theme/node_modules/.pnpm/storybook-addon-designbook@0.20.0_playwright@1.61.1_react-dom@19.2.7_react@19.2.7__reac_04ca008d7fed009bba9f7ec81082ffef/node_modules/storybook-addon-designbook/dist/skills/designbook/skills/sample-data/blueprints/sample-records.md)
```
---
type: blueprint
name: sample-records
trigger:
  steps: [create-sample-data]
---

# Sample Records

For a new pool, use these starting counts when intake has no more specific needs: six for a non-full listing/teaser/card mode, three for full layout-builder/canvas, and one for other full modes or config entities. Intake fixes the actual records and counts from the scene's selectors; a sufficient existing pool takes precedence.

Choose field values from the model's explicit sample template and settings, then the matching field-type guidance, then realistic scalar text. For reference serialization, follow the [sample format](../resources/format.md).

When a field bound to a slot displays differently from its raw value in the design (a formatted number, date, price or relative time), write the raw `<field>` value and its display string as a [formatted companion](../resources/format.md#formatted-companions).

```

## Steps

### Step: create-sample-data
Context: [ctx:cli-surface, ctx:match-reference-entity, ctx:component-tree, ctx:story-image-node-renderer, ctx:local-image-assets, ctx:entity-reference-rendering, ctx:link, ctx:image, ctx:formatted-text, ctx:sample-records]

- [x] create-sample-data — bakers-214-bb_ticket.bb_ticket

  Instruction: task:create-sample-data

  #### Params
  ```yaml
  section_id: tickets
  bundle:
    entity_type: bb_ticket
    bundle: bb_ticket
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
        view.environments: Drupal has no environments View, and no list of environments exists yet. The bb_project environments field is hidden on the project full display; only its referenced names show on the project properties detail card (BbEntityDetailCardForm). Ship tickets show their environments as chips in the ticket inspector. The view.environments mapping is ahead of the backend and has no Drupal counterpart.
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
            - identifier
            - owner
            - run_summary
            - stall_reason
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
  components_dir: /var/www/html/web/themes/custom/bb_theme/components
  records:
    - id: '1'
      summary: 'ticket BB-142: removed fields dropped, view pointers set'
      values:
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
      summary: 'ticket BB-100: removed fields dropped, view pointers set'
      values: {}
    - id: '3'
      summary: 'ticket BB-110: removed fields dropped, view pointers set'
      values: {}
    - id: '4'
      summary: 'ticket BB-118: removed fields dropped, view pointers set'
      values:
        ticket_comments: '4'
    - id: '5'
      summary: 'ticket BB-105: removed fields dropped, view pointers set'
      values: {}
    - id: '6'
      summary: 'ticket BB-90: removed fields dropped, view pointers set'
      values: {}
    - id: '7'
      summary: 'ticket BB-145: removed fields dropped, view pointers set'
      values: {}
    - id: '8'
      summary: 'ticket BB-146: removed fields dropped, view pointers set'
      values: {}
    - id: '9'
      summary: 'ticket NWS-80: removed fields dropped, view pointers set'
      values:
        runs:
          - '4'
        ticket_runs: '9'
        ticket_comments: '9'
    - id: '10'
      summary: 'ticket NWS-81: removed fields dropped, view pointers set'
      values: {}
    - id: '11'
      summary: 'ticket NWS-82: removed fields dropped, view pointers set'
      values: {}
  ```

  #### Contract
  ```yaml
  outputs:
    sample-data:
      required: true
      schema:
        $ref: '#/definitions/SampleDataBundle'
      submission: data
      validators:
        - data
      path: /var/www/html/web/themes/custom/bb_theme/designbook/data/bb_ticket.bb_ticket.yml
      glob: /var/www/html/web/themes/custom/bb_theme/designbook/data/*.*.yml
  ```

  #### Results
  <!-- done -->

- [x] create-sample-data — bakers-214-bb_run.bb_run

  Instruction: task:create-sample-data

  #### Params
  ```yaml
  section_id: tickets
  bundle:
    entity_type: bb_run
    bundle: bb_run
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
        view.environments: Drupal has no environments View, and no list of environments exists yet. The bb_project environments field is hidden on the project full display; only its referenced names show on the project properties detail card (BbEntityDetailCardForm). Ship tickets show their environments as chips in the ticket inspector. The view.environments mapping is ahead of the backend and has no Drupal counterpart.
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
            - identifier
            - owner
            - run_summary
            - stall_reason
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
  components_dir: /var/www/html/web/themes/custom/bb_theme/components
  records:
    - id: '1'
      summary: 'run 1 (done): removed fields dropped, view pointers set'
      values:
        activities: '1'
        ticket_comments: '1'
    - id: '2'
      summary: 'run 2 (failed): removed fields dropped, view pointers set'
      values:
        activities: '2'
        ticket_comments: '1'
    - id: '3'
      summary: 'run 3 (running): removed fields dropped, view pointers set'
      values:
        activities: '3'
        ticket_comments: '1'
    - id: '4'
      summary: 'run 4 (done): removed fields dropped, view pointers set'
      values:
        activities: '4'
        ticket_comments: '9'
    - id: '5'
      summary: 'run 5 (claimed): removed fields dropped, view pointers set'
      values:
        activities: '5'
        ticket_comments: '1'
    - id: '6'
      summary: 'run 6 (expired): removed fields dropped, view pointers set'
      values:
        activities: '6'
        ticket_comments: '1'
    - id: '7'
      summary: 'run 7 (cancelled): removed fields dropped, view pointers set'
      values:
        activities: '7'
        ticket_comments: '1'
  ```

  #### Contract
  ```yaml
  outputs:
    sample-data:
      required: true
      schema:
        $ref: '#/definitions/SampleDataBundle'
      submission: data
      validators:
        - data
      path: /var/www/html/web/themes/custom/bb_theme/designbook/data/bb_run.bb_run.yml
      glob: /var/www/html/web/themes/custom/bb_theme/designbook/data/*.*.yml
  ```

  #### Results
  <!-- done -->

- [x] create-sample-data — bakers-214-view.ticket_runs

  Instruction: task:create-sample-data

  #### Params
  ```yaml
  section_id: tickets
  bundle:
    entity_type: view
    bundle: ticket_runs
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
        view.environments: Drupal has no environments View, and no list of environments exists yet. The bb_project environments field is hidden on the project full display; only its referenced names show on the project properties detail card (BbEntityDetailCardForm). Ship tickets show their environments as chips in the ticket inspector. The view.environments mapping is ahead of the backend and has no Drupal counterpart.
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
            - identifier
            - owner
            - run_summary
            - stall_reason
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
  components_dir: /var/www/html/web/themes/custom/bb_theme/components
  records:
    - id: '1'
      summary: ticket 1's runs, newest first
      values:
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
    - id: '9'
      summary: ticket 9's runs, newest first
      values:
        rows:
          - type: entity
            entity_type: bb_run
            bundle: bb_run
            view_mode: teaser
            record: 3
  ```

  #### Contract
  ```yaml
  outputs:
    sample-data:
      required: true
      schema:
        $ref: '#/definitions/SampleDataBundle'
      submission: data
      validators:
        - data
      path: /var/www/html/web/themes/custom/bb_theme/designbook/data/view.ticket_runs.yml
      glob: /var/www/html/web/themes/custom/bb_theme/designbook/data/*.*.yml
  ```

  #### Results
  <!-- done -->

- [x] create-sample-data — bakers-214-view.ticket_comments

  Instruction: task:create-sample-data

  #### Params
  ```yaml
  section_id: tickets
  bundle:
    entity_type: view
    bundle: ticket_comments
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
        view.environments: Drupal has no environments View, and no list of environments exists yet. The bb_project environments field is hidden on the project full display; only its referenced names show on the project properties detail card (BbEntityDetailCardForm). Ship tickets show their environments as chips in the ticket inspector. The view.environments mapping is ahead of the backend and has no Drupal counterpart.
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
            - identifier
            - owner
            - run_summary
            - stall_reason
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
  components_dir: /var/www/html/web/themes/custom/bb_theme/components
  records:
    - id: '1'
      summary: ticket 1's comments, handoffs and latest summary
      values:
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
    - id: '9'
      summary: ticket 9's comments, handoffs and latest summary
      values:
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
    - id: '4'
      summary: ticket 4's comments, handoffs and latest summary
      values:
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
  ```

  #### Contract
  ```yaml
  outputs:
    sample-data:
      required: true
      schema:
        $ref: '#/definitions/SampleDataBundle'
      submission: data
      validators:
        - data
      path: /var/www/html/web/themes/custom/bb_theme/designbook/data/view.ticket_comments.yml
      glob: /var/www/html/web/themes/custom/bb_theme/designbook/data/*.*.yml
  ```

  #### Results
  <!-- done -->

- [x] create-sample-data — bakers-214-view.activities

  Instruction: task:create-sample-data

  #### Params
  ```yaml
  section_id: tickets
  bundle:
    entity_type: view
    bundle: activities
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
        view.environments: Drupal has no environments View, and no list of environments exists yet. The bb_project environments field is hidden on the project full display; only its referenced names show on the project properties detail card (BbEntityDetailCardForm). Ship tickets show their environments as chips in the ticket inspector. The view.environments mapping is ahead of the backend and has no Drupal counterpart.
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
            - identifier
            - owner
            - run_summary
            - stall_reason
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
  components_dir: /var/www/html/web/themes/custom/bb_theme/components
  records:
    - id: '1'
      summary: run 1's newest activity
      values:
        rows:
          - type: entity
            entity_type: bb_activity
            bundle: bb_activity
            view_mode: full
            record: 0
        empty: No activity for this run
    - id: '2'
      summary: run 2's newest activity
      values:
        rows:
          - type: entity
            entity_type: bb_activity
            bundle: bb_activity
            view_mode: full
            record: 1
        empty: No activity for this run
    - id: '3'
      summary: run 3's newest activity
      values:
        rows:
          - type: entity
            entity_type: bb_activity
            bundle: bb_activity
            view_mode: full
            record: 3
        empty: No activity for this run
    - id: '4'
      summary: run 4's newest activity
      values:
        rows: []
        empty: No activity for this run
    - id: '5'
      summary: run 5's newest activity
      values:
        rows: []
        empty: No activity for this run
    - id: '6'
      summary: run 6's newest activity
      values:
        rows: []
        empty: No activity for this run
    - id: '7'
      summary: run 7's newest activity
      values:
        rows: []
        empty: No activity for this run
  ```

  #### Contract
  ```yaml
  outputs:
    sample-data:
      required: true
      schema:
        $ref: '#/definitions/SampleDataBundle'
      submission: data
      validators:
        - data
      path: /var/www/html/web/themes/custom/bb_theme/designbook/data/view.activities.yml
      glob: /var/www/html/web/themes/custom/bb_theme/designbook/data/*.*.yml
  ```

  #### Results
  <!-- done -->

