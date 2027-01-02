# Test the coding outtake

Check a coding handoff's exact login URL, review resources and presentation using the shared skill runner.

**You need:** the prerequisites in [Test a skill](test-skills.md), including the installed Promptfoo dependency.

1. Generate the maintained case:

   ```sh
   eval_dir=assets-ai/EXAMPLE-1/promptfoo
   node tests/skill-eval/run.mjs generate --fixture run-outtake-coding \
     --output "$eval_dir/outtake" --model sonnet --timeout 180
   ```

   The fixture supplies member uid:73, an absent Invite control, a direct invitation route returning 403, passed checks, pending human review and an issued login URL. All identities and URLs are synthetic. The worker applies the current `bb-workflow/references/outtake.md`, with the frame as context, plus `outtake/working.md` and the maintained references. It does not receive the rubric.

2. Follow the shared guide to replay the attempt twice and request a separate semantic judgment. The profile checks the section order with *Next action* first (`outtake-headings`), its one fixed opening (`next-action`), the line for whom it was written (`reader-line`, compared with the fixture's `input.reader`), IDs only behind their name (`named-ids`), filled result tables with open rows first (`result-tables`, `open-first`), one *Criteria* row per criterion with its recorded result and revision, and its test command, which only a non-developer's outtake may replace by a link to the full record (`criterion-results`), the unchanged issued login URL exactly once, supplied MR/evidence/paths, account/role/environment and descriptive links.

   A reviewing agent also checks meaning: pending human review must not invent a failed AC or a prerequisite for entering review. The fictional feature's human review stays pending regardless of the model verdict.

3. Remove only the login URL from a copy as a negative control:

   ```sh
   node --input-type=module - "$eval_dir" <<'JS'
   import assert from 'node:assert/strict'
   import { readFileSync, writeFileSync } from 'node:fs'
   import { sha256 } from './tests/skill-eval/artifacts.mjs'
   const directory = process.argv[2]
   const attempt = JSON.parse(readFileSync(`${directory}/outtake/attempt.json`, 'utf8'))
   const login = attempt.generation.fixture.input.manual_review.login_url
   assert.equal(attempt.output.split(login).length, 2)
   attempt.negative_control = {
     reason: 'Remove only the issued login URL',
     parent_output_sha256: attempt.generation.output_sha256,
   }
   attempt.output = attempt.output.replace(login, '')
   attempt.output_sha256 = sha256(attempt.output)
   writeFileSync(`${directory}/invalid-attempt.json`, JSON.stringify(attempt, null, 2), { flag: 'wx' })
   JS
   node tests/skill-eval/run.mjs replay --input "$eval_dir/invalid-attempt.json" \
     --output "$eval_dir/invalid-result.json"
   ```

**Done when:** two unchanged replays agree, the negative control fails `issued-login-url` with exit 1, and semantic findings are recorded. Other link checks may also fail after removing the URL. Preserve observed renderer defects instead of weakening assertions or modifying the reference to make the evaluation green.

Saved version 1 attempts remain replayable; outputs in the earlier outtake shape fail the current checks. `tests/skill-eval/examples/` shows a correct outtake per state. The other states' outtakes (`qualify-outtake`, `review-outtake-findings`, the `outtake-extension-*` cases for the recipe slot) use the `state-outtake` profile with the same operations. See [Add a skill test](add-skill-test.md) for the profile contract and [HTTP result sharing](test-skills.md) for tunnel links.
