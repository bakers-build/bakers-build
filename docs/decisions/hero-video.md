# Hero video for the landing page

Status: design draft, updated 2026-11-24; replaces the storyboard of 2026-11-10. Figma file `sr31HfHNWbCeNsxvXbt4wv`, page "Video" (772:868):

- Look and figures: section "Git-Graph · isometrische Figuren, Straße durch den Ofen (Entwurf 24.11.)" (874:1118). Scene 02 there is the reference frame for the whole loop.
- Figure style reference: the first agent figures (324:123), reduced line style.
- Earlier storyboards, kept for history: v1 (775:795), v5 "Eine Straße, ein Ticket" (845:1117), the style comparison (850:1117).

## Intent

A short silent loop below the landing page hero shows how bakers.build works: "A ticket-based AI software factory." A ticket becomes a worktree that branches off `main`, agents plan, build and review it at calibrated stations, a person approves at every station, and the worktree merges back. Then the camera pulls back: one PM fills many worktrees, and one developer works many of them in parallel.

The first reader is the technology lead of an agency (owner, 2026-11-24). They know branches, worktrees and merges, so the git vocabulary stays visible. They should understand the flow in one viewing, without sound.

## Goals

- Readable in one viewing without sound: every scene carries one short English line of on-screen text.
- The flow is the git graph itself: the worktree branches off `main`, each station is a commit on it, the end is the merge back into `main`.
- A person decides at every station: an avatar with a cursor clicks a butter-coloured approve button.
- Parallel work is obvious at the end: one PM fills several worktrees, and one developer works several of them at the same time, each worktree at a different stage.
- Everything is calibrated: every oven and every scale carries the same calibration seal, in the single worktree and in every worktree of the pull-back.
- It looks like bakers.build: corporate design colours and type, the reduced figures as accents on an isometric floor.

## Non-goals

- No voiceover, no music, no German version for now.
- No real product screenshots, no real Slack, Teams or GitHub logos, no customer names.
- Not a product demo or tutorial; existing customers get the system explained live.

## Anti-goals

It fails, even if it plays, when it:

- looks like a dark, cosmic AI hero with purple glow or glossy 3D;
- turns the figures cute or kawaii, or lets them dominate;
- drowns in detail: the figures stay as reduced as the first figures (324:123), never as detailed as the bakery-tool draft of 2026-11-24 (871:1118, "viel zu detailliert", owner);
- shows people as drawn figures: people appear only as avatars with a cursor;
- needs sound or a second viewing to be understood;
- runs longer than about 20 seconds or makes the hero noticeably slower to load.

## Constraints

