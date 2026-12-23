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

A **host runtime** isolates runs but executes their commands on the host:
[Docker](/addons/runtime-docker) and [Bubblewrap](/addons/runtime-bwrap). When the project enables one (`runtime.enabled`, else every catalog entry), the host runs only code from
locked paths: `.bakers/` and any path that every enabled host runtime lists in `runtime.<alias>.locked`. Every lifecycle hook
and every `provision_up` or `provision_exec` command must begin with a script inside one of them:
the command's first word, or the word after `bash`, `sh` or `node`.

```js
hooks: { before_run: 'bash .bakers/provision.sh deps' },
```

Otherwise the config fails to load with an error naming the hook; `bakers config check` reports
it offline, as well as a locked path that does not exist. Only that entry point is checked.

A bare host binary such as `ddev …`, `bash ddev …` or `npm run …` is refused even when `.ddev` is
locked: the binary itself may execute files the run can write, such as `package.json` scripts or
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
runtime: { docker: { locked: ['.ddev'] } },
hooks: { after_create: 'bash .bakers/ddev-init.sh' },
```

The script should call only locked code and run anything the run can write, such as dependency
installs and builds, in a container. Host scripts read `BAKERS_WORKTREE_PATH` and
`BAKERS_RUNTIME_ISOLATES` instead of asking Git: on the host an isolated workspace's `.git` is
only a stub, without the run's commits; under [herdr](/addons/herdr#isolated-runs) it answers as the
parent repository.

### When the protection applies

`system` does not isolate, and [microsandbox](/addons/runtime-microsandbox) and [sbx](/addons/runtime-sbx) run hooks,
provision commands and links in their microVM: none of them is a host runtime. A project that enables only such runtimes needs no wrapper:

```js
// VM-only project: no entry-point rule
runtime: { enabled: ['microsandbox'], microsandbox: { locked: ['.github'] } },
hooks: {
  after_create: 'ddev start',
  provision_up: { 'recipe-test': 'ddev drush site:install -y' },
},
```

A project with a host runtime, alone or mixed, keeps the rule for every hook:

```js
// host runtime, alone or mixed
runtime: {
  enabled: ['microsandbox', 'docker'],
  docker: { locked: ['.ddev', '.github'] },
  microsandbox: { locked: ['.github'] },
},
hooks: {
  after_create: 'bash .bakers/ddev-init.sh',
  provision_up: { 'recipe-test': 'bash .bakers/provision.sh recipe-test' },
  provision_exec: { drush: 'bash .bakers/ddev-exec.sh drush' },
},
```

Each run mounts its own runtime's `locked` list read-only, and a host runtime's run also `.bakers/`;
the run's prompt names them. A microsandbox or sbx run never gets another runtime's list. A sandbox `git merge`
that cannot write a locked path stops the run, which reports it. `provision_exec` is offered only
where commands run on the host (a host runtime or `system`); `bakers config check` warns when no
enabled runtime offers it. Under microsandbox and sbx use the environment's own tools, such as the
[DDEV addon](/addons/ddev#agent-tools)'s `ddev`.

Forge tools do not check locked paths. Two risks remain:

- A host-runtime run can change a locked file through Git plumbing, without the read-only work
  tree, and push it. The next run's fresh clone executes it on the host, before review.
- In a mixed project a microsandbox or sbx run can change `.bakers/` or `.ddev/` and push it. The next Docker run
  executes it on the host.

Review changes to locked paths before the next run, or enable only VM runtimes.

`runtime.read_only` is removed: a config that still sets it fails to load, with an error naming
`runtime.<alias>.locked`. The machine's `runtime.placement` is
removed: a leftover key logs a warning and has no effect.
