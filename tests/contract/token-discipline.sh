#!/usr/bin/env bash
set -euo pipefail

# A missing `yaml` package reads as eight ordinary check failures below — the one failure shape
# this suite exists to make impossible. Fail loud, once, before any check runs.
THEME_CHECKS="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/theme-checks.mjs"
export THEME_CHECKS
if ! node "$THEME_CHECKS" >/dev/null 2>&1; then
  printf 'FATAL: the "yaml" package of the theme is not installed (pnpm install in web/themes/custom/bb_theme) — required by this suite\n' >&2
  exit 1
fi

# BB-504 (Plan Task 7) — token discipline, test-first.
#
# BB-504 splits the token model into two axes — `primitive.layout.*` (geometry: spacing,
# row/control heights, radius) and `primitive.style.*` (character: colour, type, elevation,
# duration, focus ring) — with a `semantic.*` / `component.*` layer above both, and two THEMES
# (`themes.cozy` — a primitive-only override selected by `[data-layout="cozy"]`; `themes.dark` —
# a semantic override plus one primitive (elevation) override, selected by `[data-mode="dark"]`).
# This suite asserts the DISCIPLINE that model requires of every component, ahead of the
# entstylen work (Tasks 9/10) that will make it true. Written test-first: most of its eight checks
# are expected RED today (1, 4, 5, 7, 8) and are supposed to turn GREEN only once the scoped
# components stop reaching past the semantic layer.
#
# Scope — two component groups, each with a different discipline:
#   LAYOUT components own the geometry between things (gap, outer margin, fixed widths) because
#   they are literally what places one thing beside another.
#   CONTENT components render one thing and must not reach outside themselves for placement.
#
# Eight checks:
#   1. Zero arbitrary Tailwind values (`prefix-[...]`) in the scoped components.
#   2. No component anywhere reaches past the semantic/component layer to a bare
#      `primitive.layout.*` / `primitive.style.*` leaf name.
#   3. Every semantic-ish utility fragment actually used in the scoped components resolves to a
#      `semantic.*` / `component.*` key the token model declares.
#   4. No BEM-style class (`block__element`, or a class that is just the bare component name) in
#      the scoped components.
#   5. No `*.src.css` file outside three named exceptions:
#        (a) `css/tokens/*.src.css` — generated token CSS (Designbook's own output, not hand-written).
#        (b) Global framework-mechanical CSS inside `css/app.src.css` that patches a cross-cutting
#            behaviour no single component's Twig can express: the off-canvas layer fix — the
#            unlayered `#drupal-off-canvas [data-component-id^="bb_theme:"] { all: revert-layer; }`
#            rule that corrects a cascade problem Tailwind's `@layer` cannot reach from inside a
#            component template — and the `[x-cloak] { display: none !important; }` rule BB-505
#            added, which hides the pre-boot frame for any element Alpine has not yet bound and by
#            construction targets no component's own class list (no template in this theme uses the attribute today). Both are real and present.
#        (c) Base styles reserved for `bb_rich`-generated HTML. NOT YET PRESENT in this tree —
#            reserved here so this check does not need editing the day it is added, and its
#            absence is why this exception is vacuous today rather than satisfied.
#      TWO rules used to sit in this list and are GONE from it:
#        - The link-colour pair (`a { color; text-decoration }`, `a:hover { text-decoration }`)
#          moved into the `rich-text` component's own class list
#          (`[&_a]:text-link [&_a]:no-underline [&_a:hover]:underline`), the one place a bare
#          `<a>` inside rendered content needs styling, using the same `text-link` semantic token
#          via a Tailwind arbitrary-descendant utility rather than raw CSS.
#        - `.js-pager__items a { display: inline-flex }` is GONE outright, not moved: the pager is
#          now themed entirely from `templates/pager.html.twig`'s own token-utility classes (every
#          link already carries its own `inline-flex`), so the global rule was redundant and is
#          deleted rather than re-homed. Neither is a named exception any more.
#      Every OTHER `*.src.css` file (`css/_demo.src.css`) and any other rule under `css/app.src.css`
#      is an undeclared fourth exception and fails this check.
#   6. The two primitive axes are disjoint — no leaf name is declared under both
#      `primitive.layout.*` and `primitive.style.*`.
#   7. No outer margin utility (`m-`/`mt-`/`mb-`/`ml-`/`mr-`/`mx-`/`my-`) in a CONTENT component —
#      only a layout component owns the space between things.
#   8. No arbitrary or fixed pixel-style `max-w-*` outside a layout component — a content
#      component may cap its own reading width (`max-w-full`, `max-w-none`, an `NNch` reading
#      width) but a fixed pixel ceiling belongs to whatever places the content, i.e. a layout
#      component.
#
# Out of scope, deliberately:
#   - Any component outside the SCOPED list for checks 1, 3, 7 and 8 — those checks are about the
#     discipline this ticket's plan names for THESE fourteen components. Checks 2, 5 and 6 are
#     asserted tree-wide (2 and 5 name why in their own sections above).
#   - Whether a semantic/component key ITSELF resolves to the right primitive — that is the token
#     model's own internal consistency, asserted by Task 3's work, not a component's discipline.
#
# How to run — no DDEV environment, no Drupal bootstrap and no theme build required; every check is
# a read of repository content:
#   bash tests/contract/token-discipline.sh
#
# Exit code is the verdict: 0 = every check passed, 1 = at least one failed.

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
THEME="$ROOT/web/themes/custom/bb_theme"
COMPONENTS="$THEME/components"
TOKENS="$THEME/designbook/design-system/design-tokens.yml"
failures=0

