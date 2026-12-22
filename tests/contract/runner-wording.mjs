// node tests/contract/runner-wording.mjs [--dist]
// People read "runner"; machines keep "conductor". Every user-visible string in the web UI,
// the CLI and TUI, Designbook and the docs must say runner. The kept identifiers below are the
// whole allowance (entity type, ids, env, config file, package, permission machine names,
// JSON:API paths). With --dist it also scans the built docs (docs/.vitepress/dist).
// Run by bakers-cli/core/tests/workflow/repository-contracts.test.ts.
import assert from 'node:assert/strict'
import { execFileSync } from 'node:child_process'
import { existsSync, readFileSync, readdirSync, statSync } from 'node:fs'
import { join } from 'node:path'

const ALLOWED = [
  /bb_conductor\w*/gi,
  /\bconductor_id\b/g,
  /\bconductorId\b/g,
  /BAKERS_CONDUCTOR\w*/g,
  /\bconductor\.config\.js\b/g,
  /@bakers-build\/conductor\S*/g,
  /register bakers conductor/g,
  /on bb_ticket with own conductor/g,
  /[\w.]+-conductor\b/g,
  /jsonapi\/\S*/g,
  // Translation placeholders.
  /[@%:!]conductor\w*/g,
  // Config keys in examples, and source paths such as bakers-cli/conductor/src.
  /^\s*conductors?(?=:)/g,
  /\bconductor\/(?!\{)\S*/g,
  // The default variant stem as a selector value.
  /--runner conductor\b/g,
  // PHP class and namespace names.
  /\S*\\\S*/g,
]
const WORD = /\bconductors?\b/i
// Stall reason values the API returns, and the server's takeover hint, which keeps
// the command form every CLI generation accepts.
const MACHINE_VALUES = new Set([
  'no conductor',
  'conductor no access',
  'bakers conductor start',
  'bakers --conductor %s conductor start',
  // The hidden former name of --runner, registered in host.ts.
  '--conductor <name>',
])

export function isHit(literal) {
  if (MACHINE_VALUES.has(literal.trim())) return false
  let rest = literal
  for (const re of ALLOWED) rest = rest.replace(re, '')
  if (!WORD.test(rest)) return false
  // A literal without whitespace that is not capitalized is an identifier (a key, a route, a name).
  return /\s/.test(literal.trim()) || /\bConductors?\b|CONDUCTOR/.test(rest)
}

assert.equal(isHit('Conductor'), true)
assert.equal(isHit('Conductors'), true)
assert.equal(isHit('the conductor runs'), true)
assert.equal(isHit('Run bakers conductor start'), true)
assert.equal(isHit('bb_conductor'), false)
assert.equal(isHit('conductor'), false)
assert.equal(isHit('conductor.status'), false)
assert.equal(isHit('BAKERS_CONDUCTOR_ID'), false)
assert.equal(isHit('conductor.config.js'), false)
assert.equal(isHit('Edit conductor.config.js now'), false)
assert.equal(isHit('install @bakers-build/conductor'), false)
assert.equal(isHit('cw-framework-bakers-conductor is online'), false)
assert.equal(isHit('BbConductorForm'), false)
assert.equal(isHit('Drupal\\bb_core\\Conductor\\ConductorReaper'), false)
assert.equal(isHit('The runner'), false)
assert.equal(isHit('@conductor is enabled.'), false)
assert.equal(isHit('no conductor'), false)
assert.equal(isHit('set runtime label on bb_ticket with own conductor'), false)
assert.equal(isHit('No conductor'), true)
assert.equal(isHit('bakers --conductor %s conductor start'), false)
assert.equal(isHit('run bakers conductor start now'), true)
assert.equal(isHit('  conductors: ['), false)
assert.equal(isHit('├── conductor/  # the run engine'), false)
assert.equal(isHit('Open /{workspace}/conductor/{id} now'), true)
assert.equal(isHit('select one with --conductor <name> or $BAKERS_CONDUCTOR'), true)
assert.equal(isHit('--conductor <name>'), false)

// String and comment aware scan of C-like sources (PHP, TS): yields [line, literal] for every
// string literal, skipping comments.
export function* literals(src, { hashComments = false } = {}) {
  let i = 0
  let line = 1
  while (i < src.length) {
    const c = src[i]
    const n = src[i + 1]
    if (c === '\n') { line++; i++; continue }
    if ((c === '/' && n === '/') || (hashComments && c === '#' && n !== '[')) {
      while (i < src.length && src[i] !== '\n') i++
      continue
    }
    if (c === '/' && n === '*') {
      const end = src.indexOf('*/', i + 2)
      const stop = end < 0 ? src.length : end + 2
      for (; i < stop; i++) if (src[i] === '\n') line++
      continue
    }
    if (c === "'" || c === '"' || c === '`') {
      const start = line
      let j = i + 1
      let text = ''
      while (j < src.length && src[j] !== c) {
        if (src[j] === '\\') { text += src[j + 1] ?? ''; j += 2; continue }
        if (src[j] === '\n') { line++; if (c !== '`') break }
        text += src[j]
        j++
      }
      // Template placeholders are code, not text.
      yield [start, c === '`' ? text.replace(/\$\{[^}]*\}/g, ' ') : text]
      i = j + 1
      continue
    }
    i++
  }
}

assert.deepEqual([...literals("a = 'Conductor' // don't\nb = \"x\"")], [[1, 'Conductor'], [2, 'x']])
assert.deepEqual([...literals('/* it\'s */ t(`Run ${x} now`)')], [[1, 'Run   now']])

