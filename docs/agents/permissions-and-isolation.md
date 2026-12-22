---
title: Agent permissions and isolation
description: What limits an agent on your machine, which permission mode to choose, and where each layer is explained in detail.
---

# Agent permissions and isolation

An agent runs commands on your machine. Three layers limit what it can reach: permissions, isolation and tools.

<span id="security"></span><span id="choose-both-layers"></span><span id="model-addon-runtime-or-tool"></span><span id="tools-and-isolation-strategy"></span><span id="provision-up-and-addon-tools"></span>

```mermaid
flowchart LR
  subgraph Isolation
    subgraph Permissions
      Agent
    end
  end
  Agent --> Tools
  Credentials --> Tools
  Tools --> App
  Tools --> Forge
  Tools --> Preview
```

**Permissions** decide what the agent may do. **Isolation** decides what its process can see. **Tools** do the rest outside both, with credentials the agent never holds.

## What should I choose?

- **Your own machine, your own tickets:** `system`, the default. The agent uses your own harness settings.
- **A shared or remote worker:** `sandbox`, after its [prerequisites](/provision/security/execution#sandbox-prerequisites).
- **Stronger isolation:** a sandbox around the whole agent. [Three ways to run a ticket](#three-ways-to-run-a-ticket) compares host, Docker and VM. [Choose a sandbox](/provision/security/execution#choose-a-sandbox) ranks them, with the checks for each.

The run prompt follows the runtime: on the host it tells the agent to install nothing and touch no file outside the worktree; an isolating runtime adds no such rule. Change it with the [runtime prompt](/configuration/slot-catalogs#runtime-prompt).

## Three ways to run a ticket

| | `system`: on the host | Docker: a container per run | VM: a microVM per ticket |
|---|---|---|---|
| **How it works** | The agent is a normal process of your user | The agent runs in a container, in a fresh clone | The agent, DDEV, the project's scripts and Git run in their own Linux |
| **The agent can reach** | Everything your user can: files, logins, network | Its clone and the mounted paths; every host, or only listed ones with `egress: 'allowlist'` | Its VM and the worktree; only listed hosts |
| **Shares the host's kernel** | Yes | Yes on Linux | No |
| **Model credential** | With the agent | On the host with the allowlist, otherwise with the agent | On the host; exception: a subscription token under sbx |
| **Run token** | With the agent | In the container | On the host |
| **Project commands** | Directly on the host | On the host, as fixed `provision_exec` keys | Freely in the VM, through the `ddev` tool |
| **Needs** | Nothing | A container engine | Linux with KVM |
| **Choose it for** | Your own machine and tickets you trust | Isolation where no VM can run | Isolation as the default, above all for DDEV projects |

[Bubblewrap](/addons/runtime-bwrap) is a fourth, smaller way for Linux without a container engine: it limits the files the agent sees, but shares the host's kernel and network.

### Which VM: microsandbox or sbx

| | [microsandbox](/addons/runtime-microsandbox) | [sbx](/addons/runtime-sbx) |
|---|---|---|
| **Recommendation** | Default | Only where it is already in use; no new features |
| **Account and license** | None, Apache-2.0 | Docker account, proprietary |
| **Background service** | None | One daemon for all VMs; if it fails, all of them stop |
| **New VM ready** | 7 s | 95 s |
| **Site installed and ready** | 141 s | 412 s |
| **Highest memory of one VM** | 3.2 GiB | 8.6 GiB |
| **Refused hosts** | Not reported: a missing host shows only as a failed download | Reported |
| **Version** | Exactly msb 0.8.7, a beta | Measured with 0.51.0 |

The numbers are medians from one machine; [how they were measured](https://github.com/bakers-build/bakers-build/blob/next/docs/decisions/microsandbox-vs-sbx.md). To pick and configure one, go through the checks in [Choose a sandbox](/provision/security/execution#choose-a-sandbox).

<span id="configure-and-verify"></span>

## Configure and verify

- `bakers agents` shows each agent's effective mode and rules.
- `bakers runner check` checks the sandbox prerequisites on this host.

## Details

<DocTiles :tiles="[
  { title: 'Agent permissions', text: 'Modes, native sandbox prerequisites, read and write rules, network and MCP limits per harness.', link: '/provision/security/execution', icon: 'terminal', meta: 'Choose allowed actions →' },
  { title: 'Configure permissions', text: 'Set permissions once for every agent in the machine agents block, decide what a project may change, and see what each harness applies.', link: '/provision/security/shared-settings', icon: 'settings', meta: 'Configure →' },
  { title: 'Isolation models', text: 'Compare sandboxes, runtimes, containers and VMs, with support by agent and platform and known limits.', link: '/agents/isolation-models', icon: 'layers', meta: 'Choose a boundary →' },
  { title: 'Tools and integrations', text: 'How the agent starts the app, runs checks, pushes and shares a preview without leaving its sandbox.', link: '/provision/tools-and-integrations', icon: 'plug', meta: 'Understand tools →' }
]" />

Also: [API keys and service accounts](/provision/security/api-keys-and-service-accounts), [Access and data](/provision/security/access-and-data), [Write a runtime addon](/addons/build/write-a-runtime-addon).

**Next:** [verify independent operation](/provision/guide#verify-independent-operation), then [run a ticket](/get-started/run-the-first-ticket).
