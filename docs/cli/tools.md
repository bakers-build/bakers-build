# bakers tools

`bakers tools` lists, describes and calls the bakers.build server's named tools over its MCP endpoint, bound to the same connection `bakers ui` uses. Agents with the MCP connector call them natively, everyone else through `bakers tools`.

Inside a runner run (`BAKERS_CONDUCTOR_URL` and `BAKERS_CONDUCTOR_TOKEN` set), `bakers tools` calls the run's [`bakers` server](/addons/build/tools#site-tools) with the run token and needs no connection config. Only reads, creates and updates of its new tickets leave the run's project. Name a tool plainly (`bakers_ticket_read`); the `tool_api__` wire name works too.

`bakers info` prints project and workspace context.

## Synopsis

```
bakers tools [<global options>] [<wire name>] [--schema] [--data <json|@file>] [--param <key=value>]...
```

| Form | What it does |
|---|---|
| `bakers tools` | List the tools the server offers you |
| `bakers tools <wire name> --schema` | Print the tool's input schema and, when it has one, its output schema |
| `bakers tools <wire name> --data @args.json` | Call the tool with the arguments in `args.json` |
| `bakers tools <wire name> --data '<json>'` | Call it with inline JSON arguments |
| `bakers tools <wire name> --param key=value` | Set one argument; repeatable, and wins over the same key in `--data` |

Use `--data @file` for longer values.

## Global options

| Option | Meaning |
|---|---|
| `--config <path>` | Connection file to use; overrides every id-based selector |
| `--connection <id>` | Named connection, `~/.bakers/connections/<id>.js` |
| `--connections-dir <path>` | Directory that holds the named connections (`$DROPSH_CONNECTIONS_DIR`) |
| `--auth-profile <id>` | Auth profile to use; overrides the active profile and `$DROPSH_AUTH_PROFILE` |

