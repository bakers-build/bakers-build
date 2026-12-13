# Docker runtime

<!-- @platforms @bakers-build/addon-runtime-docker -->

**Experimental**, unreleased on `next` (13 November 2026). Review [limits](/agents/isolation-models#experimental-runtimes-known-limits).

`@bakers-build/addon-runtime-docker` fills the [`runtime` slot](/addons/slots#runtime-where-a-run-starts),
starting each run in a container at host paths. Machine scope:

```js
{ use: '@bakers-build/addon-runtime-docker', with: { docker: 'podman' } }
```

It declares `boundary: container` and `environment: host`: DDEV and the site stay on the host, reached through `provision_*` and `ddev_status`/`ddev_start`.

## Before the first run

- `image` ([slot key](/configuration/slot-catalogs#slot-keys)) supplies an installed agent; otherwise the first run installs the agent's `installCommand`.
- Sign in: Claude with `CLAUDE_CODE_OAUTH_TOKEN` or `ANTHROPIC_API_KEY` in the [secrets file](/configuration/machine#secrets-file). [Codex](/addons/codex#isolated-runtimes), [Grok](/addons/grok#isolated-runtimes), [OpenCode](/addons/opencode#isolated-runtimes) and [pi](/addons/pi#isolated-runtimes) share the host login, plus keys their page names; Kimi Code shares `credentials/` or takes `KIMI_MODEL_API_KEY` plus `KIMI_MODEL_NAME`.

## Options

<!-- @options @bakers-build/addon-runtime-docker -->

```js
// ~/.bakers/machine.config.js
runtime: { image: 'ghcr.io/acme/base:1', allow: ['image'] },
// .bakers/project.config.js
runtime: { image: 'ghcr.io/acme/php:8.3' },
```

## What a run sees

Container `bb-run-<run uuid>`, under your uid, mounts:

- the workspace: a fresh [run clone](/provision/security/shared-settings#isolated-git-delivery) of the ticket branch at the worktree path, made at every run start;
- the run's Git directory as `.git`. It lives in the runner's cache; the parent repository is not mounted. The option `shared` adds the parent's `objects`, read-only;
- `.bakers/` and the project's [`runtime.read_only`](/provision/security/shared-settings#host-executed-paths) paths, read-only;
- the bakers CLI package, read-only, never the global `node_modules`; a root containing your home
  refuses to start;
- `$XDG_CACHE_HOME/bakers/runtime/<run uuid>` at its host path;
- the agent's own preparation: plugins read-only, its transcript folder writable, and its host login file read-write (Claude: only with `network: host` and no API credential; Codex: a private copy without refresh token).

No `~/.ssh`, `~/.bakers` or Docker socket. Secrets use `-e KEY`, never values in argv.

Hook scripts are not copied; unreachable ones fail open. Grant them via `mounts`; automatic mounts
expose host files.

Permissions stay unchanged. Each image's first run checks that the mounts leave its agent visible.
The shipped image lacks `bwrap`/`socat`; unavailable sandboxes fail closed and consume retries.
See [prerequisites](/provision/security/shared-settings#verify). Cleanup removes the container and home.

## Delivery and limits

Commit inside the run: only checked commits come back, as
[isolated Git delivery](/provision/security/shared-settings#isolated-git-delivery) describes.
Install dependencies and build inside the run.

The DDEV web container is as untrusted as the run. bakers checks only a host command's entry
point, not what that script calls. See [residual risks](/provision/security/shared-settings#isolated-git-delivery).

## Allowlist mode

With `network: 'allowlist'`, runs join the internal network `bb-runtime-<conductorKey>`.
Each runner’s proxy is its runs’ only way out: HTTPS to `allow` hosts (others get `403`), the agent's model API with the
real credential added by the proxy, and the runner tool server. The run holds a placeholder key.
Each runner's proxy serves one model API. The host's `127.0.0.1` is not
reachable; use the runner tools for DDEV and ports.

On macOS use allowlist mode; host networking cannot reach the host. macOS is untested.