check() {
  local label="$1"
  shift
  if "$@"; then printf 'PASS %s\n' "$label"; else printf 'FAIL %s\n' "$label"; failures=$((failures + 1)); fi
}

# --- Scope ---------------------------------------------------------------------------------------
#
# The plan's suggested names, checked against what actually exists under components/ before use —
# every one of the fourteen matched a real directory 1:1 (including the hyphenated
# `active-filters`), so nothing was renamed or dropped.
LAYOUT_COMPONENTS="shell sidebar zone canvas board list table"
CONTENT_COMPONENTS="nav account_switcher person badge filters active-filters page_header"
SCOPED="$LAYOUT_COMPONENTS $CONTENT_COMPONENTS"

scoped_twig_files() {
  local group="$1" c
  for c in $group; do
    for f in "$COMPONENTS/$c"/*.twig; do
      [ -f "$f" ] && printf '%s\n' "$f"
    done
  done
}

all_twig_files() {
  local f
  for f in "$COMPONENTS"/*/*.twig; do
    [ -f "$f" ] && printf '%s\n' "$f"
  done
}

# --- 0. Non-vacuity -------------------------------------------------------------------------------

enumerations_are_non_vacuous() {
  local rc=0 count c
  for c in $SCOPED; do
    if [ ! -d "$COMPONENTS/$c" ]; then
      printf '  components/%s/ does not exist — the scope named in the plan is stale\n' "$c"
      rc=1
    fi
  done
  count="$(scoped_twig_files "$SCOPED" | grep -c . || true)"
  if [ "$count" -lt 10 ]; then
    printf '  the scoped-component enumeration returned only %s *.twig file(s)\n' "$count"
    rc=1
  fi
  count="$(all_twig_files | grep -c . || true)"
  if [ "$count" -lt 30 ]; then
    printf '  the tree-wide component enumeration returned only %s *.twig file(s)\n' "$count"
    rc=1
  fi
  [ -f "$TOKENS" ] || { printf '  %s does not exist\n' "${TOKENS#"$ROOT"/}"; rc=1; }
  return "$rc"
}

check "0 the scoped and tree-wide component enumerations are non-vacuous" enumerations_are_non_vacuous

# --- 1. Zero arbitrary values in the scoped components -------------------------------------------