Global options follow the subcommand: `bakers tools --connection staging`. The connection is chosen by the same rule as in `bakers ui`: [Connection selection](/configuration/connection#which-connection-is-used). Sign-in and profiles: [bakers auth](/cli/auth).

## Results and exit codes

JSON results on stdout, errors on stderr.

| Exit | Meaning | Next |
|---|---|---|
| `0` | Success; JSON result on stdout | Use the result |
| `1` | The tool refused (`E_TOOL`), e.g. an unknown ticket; the message names the cause | Correct only the arguments the message shows wrong |
| `2` | Configuration error | `bakers config check --scope connection` |
| `3` | Authentication: credentials missing, expired or rejected | `bakers auth status`, then `bakers auth login` |
| `4` | Validation (`E_VALIDATION`): unknown tool, unreadable or invalid `--data`, or arguments outside the input schema. Nothing was sent | Fix the arguments against `--schema` |
| `5` | HTTP or protocol error (`E_HTTP`); `details.status` `0` means the response was lost | See the rule below |
| `6` | Plugin error | Check the connection's `plugins` |

**An uncertain write is not a failure.** A write that timed out or ended with exit `5` may have been applied. The CLI sends each call once; never resend it. Read the ticket back (`bakers_ticket_read`) or search for the object first, and act only on what the read shows. Likewise, a failed read or search proves no absence.

## Tools

Paged lists take optional `limit` (1 to 100, default 50) and `offset` (default 0) and return `next_offset`, `null` on the last page. `bakers tools <wire name> --schema` is authoritative for every argument.

| Tool | Arguments | What it does |
|---|---|---|
| `bakers_user_read` | optional `user` (e-mail or username) | You or a teammate: profile, team roles, machines and runners with `conductor_id` and `assignment` |
| `bakers_user_search` | `query` | Users whose full name or username contains `query`, any case |
| `bakers_workspace_list` | `limit`, `offset` | Your workspaces |
| `bakers_workspace_info` | `workspace` | Details, `vpn_login_server`, ranked members |
| `bakers_group_list` | `workspace`; optional `group` | A workspace's groups, or one group's subgroups |
| `bakers_group_create` | `workspace`, `name`; optional `description` | Create a group |
| `bakers_team_list` | `workspace` | A workspace's teams |
| `bakers_team_create` | `workspace`, `name` | Create a team |
| `bakers_team_members` | `team` | A team's members and roles |
| `bakers_reference_options` | `ticket` or `project`, `field` | Accepted field values |
| `bakers_project_list` | optional `workspace`, `group`, `query` | Reachable projects, with `key` and `uuid` |
| `bakers_project_read` | `project` (prefix or UUID) | One project: group, teams, repository, coder configuration, environments |
| `bakers_project_create` | `group`, `name`; optional `teams`, `description`, `repository`, `coder_config` | Create a project |
| `bakers_project_update` | `project`; `repository` (`url`, `default_branch`, `branch_convention`) or `key` | Change repository or prefix (new tickets only); needs `edit bb_project` or `update own bb_project` |
| `bakers_environment_create`, `_update`, `_delete` | `project`, `environment`, `name`, `branch`, `base_url` | Manage environments |
| `bakers_conductor_list` | `project` | Runners with status, `machine` (machine_id), `owner`, `assignment`, `autostart` and `executor` |
| `bakers_conductor_update` | `conductor`, `autostart` | Set [daemon](/addons/daemon) autostart; owner only |
| `bakers_machine_list` | optional `workspace` (UUID), `conductor_uuid` | Visible machines: `machine_id`, `label`, `connection_url` (direct or private), `max_parallel`, `tickets_taken`, `current_load`, `assignment` and `daemon` state |
| `bakers_thread_list`, `_read`, `_create`, `_start`, `_end`, `_resume` | `project`, `ticket`; `conductor`, `title`, `worktree`; or `thread`; `labels` (`_create`, `_start`) | [Threads](/get-started/daily-work/talk-about-a-ticket) (`reason`, `branch`); owner-only writes |
| `bakers_label_list` | `workspace`; optional `query` | A workspace's labels |
| `bakers_ticket_read` | `ticket` (identifier or UUID); optional `newest` (default 2), `types` | A ticket with canonical absolute `url`, stored `origin`, `created`, `changed`, `import`, `priority`, `reviewers` and `assignee` (see below), its `newest` comments per `types`, oldest first; `comment_facets`: per comment `type` and `author`, the `count` and `newest` time of all readable comments; and `deployments`: each ship ticket that carries it, with its `identifier` and `environments` |
| `bakers_comment_read` | `ticket`; optional `ids`, `type`, `author` (lists), `newest` (per type when `type` is given) | A ticket's readable comments matching every given filter, oldest first; no filter returns all |
| `bakers_ticket_search` | `query`, `branch_name` or `filters`/`facets`; optional `project` | Tickets by text, branch or [filters](/cli/ticket-search) |
| `bakers_ticket_list` | `project` (UUID); `limit`, `offset`; optional `closed` (bool), `sort` (`id` or `-changed`) | Readable tickets, closed ones too, oldest first: `id` (UUID), `identifier`, `title`, `url`, `origin`, `state`, `links` (`uri`, `title`), `labels` (names), `frozen`, `frozen_at` (ISO 8601 or `null`), `parent` (UUID, `null` when unreadable), `closed`, `ticket_type`, `changed` and `active_run` (`id`, `state` or `null`) |
| `bakers_ticket_create` | `title`, `workflow`, `project`; optional `description`, `type`, `recipe`, `parent`, `branch_name`, `base_branch`, `assignee`, `reviewers` (user UUIDs), `blocked_by`, `priority`, `origin` | Create a ticket; returns `title`, `url` and `origin` too. Ineligible people are skipped |
| `bakers_ticket_import` | create inputs except `base_branch`, plus `origin`, `created`; optional `changed`, `state`, `author`, `number` | Workspace leads: import with source times, state, author and number; no mail, no run |
| `bakers_ticket_update` | `ticket`; any of `title`, `description`, `conductor`, `assignee`, `frozen`, `priority`, `time_estimate`, `origin`, `base_branch`, `parent`, `milestone`, and `_add`/`_remove` lists of `labels`, `environments`, `referenced_tickets`, `reviewers`, `links`, `blocked_by` | Edit a ticket; omitted values stay; `assignee` takes a user UUID or `""`; `priority: 0` and `""` for `origin`, `base_branch`, `parent` or `milestone` clear them; a [forbidden](/configuration/project/runners-and-variants#who-may-assign-this-runner) `conductor` is refused; closed tickets take only `time_estimate`/`origin` |
| `bakers_ticket_classify` | `ticket`; `recipe`, `type` or both | Set them by name |
| `bakers_ticket_transition` | `ticket`; `state`, `links` or both | Change the state or add links |
| `bakers_ticket_template_run` | `template` (UUID); optional `title`, `description`, `workflow`, `project`, `conductor`, `labels`, `target_state` | Run a ticket template |
| `bakers_run_list` | `ticket`; `restartable` also `machine_id` or `conductor` | A ticket's runs, or [Restart runs](/addons/bakers-ui/tickets#restart-a-ticket) candidates |
| `bakers_activity_list` | `ticket` or `project` | Its activity feed |
| `bakers_change_list` | optional `last`, `limit` (1 to 500, default 200) | [What changed](#what-changed-since-the-last-call) since your last call |
| `bakers_comment_create` | `ticket`, `type`, `body` | Create a comment |
| `bakers_metric_write` | `ticket`, `name`, `rows`; optional `label` | Record a measurement ([Ticket metrics](/skills-and-workflows/ticket-metrics)) |
| `bakers_run_cancel` | `ticket`, `machine_id` or `runs`, `reason` | Cancel a ticket's active runs, your machine's, or the given `runs` (all or nothing) |
| `bakers_ticket_restart` | `tickets`, `reason` | Restart tickets as they are now |
| `bakers_inbox_send` | `ticket`, `message` (e.g. `ports.tunnel`); optional `payload` | Send an addon message to the ticket's runner, under the web UI's access and payload rules, and wait up to 30 s. Returns `id`, `status` (`pending`, `running`, `done` or `failed`) and the Markdown answer `markdown`; `failed` is the addon's answer, a refusal is a tool error |
| `bakers_inbox_read` | `message` (the UUID `bakers_inbox_send` returned) | Its current `status` and `markdown` |
| `bakers_milestone_*` | | [Milestones](/cli/billing-sheet-tools#milestones) |
| `bakers_billing_account_*`, `bakers_billing_sheet_*`, `bakers_worklog_billing_list`, `bakers_billing_hours`, `bakers_worklog_report` | | [Billing](/cli/billing-sheet-tools) |

`bakers tools` lists everything your identity may call here. Type, recipe and label names are reused, or created in the ticket's workspace.

## Writing tickets and comments

`reviewers_add` and `reviewers_remove` take user UUIDs of active accounts eligible in the ticket’s workspace. Unknown, blocked and ineligible accounts receive the same refusal; the whole update rolls back.

`links_add` takes `[{uri, title?}]`: an exact stored URI updates its title in place; omitted `title` preserves it and `""` clears it. A new URI appends a link; duplicate URIs collapse and the server derives their kind. `links_remove` takes exact URIs. An invalid link refuses the whole update. Omitted/null lists and `[]` are no-ops; `_remove` ignores absent entries; an entry in both lists refuses the call.

An added blocker (identifier or UUID) must be readable, open, in the same project and free of cycles, or the call stores nothing. Read returns readable `blocked_by`, `parent`, `children` and `blocks` (tickets waiting for it) as `{identifier, title, state}`; create and update return `parent` and `base_branch`.

Read, create and update return `reviewers: [{uuid, name, mail}]` and `assignee: {uuid, name, mail} | null`; `mail` is null without permission to view that user’s mail. Unreadable ticket fields are not disclosed. Update also returns saved `links: [{uri, title}]`. Read/list return the canonical absolute `url` and stored `origin` (null when absent or not readable).

`bakers_ticket_transition` changes state; the server maps the target state to an allowed transition and refuses an invalid one. Rich-text values, a ticket's `description` and a comment's `body`, are GitHub-flavored Markdown, tables included. Raw HTML, `<table>` included, is removed. `branch_name` on `bakers_ticket_create` makes a carrier ticket on a long-lived integration branch that its sub-tickets base on. Omitted, the server derives `feat/<identifier>-<title>`; either way it is frozen.

`base_branch` is a git branch name, unchecked against the repository; unset, it is the parent's `branch_name`, else the project's default branch, else `main`. Set it only when the requester asked for it. A ticket with a parent takes none: both together are refused, except pairs already stored. Update refuses `base_branch` and `parent` during a run, in `review` or closed.

Conventional comment types and who writes them: [Follow a ticket](/get-started/daily-work/follow-a-ticket). A run's own identity may comment only on the ticket it claimed and that ticket's descendants; an identity whose rank lets it edit the ticket is exempt. Reads never show unpublished comments, such as submitted reviews that are not yet published.

Anything without a tool, such as file uploads or template edits, happens in the web application.

## What changed since the last call

`bakers_change_list` lets a client that keeps its own copy of the data ask only for what is new. It lists the tickets, runs, threads and comments that were added, changed or deleted, in all projects you can read, no matter who wrote them.

1. Call it without `last`. The answer has `full_read: true` and a number `last`. Read everything you need once, after this call.
2. Pass that number as `last` with the next call. `changes` holds one line per entity: `type` (`bb_ticket`, `bb_run`, `bb_thread` or `bb_comment`), `uuid` and `operation` (`added`, `changed` or `deleted`). Read the entities you keep, and drop the deleted ones.
3. Keep the new `last`. With `more: true`, call again right away, also when `changes` is empty.

Entries are kept for 30 days. `full_read: true` means that the log cannot tell all that you missed: `last` was left out, unknown or too old, or the server was updated. Read everything once more and go on from the new `last`.

- The number is not a time and can skip values. Never calculate with it.
- An entity can come again although you know its current state, for example a ticket whose run or comment changed.
- A ticket moved to another project is `deleted` for readers of the old one and `added` for readers of the new one. Its runs and comments are not listed, so read them with the ticket.
- Projects you gain or lose are not listed. Compare `bakers_project_list`.

## Examples

```sh
# what the server offers, and the arguments one tool takes
bakers tools
bakers tools tool_api__bakers_ticket_create --schema

# a ticket with every comment
bakers tools tool_api__bakers_ticket_read --data '{"ticket":"<identifier>"}'

# the projects of a workspace, on another connection
bakers tools --connection staging tool_api__bakers_project_list --param workspace=<workspace uuid>

# move a ticket to review: write to-review.json, then call
#   {"ticket": "<identifier>", "state": "review"}
bakers tools tool_api__bakers_ticket_transition --data @to-review.json
```
