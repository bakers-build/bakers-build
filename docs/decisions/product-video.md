# Product video, second cut

Status: film built 2026-12-03, not yet reviewed by the owner. It replaces the cut of 2026-11-26 (Motion film "bakers.build Product Video", 21 scenes, 2:43), which stays untouched.

Sources:

- Storyboard: Figma file `sr31HfHNWbCeNsxvXbt4wv`, page "Product Video" (883:1123), frame "Storyboard v3 · Manuskript v2 (Entwurf 27.11.)" (918:788). Shot numbers below (H.1, 1.1 to 4.2) are the storyboard's.
- Script: Google Doc "bakers Product Video Manuskript", section v2.
- Voice: `christian-bakers-build-product-video-261201.mp3` in the Drive folder "Audio" next to the script. 122.7 s, mono, the script v2 word for word.

State of the build (2026-12-03):

- Film: Motion film "bakers.build Product Video · Cut 2", https://claude.ai/artifact/NRE5teKDsh2FsRTXbP4kL7, 10 scenes, 124.2 s, 1920×1080, 25 fps. All beat times and the subtitle cues are in the film's `modules/shared.js` (`W.B`, `W.CAPS`).
- The film is silent: Motion takes no audio recording. The owner exports the MP4 from the film page, and the voice is muxed under it locally (`ffmpeg -i film.mp4 -i voice.mp3 -c:v copy -c:a aac -shortest`, via the `ffmpeg-static` npm package).
- Subtitles as a caption track: [product-video.en.vtt](product-video.en.vtt), 36 cues, the same lines and times as in the film.
- Not done yet: the owner's review of the film, the export, the mux and the sync check.

## Third cut (2026-12-04, draft, not yet reviewed by the owner)

The owner was not happy with the second cut: its hook shows a ticket table that is not the app, and the first cut's app surface was closer to the real one. Christian can re-record, so the script changed. The rest of this document still describes the second cut.

- Film: Motion film "bakers.build Product Video · Cut 3", https://claude.ai/artifact/LUPWMhzmhEhkWj9LSViS5a, a duplicate of Cut 2 rebuilt in claude.ai. 15 scenes, 2:53, silent, burned-in captions. Cut 1 and Cut 2 are untouched.
- Script: Google Doc "bakers Product Video Manuskript", tab "v3" (15 spoken lines, 391 words). It restores everything v2 said and puts a problem statement and "the line" in front.
- Storyboard: same Figma page, frame "Storyboard v4 · Problem zuerst, Ticket auf der Linie (Entwurf 04.12.)" (1059:788), shots P.1 to E.2.
- Structure: problem first (code written in minutes, waiting days for review), then one guiding picture, the line `qualification → plan → working → review → done` with butter "you" marks where a ticket waits for a person. The line stays on screen as a station bar above every app and terminal shot and replaces the chapter rail. The app is a window in the real app's cool grey and indigo; Herdr stays a dark terminal. Ticket settings (recipe, labels, route, conductor) are shown as changes to the line. The film closes on "what you control, plus your own".
- Timing is estimated at 2.6 words per second with 0.6 s between lines. Line times are in `W.LINES` in the film's `shared.js`, scene lengths in `scenes.json`.
- Voice: none yet. The recording of 2026-12-01 speaks script v2 and does not fit. Christian records v3; then the line times and scene lengths are set to the recording, the owner exports the MP4, and the voice is muxed under it as for Cut 2.

Open on the third cut:

- The owner's review. Only four stills were checked after the rebuild; the weeks-grid problem scene was not seen.
- The station bar replacing the chapter rail is Claude's call, not agreed.
- Invented and to be confirmed: "4 min" and "9 days" in the problem scene, the provider chips ("provider B/C/D") in the route scene, extra ticket keys and titles, two "verified when" lines in the ticket dialog. The app, Herdr and bakery screens are drawn from a description, not taken from the Figma screens.
- The speaker shots still use the old clip as a placeholder.
- [product-video.en.vtt](product-video.en.vtt) still holds the second cut's cues.

## Intent