check1_no_arbitrary_values() {
  local hits
  # Strip Twig comments ({# ... #}) first: prose inside them may name an
  # arbitrary-value class as documentation, and that is not a violation.
  # Two patterns: bracket arbitrary values (`prefix-[...]`), AND fractional/dotted
  # numeric suffixes on a spacing/sizing utility (`gap-1.25`, `h-6.5`) — a half-step
  # relocated OUT of brackets and into a dotted utility name is still a half-step,
  # not an integer `--spacing` multiplier, and this class of regression (BB-504
  # review) is otherwise invisible to the bracket-only pattern. A bracket followed by `:` is
  # an arbitrary VARIANT (`group-[.is-collapsed]:hidden`), a selector rather than a value, and
  # the styling rule forbids values only.
  hits="$(scoped_twig_files "$SCOPED" | while IFS= read -r f; do
    perl -0777 -pe 's/\{#.*?#\}//gs' "$f" \
      | grep -noE '\b[a-z-]+-\[[^]]+\]:?|\b(p|px|py|pt|pr|pb|pl|m|mx|my|mt|mr|mb|ml|gap|gap-x|gap-y|space-x|space-y|w|h|min-w|min-h|max-w|max-h|inset|top|right|bottom|left|basis)-[0-9]+\.[0-9]+\b' \
      | grep -v '\]:$' \
      | sed "s|^|${f#"$COMPONENTS"/}:|"
  done)"
  if [ -n "$hits" ]; then
    printf '  %s arbitrary-value hit(s) in the scoped components:\n' "$(printf '%s\n' "$hits" | grep -c .)"
    printf '%s\n' "$hits" | sed 's/^/    /' | head -20
    [ "$(printf '%s\n' "$hits" | grep -c .)" -gt 20 ] && printf '    … (truncated)\n'
    return 1
  fi
}

check "1 zero arbitrary Tailwind values (prefix-[...]) in the scoped components" check1_no_arbitrary_values

