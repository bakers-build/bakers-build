# Tailscale

`@bakers-build/addon-tailscale` joins this machine to its workspace's private
network and publishes an SSH connection URL through the machine registration.
It works only in machine scope; every runner loads it without an entry.

## Private network

When the workspace settings name a *VPN login server*, the runner joins it at
start:

1. It asks the bakers.build server for that address; bakers.build stores no VPN key.
2. With the OAuth client secret in `BAKERS_VPN_CLIENT_SECRET`
   ([step 4](../self-hosting/vpn.md#set-it-up)), it mints a single-use key for
   `tag:bb-machine` that expires after five minutes.
3. It runs `tailscale up --reset --login-server <server> --advertise-tags
   tag:bb-machine --ssh --hostname bb-<machine_id>`. `--reset` drops the
   machine's earlier local Tailscale settings, which `tailscale up` would
   otherwise refuse to change.

A machine already joined there joins nothing again. A machine still signed in
to another control server, even while stopped, is reported and left unchanged. Once joined, the next runner
start publishes `ssh://bakers@bb-<machine_id>` (`ssh_user` names another local
user). A manual `connection_url` takes precedence.

bakers installs and changes nothing. `bakers runner check` and the runner start
name a missing piece with its fix, and the runner still starts:

| Missing | Fix |
|---|---|
| `tailscale` | [tailscale.com/download](https://tailscale.com/download) |
| a running `tailscaled` | `sudo systemctl enable --now tailscaled` (macOS: the Tailscale app) |
| the right to run `tailscale up` | `sudo tailscale set --operator=$USER` |
| the local user `bakers` | `sudo useradd --create-home bakers` |
| `BAKERS_VPN_CLIENT_SECRET` | the runners' OAuth client secret |
| Tailscale SSH | Linux or macOS only |

Then rerun `bakers runner check`. It prints `vpn: ok — joined as
bb-<machine_id>`, or `vpn: off` without a login server. The secret and key
appear in no log, check output or registration.

## Tailscale address

With `ssh_user` set and no private network, the addon publishes this machine's
Tailscale IPv4 address instead. Install and sign in to Tailscale and run an SSH
server yourself:

```js
{ use: '@bakers-build/addon-tailscale', with: { ssh_user: 'christian', ssh_port: 22 } }
```

`tailscale ip -4` runs without a shell, with a three-second limit. Anything
other than one IPv4 address leaves registration unchanged. Restart the runner
after address or user changes.

## Options

<!-- @options @bakers-build/addon-tailscale -->
