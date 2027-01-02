# Tools

<span id="write-an-addon-with-agent-tools"></span>

Give an agent a named operation with declared inputs and a text result. The [Is dirty? example](/addons/build/extend-the-control-panel) provides a complete local package and a ticket button calling the same tool. This page defines the tool API; [Messages](/addons/build/messages) explains ticket requests.

## The contract

Export a `tools` value from the preset. Its type is `Preset['tools']` from `@bakers-build/conductor/contract`. The [dirty-check tutorial](/addons/build/extend-the-control-panel#create-two-files) contains a complete declaration and working handler:

| Field | Meaning |
|---|---|
| `contract` | Required literal `1`. |
| `tools` | Map of tool names to their definitions, such as `git_is_dirty`. |
| `tools.<name>.description` | Explains the operation to the agent. |
| `tools.<name>.input` | Optional input schema; the dirty check omits it and accepts no arguments. |
| `tools.<name>.kind` | Optional `'command'`: a [command tool](/provision/tools-and-integrations#where-tools-run) whose handler runs processes only through `run`. Absent: a code tool, always on the host. |
| `tools.<name>.environment` | Optional `'run'` or `'host'`: offered only to runs whose [runtime](/addons/build/write-a-runtime-addon) runs the environment there; a call elsewhere is refused. Absent: offered everywhere. |
| `handlers(options)` | Async factory returning one implementation per declared tool name. |

Use the [flat input schema](/addons/build/messages#contract-2). With no `input`, the tool accepts no arguments. Unknown keys and invalid values are refused before the handler runs; defaults do not fill in missing required arguments.

`handlers(options)` is an async factory receiving the entry's `with`. Each declared tool needs one handler, and every handler must be declared. Duplicate tool names across addons fail runner startup. Prefix names to avoid collisions.

Types `AddonTools`, `ToolDefinition`, `ToolHandler`, `ToolRequest`, `ToolBinding` and `ToolResult` are exported from `@bakers-build/conductor/contract`.

| Handler request | Meaning |
|---|---|
| `args` | Validated input object; empty when no arguments were supplied. |
| `worktreePath` | Absolute path from the caller's binding. |
| `ticket?` | Optional ticket; an operator call may know only its identifier. |
| `signal`, `logger` | Cancellation signal and runner logger. |
| `callTool(name, args?)` | Calls another tool with the same ticket/worktree and signal. |
| `run(command, { args?, timeoutMs? })` | Command tools only: runs `command` in `sh -c` for the worktree, where its runtime places it, with `args` as `"$@"`; resolves `{ exitCode, output }` with the last 64 KB of output. |

Return `{ text: string }`; throw an error to report failure to the caller. Honour cancellation in any child process or network operation.

**The binding is a security boundary.** Never accept a caller-supplied path, URL or ticket that expands the operation beyond its authorized target. Tool handlers run in the runner's environment, outside the agent's shell sandbox. Validate arguments and target allowlists even when the agent's MCP client approves the call.

## How runs get the server

The runner's serve process exposes a loopback MCP server named `bakers`. A run token binds calls to its ticket/worktree. Tokens are passed through the environment, not command arguments, and are revoked when the run finishes.

- **Claude and Codex:** their launch configuration adds the runner's MCP server. Claude measured runs omit this server and its run variables.
- **Grok, Kimi, OpenCode and Pi:** use `bakers tools` from the running agent's shell.

See [Tools](/provision/tools-and-integrations) for user access and [run security](/provision/security/execution) for harness policy. In particular, stripping `BAKERS_CONDUCTOR_TOKEN` from the shell environment prevents the run-bound CLI route; do not treat an operator-credential fallback as equivalent access.

A runner restart preserves the port and active grants: the runner's [tool gateway](/cli/runner#restart-on-change) holds the port while the runner restarts. If that port is occupied by another program, the runner chooses another and warns; already-running agents need a new dispatch to receive the new endpoint. Endpoint and grant files under `<BAKERS_HOME>/conductors/` are private (0600); do not copy their contents into tickets.

## Call tools from outside an agent

An addon can expose the same functionality through a CLI command or a UI action. The addon must provide that entry point; declaring a tool alone does not create every kind of caller.

Addon commands such as `bakers ports up` call their tool through the runner's private endpoint file and bind the selected worktree. An ordinary `bakers tools` invocation without run variables reaches the site's server instead; it does not select a local worktree's environment. An addon's UI action can send a message whose handler calls a tool for the selected ticket, and addons can call each other's tools on the same worktree.

See [UI actions and messages](/addons/build/messages). Local CLI access and ticket actions have their own authentication and access checks; a tool is not automatically a public endpoint.

## Shipped tools

| Tool | Purpose |
|---|---|
| `ports_up(service?)` | Share a claimed service, or every eligible service when omitted. |
| `ports_down(service?)` | Remove one service's tunnel, or every tunnel for the worktree. |
| `ports_status()` | Return tunnel rows with service, status, local origin and URL. |
| `ports_reap()` | Remove routes for vanished worktrees or services. |
| `provision_up(profile?)` | Run the project's configured provisioning hook/profile, when present. |
| `code_changes()` | Count the ticket branch's changed code per area and store it on the ticket. |

[Ports](/addons/ports) owns transport prerequisites and public-exposure limits. [Provisioning hooks](/provision/add-lifecycle-hooks#provision-on-an-agent-s-request) own profile configuration. A runtime addon can add its own tools.

`provision_up` runs for up to 30 minutes and returns the exit code plus the last 64 KB of output; nonzero exit is an error. The command outlives the caller; another call for the same running worktree/profile joins it.

### Count changed code

`code_changes` is offered to every ticket run, without configuration. It compares the branch with the merge base of the ticket's base branch, replaces the ticket's `code_changes.` [metrics](/skills-and-workflows/ticket-metrics#measurement-definitions) and returns the commit, the base and a Markdown table per [code area](/configuration/project/code-areas). In an isolated run it measures the commits of the last `forge_push`. Without a change it returns no table and removes earlier rows. If the metrics cannot be stored, the table still comes back, with the reason.

## Site tools

The runner also proxies the site's allowed ticket tools through the same server, using its own connection. The run holds no site credential. Reads, searches and lookups (`bakers_ticket_read`, `bakers_comment_read`, `bakers_ticket_search`, `bakers_ticket_list`, `bakers_project_read`, `bakers_label_list`, `bakers_conductor_list`) reach any project or workspace the runner's user may read; the site decides, and its refusal reaches the run unchanged. A create may target another project the user may create in; its parent and blockers must belong to that project. The run may then update the tickets it created there, for example their labels, assignee and runner, under that project's rules; the runner remembers them until it restarts. Every other write stays in the run ticket's project: an update, classification, transition, comment, metric or cancellation naming another project's ticket is refused, and so are blockers and referenced tickets from another project. A thread writes tickets by the same rules; its epic becomes the default parent only in the thread's own project.

The thread tools reach only threads of the run's project. A ticket run gets `bakers_thread_list` and `bakers_thread_read`. A thread gets all of them, with limits, because its agent must not gain rights through another thread: no `worktree` or `labels` at create, no `labels` at start, no start, resume, ticket or context change of a thread that has either, and no end, delete or context change of itself. In a runtime that isolates it can create, start and resume none.

Missing project arguments on supported search/list/create calls mean the run's project. Missing workspace on label listing means that project's workspace. If the site cannot be reached, addon tools remain available and the next listing retries the site.

The operator endpoint does not expose these site tools. Use the available tool listing and schema for exact arguments; see [the CLI reference](/cli/tools).

Source: `bakers-cli/conductor/src/plugins/tools.ts`, `src/core/tool-server.ts` and the agent addons' launch implementations.