- **Length and loop:** about 19 s, at most 20 s, seamless loop, autoplay, muted, `playsinline`. Scene 06 fades back into scene 01.
- **Placement:** below the hero, centred, across the full content width (owner, 2026-11-10).
- **Format:** 16:9, 1280×720 as the working size.
- **Accessibility:** under `prefers-reduced-motion` a static poster replaces the video; the video has an accessible label that states the flow in one sentence.
- **Colours:** flour `#F5EBDA` ground, paper `#FFFDF8` figure and card fills, rye `#2B2116` lines and text, rye-2 `#5A4A38`, muted `#6E5D49`, butter `#F3CE3A` = waits for you (approve buttons, the commit in progress, the oven's status LED), lime `#BFE07A` = good (done commits, checks), rose `#F4AFC0` = review and sent back (not used in the happy path), crust `#B8692E` graphics only.
- **Type:** Bricolage Grotesque Bold for the scene lines and the claim, Spline Sans for UI text, Spline Sans Mono for graph labels, ticket IDs, the terminal and states.
- **Floor and graph:** isometric floor with the 30° grid; `main` and the worktree branch as thick rye lines; commits as circles (white = to come, butter = in progress, lime = done), as in 874:1118.
- **Figures:** isometric, reduced line style: one rye stroke, paper fill, two small equal eyes, a short smile, a few spark strokes, at most one accent.
  - Scale = Plan, oven = Build, magnifier = Review, sandwich-loaf slice with a small branch flag = Ship.
  - The oven is a tunnel oven on the branch's 30° axis: the branch runs in at the back and visibly out of the opening at the front (vector, 876:1147).
  - The magnifier is handheld and hovers over the review commit; no stand.
  - Scale, magnifier and slice are raster drafts in 874:1118 and are redrawn as vectors in the same geometry, because their parts move (needle, lens tilt, flag).
- **Calibration seal:** a small round seal on every oven and every scale, the same everywhere.
- **People:** only avatars with a cursor: the PM and one developer, two distinct neutral avatars, no real faces or names.

## Storyboard

| # | Time | What happens | On-screen line |
|---|---|---|---|
| 01 | 0:00–0:03 | `main` runs across the floor, the devices stand still and pale. The PM's avatar and cursor drop ticket "BB-142 · Events page" onto `main`; a worktree branches off, labelled `bb-142-events-page`. | You file a ticket. |
| 02 | 0:03–0:06 | The ticket reaches the scale; the needle settles, the calibration seal stamps onto the scale. The PM's cursor clicks "Approve plan"; the plan commit turns lime. | Agents plan. You approve. |
| 03 | 0:06–0:10 | The ticket runs into the tunnel oven, the LED is butter, steam rises; a short terminal card shows `$ bakers build BB-142` and `24/24 passed`. The ticket comes out of the opening; the developer's avatar and cursor come in and click "Confirm result"; the build commit turns lime. | Agents build in a worktree. |
| 04 | 0:10–0:12 | The magnifier tilts down over the review commit, a check appears; the developer's cursor clicks "Confirm verdict". | A second agent reviews. |
| 05 | 0:12–0:14 | The developer's cursor clicks "Merge"; the worktree merges back into `main`; the slice with its flag stands at the merge with a small sparkle; all commits are lime. | You merge. It ships. |
| 06 | 0:14–0:19 | The camera pulls back. The PM drops more tickets onto `main`; three or four parallel worktrees branch off, each with its own calibrated scale, oven, magnifier and slice, each at a different stage. The developer's single avatar and cursor jump between them and approve here and there. The claim appears; soft fade back to 01. | One PM. One dev. Many worktrees. Then: A ticket-based AI software factory. |

## Approaches

- **A · Remotion in this repository:** React code, tokens and fonts used directly, re-rendered on change, MP4, WebM and poster in one step. Costs a company licence and a render for every look.
- **B · Motion film in claude.ai (picked by the owner, 2026-11-24):** HTML, CSS and SVG scenes in Motion's player, a shareable link for review, export to MP4. Fastest to iterate and to show; the film lives outside the repository, and the size budget and poster are handled when the exported file is embedded.
- **C · Animation in Figma:** everything stays where the figures live, the owner can edit by hand; the pull-back with several worktrees at different stages is laborious there and hard to change.

## Decided

- Silent hero loop with on-screen text, English, about 19 s (owner, 2026-11-10).
- A person confirms the result at every station, including Build (owner, 2026-11-10).
- Claim "A ticket-based AI software factory." (owner, 2026-11-10; written with a hyphen).
- First reader: technology leads of agencies; the git vocabulary stays visible (owner, 2026-11-24).
- The git graph is the road; figures are isometric on the floor; the branch runs through the oven (owner, 2026-11-24).
- Reduced figure style as in 324:123 (owner, 2026-11-24).
- People only as avatars with a cursor (owner, 2026-11-24).
- The end pulls back to show one PM filling several worktrees and one developer working several in parallel (owner, 2026-11-24).
- Every oven and every scale is calibrated (owner, 2026-11-24).
- Who approves: the PM approves the plan (scene 02); the developer confirms build, review and merge (scenes 03 to 05), so the developer's avatar is known before the pull-back (owner, 2026-11-24).
- Engine: a Motion film in claude.ai (owner, 2026-11-24). This settles the earlier open question of Remotion versus own HTML/CSS/SVG.

## Builder's calls (Claude's, not agreed by the owner)

- A new Motion film, "bakers.build Hero Loop · Git-Graph"; the film of 2026-11-10 stays untouched.
- The graph labels (`plan`, `build`, `review`, `merge`) replace the station bar of the earlier storyboard, because the graph already shows the order.
- The bakers bot (order pad) does not appear; the loop starts with the ticket, because the chat scene would cost three seconds the pull-back needs.
- The figures are drawn as vectors in Figma first and taken into the film as SVG, so Figma stays the source of the artwork.
- The calibration seal is a small round paper seal with a rye ring and a tiny check; it uses no accent colour, so butter and lime keep their meaning.
- The exported MP4 is re-encoded to H.264 and WebM and the poster (a frame from scene 06) is cut when the video is embedded; the targets stay at most 1.5 MB per 720p file, and the files go to `docs/public/landing/`.

- The scene times in the storyboard are a guide, not fixed: time may move between scenes within the 20 s limit, preferably from scenes 01 to 03 into scene 06, so the pull-back and its two lines can be read in one viewing.
- No separate mobile cut. Text is designed to stay legible when the 1280×720 film is shown at about 360 px wide: scene lines and the claim large, graph labels only where they carry meaning, the pull-back without labels apart from `main`.
- The film is a framed card with rounded corners and a rye border, as in 874:1118, not a borderless area blending into the page, so compression colour shifts cannot show a visible edge.
- Artwork comes first: Claude draws the vector scale, magnifier and slice in Figma next to the vector oven, and the owner sees one still of scene 02 before any animation is built.

## Left to the builder

Easing, exact frame timing within each scene, the camera move of the pull-back, the number of parallel worktrees (three or four), cursor paths, the terminal lines and the transition back to scene 01.

## Deferred (owner, 2026-11-10)

- Who embeds it in the landing page (BAKERS-74, open PR #29) and in which ticket.
- A German version for `/de/`.
- Switching the landing page's Ship figure from the bun to the slice.
