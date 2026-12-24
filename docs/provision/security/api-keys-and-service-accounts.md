---
title: API keys and service accounts
description: Create personal keys or workspace service accounts for automation and verify their access.
---

# API keys and service accounts

Use your signed-in account to create a personal key for scripts, or ask a workspace administrator for a service account. A key acts with its account’s current permissions. The generated machine UUID identifies a host; it is not an authentication credential.

## Put credentials at the operation boundary

[Agent permissions](/provision/security/execution), [isolation](/agents/isolation-models) and account authorization control different things. A sandbox cannot reduce the server rights of a credential deliberately provided to a run.

For operations exposed through [runner tools](/provision/tools-and-integrations#work-across-permissions-and-isolation), keep the required credential with the integration. Forge tools can deliver work using the runner's forge token; the agent needs permission to call the tool, not the token value. The tool still checks scope and authorization. A credential passed directly to an agent remains usable within its accessible environment.

Give the worker only the project access it needs. Separate model-provider credentials from server/forge credentials, and inspect what a tool returns: secrets in results can enter model requests or transcripts. Tools that run worktree code also expose their execution authority to that code.

## Personal API keys

Every signed-in user creates, lists and revokes their own keys under **Account → API keys**. No administrator is involved.

| Fact | Value |
|---|---|
| Acts as | You, with your current ranks and permissions; a rank change applies on the next request |
| Sign-in type | Client credentials with the `bb:session` scope; tokens live 300 seconds; the client obtains another using the key |
| Lifetime | 90 days by default, at most 365 |
| Secret | Shown once, at creation; store it in an environment variable, never in a repository |
| Revocation | Immediate; every token issued for the key stops working in the same request |

After creation the dialog offers two ready snippets that reference the secret's environment variable: a prompt for your agent, and the CLI connection setup.

::: details Per CLI
```sh
export BAKERS_CONSUMER_SECRET=<the secret>
bakers config init --scope connection --auth-type client_credentials --client-id <client id> --secret-env BAKERS_CONSUMER_SECRET
```
:::

Revoke keys you no longer need and remove their copies from CI secrets. Leaving a team changes access on the next request but does not delete the key.

### Use a key as bearer on `/mcp`

A client that can only send a fixed header and cannot refresh a token, such as a bot reading its settings from an env file, may send the key itself to the MCP endpoint:

```http
POST /mcp
Authorization: Bearer <client id>:<secret>
```

The client id and secret are the two values the key dialog shows, joined by one `:`. A service account's key works the same way.

| Fact | Value |
|---|---|
| Acts as | The key's owner with their current permissions, exactly like a token from the key |
| Lifetime | The key's own: until it is revoked or disabled, its expiry date passes, or its owner is blocked. There is no 300-second token limit |
| Refused | Every such case, a wrong secret and an unknown key get `401` with `error="invalid_token"`; nothing falls back to anonymous access |
| Where | `/mcp` only. JSON:API and every other path still need an exchanged token |

Revoking it cuts the client off on its next call. Keep the header secret.

## Machine identities

For automation managed by a workspace, an authorized workspace administrator can open **Service accounts** in workspace settings, create an account bound to that workspace and one team, and issue its key. The supported workspace ranks are Guest or Contributor, and team roles Member or Reporter. These accounts cannot sign in through the human login flow. Manage, disable or delete them through the browser; a bearer key administers identities only as a workspace administrator's key, or as a [provisioner](#provisioner-service-accounts) key for its own bots. Disabling the account invalidates its access. A Reporter can create tickets in its team's projects without broader ticket-edit rights. A Contributor account can create teams, which it owns and joins; it never owns a workspace.

### Delete a service account

A workspace administrator uses **Delete** in the row menu or `bakers_service_account_delete`.

| What | Happens |
|---|---|
| Keys and tokens | Revoked first |
| What it wrote | Stays, with **Unknown user** as author |
| Open tickets | Lose it as assignee, reviewer and runner |
| Its machines | Deleted; disabled if they have run or ticket history |
| Ticket triggers acting as it | Stop |
| Teams, groups, projects and bots it created | Stay |

An online runner or active run blocks it. After partial failure, delete again.

**Verify:** use the issued credentials for a read in the intended project and confirm an unrelated project is denied. Never test with an administrator's credentials in their place.

A runner on a server can use a client-credentials connection issued by the instance operator. Keep this identity separate from the host's generated `machine_id`. Its permissions depend on the account and token configuration; a secret does not grant unrestricted access.

| | Personal key | Service account |
|---|---|---|
| Created by | The user, self-service | An authorized workspace administrator |
| Acts as | That user | An account bound to one workspace and team |
| Typical use | CI, scripts, a second agent | Unattended runner on a worker server |
| Where configured | Your CI secrets, `~/.bakers/connections/<id>.js` | The worker's connection file |

Setting up a worker with such a connection: [Set up a worker server](/provision/worker-server) and [Connections](/configuration/connection#client-credentials).

### Keys that never expire

For an unattended service such as the [VPN sync](/self-hosting/vpn#_2-run-the-sync), a workspace administrator can tick **Never expires** when issuing a service account's key. Provisioners, the account itself and tools cannot; personal keys always have a date.

::: warning A stolen key keeps working
It works until someone revokes it or disables the account. Use it only on a well-protected host.
:::

The key lists show *Never*; `bakers_service_account_list` returns `expires: null`.

### Provisioner service accounts

A provisioning script can set up an organization with its own key instead of an administrator's. When creating a service account, the administrator ticks **May provision service accounts**. The box cannot be changed later: recreate the account to grant or remove the right.

::: warning Workspace-wide reach
**May provision service accounts** lets the account manage every team of its workspace and read and update every team project there, with its tickets, including the ones people created and without being a member. Tick it only for a script you trust with the whole workspace.
:::

With its key, such a provisioner calls these [tools](/cli/tools#tools):

| Tool | What it does |
|---|---|
| `bakers_team_create`, `bakers_group_create`, `bakers_project_create` | Create a team, a group and projects. Every Contributor may do this |
| `bakers_service_account_create` | Create a bot in any team of its workspace, with its first key |
| `bakers_team_member_add` | Add one of its bots to another team of its workspace, or change the bot's rank there |
| `bakers_service_account_key_issue`, `bakers_service_account_key_revoke` | Renew a bot's key: issue a new one, then revoke the old one |
| `bakers_service_account_list` | List its bots with their ranks, teams and keys, so a rerun reuses them |
| `bakers_team_members` | Read a team's members, including its own owner membership |

It reads and updates every team project of its workspace, also in teams it is not a member of, so a rerun finds a project by its key and updates it. It cannot delete projects, and it never sees another user's private project.

A team it adopted, one where it put one of its bots, takes its projects like a team it created: it may create a project in that team through `POST /jsonapi/bb_project/bb_project`, and add the team to an existing project of its workspace. It only adds teams to a project, never removes one, and gains no rank over the team's people.

It also manages the webhooks of every group of its workspace through the JSON:API resource `/jsonapi/bb_webhook/bb_webhook`: create, read, update and delete them, whoever made the group, for example to connect a bridge to a group it just created or to one a person made. This needs no Admin rank; the provisioner flag is the right, and disabling the account takes it away. With it, the provisioner can receive the ticket activity of every group in the workspace. A provisioner that calls the tools above needs the Contributor rank, because a Guest cannot reach `/mcp`.

| Limit | Value |
|---|---|
| Bots | Bound to the provisioner's workspace; Guest or Contributor there; Member or Reporter in a team |
| Teams | Every team of its bound workspace, whoever created it; the settings and deletion of a team stay with its owner |
| Projects | Placed only in teams it created or holds one of its bots in; teams are added, never removed |
| Webhooks | Webhooks of every group of its bound workspace, whoever made the group; never project or workspace webhooks |
| Accounts | Only bots it created; never humans, other service accounts or itself |
| Not allowed | Disabling or deleting bots, changing workspace ranks, owning or administering the workspace |
| Further provisioning | Bots never carry the flag, so a bot cannot create bots |

Secrets appear only in the results of `bakers_service_account_create` and `bakers_service_account_key_issue`.

**Verify:** with the provisioner's credentials, `bakers_service_account_create` on a team a person created in its workspace succeeds, and on a team of another workspace is refused.

**Verify:** with the provisioner's credentials, `bakers_project_read` with the key of a project of a team it is not in returns the project.

**Verify:** with the provisioner's credentials, after `bakers_service_account_create` put a bot in a team a person created, `POST /jsonapi/bb_project/bb_project` with that team answers 201; with a team of another workspace it is refused (422).

**Verify:** with the provisioner's credentials, `POST /jsonapi/bb_webhook/bb_webhook` for a group of its workspace, also one a person made, answers 201, without the secret in the response; for a group of another workspace it is refused (422) and stores nothing. Once the account is disabled, its requests are refused.

## Scopes and permissions

Both kinds sign in with the single `bb:session` scope. What a request may do is decided by the account's workspace rank and team membership on every call ([Who sees what](/provision/security/access-and-data#roles-and-permissions)), never by the key itself.
