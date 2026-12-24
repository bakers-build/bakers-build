---
title: Write a runtime addon
description: Implement and register an outer agent execution backend through the runtime slot, with explicit paths, credentials, tool connectivity and cleanup.
---

# Write a runtime addon

A **runtime addon** is a package contributing an implementation of the runner's `runtime` slot. It wraps the agent launch before the executor starts it. A **tool** is a callable operation exposed to the agent; contributing a runtime does not itself create a tool. Review [how permissions, isolation and tools fit together](/agents/permissions-and-isolation) and the [isolation models](/agents/isolation-models) before choosing what to implement.

Use a runtime when you need another **per-run execution environment**. An operator-provided container around the whole runner needs no runtime addon. Agent permission rules belong to the harness integration; an executor owns the terminal, and a workspace owns the worktree.

This guide targets the current `next` contract alongside the Experimental Docker/Bubblewrap backends. Build the addon and runner against matching contracts; older installed builds may lack these exports. Check the version you target; an addon does not gain verified platform or agent support merely by implementing the interface.

## Implement the contract

Import `RuntimePlugin`, `BbRuntime` and `RuntimeLaunch` from `@bakers-build/conductor/contract`. In a source checkout, the authoritative types are in `bakers-cli/conductor/src/plugins/runtime.ts`.

