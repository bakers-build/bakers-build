# Ports

**Shares a running service of a ticket's worktree under a public URL.**

Share a site, Mailpit or Storybook.

The `bakers ports` commands ship with the CLI. The addon entry adds the **Share tunnels** message to tickets.

## Enable it

1. Add the package to `addons` with one tunnel transport in its `with.transport`, usually in `~/.bakers/machine.config.js`: [Named Cloudflare](/addons/ports-cloudflare) and [frp](/addons/ports-frp) give a fixed name (`https://<ticket>-<key>.<zone>`), [Cloudflare Quick](/addons/ports-cloudflare-quick) an allocated `trycloudflare.com` URL. Named Cloudflare and frp also need their connector running on that machine.

   ```js
   addons: [
     {
       use: '@bakers-build/addon-ports',
       with: { transport: { use: '@bakers-build/addon-ports-cloudflare-quick' } },
     },
   ],
   ```

   It may also go in the project's `.bakers/project.config.js`; with both, a machine setting replaces the project's setting of the same name as a whole, `transport` included, and only `services` merge by key ([merge rules](/addons/ports-services#options)). This merge is deprecated and warns at every load. Restart the runner after a change.

The runner registers the addon; a **Share tunnels** message then appears directly below **Reviews** and on the **Testing** tab of every ticket it works, also in `bakers ui`. Anyone who may read the ticket may send it.

## Options

<!-- @options @bakers-build/addon-ports -->

`services`, `all_node` and `claimers` are described in [Shared processes](/addons/ports-services); `transport.with` on each transport's page and in [Shared service tunnels](/configuration/machine#shared-service-tunnels-bakers-ports).

Without a ports entry with `transport.use`, tunnel commands refuse with `bakers ports needs '@bakers-build/addon-ports' in addons[] …`; `bakers ports list` still works. Projects naming different transports are refused at runtime. A top-level `ports` key in the machine file fails as an unknown key; move it into the entry by hand.

## Check it works

Start the intended service in the ticket worktree first. **Share tunnels** invokes the same `ports_up` tool an agent can call and returns URLs or an error.

::: details Per CLI
```sh
bakers config check --scope machine
bakers ports list                         # every claimed service of this worktree
bakers ports up [service-key] [--ticket <id>]
bakers ports status
bakers ports down [service-key]
bakers ports reap                         # machine-wide reconciliation
```

`list` shows a claimed service; `up` returns a public URL. Others need the [runner](/addons/build/tools).
:::

## Good to know

- Only claimed services get a tunnel: host processes by [`services`](/addons/ports-services), runtime services by `claimers`. A service key comes from `list`, never a raw port; `up` alone shares every eligible one.
- In `bakers ui`, select the message card on Overview or Testing to send **Share tunnels**.
- Reap is no message: run `bakers ports reap` or wire the [`after_done` hook](/provision/add-lifecycle-hooks#clean-up-a-preview), so a finished ticket leaves no tunnel behind.
- A public URL is reachable from the internet while the tunnel lives.
- A [link](/configuration/project/links) to a shared service's origin opens through its tunnel. With the machine's `tunnel: true`, a link to a service without a tunnel shares that service first.

::: tip Ask your AI
"Add the ports addon with a transport to my machine file's addons, then run the checks."
:::

Package source in a checkout: `bakers-cli/addons/ports`.
