// node tests/contract/skill-references.mjs
// The one structure check of the bakers.build skills: names, links, the state × phase grid.
import assert from 'node:assert/strict'
import { copyFileSync, cpSync, existsSync, mkdtempSync, readdirSync, readFileSync, rmSync, statSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { basename, dirname, join, relative } from 'node:path'
import { fileURLToPath } from 'node:url'

const repo = fileURLToPath(new URL('../../', import.meta.url))
const root = join(repo, '.claude/skills/bakers-build')
const SKILLS = ['bb-create-project', 'bb-create-ticket', 'bb-get-started', 'bb-init', 'bb-init-project', 'bb-label-auto',
  'bb-label-human-accept', 'bb-label-human-review', 'bb-label-ticket-question', 'bb-prepare-time', 'bb-quick-start', 'bb-recipe-matt', 'bb-recipe-ship', 'bb-recipe-superpowers',
  'bb-recipe-update', 'bb-recipe-verify', 'bb-scope-change', 'bb-thread', 'bb-verdict',
  'bb-workflow']
const STATES = ['qualification', 'plan', 'working', 'review']
const PHASES = ['read', 'provision', 'work', 'validate', 'deliver', 'outtake', 'transition']
// Skills that became bb-workflow references or were deleted; none may be named anywhere.
const RETIRED = ['bb-acceptance', 'bb-ensure-qualification', 'bb-merge-mr', 'bb-post-deployment',
  'bb-prepare-deployment', 'bb-project-manager', 'bb-publish-comment',
  'bb-publish-origin-feedback', 'bb-publish-origin-status', 'bb-qualify-ticket', 'bb-read-ticket', 'bb-record-measurement',
  'bb-resolve-environment', 'bb-review-ticket', 'bb-run-intake', 'bb-run-outtake', 'bb-scenario',
  'bb-summarize-verification', 'bb-transition-ticket', 'bb-verify-on-environment',
  'bb-verify-playwright-cli', 'bb-verify-tests']
// Pre-prefix names and current skills without `bb-`; matched in skill text only, where they can only
// mean a skill. Retired helpers' bare names are reference file names now.
const UNPREFIXED = ['method-context', 'essential-skills', 'diagnose-ticket', 'workflow-step', 'ddev-drupal-feature',
  'ddev-drupal-bug', 'docs-authoring', 'create-spec', 'provision-ddev',
  // `get-started` is also the manual's path (bakers.build/get-started/), so only its prefixed name counts.
  ...SKILLS.filter(name => name.slice(3).includes('-') && name !== 'bb-get-started').map(name => name.slice(3))]
const STATE_HEADING = /^## (?:([a-z]+):)?bb-state-([a-z_]+)$/
const PHASE_HEADING = /^#{2,3} bb-phase-([a-z_]+)$/
const wholeName = names => new RegExp(`(?<![\\w-])(${names.join('|')})(?![\\w-])`, 'g')

/** The text of a file; invalid UTF-8 throws. */
const read = path => new TextDecoder('utf-8', { fatal: true, ignoreBOM: true }).decode(readFileSync(path))
const isFile = path => statSync(path, { throwIfNoEntry: false })?.isFile() ?? false
const isDirectory = path => statSync(path, { throwIfNoEntry: false })?.isDirectory() ?? false
/** Every file below `directory` whose name ends in `suffix`, as absolute paths. */
const walk = (directory, suffix = '') => existsSync(directory)
  ? readdirSync(directory, { recursive: true }).filter(name => name.endsWith(suffix)).map(name => join(directory, name)).filter(isFile)
  : []

/** The file a relative link names, or undefined. Left unresolved: `./missing/../a.md` is broken. */
function linkedFile(source, target) {
  const local = ['./', '../', 'references/', 'outtake/'].some(prefix => target.startsWith(prefix)) || /^[\p{L}\p{N}_-]+\.md/u.test(target)
  return local && !target.includes('<') ? `${dirname(source)}/${target.split('#')[0]}` : undefined
}

function headings(text, level) {
  return text.replace(/```.*?```/gs, '').split('\n')
    .filter(line => /^#{1,6} /.test(line) && (level === undefined || line.startsWith(`${'#'.repeat(level)} `)))
}

/** Every bb-state/bb-phase heading names a real state, phase and declared type. */
function gridErrors(path, text, recipe = false) {
  // Declared types are only the description's `of type X, Y or Z` clause.
  const declared = text.match(/^description:.*?\bof type ([a-z]+(?:, [a-z]+)*(?: or [a-z]+)?)/m)
  const types = new Set(declared ? declared[1].match(/[a-z]+/g).filter(type => type !== 'or') : [])

  const valid = heading => {
    if (recipe && heading === '## bb-gates') return true
    if (recipe && heading.startsWith('## ')) {
      const state = heading.match(STATE_HEADING)
      return Boolean(state) && STATES.includes(state[2]) && (!state[1] || types.has(state[1]))
    }
    // A recipe nests phase slots under its state sections; hints and guides use them top-level.
    const phase = heading.match(PHASE_HEADING)
    return Boolean(phase) && PHASES.includes(phase[1]) && heading.startsWith(recipe ? '### ' : '## ')
  }

  const errors = headings(text)
    .filter(h => (h.includes('bb-state') || h.includes('bb-phase') || (recipe && ['## ', '###'].includes(h.slice(0, 3)))) && !valid(h))
    .map(h => [path, h])
  if (recipe) {
    // `## bb-gates` holds one `| <type> | <gates> |` row per declared type.
    const gates = text.match(/^## bb-gates\n(.*?)(?=^## |(?![\s\S]))/ms)
    const rows = new Set(gates ? [...gates[1].matchAll(/^\| `?([a-z]+)`? \|/gm)].map(row => row[1]) : [])
    errors.push(...[...types].filter(type => !rows.has(type)).sort().map(type => [path, `no bb-gates row for ${type}`]))
  }
  return errors
}

function check(scan) {
  const errors = []
  const installed = join(scan, 'skills')
  const names = readdirSync(installed).filter(name => !name.startsWith('.') && isDirectory(join(installed, name))).sort()
  assert.deepEqual(names, [...SKILLS].sort(), `skills: ${names}`)
  for (const name of names) assert.ok(isFile(join(installed, name, 'SKILL.md')), `${name}/SKILL.md missing`)
  let count = 0
  for (const source of walk(installed, '.md')) {
    const text = read(source)
    const rel = relative(installed, source)
    if (/\b(?:drupal|drush|SIMPLETEST_DB|recipe-test|existing-config|keytec-ddev-addon)\b/i.test(text)) {
      errors.push([rel, 'project-specific Drupal instructions belong in project docs'])
    }
    for (const [, target] of text.matchAll(/\[[^\]]+\]\(([^)]+)\)/g)) {
      const file = linkedFile(source, target)
      if (!file) continue
      if (!isFile(file)) errors.push([rel, target])
      count += 1
    }
    for (const [name] of text.matchAll(wholeName(UNPREFIXED))) errors.push([rel, name])
    // Inputs are retired: lifecycle parameters are recipe prose or WORKFLOW.md hint tables.
    if (/^inputs:/m.test(text) || /\b[a-z_]+\.(?:prompt|command)\b/.test(text)) errors.push([rel, 'declares an input'])
  }
  const texts = [...walk(installed, '.md'), ...walk(join(scan, 'docs'), '.md'), ...walk(join(scan, 'fixtures'), '.json'),
    ...['README.md', 'WORKFLOW.md', 'fixtures.json', 'manual.mjs'].map(name => join(scan, name))]
  for (const source of texts) {
    for (const [name] of read(source).matchAll(wholeName(RETIRED))) errors.push([relative(scan, source), name])
  }
  const recipes = [
    ...names.filter(name => name.startsWith('bb-recipe-')).map(name => join(installed, name, 'SKILL.md')),
    ...readdirSync(join(scan, 'recipes')).filter(name => /^bb-recipe-.*\.md$/.test(name)).map(name => join(scan, 'recipes', name)),
  ]
  for (const recipe of recipes) {
    const text = read(recipe)
    errors.push(...gridErrors(relative(scan, recipe), text, true))
    // A recipe may live in any plugin: it links no frame reference and calls no other skill.
    if (/\]\([^)]*bb-workflow\//.test(text) || /@bakers-build\/bb-(?!workflow\b)/.test(text)) {
      errors.push([relative(scan, recipe), 'links a bakers.build reference or skill'])
    }
  }
  for (const name of names.filter(name => name.startsWith('bb-runtime-'))) {
    errors.push(...gridErrors(`${name}/SKILL.md`, read(join(installed, name, 'SKILL.md'))))
  }
  for (const hints of [join(scan, 'WORKFLOW.md'), join(scan, 'playground.WORKFLOW.md'),
    join(installed, 'bb-init-project/references/WORKFLOW.template.md')]) {
    const text = read(hints)
    errors.push(...gridErrors(basename(hints), text))
    errors.push(...headings(text, 2).filter(h => !PHASE_HEADING.test(h)).map(h => [basename(hints), h]))
  }
  const references = join(installed, 'bb-workflow/references')
  for (const state of STATES) {
    const text = read(join(references, `${state}.md`))
    const found = headings(text, 2).map(h => h.slice(3))
    if (found.join('\n') !== ['references', ...PHASES].join('\n')) errors.push([`${state}.md`, `phase headings ${found.join(', ')}`])
    if (!isFile(join(references, 'outtake', `${state}.md`))) errors.push([`outtake/${state}.md`, 'missing'])
    // Every handoff carries `### Gates`, labelled or not, so each state's always-read set links its rule.
    const always = [...text.matchAll(/^always: (.+)$/gm)].flatMap(match => match[1].split(', '))
    if (!always.some(name => read(join(references, name)).includes('gates.md#record'))) {
      errors.push([`${state}.md`, 'no always-read link to gates.md#record'])
    }
  }
  const frame = read(join(installed, 'bb-workflow/SKILL.md'))
  // Label rules can ask a person while routing, before any state file is read.
  const reader = frame.indexOf('](references/reader.md)')
  if (reader < 0 || reader > frame.indexOf('bb-label-')) errors.push(['bb-workflow/SKILL.md', 'reader.md is not linked before the labels'])
  // One load for every state; outtake.md links it too, as bb-create-ticket writes a summary without Routing.
  const naming = walk(installed, '.md').filter(path => /\breader\.md\b/.test(read(path))).map(path => relative(installed, path)).sort()
  const allowed = ['bb-workflow/SKILL.md', 'bb-workflow/references/outtake.md']
  if (naming.join() !== allowed.join()) errors.push(['reader.md', `named in ${naming.join(', ')}; expected ${allowed.join(', ')}`])
  errors.push(...headings(frame, 2).filter(h => PHASES.includes(h.slice(3))).map(h => ['bb-workflow/SKILL.md', h]))
  errors.push(...[...STATES, 'read-ticket'].filter(name => !frame.includes(`](references/${name}.md)`))
    .map(name => ['bb-workflow/SKILL.md', `no link to ${name}`]))
  assertNone(errors)
  assert.ok(count >= 10, `only ${count} local references found`)
  return `PASS ${names.length} skills, ${count} local references, state × phase grid, no retired skill names`
}