A `RuntimePlugin` has `kind: 'runtime'`, `id`, `isolates`, optional `boundary`, `environment` and `shared`, `requiredModules` and `createRuntime(config, { logger })`. The factory returns a `BbRuntime`. Validate options, platform and backend prerequisites; reject unavailable isolation rather than returning a host launcher. `isolates: true` makes the runner require a [run clone](/provision/security/shared-settings#isolated-git-delivery) from the workspace, mount the project's `runtime.<alias>.locked` paths for your alias read-only and transfer only checked commits back; with `environment` `host` it also locks `.bakers/` and checks host command entry points; your backend must still enforce the boundary itself. A set `shared` makes the workspaces' run clones borrow the parent's objects, or not, ahead of their own deprecated `shared` option; leave it undefined to let the workspace decide.

Declare two traits. `boundary` is the boundary between the agent and the host: `none`, `container` (namespaces on the host kernel, as Docker and Bubblewrap) or `microvm` (its own guest kernel). `environment` is where the project environment (DDEV, the site, Storybook) runs: `run`, inside your boundary, or `host`, reached through command tools. Undeclared, `boundary` is `container` when `isolates` is true and `none` otherwise, and `environment` is `host`. The runner exports both to the run, hooks and command tools as `BAKERS_RUNTIME_BOUNDARY` and `BAKERS_RUNTIME_ENVIRONMENT`, and offers addon tools by `environment`: under `run` the [DDEV addon](/addons/ddev#agent-tools) offers its free `ddev` tool instead of `ddev_status` and `ddev_start`. Declare `run` only when the agent may control that environment freely; `provision_up` stays offered either way, `provision_exec` only under `host`.

| Runtime | `boundary` | `environment` |
|---|---|---|
| host (no runtime) | `none` | `host` |
| [Docker](/addons/runtime-docker) | `container` | `host` |
| [Bubblewrap](/addons/runtime-bwrap) | `container` | `host` |
| [microsandbox](/addons/runtime-microsandbox) | `microvm` | `run` |
| [sbx](/addons/runtime-sbx) | `microvm` | `run` |

| Member | Your responsibility |
|---|---|
| `id` | Identify the runtime |
| `prepareRun(run, agent)` (optional) | Allocate the run's private home; return `{ homePath, env? }` before agent preparation |
| `wrap(launch)` | Establish the intended boundary and return `{ command, env }` for the executor; reject on failure |
| `cleanup(run)` | Remove only that run's resources; tolerate absent resources and repeated cleanup |
| `toolsUrl(hostUrl)` (optional) | Translate the runner tool-server URL to one reachable inside your environment |
| `toolServerHosts()` (optional) | Supply additional tool-server listening addresses; default is loopback only |

### Launch sequence and agent preparation

The runner resolves the runtime, optionally calls `prepareRun`, then asks the agent to prepare files in that home. It builds the agent command and calls `wrap`, then passes the rewritten command/environment to `executor.startRun`. A rejected wrap fails dispatch; there is no host fallback.

`RuntimeLaunch` includes the command, environment, workspace path, run UUID/id and harness id. With a run clone it adds `gitDir`, which you mount as `<workspace>/.git`, and for a `shared` clone `sharedObjects`, which you mount read-only at its own path. If the run's files live outside the host workspace, save `hostWorkspace: false` on the run clone's record, so the host does not take its stale copy for the run's work. Optional `homePath`, `readPaths`, `writePaths`, `installCommand` and `modelApi` carry preparation and installation/API metadata. If your runtime supplies a home, support the agent's neutral preparation instead of adding harness-specific copying to the runtime. Only Claude currently supplies the preparation used by the shipped outer backends; other combinations need their own implementation and evidence.

The runtime does not own project lifecycle hooks or worktree creation. Those remain runner/workspace responsibilities. Runtime cleanup is called after executor cleanup; handle partial launches and runner restarts without relying only on in-memory resource records.

## Implement the actual boundary

The interface is launch plumbing, not a sandbox implementation. Decide and implement:

- **Filesystem:** expose the workspace, `gitDir`, temporary/home paths and declared agent paths explicitly; never mount the parent repository. Mount every `readPaths` entry read-only, including the protected project paths. Pass every path to `validateMountPlan` from `@bakers-build/core` before you create anything: it applies the shared mount rules to real paths, throws a `MountPlanError` named after the broken rule, and returns the paths to mount. Read/write declarations do not mount themselves.
- **Processes:** contain and stop children as well as the launcher before removing resources. Preserve transcripts for collection; scope resource names and cleanup to the run identity.
- **Credentials/environment:** pass only required variables. Keep tokens out of command arguments and logs; private credential files need restrictive permissions. Model metadata is not permission to expose the runner's secrets.
- **Network/tools:** define egress and runner connectivity separately. Keep the run-bound tool token, URL and authorization intact. Additional listening addresses expose the server to another network and require deliberate review.
- **Native policy:** preserve the configured agent permission mode. Inner sandbox tools and namespace support must exist inside your environment; the runner warns unless you implement `preflight`, or `wrap` probes the agent and `probesAgent` is `true`.

[Command tools](/provision/tools-and-integrations#where-tools-run) (hooks, `provision_up`, `provision_exec`, links, addon command tools) run where your runtime places them; code tools stay on the host. Implement `envCommand(worktreePath, command, envNames, key)`: return, or resolve to, a command that `sh -c` runs on the host to run `command` in the run's environment, forwarding `"$@"` and each named environment variable by name, never its value. Throw while that environment does not exist. Without `key` the call is a probe that runs nothing, so start and reserve nothing for it. Never return the command unchanged. Without `envCommand` every command tool runs on the host. Under a runtime with `envCommand` the shell part of `after_create` and `before_run` runs after `wrap`, so `wrap` creates the environment. With `isolates: true` and `environment` `host` the runner accepts only project commands that start in a locked path, but it checks only that entry point, not what the script calls; containers those commands reach, such as DDEV's web container, are as untrusted as the run. [Tools across boundaries](/provision/tools-and-integrations#work-across-permissions-and-isolation) explains the separate authority.

When something of a ticket keeps running between its runs, implement `stopTicket(ticket)`: stop it, keep its
data, and do nothing when nothing runs. The runner calls it for a frozen ticket and for one that moved to another
machine, and again on each poll while it fails. Set `ticketMemory` (`{ bytes, warm? }`), the most one ticket may use, so
the runner can warn when the machine's `max_parallel` tickets do not fit the host.

## One VM per ticket: write a backend instead

For a VM or sandbox that holds the whole ticket environment, do not implement `BbRuntime` yourself.
`@bakers-build/addon-runtime-vm` is the base of the sbx and microsandbox runtimes and knows neither.
It owns the ticket's lifecycle: reuse, the work tree on the VM's disk, holds, stopping
the VM of a frozen ticket, removal and sweep, warm starts, [kits](/addons/build/kits) and the `expose_port` rules.

- Implement `VmBackend` (`bakers-cli/addons/runtime-vm/src/backend.ts`): list, create, stop, remove
  and run a script in a sandbox, and the host command line that starts the agent or a command tool
  in it. Return `vmRuntime(backend, options, deps)` from `createRuntime`, with `environment: 'run'`.
- Add the optional parts your VM can honour: `warm`, `blocked`, `start`, `mismatch`. List an option
  you cannot honour in `unsupported`; the runner then refuses to start with it, by name.
- For preview links pass a `VmPorts` to `vmPortHooks` and contribute the result as a `hooks` listener.
- Run the shared contract against a stand-in for your client:
  `vmContract('<id>', makeHost)` from `bakers-cli/addons/runtime-vm/tests/contract.ts`.

The sandbox's user needs passwordless `sudo`, `git`, `node` and, for site work, Docker and DDEV.
A backend package in this repository also needs its entry in `PERMITTED_SIBLINGS`
(`bakers-cli/scripts/assert-acyclic.mjs`).

## Package and register it

Follow [Addon contracts](/addons/build/addon-api-reference#write-an-addon): create an ESM package, export `./preset`, declare compatible contract dependencies, and ship an options schema. A local addon may live under `.bakers/addons/`; it need not become part of Bakers itself.

Once your tested `myRuntime(options)` factory returns `RuntimePlugin`, register it in `src/preset.ts`:

```ts
import type { Preset } from '@bakers-build/conductor/contract';
import { myRuntime } from './index.js';

export const scopes: Preset['scopes'] = ['machine'];
export const runtimes: Preset['runtimes'] = (acc, options) => [
  ...acc,
  myRuntime(options),
];
```

This fragment registers your implementation; it supplies no isolation by itself. Have the factory validate the received options against its supported configuration.

Make the package resolvable from the machine config or CLI installation, then select it in `~/.bakers/machine.config.js`:

```js
addons: ['my-runtime-addon'],
```

The package name is your addon's name, not a tool name. Use one selected runtime per machine; `with` passes backend options. The default runtime is the host. See [runtime selection](/addons/slots#runtime-where-a-run-starts).

## Verify before claiming support

Test through the runtime's public methods: private home preparation, declared mounts, command/environment wrapping, tool URL reachability, rejected prerequisites, partial failures and idempotent cleanup. Keep credentials out of recordings. Examples: `runtime-bwrap` and `runtime-docker` sources and tests, `conductor/tests/core/conductor-runtime.test.ts`.

Then run the **real backend and target agent**: demonstrate allowed work and denied access through file tools and children, runner tool calls, transcript collection, stopping and cleanup, on each claimed platform/network mode; stubs, type checks or host preflight are insufficient. Keep unsupported combinations Unverified and document residual limits.

Record the result per platform in the package's `package.json` as `bakers.platforms` (`linux`, `windows`, `macos`, each `supported`, `experimental`, `unverified` or `not-integrated`), and put `<!-- @platforms <package> -->` under the page title; the docs build renders the badges from it.
