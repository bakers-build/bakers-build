---
title: Private network
description: Run Headscale next to the server, so machines join a private network that people sign in to with their bakers.build account.
---

# Private network

The private network connects people's devices to machines without opening ports on them. It is
[Headscale](https://headscale.net), an open control server for the Tailscale client, running next
to the server under the Compose profile `vpn`. People sign in to it with their bakers.build
account.

## How it works

- A person runs `tailscale up --login-server https://VPN_DOMAIN`. The client opens the
  bakers.build sign-in; afterwards the device belongs to that person's account (matched by email).
- A fresh network allows **nothing** between devices. The server writes the rules; nobody can open
  traffic from their own device.
- Machines carry the tag `tag:bb-machine`, and only the runners' OAuth client gives it. A person's
  device that asks for the tag is refused and does not join.
- Devices find each other by name: a machine with the hostname `bb-build` resolves as `bb-build`.
- Traffic is relayed, when a direct path fails, through the relay inside Headscale only, never
  through public relays.

## The domain

Use a hostname of its own, e.g. `vpn.example.org`, and point it at the server:

| Name | Type | Value |
|---|---|---|
| `vpn.example.org` | A (and AAAA) | the server |

Open these ports on the server:

| Port | Use |
|---|---|
| 443/tcp | control and relay traffic (through Traefik) |
| 3478/udp | STUN, so devices find a direct path |

Device names live in their own zone, `bakers.internal` by default (`VPN_BASE_DOMAIN`). It must
differ from `VPN_DOMAIN`.

## Set it up

1. Set `VPN_DOMAIN` and `VPN_OIDC_CLIENT_SECRET` in `.env`. The secret is one more random value
   (`openssl rand -hex 32`).
2. Save `vpn.yml` next to `docker-compose.yml` and `traefik.yml`:

```yaml
# The private network (Headscale) behind Traefik: `docker compose -f docker-compose.yml
# -f traefik.yml -f vpn.yml --profile vpn up -d`. VPN_DOMAIN carries the Tailscale control and
# relay traffic; STUN needs UDP 3478 open. bakers gets the login secret from here, only in deploy,
# which writes the login client; no Headscale key reaches bakers.
services:
  deploy:
    environment:
      VPN_DOMAIN: ${VPN_DOMAIN:?Set VPN_DOMAIN}
      VPN_OIDC_CLIENT_SECRET: ${VPN_OIDC_CLIENT_SECRET:?Set VPN_OIDC_CLIENT_SECRET}
  headscale:
    labels:
      traefik.enable: "true"
      traefik.http.routers.bakers-vpn.rule: Host(`${VPN_DOMAIN}`)
      traefik.http.routers.bakers-vpn.priority: "1000"
      traefik.http.routers.bakers-vpn.entrypoints: websecure
      traefik.http.routers.bakers-vpn.service: bakers-vpn
      traefik.http.routers.bakers-vpn.tls.certresolver: le
      traefik.http.services.bakers-vpn.loadbalancer.server.port: "8080"
  # bakers writes who may see which machine to a file; the policy sync turns it into rules.
  vpn-perms:
    image: alpine:3.22.2
    profiles: [vpn]
    command: chown 1000:1000 /vpn-state
    volumes: [vpn_state:/vpn-state]
    restart: "no"
  php: &visibility
    environment:
      VPN_VISIBILITY_FILE: /var/www/vpn-state/machine-visibility.json
    volumes: [vpn_state:/var/www/vpn-state]
  cron: *visibility
  tailnet-sync:
    build:
      context: https://github.com/bakers-build/bakers-build.git#v${BAKERS_VERSION}
      target: tailnet-sync
    profiles: [vpn]
    restart: unless-stopped
    environment:
      VISIBILITY_FILE: /vpn-state/machine-visibility.json
      VPN_API_URL: http://headscale:8080
      VPN_API_KEY: ${VPN_API_KEY:-}
      VPN_DOMAIN: ${VPN_DOMAIN}
    volumes: [vpn_state:/vpn-state:ro]
    networks: [internal]
volumes:
  vpn_state:
```

3. Start the stack with the profile:

```sh
docker compose -f docker-compose.yml -f traefik.yml -f vpn.yml --profile vpn up -d
```

   Every start writes the sign-in client `headscale` on the server: PKCE (S256), the exact
   redirect `https://VPN_DOMAIN/oidc/callback`, access tokens of five minutes. Headscale waits
   for the server's sign-in to answer, so it restarts until the server is up.

4. Create the runners' OAuth client. It may only create join keys for `tag:bb-machine`; any other
   tag is refused. The secret is shown once:

```sh
docker compose exec headscale headscale api oauth-clients create auth_keys --tags tag:bb-machine -d runners
```

   It belongs to the runners only, as `client_secret` of the
   [Tailscale addon](../addons/tailscale.md#options), never in the server's `.env`. With it, each runner mints its own single-use join key
   ([Tailscale addon](../addons/tailscale.md#private-network)).

5. Create the API key of the policy sync, which writes the rules from who may see which machine:

```sh
docker compose exec headscale headscale api keys create --expiry 365d
```

   Add it to `.env` as `VPN_API_KEY` and run the command of step 3 again. Only the `tailnet-sync`
   container receives it; bakers.build itself never holds a Headscale key. Until it is set, that
   container restarts with `missing environment variable VPN_API_KEY`, and nobody reaches a
   machine. Renew the key before it expires.

## Connect a workspace

This Headscale belongs to you as its operator; bakers.build runs no network of its own and holds no
key for it. A workspace admin enters its address once, in the workspace settings under *VPN login
server*, as `https://VPN_DOMAIN` (https, host and optional port only). Every runner of the
workspace then joins it when it starts, provided its machine config holds the secret from step 4. A
workspace may name any Headscale or Tailscale login server the same way; a Headscale that does not
run beside the server needs the steps of the next section.

## A workspace's own Headscale

A workspace can run its own Headscale anywhere, for example with a hosted bakers.build. Members sign
in to it with their bakers.build account, and a sync that the CLI runs on your side
writes the access rules, admits machines and removes the devices of people who leave. bakers.build
gets no key to your Headscale and never connects to it.

You need Headscale 0.30, reachable over https with a certificate that devices trust, with
`policy.mode: database`.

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

Choose the bakers.build account it runs as. The sync gets only the machines this account sees, and
only those with a runner in the workspace, so a
[service account](/provision/security/api-keys-and-service-accounts) that is in every team whose
machines belong to the network fits best. **A machine the account does not see gets no rule and cannot join.**
The sync serves the one workspace of this account that names a *VPN login server*. If several do, or none,
it stops with a message that says so; restart it after you fixed that.

On a host that is always on, install the CLI, [connect it](/configuration/connection) as that
account, and create an API key in your Headscale with `headscale api keys create --expiry 365d`. Put
the key into the [secrets file](/configuration/machine#secrets-file) `~/.bakers/.bakers.env`:

```sh
VPN_API_KEY=<the API key>
```

Add the Tailscale addon to `~/.bakers/machine.config.js`. The key is all it needs; the address of your
Headscale comes from the workspace settings:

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

Run it again after you change the entry or the key. To watch the sync, read the daemon's log
(`journalctl --user -u bakers-daemon -f`). `bakers tailscale sync` runs the same sync in the foreground,
for a first try or your own service manager; never run both.

Renew the API key before it expires. The key can change every rule: keep it on this one host, and run
no agents there, because a run without isolation can read the file.

- **The sync remembers the workspace and its login server** in `~/.bakers/vpn-sync.json` when it first
  runs, and sends the key to that address only. If someone changes the address in the workspace settings, the sync
  logs the new one in every cycle and does nothing else, so nobody loses access either. If the change is
  right, set `login_server` in that file to the new address. A new Headscale also needs its own API key.
- **Clearing the login server ends all access.** The sync then removes every rule and the devices of people
  who left. Keep it running until its log shows the `grant_removed` lines.
- **Run one sync per network.** It replaces the whole Headscale policy, including rules you wrote by
  hand. Two syncs, or two workspaces that name the same Headscale, would overwrite each other's rules
  and remove each other's devices.
- A cycle runs every 15 seconds. Someone who loses sight of a machine loses access within a minute.
- When bakers.build does not answer, or answers something unexpected, the rules stay as they are
  and the sync logs every failed cycle. **While the sync is stopped or failing, nobody loses access
  either.**
- Devices that belong to someone who left the workspace, or whose account is blocked, are deleted.
  Local Headscale users and their devices stay.
- A person gets their rules in the first cycle after they sign in to the network.

### 3. Let the machines join

A runner without `client_secret` asks bakers.build to be admitted, and the sync admits
its machine within seconds as `bb-<machine>`. Nothing has to be set on the machine
([Tailscale addon](../addons/tailscale.md#private-network)).

A machine that joined earlier with a client secret carries no tag of its own, so it gets no rule.
Remove `client_secret` from its machine config, run `tailscale logout`, and restart the runner.

Each admitted machine carries `tag:bb-m-<uuid>`, with the UUID of its machine in bakers.build, which
only the sync can give. A rule follows that tag, so a new machine that takes the name of a removed one
gets no rule to the old device. When the new machine joins, the sync renames the old device to `old-<id>`.
The [known limit](#known-limit-a-runner-chooses-its-hostname) below does not apply here.

## Reach a machine

Install [Tailscale](https://tailscale.com/download) and sign in once:

```sh
tailscale up --login-server https://VPN_DOMAIN
```

Then every machine you may see in bakers.build answers on its SSH port, as the user `bakers` and
without a key:

```sh
ssh bakers@bb-build
```

The network checks who you are, so there is no key to create, upload or revoke. Nothing but SSH is
open. When you lose sight of a machine in bakers.build, the policy sync closes it within a minute,
and a blocked or deleted account loses its devices. Someone whose email changes in bakers.build loses them
too, and signs in to the network again.

## The starting policy

The first start stores this policy in Headscale's database:

```json
{"tagOwners": {"tag:bb-machine": []}, "acls": []}
```

No rule means no traffic between devices, and an empty owner list means no person may tag a
device. Later starts keep whatever policy is stored; they never reset it. Check it with:

```sh
docker compose exec headscale headscale policy get
```

## Which machines get rules

The policy sync writes rules only for machines that belong to this network: a workspace of the
machine's runners names `https://VPN_DOMAIN` as its login server. Machines of other networks, or of
none, get no rule. A machine whose runners work for workspaces with different login servers gets no
rule in any of them.

Two machines with the same ID both get no rule, and the sync logs it. A machine without a known
login server counts here, because its device may still be in this network; a machine that names
another login server does not.

The sync logs every access it adds or removes. An entry marked `unconfirmed` belongs to a write whose
answer was lost, so Headscale may or may not have applied it.

### Known limit: a runner chooses its hostname

A rule applies to the device named `bb-<machine>`, and the runner picks that name when it joins. All
runners that share one OAuth client secret can therefore pose as each other: one that joins under
another machine's name can receive the SSH sessions of the people who may see that machine. Give
the secret only to runners that you trust equally.

## Without the profile

Leave out `--profile vpn` and `vpn.yml`, and the stack runs exactly as before: no Headscale, no
open UDP port, no new variable.
