# frp tunnel

**A ports transport that shares services through frp under fixed names.**

The recommended [Ports](/addons/ports) transport. Against a bakers server with a [preview server](/self-hosting/previews) it needs no setup.

## Zero configuration

Connect with `bakers init` and start the runner. When the server offers previews and the Ports entry names no `transport`, the runner:

1. gets the zone, the frps address and its own token from the server; the token is issued once and kept in `~/.bakers/frp/<runner>/token`, mode `600`;
2. downloads `frpc` 0.72.1 into `~/.cache/bakers/frpc/`, checked against a pinned SHA-256;
3. writes `frpc.json` (mode `600`) beside it, with a free local admin port, a random admin password and the system CA bundle;
4. runs `frpc` while it runs and restarts it when it exits. `bakers daemon` starts the runner at login.

`bakers ports up <service-key>` returns `https://<name>.<zone>`: the server assigns the name, and its gate admits only people who may open the ticket. Nothing goes into `machine.config.js`. `bakers runner check` reports the tunnel:

```text
tunnel: ok — frpc running, logged in, zone previews.example.org
tunnel: cannot log in: unknown or revoked token
```

Deactivating the runner, or `drush bb:preview-token <runner ID> --revoke`, refuses its next login. To get a new token, delete the token file and restart the runner. frp is Apache-2.0 licensed.

## Your own frp server

Set it as the Ports entry's transport, usually in `~/.bakers/machine.config.js`, never as its own `addons` entry. No managed `frpc` runs then.

```js
addons: [
  {
    use: '@bakers-build/addon-ports',
    with: {
      transport: {
        use: '@bakers-build/addon-ports-frp',
        with: {
          zone: 'preview.example',
          client_config_path: '/etc/frp/frpc.json',
          admin_port: 7400,
          admin_user: 'bakers',
          admin_password: '<local admin password>',
        },
      },
    },
  },
],
```

You run `frps` with a public-CA certificate behind a wildcard TLS proxy for `*.<zone>`.

1. **Install `frpc`** from frp's [releases](https://github.com/fatedier/frp/releases).
2. **Add the entry** above: an absolute `client_config_path` (`~` is not expanded), a free `admin_port`, an admin user and password.
3. **Write `client_config_path`** with mode `600`; `webServer` matches the entry, `trustedCaFile` is the system CA bundle.

   ```json
   {
     "serverAddr": "<server>",
     "serverPort": 7000,
     "user": "<user>",
     "loginFailExit": false,
     "auth": { "method": "token", "token": "<token>" },
     "transport": {
       "tls": { "enable": true, "trustedCaFile": "/etc/ssl/certs/ca-certificates.crt", "serverName": "<server>" }
     },
     "webServer": {
       "addr": "127.0.0.1", "port": 7400, "user": "<admin_user>", "password": "<admin_password>"
     },
     "includes": ["/home/<you>/.bakers/frp/routes.json"]
   }
   ```

4. **Run `frpc -c <client_config_path>` as a user service**: `systemd --user` ([guide](https://gofrp.org/en/docs/setup/systemd/)) or a launchd agent.

Sharing returns `https://<ticket>-<key>.<zone>`. If it stays off: check the file mode, `frpc verify -c <client_config_path>`, the service, and `curl -u <admin_user>:<admin_password> http://127.0.0.1:<admin_port>/api/status`.

## Options

<!-- @options @bakers-build/addon-ports-frp -->

## Good to know

- With `gate: true` the preview server's gate admits people from the ticket's [link](/configuration/project/links); no `public` keys.
- Without it the URL asks for a user and password, fixed per ticket and service until `preview-salt` is deleted; keys in `public` need none.
- Every route sends `noindex`. A client config of the wrong shape is rejected before anything changes.
- A claim naming a container address is proxied straight to that IP; Docker Desktop cannot reach it, OrbStack can.
- An HTTPS origin is shared only when its rule skips certificate checks.

Package source in a checkout: `bakers-cli/addons/ports-frp`.
