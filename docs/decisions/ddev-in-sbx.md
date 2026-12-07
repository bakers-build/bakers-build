# DDEV inside one Docker Sandbox (`sbx`) per ticket

- **Status:** Rejected 2026-12-07 after a spike. A ticket's agent, worktree and DDEV stay where
  they are: the agent behind the `runtime` slot, DDEV on the host behind the runner's provision
  tools. Both earlier decisions this record reopened stand ([Reopened decisions](#reopened-decisions)).
- **Scope:** whether a ticket's whole environment (agent, worktree and DDEV) moves into one `sbx`
  microVM per ticket, so that no code of a run executes on the host. No product code changed.
- **Checked revision:** `8041da2cde2c978e5f2f8e5bcfbd24a83b20295c`. Every `path:line` below resolves
  at that SHA.
- **Where measured:** cw-framework (Debian 13 x86_64, KVM, 16 CPUs, 60 GiB RAM, 1424 GB free disk;
  the run's shell reports the host name `claude-worker`), `sbx version v0.51.0 7d55286de0c7`,
  DDEV v1.25.6, 2026-12-07 01:03–07:13 CET. The host carried 14 other runs and a 12 GB Windows VM
  meanwhile, so wall times are upper bounds. Figures dated 2026-12-06 come from the earlier probe
  and are cited, not measured again.

## Decision

**Rejected.** The spike's rule was: accept when a first start is under 60 s or has a named path
there, the full setup completes, the sandbox keeps both the model credential and the registry
token out, and cw-framework fits its `max_parallel` of 15 tickets idle and at least 5 loaded.

| Condition | Result | AC |
|---|---|---|
| First start under 60 s | **Missed.** 73.7–81.6 s with the web image pulled from a LAN registry. The pull is 24 s; DDEV's own image build and the Hub pulls of the other images take the rest. A kept sandbox restarts in 17–23 s, but every ticket pays the cold start once. | AC1 |
| Full setup completes | **Met.** `recipe-test` install and Storybook answer 200 in 8 GB and in 4 GB. | AC2 |
| Credentials stay out | **Not met.** The run token stays on the host (MCP gateway). The model credential cannot: `sbx` injects Anthropic credentials only as an API key, and our runs use a Claude subscription OAuth token, which the proxy rejects as a key and strips as a bearer header. Registry-token injection could not be shown against a registry with a private CA. | AC3 |
| Commit return path | **Met.** `sbx create --clone` returns commits to the host, which can push them. | AC4 |
| Preview links | **Partly.** `sbx ports` publishes router and Storybook (200 on the host); `bakers ports up` cannot see services inside a sandbox. | AC5 |
| 15 idle, 5 loaded | **Not met for idle.** A sandbox keeps the memory it once used: 9 tickets (8 GB limit) or 11 (4 GB limit) after their setup, not 15. Five loaded fit. | AC6 |
| Windows 11, macOS | Not measured ([AC7](#other-hosts)). The rejection does not depend on them. | AC7 |

What would reopen it: `sbx` injecting a Claude subscription token host-side (or runs moving to API
keys), memory that a stopped or idle sandbox returns to the host, and a first start under 60 s
with the images already in the sandbox.

## Measurements

Probe scripts and logs are in the gitignored `assets-ai/BAKERS-476/` of the spike's worktree.
Sandboxes had 4 CPUs and 8 GB unless noted, `sandbox.disk.dockerVolume` 40g, the 22 hosts of the
2026-12-06 probe plus four more allowed per sandbox, `ddev config global
--router-bind-all-interfaces=true`, and `.ddev.site` added to `no_proxy`.

| AC | Command | Observation |
|---|---|---|
| — | `sbx create --name b476-build -m 8g --cpus 4 shell .`; DDEV install script; `time ddev start` | create 5 s, DDEV install 8 s, first `ddev start` with local image build 365 s (2026-12-06: 363 s) |
| AC1 | built image `ddev/ddev-webserver:v1.25.6-bakers-built` as the project's `webimage` | fails: DDEV adds its per-user layer again and `useradd` exits 9 ("user 'agent' already exists"). A published image has to stop before that layer. |
| AC1 | base image = `ddev/ddev-webserver:v1.25.6` + `.ddev/web-build/Dockerfile.playwright`, built and pushed to a throwaway `registry:2` (TLS, htpasswd) on the host's LAN address | build and push 258 s, image 4.46 GB |
| AC1 | cold `b476-pull-a`: `sbx create` 6 s, DDEV install 7 s, `docker login`, then `time ddev start` with `webimage:` pointing at the registry, `platform.images.registryMirror` unset | **81.6 s**, site 200 |
| AC1 | `sbx settings set platform.images.registryMirror <TLS pull-through mirror>`; `sbx create` | fails: the host daemon fetches the `shell` kit through the mirror and rejects its private CA. The mirror covers template and kit images only (`sbx settings set --help`). |
| AC1 | same with a plain-HTTP pull-through mirror; cold `b476-pull-b`, `time ddev start` | **73.7 s**, site 200, **0 requests** at the mirror: the Docker engine inside the sandbox does not use it. Setting unset afterwards. |
| AC1 | cold `b476-4g`: `time docker pull` of the web base image, then `time ddev start` | pull **24 s**, `ddev start` after it 69 s |
| AC2 | in `b476-pull-a`: install Node 22 (the `shell` kit has none; `.bakers/scripts/ddev-own-project.sh` needs it), allow `ftp.drupal.org`, `packages.drupal.org`, `git.drupalcode.org`, `registry.npmjs.org`, then `bash .bakers/provision.sh recipe-test` and `bash .bakers/provision.sh exec designbook -- start` | install 137 s, Storybook 8 s; `/user/login` 200, `:6007` 200 |
| AC2 | host sampler every 5 s: summed RSS of the `docker-docklet` VM processes, `du` of sbx's containerd store | VM RSS peak **5503 MiB**, 5.2 GiB after the setup and not returned; guest disk 7.1 GB Docker volume + 0.26 GB root; workspace 1.2 GB on the host |
| AC2 | same setup in `b476-4g` (`-m 4g`) | **completes**: install 124 s, Storybook 6 s, both 200, no OOM in `dmesg`; VM RSS peak 4586 MiB, 4.45 GiB after; Docker volume 6.6 GB |
| AC4 | `sbx create --clone --name b476-clone claude <repo>` | 76 s; adds the host remote `sandbox-b476-clone` (a `git://127.0.0.1` daemon) |
| AC4 | empty commit inside, `git fetch sandbox-b476-clone` on the host, `git push --dry-run origin <sha>:refs/heads/spike/b476-probe` | commit `55e27f08` arrives under `sandbox-b476-clone/*` and `refs/sandboxes/b476-clone/*`; dry-run push `[new branch]`, exit 0; a push from inside fails without credentials |
| AC3 | `sbx secret set mcp:b476-bakers:token` (stdin), `sbx mcp add b476-bakers --url http://127.0.0.1:<tool port> --skip-ssrf-check --skip-auth --header 'Authorization: Bearer ${token}'`, `sbx mcp load` | from inside: `initialize` 200 at `$MCP_GATEWAY_URL`, `tools/list` contains `bakers_ticket_read`, the call returns BAKERS-476 |
| AC3 | env, `/proc/*/environ`, `/home/agent`, `/etc`, `/tmp` of the sandbox exported and searched on the host for the run token and the registry password | 0 hits each |
| AC3 | `sbx secret set --registry <LAN registry> --sandbox b476-clone`, `docker pull` inside without login | 502 from the sbx proxy: "upstream … x509: certificate signed by unknown authority". The proxy terminates the registry's TLS to add credentials and trusts public CAs only; the engine inside cannot be set to an insecure registry from the agent's container. Not shown. |
| AC3 | the runner's `CLAUDE_CODE_OAUTH_TOKEN` (`runtime-docker` env file) as `sbx secret set anthropic --sandbox b476-clone`, then `claude -p` | the proxy logs "overriding client-supplied credential with host credential", header `x-api-key`; the API answers "Invalid API key": a subscription token is no API key |
| AC3 | the same token as `sbx secret set-custom --host api.anthropic.com --env CLAUDE_CODE_OAUTH_TOKEN`, placeholder exported, `claude -p` and `curl` | `claude auth status` reports `oauth_token`, but the request arrives as 401 "Missing Authorization header": the proxy strips client credentials for `api.anthropic.com`. The only working route would put the token inside. Not done. |
| AC5 | `sbx ports b476-pull-a --publish 443` and `--publish 6007`; `curl` from the host | `127.0.0.1:32770` `/user/login` 200, `127.0.0.1:32771` 200 |
| AC5 | `bakers ports up` | blocked: the DDEV claimer finds services through the host's Docker Compose observations (`com.ddev.approot`, `bakers-cli/addons/ddev/src/discovery.ts`); a sandbox's containers live in its own engine. frp itself could target the published port (`bakers-cli/addons/ports-frp/src/frp.ts:243-256`, `http2https` with a host header). |

## Parallel capacity

Usable memory is 60 GiB minus an 8 GB reserve = 52 GiB; usable disk is the 1424 GB free. Per
ticket: `floor(usable / per-sandbox)`.

| Per-sandbox state | Memory | Tickets | Disk | Tickets |
|---|---|---|---|---|
| Fresh, DDEV up, nothing installed (2026-12-06) | 2.0 GiB | 26 | — | — |
| After the full setup, 8 GB limit (kept) | 5.2 GiB | 9 | 8.6 GB (7.1 + 0.26 + 1.2) | 165 |
| Peak during the full setup, 8 GB limit | 5.37 GiB | 9 | | |
| After the full setup, 4 GB limit (kept) | 4.45 GiB | 11 | | |
| After a local image build, 8 GB limit (2026-12-06) | 8.5 GiB | 6 | 12 GB | 118 |

Memory decides. A ticket's sandbox always runs the setup, and the VM does not return that memory,
so its idle cost is the after-setup figure: 9–11 tickets, not the 15 of `max_parallel`. Five
loaded sandboxes (5 × 5.37 = 27 GiB) fit.

## Other hosts

- **Windows 11:** not measured. The host's libvirt guest `bakers-win11-wsl` passes the host CPU
  through, so WHP is possible in principle, but SSH key login was refused (`cw`, `bakers`, `user`)
  and `sbx` on Windows also needs an interactive `sbx login` with a Docker account.
- **macOS:** not measured; the only macOS machine (cw-macbook) forbids assignment.
- The rejection rests on the Linux figures; neither host could change it.

## Removable code and configuration (had it been accepted)

With DDEV inside the sandbox, these would have had no job left:

| Item | Paths |
|---|---|
| `provision_up` / `provision_exec` runner tools | `bakers-cli/conductor/src/plugins/tools.ts:117,167`, `bakers-cli/conductor/src/config.ts`, `bakers-cli/conductor/src/types.ts`, `bakers-cli/core/schema/project.schema.json`, `bakers-cli/core/src/config-types.generated.ts`, `.bakers/provision.sh`, `.bakers/project.config.js:41`, `.bakers/scripts/designbook-cli.sh` |
| `runtime.read_only` protected paths | `.bakers/project.config.js:92`, `bakers-cli/core/src/cli/config-protected-paths.ts:58` |
| Host commands start in a protected path | `bakers-cli/conductor/src/plugins/host-commands.ts`, `bakers-cli/core/src/core/host-commands.ts` |
| `.ddev/docker-compose.protection.yaml` | the file; `tests/contract/ddev-provision.sh:365`, `bakers-cli/addons/ddev/tests/protection-runtime.test.ts` |
| Host `.git` stub of the run clone | `bakers-cli/core/src/core/run-clone.ts:24`, `bakers-cli/core/src/core/isolated-git.ts` |
| Shared `ddev-global-cache` | `.bakers/scripts/setup-test-project.sh:412`, `tests/contract/test-project-guard.sh` |

The tests named beside them (`bakers-cli/conductor/tests/plugins/tools.test.ts`,
`host-commands.test.ts`, `bakers-cli/core/tests/run-clone.test.ts`, the `tests/skill-eval` setup
fixtures) would have gone with them.

## Reopened decisions

- [Run isolation §6](run-isolation.md#6-runtime-sbx-evaluation), `runtime-sbx` "not adopted":
  **stands.** This spike adds two reasons: the model credential of a subscription login cannot be
  kept out, and each sandbox holds 4.5–5.4 GiB after a Drupal setup.
- [MicroVM runtimes](microvm-runtimes.md), "DDEV stays on the host" (2026-12-03): **stands.**
  DDEV runs inside `sbx`, but slower to a first start and with more memory per ticket than on
  the host.

Neither record is superseded, so neither gets a pointer.

## Follow-up drafts

1. **Prebuilt DDEV web base image** — publish `ddev/ddev-webserver` plus the Playwright layer to the
   project registry and use it as `webimage`; it removes about 146 s of every first host start too.
2. **Re-measure when `sbx` injects subscription tokens** — repeat AC3's `claude -p` once `sbx`
   supports a Claude OAuth token host-side, or once runs use API keys.
3. **Registry-token injection against ghcr.io** — repeat AC3's registry check with a public CA.
4. **Memory return of a stopped sandbox** — measure whether `sbx stop` between states, or a later
   `sbx`, returns memory, and redo the capacity table.
5. **`sbx` on Windows 11** — measure in `bakers-win11-wsl` once SSH access and a Docker account
   login exist there.
6. **`sbx ports` claimer** — only if a later decision adopts the approach: claim services from
   `sbx ports` so `bakers ports up` can tunnel them.
