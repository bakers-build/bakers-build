// node tests/contract/skill-size.mjs
// Enforce skill/reference word limits and per-state always-read byte budgets.
import assert from 'node:assert/strict'
import { existsSync, mkdirSync, mkdtempSync, readdirSync, readFileSync, rmSync, statSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join, relative } from 'node:path'
import { fileURLToPath } from 'node:url'

const LIMIT = 500
const STATE_LIMITS = { qualification: 19800, plan: 12100, working: 20100, review: 16400 }

const skillFiles = root => readdirSync(root).map(name => join(root, name, 'SKILL.md')).filter(existsSync)
const referenceFiles = root => {
  const references = join(root, 'bb-workflow/references')
  return existsSync(references)
    ? readdirSync(references, { recursive: true }).filter(name => name.endsWith('.md')).map(name => join(references, name))
    : []
}

function violations(root) {
  const files = [...skillFiles(root), ...referenceFiles(root)].sort()
  if (!files.length) throw new Error(`No skills found in ${root}`)
  return files
    .map(path => [path, readFileSync(path, 'utf8').split(/\s+/).filter(Boolean).length])
    .filter(([, count]) => count > LIMIT)
}

function stateBudgets(root, limits = STATE_LIMITS) {
  const references = join(root, 'bb-workflow/references')
  const totals = {}
  for (const state of Object.keys(limits)) {
    const text = readFileSync(join(references, `${state}.md`), 'utf8')
    const listed = [...text.matchAll(/^always: (.+)$/gm)].flatMap(match => match[1].split(', '))
    if (!listed.length) throw new Error(`${state}: missing always: reading list`)
    // Routing in SKILL.md loads the reader rule for every state.
    const names = ['reader.md', ...listed]
    if (names.length !== new Set(names).size) throw new Error(`${state}: duplicate reference`)
    totals[state] = names.reduce((sum, name) => sum + statSync(join(references, name)).size, 0)
  }
  return totals
}

const budgetReport = (totals, limits = STATE_LIMITS) =>
  Object.entries(totals).map(([state, total]) => `${state} ${(total / 1000).toFixed(1)}/${limits[state] / 1000} KB`).join(', ')
const exceedsBudget = (totals, limits = STATE_LIMITS) =>
  Object.entries(totals).some(([state, total]) => total > limits[state])

function budgetSelfCheck() {
  const root = mkdtempSync(join(tmpdir(), 'bakers-skill-size-'))
  try {
    const references = join(root, 'bb-workflow/references')
    mkdirSync(references, { recursive: true })
    writeFileSync(join(references, 'plan.md'), 'always: payload.md\nif recovery: unused.md\nalways: tail.md\n')
    writeFileSync(join(references, 'tail.md'), 'x')
    writeFileSync(join(references, 'reader.md'), 'rule')
    writeFileSync(join(references, 'payload.md'), 'x'.repeat(12001))
    const totals = stateBudgets(root, { plan: 12000 })
    assert.deepEqual(totals, { plan: 12006 })
    assert.ok(exceedsBudget(totals, { plan: 12000 }))
    assert.ok(!exceedsBudget({ plan: 12000 }, { plan: 12000 }))
    assert.equal(budgetReport(totals, { plan: 12000 }), 'plan 12.0/12 KB')
  } finally {
    rmSync(root, { recursive: true, force: true })
  }
}

const root = fileURLToPath(new URL('../../.claude/skills/bakers-build/skills', import.meta.url))
budgetSelfCheck()
const failures = violations(root)
const totals = stateBudgets(root)
const overBudget = exceedsBudget(totals)
console.log((overBudget ? 'FAIL ' : 'PASS ') + budgetReport(totals))
for (const [path, count] of failures) console.log(`FAIL ${relative(root, path)}: ${count} words (maximum ${LIMIT})`)
if (failures.length || overBudget) process.exitCode = 1
else console.log(`PASS ${skillFiles(root).length} skills and ${referenceFiles(root).length} frame references contain at most ${LIMIT} words`)
