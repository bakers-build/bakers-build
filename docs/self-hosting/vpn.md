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
- Machine tags (`tag:bb-…`) are assigned by the server only. A device that asks for a tag stays
  untagged.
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
# relay traffic; STUN needs UDP 3478 open. bakers gets the login secret and its API key from here.
x-vpn-env: &vpn-env
  VPN_DOMAIN: ${VPN_DOMAIN:?Set VPN_DOMAIN}
  VPN_OIDC_CLIENT_SECRET: ${VPN_OIDC_CLIENT_SECRET:?Set VPN_OIDC_CLIENT_SECRET}
  VPN_API_KEY: ${VPN_API_KEY:-}

services:
  deploy:
    environment: *vpn-env
  php:
    environment: *vpn-env
  cron:
    environment: *vpn-env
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

4. Create the server's API key and put it in `.env` as `VPN_API_KEY`, then start once more:

```sh
docker compose exec headscale headscale apikeys create --expiration 365d
docker compose -f docker-compose.yml -f traefik.yml -f vpn.yml --profile vpn up -d
```

   Renew the key before it expires.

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

## Without the profile

Leave out `--profile vpn` and `vpn.yml`, and the stack runs exactly as before: no Headscale, no
open UDP port, no new variable.
