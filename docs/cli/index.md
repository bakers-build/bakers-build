# CLI commands

Use the installed `bakers` CLI to manage your connection, configuration and runners. This reference lists the shipped commands and setup options; larger commands have their own pages. For installation and sign-in, start with [Machine setup](/provision/machine).

Run `bakers <command> --help` for the options available in your installed version. After setup, verify the selected connection and configuration with `bakers config check --scope all --online`.

## Global options

| Option | Effect |
|---|---|
| `--runner <name>` | Select a project config by file stem: `conductor` means `project.config.js`, anything else `project.<name>.config.js`. Environment: `$BAKERS_CONDUCTOR`; the flag wins. Give it before the command. |
| `-V`, `--version` | Print the CLI version |
| `-h`, `--help` | Show help for `bakers` or for any command |

## All commands

| Command | What it does |
|---|---|
| `bakers version` | Print the CLI version |
| `bakers init` | Set up machine identity and the server connection (not a project) |
| `bakers config` | Initialize, migrate and validate scoped configuration: `init`, `upgrade`, `check` |
| `bakers update` | Install the latest CLI |
| `bakers runner` | Node-agent lifecycle and the registry of runners: [bakers runner](/cli/runner) |
| `bakers ui` | Interactive terminal UI: [bakers ui](/addons/bakers-ui/reference) |
| `bakers tools` | List, describe and call the server's named tools: [bakers tools](/cli/tools) |
| `bakers auth` | Sign in, switch auth profiles, show the session and print an access token: [bakers auth](/cli/auth) |
| `bakers deployment` | Release and deployment helpers: [bakers deployment](/addons/deployment/reference) |
| `bakers agents` | Print the locally resolved agent catalog as JSON |
| `bakers info` | Print the resolved project and workspace context as JSON |
| `bakers ports` | List a ticket worktree's running services and share them over a tunnel |
| `bakers tailscale up` | Join this computer to the workspace's private network: [bakers tailscale up](#bakers-tailscale-up) |
| `bakers tailscale sync` | Keep a workspace's own Headscale in step with bakers.build: [Private network](/self-hosting/vpn) |
| `bakers help [command]` | Show help |

## Install and update

[Machine setup](/provision/machine) owns installation and sign-in. `bakers update` installs the latest CLI; [Updates](/configuration/guides/update-bakers-build) separates code updates from configuration migration.

## bakers init

```sh
bakers init
bakers auth login
```

`bakers init` is the first command a person runs. It sets up the machine identity and the connection to your server, never the project, and it needs no scope. `bakers init --help` still lists a `--scope` line, which `bakers init` does not require. A fresh connection signs in with a device code unless you pass a secret: `bakers auth login` then prints a URL and a short code, you confirm on any device, and it waits until you are signed in.

| Option | Meaning |
|---|---|
| `--base-url <url>` | Server URL for the connection |
| `--client-id <id>` | OAuth client identifier |
| `--auth-type <type>` | `device` (default, no secret) or `client_credentials` (internal and CI use) |
| `--secret-env <name>` | Environment variable holding the OAuth secret |
| `--label <name>` | Machine label (default: short hostname); `bakers init` generates the machine UUID. The number of tickets it takes on is set on the machine in the backend |
| `--workspace-id <uuid>` | Explicit workspace UUID |
| `--connection <id>` | Write or use the named connection `~/.bakers/connections/<id>.js` |
| `--config <file>`, `--machine-path <file>` | Override the connection or machine file location |
| `--online` | Authenticate and verify each selected workspace |
| `--dry-run` | Report planned changes without imports, network or writes |
| `--yes` | Disable prompts and automatic selections |
| `--format <format>` | Report as `text` (default) or `json`; `json` disables prompts |

