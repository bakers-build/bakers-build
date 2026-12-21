# Tailscale

`@bakers-build/addon-tailscale` joins this machine to its workspace's private
network, and publishes an SSH connection URL through the normal machine
registration. It works only in machine scope, and every runner loads it without
an entry in `~/.bakers/machine.config.js`.

## Private network

When the workspace names a VPN login server (workspace settings, *VPN login
server*), the runner joins it on its own when it starts:

1. It asks the bakers.build server for the workspace's login server. bakers.build
   stores no VPN key.
2. With the runners' OAuth client secret from `BAKERS_VPN_CLIENT_SECRET` in the
   runner's environment, it mints a single-use join key that expires after five
   minutes, for the tag `tag:bb-machine` only.
3. It runs `tailscale up --login-server <server> --advertise-tags tag:bb-machine
   --ssh --hostname bb-<machine_id>`.

The VPN operator creates the OAuth client and gives its secret to the runners
([Private network](../self-hosting/vpn.md#set-it-up), step 4). A runner that has
already joined that server as `bb-<machine_id>` joins nothing again. A machine
signed in to another control server is reported and left unchanged.

Once joined, the machine publishes `ssh://bakers@bb-<machine_id>`, from the next
runner start on. Tailscale SSH accepts the local user `bakers`; `ssh_user` names
another one. A manual `connection_url` still takes precedence.

bakers installs and changes nothing on the machine. `bakers runner check` and
the runner start report a missing piece in one line, with how to fix it:

| Missing | Fix |
|---|---|
| the `tailscale` client | [tailscale.com/download](https://tailscale.com/download) (Linux: `curl -fsSL https://tailscale.com/install.sh \| sh`) |
| a running `tailscaled` | `sudo systemctl enable --now tailscaled` (macOS: start the Tailscale app) |
| the right to run `tailscale up` | `sudo tailscale set --operator=$USER` |
| the local user `bakers` | `sudo useradd --create-home bakers` (macOS: `sudo sysadminctl -addUser bakers`) |
| `BAKERS_VPN_CLIENT_SECRET` | set it to the runners' OAuth client secret |
| Tailscale SSH on this OS | Linux or macOS only |

Then rerun `bakers runner check`; the runner still starts and claims work.
`bakers runner check` prints `vpn: ok — joined as bb-<machine_id>` once joined,
and `vpn: off` when the workspace has no login server. The secret and the join
key appear in no log, check output or registration.

## Tailscale address

Without the private network, the addon can publish this machine's Tailscale
IPv4 address, discovered once when a runner serve process starts.

Install and sign in to Tailscale yourself, and configure a reachable SSH server
and account separately. The addon installs or enables neither service.

Add this entry to `~/.bakers/machine.config.js`, keeping your existing addons;
without `ssh_user` no address is published:

```js
{ use: '@bakers-build/addon-tailscale', with: { ssh_user: 'christian', ssh_port: 22 } }
```

Start the runner, then open the machine's Identity card to see and copy the
connection address. No browser terminal or login is launched.

A manual `connection_url` takes precedence, including explicit `null` to clear
the saved address. `tailscale ip -4` runs without a shell, with a three-second
limit and 4096-byte output cap. Missing Tailscale, timeout, failure or anything
other than one IPv4 address leaves registration data unchanged. IPv6-only
Tailscale discovery is unsupported; a manual IPv6 SSH address works.

The addon never writes local configuration or calls Drupal directly. Later
heartbeats preserve the saved URL. Restart the runner after address or user
changes; the saved URL is not a reachability or authentication guarantee.

## Options

<!-- @options @bakers-build/addon-tailscale -->
