# Read-only threads

**How each harness is kept from writing in a [thread](/get-started/daily-work/talk-in-a-thread) without its own worktree.**

On the host such a thread starts read-only in every `permissions` mode, also `yolo`. The harness enforces this, not bakers.build and not, except for Codex, the operating system. The agent keeps the bakers.build tools, so it can still propose and create a ticket. A harness without a read-only mode ends the thread with that reason. In a [runtime that isolates](/configuration/slot-catalogs#a-thread-s-sandbox) it may write, because it works in a throwaway copy.

| Harness | How it starts | What still applies |
|---|---|---|
| `claude` | `--tools` names only tools that read, ask or load a skill, `--disallowedTools` denies the writing ones, `--strict-mcp-config` leaves only the `bakers` server | your own hooks |
| `codex` | `--sandbox read-only -a never`, without plugins, your MCP servers and any command rule, since a rule lets a command leave the sandbox | your own hooks |
| `grok` | `--tools` names only tools that read or ask; `--permission-mode dontAsk` refuses the tools of every MCP server but `bakers`, which an agent file in `~/.cache/bakers/agent-homes/grok/` adds | a rule in your Grok configuration that allows another MCP server's tools |
| `opencode` | an agent `bakers-read-only`, passed in `OPENCODE_CONFIG_CONTENT`, denies every tool but those that read or ask and those of `bakers`; the agents `build` and `plan` are off | your plugins |
| `pi` | `--tools` allows only `read`, `grep`, `find`, `ls` and the tools of `bakers`, which a small extension of the addon adds | your extensions, whose own code can do anything |

## Options that end the thread

An option in the agent's `args` that could give write access back ends the thread, and the reason names the option.

| Harness | Options |
|---|---|
| `claude` | `--tools`, `--allowedTools`, `--disallowedTools`, `--worktree` |
| `codex` | `--add-dir`, `--profile`, `--enable`, `--yolo`, `--full-auto`, and every `-c` key that does not start with `model` |
| `grok` | `--tools`, `--disallowed-tools`, `--always-approve`, `--allow`, `--allowedTools`, `--agent`, `--agents`, `--cwd`, `--worktree` |
| `opencode` | `--agent` |
| `pi` | `--tools`, `--exclude-tools`, `--no-tools` |

## Codex asks once for some projects

Codex loads rules, hooks and servers from a project's `.codex` folder. A checkout that has one, or that is a linked Git worktree, therefore opens as an untrusted folder, where they stay off. Codex asks once in the terminal: choose *Open restricted*. Your saved trust does not change.

A read-only Codex starts in the same private home as with [trusted commands](/addons/codex/trusted-commands), so it needs a file-backed login too.
