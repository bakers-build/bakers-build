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
- **Stronger isolation:** the [Bubblewrap or Docker runtime](/agents/isolation-models). Both are **experimental** and run each agent in a fresh clone.

The run prompt follows the runtime: on the host it tells the agent to touch no file outside the worktree and to install only the project's own dependencies, inside the worktree or its containers; an isolating runtime adds no such rule. Change it with the [runtime prompt](/configuration/slot-catalogs#runtime-prompt).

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
