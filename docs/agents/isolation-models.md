---
title: Isolation models
description: Detail page comparing native agent sandboxes, outer runtimes and operator-provided boundaries, with support and known limits by agent and platform.
---

# Isolation models

This page compares isolation boundaries in detail. For a short comparison of host, Docker and VM start with [Agent permissions and isolation](/agents/permissions-and-isolation#three-ways-to-run-a-ticket), which also explains how they combine with permissions and tools.

## Status words

- **Supported**: released integration; native prerequisites checked by `bakers runner check`. No blanket security/platform guarantee.
- **Experimental**: opt-in on `next`, unreleased as checked on 13 November 2026; may change.
- **Operator-provided**: you supply the boundary; Bakers does not manage it per run.
- **Not integrated**: no Bakers backend.
- **Unverified**: no live evidence for that combination; preflight/unit tests do not prove isolation.

<span id="isolation-models-1"></span>
<span id="separation-and-permissions"></span>

## Isolation boundaries

The model names below describe boundaries, not addon packages or callable tools. Activation is in the next table. A Git worktree and the agent home separate files and settings but are no OS boundary; [agent permissions](/provision/security/execution) restrict actions inside whichever boundary you choose.

| Model | What is inside | Kernel | Bakers status | Main limit |
|---|---|---|---|---|
| Own OS user | Processes/files governed by that user | Host | Operator-provided | Shared services and readable files remain reachable |
| Native harness sandbox | Harness-defined actions; Claude shell commands/children | Host | Supported: Claude/Codex/Grok; Not integrated: OpenCode/Pi/Kimi | Scope and read/network restrictions vary |
| Outer process sandbox | Entire agent and locally started children | Host | Experimental: Bubblewrap runtime addon | Linux, fresh run clone, shared network; Claude prepared only |
| Container per run | Agent and children in their own container | Host on Linux; engine VM on macOS | Experimental: Docker runtime addon | Claude prepared only; macOS/rewritten allowlist Unverified |
| Runner container | Runner and all runs in one container | Container host | Operator-provided | No automatic separation between those runs |
| gVisor | Container processes behind user-space kernel | User-space kernel backed by host | Not integrated | Compatibility/performance need verification |
| MicroVM per ticket | Agent, worktree and DDEV with their own guest OS | Separate guest | Experimental: microsandbox and sbx runtime addons | Linux with KVM; the runs of one ticket share its VM |
| Dedicated VM/host | Entire execution machine | Guest/dedicated host | Operator-provided | No automatic assignment per run |

Bubblewrap and Linux containers share their host kernel. Mounts, privileges, networking and sockets determine access; Docker alone is not stronger.

## How to achieve a boundary

| Desired boundary | Bakers integration or operator work | Activation |
|---|---|---|
| Native sandbox | Agent addon maps policy to harness settings | `permissions: 'sandbox'`; satisfy native prerequisites |
| Outer process sandbox | [Bubblewrap runtime addon](/addons/runtime-bwrap) | Select that machine runtime; example below |
| Container per run | [Docker runtime addon](/addons/runtime-docker) | Select that machine runtime; Podman CLI configurable, not separately live verified here |
| Own user, runner container, dedicated VM/host | Operator provisions the environment | Start the runner there with scoped credentials |
| MicroVM per ticket, DDEV inside | [microsandbox](/addons/runtime-microsandbox) or [sbx](/addons/runtime-sbx) runtime addon | Select that machine runtime; Linux/KVM |
| Another per-run backend | No shipped gVisor backend | [Write a runtime addon](/addons/build/write-a-runtime-addon); implement and verify the boundary yourself |

## Native sandbox vs. outer runtime

Claude's native Linux sandbox already uses **Bubblewrap**, plus `socat`. Its OS boundary covers shell commands and their children. Built-in file and web tools follow separate permissions; hooks and local MCP processes are outside that inner shell boundary. bakers.build adds Read-deny rules for Claude's file tool. Whether strict MCP configuration hides plugin MCP servers remains unverified.

Outer `runtime-bwrap` encloses the **whole Claude process**, file tools and locally started children, preserving permission mode. Already-running host services stay outside.

Combine them for a restricted process filesystem plus finer shell policy, given nested sandbox prerequisites. Claude shell egress rules are not a process-wide domain allowlist: `runtime-bwrap` shares networking. Trusted commands leave the inner sandbox but remain inside the outer runtime.

## Outer runtimes (`runtime` slot)

The [`runtime` slot](/addons/slots#runtime-where-a-run-starts) selects execution location (default: host); the executor selects the terminal. Select one runtime in `~/.bakers/machine.config.js`:

```js
addons: [
  // Add one runtime to the existing entries.
  { use: '@bakers-build/addon-runtime-microsandbox', with: { msbHome: '/srv/msb' } },
  // Or: { use: '@bakers-build/addon-runtime-docker', with: { egress: 'allowlist' } },
  // Or: { use: '@bakers-build/addon-runtime-bwrap' },
],
```

[Bubblewrap options](/addons/runtime-bwrap#options) and [Docker options](/addons/runtime-docker#options) describe explicit path grants and network choices. Neither runtime changes `permissions` or fixes missing native sandbox prerequisites.

## Support by agent and platform

Native columns describe adapter integration; runtime columns describe the outer boundary independently. Evidence gaps still apply.

| Agent | Native Linux | Native macOS | `runtime-bwrap` Linux | `runtime-bwrap` macOS | `runtime-docker` Linux | `runtime-docker` macOS |
|---|---|---|---|---|---|---|
| Claude | Supported: Bubblewrap + socat, user/network namespaces | Supported: Seatbelt | Experimental: Claude preparation exists | Not integrated: Linux only | Experimental: Claude preparation and default image installation exist | Unverified: Claude preparation exists; macOS not tested |
| Codex | Supported: own sandbox; `codex sandbox true` probe | Supported: Seatbelt | Unverified: Codex preparation exists | Not integrated | Unverified: Codex preparation and default image installation exist | Unverified: Codex preparation and default image installation exist |
| Grok | Supported: Landlock; managed `allow_write` also needs Bubblewrap | Supported integration: Seatbelt; managed profiles Unverified | Unverified: Grok preparation exists | Not integrated | Unverified: Grok preparation and default image installation exist | Unverified: Grok preparation and default image installation exist |
| OpenCode | Not integrated: no Bakers OS sandbox | Not integrated | Unverified: OpenCode preparation exists | Not integrated | Unverified: OpenCode preparation and default image installation exist | Unverified: OpenCode preparation and default image installation exist |
| Pi | Not integrated: no Bakers OS sandbox | Not integrated | Unverified: Pi preparation exists | Not integrated | Unverified: Pi preparation and default image installation exist | Unverified: Pi preparation and default image installation exist |
| Kimi | Not integrated: no permissions policy | Not integrated | Unverified: Kimi Code preparation exists | Not integrated | Unverified: Kimi Code preparation and default image installation exist | Unverified: Kimi Code preparation and default image installation exist |

**Windows / WSL2: Experimental.** Inside a WSL2 distribution, a ticket run with herdr and Claude started on the `system` runtime and in `runtime-bwrap` on Windows 11; other agents and `runtime-docker` are not checked there. Native Windows is not supported. Setup and limits: [Compatibility](/get-started/compatibility#windows-through-wsl2).

Grok's MCP deny-rule enforcement, macOS managed profiles and unattended container execution remain unverified. Native prerequisites are listed in [Run security](/provision/security/execution#sandbox-prerequisites).

## Experimental runtimes: known limits

Release alone does not remove Experimental status. Existing Linux runs provide limited evidence; this overview adds no live checks or broader guarantee.

| Runtime | Known limits |
|---|---|
| Bubblewrap | Linux only; requires `bwrap` and allowed user namespaces, including inside a Coder container. Requires a workspace that provides a run clone. Shares networking, including localhost; no egress allowlist or separate resource limits. Every agent addon has run preparation; only Claude's is backed by live runs. User hooks fail inside the runtime. |
| microsandbox | Linux/KVM only; needs x64, msb 0.8.7 and a root-created `MSB_HOME`. Every agent addon has an installation command for the image; only Claude's is backed by a live check. Refused hosts are not reported. [Limits](/addons/runtime-microsandbox#limits). |
| sbx | Linux/KVM, `sbx` and a Docker account. Live runs recorded only in a test setup. Claude only, its credential inside. [Limits](/addons/runtime-sbx#limits). |
| Docker | Every agent addon has run preparation and an installation command for the default image; only Claude's and Codex's are backed by live runs. Rewritten allowlist mode has no live check. macOS is untested; host networking cannot reach the host there. User hooks fail inside the runtime. The default image lacks `bwrap`/`socat`: native sandbox mode fails closed and consumes retries unless an operator image supplies the tools and working nested namespaces. |

These runtimes work in a fresh clone of the ticket branch: uncommitted changes to tracked files return only as a stash, and only checked commits come back ([isolated Git delivery](/provision/security/shared-settings#isolated-git-delivery)). With Docker and Bubblewrap, project hooks and command tools run on the host; each must start in a locked path, but only that entry point is checked. With microsandbox and sbx they run in the VM ([where runner tools run](/provision/tools-and-integrations)). User hooks inside runtimes have separate limits. Read mounts expose contents; write grants allow deletion. Review mounts and credentials.

`bakers runner check` probes only the host; its runtime warning does not block dispatch. Missing outer prerequisites prevent launch; missing inner prerequisites fail the protected run without switching modes.

## Configuration at a glance

Use **`permissions: 'sandbox'`** for native harness policy; `sandbox` is a separate options object. Default mode is `system`; `custom` is harness-specific; [other modes](/provision/security/execution#modes) are listed under Agent permissions › Modes. No mode selects an outer runtime.

[Agent permissions](/provision/security/execution) documents modes, native prerequisites, read/write rules, trusted-command exceptions, network defaults and MCP limits. [Shared settings](/provision/security/shared-settings#harness-support) shows applied/skipped/rejected keys. Inspect effective rules with `bakers agents`. A host preflight does not verify a runtime environment.

## Not covered by any model

The agent can edit/delete granted files, including scripts host tools later execute. A container or VM does not make host execution safe. Review runner tools, project/Git hooks, Git configuration and worktree automation separately.

Passed credentials remain usable. Scope secrets, network and sockets: a host Docker socket can grant control beyond the container. Cached agent homes are not credential vaults or run separation; private runtime homes are distinct.

Remote MCP and host services enforce their own permissions; allowed requests can cause host actions outside either boundary.

## Choose a model

1. For trusted work, inspect `system` policy and tools.
2. For untrusted tickets, use supported native `sandbox`; check prerequisites and read/network gaps.
3. For host separation, provision a user, runner container or VM with scoped credentials. Assess separation between runs independently.
4. For a boundary around the whole agent, take the first runtime that passes in [Choose a sandbox](/provision/security/execution#choose-a-sandbox). All of them are Experimental: read their limits above.
