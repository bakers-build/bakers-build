# Tailscale

`@bakers-build/addon-tailscale` joins this machine to its workspace's private
network.
Every runner loads it, in machine scope only.
On your computer, run [`bakers tailscale up`](/cli/#bakers-tailscale-up).

## Private network

With a *VPN login server* in the workspace settings, the runner joins at start:

1. It asks bakers.build for that address; bakers.build stores no VPN key.
2. It runs `tailscale up --reset --login-server <server> --ssh --hostname
   bb-<machine_id>`. `--reset` drops earlier local Tailscale settings.
3. It sends the ID of the waiting login to bakers.build, which keeps it for two
   minutes. The [workspace's `bakers tailscale sync`](../self-hosting/vpn.md#_2-run-the-sync)
   admits the machine and tags it. The runner waits up to three minutes,
   else retries at its next start.

A person's machine needs its owner's [opt-in](../self-hosting/vpn.md#a-person-s-machine).

A machine already joined stays. One signed in to another control server, even
stopped, is reported, not changed.

Every minute the runner reports whether the machine is joined; no answer changes nothing. While joined, its page
shows the [command](/configuration/machine#connection-address) with its
[SSH user](../self-hosting/vpn.md#_4-choose-the-ssh-user), not `ssh_user`.

A new machine starts with the runner's own user. **Every developer of a service account's teams gets
that user's rights on its machine at once, including the runners' tokens.**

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
| a host name | `machine_id`: up to 59 letters, digits, inner hyphens |
| Tailscale SSH | Linux or macOS only |
| `tag:bb-machine`, or the tag of this machine | `tailscale logout`, restart the runner |

`bakers runner check` then prints `vpn: ok — joined as
bb-<machine_id>`, or `vpn: off` without a login server or opt-in. Secret, key and login ID
appear in no log, check output or registration.

## Tailscale address

With `ssh_user` set and no private network, the addon publishes the
Tailscale IPv4 address. Sign in to Tailscale and run an SSH server yourself:

```js
{ use: '@bakers-build/addon-tailscale', with: { ssh_user: 'christian', ssh_port: 22 } }
```

Unless `tailscale ip -4` prints one IPv4 address, registration stays unchanged. Restart the runner after
changes.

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
