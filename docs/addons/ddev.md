# DDEV

**Runs a project on DDEV: finds a worktree's DDEV services for Ports and gives agents tools for its DDEV project.**

DDEV is optional. The addon discovers services and serves tools; repository [lifecycle hooks](/provision/add-lifecycle-hooks) handle provisioning. See [Set up DDEV](/addons/ddev/setup).

## Enable it

For the agent tools, add it to the machine or project `addons`. For [Ports](/addons/ports), name it as a claimer in the ports entry:

```js
addons: [
  '@bakers-build/addon-ddev',
  {
    use: '@bakers-build/addon-ports',
    with: {
      transport: { use: '@bakers-build/addon-ports-cloudflare-quick' },
      claimers: ['@bakers-build/addon-ddev'],
    },
  },
],
```

For isolated runs, list `.ddev` in the project's `runtime.read_only` and protect it in DDEV's own containers too. See [host-executed files](/provision/add-lifecycle-hooks#protect-host-executed-files).

Existing Ports installations also need this claimer entry.

## Agent tools

The addon provides these tools for the run's worktree, the DDEV approot. Claude and Codex receive them through MCP; other harnesses can call them through `bakers tools` inside a run. See [Tools and integrations](/provision/tools-and-integrations).

| Tool | Offered where the environment runs | Does |
|---|---|---|
| `ddev_status()` | on the host | `ddev describe` as a summary: name, status, primary URL, services. |
| `ddev_start()` | on the host | `ddev start`, up to 10 minutes. |
| `ddev(args)` | in the run | `ddev` with any arguments, flags included, passed as argv without a shell; up to 30 minutes. |

The run's runtime declares where its project environment runs (`environment`, see [write a runtime addon](/addons/build/write-a-runtime-addon)). On the host, as under `runtime-docker`, DDEV lies outside the run, so it is reached only through `ddev_status`, `ddev_start` and the project's fixed `provision_exec` keys. In the run, as under `runtime-sbx`, the run owns its DDEV, so `ddev` may do everything and the keys are shortcuts.

All are [command tools](/provision/tools-and-integrations#where-tools-run). Answers carry the exit code and the last 64 KB of output; a non-zero exit is a tool error. The runner's [`provision_up`](/provision/add-lifecycle-hooks#provision-on-an-agent-s-request) tool runs the DDEV script in [Set up DDEV](/addons/ddev/setup#provision-on-an-agent-s-request).

Where the environment runs on the host, commands in the web container go through the runner's [`provision_exec`](/configuration/project/hooks#run-a-configured-command) tool, with one fixed key per command your project configures:

```js
hooks: { provision_exec: { phpcs: 'bash .bakers/provision.sh exec phpcs' } },
```

A one-time login is a project [link](/configuration/project/links) whose `user` names a [test account](/configuration/project/test-accounts):

```js
hooks: {
  links: {
    login: {
      command: 'bash .bakers/provision.sh link login',
      description: 'Log in as a test account',
      secret: true,
      args: {
        user: { test_account: true },
        path: { pattern: '^/', optional: true },
      },
    },
  },
},
```

```sh
# `link login` in this repository's .bakers/provision.sh, abridged: `base` prints the site's
# primary URL from `ddev describe -j`, starting a stopped site first.
uri="$(base)"
ddev exec --raw -- drush uli --name "$BAKERS_LINK_USER" --uri "$uri" ${BAKERS_LINK_PATH:+"$BAKERS_LINK_PATH"}
```

This repository protects `.bakers`, `.github`, `.ddev` and the `.git` placeholder through
`.ddev/docker-compose.protection.yaml`. See
[DDEV protection](/provision/security/shared-settings#ddev-tool-protection).

In `WORKFLOW.md`, say how a `ddev <cmd>` row runs:

```md
## bb-phase-provision

Drupal checks run on `provision_up('test')`. A `ddev <cmd>` row runs as its own fixed `provision_exec` key, such as `provision_exec('phpcs')`.

## bb-phase-validate

| When | Command |
|---|---|
| PHP implementation | `ddev phpcs && ddev phpstan` |
```

A sandboxed agent that calls `ddev` from its shell needs it among the trusted commands, for example `trusted_commands: ['$inherit', 'ddev']` in a [shared `permissions` block](/provision/security/shared-settings).

## Check it works

In a worktree with a running DDEV project, the ports list shows `web` and services such as `mailpit`.

::: details Per CLI
```sh
bakers ports list
```
:::

## Good to know

- The web container claims itself as `web`. Each configured and observed host alias adds a `web-<host>` key.
- Other services are named from DDEV daemon, service and Compose names. It reads containers through [Docker Compose discovery](/addons/docker-compose).
- DDEV keys never change; a process entry of [`services`](/addons/ports-services) reusing one becomes `<key>-<port>`.
- With [frp](/addons/ports-frp), DDEV services are proxied straight to the container IP. An unreachable IP, for example on Docker Desktop, fails that service; OrbStack works.
- It has no CMS-specific rules. A project that needs a particular `Host` header handles that itself.
- Linux only. It does not need root.
- A Coder workspace whose template ships Docker and DDEV.

Package source in a checkout: `bakers-cli/addons/ddev`.
