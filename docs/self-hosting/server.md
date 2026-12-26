---
title: Server
description: Run the bakers.build server with one Docker Compose file behind your own HTTPS reverse proxy.
---

# Self-host the server

The server runs from one Docker Compose file on a Linux `amd64` host with Docker Compose v2.24.4
or newer. You need a DNS name for the host, an SMTP account (sign-in works by email link) and an
HTTPS reverse proxy ([examples](/self-hosting/reverse-proxy)). Releases are listed on
[GitHub](https://github.com/bakers-build/bakers-build/releases); their images are public.

## Compose file

Save this as `docker-compose.yml` in an empty directory:

```yaml
# bakers.build server. Fill in .env next to this file, then `docker compose up -d`:
# the first start installs the site, every later start runs the database updates.
# nginx listens on 127.0.0.1:${HTTP_PORT}; put your HTTPS reverse proxy in front of it.
x-app: &app
  image: ghcr.io/bakers-build/bakers-build/php:${BAKERS_VERSION:?Set BAKERS_VERSION, e.g. 0.7.0}
  restart: unless-stopped
  depends_on:
    init-perms:
      condition: service_completed_successfully
    db:
      condition: service_healthy
  volumes:
    - public_files:/var/www/html/web/sites/default/files
    - private_files:/var/www/html/private-files
    - tmp_files:/tmp
    - oauth_keys:/var/www/oauth-keys
  networks: [internal]

x-env: &env
  DB_HOST: db
  DB_NAME: bakers
  DB_USER: bakers
  DB_PASSWORD: ${DB_PASSWORD:?Set DB_PASSWORD}
  DB_DRIVER: mysql
  DB_PORT: "3306"
  DOMAIN: ${DOMAIN:?Set DOMAIN to the public hostname}
  DRUPAL_HASH_SALT: ${HASH_SALT:?Set HASH_SALT}
  # Empty: any reverse proxy on a private network is trusted for the client address.
  TRUSTED_PROXY_SUBNET: ${TRUSTED_PROXY_SUBNET:-}
  MAIL_SMTP_DSN: ${MAIL_SMTP_DSN:?Set MAIL_SMTP_DSN; sign-in works by email}
  MAIL_FROM_ADDRESS: ${MAIL_FROM_ADDRESS:?Set MAIL_FROM_ADDRESS}
  BB_OAUTH_GOOGLE_CLIENT_ID: ${BB_OAUTH_GOOGLE_CLIENT_ID:-}
  BB_OAUTH_GOOGLE_CLIENT_SECRET: ${BB_OAUTH_GOOGLE_CLIENT_SECRET:-}
  FEATURE_FLAG_RUN_LOG_STORAGE: ${FEATURE_FLAG_RUN_LOG_STORAGE:-0}
  # The first administrator; signs in by email link.
  ADMIN_EMAIL: ${ADMIN_EMAIL:?Set ADMIN_EMAIL}
  # The shared preview server (profile `previews`, docs: self-hosting/previews).
  PREVIEW_DOMAIN: ${PREVIEW_DOMAIN:-}
  PREVIEW_PLUGIN_SECRET: ${PREVIEW_PLUGIN_SECRET:-}
  PREVIEW_APP_URL: ${PREVIEW_APP_URL:-}
  PREVIEW_ROUTE_LIMIT: ${PREVIEW_ROUTE_LIMIT:-}
  PREVIEW_BANDWIDTH: ${PREVIEW_BANDWIDTH:-}

services:
  init-perms:
    image: alpine:3.22.2
    command: sh -c "chown -R 1000:1000 /pf /privf /oauthkeys && chown 1000:1000 /tmpdir && chmod 1777 /tmpdir"
    volumes:
      - public_files:/pf
      - private_files:/privf
      - tmp_files:/tmpdir
      - oauth_keys:/oauthkeys
    restart: "no"

  db:
    image: wodby/mariadb:10.11-3.30.1
    restart: unless-stopped
    stop_grace_period: 30s
    environment:
      MYSQL_ROOT_PASSWORD: ${DB_ROOT_PASSWORD:?Set DB_ROOT_PASSWORD}
      MYSQL_DATABASE: bakers
      MYSQL_USER: bakers
      MYSQL_PASSWORD: ${DB_PASSWORD}
    volumes:
      - db:/var/lib/mysql
    healthcheck:
      test: ["CMD-SHELL", "mysqladmin ping -h 127.0.0.1 -uroot -p\"$$MYSQL_ROOT_PASSWORD\" --silent"]
      interval: 5s
      timeout: 5s
      retries: 20
      start_period: 30s
    networks: [internal]

  # Installs an empty database, else runs the updates; php waits for it.
  deploy:
    <<: *app
    restart: "no"
    environment: *env
    command: /var/www/html/scripts/deploy/site-deploy.sh

  php:
    <<: *app
    depends_on:
      deploy:
        condition: service_completed_successfully
    environment:
      <<: *env
      PHP_FPM_USER: wodby
      PHP_FPM_GROUP: wodby
      PHP_FPM_CLEAR_ENV: "no"

  cron:
    <<: *app
    depends_on:
      deploy:
        condition: service_completed_successfully
    environment: *env
    command: /var/www/html/scripts/deploy/site-cron.sh

  nginx:
    image: ghcr.io/bakers-build/bakers-build/nginx:${BAKERS_VERSION}
    restart: unless-stopped
    depends_on: [php]
    environment:
      NGINX_BACKEND_HOST: php
      NGINX_SERVER_ROOT: /var/www/html/web
      NGINX_VHOST_PRESET: drupal10
      NGINX_STATIC_OPEN_FILE_CACHE: "off"
      NGINX_SERVER_EXTRA_CONF_FILEPATH: /etc/nginx/oauth-discovery.conf
    volumes:
      - public_files:/var/www/html/web/sites/default/files
    ports:
      - 127.0.0.1:${HTTP_PORT:-8080}:80
    networks: [internal]

  # The shared preview server (docker/nginx/previews.conf is its gate). Profile-gated: only
  # stacks that set COMPOSE_PROFILES=...,previews and a PREVIEW_DOMAIN run it.
  frps:
    image: fatedier/frps:v0.72.1
    profiles: [previews]
    restart: unless-stopped
    command: ["-c", "/etc/frp/frps.toml"]
    configs:
      - source: frps
        target: /etc/frp/frps.toml
    networks: [internal]

configs:
  frps:
    content: |
      # Only HTTP vhosts behind the nginx gate: no dashboard, no HTTPS vhost, and
      # no port for tcp/udp proxies (an empty allowPorts list would allow every port).
      bindPort = 7000
      vhostHTTPPort = 8080
      subDomainHost = "${PREVIEW_DOMAIN:-}"
      allowPorts = [{ single = 1 }]
      log.to = "console"
      # Drupal decides every login and proxy (Login, NewProxy) and frees routes (CloseProxy).
      [[httpPlugins]]
      name = "bakers"
      addr = "nginx:80"
      path = "/_preview/frps/${PREVIEW_PLUGIN_SECRET:-}"
      ops = ["Login", "NewProxy", "CloseProxy"]

volumes:
  db:
  public_files:
  private_files:
  tmp_files:
  oauth_keys:

networks:
  internal:
    ipam:
      config:
        - subnet: ${INTERNAL_SUBNET:-172.30.42.0/24}
```

Next to it, save this as `.env` and fill it in:

```sh
# Release without the leading v, e.g. 0.7.0.
BAKERS_VERSION=
# Public hostname, no scheme or path.
DOMAIN=
# The first administrator; signs in with an email link.
ADMIN_EMAIL=
# Three random values (openssl rand -hex 32). Keep them for every update.
DB_PASSWORD=
DB_ROOT_PASSWORD=
HASH_SALT=
# smtp:// or smtps:// URL; percent-encode the user and password, e.g. user%40example.org.
MAIL_SMTP_DSN=
MAIL_FROM_ADDRESS=
# 1 lets workspace leads store agent run transcripts on this server.
FEATURE_FLAG_RUN_LOG_STORAGE=0
# Optional.
HTTP_PORT=8080
INTERNAL_SUBNET=172.30.42.0/24
TRUSTED_PROXY_SUBNET=
BB_OAUTH_GOOGLE_CLIENT_ID=
BB_OAUTH_GOOGLE_CLIENT_SECRET=
# Shared preview server, with `--profile previews` and previews.yml (docs: self-hosting/previews).
# PREVIEW_DOMAIN is a zone of its own, not a subdomain of DOMAIN, e.g. previews.example.org.
PREVIEW_DOMAIN=
# One more random value (openssl rand -hex 32); frps sends it to the server.
PREVIEW_PLUGIN_SECRET=
# Traefik's DNS provider for the wildcard certificate, e.g. cloudflare; its credentials go in preview-dns.env.
PREVIEW_DNS_PROVIDER=
# Optional: the app URL the gate sends visitors back to (default https://DOMAIN), preview hosts per
# runner (default 20) and bandwidth per preview (default 2MB).
# PREVIEW_APP_URL=
# PREVIEW_ROUTE_LIMIT=
# PREVIEW_BANDWIDTH=
```

| Variable | Value |
|---|---|
| `BAKERS_VERSION` | Release without the leading `v`, e.g. `0.7.0`. |
| `DOMAIN` | The public hostname, e.g. `bakers.example.org`. |
| `ADMIN_EMAIL` | The first administrator's email address. |
| `DB_PASSWORD`, `DB_ROOT_PASSWORD`, `HASH_SALT` | Three random values, e.g. from `openssl rand -hex 32`. Keep them; an update needs the same ones. |
| `MAIL_SMTP_DSN`, `MAIL_FROM_ADDRESS` | Your SMTP URL, e.g. `smtp://user%40example.org:password@smtp.example.org:587`, and its sender address. For Gmail see [Google Workspace](#google-workspace), for a transactional provider [Brevo](#brevo). |
| `FEATURE_FLAG_RUN_LOG_STORAGE` | See [Run-log storage](#run-log-storage). |
| `HTTP_PORT` | Loopback port your proxy forwards to. |
| `INTERNAL_SUBNET` | Change only if `172.30.42.0/24` is already used on the host. |
| `TRUSTED_PROXY_SUBNET` | Leave empty: a proxy on any private network is trusted for the client address, never for the host. To narrow it, set the subnet your proxy connects from; `docker network inspect <its network>` shows it. |

`docker compose config -q` reports a missing value. Keep `.env` private (`chmod 600 .env`).

### Google Workspace

To send through Gmail from an address on a second domain:

- Add the sending domain in the Admin console as a **user alias domain** of the primary domain.
  The alias address, e.g. `noreply@example.net`, then belongs to the sending user.
- Turn on 2-step verification for the sending user and create an **app password** for it.
- Set `MAIL_SMTP_DSN=smtp://user%40example.org:<app-password>@smtp.gmail.com:587`: the user's
  primary address with `@` encoded as `%40`, and the app password without spaces.
- In the sending user's Gmail settings, add the alias under Accounts › Send mail as;
  otherwise Gmail rewrites the sender to the primary address. Set `MAIL_FROM_ADDRESS` to it.
- Publish SPF (`v=spf1 include:_spf.google.com ~all`) and the DKIM key from Admin console ›
  Gmail › Authenticate email as TXT records of the sending domain, then start authentication
  for that domain there; DMARC is recommended.

Outlook may still file mail sent through Gmail as junk although SPF, DKIM and DMARC pass,
whichever Gmail route sends it (user account or Workspace SMTP relay). A transactional provider
such as [Brevo](#brevo) is the alternative. Mail from a recently registered domain can still land
in junk there until the domain has a sending history.

### Brevo

- Add your sending domain under Senders, Domains & Dedicated IPs › Domains and authenticate it
  yourself: publish the `brevo-code` TXT record and the two DKIM CNAME records it lists
  (`brevo1._domainkey`, `brevo2._domainkey`). On Cloudflare, set the CNAME records to DNS only.
  Existing SPF, DKIM and DMARC records of other senders stay.
- Create an SMTP key under SMTP & API › SMTP. Set
  `MAIL_SMTP_DSN=smtp://<login>%40smtp-brevo.com:<smtp-key>@smtp-relay.brevo.com:587`, with the
  SMTP login shown there and `@` encoded as `%40`.
- Set `MAIL_FROM_ADDRESS` to an address on the authenticated domain, e.g. `noreply@example.net`.
  Brevo signs with your domain's DKIM key, so DMARC passes.
- The free plan sends at most 300 mails a day, sign-in mails included.

## Install

```sh
docker compose up -d
docker compose logs deploy
```

On the first start the `deploy` service finds an empty database and installs the site with
`ADMIN_EMAIL` as administrator. It installs only into a database without any table and stops on
anything else, so it never overwrites data. Then set up your [reverse proxy](/self-hosting/reverse-proxy).

## First sign-in

Open `https://DOMAIN/user/login`, enter `ADMIN_EMAIL` and follow the link in the email. Create a
workspace and a project, then connect a machine with `bakers init --base-url https://DOMAIN`
([Machine setup](/provision/machine)).

## Verify

- `http://DOMAIN` redirects to `https://DOMAIN` with a valid certificate.
- The sign-in email arrives and its link starts with `https://DOMAIN`.
- A connected runner appears and one ticket runs one state.
- `https://DOMAIN/core/install.php` answers 404: the nginx image blocks the web installer; the `deploy` service installs the site.

## Update

Read the release notes and dump the database:

```sh
docker compose exec -T db sh -c 'exec mysqldump --single-transaction -uroot -p"$MYSQL_ROOT_PASSWORD" bakers' \
  | gzip > bakers-$(date +%Y%m%d).sql.gz
```

Then set `BAKERS_VERSION` in `.env` to the new release:

```sh
docker compose pull
docker compose up -d
docker compose logs deploy
```

PHP starts only after a successful update. If it fails, the site stays down: set the previous
`BAKERS_VERSION`, load the dump and start again:

```sh
gunzip -c bakers-YYYYMMDD.sql.gz | docker compose exec -T db sh -c 'exec mysql -uroot -p"$MYSQL_ROOT_PASSWORD" bakers'
docker compose up -d
```

## Run-log storage

With `FEATURE_FLAG_RUN_LOG_STORAGE=1` a workspace lead can tick *Store agent run logs* in the
workspace settings; only then does the server keep agent run transcripts. Both are off by default.