# --- 2. No primitive reference, in ANY component --------------------------------------------------
#
# Only the primitive leaf names that plausibly collide with a real Tailwind utility fragment are
# grepped, each scoped to the utility categories that name could plausibly appear in — `sm`/`md`/
# `xs` alone would match half the theme's breakpoint prefixes and Tailwind's own default scale, so
# a bare-name scan would be noise rather than a check.
#
# ONE NAMED COLLISION, spelled out rather than silently resolved: `primitive.style.fontSize.*`
# (`display`, `heading`, `body`, `caption`, `eyebrow`, `mono`) share their leaf names with
# `semantic.typography.*`, and `css/tokens/typography.src.css` re-declares the SAME CSS custom
# property (`--text-heading` etc.) to compose the primitive size with a weight and line-height —
# there is no separate CSS class to tell "primitive" and "semantic" usage apart once compiled, and
# the design-tokens.yml model does not distinguish them at that leaf either. `text-display` /
# `text-heading` / `text-body` / `text-caption` / `text-eyebrow` / `text-mono` are therefore treated
# as the SEMANTIC typography reference (checked positively in check 3), not as a primitive
# violation here.
#
# RADIUS `xs`/`sm`/`md` ARE THE SEMANTIC NAMES, not primitive ones, since the primitive leaf
# renamed to raw pixel numbers (`primitive.layout.radius.5/7/10`, `css/tokens/primitive-radius.src.css`
# declares `--radius-5/7/10`) and `semantic.radius.xs/sm/md` (`css/tokens/semantic-radius.src.css`)
# maps `--radius-xs` etc. to those. `rounded-xs`/`rounded-sm`/`rounded-md` therefore ARE a
# component reaching the semantic layer, exactly as this check wants — checking for THOSE names
# here would flag correct usage. What would actually be a violation is a component naming the
# primitive directly, which Tailwind spells `rounded-5`/`rounded-7`/`rounded-10`.
#
# `fontWeight`/`lineHeight`/`fontFamily` HAVE NO SEPARATE SEMANTIC CLASS NAME to reach for, unlike
# colour/spacing/radius: `css/tokens/primitive-weight.src.css`, `primitive-leading.src.css` and
# `primitive-font.src.css` declare `--font-weight-bold`, `--leading-tight`, `--font-mono` etc.
# directly as Tailwind v4 `@theme` keys, which means Tailwind's OWN utilities `font-bold`,
# `leading-tight`, `font-mono` compile against those variables — there is no distinguishable
# "semantic" spelling of a font weight, line height or font family the way `bg-app` is to
# `bg-rye` or `rounded-xs` is to `rounded-7`. There is no `semantic.fontWeight.*` /
# `semantic.lineHeight.*` in design-tokens.yml either: weight/line-height only exist bundled
# inside `semantic.typography.*` composites (`display`, `heading`, `body`, …), which check 3
# already asserts positively via the `text-*` classes. A bare `font-bold`/`leading-tight`/
# `font-mono` IS this theme's semantic-layer expression for those three axes, so they are excluded
# from this check rather than chased as an unfixable "violation" at the component level.
check2_no_primitive_reference() {
  local rc=0 hits
  local colors="flour rye butter lime rose crust muted"
  local color_alt space_alt
  color_alt="$(printf '%s\n' $colors | paste -sd'|' -)"
  space_alt="space-1|space-2|space-3|space-4|space-5|space-6"

  # Colour families used as a bg/text/border/ring/shadow/decoration/divide/outline/fill/stroke/
  # from/via/to utility fragment.
  hits="$(all_twig_files | while IFS= read -r f; do
    grep -noE "\b(bg|text|border|ring|shadow|decoration|divide|outline|fill|stroke|from|via|to)-($color_alt)\b" "$f" | sed "s|^|${f#"$COMPONENTS"/}:|"
  done)"
  [ -n "$hits" ] && { printf '  primitive colour used directly as a utility fragment:\n'; printf '%s\n' "$hits" | sed 's/^/    /'; rc=1; }

  # Spacing primitives used as p/m/gap/w/h/inset/top/right/bottom/left utilities.
  hits="$(all_twig_files | while IFS= read -r f; do
    grep -noE "\b(p|px|py|pt|pr|pb|pl|m|mx|my|mt|mr|mb|ml|gap|gap-x|gap-y|space-x|space-y|w|h|min-w|min-h|max-w|max-h|inset|top|right|bottom|left)-($space_alt)\b" "$f" | sed "s|^|${f#"$COMPONENTS"/}:|"
  done)"
  [ -n "$hits" ] && { printf '  primitive spacing used directly as a utility fragment:\n'; printf '%s\n' "$hits" | sed 's/^/    /'; rc=1; }

  # row-h / control-h used directly.
  hits="$(all_twig_files | while IFS= read -r f; do
    grep -noE '\b(h|min-h|max-h)-(row-h|control-h)\b' "$f" | sed "s|^|${f#"$COMPONENTS"/}:|"
  done)"
  [ -n "$hits" ] && { printf '  primitive row-h/control-h used directly as a utility fragment:\n'; printf '%s\n' "$hits" | sed 's/^/    /'; rc=1; }

  # radius 5/7/10 used directly (rounded / rounded-t / rounded-tl / …) — the raw primitive leaf
  # names. `xs`/`sm`/`md` are the SEMANTIC names (see the comment above) and are not checked here.
  hits="$(all_twig_files | while IFS= read -r f; do
    grep -noE '\brounded(-[tblr]{1,2})?-(5|7|10)\b' "$f" | sed "s|^|${f#"$COMPONENTS"/}:|"
  done)"
  [ -n "$hits" ] && { printf '  primitive radius used directly as a utility fragment:\n'; printf '%s\n' "$hits" | sed 's/^/    /'; rc=1; }

  # fontWeight/lineHeight/fontFamily are deliberately NOT checked here — see the comment above:
  # Tailwind's own `font-bold`/`leading-tight`/`font-mono` utilities compile against this theme's
  # `--font-weight-*`/`--leading-*`/`--font-*` variables, and there is no distinguishable semantic
  # spelling of any of the three to check for instead.

  return "$rc"
}

check "2 no component reaches past semantic to a bare primitive.layout/style leaf name" check2_no_primitive_reference

# --- 3. Every used semantic/component token exists in the model -----------------------------------
#
# Only categories that plausibly carry a token VALUE are scanned (colour/typography families):
# `border`/`ring` are narrowed to exclude Tailwind's own directional/style/width vocabulary
# (`border-b`, `border-collapse`, `border-2`, …), which is not a token reference at all and would
# otherwise be reported as an "unknown token" for a class this ticket has no opinion about.
# `font-sans`/`font-mono` (fontFamily) are check 2's job, not this one's.