function assertNone(errors) {
  assert.ok(!errors.length, errors.map(([path, problem]) => `${path}: ${problem}`).join('\n'))
}

/** Copy the plugin as installed, plus the repository texts that may not name a retired skill. */
function layout(scan) {
  const ignored = new Set(['node_modules', '.vitepress', 'scripts', 'public'])
  const copy = (from, to, options) => cpSync(from, join(scan, to), { recursive: true, dereference: true, ...options })
  copy(join(root, 'skills'), 'skills')
  copy(join(repo, 'docs'), 'docs', { filter: source => !ignored.has(basename(source)) })
  copy(join(repo, 'tests/skill-eval/fixtures'), 'fixtures')
  copy(join(repo, 'tests/skill-eval/recipes'), 'recipes')
  for (const [source, name] of [[join(root, 'README.md'), 'README.md'], [join(repo, 'WORKFLOW.md'), 'WORKFLOW.md'],
    [join(repo, 'tests/fixtures/bakers-playground/WORKFLOW.md'), 'playground.WORKFLOW.md'],
    [join(repo, 'tests/skill-eval/fixtures.json'), 'fixtures.json'],
    [join(repo, 'docs/.vitepress/manual.mjs'), 'manual.mjs']]) {
    copyFileSync(source, join(scan, name))
  }
  return scan
}

