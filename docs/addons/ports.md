# Ports

**Shares a running service of a ticket's worktree under a public URL.**

Share a site, Mailpit or Storybook.

The `bakers ports` commands ship with the CLI. The addon entry adds the **Share tunnels** message to tickets.

## Enable it

1. Add the package to `addons` with one tunnel transport in its `with.transport`, usually in `~/.bakers/machine.config.js`: [Named Cloudflare](/addons/ports-cloudflare) and [frp](/addons/ports-frp) give a fixed name (`https://<ticket>-<key>.<zone>`), [Cloudflare Quick](/addons/ports-cloudflare-quick) an allocated `trycloudflare.com` URL. Named Cloudflare and frp also need their connector running there.

   ```js
   addons: [
     {
       use: '@bakers-build/addon-ports',
       with: { transport: { use: '@bakers-build/addon-ports-cloudflare-quick' } },
     },
   ],
   ```

   It may also go in the project's `.bakers/project.config.js`; with both, a machine setting replaces the project's setting of the same name as a whole, `transport` included, and only `services` merge by key ([merge rules](/addons/ports-services#options)). This merge is deprecated and warns at every load. Restart the runner after a change.

The runner registers the addon; a **Share tunnels** message appears below **Reviews** and on the **Testing** tab of every ticket it works, also in `bakers ui`. Anyone who may read the ticket may send it.

## Options

<!-- @options @bakers-build/addon-ports -->

`services`, `all_node` and `claimers` are described in [Shared processes](/addons/ports-services); `transport.with` on each transport's page and in [Shared service tunnels](/configuration/machine#shared-service-tunnels-bakers-ports).

Without a ports entry with `transport.use`, tunnel commands refuse with `bakers ports needs '@bakers-build/addon-ports' in addons[] …`; with the entry but no transport, `bakers ports list` still lists. Projects naming different transports are refused at runtime. A top-level `ports` key in the machine file fails as unknown; move it into the entry.

## Check it works

Start the service in the ticket worktree first. **Share tunnels** invokes the same `ports_up` tool an agent can call and returns URLs or an error.

::: details Per CLI
```sh
bakers config check --scope machine
bakers ports list                         # every claimed service of this worktree
bakers ports up [service-key] [--ticket <id>]
bakers ports status
bakers ports down [service-key]
bakers ports reap                         # machine-wide reconciliation
```

`list` shows a claimed service; `up` returns a public URL. Every subcommand goes through the [runner](/addons/build/tools); without one it says so and exits 1.
:::

## Good to know

- Only claimed services get a tunnel: host processes by [`services`](/addons/ports-services), runtime services by `claimers`. A service key comes from `list`, never a raw port; `up` alone shares every eligible one.
- Claimers look where the worktree runs: the runner places their `docker`/`ddev` calls by the worktree's runtime (placement key `ports`), as it does `provision_*`. A runtime whose services are out of the host's reach exposes them for the tunnel, see [runtime-sbx](/addons/runtime-sbx#tunnel-links).
- In `bakers ui`, select the message card on Overview or Testing to send **Share tunnels**.
- Reap is no message: run `bakers ports reap` or wire the [`after_done` hook](/provision/add-lifecycle-hooks#clean-up-a-preview), so finished tickets leave no tunnel.
- A public URL is reachable from the internet while the tunnel lives. A protecting transport's Basic auth header is ignored on cookie-only routes.
- A [link](/configuration/project/links) to a shared service's origin opens through its tunnel.

::: tip Ask your AI
"Add the ports addon with a transport to my machine file's addons, then run the checks."
:::

Package source in a checkout: `bakers-cli/addons/ports`.
