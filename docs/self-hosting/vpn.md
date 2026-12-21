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

   It belongs to the runners only, as `BAKERS_VPN_CLIENT_SECRET` in their environment, never in
   the server's `.env`. With it, each runner mints its own single-use join key
   ([Tailscale addon](../addons/tailscale.md#private-network)).

5. The policy sync, which writes the rules from who may see which machine, uses an API key. It
   belongs in the sync's environment only; bakers.build itself never holds a Headscale key:

```sh
docker compose exec headscale headscale api keys create --expiry 365d
```

   Renew the key before it expires.

## Connect a workspace

This Headscale belongs to you as its operator; bakers.build runs no network of its own and holds no
key for it. A workspace admin enters its address once, in the workspace settings under *VPN login
server*, as `https://VPN_DOMAIN` (https, host and optional port only). Every runner of the
workspace then joins it when it starts, provided its environment holds the secret from step 4. A
workspace may name any Headscale or Tailscale login server the same way.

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
