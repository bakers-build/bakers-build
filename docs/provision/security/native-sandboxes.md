---
title: Native sandboxes
description: What each agent's own sandbox blocks and does not block with permissions set to sandbox, and how Git metadata stays writable.
---

# Native sandboxes

What `permissions: 'sandbox'` blocks for each agent. [Agent permissions](/provision/security/execution#modes) explains the modes and the [prerequisites](/provision/security/execution#sandbox-prerequisites).

## Claude in `sandbox` mode

The generated settings set `sandbox.enabled`, `sandbox.failIfUnavailable: true`, `sandbox.allowUnsandboxedCommands: false`, `disableClaudeAiConnectors: true` and allow `Bash`, `Edit(./**)`, `AskUserQuestion` and, with plugins on, `Read` of the agent home's `plugins/`. They run without a prompt. Anything else asks in the run's terminal, because Claude starts in `default` permission mode: `dontAsk` would deny it outright, and no allow rule can permit a write to a protected path such as `.claude/` or `.git`. An unwatched run waits there.

What the default blocks:

- Shell commands that write outside the worktree, `$TMPDIR`, `allow_write` and the workspace's [Git metadata](#git-metadata-in-codex-and-claude-sandboxes).
- Shell commands and Claude's Read tool reading a `deny_read` path.
- Network access from shell commands to hosts outside `network`.
- Your user-level MCP servers from `~/.claude.json`, your personal `~/.claude/settings.json` rules and claude.ai connectors.
- The start itself when the OS sandbox is unavailable; see [Sandbox prerequisites](/provision/security/execution#sandbox-prerequisites).

What it does not block:

- `trusted_commands` (default [none](/provision/security/shared-settings#no-global-tools)) exempts commands from the inner sandbox. Prefer runner tools over broad shell exemptions; any outer runtime still limits the command.
- With `network: ['*']`, a sandboxed command can still reach any host.
- Unconfirmed: whether `--strict-mcp-config` hides plugin MCP servers.

## Codex in `sandbox` mode

What the default blocks:

- Commands that write outside the worktree, configured `allow_write` paths, temporary directories and the workspace's [Git metadata](#git-metadata-in-codex-and-claude-sandboxes).
- Approval prompts: `-a never` makes a refused action fail instead of waiting.
- The MCP servers of your Codex config that `mcp_servers` does not name, whether declared as `[mcp_servers.<id>]` tables, dotted keys or inline tables. A declaration bakers.build cannot read, or a server id that is not a bare key (Codex splits `-c` keys on every dot, so `"my.server"` cannot be addressed), stops the launch with an error instead of leaving the server on.

What it does not block:

- [Trusted commands](/addons/codex/trusted-commands): each `trusted_commands` entry runs outside the sandbox without a prompt.
- **Reads.** Codex's sandbox does not confine reads, so a command can still read `~/.ssh` and `~/.bakers`. Choose an outer boundary when that matters.
- Network access to any host while `network` is not empty.
- [Git metadata](#git-metadata-in-codex-and-claude-sandboxes): objects and refs stay writable, so a run can rewrite branches. Permission-profile support is required; see [Codex security](/addons/codex#security). The hook-trust bypass is not passed, so Codex hooks may stop at Codex's trust prompt.

## Git metadata in Codex and Claude sandboxes

A linked worktree's run writes its Git dir and the shared `objects`, `refs`, `logs`; a main checkout's run, its `.git`. Only existing protected entries (`config`, `hooks`, …) are named; a missing one would become a placeholder. `allow_write` entries inside `.git` are ignored with a warning. Runs push to the same-name branch ([`autoSetupMerge`](/addons/workspace-git#options)).

Known limit (upstream report pending): in a linked worktree, Claude Code creates empty `config.lock`, `config.worktree`, `remotes/`, `branches/` in the shared `.git`; all but `config.lock` persist.

At run end the runner ends processes carrying the run's `BAKERS_RUN_UUID` (Linux).

## Grok in `sandbox` mode

Grok starts with its built-in `workspace` profile in `acceptEdits` mode, or a managed profile extending it when `sandbox.allow_write` is nonempty. MCP tools get a deny rule. Terminal commands can still ask for approval despite the `Bash(*)` allow rule; an unattended run may wait or cancel.

What the default blocks:

- Shell commands that write outside the worktree, `~/.grok/`, the temp directories and explicit `allow_write` directories.
- Every MCP tool, through the `MCPTool(*)` deny rule.
- Claims while the sandbox cannot start; see [Sandbox prerequisites](/provision/security/execution#sandbox-prerequisites).

What it does not block:

- **Reads.** The `workspace` profile reads everywhere, so a command can still read `~/.ssh` and `~/.bakers`.
- Network access to any host.
- `allow_write` includes Git hooks/configuration in granted directories; it provides no Docker isolation.
- Managed profiles require Grok 1.0.70+ and native configuration protection. See [profile lifecycle](/addons/grok#security).
- Unverified: MCP enforcement, macOS managed profiles and unattended container-runtime execution. Failed custom-profile startup never permits bypassing the sandbox.
