# Add lifecycle hooks

Use hooks to prepare a ticket worktree, refresh it before a run or release its resources when work ends. Use an on-demand tool when the agent needs to choose when an application starts.

**You need:** a working runner, its committed project configuration, and a project setup command that is safe to repeat. Choose that command from your repository's existing scripts.

1. Merge one hook into `.bakers/project.config.js`, keeping the other settings:

   ```js
   hooks: { after_create: 'sh .bakers/scripts/prepare.sh' },
   ```

   Supply `.bakers/scripts/prepare.sh`; the example does not create it. See the [Node.js example](/provision/node-js-application) for a locked dependency install, or [Compose](/provision/docker-compose) for service setup and scoped cleanup.

2. Run the command twice in a disposable worktree. It should prepare missing resources and preserve resources that are already ready. Keep long-running servers out of blocking setup commands.

3. Run `bakers config check --scope project`, then dispatch a small ticket. Check the actual files/services and `.bakers/log.txt` for hook failures.

**Done when:** the ticket worktree has the required environment and repeat setup is safe. A valid config or a started agent alone does not establish readiness.

Hooks run worktree code with the runner user's permissions, outside the agent sandbox. Failures are logged and work continues; put required checks in `WORKFLOW.md`. Cleanup must affect only this worktree and preserve needed data.

## When each hook runs

The [six-hook catalog](/configuration/project/hooks#when-each-hook-runs) defines preparation, run, cleanup, freeze and resume timing, including retries and reuse.

## Environment

The [environment reference](/configuration/project/hooks#environment) lists injected variables. The `after_done` shell command receives no injected ticket variables; use a validated worktree-local identity for cleanup.

## Failure behavior

See [failure and retry behavior](/configuration/project/hooks#failure-behavior) before relying on setup or cleanup.

## Provision on an agent's request

Configure [`provision_up`](/configuration/project/hooks#provision-on-an-agent-s-request) when checks need a running environment. It is an explicit tool call, not an automatic lifecycle event. Your script owns reuse, readiness and the returned URL. [`provision_exec`](/configuration/project/hooks#run-a-configured-command) runs a configured command with the agent's arguments, for example in a site container.

## Add a listener from an addon

Addon authors use the existing [hook listener contract](/addons/build/addon-api-reference#surfaces-and-extension-points).

## Clean up a preview

`after_done: 'bakers ports down mailpit'` closes a tunnel opened for that service. It does not stop the application. [Ports](/addons/ports) owns service sharing and tunnel cleanup.

## Protect host-executed files

Under an isolating runtime, the host runs only code from protected paths: `.bakers/` and the
project's [`runtime.read_only`](/provision/security/shared-settings#host-executed-paths) list. Every
lifecycle hook and every `provision_up` or `provision_exec` command must begin with a script inside
one of them: the command's first word, or the word after `bash`, `sh` or `node`.

```js
hooks: { before_run: 'bash .bakers/provision.sh deps' },
```

Otherwise the config fails to load with an error naming the hook; `bakers config check` reports
it offline, as well as a `runtime.read_only` path that does not exist. Only that entry point is checked.

A bare host binary such as `ddev …`, `bash ddev …` or `npm run …` is refused even when `.ddev` is
protected: the binary itself may execute files the run can write, such as `package.json` scripts or
build steps a tool reads from repository config. Call it from a wrapper script under `.bakers/`
that runs fixed commands. For DDEV:

```sh
#!/usr/bin/env bash
# .bakers/ddev-init.sh
set -euo pipefail
cd "$BAKERS_WORKTREE_PATH"
ddev start
```

```js
runtime: { read_only: ['.ddev'] },
hooks: { after_create: 'bash .bakers/ddev-init.sh' },
```

The script should call only protected code and run anything the run can write, such as dependency
installs and builds, in a container. Host scripts read `BAKERS_WORKTREE_PATH` and
`BAKERS_RUNTIME_ISOLATES` instead of asking Git: on the host an isolated workspace's `.git` is
only a stub, without the run's commits; under [herdr](/addons/herdr#isolated-runs) it answers as the
parent repository.

A maintainer makes and delivers changes to protected files outside the isolated run. The host
runtime has no such check and no such protection.

### When the protection applies

The entry-point rule applies to a project with an isolating runtime, and only where a command can
run on the host: when any runtime the project enables (`runtime.enabled`, else every catalog entry and the built-in `system`) runs commands on the
host, such as [Docker](/addons/runtime-docker), [Bubblewrap](/addons/runtime-bwrap), microsandbox or
`system`, or when the machine's [`runtime.placement`](/provision/tools-and-integrations#where-tools-run)
puts a command on the host. [sbx](/addons/runtime-sbx) runs hooks, provision commands and links in its
microVM, so a project that enables only sbx needs no wrapper:

```js
// VM-only project: no protection
runtime: { enabled: ['sbx'] },
hooks: {
  after_create: 'ddev start',
  provision_exec: { drush: { command: 'ddev drush', args: true } },
},
```

Read-only mounts and the forge checks apply per run: a run on a runtime that runs commands on the
host gets them, an sbx run never, unless the machine places a command on the host. An sbx run gets
no read-only mounts, and `forge_update_branch` and `forge_push` accept its changes to `.bakers/`.
A project with a host runtime keeps the entry-point rule for its hooks:

```js
// project with a host runtime, alone or mixed: docker runs protected, sbx runs not
runtime: { enabled: ['sbx', 'docker'], read_only: ['.ddev', '.github'] },
hooks: { after_create: 'bash .bakers/ddev-init.sh' },
```

In a mixed project an sbx run may change a `.bakers/` script that the next Docker run of the same
ticket executes on the host. Enable only sbx, or only host runtimes, when that matters.
