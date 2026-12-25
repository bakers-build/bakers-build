# bakers.build configuration

The maintained reference is [Configuration](../docs/configuration/index.md).

A machine is an id plus a label: `bakers init` generates a UUID `machine_id` for a new machine in
`~/.bakers/machine.config.js` (an existing machine keeps its id) and asks for its `label`. The number of tickets
the machine takes on (`max_parallel`) is set on the machine in the backend, default 5; a leftover key in a config file fails as an unknown key. A runner is machine + project +
variant (the config file's stem): bakers derives its `conductor_id` as
`<machine_id>-<project>-<variant>` at runtime and never writes it to a config. See [Machines](../docs/configuration/machine.md) and
[Runner configuration](../docs/configuration/project.md).

The herdr executor runs the agent command with non-interactive `sh`. The harness
binary must resolve through `PATH`; a shell alias or function is not loaded.
See [Runner configuration](../docs/addons/herdr.md#options).

Interactive runner starts may offer to install a newer CLI and migrate configuration.
The prompt, cache window, rerun, and `--no-update-check` opt-out are in
[Update bakers.build](../docs/configuration/machine/updates.md).

Slot keys: the machine's `agents` and `runtime` blocks set options such as `permissions` or the
Docker `image` for every addon of that slot that reads them. A project's blocks of the same name
apply only for keys in the machine's `agents.allow` or `runtime.allow`. The top-level `permissions`
block and a preset `mergeWith` are deprecated. See
[Slot keys](../docs/configuration/slot-catalogs.md#slot-keys). The `runtime.network` lists (`allow`,
`ignore`) union machine and project instead of replacing them; a blocked host outside `ignore` is
logged once per run ([Network](../docs/configuration/slot-catalogs.md#network)).

A project declares the agent plugins every run installs in `marketplaces`; see
[Agent plugins](../docs/configuration/project.md#agent-plugins).

Runner lifecycle hooks, including `on_freeze` and `on_resume`, are in
[Hooks](../docs/provision/add-lifecycle-hooks.md).

[Command reference](../docs/configuration/clients/cli.md) · [Addon contracts](../docs/addons/build/addon-api-reference.md)

Grok uses the Grok CLI's default model unless explicitly pinned. Configure the pin in
`machine.config.js`; see [Harnesses](../docs/agents/agent-policy-reference.md#harnesses).