Interactive runs prompt for what is missing. With `--yes`, `--format json`, `--dry-run` or `$CI` set, nothing is asked, so pass the values that have no default, such as `--base-url` and `--client-id`. The two location overrides steer only where those files are read and written; the committed `.bakers/project.config.js` always resolves its imports through `BAKERS_HOME` (default `~/.bakers`) so it stays portable. Connection files and auth profiles: [Connections](/configuration/connection); the machine file: [Machines](/configuration/machine).

## bakers config

```sh
bakers config init --scope project --project <name> --workspace <name>
bakers config check --scope all --online
bakers config upgrade --scope all --dry-run
```

The three subcommands share one set of scopes, `machine`, `connection`, `project` and `all`, and these options: `--scope`, `--format`, `--path <directory>` (project root), `--project <name>`, `--machine-path`, `--config`, `--connection`, `--yes` and `--online`. `config check` exits non-zero when the result is not ok.

| Subcommand | What it does |
|---|---|
| `init` | Initialize or repair the selected scope and verify readiness. Requires a scope: `--scope`, or a prompt on a terminal. Online verification follows. |
| `check` | Validate offline; with `--online`, also authenticate and verify each workspace. Changes nothing. |
| `upgrade` | Migrate the selected scope without changing existing values. `--dry-run` previews. |

`init` and `upgrade` also take `--dry-run`, `--label`, `--base-url`, `--client-id`, `--workspace-id`, `--secret-env` and `--auth-type` as above, plus:

| Option | Meaning |
|---|---|
| `--workspace <name>` | Committed project workspace name (`project.workspace`) |
| `--after-create <command>`, `--after-done <command>` | The committed project config's `after_create` and `after_done` hooks; empty means none |

`--project` is required to initialize a project; `--workspace` names the committed workspace. `--connection <id>` picks a named connection from `~/.bakers/connections`; the old `--project-connection` is retired and fails with a pointer to it. Project and connection initialization sign in; machine initialization is local.

## Other setup commands

```sh
bakers agents
bakers info
```

- `bakers agents [--config <path>]` prints the available agent aliases and machine defaults as JSON; `--config` names the project config.
- `bakers info [--config <path>] [--connection <id>]` prints the resolved project and workspace context as JSON.

## bakers ports

`bakers ports` works on the worktree you stand in. `list` shows every service an addon has claimed (a Storybook, a site of your project's runtime), `status` this worktree's tunnel records, `up [service-key]` shares one claimed service, or every eligible one when no key is given, `down [service-key]` takes it down, and `reap` reconciles the machine's tunnel records and kills orphaned tunnel processes. Only claimed services are shared, never a raw port. The transport (a named Cloudflare tunnel, a Cloudflare quick tunnel or frp) is configured on the machine and documented with the [Ports](/addons/ports) addon; tunnel state lives machine-wide in `~/.bakers/tunnels.json`.

## bakers tailscale up

```sh
bakers tailscale up
```

It reads the *VPN login server* of your workspace with your bakers.build sign-in and runs `tailscale up --login-server <address>` on this computer. The sign-in opens in the browser; without one, open the printed link on any device. It needs the [Tailscale client](https://tailscale.com/download), but no key and no entry in the machine config.

| Option | Meaning |
|---|---|
| `--workspace <name\|uuid>` | The workspace whose network to join. Default: `workspace_id` of the [connection](/configuration/connection#fields), else the only login server your workspaces name; workspaces that [share a network](/self-hosting/vpn#share-the-network-with-another-workspace) name the same one |
| `--config <path>`, `--connection <id>` | The connection to use |

What it does depends on this computer:

| This computer is | Result |
|---|---|
| signed out | joins after the browser sign-in |
| connected to this network, also as a runner's machine | changes nothing |
| signed in to this network, but stopped | reconnects with its own settings |
| signed in to another network, also while stopped | stops; run `tailscale logout` first |

When `tailscale` itself refuses, for example without the right to run it ([prerequisites](/addons/tailscale#prerequisites)), its own message says what to do. bakers never resets your Tailscale settings.
