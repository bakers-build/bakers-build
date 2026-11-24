# Hero Loop · Git-Graph Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A silent, looping, about 19 s hero video, built as a Claude video (Motion film in claude.ai), that shows a ticket running as a worktree through calibrated stations and ends by pulling back to many parallel worktrees.

**Architecture:** The artwork is drawn as vectors in Figma (file `sr31HfHNWbCeNsxvXbt4wv`, page "Video" 772:868) and exported as SVG. The film is a new Motion artifact whose scenes are HTML, CSS and inline SVG in Motion's player; its store is written only through the `ArtifactData` tool, following the Motion type's own pages. The owner exports the MP4 from the film page; the repository receives the re-encoded files and the poster.

**Tech Stack:** Figma Plugin API (`use_figma`), Artifact tool (Motion type) and `ArtifactData`, `ffmpeg` via the `ffmpeg-static` npm package (no system ffmpeg or Homebrew on this machine).

**Spec:** `docs/decisions/hero-video.md`

## Global Constraints

- English for every on-screen string, file and commit (`docs/bakers/conventions.md`).
- Length about 19 s, at most 20 s; seamless loop; scene 06 fades back into scene 01; no scene under 1 s; nothing flashes more than three times a second.
- 16:9, 1280×720.
- Colours: flour `#F5EBDA`, paper `#FFFDF8`, rye `#2B2116`, rye-2 `#5A4A38`, muted `#6E5D49`, butter `#F3CE3A` = waits for you, lime `#BFE07A` = good, rose `#F4AFC0` unused in the happy path, crust `#B8692E` graphics only.
- Type: Bricolage Grotesque Bold (scene lines, claim), Spline Sans (UI), Spline Sans Mono (graph labels, ticket IDs, terminal, states).
- Figures: isometric 30°, one rye stroke, paper fill, two small equal eyes, short smile, few spark strokes, at most one accent; never as detailed as 871:1118.
- People only as avatars with a cursor: PM approves the plan (02); the developer confirms build, review and merge (03 to 05).
- Every oven and scale carries the same calibration seal: paper, rye ring, tiny check, no accent colour.
- On-screen lines, verbatim: "You file a ticket." · "Agents plan. You approve." · "Agents build in a worktree." · "A second agent reviews." · "You merge. It ships." · "One PM. One dev. Many worktrees." · "A ticket-based AI software factory."
- Exported files: at most 1.5 MB per 720p file, in `docs/public/landing/`.
- Commits follow the branch's existing pattern `docs(brand): <subject>` plus the `Co-Authored-By` line; there is no ticket, so no `ref:` trailer.

## Review Focus

- Narrow embed: at about 360 px wide the scene lines and the claim must still be readable; checked on a still scaled to 360 px in Task 1 and on the film in Task 4.
- Loop seam: the last frame of 06 and the first frame of 01 must match, so the loop shows no jump; checked in Task 4.
- Reduced motion: the poster alone must tell the story (scene 06 with claim); checked in Task 5.
- Colour shift after encoding: flour inside the card must not band or shift visibly; checked in Task 5 by comparing a frame against the film still.
- Developer avatar recognition: the developer's avatar must read as the same person in 03 to 05 and in 06; checked in Task 4.

---

### Task 1: Vector figures and the scene 02 still (owner gate)

**Files:**
- Figma: new section "Hero-Loop · Vektor-Figuren (Entwurf <date>)" on page "Video", next to section 874:1118.
- Create: `.impeccable/mocks/hero-loop/svg/{scale,oven,magnifier,slice,seal,avatar-pm,avatar-dev,cursor}.svg`

**Interfaces:**
- Consumes: the vector oven group 876:1147 and the raster drafts in 874:1118 (geometry and placement).
- Produces: one SVG per figure, each in its own isometric frame with named layers that later tasks animate: `scale/needle`, `scale/ticket`, `oven/led`, `oven/steam-1..3`, `magnifier/lens`, `magnifier/check`, `slice/flag`, `seal`.

