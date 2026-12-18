---
title: Preview server
description: Run the shared preview server, frps behind an access gate, so runners share previews under your own preview domain.
---

# Preview server

The preview server lets runners share a ticket's running app at a link such as
`https://bakers-12-web-k3x9q2ab.previews.example.org`. It is [frp](https://github.com/fatedier/frp)'s
server, frps, behind the server's nginx, which acts as an access gate: only people who may update
the ticket open its preview, and the app behind it never sees their credentials.

The hosted service runs one under `bakers-preview.dev`. On your own server it is optional, under
the Compose profile `previews`.

## How access works

1. A person opens the ticket's link. The server checks that they may update the ticket, asks the
   runner for the preview, and sends them to `https://<preview host>/.bakers/gate` with a signed
   token that lasts two minutes and is bound to that one host.
2. The gate trades the token for a cookie on that host only: `HttpOnly`, `SameSite=Lax`, eight
   hours, no `Domain`. Then it redirects to the clean URL, with no token and no password in it.
3. Every later request passes the gate with that cookie. The app behind it gets neither the gate
   cookie nor an `Authorization` header.
4. Without a valid cookie the gate sends the person back through the ticket's link, which checks
   their access again and returns to the page they asked for.

Every preview response carries `X-Robots-Tag: noindex, nofollow`.

## What runners may do

- A runner logs in with its own preview token. You issue and revoke it on the server; deactivating
  the runner revokes it too.
- A runner can share HTTP only, and only under a name the server assigns:
  `<ticket>-<link>-<hash>`. A free name, another runner's name, TCP, UDP and every other proxy type
  are refused.
- Each runner holds at most 20 preview hosts at once (`PREVIEW_ROUTE_LIMIT`). Each preview is
  limited to 2 MB/s (`PREVIEW_BANDWIDTH`), so a runner can use up to that limit times its hosts.
- A visitor without access is sent to the app's entry point at `https://DOMAIN`. Set
  `PREVIEW_APP_URL` when the app is served at another URL.
- frps has no dashboard and no port of its own: it is reachable only through nginx.

## The preview domain

Use a zone of its own, not a subdomain of the server's `DOMAIN`: `previews.example.org` while the
app runs at `bakers.example.org` still lets a preview set cookies for `example.org`. A separate
registrable domain, ideally listed on the [Public Suffix List](https://publicsuffix.org/), keeps
previews from setting cookies for each other or for the app.

Point two DNS records at the server, here for `previews.example.org`:

| Name | Type | Value |
|---|---|---|
| `previews.example.org` | A (and AAAA) | the server |
| `*.previews.example.org` | A (and AAAA) | the server |

`frp.previews.example.org` is where runners connect; every other name is a preview.

## The certificate

One wildcard certificate covers every preview. Let's Encrypt issues wildcards only through the
DNS-01 challenge, so Traefik needs API access to your DNS provider. Set `PREVIEW_DNS_PROVIDER` to the
provider's [Traefik name](https://doc.traefik.io/traefik/https/acme/#providers), e.g. `cloudflare`,
and put its credentials in `preview-dns.env` next to the Compose files, e.g.
`CF_DNS_API_TOKEN=...`.

## Start it

This assumes Traefik from [Reverse proxy](/self-hosting/reverse-proxy). Fill in the preview values of
`.env`:

```sh
PREVIEW_DOMAIN=previews.example.org
PREVIEW_PLUGIN_SECRET=$(openssl rand -hex 32)
PREVIEW_DNS_PROVIDER=cloudflare
```

Save this as `previews.yml` next to `docker-compose.yml`:

```yaml
# The shared preview server behind Traefik: `docker compose -f docker-compose.yml -f traefik.yml
# -f previews.yml --profile previews up -d`. Every *.PREVIEW_DOMAIN host goes to the nginx gate,
# frp.PREVIEW_DOMAIN to frps; one wildcard certificate comes from a DNS-01 challenge.
services:
  traefik:
    # traefik.yml's flags plus the DNS-01 resolver; a command replaces, it does not merge.
    command:
      - --providers.docker=true
      - --providers.docker.exposedbydefault=false
      - --entrypoints.web.address=:80
      - --entrypoints.web.http.redirections.entrypoint.to=websecure
      - --entrypoints.web.http.redirections.entrypoint.scheme=https
      - --entrypoints.websecure.address=:443
      - --certificatesresolvers.le.acme.email=${ACME_EMAIL:-${ADMIN_EMAIL}}
      - --certificatesresolvers.le.acme.storage=/acme/acme.json
      - --certificatesresolvers.le.acme.tlschallenge=true
      - --certificatesresolvers.dns.acme.email=${ACME_EMAIL:-${ADMIN_EMAIL}}
      - --certificatesresolvers.dns.acme.storage=/acme/acme-dns.json
      - --certificatesresolvers.dns.acme.dnschallenge.provider=${PREVIEW_DNS_PROVIDER:?Set PREVIEW_DNS_PROVIDER}
    # The DNS provider's credentials, e.g. CF_DNS_API_TOKEN=...
    env_file:
      - path: preview-dns.env
        required: false
  nginx:
    labels:
      traefik.http.routers.bakers.service: bakers
      traefik.http.services.bakers.loadbalancer.server.port: "80"
      traefik.http.routers.bakers-previews.rule: HostRegexp(`^[a-z0-9-]+\.${PREVIEW_DOMAIN:?Set PREVIEW_DOMAIN}$$`)
      traefik.http.routers.bakers-previews.entrypoints: websecure
      traefik.http.routers.bakers-previews.service: bakers-previews
      traefik.http.routers.bakers-previews.tls.certresolver: dns
      traefik.http.routers.bakers-previews.tls.domains[0].main: ${PREVIEW_DOMAIN}
      traefik.http.routers.bakers-previews.tls.domains[0].sans: "*.${PREVIEW_DOMAIN}"
      traefik.http.services.bakers-previews.loadbalancer.server.port: "8081"
      traefik.http.routers.bakers-frp.rule: Host(`frp.${PREVIEW_DOMAIN}`)
      traefik.http.routers.bakers-frp.priority: "1000"
      traefik.http.routers.bakers-frp.entrypoints: websecure
      traefik.http.routers.bakers-frp.service: bakers-frp
      traefik.http.routers.bakers-frp.tls.certresolver: dns
      traefik.http.routers.bakers-frp.tls.domains[0].main: ${PREVIEW_DOMAIN}
      traefik.http.routers.bakers-frp.tls.domains[0].sans: "*.${PREVIEW_DOMAIN}"
      traefik.http.services.bakers-frp.loadbalancer.server.port: "8082"
```

Then add the file and the profile to `.env`, so every `docker compose` command includes them:

```sh
COMPOSE_FILE=docker-compose.yml:docker-compose.override.yml:previews.yml
COMPOSE_PROFILES=previews
```

`docker compose up -d` now starts frps next to the server. With another reverse proxy, route
`*.PREVIEW_DOMAIN` to nginx port 8081 and `frp.PREVIEW_DOMAIN` (WebSocket) to port 8082.

## Connect a runner

Runners configure themselves: a runner whose [Ports](/addons/ports) entry names no transport gets
the zone, the frps address and its own token from this server when it starts, and runs `frpc`
itself ([frp tunnel](/addons/ports-frp#zero-configuration)). Runners reach frps at
`frp.<PREVIEW_DOMAIN>:443` over `wss`; set `PREVIEW_FRP_ADDR`, `PREVIEW_FRP_PORT` and
`PREVIEW_FRP_PROTOCOL` when they reach it elsewhere.

A token is issued once per runner. Revoke it, or issue one by hand, on the server; deactivating the
runner revokes it too:

```sh
docker compose exec php drush bb:preview-token <runner ID> --revoke
docker compose exec php drush bb:preview-token <runner ID>
```

The name a ticket's link gets is printed by `drush bb:preview-host <ticket> <link key>`.

## Your responsibilities

- **TLS ends at your edge.** Traefik decrypts every preview, and nginx and frps forward it to the
  runner. Whoever runs the server can read preview traffic; on the hosted service that is
  bakers.build.
- **Abuse contact.** Previews are public addresses on your domain. Publish an abuse contact for the
  preview domain, and revoke a runner's token to take its previews down at once. For the hosted
  service, write to `abuse@bakers.build`.
- **One instance.** frps does not cluster; one server carries every preview of its runners.
