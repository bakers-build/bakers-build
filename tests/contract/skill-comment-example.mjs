// node tests/contract/skill-comment-example.mjs
// Execute the documented tool-arguments writer; the Markdown body must arrive byte for byte.
import assert from 'node:assert/strict'
import { spawnSync } from 'node:child_process'
import { existsSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { fileURLToPath } from 'node:url'

const skill = fileURLToPath(new URL('../../.claude/skills/bakers-build/skills/bb-workflow/references/tools.md', import.meta.url))
const source = readFileSync(process.env.COMMENT_SKILL ?? skill, 'utf8')
const command = source.match(/\(`(jq -n --rawfile body <file\.md> [^`]*)`\)/)?.[1]
assert.ok(command, 'tools.md documents no `jq -n --rawfile body <file.md> …` writer')
const ticket = '2070d433-6bf3-4beb-883c-cbc0f33711c8'
const content = '---\n- Grüße "quoted" `literal` $(touch SHOULD_NOT_EXIST)\n\n'
const tmp = mkdtempSync(join(tmpdir(), 'bakers-comment-example-'))
try {
  const body = join(tmp, 'body.md')
  const argv = command.replaceAll('<file.md>', () => body).replaceAll('<ticket>', ticket)
  for (const name of ['absent-file', 'literal']) {
    if (name === 'literal') writeFileSync(body, content)
    const result = spawnSync('bash', ['-eu', '-c', argv], { cwd: tmp, encoding: 'utf8' })
    if (name === 'literal') {
      assert.equal(result.status, 0, result.stderr)
      assert.deepEqual(JSON.parse(result.stdout), { ticket, type: 'plan', body: content })
      assert.ok(!existsSync(join(tmp, 'SHOULD_NOT_EXIST')), 'the body was executed')
    } else {
      assert.ok(result.status !== 0 && !result.stdout, name)
    }
    console.log('PASS', name)
  }
} finally {
  rmSync(tmp, { recursive: true, force: true })
}
