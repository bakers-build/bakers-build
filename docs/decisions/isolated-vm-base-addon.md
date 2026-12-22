# One base addon for ticket VMs

- **Status:** Accepted (cw, 2026-12-22).
- **Scope:** where the code lives that sbx and microsandbox share when each runs a ticket's agent,
  worktree and DDEV in one VM.

## Decision

`@bakers-build/addon-runtime-vm` holds everything about a ticket VM that does not depend on the
product that makes it: reuse, the work tree on the VM's disk, holds, `maxSandboxes`, warm-start
schedule, removal and sweep, and the `expose_port` rules. A runtime addon supplies a `VmBackend`.
`runtime-sbx` is the first backend, `runtime-microsandbox` the second; the base names neither.

One contract suite (`bakers-cli/addons/runtime-vm/tests/contract.ts`) runs against every backend, so
a rule is written and tested once.

## Why

- A copy of `runtime-sbx` for msb would have been a second place for each fix to a slot, a hold or a
  removal. Those are the parts that failed in practice, not the CLI calls.
- More backends are planned (Kata among them). The interface assumes only what a VM or sandbox
  has: list, create, stop, remove, run a script in it, and a host command line that attaches an agent.
- It is an addon, not part of the runner's core, because its `runtime` contract also serves
  runtimes without a ticket VM (Docker, Bubblewrap).

## Consequences

- Runtime addons may depend on this one addon; `assert-acyclic.mjs` lists each permission.
- sbx keeps its options, messages, sandbox names and state files. Existing sandboxes are reused.
- An option a backend cannot honour is refused by name when the runner starts. The one exception
  is `network.ignore`: the key belongs to the slot and is shared by every runtime of a machine, so
  microsandbox, which reports no blocked host, accepts it without effect.
- What only one product needs stays in its backend: sbx's policy, kits, MCP gateway and proxy setup;
  msb's image load, vsock relay, published port set and placeholder secrets.

## Rejected

| Option | Why not |
|---|---|
| Copy `runtime-sbx` and adapt it | Two lifecycles to keep equal by hand |
| Put the shared part into the runner's core package | Grows the core for two experimental addons |
| One runtime addon with a `provider` option | Options, preflight and secrets differ per product; a machine would load both |