- [ ] **Step 1:** Load the `figma:figma-use` and `figma:figma-generate-design` skills; read the Figma memory notes (never touch existing screens; drafts on their own section).
- [ ] **Step 2:** Duplicate scene 874:1119 into the new section; redraw scale, magnifier and slice as vectors in the oven's geometry (same `F(t,s,z)` isometric mapping, stroke 3.5, paper fill), replacing the raster layers; add the seal on the scale and the oven; add PM and developer avatars (initials in a circle, two distinct neutral fills from the palette) each with a cursor.
- [ ] **Step 3:** Verify: screenshot the scene at 1280 px and a copy scaled to 360 px wide; expected: every figure reads as its tool, the seal is visible at 1280 px, the scene line "Agents plan. You approve." is legible at 360 px.
- [ ] **Step 4:** Export each figure as SVG into `.impeccable/mocks/hero-loop/svg/`; verify each file opens and keeps the named layers (`grep -c 'id="' <file>` > 0).
- [ ] **Step 5:** Show the owner the scene 02 still. **Stop until the owner approves the figures.**
- [ ] **Step 6:** Commit.

```bash
git add .impeccable/mocks/hero-loop/svg docs/decisions/hero-video.md docs/superpowers/plans/2026-11-24-hero-loop-git-graph.md
git commit -m "docs(brand): add the vector figures and plan for the git-graph hero loop"
```

### Task 2: Create the film and its rough cut

**Files:**
- Create: Motion artifact "bakers.build Hero Loop · Git-Graph" (claude.ai; the film of 2026-11-10 stays untouched).

**Interfaces:**
- Consumes: the SVGs from Task 1.
- Produces: the film `url`; store documents `film/meta`, `modules/scenes.json` (six scenes, ids `ticket`, `plan`, `build`, `review`, `merge`, `pullback`), `modules/base.css` with the palette as CSS custom properties `--flour --paper --rye --rye-2 --muted --butter --lime --rose --crust`, and `modules/shared.js` starting `window.W` with the floor, the graph and the figure SVGs as reusable builders.

- [ ] **Step 1:** `Artifact` `action:"quickstart"`, `intent:"other"`; create the film from the Motion type as its result says, title "bakers.build Hero Loop · Git-Graph", 16:9.
- [ ] **Step 2:** Read the type's pages the type instructions name, in order (questions.md first, then rough-cut.md, finalize.md, motion.md, film-api.md, design-systems.md if a design system is offered). Answer Style, Colors and Length from the spec without asking (the spec settles all three) and state the picks in one line.
- [ ] **Step 3:** Write the rough cut in one `batch` as rough-cut.md describes, with the six scene ids and the guide times 0–3, 3–6, 6–10, 10–12, 12–14, 14–19 s.
- [ ] **Step 4:** Write `modules/shared.js` and `modules/base.css` in one `batch`; upload the fonts and SVGs as the type's asset rules say.
- [ ] **Step 5:** Verify: the film page opens and plays six placeholder scenes summing to 19 s.

### Task 3: Scenes 01 to 05, the single worktree

**Files:**
- Create: `modules/scene-ticket.js`, `scene-plan.js`, `scene-build.js`, `scene-review.js`, `scene-merge.js` in the film store (one `set` each, in film order).

**Interfaces:**
- Consumes: `window.W` builders and CSS variables from Task 2.
- Produces: an end state of scene 05 (worktree merged, all commits lime, slice at the merge) that scene 06 starts from.

