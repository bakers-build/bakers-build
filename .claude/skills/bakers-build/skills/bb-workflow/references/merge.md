# Merge the MR (gated)

Parent only, at explicitly authorized done. Use [forge](forge.md); no tests/comments/state writes here.

## Input

**Required:** the calling ticket's `identifier` field, verbatim in canonical casing.
Resolved MR link and explicit merge authorization, obtained or reused by the caller.
Never construct a project prefix: `SHOP-42` becomes `ref:SHOP-42`.
Supply [remote base check](prior-art-build.md) context.

## Gates (each a hard block on `done`)

1. Resolvable MR link present. Its title is a Conventional Commits subject; invalid title blocks with a conforming retitle.
2. **Pipeline green:** latest MR pipeline succeeded, including required manual jobs.
   Red, running or pending required jobs block. For GitHub, require checks at the expected head;
   skipped required checks also block. With forge tools: `forge_checks` `overall` is `success`;
   `no_required_checks` blocks, except on a head with zero checks (`checks` empty, also with
   `all_runs`) once a person passed [`no-checks`](gates.md) for its current SHA; a ship stays
   blocked. Ask naming that SHA, cite the answer under `### Gates`, then pass the SHA to
   `forge_merge` as `approved_without_checks`. A new head needs a new answer.
   A row's `conclusion` tells `cancelled`/`timed_out` from failure;
   superseded runs are left out unless `all_runs`.
3. **No person's check open**, under every label: each `PARTIAL` criterion's missing check has a
   person's reported result, or a yes to a decision that asked them to do the check before answering.
   A plan approval, or an acceptance that only announced the check, is neither. Either
   holds only at this head, or when no later change can affect the check. A reported failure makes
   the criterion `FAIL`. Open: return `blocked` with the check as that person's task.
4. No merge conflict; MR mergeable against its target.
   Verify the MR target equals the ticket's resolved `base_branch`; a target mismatch blocks.
   After these preconditions and source-branch safety checks, immediately before the merge mutation,
   run the [remote base check](prior-art-build.md).
   `prior_art_hit` or an unresolved check error returns `blocked`.
5. Merge succeeds; verify the MR reports merged and its target advanced.

Report the first failure and remedy. The caller must not transition on `blocked`.

Return merged or blocked with first failure/remedy and check evidence; an unreached base check is
not_run. For stable promotion use project method/parent/tree rules; never squash when the release is
identified by the second parent; report cleanup failure separately,
never repeat a successful merge for cleanup. Without tools read [merge fallback](merge-fallback.md).

## Caller handoff

Before final transition append check evidence to typed handoff, preserving prior verdict/evidence, and
publish the [done outtake](outtake/done.md) as `summary`. On prior_art_hit stop for a decision. State restriction leaves check not_run.
