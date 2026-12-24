---
title: Delete a person
description: Remove a person's account for good, and know what goes with it and what stays.
---

# Delete a person

Only the site administrator, the site's first account, deletes a person. An Admin of a workspace [removes people from that workspace](/provision/security/access-and-data#workspace-ranks) instead; service accounts have [their own Delete](/provision/security/api-keys-and-service-accounts#delete-a-service-account).

::: warning Cannot be undone
Afterwards nobody can tell what the person wrote. To keep the name, for example on billed worklogs, block the account: open `/user/<id>/edit` and set the status to **Blocked**.
:::

1. Sign in as the site administrator and open `/admin/people`.
2. Choose **Delete** in the person's operations.
3. Read what goes with the account and confirm with **Delete**.

## What goes and what stays

The same holds for a service account.

| What | Happens |
|---|---|
| Sessions, API keys and tokens | End first |
| Workspace and team memberships, profiles, notification settings | Removed |
| Tickets, comments, runs and worklogs, billed ones too | Stay, with **Unknown user** as author |
| Open tickets | Lose the person as assignee, reviewer and runner |
| Their machines | Deleted; disabled if they have run or ticket history |
| Ticket triggers acting as them | Stop |
| Teams, groups and projects they own | Stay |
| Their private projects, those without a team | Stay, but only the site administrator can open them and their tickets |
| Service accounts they created | Stay |
| A [private network](/self-hosting/vpn#share-the-network-with-another-workspace) a service account syncs | Its sync stops until an Admin chooses another sync account |

The confirmation refuses, and changes nothing, while:

- a runner of their machines is online or has an active run: stop it first;
- the person owns a workspace or is its last Admin whose account is not blocked: it names the workspace;
- the account is your own, the site's first account or **Unknown user**.

If a delete fails partway, the account stays blocked. Delete it again.

**Verify:** the person is gone from `/admin/people`, and a ticket they wrote shows **Unknown user**.