const PRIVATE = /keytec-(?:qa|drupal|deploy|testing|server-provision)|laws-of-robotics|@keytec(?![\w.-])/g
// Where a contributor's mandatory skills and rules are declared; the dependency ledger may name them.
const CONSUMERS = () => [
  ...['WORKFLOW.md', '.claude/settings.json', 'tests/playwright/README.md', 'tests/fixtures/bakers-playground/WORKFLOW.md',
    'tests/fixtures/bakers-playground/.claude/settings.json'].map(name => join(repo, name)).filter(isFile),
  ...readdirSync(join(repo, 'bakers-cli/addons/claude/measure')).filter(name => name.endsWith('.json'))
    .map(name => join(repo, 'bakers-cli/addons/claude/measure', name)),
  ...walk(join(repo, 'docs'), '.md'),
  ...['recipes/bb_ticket_templates', '.ddev/commands', 'tests/fixtures/bakers-playground/.ddev/commands']
    .flatMap(name => walk(join(repo, name))),
]

/** No mandatory private skill; every rule WORKFLOW.md links exists in the repository. */
function dependencyErrors() {
  const errors = CONSUMERS().filter(path => basename(path) !== 'development-skills.md')
    .flatMap(path => (readFileSync(path, 'utf8').match(PRIVATE) ?? []).map(name => [relative(repo, path), name]))
  const workflow = read(join(repo, 'WORKFLOW.md'))
  for (const [, target] of workflow.matchAll(/\]\(((?:docs|recipes)\/[^)#]+)/g)) {
    if (!isFile(`${repo}${target}`)) errors.push(['WORKFLOW.md', target])
  }
  // An unprefixed skill in a hint row is a repository-owned project skill.
  for (const [, name] of workflow.matchAll(/^\|[^|\n]*\|\s*`([a-z][a-z-]*)`\s*\|$/gm)) {
    if (!isFile(join(repo, '.claude/skills', name, 'SKILL.md'))) errors.push(['WORKFLOW.md', `project skill ${name} missing`])
  }
  return errors
}

assert.equal(linkedFile('skills/a.md', 'größe.md#maß'), 'skills/größe.md')
assert.equal(linkedFile('skills/a.md', './missing/../b.md'), 'skills/./missing/../b.md')
assert.equal(linkedFile('skills/a.md', 'https://example.test/b.md'), undefined)
const directory = mkdtempSync(join(tmpdir(), 'bakers-skill-references-'))
try {
  console.log(check(layout(directory)))
} finally {
  rmSync(directory, { recursive: true, force: true })
}
assertNone(dependencyErrors())
console.log('PASS no private skill prerequisite, WORKFLOW.md links and project skills resolve')