A two-minute product video that explains bakers.build to an agency's technology lead: you create a ticket, an AI worker runs it by your team's rules, twenty tickets run in parallel, and you step in wherever you want. Christian Wiedemann speaks; the picture shows what he is talking about, one focus at a time.

This cut is built on the audio recording. Christian's video does not exist yet. When it arrives it replaces the still in the speaker field and carries the sound.

## Goals

- Every picture is cut to the recording, to the word where a picture lands on a word.
- One example runs through the film: the ticket created in 1.1 is the ticket a worker claims in 2.2, works on in 2.3 and 3.1, and whose result the viewer sees in 3.3.
- The hook shows the main promise as a picture: twenty tickets running in parallel.
- The bakers app appears reduced, so the viewer looks at one thing.
- Subtitles for everything that is said.
- Swapping the audio for Christian's video later is a small change, not a rebuild.

## Non-goals

- No German version.
- No music.
- No new script; the spoken text is fixed by the recording.
- No landing-page embed in this work.

## Anti-goals

It fails, even if it plays, when:

- the app shots show so much interface that the viewer reads instead of listens;
- the preview in 3.3 can be mistaken for bakers.build itself, or for a page unrelated to the ticket from 1.1;
- the hook reads as a static list with a number on it, not as work in motion;
- subtitles cover the thing a shot is about;
- the picture runs ahead of or behind the voice by more than about a quarter of a second.

## Constraints

- **Format:** 1920×1080, 25 fps, as the previous cut.
- **Length:** the recording (122.7 s) plus a hold of about 1.5 s on the closing URL.
- **Layout** (as in the storyboard and the previous cut): chapter rail on the left with the bakers.build name and the four chapters "Create a ticket", "Workers take over", "Stay involved", "Yours to extend"; the speaker field below the rail; the stage on the right. No chapter is active during the hook.
- **Look:** flour `#F5EBDA` ground, paper `#FFFDF8` surfaces, rye `#2B2116` ink, rye-2 `#5A4A38`, butter `#F3CE3A` as the single highlight. Bricolage Grotesque for display, Spline Sans for interface text, Spline Sans Mono for code, identifiers and states. The Herdr client keeps its dark terminal look from the storyboard.
- **Engine:** a Motion film in claude.ai (owner, 2026-11-24, hero video; kept here because the previous cut of this video is one too).
- **A Motion film does not take an audio file.** The film is silent until Christian's video exists; the recording is laid under the exported MP4 afterwards.
- **People:** the speaker field shows Christian as he is: cropped, never retouched or redrawn.
- **Names and data on screen are fictional:** Northside Bakery, `northside-shop`, `harbor-api`, machine and person names.
- English for all on-screen text.

## The cut

Times are from the recording. Boundaries inside a sentence are set to the word when the scenes are written.

| Shot | Time | Spoken (first words) | Picture |
|---|---|---|---|
| H.1 | 0:00–0:17 | "This is bakers.build." | The reduced ticket list, alive. See "The hook". |
| 1.1 | 0:17–0:21 | "You describe what needs to happen …" | Reduced "New ticket" dialog. The title "Add opening hours to the contact page" and a description with acceptance criteria as a checklist are typed. |
| 1.2 | 0:21–0:24.5 | "A ticket can start from a customer issue …" | The Origin line; a customer issue URL is pasted. |
| 1.3 | 0:24.5–0:35 | "A recipe sets the working method." | The Recipe pill opens with its names; the description above stays readable. |
| 1.4 | 0:35–0:46 | "Labels decide two things." | The Labels pill opens; the selection moves through the four approval levels as each is named. |
| 1.5 | 0:46–1:03.5 | "Second, the agent route." | The same field; the label `agent:opus@review` is added. See "Shot 1.5". |
| 2.1 | 1:03.5–1:08 | "Last, you assign a conductor …" | The Conductor pill is chosen, its note appears, "Create ticket" is clicked. |
| 2.2 | 1:08–1:14 | "A worker claims it …" | The reduced ticket page of NORTHSIDES-4: ticket name, "claimed by …", the state bar, the runs. |
| 2.3 | 1:14–1:22.5 | "… as isolated as you choose …" through "… brings more capacity." | Herdr: projects under "spaces", their worktrees below, an agent in each at a different phase; `feat/northsides-4-hours` is selected. No picture change for the last clause. |
| 3.1 | 1:22.5–1:32.5 | "Stay as close as you like." | The same Herdr layout; in the selected worktree the agent asks, the person answers. |
| 3.2 | 1:32.5–1:35 | "A preview link lets your team …" | The reduced ticket page, "Try it yourself" with the preview link, enlarged. |
| 3.3 | 1:35–1:37 | "… while the work is still in progress." | The browser preview of the Northside Bakery page with the new opening hours. See "The example". |
| 4.1 | 1:37–1:50 | "bakers.build is free and open source …" | The repository's add-on folder; clients, sandbox and tools are marked as each is named. |
| 4.2 | 1:50–2:03 | "To get started …" | A coding agent in the project: `/plugin install bakers@bakers`, `/bakers:bb-get-started`, the run through to the first ticket; the URL bakers.build large at the end, held about 1.5 s. |