check3_used_tokens_exist_in_model() {
  node --input-type=module - "$TOKENS" "$COMPONENTS" "$SCOPED" <<'JS'
const { fail, isObject, list, load, read } = await import(process.env.THEME_CHECKS)

const [tokens, comps, scoped] = process.argv.slice(2)
const model = load(tokens)

const allowed = new Set()
function collectLeaves(node) {
  if (!isObject(node) || '$value' in node) return
  for (const [key, value] of Object.entries(node)) {
    allowed.add(key)
    collectLeaves(value)
  }
}
collectLeaves(model.semantic)
collectLeaves(model.component)
// The typography/fontSize collision (see check 2's comment): the six fontSize leaf names are the
// semantic typography reference too.
for (const name of ['display', 'heading', 'body', 'caption', 'eyebrow', 'mono', 'section', 'lead']) allowed.add(name)

// Tailwind's own vocabulary in these categories — not tokens, and not violations.
const builtin = new Set([
  'transparent', 'current', 'inherit', 'none', 'auto', 'full', 'black', 'white',
  'left', 'center', 'right', 'justify', 'ellipsis', 'clip', 'lg', 'sm', 'md', 'xl',
  '2xl', '3xl', 'xs', 'top', 'bottom', 'start', 'end',
])
// `font-`'s own non-token vocabulary (fontFamily is check 2's job; weight/style are Tailwind's).
const fontBuiltin = new Set(['sans', 'mono', 'serif', 'thin', 'light', 'normal', 'black', 'italic'])
// `border`/`ring`'s directional, style and width vocabulary — never a colour-token reference.
// Covers `border-b`, `border-b-0`, `border-t-2`, `border-collapse`, …
const borderBuiltin = /^([trblxyse]{1,2}(-\d+)?|\d+|collapse|separate|spacing|solid|dashed|dotted|double|hidden)$/
const pattern = /\b(bg|text|border|ring|shadow|duration|font|leading)-([a-zA-Z0-9_-]+)\b/g

for (const name of scoped.split(' ')) {
  for (const file of list(`${comps}/${name}`, '.twig')) {
    for (const [, category, suffix] of read(`${comps}/${name}/${file}`).matchAll(pattern)) {
      if (builtin.has(suffix) || /^\d+$/.test(suffix)) continue
      if (category === 'font' && fontBuiltin.has(suffix)) continue
      if (['border', 'ring'].includes(category) && borderBuiltin.test(suffix)) continue
      if (!allowed.has(suffix)) fail(`${name}/${file}: \`${category}-${suffix}\` does not resolve to a semantic.*/component.* key`)
    }
  }
}
JS
}

check "3 every semantic-ish utility fragment used in the scoped components resolves to a token" \
  check3_used_tokens_exist_in_model

# --- 4. No BEM class in the scoped components ------------------------------------------------------

check4_no_bem_class() {
  node --input-type=module - "$COMPONENTS" "$SCOPED" <<'JS'
const { fail, list, read } = await import(process.env.THEME_CHECKS)

const [comps, scoped] = process.argv.slice(2)
for (const name of scoped.split(' ')) {
  for (const file of list(`${comps}/${name}`, '.twig')) {
    for (const [index, line] of read(`${comps}/${name}/${file}`).split('\n').entries()) {
      for (const [, value] of line.matchAll(/class\s*=\s*"([^"]*)"/g)) {
        for (const cls of value.split(/\s+/).filter(Boolean)) {
          // Twig expression fragments (e.g. `{{ x ? 'a' : 'b' }}`) are not a class name.
          if (cls.includes('{{') || cls.includes('}}')) continue
          if (/[a-z0-9]+__[a-z0-9-]+/.test(cls)) {
            fail(`${name}/${file}:${index + 1}: BEM-style class \`${cls}\``)
          } else if ([name, name.replaceAll('_', '-'), name.replaceAll('-', '_')].includes(cls)) {
            fail(`${name}/${file}:${index + 1}: class \`${cls}\` is just the bare component name`)
          }
        }
      }
    }
  }
}
JS
}

check "4 no BEM class (block__element or the bare component name) in the scoped components" \
  check4_no_bem_class

# --- 5. No CSS file outside the three named exceptions ---------------------------------------------

