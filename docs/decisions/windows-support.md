# Windows support for the CLI and conductor: cost estimate

- **Status:** Proposed 2026-12-03, spike added 2026-12-05. A cost estimate and a recommendation.
  Follow-ups 1 (spike, without the Docker Desktop and `/mnt/c` repeats) and 3 (docs) are done;
  nothing else is built.
- **Scope:** the bakers CLI, the conductor, its addons and `bakers ui` on Windows. Out of scope: the
  bakers server (web-only already), and building any of it.
- **Checked revision:** `origin/next @ d21371135093c8fde28f84e37c5caff81f6bf773`. Every `path:line`
  below resolves at that SHA, and paths are relative to the repository root.
- **Evidence:** each finding carries a tag. `code-read` means the cited line says so, or the linked
  upstream doc says so. `unverified` means an inference about runtime behavior, or a third-party fact
  without a primary source. `spike-verified` means the [WSL2 spike](#wsl2-spike) confirmed or
  refuted it on Windows 11.
- **Units:** one day is one agent-assisted developer-day, review included. Ongoing cost is given for
  two tiers. *Best effort* means docs and known limits, fixes on report, no Windows CI.
  *First-class* means Windows CI runners, contract tests and support.

## Recommendation

**Support Windows through WSL2 only, at the best-effort tier, and do not build native Windows.**
The [WSL2 spike](#wsl2-spike) (follow-up 1) passed: install, conductor, a ticket run with herdr and
Claude in bwrap and on `system`, DDEV, `bakers ports` and `bakers ui` work in Ubuntu on Windows 11.
The WSL2 docs (follow-up 3) ship with this change. Do follow-up 2 (3 days) next, because it removes
the two traps the spike hit, and follow-up 4 after BAKERS-434. Today nobody asks for Windows (see
[Demand](#demand)).

Reasons:

1. **Cost.** Native Windows costs about 48.5 days one-time without the daemon, and 4 to 13.5 days a
   month after that (see the [cost table](#cost)). That is roughly a fifth to two thirds of one
   developer, permanently. WSL2 costs 6 days one-time without the daemon (follow-ups 1 to 3; 11.5 if
   each area's own estimate is summed) and under 2 days a month. The reason is that our code is
   expected to take its Linux paths unchanged inside a WSL2 distro, because `process.platform` is
   `linux` there. The spike confirmed this, and the WSL2 risks below are what the remaining WSL2
   days pay for ([process](#_1-process-handling), [runtimes](#_4-runtimes-and-isolation)).
2. **Isolation.** Native Windows has no outer isolation. `runtime-bwrap` refuses anything but Linux,
   the only runtime that starts is the non-isolating `system` one, and Claude's own sandbox does not
   run on native Windows. Getting `runtime-docker` to work natively adds 8 days. Under WSL2, the spike
   ran a ticket in bwrap, and DDEV on Docker CE inside the distro. Windows directories on `PATH` do
   reach the bwrap sandbox, read-only, and cost about 40 seconds per run; follow-up 2 filters them.
   Docker Desktop's WSL integration stays `unverified` ([runtimes](#_4-runtimes-and-isolation),
   [agents](#_5-agents-and-hooks)).
3. **Safety-critical rewrites.** Natively, stop, restart, the secrets-file check, process-tree kill
   and the ports machine lock each need a second `win32` implementation. These are the code paths
   that protect secrets and other users' processes ([process](#_1-process-handling),
   [workspace](#_6-workspace-and-tooling)).
4. **Blocker.** A native Rex executor depends on a Windows `rex` CLI that its vendor does not
   document ([executors](#_3-executors)).
5. **Upstream.** Most agent and tool vendors recommend WSL2 on Windows themselves: OpenCode, DDEV,
   and Claude Code for sandboxing ([agents](#_5-agents-and-hooks), [workspace](#_6-workspace-and-tooling)).

Native Windows goes on the [unsupported list](#unsupported). A refusal on `win32` that points at
WSL2 costs 0.5 day and is part of follow-up 2.

## WSL2 spike

Windows 11 Enterprise evaluation in a KVM guest (nested virtualization), WSL 2 with Ubuntu,
bakers 0.19.0 against the development site, a test project and one test ticket. Claude was not
signed in, by decision, so runs end at Claude's first-start screen; everything before it is ours.

| Step | Result | Evidence |
|---|---|---|
| WSL install | pass, with a workaround | `wsl --install` over SSH kept reporting "not installed"; the WSL `.msi` from GitHub fixed it |
| Node, `npm i -g @bakers-build/bakers` | pass | Ubuntu Node 22, user npm prefix |
| `conductor start` / `stop` / restart | pass | `conductor check` asked for `socat` (fresh Ubuntu); WSL stops the distro, and the conductor, when the last session ends |
| Ticket run, herdr + Claude, `runtime-bwrap` | pass up to Claude | first dispatch failed with herdr `server_not_running`; with herdr open: claim, worktree, run clone, bwrap after ~40 s, Claude starts in the pane |
| Ticket run, `system` runtime | pass up to Claude | claim to dispatch in 6 s |
| `ddev start`, Docker CE (`docker.io`) | pass | HTTP 200 from the DDEV site, `ddev exec php` |
| `bakers ports up` (Cloudflare Quick) | pass | `/proc` discovery found the service; public URL answered 200 after ~25 s; `down` cleaned up |
| `bakers ui` | pass | renders in tmux |
| Checkout on `/mnt/c` | not run | the docs require the Linux filesystem instead |
| Docker Desktop | not run | licence; stays `unverified` |

Inside the live bwrap run, `/init`, `/mnt/c/WINDOWS`, `system32`, PowerShell and the user's
`WindowsApps` were mounted read-only from `PATH`. Windows programs could not run there:
`WSL_INTEROP` and `/run` are absent, so interop is blocked by omission, not by design.

## Options

| | Native Windows | WSL2 only | Both |
|---|---|---|---|
| **What the user gets** | bakers in PowerShell or cmd, next to Windows tools. No outer isolation. Rex is blocked. | bakers inside a Linux distro on Windows: the Linux feature set with bwrap (`runtime-docker` unverified; Docker CE serves DDEV), with Windows editors over `\\wsl$`. | Either route, their choice. |
| **What we build** | A shell choice (Git Bash `sh.exe`) and a Windows launch-script variant; a `win32` process probe, a stop over IPC, a restart without `execve`, a secrets ACL check, tree kill; a cross-platform ports lock; a CIM process backend for the Cloudflare quick tunnel; `.cmd` spawning; path normalization; agent adapter fixes; a Windows CI lane | Preflight checks in `conductor start` (a `/mnt/*` checkout, Windows binaries on `PATH`, WSL1, Docker Desktop vs Docker CE, systemd); a filter for Windows directories in bwrap's `softwarePaths`; one docs page; a manual smoke run | Everything in both columns |
| **One-time** | about 48.5 days (51.5 with the Task Scheduler daemon) | 6 to 11.5 days (7 to 12.5 with the daemon; see [Cost](#cost)) | about 55 to 64 days |
| **Ongoing** | 4 to 4.3 days/month best effort, 13 to 13.5 first-class | 0.7 days/month best effort, 1.75 first-class | the sum, about 5 to 15 days/month |
| **Stays unsupported** | outer isolation (bwrap; Docker unless 8 more days), Rex, host-port discovery, Claude sandbox mode | Windows-side executors driving a WSL conductor (herdr.exe, desktop Orca), checkouts on `/mnt/c`, WSL1 | the union of the native column, for native users |

## Findings per area

### 1. Process handling

- The process probe supports only Linux and macOS: `supported = platform === 'linux'` plus a `ps` branch for darwin (`bakers-cli/core/src/core/proc.ts:249`). So `stop`, `stop --now` and `start --force` refuse on Windows with "cannot verify on this platform" (`bakers-cli/core/src/core/proc.ts:123`). `code-read`
- The owner check calls `process.getuid?.()` and treats `undefined` as "not ours" (`bakers-cli/core/src/core/proc.ts:149`). Node: getuid is "not available on Windows" ([process](https://nodejs.org/api/process.html)). A Windows probe needs a SID comparison. `code-read`
- A `--foreground` start does not refuse a duplicate when verification fails (`bakers-cli/conductor/src/commands/conductor.ts:594`). On Windows a second loop could run under the same conductor id. `code-read`
- Graceful stop listens for `SIGTERM`/`SIGINT` and writes `offline` on the way out (`bakers-cli/conductor/src/commands/conductor.ts:714`). Node: on Windows, sending one of these signals with `process.kill` (which is what `bakers conductor stop` does) terminates the target unconditionally ([process](https://nodejs.org/api/process.html)). The status then follows only on lease expiry. `code-read`
- `restart_on_change` and the update re-exec depend on `process.execve` (`bakers-cli/conductor/src/commands/conductor.ts:716`), which Node does not offer on Windows ([process](https://nodejs.org/api/process.html)). The code degrades to a warning (`bakers-cli/conductor/src/commands/conductor.ts:773`). `code-read`
- The secrets file is refused when `mode & 0o077` is set (`bakers-cli/core/src/core/secrets-file.ts:51`). Node can only change the write bit on Windows ([fs](https://nodejs.org/api/fs.html)), so the file probably always looks world-readable and every start fails. This is the most likely first blocker. `unverified`
- `0600`/`0700` modes on the tool-server state and the endpoint file that holds the bearer token (`bakers-cli/conductor/src/core/tool-server.ts:164`) are ignored on NTFS. Only the profile directory's ACL protects them. `unverified`
- The provision timeout kills a process group with `process.kill(-child.pid, 'SIGTERM')` and swallows the error (`bakers-cli/conductor/src/plugins/tools.ts:332`). On Windows the timed-out command keeps running. `code-read`
- Run cleanup reads `/proc/*/environ` and is Linux only (`bakers-cli/core/src/core/proc.ts:289`). On Windows a finished run's processes stay alive. `code-read`
- The detached start uses `detached: true` without `windowsHide` (`bakers-cli/conductor/src/process/detached-spawn.ts:34`), so it probably opens a console window. `unverified`
- Runtime paths go through `homedir()` and `join` (`bakers-cli/core/src/cli/bakers-dir.ts:69`) and split on `path.sep` (`bakers-cli/core/src/core/runtime-paths.ts:5`), so they are portable in principle. There is no pid file; the heartbeat is HTTP. `code-read`
- **WSL2:** `process.platform` is `linux`, so the `/proc` probe, signals and `execve` take the Linux paths (`bakers-cli/core/src/core/proc.ts:249`). Risk: Microsoft says systemd services do not keep a WSL instance alive ([WSL systemd](https://learn.microsoft.com/en-us/windows/wsl/systemd)), so a detached conductor (`bakers-cli/conductor/src/process/detached-spawn.ts:34`) dies when the instance shuts down. Risk: a checkout or `~` under `/mnt/c` can report mode `0777` and trip the secrets check (`bakers-cli/core/src/core/secrets-file.ts:51`). Spike: start, stop and restart work; the instance shut down with the last session and took the conductor with it (confirmed). `/mnt/c` stays untested. `spike-verified`

### 2. Launch scripts and shell use

- The agent command is one string from start to finish (`bakers-cli/conductor/src/plugins/executor.ts:23`), and it is built for a POSIX shell: `shellQuote` produces POSIX single-quote escaping (`bakers-cli/core/src/core/shell.ts:11`). 13 source files use it for executed commands: four executors, six agent addons and two runtimes. cmd and PowerShell parse neither. `code-read`
- The shared launch wrapper is a `#!/bin/sh` script with `eval`, `trap` and `cat` (`bakers-cli/addons/herdr/src/launch-script.ts:54`). It starts as `sh <path>` or through its shebang (`bakers-cli/addons/herdr/src/launch-script.ts:69`), and the pane gets the typed line `sh '<path>'` (`bakers-cli/addons/herdr/src/launch-script.ts:77`). Windows has neither shebangs nor `sh` by default. `code-read`
- The wrapper protects the secrets in the command file only with `chmod` (`bakers-cli/addons/herdr/src/launch-script.ts:46`), which does nothing on NTFS. `unverified`
- About eight call sites hard-code `sh -c`: the tool runner (`bakers-cli/conductor/src/plugins/tools.ts:323`), lifecycle hooks (`bakers-cli/conductor/src/core/hook-runner.ts:34`), Rex (`bakers-cli/addons/rex/src/index.ts:162`) and the runtimes (`bakers-cli/addons/runtime-docker/src/args.ts:150`, `bakers-cli/addons/runtime-bwrap/src/backend.ts:222`). `code-read`
- The `exec` helper uses `execFile` without a shell (`bakers-cli/core/src/core/exec.ts:63`). Node refuses to start `.cmd`/`.bat` that way ([child_process](https://nodejs.org/api/child_process.html)), so npm-installed CLIs do not start. The release script already works around this (`bakers-cli/scripts/release.mjs:68`). `code-read`
- **Fix:** require Git for Windows `sh.exe` and keep the POSIX strings (6 days). A PowerShell-native route would redo quoting in every agent addon (12 days or more). Both routes rework the wrapper (`bakers-cli/addons/herdr/src/launch-script.ts:54`) and the `sh -c` sites (`bakers-cli/conductor/src/plugins/tools.ts:323`). `unverified`
- **WSL2:** `/bin/sh` is dash on Ubuntu, which `shellQuote` already targets (`bakers-cli/core/src/core/shell.ts:6`). Spike: the run's launch line ran in the herdr pane. Risk: a Windows-side executor app cannot run a wrapper in the distro's `/tmp`. `spike-verified` (Linux side)

### 3. Executors

- All four executors call a CLI binary and parse its stdout. None opens a socket or HTTP connection itself (`bakers-cli/addons/herdr/src/index.ts:69`, `bakers-cli/addons/herdr-core/src/index.ts:50`, `bakers-cli/addons/rex/src/index.ts:57`, `bakers-cli/addons/orca/src/orca-cli.ts:50`). `code-read`
- **herdr** types the launch line into a pane (`bakers-cli/addons/herdr/src/index.ts:376`), and a cmd or PowerShell pane cannot run it. Upstream ships native Windows over ConPTY with documented limits, Unix foreground process groups among them ([herdr Windows](https://herdr.dev/docs/windows-beta/)). `unverified`
- **herdr-core** passes argv instead of typing (`bakers-cli/addons/herdr-core/src/index.ts:160`). Its resize forwarder uses `SIGWINCH` and `ps` (`bakers-cli/addons/herdr-core/src/resize-forwarding.ts:41`) and is probably a harmless no-op on Windows. Upstream has a PowerShell installer ([herdr core](https://herdr.dev/core/)). `unverified`
- **Rex** starts `rex new … -- sh <wrapPath>` (`bakers-cli/addons/rex/src/index.ts:162`). Upstream has a Windows *server* that logs in as one account; the Windows client is for testers only, and a Windows `rex` CLI is not documented ([Rex](https://www.superlogical.com/rex/)). That blocks native Rex. `unverified`
- **Orca** types `--command` (`bakers-cli/addons/orca/src/index.ts:121`) and selects `path:<ws>`, which is untested with a drive-letter colon (`bakers-cli/addons/orca/src/index.ts:117`). Upstream builds for Windows ([orca.dev](https://orca.dev/)). `unverified`
- **WSL2:** each executor's Linux build inside the distro takes the Linux path. Not supported: a Windows-side herdr.exe or desktop Orca driving a conductor in WSL. Their panes cannot reach WSL `/tmp`, and paths differ (`/home/…` against `\\wsl$\…`). `rex server install` (`bakers-cli/addons/rex/src/index.ts:48`) presumably needs systemd in the distro. Spike: herdr's Linux build ran the run, but only once herdr was open; without it the first `worktree list` (`bakers-cli/addons/herdr/src/worktrees.ts:97`) failed with `server_not_running` and the ticket stayed claimed until restarted. `spike-verified` (herdr; Orca and Rex untested)

### 4. Runtimes and isolation

- `runtime-bwrap` throws `runtime-bwrap requires Linux` off Linux (`bakers-cli/addons/runtime-bwrap/src/index.ts:27`). It relies on Linux namespaces (`bakers-cli/addons/runtime-bwrap/src/backend.ts:193`). It cannot be ported. `code-read`
- The `system`/host runtime returns the command unchanged and does not isolate (`bakers-cli/conductor/src/plugins/runtime.ts:69`). It is the only runtime that starts on native Windows. `code-read`
- `runtime-docker` mounts each host path at the same path in the container (`bakers-cli/addons/runtime-docker/src/args.ts:87`). A `C:\…` path is not a valid Linux mount target, and its colon collides with `-v a:b`. `code-read`
- `runtime-docker` falls back to `--user 1000:1000` without `getuid` (`bakers-cli/addons/runtime-docker/src/backend.ts:132`). Its in-run `bakers` shim is a `#!/bin/sh` script with the host entry path (`bakers-cli/addons/runtime-docker/src/backend.ts:351`). Its tool-server route uses `host` networking by default (`bakers-cli/addons/runtime-docker/src/backend.ts:81`), or in `allowlist` mode a bind on the bridge gateway. Under Docker Desktop, both live in Docker's VM, not on the Windows host. `unverified`
- Isolation left on native Windows: none from bakers. The agents' own sandboxes are the only layer, and of the vendors checked (Kimi was not), only Codex documents a native Windows sandbox ([Codex Windows sandbox](https://learn.chatgpt.com/docs/windows/windows-sandbox)). Its addon builds the profile paths POSIX-style (`bakers-cli/addons/codex/src/index.ts:344`). `code-read`
- **WSL2:** the bwrap guard passes and its namespace probe decides (`bakers-cli/addons/runtime-bwrap/src/index.ts:44`). The WSL2 6.6 kernel sets `CONFIG_USER_NS=y` ([config-wsl](https://raw.githubusercontent.com/microsoft/WSL2-Linux-Kernel/linux-msft-wsl-6.6.y/arch/x86/configs/config-wsl)), and Anthropic documents its bwrap sandbox on WSL2, not WSL1 ([sandboxing](https://code.claude.com/docs/en/sandboxing)). Spike: the probe passed and the run started in bwrap. `spike-verified`
- **WSL2 risk:** `softwarePaths` mounts every `PATH` directory into the sandbox (`bakers-cli/addons/runtime-bwrap/src/backend.ts:63`). WSL appends Windows directories by default. Spike: confirmed. The live run mounted `C:\Windows`, `system32` and `WindowsApps` read-only, and scanning their 7,812 entries took about 37 s per launch against 25 ms without `/mnt/*`. Interop stayed blocked only because `/run` is not mounted. It needs a `/mnt/*` filter; until then the docs set `appendWindowsPath=false`. `spike-verified`
- **WSL2 risk:** with Docker Desktop's WSL integration, the `host`-mode tool URL and the gateway bind (`bakers-cli/addons/runtime-docker/src/backend.ts:81`) probably fail. Docker CE inside the distro behaves like Linux. Spike: DDEV ran on `docker.io`; `runtime-docker` and Docker Desktop were not run. `unverified`

### 5. Agents and hooks

- All six adapters return one `sh` string built with `shellQuote`, for example Claude (`bakers-cli/addons/claude/src/index.ts:513`), Codex (`bakers-cli/addons/codex/src/index.ts:393`) and Kimi (`bakers-cli/addons/kimi/src/index.ts:47`). `code-read`
- Claude's launch uses `env -u CLAUDE_CONFIG_DIR` and a `VAR=1` prefix (`bakers-cli/addons/claude/src/index.ts:515`). Neither exists in cmd or PowerShell. `code-read`
- Claude sandbox mode sets `failIfUnavailable: true` (`bakers-cli/addons/claude/src/index.ts:111`). Anthropic: the sandbox does not run on native Windows, and Claude Code then exits at startup ([sandboxing](https://code.claude.com/docs/en/sandboxing)). The bakers preflight returns ok off Linux (`bakers-cli/addons/claude/src/index.ts:731`), so the run starts and dies instead of being refused. `code-read`
- Grok's preflight already refuses `win32` in sandbox mode (`bakers-cli/addons/grok/src/index.ts:329`). `code-read`
- Login sharing and run homes use symlinks (`bakers-cli/addons/claude/src/credentials.ts:41`, `bakers-cli/addons/codex/src/trusted-launch.ts:54`). These need Developer Mode or admin on Windows. `unverified`
- Agent CLIs start through `execFile`/`spawn` without a shell (`bakers-cli/addons/claude/src/index.ts:194`, `bakers-cli/addons/grok/src/managed-launch.ts:69`), which hits the `.cmd` problem from [area 2](#_2-launch-scripts-and-shell-use). `unverified`
- Hooks: bakers installs no agent hooks of its own. A search finds no addon that writes a `hooks` block; Claude's prepared home only merges the user's `settings.json` (`bakers-cli/addons/claude/src/run.ts:36`). Codex runs with `--dangerously-bypass-hook-trust` (`bakers-cli/addons/codex/src/index.ts:78`). Project lifecycle hooks run through `sh -c` (`bakers-cli/conductor/src/core/hook-runner.ts:34`). Project plugins with `.sh` hooks need Git Bash natively. `code-read`
- Upstream: Claude Code supports native Windows without sandboxing, and WSL2 fully ([setup](https://code.claude.com/docs/en/setup)). OpenCode recommends WSL ([opencode](https://opencode.ai/docs/windows-wsl)). Pi supports Windows through Git Bash, and WSL ([pi](https://raw.githubusercontent.com/badlogic/pi-mono/main/packages/coding-agent/docs/windows.md)). Grok says "use PowerShell or WSL" ([Grok](https://docs.grok.com/build/overview)). Kimi was not checked. The OpenCode and Pi adapters build plain `sh` strings (`bakers-cli/addons/opencode/src/index.ts:129`, `bakers-cli/addons/pi/src/index.ts:225`). `code-read` (vendor docs)
- **WSL2 risk:** with the Windows `PATH` appended, a bare `claude` or `codex` in the launch string (`bakers-cli/addons/claude/src/index.ts:513`, `bakers-cli/addons/codex/src/index.ts:393`) can resolve to a Windows `.exe` and run unsandboxed. Logins are separate (`bakers-cli/addons/claude/src/index.ts:351`), so users log in again inside WSL. Spike: Claude inside WSL showed its first-start screen, so the Windows login did not carry over, and `conductor check` asked for `socat` (`bakers-cli/addons/claude/src/index.ts:736`). The `.exe` shadowing was not observed. `spike-verified` (re-login, socat)

### 6. Workspace and tooling

- **Worktrees:** the path from `path.resolve` (backslashes on Windows) is compared as a string with `git worktree list` output (`bakers-cli/addons/workspace-git/src/index.ts:171`). `normPath` strips only a trailing `/` (`bakers-cli/addons/workspace-git/src/remove-git-worktree.ts:9`). Natively, existing worktrees may not be matched, and teardown may skip `git worktree remove`. `unverified`
- **Worktrees:** this repository's `after_create` hook is `bash .bakers/scripts/worktree-post.sh` (`.bakers/project.config.js:37`). The deepest tracked path is 157 characters; under a typical `C:\Users\…\.bakers-worktrees\…` prefix it lands near the 260-character limit ([MAX_PATH](https://learn.microsoft.com/en-us/windows/win32/fileio/maximum-file-path-limitation)). `.gitattributes` forces `eol=lf` per extension, for scripts and source types (`.gitattributes:19`). `code-read`
- **DDEV:** the ownership guard compares `approot` and the worktree as exact strings (`bakers-cli/addons/ddev/src/tools.ts:81`). A drive-letter case difference would refuse every call natively. DDEV recommends Docker CE inside WSL2 ([DDEV install](https://docs.ddev.com/en/stable/users/install/ddev-installation/)). Spike: `ddev start` on `docker.io` inside WSL2 served the site. `spike-verified` (WSL2); native stays `unverified`
- **Ports:** the machine lock throws off Linux and is built on `flock` (`bakers-cli/addons/ports/src/lock.ts:66`). Every `ports up`, `down` and `reap` takes it (`bakers-cli/addons/ports/src/tunnel-ops.ts:177`), so all transports fail natively, not only discovery. `code-read`
- **Ports:** host discovery runs `ss -ltnpH` (`bakers-cli/addons/ports/src/discovery.ts:71`) and reads `/proc/<pid>/cwd` (`bakers-cli/addons/ports/src/deps-node.ts:77`). It already reports the platform instead of crashing (`bakers-cli/addons/ports/src/discovery.ts:76`). Windows offers no supported way to read another process's cwd, so this stays unsupported natively. `code-read`
- **Cloudflare quick tunnel:** it uses `which cloudflared` (`bakers-cli/addons/ports-cloudflare-quick/src/index.ts:144`) and `/proc` for process identity (`bakers-cli/addons/ports-cloudflare-quick/src/index.ts:133`). Natively, adoption and orphan reap break. `code-read`
- **frp and Named Cloudflare** only call HTTP APIs (`bakers-cli/addons/ports-frp/src/index.ts:97`, `bakers-cli/addons/ports-cloudflare/src/index.ts:1`). Apart from the lock and an exact-path check (`bakers-cli/addons/ports-frp/src/frp.ts:165`), they are portable. `code-read`
- **Tailscale:** the addon publishes `ssh://user@ip:port` from `tailscale ip -4` (`bakers-cli/addons/tailscale/src/index.ts:31`). Tailscale SSH does not run as a server on Windows ([Tailscale SSH](https://tailscale.com/kb/1193/tailscale-ssh)), so native hosts need OpenSSH Server. Under WSL2, Tailscale must run inside the distro, or SSH must be forwarded into it. `unverified`
- **WSL2 risk:** `ss`, `/proc` and `flock` exist, so the code runs unchanged. Reaching a dev port from the LAN needs mirrored networking or `netsh portproxy` ([WSL networking](https://learn.microsoft.com/en-us/windows/wsl/networking)). `cloudflared` or `frpc` running as Windows services are invisible to the distro's `/proc` (`bakers-cli/addons/ports-cloudflare-quick/src/index.ts:94`). Spike: with `cloudflared` inside the distro, `ports list`, `up`, `status` and `down` worked. `spike-verified` (inside the distro)

### 7. Optional daemon (BAKERS-434)

- No service or autostart code exists yet. The docs tell users to run `--foreground` under their own supervisor (`docs/cli/conductor.md:46`). `code-read`
- A Windows daemon inherits area 1: it needs a stop that is not a signal, and duplicate protection (`bakers-cli/conductor/src/commands/conductor.ts:594`). `code-read`
- **Task Scheduler** (`schtasks /create /sc ONLOGON /it`) is the closest match to a systemd user unit. Whether a non-admin user can register it without a password prompt needs a test ([schtasks create](https://learn.microsoft.com/en-us/windows-server/administration/windows-commands/schtasks-create)). The task would run the existing foreground start argv (`bakers-cli/conductor/src/commands/conductor.ts:1433`). 3 days. `unverified`
- A **Windows Service** needs a wrapper (WinSW or NSSM), admin rights, and a service account that cannot see the user's `~/.bakers` or agent logins (`bakers-cli/core/src/cli/bakers-dir.ts:69`). 6 days, and a poor fit. `unverified`
- **WSL2:** reuse BAKERS-434's systemd user unit, plus a Windows logon task that starts `wsl.exe` to keep the instance alive. Today's docs already point at a service manager for `--foreground` (`docs/cli/conductor.md:46`). 1 day. Spike: the instance does stop with its last session, so the keep-alive is needed. `spike-verified` (the need; the autostart is untested)

### 8. Install, update and CI

- `npm i -g @bakers-build/bakers` installs a package whose `bin` is a `#!/usr/bin/env node` script (`bakers-cli/host/bin/bakers:1`), for which npm generates Windows `.cmd`/`.ps1` shims ([npm package.json bin](https://docs.npmjs.com/cli/v10/configuring-npm/package-json#bin)). It is not pure JS. `bakers ui` depends on `bun` and `@opentui/core` (`bakers-cli/addons/bakers-ui/package.json:31`), and `bun` ships a placeholder `bin/bun.exe` that its own postinstall replaces with the platform binary (`bakers-cli/pnpm-workspace.yaml:10`). On Windows, `npm i -g` therefore runs a third-party postinstall that places a native executable. Antivirus or a blocked install script could leave `bakers ui` with a text file instead of Bun. `code-read`
- `bakers update` spawns `npm` with `shell: false` (`bakers-cli/host/src/update.ts:16`). On Windows that is `npm.cmd`, which `execFile` cannot start ([child_process](https://nodejs.org/api/child_process.html)), so update fails. The `start` button in `bakers ui` has the same problem with `bakers` (`bakers-cli/addons/bakers-ui/src/Entity/conductor/Data/process.ts:162`). `code-read`
- The contributor path shim and `setup.sh` are POSIX only (`bakers-cli/templates/bakers.pathshim.sh:1`, `bakers-cli/scripts/setup.sh:16`). `vitest.config.ts` builds an alias with `.pathname` (`bakers-cli/vitest.config.ts:9`), which yields `/C:/…` on Windows. `code-read`
- CI runs only on Linux: WarpBuild Ubuntu runners (`.github/workflows/checks.yml:227`), with jobs in `node:22` containers (`.github/workflows/checks.yml:157`). The contract tests in `tests/contract/` are bash (`tests/contract/clean-install-acceptance.sh:1`). 114 of the 469 tracked `*.test.ts` files under `bakers-cli/` match `/tmp|chmod|0o[0-7]{3}|'sh'|SIG[A-Z]+|/proc|symlink|execve`. Two test files guard on the platform (`bakers-cli/core/tests/protected-project-paths.test.ts:110`). `code-read`
- First-class native support needs a container-free Windows job, a runner source decision (GitHub-hosted `windows-latest` or a WarpBuild equivalent), and triage of those 114 files. Today's runner label is Linux only (`.github/workflows/checks.yml:227`) ([GitHub runners](https://docs.github.com/en/actions/reference/runners/github-hosted-runners)). `unverified`
- **WSL2:** the install is the Linux path. Risk: a Windows Node on the appended `PATH` shadows a missing Linux `npm`, which `bakers update` spawns by name (`bakers-cli/host/src/update.ts:16`). GitHub offers no WSL runner, so Linux CI stands in for WSL2. Spike: the install with Ubuntu's Node and a user npm prefix passed. `spike-verified` (install; shadowing untested)

### 9. `bakers ui`

- The lockfile has Windows builds of OpenTUI and Bun (`bakers-cli/pnpm-lock.yaml:1233`, `bakers-cli/pnpm-lock.yaml:1302`). The UI re-execs under Bun with `spawnSync` and no shell (`bakers-cli/ui/src/bun-runtime.ts:158`). `code-read`
- On Windows, `npm i -g` has to run `bun`'s postinstall to place `bun.exe`, and that is unchecked (`bakers-cli/pnpm-workspace.yaml:10`, see area 8). `unverified`
- Stop goes through the area 1 probe (`bakers-cli/addons/bakers-ui/src/Entity/conductor/Data/process.ts:216`), and start has the `.cmd` problem from area 8. Rendering, keys and resize in Windows Terminal are unchecked. `unverified`
- **WSL2:** the UI takes the Linux glibc path; off Linux the libc probe returns `unknown` (`bakers-cli/ui/src/bun-runtime.ts:102`). How it looks depends on Windows Terminal. Spike: it rendered in tmux inside WSL. `spike-verified` (tmux; Windows Terminal untested)

## Cost

Developer-days. Each figure comes from the area reading above. "Ongoing" is days per month. Two
area readings gave a single ongoing figure: agents (native 1.5, WSL2 0.25) and runtimes and
workspace (WSL2 0.25 and 0.3; workspace native 1.25 after moving its CI share to area 8). That
figure is the first-class value, and best effort is half of it. The WSL2 ongoing values of areas 2
and 3 are this report's estimate, because the readings called them "close to zero".

| Area | Native one-time | WSL2 one-time | Native ongoing (best effort / first-class) | WSL2 ongoing (best effort / first-class) |
|---|---:|---:|---:|---:|
| 1 Process handling | 9 | 1 | 0.5 / 2 | 0.1 / 0.25 |
| 2 Launch scripts and shell (Git Bash route) | 6 | 1 | 0.5 / 2 | 0.05 / 0.1 |
| 3 Executors (herdr 3, herdr-core 1.5, Rex 2.5 blocked, Orca 2.5) | 9.5 | 2.5 | 1 / 3.5 | 0.05 / 0.15 |
| 4 Runtimes (keep native unisolated; +8 to make Docker work) | 0.5 | 3 | 0.1 / 0.25 | 0.125 / 0.25 |
| 5 Agents (six adapters) | 6 | 1.5 | 0.75 / 1.5 | 0.125 / 0.25 |
| 6 Workspace, DDEV, ports, Tailscale | 10 | 1.75 | 0.6 / 1.25 | 0.15 / 0.3 |
| 8 Install, update and CI lane | 6 | 0.5 | 0.5 / 2 | 0 / 0.1 |
| 9 `bakers ui` | 1.5 | 0.25 | 0.1 / 0.5 | 0 / 0.1 |
| **Total without daemon** | **48.5** | **11.5** | **4.05 / 13** | **0.6 / 1.5** |
| 7 Daemon add-on (Task Scheduler; Service 6) | 3 | 1 | 0.25 / 0.5 | 0.1 / 0.25 |
| **Total with daemon** | **51.5** | **12.5** | **4.3 / 13.5** | **0.7 / 1.75** |

Notes on the figures:

- The workspace area's own 2-day Windows CI lane is counted once, under area 8, which holds the
  Windows CI job and the triage of the 114 POSIX-bound test files.
- The WSL2 column adds up per area, and each area counted its own docs, checks and smoke run.
  Follow-ups 1 to 4 do every WSL2 item the areas list, once:
  - the smoke runs of all areas go into follow-up 1 (1.5 days);
  - the startup checks (`/mnt` paths, Windows binaries on `PATH`, WSL1, Docker Desktop) and bwrap's
    `PATH` filter go into follow-up 2 (3 days);
  - the docs go into follow-up 3 (1.5 days). They cover the filesystem, Docker CE, networking,
    Tailscale, Rex with systemd, keep-alive, re-login and the executor topologies;
  - the daemon goes into follow-up 4 (1 to 2 days).

  That is 6 days without the daemon and 7 to 8 with it. Follow-ups 1 and 3 are done in BAKERS-435,
  so 3 days remain without the daemon and 4 to 5 with it. One item is dropped rather than built: Orca's
  desktop-on-Windows topology (1 day in area 3) goes on the unsupported list. The table keeps 11.5
  and 12.5 as the upper bound.
- The native ongoing figures overlap in the same way: every area counted "no Windows CI" or "a
  Windows CI job". Read 13.5 days/month first-class as an upper bound, and 4.3 best effort as the
  realistic floor.
- Native Docker isolation adds 8 days one-time and about 1 day/month. A PowerShell-native launch
  route instead of Git Bash adds 6 or more days to area 2, and its quoting work repeats in each agent
  addon.

## Unsupported

What stays unsupported under the recommended path (WSL2, best effort):

- Native Windows (PowerShell or cmd). Follow-up 2 makes `bakers conductor start` refuse on `win32`
  and point at WSL2.
- WSL1. bwrap needs WSL2's kernel.
- Checkouts and `~/.bakers` on `/mnt/c` (slow, and file modes are emulated).
- Windows-side executors driving a conductor in WSL: herdr.exe, desktop Orca, the Windows Rex client.
- Docker Desktop's WSL integration for `runtime-docker` and frp direct routing. Docker CE inside the
  distro is the supported setup.
- Windows CI. Linux CI stands in for WSL2.

Under a native option, these would also stay unsupported: outer isolation (bwrap; Docker unless the
8 days are spent), Rex until its vendor ships a Windows CLI, host-port discovery, and Claude
sandbox mode.

## Demand

- Nobody is asking for Windows today. The assignee stated this while planning, and no ticket or
  comment records a requester.
- At the pinned SHA, the only prior art in the repository marked Windows and WSL2 as unverified
  (`docs/agents/isolation-models.md:81`; this change updates that line). `code-read`
- This report records no user numbers, because none exist.

Open questions only people can answer:

1. Which team members or customers work on Windows, and do they run bakers themselves or only use
   the web app?
2. Do they have WSL2 available (Windows 10 2004+ or Windows 11, virtualization allowed by their IT)?
3. Is WSL2 acceptable to them, or does policy or habit require native PowerShell?
4. Do they need Rex or desktop Orca on the Windows side?
5. Who has a Windows machine for the spike and later manual checks?

## Follow-ups (drafts, not created)

### 1. Spike: run bakers in WSL2 on Windows 11

**Done in BAKERS-435** except the Docker Desktop and `/mnt/c` repeats, which were not run, and the
risks no step covered, which stay `unverified`; see [WSL2 spike](#wsl2-spike).

- **Goal:** turn this report's `unverified` WSL2 risks into facts before anything is built.
- **Scope:** on one Windows 11 machine, with Ubuntu in WSL2 and the repository on ext4:
  - `npm i -g @bakers-build/bakers`
  - `bakers conductor start`
  - one ticket run with herdr and Claude in the bwrap runtime
  - `ddev start` with Docker CE in the distro
  - `bakers ports up`
  - `bakers ui`

  Record the result of each step, and repeat once with Docker Desktop's WSL integration and once with
  the checkout on `/mnt/c`. No product code.
- **Acceptance:**
  - Each step above is recorded as pass or fail with its output.
  - Each WSL2 risk in `docs/decisions/windows-support.md` is marked confirmed or refuted.
  - The decision doc is updated to match.
- **Estimate:** 1.5 days.

### 2. Refuse native Windows and check the WSL2 setup at conductor start

- **Goal:** native Windows users get a clear refusal, and WSL2 users get warnings for the known
  traps instead of silent failures.
- **Scope:**
  - `bakers conductor start` on `win32` exits with a message that points at the WSL2 docs.
  - On Linux under WSL (detected through `/proc/sys/fs/binfmt_misc/WSLInterop` or `WSL_DISTRO_NAME`),
    it warns when the project root or `~/.bakers` is under `/mnt/`, when the agent or `npm` binary
    resolves under `/mnt/`, when running on WSL1, and when Docker is Docker Desktop.
  - `runtime-bwrap`'s `softwarePaths` skips `/mnt/*` entries.
  - A herdr executor whose server is not running fails the conductor start, or the claim, with a
    hint to open herdr, instead of claiming the ticket and leaving it stuck.
- **Acceptance:**
  - Unit tests cover each warning and the `win32` refusal.
  - A bwrap test shows that no `/mnt/*` path is mounted.
  - The core tests pass.
- **Estimate:** 3 days.

### 3. Docs: bakers on Windows through WSL2

**Done in BAKERS-435:** `docs/get-started/compatibility.md`, the Windows line in
`docs/agents/isolation-models.md`, and platform badges on the runtime addon pages, rendered from
`bakers.platforms` in each addon's `package.json`.

- **Goal:** one page that gets a Windows user to a working conductor.
- **Scope:** a page under `docs/` covering:
  - the WSL2 install
  - Linux Node in the distro
  - the repository and `~` on ext4
  - Docker CE versus Docker Desktop
  - logging in to agents again inside WSL
  - DDEV inside WSL2
  - networking (localhost, mirrored mode for LAN)
  - Tailscale inside the distro
  - keeping the instance alive
  - the unsupported list from this report

  Also update the Windows/WSL2 line in `docs/agents/isolation-models.md:81` with the spike result.
- **Acceptance:**
  - The page passes the docs check (`cd docs && pnpm build` and the docs script tests).
  - Each claim cites either the spike or an upstream doc.
  - The unsupported list matches this report.
- **Estimate:** 1.5 days.

### 4. WSL2 autostart on Windows logon (after BAKERS-434)

- **Goal:** the conductor in WSL2 starts at Windows logon and stays up.
- **Scope:**
  - Reuse BAKERS-434's systemd user unit inside the distro.
  - Document or generate a Task Scheduler logon task that starts `wsl.exe` for the distro, so the
    instance comes up and stays alive.
- **Acceptance:**
  - After a Windows reboot and logon, the conductor reports `online` without manual steps, shown on
    one machine.
  - The docs page from follow-up 3 describes it.
- **Estimate:** 1–2 days.
