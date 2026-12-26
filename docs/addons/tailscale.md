# Tailscale

`@bakers-build/addon-tailscale` joins this machine to its workspace's private
network and publishes its SSH address.
Machine scope only; every runner loads it without an entry.
On your computer, run [`bakers tailscale up`](/cli/#bakers-tailscale-up).

## Private network

When the workspace settings name a *VPN login server*, the runner joins it at
start:

1. It asks bakers.build for that address; bakers.build stores no VPN key.
2. It runs `tailscale up --reset --login-server <server> --ssh --hostname
   bb-<machine_id>`. `--reset` drops earlier local Tailscale settings.
3. It sends the ID of the waiting login to bakers.build, which keeps it for two
   minutes. The [workspace's `bakers tailscale sync`](../self-hosting/vpn.md#_2-run-the-sync)
   admits the machine and tags it. The runner waits up to three minutes in the
   background, else retries at its next start.

A person's machine needs its owner's [opt-in](../self-hosting/vpn.md#a-person-s-machine).

A machine already joined stays. One signed in to another control server, even
stopped, is reported and left unchanged. Once joined, the runner publishes
`ssh://<user>@bb-<machine_id>` with the machine's
[SSH user](../self-hosting/vpn.md#_4-choose-the-ssh-user), not `ssh_user`; its page shows the
[command](/configuration/machine#connection-address). A manual `connection_url` takes precedence.

A new machine starts with the runner's own user. **Everyone who sees a service account's machine gets
that user's rights at once, including the runners' tokens.**

### Join with a client secret

Only for access rules you write yourself: the sync gives such a machine no rule
and replaces yours. It needs no opt-in.

With your Headscale's OAuth client secret in `client_secret`, limited to
`tag:bb-machine`, the runner mints a single-use key and joins. Machines
sharing a secret can pose as each other.

### Prerequisites

`bakers runner check` and the runner name missing pieces:

| Missing | Fix |
|---|---|
| `tailscale` | [tailscale.com/download](https://tailscale.com/download) |
| a running `tailscaled` | `sudo systemctl enable --now tailscaled` (macOS: the Tailscale app) |
| the right to run `tailscale up` | `sudo tailscale set --operator=$USER` |
| the SSH user | `sudo useradd --create-home <user>` |
| Tailscale SSH | Linux or macOS only |
| `tag:bb-machine`, or the tag of this machine | `tailscale logout`, restart the runner |

`bakers runner check` then prints `vpn: ok — joined as
bb-<machine_id>`, or `vpn: off` without a login server or opt-in. Secret, key and login ID
appear in no log, check output or registration.

## Tailscale address

With `ssh_user` set and no private network, the addon publishes the
Tailscale IPv4 address instead. Sign in to Tailscale and run an SSH server yourself:

```js
{ use: '@bakers-build/addon-tailscale', with: { ssh_user: 'christian', ssh_port: 22 } }
```

Unless `tailscale ip -4` prints one IPv4 address, registration stays unchanged. Restart the runner after
address or user changes.

## Secrets

Pass secrets with `env()` from
[`~/.bakers/.bakers.env`](/configuration/machine#secrets-file). `sync` is for
[one host](../self-hosting/vpn.md#_2-run-the-sync) only.

```js
export default ({ env }) => ({
  addons: [
    {
      use: '@bakers-build/addon-tailscale',
      with: { client_secret: env('BAKERS_VPN_CLIENT_SECRET') },
    },
  ],
});
```

## Options

<!-- @options @bakers-build/addon-tailscale -->
