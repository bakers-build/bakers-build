# DDEV inside one Docker Sandbox (`sbx`) per ticket

- **Status:** Accepted (cw, 2026-12-07) after a spike. A ticket's agent, worktree and DDEV move into
  one `sbx` microVM per ticket. It supersedes both earlier decisions this record reopened
  ([Reopened decisions](#reopened-decisions)). Building it is follow-up work. Which product runs the VM is
  compared in [microsandbox or sbx for ticket VMs](microsandbox-vs-sbx.md).
- **Scope:** whether a ticket's whole environment (agent, worktree and DDEV) moves into one `sbx`
  microVM per ticket, so that no code of a run executes on the host. No product code changed.
- **Checked revision:** `8041da2cde2c978e5f2f8e5bcfbd24a83b20295c`. Every `path:line` below resolves
  at that SHA.
- **Where measured:** cw-framework (Debian 13 x86_64, KVM, 16 CPUs, 62097 MiB ≈ 60.6 GiB RAM,
  1432 GB free disk; the logs' `host=claude-worker` is the run's hostname there), `sbx version v0.51.0 7d55286de0c7`, DDEV v1.25.6, 2026-12-07 01:03–07:19 CET.
  The host carried 14 other runs and a 12 GiB Windows guest meanwhile, so wall times are upper
  bounds.
- **Evidence:** probe logs in the spike worktree's gitignored `assets-ai/BAKERS-476/`, named in the
  tables. A few observations exist only in the agent session's tool output; they are transcribed in
  `session-transcript.log` and marked *(session)* below. Figures dated 2026-12-06 come from the
  ticket's earlier probe (its description, *Already measured*) and are cited, not measured again.

## Decision

**Accepted** (cw, 2026-12-07). The spike's rule was: accept when a first start is under 60 s or has a
named path there, the full setup completes, the sandbox keeps both the model credential and the
registry token out, and cw-framework fits its `max_parallel` of 15 tickets idle and at least 5
loaded. Three conditions are missed, and cw accepted the approach anyway:

- **Start time does not decide.** A first start of about 75–80 s plus a 2-minute setup is
  acceptable; a few seconds more or less per ticket do not matter.
- **Capacity is a limit, not a blocker.** On cw-framework, `max_parallel` drops to 10 until a
  sandbox returns memory (follow-up 4).
- **The model credential is passed in** as under `runtime-docker` without allowlist mode; the run
  token stays out through the MCP gateway.

| Condition | Result | AC |
|---|---|---|
| First start under 60 s | **Missed.** 73.7–81.6 s with the web image pulled from a LAN registry; the mirror setting makes no difference. Pulling the 4.46 GB image alone took 24 s in a separate sandbox. A kept sandbox restarts in 17 s (2026-12-06), 23 s with Storybook, but every ticket pays the cold start once. | AC1 |
| Full setup completes | **Met.** `recipe-test` install and Storybook answer in 8 GB and in 4 GB. | AC2 |
| Credentials stay out | **Not met:** model credential passed in (accepted, `runtime-docker` parity); registry token blocked. The run token stays on the host and the tool server answers through the MCP gateway. The agent ran inside with the subscription OAuth token passed in as an environment variable, as `runtime-docker` does outside allowlist mode (cw, 2026-12-07): `claude -p` read BAKERS-476 through the gateway in 10 s. `sbx` cannot keep that token host-side: it injects Anthropic credentials only as an API key. Registry-token injection is blocked (private CA). | AC3 |
| Commit return path | **Met.** `sbx create --clone` returns commits to the host, which can push them; it can replace the run clone's host `.git` stub as the commit return path, and pushes stay on the host. Replaced on 2026-12-15: see [Commit return path](#commit-return-path). | AC4 |
| Preview links | **Partly.** `sbx ports` publishes router and Storybook (200 on the host); `bakers ports up` is blocked: it cannot see services inside a sandbox. | AC5 |
| 15 idle, 5 loaded | **Not met for idle.** A sandbox keeps the memory it once used: 10 tickets (8 GB limit) or 11 (4 GB limit) after their setup, not 15. Five loaded fit. | AC6 |
| Windows 11, macOS | Not measured ([AC7](#other-hosts)). The decision does not depend on them. | AC7 |

What would reopen it: a ticket that cannot run inside a sandbox at all, or a host where 10
parallel tickets are too few and `sbx` still keeps a sandbox's memory.

## Measurements

Sandboxes had 4 CPUs and 8 GB unless noted, `sandbox.disk.dockerVolume` 40g, the 22 allowed hosts of
the 2026-12-06 probe plus four more per sandbox, `ddev config global
--router-bind-all-interfaces=true`, and `.ddev.site` added to `no_proxy`. Host settings were read
before (`settings-before.txt`) and are unchanged after (`settings-after.txt`).

| AC | Command | Observation | Log |
|---|---|---|---|
| — | `sbx create --name b476-build -m 8g --cpus 4 shell .`; DDEV install script; `time ddev start` | create 5 s, DDEV install 8 s, first `ddev start` with local image build 365 s (2026-12-06: 363 s) | `t1-build.log` |
| AC1 | built image `ddev/ddev-webserver:v1.25.6-bakers-built` as the project's `webimage` | fails: DDEV adds its per-user layer again and `useradd` exits 9 ("user 'agent' already exists"). A published image has to stop before that layer. | `t1-pull-a-retry.log` |
| AC1 | base image = `ddev/ddev-webserver:v1.25.6` + `.ddev/web-build/Dockerfile.playwright`, built and pushed to a throwaway `registry:2` (TLS, htpasswd) on the host's LAN address | build and push 258 s *(session)*, image 4.46 GB | `t1-pull-a.log` |
| AC1 | cold `b476-pull-a`: `sbx create` 4 s, DDEV install 6 s, `docker login`, then `time ddev start` with `webimage:` pointing at the registry, `platform.images.registryMirror` unset | **81.6 s** (`real 1m21.608s`), site 200 | `t1-pull-a.log` |
| AC1 | `sbx settings set platform.images.registryMirror <TLS pull-through mirror>`; `sbx create` | fails: the host daemon fetches the `shell` kit through the mirror and rejects its private CA. The mirror covers template and kit images only (`sbx settings set --help`). | `t1-pull-b.log` |
| AC1 | same with a plain-HTTP pull-through mirror; cold `b476-pull-b`, `time ddev start` | **73.7 s**, site 200, **0 requests** at the mirror: the Docker engine inside the sandbox does not use it. Setting unset afterwards. | `t1-pull-b2.log` |
| AC1 | cold `b476-4g` (4 GB): `time docker pull` of the web base image, then `time ddev start` | pull **24 s**, `ddev start` after it 69 s (the 4 GB sandbox; not additive with the 8 GB runs) | `t2-4g.log` |
| AC2 | in `b476-pull-a`: install Node 22 (the `shell` kit has none; `.bakers/scripts/ddev-own-project.sh` needs it), allow `ftp.drupal.org`, `packages.drupal.org`, `git.drupalcode.org`, `registry.npmjs.org`, then `bash .bakers/provision.sh recipe-test` and `bash .bakers/provision.sh exec designbook -- start` | install 137 s (`installed https://bakers.ddev.site`), Storybook 8 s; `/` 302, `:6007` 200; `/user/login` 200 *(session)* | `t2-setup-8g.log` |
| AC2 | host sampler every 5 s: summed RSS of the `docker-docklet` VM processes, `du` of sbx's containerd store | VM RSS peak **5503 MiB**, 5257–5294 MiB at the end and not returned; guest disk 7.1 GB Docker volume + 0.26 GB root; workspace 1.2 GB on the host | `t2-sample-8g.log`, `t2-setup-8g.log`, `host-facts.log` |
| AC2 | same setup in `b476-4g` (`-m 4g`) | **completes**: install 124 s, Storybook 6 s, `/user/login` 200, `:6007` 200, no OOM in `dmesg`; VM RSS peak 4586 MiB, 4.45 GiB after; Docker volume 6.6 GB, host store +6.8 GiB | `t2-4g.log`, `t2-sample-4g.log` |
| AC4 | `sbx create --clone --name b476-clone claude <repo>` | 76 s *(session)*; adds the host remote `sandbox-b476-clone` (a `git://127.0.0.1` daemon) | `t3-clone.log` |
| AC4 | empty commit inside, `git fetch sandbox-b476-clone` on the host, `git push --dry-run origin <sha>:refs/heads/spike/b476-probe` | commit `55e27f08` arrives under `sandbox-b476-clone/*` and `refs/sandboxes/b476-clone/*`; dry-run push `[new branch]`, exit 0. A push from inside fails with "Please make sure you have the correct access rights" (the logged `rc=0` is the pipe's `tail`) | `t3-clone.log` |
| AC3 | `sbx secret set mcp:b476-bakers:token` (stdin), `sbx mcp add b476-bakers --url http://127.0.0.1:<tool port> --skip-ssrf-check --skip-auth --header 'Authorization: Bearer ${token}'`, `sbx mcp load`; MCP calls with `curl` from inside, no agent | `initialize` 200 *(session)*, `tools/list` contains `bakers_ticket_read`, the call returns BAKERS-476 | `t4-gateway.log` |
| AC3 | env, `/proc/*/environ`, `/home/agent`, `/etc`, `/tmp` of `b476-clone` exported and searched on the host for the raw run token and registry password | 0 hits each. The run-token result shows the gateway kept it out. The registry password never entered `b476-clone` (no `docker login` there; its scoped secret was never used successfully), so that 0 shows only that storing the secret did not copy it in. | `t4-secrets.log` |
| AC3 | `sbx secret set --registry <LAN registry> --sandbox b476-clone`, `docker pull` inside without login | **blocked**: 502 from the sbx proxy, "upstream … x509: certificate signed by unknown authority". The proxy terminates the registry's TLS to add credentials and trusts public CAs only; the engine inside cannot be set to an insecure registry from the agent's container. | `t4-daemon-extract.log` |
| AC3 | a subscription `CLAUDE_CODE_OAUTH_TOKEN` from the `runtime-docker` env file, kept host-side, as `sbx secret set anthropic --sandbox b476-clone`, then `claude -p` with a dummy `ANTHROPIC_API_KEY` | the proxy replaces the client's `x-api-key` with the host credential; the API answers "Invalid API key": a subscription token is no API key | `t4-agent.log`, `t4-daemon-extract.log` |
| AC3 | the same token as `sbx secret set-custom --host api.anthropic.com --env CLAUDE_CODE_OAUTH_TOKEN`, placeholder exported, `claude -p` and `curl` | **agent run blocked**: `claude -p` answers "Not logged in"; `claude auth status` reports `oauth_token`, and a `curl` with the placeholder gets 401 "Missing Authorization header" *(session)*: the proxy strips client credentials for `api.anthropic.com`. The only working route would put the token inside. Not done. | `t4-agent.log` |
| AC3 | a fresh `claude` sandbox `b476-agent`, gateway as above; the subscription `CLAUDE_CODE_OAUTH_TOKEN` passed with `sbx exec -e`, `claude -p` asked to call `bakers_ticket_read`; afterwards env, `/proc/*/environ`, `/home/agent`, `/etc`, `/tmp` searched on the host | `BAKERS-476 \| working \| …`, `is_error` false, 3 turns, 10 s. Run token 0 hits; the passed-in token 0 hits once the exec ended (it lives only in the exec's environment). | `t4-agent-inside.log` |
| AC5 | `sbx ports b476-pull-a --publish 443` and `--publish 6007`; `curl` from the host | `127.0.0.1:32770` `/user/login` 200, `127.0.0.1:32771` 200 | `t5-ports.log` |
| AC5 | `bakers ports up` | **blocked**: the DDEV claimer finds services through the host's Docker Compose observations (`com.ddev.approot`, `bakers-cli/addons/ddev/src/discovery.ts`); a sandbox's containers live in its own engine. frp itself could target the published port (`bakers-cli/addons/ports-frp/src/frp.ts:243-256`, `http2https` with a host header). | code read |

## Parallel capacity

Usable memory is 60 GiB minus an 8 GiB reserve = 52 GiB; usable disk is the 1432 GB free. Per
ticket: `floor(usable / per-sandbox)`.

| Per-sandbox state | Memory | Tickets | Disk | Tickets |
|---|---|---|---|---|
| Fresh, DDEV up, nothing installed (2026-12-06) | 2.0 GiB | 26 | — | — |
| After the full setup, 8 GB limit (kept) | 5.17 GiB (5294 MiB) | 10 | 8.6 GB (7.1 + 0.26 + 1.2) | 166 |
| Peak during the full setup, 8 GB limit | 5.37 GiB (5503 MiB) | 9 | | |
| After the full setup, 4 GB limit (kept) | 4.45 GiB | 11 | 7.8 GB (6.6 + 1.2) | 183 |
| After a local image build, 8 GB limit (2026-12-06) | 8.5 GiB | 6 | 12 GB | 119 |

Memory decides. A ticket's sandbox always runs the setup, and the VM does not return that memory,
so its idle cost is the after-setup figure: 10–11 tickets, not the 15 of `max_parallel`. Five
loaded sandboxes (5 × 5.37 = 27 GiB) fit.

## Other hosts

- **Windows 11:** not measured. The host's libvirt guest `bakers-win11-wsl` passes the host CPU
  through (`cpu mode='host-passthrough'`), so WHP is possible in principle, but key-based SSH into it
  was refused (`t7-windows.log`), and `sbx` on Windows also needs an interactive `sbx login` with a
  Docker account.
- **macOS:** not measured; the only macOS machine available forbids assignment of work.
- The decision rests on the Linux figures; Windows and macOS hosts need their own check (follow-up 5).

## Commit return path

Since 2026-12-15 `runtime-sbx` mounts the run's Git directory from the host, as the other isolating
runtimes do, instead of `sbx create --clone`. The `--clone` Git daemon gets a new host port at every
start of the sandbox, so the recorded address died with the first restart and commits stayed inside.
Only the Git directory is mounted; the work tree stays on the VM disk. Measured on sbx 0.51.0: 240
commits inside beside 50 ref writes from the host left both sides clean under `git fsck`, and
`ddev start` works.

The sandbox can write that directory between runs too, so the host runs Git only in a copy beside it
and moves the finished clone into place.

## Removable code and configuration

With DDEV inside the sandbox, these have no job left once the follow-up ships:

| Item | Paths |
|---|---|
| `runtime.read_only` protected paths | `.bakers/project.config.js:92`, `bakers-cli/core/src/cli/config-protected-paths.ts:58` |
| Host commands start in a protected path | `bakers-cli/conductor/src/plugins/host-commands.ts`, `bakers-cli/core/src/core/host-commands.ts` |
| `.ddev/docker-compose.protection.yaml` | the file; `tests/contract/ddev-provision.sh:365`, `bakers-cli/addons/ddev/tests/protection-runtime.test.ts` |
| Host `.git` stub of the run clone | `bakers-cli/core/src/core/run-clone.ts:24`, `bakers-cli/core/src/core/isolated-git.ts` |
| Shared `ddev-global-cache` | `.bakers/scripts/setup-test-project.sh:412`, `tests/contract/test-project-guard.sh` |

The tests named beside them (`host-commands.test.ts`, `bakers-cli/core/tests/run-clone.test.ts`,
the `tests/skill-eval` setup fixtures) go with them.

`provision_up` and `provision_exec` stay: they are the stable interface under every runtime and,
as [command tools](/provision/tools-and-integrations#where-tools-run), run inside the sandbox
under `runtime-sbx`, like the lifecycle hooks and the DDEV addon's tools.

## Reopened decisions

- [Run isolation §6](run-isolation.md#6-runtime-sbx-evaluation), `runtime-sbx` "not adopted":
  **superseded.** Its reasons (about 5 s per start, a Docker account and KVM per host) are accepted
  costs now. Its allowlist argument does not carry over: `sbx` cannot keep a subscription token in
  the proxy, so the token is passed in. Each sandbox holds 4.5–5.4 GiB after a Drupal setup.
- [MicroVM runtimes](microvm-runtimes.md), "DDEV stays on the host" (2026-12-03): **superseded.**
  DDEV runs inside `sbx`, slower to a first start and with more memory per ticket than on the
  host, and no edit has to be synced back for a DDEV tool call.

Both records carry a pointer to this one.

## Follow-up drafts

1. **Prebuilt DDEV web base image** — publish `ddev/ddev-webserver` plus the Playwright layer to the
   project registry and use it as `webimage`; the 2026-12-06 probe put about 146 s of the 221 s web
   build on Playwright's Chromium, which every first host start pays too.
2. **Proxy-side subscription token** — repeat AC3's `claude -p` with the token kept host-side
   once `sbx` injects Claude OAuth tokens, to match `runtime-docker`'s allowlist mode.
3. **Registry-token injection against ghcr.io** — repeat AC3's registry check with a public CA.
4. **Memory return of a stopped sandbox** — measure whether `sbx stop` between states, or a later
   `sbx`, returns memory, and redo the capacity table.
5. **`sbx` on Windows 11** — measure in `bakers-win11-wsl` once SSH access and a Docker account
   login exist there.
6. **`sbx ports` claimer** — claim services from `sbx ports` so `bakers ports up` can tunnel them.
7. **`runtime-sbx` with DDEV inside** — the backend itself: one sandbox per ticket, the MCP gateway
   per run, the OAuth token passed in, `--clone` for the commit path (since [replaced](#commit-return-path)); then remove the code above.
   Built as the [sbx runtime](/addons/runtime-sbx) beside the other runtimes; the removal waits until
   it has run in practice.
