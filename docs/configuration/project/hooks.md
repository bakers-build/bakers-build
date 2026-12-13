# Lifecycle hook configuration

Configure project preparation and cleanup in the top-level `hooks` object of the selected `.bakers/project.config.js` or a named variant `project.<name>.config.js`. This reference is for maintainers who already have a working runner; [Add lifecycle hooks](/provision/add-lifecycle-hooks) explains the practical setup.

## Configuration

All six lifecycle keys are optional shell command strings. An omitted or empty command does nothing. Keep existing engine settings and merge only the needed keys:

```js
// Fragment inside the exported project configuration.
hooks: {
  after_create: 'sh .bakers/scripts/prepare.sh',
  before_run: 'sh .bakers/scripts/refresh.sh',
  after_run: 'sh .bakers/scripts/stop-sidecar.sh',
  after_done: 'sh .bakers/scripts/cleanup.sh',
  on_freeze: 'sh .bakers/scripts/pause.sh',
  on_resume: 'sh .bakers/scripts/resume.sh',
},
```

These scripts are examples you must supply under `.bakers/scripts/`, including host-side helpers. Under an isolating runtime, every hook and provision command must begin with a script in a protected path, or the config fails to load; see [protect host-executed files](/provision/add-lifecycle-hooks#protect-host-executed-files). Commands run through `sh -c` in the ticket worktree, [where the runtime places them](/provision/tools-and-integrations#where-tools-run). Tools must be on that `PATH`. Keep long-running servers out of blocking hooks. On the host, hooks run worktree code outside the agent sandbox: review it before giving it credentials.

A selected variant is a complete file, not an overlay. Local values apply only through explicit JavaScript imports. The herdr addon's former `with.hooks` option is rejected; move commands to the top level. Addon listeners run before the project command, awaited in addon discovery order (children first). Listener failures do not skip later listeners or the command.

## When each hook runs

| Hook | Runs | Use for |
|---|---|---|
| `after_create` | On a dispatch that created the worktree or finds no recorded successful preparation; retried on later dispatches until successful | One-time setup |
| `before_run` | After `after_create` (and a fresh worktree's opening layout), before the agent starts | Quick refresh, launch env |
| `after_run` | After an ended run's worker stopped, before the run is closed; at once when a launch fails | Stopping a run's sidecar |
| `after_done` | During cleanup of a finished ticket, before the worktree is removed | Releasing local resources |
| `on_freeze` | Once when a poll sees the ticket [frozen](/get-started/daily-work/freeze-a-ticket), in its worktree on this machine | Stopping local services |
| `on_resume` | Once when a poll sees it unfrozen | Restarting them |

The successful preparation record survives runner restarts and is cleared during cleanup. Changing the setup command alone does not invalidate it. A failed close write repeats `after_run`, so tolerate repetition. If the worktree directory is gone, `after_run` and `after_done` run nothing.

## Environment

`after_create`, `before_run`, `on_freeze` and `on_resume` inherit the runner's environment plus resolved run values. Dispatch hooks filter ticket variables through the selected agent's environment policy; freeze/resume hooks use the default deny list because they have no run agent. Reserved core names cannot be overridden:

| Variable | Value |
|---|---|
| `BAKERS_URL` | Server URL of the selected connection |
| `BAKERS_ID` | Ticket UUID |
| `BAKERS_CONDUCTOR_ID` | The run's conductor_id, as `bakers_user_read` lists it |
| `BAKERS_TICKET_IDENTIFIER` | Ticket identifier |
| `BAKERS_STATE` | Run's start state; current state for freeze hooks |
| `BAKERS_RUN_UUID` | Current run UUID; unset for freeze hooks |
| `BAKERS_TUNNEL` | `1` if the machine allows preview tunnels, else `0` |
| `WORKSPACE_ROOT` | Checkout root; the working directory is the ticket worktree |
| `BAKERS_WORKTREE_PATH` | The ticket worktree; set for every hook, including `after_done`, and for provision commands |
| `BAKERS_RUNTIME_ISOLATES` | `1` under an isolating runtime, else `0`; also set for command tools |
| `BAKERS_RUNTIME_BOUNDARY` | The runtime's boundary to the host: `none` (no runtime), `container` or `microvm`; also set for command tools |
| `BAKERS_RUNTIME_ENVIRONMENT` | Where the project environment runs: `run`, inside the run's boundary, or `host`; also set for command tools |
| `BAKERS_BRANCH_NAME` | Ticket branch, when known |
| `TICKET_URL` | Origin issue URL, when there is one |
| `BAKERS_PROJECT`, `BAKERS_PROJECT_ID` | Project name and UUID, when known |
| `BAKERS_WORKSPACE`, `BAKERS_WORKSPACE_ID` | Ticket workspace name and UUID, when known |
| `BAKERS_WORKSPACE_IDS` | Comma-separated reachable workspace UUIDs |

Optional values are omitted rather than empty. `after_run` rebuilds its context from the current ticket while keeping the run start state; if that read fails, listeners are skipped and the shell hook runs without the rebuilt variables. The `after_done` shell command receives only the inherited runner environment, with no ticket/run variables injected. Store and validate a worktree-local resource identity for cleanup. Never log environment secrets.

## Failure behavior

Lifecycle commands and listeners are best effort. Failures are logged (`lifecycle hook failed` or `hook listener failed`), and dispatch or cleanup continues. A failed `after_create` is retried on a later dispatch; it does not block the current agent. Required readiness and validation gates belong in `WORKFLOW.md`. Verify the resulting environment rather than treating a successful dispatch as proof of setup.

## Provision on an agent's request

`provision_up` never runs on its own. The runner offers it to runs as the [tool](/addons/build/tools#shipped-tools) `provision_up(profile?)`, so a sandboxed agent can bring its environment up without trusting the runtime's CLI. An agent calls it before a check that needs a running environment, with the profile your `WORKFLOW.md` `bb-phase-provision` hint names. The value is one command string, or a map of profile names to commands. A profile's command is a string, or `{ command, description }`: the optional `description` is one line the tool definition lists as `- <profile>: <description>`, so the agent knows what each profile does without reading `WORKFLOW.md`. `description` needs bakers 0.13.0 or newer; older releases reject the object entry (`invalid_value hooks.provision_up`). Omitted means the tool is unavailable. With a string, `profile` is optional and ignored; with a map it must name a configured key. A missing or unknown profile fails. The agent picks a profile, never the command:

```js
hooks: {
  provision_up: {
    test: {
      command: 'sh .bakers/provision.sh test',
      description: 'Reuses or installs the test site; prints its base URL.',
    },
    'test-fresh': 'sh .bakers/provision.sh test-fresh',
  },
},
```

Agents call it whenever a check needs the environment, so make the command cheap to repeat.
Keep profile dispatch and implementation in that fixed, protected script. Host-maintainer changes
to its contents are read on the next invocation; existing profile commands in the runner stay
unchanged. Adding profile names still changes the tool's configured profile list.

The script follows this contract:

| The environment is | The command |
|---|---|
| running the requested profile, and its base URL answers | changes nothing, prints the base URL and exits 0 |
| stopped, with the requested profile installed | starts it, checks the URL and prints it |
| missing, or running another profile | installs the requested profile, checks the URL and prints it |
| failing to install, or its URL does not answer | exits non-zero with its output |

The base URL *answers* when it returns an HTTP status below 500, so a site that fails with 500 is not ready. A profile that must start from a clean install every time, such as a disposable import check, gets its own key whose command always reinstalls (`test-fresh` above). The runner runs the command as configured and checks nothing itself; a command that always reinstalls still works, it is only slower. A runtime addon's page may show one implementation.

It runs through `sh -c` in the run's worktree with the inherited runner environment plus `BAKERS_WORKTREE_PATH`, `BAKERS_RUNTIME_ISOLATES`, `BAKERS_RUNTIME_BOUNDARY` and `BAKERS_RUNTIME_ENVIRONMENT`, without injecting the run's other `BAKERS_*` or ticket variables. It outlives cancellation of the calling agent. Overlapping calls for the same worktree and command share the running process, even when different profile names select that command. A call after completion starts it again; different commands can run concurrently, so scripts must protect shared resources.

At 30 minutes, ticket teardown or runner shutdown, the runner sends `SIGTERM` to the process group. It does not escalate to `SIGKILL`; commands must handle termination. The result retains the tail of combined stdout/stderr, capped at 65,536 string characters. A non-zero exit is a tool error. Unlike lifecycle hooks, the caller sees this failure directly. No profile runs automatically, and the runner neither checks application health nor validates the printed URL.

The first call on a new worktree can take minutes, and the call waits until the command ends. Agent harnesses cut MCP tool calls by default: Claude Code's HTTP MCP client after 60 seconds (the server entry's `timeout`, else `MCP_TOOL_TIMEOUT`), Codex after the server's `tool_timeout_sec` (60 seconds by default). bakers.build sets both for its `bakers` server at launch, past the 30-minute provision limit. The limit is the harness's, not the runner's: a harness launched another way still cuts the call. After a client timeout the command keeps running; a new call with the same profile joins it and returns its result instead of starting the command again.

## Run a configured command

`hooks.provision_exec` maps keys (letters, digits, `_`, `-`) to commands and offers the tool `provision_exec(key, args?)`. A string is a fixed command: the run picks the key, never the command, and `args` are refused. `{ command, args: true }` also passes `args`, a list of strings, as separate arguments after `--`, never through a shell; the script must validate them. An object entry may carry `description`, one line the tool definition lists as `- <key>: <description>`; name what the key runs and which `args` it accepts (bakers 0.13.0 or newer). An unknown key is refused. The result carries the exit code and the output tail, and a non-zero exit is a tool error.

```js
hooks: {
  provision_exec: {
    phpcs: 'bash .bakers/provision.sh exec phpcs',
    uli: {
      command: 'bash .bakers/provision.sh exec uli',
      args: true,
      description: 'One-time login link; args: <account> [<path>].',
    },
  },
},
```

Prefer one fixed key per command. A key that runs any argument list in a site container hands the run a shell there, for example root through `sudo` in a DDEV web container. The command runs where `provision_up` runs, with the same environment and limit.

## Links

`hooks.links` maps keys to commands that print a URL for the ticket's worktree. Agents, the ticket's *Links* form and its entry point open them; see [Links](/configuration/project/links). In this repository's links, `user` names a [test account](/configuration/project/test-accounts):

```js
hooks: {
  links: {
    login: {
      command: 'bash .bakers/provision.sh link login',
      description: 'Log in as a test account',
      secret: true,
      args: {
        user: { description: 'Test account', test_account: true },
        path: { description: 'Page to open after login', pattern: '^/', optional: true },
      },
    },
    preview: { command: 'bash .bakers/provision.sh link preview', description: 'Open the site' },
  },
},
```

## Verify

Run `bakers config check --scope project`, then execute the selected preparation command twice in a disposable worktree and observe one ticket dispatch. Confirm the expected files/services, readiness, and cleanup of that worktree only. The config check alone does not execute commands or prove their safety.

For addon implementation, see [hook listeners](/addons/build/addon-api-reference#surfaces-and-extension-points). For tunnel cleanup, see [Ports](/addons/ports).
