# microsandbox in a Coder workspace

How to run ticket VMs of the [microsandbox runtime](/addons/runtime-microsandbox) on a Coder host.
Measured on 2026-12-22 on one host (`coder-host-1`, AMD EPYC, sysbox containers); the runner itself has
not run this way yet.

## Layout

- One Coder workspace per person or customer. The runner runs inside it, as it does without a sandbox.
- Each ticket gets its own msb VM inside that workspace, with the agent, the project's scripts and Git, and DDEV when
  the project names the `ddev` [kit](/addons/build/kits).
- The run token and the push rights stay in the workspace, outside the VM.

## Set it up

::: warning Host and template steps need an explicit OK
Steps 1 and 2 change the host and the template for every workspace. Get the platform owner's explicit OK
for each one first; for `coder-host-1` that is cw.
:::

1. **Host: open `/dev/kvm`.** In a sysbox container the device belongs to `nobody:nogroup` with mode
   `0660`, so nobody in the workspace can use it. A udev rule on the host changes the mode:

   ```text
   KERNEL=="kvm", MODE="0666"
   ```

   **Risk:** every user on the host, and every container given the device, can then create VMs. Accept that
   only on a host that runs nothing but Coder workspaces.
2. **Template: pass the device and add msb.** Give the workspace container a `devices` entry for
   `/dev/kvm`, for example with the Docker provider:

   ```hcl
   devices {
     host_path      = "/dev/kvm"
     container_path = "/dev/kvm"
   }
   ```

   Install msb **0.8.7** in the workspace image, and create `MSB_HOME` there as root, owned by the
   workspace user with mode `700`, for example `/srv/msb`. Put it on a volume, or the VMs are gone after a
   workspace rebuild.
3. **Template: size the memory.** Take what the workspace needs by itself and add 6–8 GiB for each ticket
   the machine takes on. Set **Max parallel** on the machine's page to that number of tickets. A VM may use 8 GiB by default;
   the `memory` [option](/addons/runtime-microsandbox#options) changes that.
4. **Workspace: check and select it.** Run the checks in
   [Choose a sandbox](/provision/security/execution#choose-a-sandbox) inside the workspace, then add its
   configuration to the workspace's `~/.bakers/machine.config.js`.

## Measured

In a sysbox container with `/dev/kvm` passed in and mode `0666` on the host:

| | |
|---|---|
| Small Alpine VM starts | 2 s |
| First `ddev start` in a VM, with all image pulls | 38 s |
| Memory of that VM | 781 MiB |