Changes from the storyboard (owner, 2026-12-03):

- **Hook:** the app's ticket list, strongly reduced and animated, instead of the Storybook still.
- **2.2:** the bakers interface stays, strongly reduced; it shows the Northside ticket, not BB-142.
- **2.4:** the configuration-file picture is dropped; the Herdr picture from 2.3 stays.
- **3.3:** it must be visibly a preview of one specific example project, and it closes the arc that 1.1 opens.
- **Speaker field:** a still of Christian for now, his video later.
- **Subtitles:** required.

## The hook

The stage shows the bakers ticket list reduced to rows: a state dot, the ticket identifier, the title, the state, the conductor. No filters, no sidebar, no metadata. A counter of running tickets stands at the top of the list.

The list moves with the sentences:

| Said | Seen |
|---|---|
| "You create a ticket" | a new row arrives at the top |
| "an AI worker picks it up" | the row gets a conductor |
| "works through it by your team's rules" | its state advances |
| "Twenty tickets in parallel" | the list fills to twenty running rows; the counter reaches 20 |
| "you step in wherever you want" | one row turns butter and waits; a cursor approves it |
| "The speed of AI, with the discipline …" | the list keeps working, calmly |

After the first ticket, rows keep arriving, getting conductors and changing state on their own, so the list never stands still. Twenty running rows on screen at once is the picture the hook must reach; how the list is laid out to fit them is the builder's call.

## The example

One ticket, NORTHSIDES-4 "Add opening hours to the contact page", project `northside-shop`, for the fictional Northside Bakery:

- 1.1 creates it; the acceptance criteria name the hours (Monday to Saturday 7:00 to 18:00).
- H.1 does not show it: it is created only in 1.1. The hook's first ticket and the row that waits for approval are other tickets, from the same two example projects.
- 2.2 shows it claimed.
- 2.3 and 3.1 show its worktree `feat/northsides-4-hours`.
- 3.2 shows its preview link.
- 3.3 shows the page: the browser bar reads `preview · northside-shop · NORTHSIDES-4`, and the opening-hours card is marked in butter as what the ticket asked for.

Sunday is deliberately not in the acceptance criteria of 1.1, so the agent's question in 3.1 ("Sunday: closed, or special hours?" / "Closed on Sundays.") is a real gap, and "Sunday · Closed" in 3.3 is the visible result of that answer.

## Shot 1.5

Seventeen seconds on one field is long. The label stays the anchor, and the stage adds a small route strip below it, filled as the voice goes: qualification with a European model ("anonymizes the customer issue"), then plan, coding and review with their own models ("each chosen for planning, coding, or review"). This is an addition to the storyboard and the owner has not seen it.

The strip names models as the previous cut did: `eu-model` for qualification (a generic name, no vendor), then `opus`, `codex`, `opus`, matching the label `agent:opus@review`.

If the owner rejects the strip, the fallback is the label alone, with the phase after the `@` marked while the voice names the phases.

## Reduced app surfaces

All bakers app shots (H.1, 1.1 to 2.1, 2.2, 3.2) share one reduced rendering of the app: its real structure and wording, on paper, with only the parts a shot needs; everything not in focus is left out, not dimmed. One butter highlight at a time. The Herdr, repository and browser pictures are rebuilt as in the storyboard.