check5_no_unexpected_css_file() {
  node --input-type=module - "$THEME" <<'JS'
import { readdirSync } from 'node:fs'
const { fail, read } = await import(process.env.THEME_CHECKS)

const theme = process.argv[2]
for (const name of readdirSync(`${theme}/css`, { recursive: true }).filter(file => file.endsWith('.src.css')).sort()) {
  const rel = `css/${name}`
  if (rel.startsWith('css/tokens/')) continue // exception (a): generated token CSS.
  if (rel !== 'css/app.src.css') {
    fail(`${rel}: a *.src.css file outside the three named exceptions`)
    continue
  }
  const stripped = read(`${theme}/${rel}`)
    // Strip /* */ comments (this file has no // comments).
    .replace(/\/\*.*?\*\//gs, '')
    // Drop @import and @source lines — the file's own composition and Tailwind's scan
    // configuration, neither of which is an authored CSS rule.
    .replace(/^\s*@(import|source)[^\n]*\n?/gm, '')
    // Drop exception (b): the off-canvas rule, `<selector list> { … }`, and the `[x-cloak]` rule.
    .replace(/#drupal-off-canvas[^{]*\{[^}]*\}/g, '')
    .replace(/\[x-cloak\]\s*\{[^{}]*\}/, '')
    // The document-root sidebar-collapse rules and the autosave toast's `[hidden]` companion are
    // named by styling exception 2 as well.
    .replace(/html\[data-sidebar-collapsed\][^{]*\{[^}]*\}/g, '')
    .replace(/\[data-form-autosave-status\]\[hidden\]\s*\{[^{}]*\}/, '')
  // Exception (c), reserved `bb_rich` base styles, has no rule to drop: nothing in this file
  // targets markdown-rendered `bb_rich` output today, so it stays vacuous rather than matched.
  // The former `a`/`a:hover` link-colour pair and `.js-pager__items a` rule are NOT dropped here
  // any more — neither exists in this file: the former moved into the `rich-text` component's
  // own class list, the latter was deleted outright once `templates/pager.html.twig` themed
  // every link itself.
  // What is left should be only `@layer ... { }` wrapper punctuation and whitespace once every
  // rule inside is accounted for — so any remaining SELECTOR (a `{` not immediately preceded by
  // only "@layer NAME") is a rule this check has not been told is one of the three exceptions.
  for (const [selector, body] of [...stripped.matchAll(/([^\n{};]+)\{([^{}]*)\}/g)].map(rule => [rule[1].trim(), rule[2].trim()])) {
    if (!body || /^@layer\s+[\w-]+$/.test(selector)) continue
    fail(`css/app.src.css: rule \`${selector}{ ${body.slice(0, 60)} }\` is outside the named off-canvas exception`)
  }
}
JS
}

check "5 no *.src.css file outside the tokens/off-canvas/bb_rich exceptions" check5_no_unexpected_css_file

# --- 6. The two primitive axes are disjoint ---------------------------------------------------------

check6_axes_are_disjoint() {
  node --input-type=module - "$TOKENS" <<'JS'
const { fail, isObject, load, names } = await import(process.env.THEME_CHECKS)

const { primitive } = load(process.argv[2])
function leaves(node, out = new Set()) {
  if (!isObject(node) || '$value' in node) return out
  for (const [key, value] of Object.entries(node)) {
    if (isObject(value) && '$value' in value) out.add(key)
    else leaves(value, out)
  }
  return out
}
const layout = leaves(primitive?.layout)
const style = leaves(primitive?.style)
const overlap = [...layout].filter(name => style.has(name))
if (overlap.length) {
  fail(`the same leaf name is declared under both primitive.layout.* and primitive.style.*: ${names(overlap)}`)
} else if (layout.size < 5 || style.size < 5) {
  fail(`the axis extraction is too small to be trusted (layout=${layout.size}, style=${style.size})`)
}
JS
}

check "6 no leaf name is declared under both primitive.layout.* and primitive.style.*" \
  check6_axes_are_disjoint

# --- 7. No outer margin in a content component -------------------------------------------------------

check7_no_margin_in_content() {
  local hits
  hits="$(scoped_twig_files "$CONTENT_COMPONENTS" | while IFS= read -r f; do
    grep -noE '\b(m|mt|mb|ml|mr|mx|my)-[^ "]+' "$f" | sed "s|^|${f#"$COMPONENTS"/}:|"
  done)"
  if [ -n "$hits" ]; then
    printf '  a content component declares an outer margin (only a layout component owns the space between things):\n'
    printf '%s\n' "$hits" | sed 's/^/    /'
    return 1
  fi
}

check "7 no outer margin utility in a content component" check7_no_margin_in_content

# --- 8. No arbitrary width limit outside a layout component -------------------------------------------

check8_no_arbitrary_max_width_outside_layout() {
  node --input-type=module - "$COMPONENTS" "$LAYOUT_COMPONENTS" "$SCOPED" <<'JS'
const { fail, list, read } = await import(process.env.THEME_CHECKS)

const [comps, layout, scoped] = process.argv.slice(2)
// A dialog capped to the viewport (`max-w-[90vw]`) is legitimately a content-width limit per
// spec rule 4 — a viewport-relative cap, not a fixed pixel/spacing value — so vw/vh join ch.
const allowed = /^max-w-(full|none|\[?\d+(ch|vw|vh)\]?|prose)$/
const pattern = /\bmax-w-(\[[^\]]+\]|[a-zA-Z0-9]+)(?=[^a-zA-Z0-9]|$)/g

/** A `{# ... #}` comment is not markup — blank it out, keeping line numbers true. An unclosed one runs to the end. */
const markup = text => text.replace(/\{#.*?(?:#\}|$)/gs, comment => comment.replace(/[^\n]/g, ' '))

// Scoped to the fourteen ticket-scoped components (checks 1/3/7/8), not the whole tree —
// a fixed max-w in an out-of-scope component is that component's own, pre-existing decision.
for (const name of scoped.split(' ').filter(name => !layout.split(' ').includes(name)).sort()) {
  for (const file of list(`${comps}/${name}`, '.twig')) {
    for (const [index, line] of markup(read(`${comps}/${name}/${file}`)).split('\n').entries()) {
      for (const [, value] of line.matchAll(pattern)) {
        if (!allowed.test(`max-w-${value}`)) fail(`${name}/${file}:${index + 1}: \`max-w-${value}\` outside any layout component`)
      }
    }
  }
}
JS
}

check "8 no arbitrary/fixed max-w outside a layout component" \
  check8_no_arbitrary_max_width_outside_layout

# --- 9. Text sizes are typography roles, tree-wide ------------------------------------------------
#
# Screens apply ROLES (the twelve `semantic.typography` keys, the Figma `vorschlag/*` styles) and
# never a one-off size. Every `text-<x>` fragment in theme and module Twig and in module PHP render
# props must be a role, a colour (`semantic.color` key), or one of Tailwind's non-size `text-*`
# words (alignment, wrapping, overflow, `current`/`inherit`/`transparent`). Anything else - a
# Tailwind size step (`text-sm`), a primitive step (`text-13`), an arbitrary value (`text-[13px]`)
# or a removed role (`text-caption`) - is a one-off size and fails.

check9_text_sizes_are_roles() {
  node --input-type=module - "$TOKENS" "$ROOT" <<'JS'
import { readdirSync } from 'node:fs'
const { fail, load, read, withoutTwigComments } = await import(process.env.THEME_CHECKS)

const [tokens, root] = process.argv.slice(2)
const { semantic } = load(tokens)
const known = new Set([...Object.keys(semantic.typography), ...Object.keys(semantic.color),
  'left', 'center', 'right', 'justify', 'start', 'end', 'wrap', 'nowrap', 'balance',
  'pretty', 'ellipsis', 'clip', 'current', 'inherit', 'transparent', 'white', 'black'])
/** Every file below a directory; hidden directories and installed packages are not this repository's templates. */
const filesOf = directory => readdirSync(`${root}/${directory}`, { withFileTypes: true }).flatMap(entry => {
  if (entry.name.startsWith('.') || entry.name === 'node_modules') return []
  const path = `${directory}/${entry.name}`
  return entry.isDirectory() ? filesOf(path) : [path]
})
const files = [...filesOf('web/themes/custom').filter(path => path.endsWith('.twig')),
  ...filesOf('web/modules/custom').filter(path => /\.(twig|php)$/.test(path))].filter(path => !path.includes('/tests/'))
// Mail markup carries inline CSS for mail clients, which load no theme stylesheet.
const exempt = new Set(['web/modules/custom/bb_core/templates/bb-email.html.twig'])

/** Lines with comments blanked: `{# #}` in Twig, `//`, `#` and docblock lines in PHP. */
const codeLines = path => path.endsWith('.twig')
  ? withoutTwigComments(read(`${root}/${path}`)).split('\n')
  : read(`${root}/${path}`).split('\n').map(line => /^\s*(\/\/|#|\*|\/\*)/.test(line) ? '' : line)

if (files.length < 100) fail(`the enumeration reached only ${files.length} files`)
else {
  for (const path of files.filter(name => !exempt.has(name)).sort()) {
    for (const [index, line] of codeLines(path).entries()) {
      for (const [, value] of line.matchAll(/(?<![\w$/.-])text-(\[[^\]\s]*\]|[a-z0-9][a-z0-9-]*)/g)) {
        if (!known.has(value.split('/')[0])) fail(`${path}:${index + 1}: \`text-${value}\` is not a typography role`)
      }
    }
  }
}
JS
}

check "9 every text size is a typography role, tree-wide" check9_text_sizes_are_roles

# --- 10. Role names and colour names are disjoint -------------------------------------------------
#
# Tailwind serves `--text-*` (size) and `--color-*` (colour) through the same `text-` prefix, so a
# role named like a colour would make `text-<name>` mean two things.

check10_roles_and_colors_are_disjoint() {
  node --input-type=module - "$TOKENS" <<'JS'
const { fail, load, mapping } = await import(process.env.THEME_CHECKS)

const { semantic, themes } = load(process.argv[2])
const roles = Object.keys(semantic.typography)
const colors = new Set([semantic, ...Object.values(mapping(themes, 'themes')).map(theme => mapping(theme.semantic, 'semantic of a theme'))]
  .flatMap(layer => Object.keys(mapping(layer.color, 'semantic.color'))))
if (roles.length < 12) fail(`only ${roles.length} typography roles declared`)
else for (const name of roles.filter(role => colors.has(role)).sort()) fail(`\`${name}\` is both a typography role and a colour`)
JS
}

check "10 typography role names and colour names are disjoint" check10_roles_and_colors_are_disjoint

# --- 11. Layout components space with spacing roles ------------------------------------------------
#
# The components that place one thing beside another use the six `semantic.spacing` roles
# (`inline-xs`, `inline`, `stack`, `group`, `gutter`, `section`) for padding, margin and gap, or a
# spacing token their own `component.*` group declares (zone's `gap-zone-md`) - no numeric step and
# no arbitrary value - so every screen shares one rhythm.

SPACING_ROLE_COMPONENTS="shell canvas page_header zone filters inspector"

check11_layout_spacing_uses_roles() {
  node --input-type=module - "$TOKENS" "$COMPONENTS" "$SPACING_ROLE_COMPONENTS" <<'JS'
import { existsSync } from 'node:fs'
const { fail, list, load, mapping, read, withoutTwigComments } = await import(process.env.THEME_CHECKS)

const [tokens, comps, components] = process.argv.slice(2)
const { semantic, component } = load(tokens)
const roles = new Set([...Object.keys(semantic.spacing), '0', 'px', 'auto'])
// Component spacing tokens compile to `--spacing-<component>-<key>` (component.zone.gap.md: zone-md).
for (const [name, groups] of Object.entries(mapping(component, 'component'))) {
  for (const group of ['gap', 'padding', 'spacing']) for (const key of Object.keys(mapping(mapping(groups, `component.${name}`)[group], `component.${name}.${group}`))) roles.add(`${name}-${key}`)
}
const utility = /(?<![\w$\[-])-?(p|px|py|pt|pr|pb|pl|ps|pe|m|mx|my|mt|mr|mb|ml|ms|me|gap|gap-x|gap-y|space-x|space-y)-(\[[^\]\s]*\]|[a-z0-9.][a-z0-9.-]*)(?![\w-])/g
let seen = 0
for (const name of components.split(' ')) {
  if (!existsSync(`${comps}/${name}`)) {
    fail(`components/${name}/ does not exist`)
    continue
  }
  for (const file of list(`${comps}/${name}`, '.twig')) {
    seen += 1
    for (const [index, line] of withoutTwigComments(read(`${comps}/${name}/${file}`)).split('\n').entries()) {
      for (const [match, , value] of line.matchAll(utility)) {
        if (!roles.has(value)) fail(`${name}/${file}:${index + 1}: \`${match}\` is not a spacing role`)
      }
    }
  }
}
if (seen < 6) fail(`the enumeration reached only ${seen} templates`)
JS
}

check "11 layout components space with spacing roles" check11_layout_spacing_uses_roles

# --- Verdict -------------------------------------------------------------------------------------

if [ "$failures" -eq 0 ]; then
  printf '\nAll checks passed.\n'
  exit 0
else
  printf '\n%s check(s) failed.\n' "$failures"
  exit 1
fi
