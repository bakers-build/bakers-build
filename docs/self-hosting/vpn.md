---
title: Private network
description: Connect a workspace's own Headscale, so machines join a private network that people sign in to with their bakers.build account.
---

# Private network

A private network connects people's devices to machines without opening ports on them. bakers.build ships
and runs none: a workspace brings its own [Headscale](https://headscale.net), an open control server for
the Tailscale client. This works the same with the hosted bakers.build and with your own server.

Members sign in to it with their bakers.build account, and a sync that the CLI runs on your side
writes the access rules, admits machines and removes the devices of people who leave. bakers.build
gets no key to your Headscale and never connects to it.

You need Headscale 0.30, reachable over https with a certificate that devices trust, with
`policy.mode: database`. Its own documentation covers how to install and run it.

## Set it up

### 1. Create the sign-in client

As a workspace admin, save the address as *VPN login server* in the workspace settings. Then open
*VPN sign-in client* below that field and create the client. The dialog shows the client ID and
the secret once. Put both into the Headscale config:

```yaml
oidc:
  issuer: https://bakers.example.org/   # your bakers.build address, with the trailing slash
  client_id: headscale-<workspace id>
  client_secret: <the secret>
  scope: [openid, profile, email]
  pkce:
    enabled: true
    method: S256
```

Restart Headscale. Every active member of the workspace can now sign in, whatever their rank; anyone
else is refused. Being signed in opens no machine. The same dialog replaces a lost secret or revokes
the client. Changing or clearing the login server also removes the client, so create it again
afterwards.

### 2. Run the sync

Choose the bakers.build account it runs as. A
[service account](/provision/security/api-keys-and-service-accounts) that is in every team whose
machines belong to the network fits best. The sync gets only machines with a runner in the workspace:

| The sync runs as | It gets |
|---|---|
| a service account | its own machines, those of the service accounts in its teams, and those that members of its teams [opted in](#a-person-s-machine) |
| a person | their own opted-in machines and those of the service accounts in their teams, never another person's |

The account needs the Contributor rank in the workspace and the Member role in each of these teams: as
a Guest, or as a Reporter in a team, it gets none of that team's machines. **A machine the account does
not get has no rule and cannot join.**
Exactly one workspace of the account may name a *VPN login server* of its own, or the sync stops.

For a service account, let a workspace administrator issue a key that
[never expires](/provision/security/api-keys-and-service-accounts#keys-that-never-expire). When a key with
an end date runs out, the sync can change nothing and the last rules stay: people who left keep their
access.

On a host that is always on, install the CLI, [connect it](/configuration/connection) as that
account, and create an API key in your Headscale with `headscale api keys create --expiry 365d`. Put
the key into the [secrets file](/configuration/machine#secrets-file) `~/.bakers/.bakers.env`:

```sh
VPN_API_KEY=<the API key>
```

Add the Tailscale addon to `~/.bakers/machine.config.js`. The address comes from the workspace settings:

```js
export default ({ env }) => ({
  // … your settings
  addons: [
    {
      use: '@bakers-build/addon-tailscale',
      with: {
        sync: { api_key: env('VPN_API_KEY') },
      },
    },
  ],
});
```

Then install the [bakers daemon](../addons/daemon.md). It runs the sync in the background and starts it
again after a reboot; on Linux without a login too, after `loginctl enable-linger $USER`:

```sh
bakers daemon install
```

Run it again after you change the entry or the key. The daemon's log shows the sync
(`journalctl --user -u bakers-daemon -f`). `bakers tailscale sync` runs it in the foreground;
never run both.

The Headscale API key expires all the same: renew it before then. It can change every rule: keep it on
this one host, and run no agents there, because a run without isolation can read the file.

- **The key goes only to the address the sync first got**, kept in `~/.bakers/vpn-sync.json`. When the
  workspace settings name another one, the sync logs it and changes nothing. To accept it, set
  `login_server` in that file, and use an API key of the new Headscale.
- **Clearing the login server ends all access**, while the sync runs.
- **Start the sync before people sign in.** A Headscale without a policy lets devices reach each other;
  the first cycle writes one that allows only what bakers.build grants.
- **Run one sync per network.** It replaces the whole Headscale policy, including rules you wrote by
  hand, so two syncs on one Headscale would undo each other's work. For several workspaces,
  [share the network](#share-the-network-with-another-workspace) instead of entering the same address twice.
- A cycle runs every 15 seconds. A person gets their rules in the first one after signing in, and
  losing sight of a machine ends access within a minute.
- When a cycle fails, the rules stay and the sync logs it. **While the sync is stopped or failing,
  nobody loses access either.**
- Devices of people who left or are blocked are deleted.
  Local Headscale users and their devices stay.
- The sync logs every access it adds or removes. An entry marked `unconfirmed` belongs to a write whose
  answer was lost, so Headscale may or may not have applied it.

### 3. Let the machines join

A runner without `client_secret` asks bakers.build to be admitted, and the sync admits
its machine within seconds as `bb-<machine>`. Nothing has to be set on the machine
([Tailscale addon](../addons/tailscale.md#private-network)).

A machine that joined with a [client secret](../addons/tailscale.md#join-with-a-client-secret) carries no
tag of its own, so it gets no rule. Remove `client_secret` from its machine config, run
`tailscale logout`, and restart the runner.

Each admitted machine carries `tag:bb-m-<uuid>`, with the UUID of its machine in bakers.build, which
only the sync can give. A rule follows that tag, so a new machine that takes the name of a removed one
gets no rule to the old device. When the new machine joins, the sync renames the old device to `old-<id>`.

#### A person's machine

A service account's machine joins on its own. A person's machine joins only when its owner opts in:
they open it under *Machines* in their account, tick **Private network** in its *Settings*, save, and
restart its runner. Nobody else can set it, admins included. It is off by default, so a laptop with a
runner stays out.

Only the owner reaches such a machine, and who sees it in bakers.build stays the same. Every service
account with the Contributor rank in the workspace and the Member role in one of the owner's teams can
read the machine's ID and its waiting login, not only the one the sync runs as. Clearing the tick closes
the machine within a minute, while the sync runs; its device stays in Headscale without a rule.

**After an update from a version without this setting**, every person's machine is off. A sync that runs
as a person served their own machines until then; they have no rule until the owner ticks the box.

## Share the network with another workspace

A device is in one private network at a time. For people in several workspaces, one workspace **owns** the
network and others **attach** to it, without a client, sync or key of their own. Everyone still reaches only
the machines they see in bakers.build.

1. **Run the sync as a service account** of the owner. While a workspace is attached, any other account
   gets no answer, and its sync changes nothing.
2. **The owner's admin** opens *Share this network* below *VPN login server*, chooses that *Sync account*
   and enters the other workspace's handle (`acme` in `/acme/tickets`). The code is shown once and works
   once, for 24 hours, for that workspace only. An unknown handle gets a code too, which opens nothing.
3. **The other admin** opens *Join another workspace's network* below the empty *VPN login server*, enters
   the code, sees whose network it is and confirms. The field then shows the owner's address, locked.
4. Its members [sign in](#reach-a-machine), and its runners join at their next start.

An attached workspace brings:

- **Its members.** Headscale stores the name and email address of everyone who signs in, so **whoever runs
  the owner's Headscale sees those of attached members**.
- **All its machines that may join**: its service accounts' and those its members
  [opted in](#a-person-s-machine). The owner's still follow the sync account's teams.
- **Its machine IDs.** An ID that two machines of the network use closes both, also one of the owner's.
  Give one another ID.

**To detach**, an admin of either side uses the same place in their settings. Codes for that workspace that
nobody has used stop working. Within a minute, while the sync runs, that workspace's machines are closed,
and people in no other workspace of the network lose their devices. **If an attached workspace has no active
member left**, the sync and new sign-ins get an error, so nothing is deleted by mistake; detach it to go on.

**Two Headscales are not merged.** To give one up, clear its *VPN login server*, wait until its sync has
ended all access, stop that sync, then attach. Machines and people run `tailscale logout` and join again.

## Reach a machine

Install [Tailscale](https://tailscale.com/download) and the [bakers CLI](/provision/machine), then join:

```sh
bakers tailscale up
```

Then every machine in the network that you may see in bakers.build answers on its SSH port, as the user
`bakers` and without a key:

```sh
ssh bakers@bb-build
```

Tailscale SSH accepts no other user. On your own server, sign in as `bakers` and switch to your account
there, for example with `sudo -iu <you>`, if you allow `bakers` to.

Nothing but SSH is open. When you lose sight of a machine in bakers.build, the sync closes it within a
minute, and an account that leaves every workspace of the network or is blocked loses its devices. After a change of email,
sign in again.