## Speaker field

- **Now:** a still of Christian in the storyboard's speaker field, cropped to him. The source is a frame from his recording for the previous cut (the speaker clips already uploaded to the previous film, or "Build Software Faster with bakers.build_1080p.mp4" in Drive).
- **Later:** his video for this script, cropped to the field, with its sound. If it is a new take, its timing differs from the audio recording and every cut moves.

To keep that swap small, all cut times live in one place: a single timing table (sentence and word starts from the recording) that every scene and the subtitles read. A new take means a new table, not rewritten scenes. When the video carries the sound, the step that lays the MP3 under the export goes away.

## Subtitles

- Burned into the picture, in a band at the bottom of the stage that no shot's focus uses; at most two lines, cut at sentence and phrase boundaries.
- The text is the script's (so "route", "Herdr", "bakers.build"), timed by the recording's word starts.
- The same lines are also written as a `.vtt` file, for players that take a caption track.

## Sound and delivery

1. The film is built and reviewed silent in claude.ai.
2. The owner exports the MP4 from the film page.
3. The recording is laid under it locally (`ffmpeg-static`; there is no system ffmpeg on this machine), without re-encoding the picture.

Sync is checked twice. Before the export, every cut and subtitle time in the film is compared against the timing table by number, since the film page plays without the voice. After the first export, the MP4 with voice is watched through once; corrections go back into the film and it is exported again.

Deliverables: the film link, the MP4 with voice, the `.vtt` file. Where the files are stored is the owner's call; nothing is committed to the repository unless asked.

## Approaches

- **A · Silent Motion film, voice laid under the export (picked).** Same engine and look as the previous cut, a link for review, and the later video goes in the way the last one did. The review in claude.ai has no voice.
- **B · Wait for Christian's video, then build.** The film has sound from the first review and nothing is cut twice. It blocks the whole video on a recording that does not exist.
- **C · Render in this repository (Remotion or own HTML).** Takes the MP3 directly and renders with sound. Costs a licence or a renderer of our own, and leaves the engine the previous cut and the hero loop use.

The owner asked for a Claude video built on the audio now, with the video to follow; that is A.

## Decided by the owner (2026-12-03)

- A Claude video, built from storyboard v3 and Christian's audio recording.
- The four storyboard changes listed under "The cut".
- Christian's video returns to the speaker field; a still stands in until then.
- Subtitles.

## Builder's calls (Claude's, not agreed by the owner)

- A new film; the cut of 2026-11-26 stays as it is.
- Every app shot is reduced the same way, not only H.1 and 2.2.
- The hook's beats per sentence, and the running counter.
- The browser-bar label and the butter mark in 3.3; Sunday left out of 1.1's criteria.
- The route strip in 1.5.
- Subtitles burned in, plus a `.vtt` file.
- The still comes from Christian's earlier recording.
- 3.2 and 3.3 together have 4.5 s; 3.2 is a quick enlargement of the link and 3.3 gets the rest.
- Add-on groups in 4.1 follow `docs/addons/index.md`: clients `herdr`, `orca`; discovery for the sandbox `ddev`, `docker-compose`; tools `ports-cloudflare`, `track`; agents `claude`, `codex`, `opencode`.
- The owner sees two stills before the film is built: the hook with twenty running rows, and 1.5 with the route strip. Nothing else is built until both are approved.
- NORTHSIDES-4 stays out of the hook.
- Generic model name `eu-model` in 1.5.
- Sync is checked by number before the export and by watching after it.

## Open

- The names of the four approval-level labels in 1.4. The storyboard's are placeholders and the repository documents none. Until the owner names them, the film shows the script's wording as the option text ("approve every step", "check the review", "accept the result", "agent finishes alone").
- Whether Christian's video will be the take of this recording or a new one.

## Left to the builder

Easing, cursor paths, the hook's row layout and ticket titles, the typed text's pace, conductor and machine names, the subtitle line breaks, the lines of terminal output in 3.1 and 4.2 (modelled, not real output, as the storyboard notes).