- [ ] **Step 1:** Scene 01: `main` across the floor, devices pale; PM avatar and cursor drop "BB-142 · Events page"; worktree `bb-142-events-page` branches off; line "You file a ticket."
- [ ] **Step 2:** Scene 02: ticket at the scale, needle settles, seal stamps on; PM cursor clicks butter "Approve plan"; plan commit butter → lime; line "Agents plan. You approve."
- [ ] **Step 3:** Scene 03: ticket into the tunnel oven, LED butter, steam; terminal card `$ bakers build BB-142` / `24/24 passed`; ticket out of the opening; developer avatar and cursor enter, click "Confirm result"; build commit lime; line "Agents build in a worktree."
- [ ] **Step 4:** Scene 04: magnifier tilts over the review commit, check; developer clicks "Confirm verdict"; line "A second agent reviews."
- [ ] **Step 5:** Scene 05: developer clicks "Merge"; worktree merges into `main`; slice with flag at the merge, sparkle; all commits lime; line "You merge. It ships."
- [ ] **Step 6:** Verify: scrub the film; expected: each line on screen at least 1.2 s, each click before its colour change, the branch visibly runs out of the oven opening.

### Task 4: Scene 06, the pull-back, and the loop

**Files:**
- Create: `modules/scene-pullback.js`; Modify: `modules/scenes.json` (`"stage":"final"`).

**Interfaces:**
- Consumes: the end state of scene 05.
- Produces: the finished film.

- [ ] **Step 1:** Camera pulls back; PM drops three more tickets onto `main`; four worktrees in total, each with its own sealed scale and oven, magnifier and slice, at different stages (planning, baking, reviewing, merged); the developer's single cursor jumps between them and approves twice; no labels apart from `main`.
- [ ] **Step 2:** Line "One PM. One dev. Many worktrees.", then the claim "A ticket-based AI software factory."; fade so the last frame equals the first frame of scene 01. Move time from scenes 01 to 03 into 06 if the two lines cannot each hold 1.5 s.
- [ ] **Step 3:** Write the final `scenes.json` with the total at most 20 s; no score (the spec has no music).
- [ ] **Step 4:** Verify against the Review Focus: loop seam has no jump; developer avatar identical in 03 to 05 and 06; on a 360 px wide view the lines are readable; total length ≤ 20 s.
- [ ] **Step 5:** Hand the film link to the owner for review and for Export (MP4) from the film page.

### Task 5: Encode, poster and commit

**Files:**
- Create: `docs/public/landing/hero-loop-720.mp4`, `docs/public/landing/hero-loop-720.webm`, `docs/public/landing/hero-loop-poster.jpg`

**Interfaces:**
- Consumes: the MP4 the owner exported in Task 4.
- Produces: the files the landing-page embed ticket (deferred) will use.

- [ ] **Step 1:** In the scratchpad, `npm i ffmpeg-static`; take the binary path from `node -p "require('ffmpeg-static')"`.
- [ ] **Step 2:** Encode H.264 (`-c:v libx264 -crf 28 -preset slow -pix_fmt yuv420p -movflags +faststart -an`, 1280×720) and WebM (`-c:v libvpx-vp9 -crf 38 -b:v 0 -an`); raise CRF until each file is ≤ 1.5 MB.
- [ ] **Step 3:** Cut the poster from scene 06 with the claim visible (`-ss <time> -frames:v 1 -q:v 3`).
- [ ] **Step 4:** Verify: `ls -l` shows each video ≤ 1,572,864 bytes; a frame from the MP4 next to the film still shows no visible flour shift or banding; the poster alone shows the worktrees and the claim.
- [ ] **Step 5:** Add the accessible label to `docs/decisions/hero-video.md` under Constraints › Accessibility, verbatim: "A ticket branches off main as a worktree, agents plan, build and review it at calibrated stations while a person approves each step, it merges back, and one PM and one developer run many worktrees in parallel."
- [ ] **Step 6:** Commit.

```bash
git add docs/public/landing/hero-loop-720.mp4 docs/public/landing/hero-loop-720.webm docs/public/landing/hero-loop-poster.jpg docs/decisions/hero-video.md
git commit -m "docs(brand): add the git-graph hero loop video and poster"
```
