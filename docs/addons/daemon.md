# Daemon

**Starts your flagged conductors again after a reboot or login, and keeps them running.**

For a machine that should serve tickets without anyone starting `bakers conductor start` by hand.

The `bakers daemon` commands ship with the CLI. The addon entry lets the machine's conductors serve the daemon tools.

## Enable it

1. Flag each conductor that should start on its own: tick **Autostart** on its **Settings** tab, or press `e` on its Overview in `bakers ui` and set Autostart. Owner only.

2. Install the service once per machine:

   ```sh
   bakers daemon install
   ```

   It needs a [machine config](/configuration/machine) with a `machine_id` and a logged-in machine connection. On Linux it writes the user unit `~/.config/systemd/user/bakers-daemon.service`; to start it at boot without a login, run `loginctl enable-linger $USER`. On macOS it writes the LaunchAgent `~/Library/LaunchAgents/build.bakers.daemon.plist`. No root is needed.

3. Optional: serve `daemon_install`, `daemon_uninstall` and `daemon_status` to runs on this machine by listing the addon in `~/.bakers/machine.config.js`, then restart the conductor.

   ```js
   addons: [{ use: '@bakers-build/addon-daemon' }],
   ```

## How it behaves

- At boot or login, every flagged conductor of this machine starts, even one stopped before.
- While the daemon runs, a graceful `bakers conductor stop` is respected, and a conductor that crashes, or is killed with `stop --now`, is restarted with a backoff of 1 s growing to 60 s.
- After a daemon crash or update, conductors you stopped stay down.
- After `bakers update` each supervised conductor exits for a restart and the daemon starts it on the new version. The daemon itself restarts through the service manager when its own CLI version changes.
- Without the daemon nothing changes: `bakers conductor start` works as before.

## Check it works

```sh
bakers daemon status
```

It prints whether the service is installed and running, and the flagged conductors of this machine.

::: details Per CLI
```sh
bakers daemon install      # write and start the service; replaces a running daemon
bakers daemon uninstall    # remove the service; running conductors keep running
bakers daemon status
bakers daemon run          # the service's own entry point, not for hand use
```

Logs: `journalctl --user -u bakers-daemon` on Linux, `~/Library/Logs/bakers-daemon.log` on macOS.
:::

## Good to know

- The service keeps the environment of the shell that installed it (`PATH`, `HOME`, `TMPDIR`, `BAKERS_*` except run and conductor variables such as `BAKERS_CONDUCTOR` and `BAKERS_RUN_UUID`). Its unit file is readable by you only. Reinstall after changing your `PATH` or moving bakers.
- One site per daemon, and at most 200 conductors are listed.
- `bakers_machine_list` shows `daemon` as `none`, `installed` or `running`, as fresh as the machine's last heartbeat. Owners flag a conductor with `bakers_conductor_update` (`conductor`, `autostart`); `bakers_conductor_list` returns `autostart` ([Tools](/cli/tools)).

::: tip Ask your AI
"Turn autostart on for this conductor and install the bakers daemon."
:::
