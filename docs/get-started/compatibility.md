# Compatibility

Where the CLI and the conductor run. Agents add their own limits ([isolation models](/agents/isolation-models)); runtime addons show their platforms on their page.

| Platform | Status | Notes |
|---|---|---|
| Linux | Supported | The reference platform. |
| macOS | Supported | No [Bubblewrap runtime](/addons/runtime-bwrap). |
| Windows through WSL2 | Experimental | As on Linux, inside the distribution; [setup](#windows-through-wsl2). No Windows CI. |
| Native Windows | Not supported | Use WSL2. |

## Windows through WSL2 {#windows-through-wsl2}

Checked in Ubuntu on Windows 11: CLI, conductor, herdr, Bubblewrap, Docker CE with DDEV, `bakers ports`, `bakers ui`. After these steps, follow [Get started](/get-started/) in a WSL terminal.

### 1. Install WSL2 and Ubuntu

In an administrator PowerShell, then restart Windows:

```powershell
wsl --install -d Ubuntu
wsl -l -v   # VERSION must be 2; WSL1 is not supported
```

If WSL still reports it is not installed, install the `.msi` from [WSL releases](https://github.com/microsoft/WSL/releases) and retry.

### 2. Configure the distribution

```ini
# /etc/wsl.conf, then `wsl --shutdown` in PowerShell
[boot]
systemd=true

[interop]
appendWindowsPath=false
```

Without `appendWindowsPath=false`, each [Bubblewrap](/addons/runtime-bwrap) run scans the Windows `PATH` directories for about 40 seconds and mounts `C:\Windows` read-only into the sandbox. Windows tools then need their `/mnt/c/...` path.

### 3. Install the tools inside Ubuntu

```sh
sudo apt install git bubblewrap socat
command -v node npm   # Node.js ≥ 20.19, a Linux path, not /mnt/c
```

Sign in to `bakers` and your agent again inside WSL; Windows sign-ins do not carry over. Use Docker CE or `docker.io` inside the distribution; Docker Desktop is not tested.

### 4. Keep projects on the Linux filesystem

Clone under your Linux home, never under `/mnt/c`: it is slow and only emulates file modes ([WSL file systems](https://learn.microsoft.com/en-us/windows/wsl/filesystems)).

### 5. Run the conductor

- Keep a WSL terminal open: WSL stops the distribution, and the conductor, when the last one closes.
- Start [herdr](/addons/herdr), if the project uses it, before the conductor; otherwise a claimed ticket fails with `server_not_running`.
- After changing `machine.config.js`, run `bakers conductor stop`, then `start`.

### Not supported under WSL2

- WSL1, and checkouts or `~/.bakers` under `/mnt/c`.
- Windows-side executors driving the conductor: herdr.exe, desktop Orca, the Windows Rex client.
- Docker Desktop's WSL integration for the [Docker runtime](/addons/runtime-docker) and frp direct routing.
