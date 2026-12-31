// node tests/contract/skill-tools.mjs [<skills-directory>]
// Named tracker tools exist in Drupal; skills use the shared discovery transport.
import assert from 'node:assert/strict'
import { existsSync, readdirSync, readFileSync } from 'node:fs'
import { join, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

const repo = fileURLToPath(new URL('../../', import.meta.url))
const REFERENCE = 'bb-workflow/references/tools.md'
// Hidden compatibility is executable but never a maintained skill transport, and
// neither is generic entity CRUD; the bare word dropsh stays legal for the library.
const RETIRED_CALL = new RegExp([
  String.raw`\bbakers(?:-conductor)?\s+(?:--[\w-]+(?:[= ]\S+)?\s+)*dropsh\b`,
  String.raw`\bdropsh\s+(?:--[\w-]+(?:[= ]\S+)?\s+)*(?:read|search|create|update|delete|schema)\b`,
  String.raw`--(?:fields|label_names|bundle)\b`,
  String.raw`\bbb_[a-z_]+/bb_[a-z_]+/`,
  String.raw`/api/time\b`,
].join('|'))
const TOOL = /\bbakers_[a-z_]+\b/g
// Entry points reach a ticket only through `link(…, save: true)`; the conductor refuses them in links_add.
const HAND_ENTRY_LINK = /(?=.*\blinks_add\b)(?=.*(?:entry point|login|preview|persona))/i

function violations(skills, modules) {
  const served = new Set()
  for (const module of readdirSync(modules)) {
    const tools = join(modules, module, 'src/Plugin/tool/Tool')
    if (!existsSync(tools)) continue
    for (const file of readdirSync(tools).filter(name => name.endsWith('.php'))) {
      for (const [, id] of readFileSync(join(tools, file), 'utf8').matchAll(/^\s+id: '(bakers_[a-z_]+)'/gm)) served.add(id)
    }
  }
  const errors = []
  for (const rel of readdirSync(skills, { recursive: true }).filter(name => name.endsWith('.md')).sort()) {
    for (const [index, line] of readFileSync(join(skills, rel), 'utf8').split('\n').entries()) {
      const at = `${rel}:${index + 1}`
      if (RETIRED_CALL.test(line)) errors.push(`${at}: teaches the retired shell or /api/time instead of tools/auth`)
      if (/`bakers tools\b|\bbakers tools\s+(?:tool_api__|<|--)/.test(line) && rel !== REFERENCE) {
        errors.push(`${at}: shows the tool transport; only ${REFERENCE} does`)
      }
      if (HAND_ENTRY_LINK.test(line)) errors.push(`${at}: writes an entry point with links_add; request it with link(…, save: true)`)
      for (const [name] of line.matchAll(TOOL)) if (!served.has(name)) errors.push(`${at}: ${name} is not a Drupal tool`)
    }
  }
  return { served, errors }
}

for (const command of ['bakers dropsh tool', 'bakers-conductor dropsh delete',
  'bakers --connection work dropsh read', 'bakers --connection=work dropsh create --fields',
  'bakers dropsh update --label_names', 'dropsh --format md search bb_ticket',
  'run `dropsh delete` on it', 'list it with --bundle bb_ticket', 'pass --fields title',
  'set --label_names ready', 'GET bb_ticket/bb_ticket/<uuid>', 'call /api/time']) {
  assert.match(command, RETIRED_CALL)
}
for (const command of ['bakers tools tool_api__bakers_ticket_read', 'bakers auth status', '@bakers-build/addon-dropsh',
  'bakers tools tool_api__bakers_ticket_update --data @f.json', 'the dropsh library',
  'a bb_ticket entity', '@dropsh/plugin-oauth2']) {
  assert.doesNotMatch(command, RETIRED_CALL)
}
for (const line of ['Write each of its entry points as a ticket link (`links_add`), titled with the persona label',
  'store the login with `links_add`', 'links_add the Preview URL']) {
  assert.match(line, HAND_ENTRY_LINK)
}
for (const line of ['Else `bakers_ticket_update` with ticket/`links_add` and **no state**.',
  'request each entry point with `link(…, save: true)`']) {
  assert.doesNotMatch(line, HAND_ENTRY_LINK)
}
const skills = resolve(process.argv[2] ?? join(repo, '.claude/skills/bakers-build/skills'))
const { served, errors } = violations(skills, join(repo, 'web/modules/custom'))
for (const error of errors) console.log(`FAIL ${error}`)
if (errors.length) process.exitCode = 1
else console.log(`PASS tool names checked against ${served.size} served definitions; no skill teaches the retired shell, generic CRUD or /api/time`)