const stripCode = (text) => text.replace(/`[^`\s]*`/g, ' ')

// Markdown: every line is text; inline code without whitespace is an identifier.
function* markdownUnits(src) {
  const lines = src.split('\n')
  for (let k = 0; k < lines.length; k++) yield [k + 1, stripCode(lines[k])]
}

// YAML: values only, keys are machine names.
function* yamlUnits(src) {
  const lines = src.split('\n')
  for (let k = 0; k < lines.length; k++) {
    const raw = lines[k]
    if (/^\s*#/.test(raw)) continue
    const value = raw.replace(/^\s*(- )?/, '').replace(/^["']?[\w.\-/\\ ]+["']?:(\s|$)/, '').trim()
    yield [k + 1, stripCode(value.replace(/^(["'])(.*)\1$/, '$2'))]
  }
}

// Twig and HTML: text between tags, human attributes and string literals inside Twig tags.
function* markupUnits(src) {
  const lines = src.replace(/\{#[\s\S]*?#\}/g, (m) => m.replace(/[^\n]/g, ' ')).split('\n')
  for (let k = 0; k < lines.length; k++) {
    let line = lines[k]
    for (const m of line.matchAll(/\b(?:title|aria-label|placeholder|alt)="([^"]*)"/g)) yield [k + 1, m[1]]
    line = line.replace(/\{[{%]([\s\S]*?)[%}]\}/g, (_, code) => {
      for (const [, lit] of literals(code)) if (isHit(lit)) return ` ${lit} `
      return ' '
    })
    yield [k + 1, stripCode(line.replace(/<code>[^<\s]*<\/code>/g, ' ').replace(/<[^>]*>/g, ' '))]
  }
}

const root = execFileSync('git', ['rev-parse', '--show-toplevel'], { encoding: 'utf8' }).trim()
const files = execFileSync('git', ['ls-files'], { cwd: root, encoding: 'utf8' }).split('\n').filter(Boolean)

const EXCLUDE = [
  /(^|\/)tests?\//,
  /\.test\.ts$/,
  /CHANGELOG/,
  /designbook\/(plans|references)\//,
  /src\/Plugin\/tool\//,
  // The ticket tools' output descriptions and input errors, read by agents.
  /bb_core\/src\/Ticket\/Ticket(OutputFields|References|Writer)\.php$/,
  /mcp_server_tool_bridge\./,
  /tool-definitions\.ts$/,
  /\.install$/,
  /\.post_update\.php$/,
  /(^|\/)skills\//,
  // Recipe content is user data (labels, comments).
  /^recipes\/[^/]+\/content\//,
  // The one page that explains the former name and the compatibility alias.
  /^docs\/cli\/runner\.md$/,
]
const MODULES = /^web\/modules\/custom\//
const THEME = /^web\/themes\/custom\/bb_theme\/(components|templates|designbook)\//
const CLI_SRC = /^bakers-cli\/(?:[^/]+\/)*src\/.*\.ts$/
const READ_DOCS = /^(docs\/.*\.md|bakers-cli\/(README|README\.npm|CONFIG)\.md|bakers-cli\/addons\/[^/]+\/(README\.md|docs\/.*\.md))$/

function unitsOf(path, src) {
  if (/\.(php|module|inc|theme)$/.test(path) && MODULES.test(path)) return literals(src, { hashComments: true })
  if (CLI_SRC.test(path) || /^bakers-cli\/addons\/[^/]+\/options\.schema\.json$/.test(path)) return literals(src)
  if (/\.twig$/.test(path) && (MODULES.test(path) || THEME.test(path))) return markupUnits(src)
  if (/\.ya?ml$/.test(path) && (MODULES.test(path) || THEME.test(path) || /^(config\/sync|recipes)\//.test(path))) return yamlUnits(src)
  if (READ_DOCS.test(path)) return markdownUnits(src)
  return null
}

const hits = []
for (const path of files) {
  if (EXCLUDE.some((re) => re.test(path))) continue
  const abs = join(root, path)
  if (!existsSync(abs)) continue
  const src = readFileSync(abs, 'utf8')
  if (!/conductor/i.test(src)) continue
  const units = unitsOf(path, src)
  if (!units) continue
  for (const [line, text] of units) if (isHit(text)) hits.push(`${path}:${line}: ${text.trim().slice(0, 160)}`)
}

if (process.argv.includes('--dist')) {
  const dist = join(root, 'docs/.vitepress/dist')
  assert.ok(existsSync(dist), 'docs/.vitepress/dist is missing: run `cd docs && pnpm build` first')
  const walk = (dir) => readdirSync(dir).flatMap((f) => (statSync(join(dir, f)).isDirectory() ? walk(join(dir, f)) : [join(dir, f)]))
  for (const abs of walk(dist).filter((f) => f.endsWith('.html'))) {
    const rel = abs.slice(root.length + 1)
    if (/\/cli\/runner\.html$/.test(rel)) continue
    const html = readFileSync(abs, 'utf8').replace(/<script[\s\S]*?<\/script>/g, '').replace(/<style[\s\S]*?<\/style>/g, '')
    if (!/conductor/i.test(html)) continue
    for (const [line, text] of markupUnits(html)) if (isHit(text)) hits.push(`${rel}:${line}: ${text.trim().slice(0, 160)}`)
  }
}

for (const hit of hits) console.log(hit)
if (hits.length) {
  console.log(`FAIL ${hits.length} user-visible "conductor" strings; say runner`)
  process.exit(1)
}
console.log('PASS no user-visible "conductor" outside the kept identifiers')
