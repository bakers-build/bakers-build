# sbx environments: kits for tools, memory limits and cache trimming in the addon

- **Status:** Accepted (cw, 2026-12-15). Built in `@bakers-build/addon-runtime-sbx`.
- **Scope:** how a ticket sandbox of the [sbx runtime](/addons/runtime-sbx) gets its tools, and who
  bounds its memory. It builds on [DDEV inside one sbx microVM per ticket](ddev-in-sbx.md).
- **Where measured:** cw-framework (16 CPUs, about 60 GiB RAM), `sbx` 0.51.0, 2026-12-15.

## Decision

Tools come from **kits**, never from an image per project; memory behaviour belongs in the
**addon**.

| Layer | What | Owner |
|---|---|---|
| `runtime-sbx` addon | defaults `memory: '8g'`, `cpus: 4` (overridable); drops the guest page cache after each run and after `provision_up` (`trimPageCache`, on by default) | bakers |
| Kits | tools: `ddev`, `node` in `bakers-cli/addons/runtime-vm/kits/`, shared with microsandbox (amended 2026-12-22); a project picks their versions and may bring its own ([kits](/addons/build/kits)) | bakers, project |
| Project | `.ddev/` and the `provision_up` profiles, as before | project |
| Warm template | per project, built by the addon from the `provision_up` profile the project names (`runtime.sbx.warm`); the machine opts in with `warm` | bakers |

## Why

### Memory

Without `memory`, sbx gives each sandbox 50% of host RAM, clamped to 32 GiB (`sbx create --help`):
30 GiB on cw-framework, and all CPUs without `cpus`. The guest kernel fills free RAM with page
cache (Docker images, composer and npm caches, builds), and the host cannot reclaim a guest's
cache.

| Observation (2026-12-15) | Value |
|---|---|
| Sandbox `keytec-37`: processes / buff/cache / host RSS of the VM | 2.4 GiB / 11.6 GiB / 11.5 GiB |
| OOM kills of `docker-docklet` that day | four: 24.6, 9.8, 13.9, 16.9 GiB |
| Host swap; load on 16 cores | 13.6 of 15.5 GiB; up to 71 |
| Consequence | sandboxes stopped, one run stalled |
| `sync; echo 3 > /proc/sys/vm/drop_caches` in that sandbox | guest cache 11.6 → 1.0 GiB; host RSS of the VM 11.6 → 5.5 GiB within about a minute |

sbx returns freed guest pages to the host, with a delay. So a limit per sandbox bounds the worst
case, and dropping the cache when a ticket goes idle returns what a run left behind. The interim
fix on cw-framework, `memory: '8g'` in the machine's catalog entry, becomes the addon default.

Dropping the cache runs after each run and after each `provision_up`, the two moments a sandbox
has filled its cache and goes quiet. It does not run after every command: a `phpunit` or link call
would lose the cache the next call refills. A failed trim only warns; neither the run nor
`provision_up` changes its result. Root comes from the guest's passwordless `sudo -n`; `sbx exec -u`
is unverified in 0.51.

A changed `memory` or `cpus` applies when a sandbox is created; an existing sandbox keeps its
limits until `sbx rm <name>`. The addon does not hold such a sandbox, unlike a kits mismatch: every
sandbox created before the defaults has no recorded limits, and a hold would stop all of them, while
sbx's in-place resize is unknown.

### Kits, not an image per project

- A kit is a small, versioned layer (`kind: mixin`, sbx kit spec v3); kits combine on the claude kit
  in `kits` order. An image per project needs a build and a load on every host per change.
- DDEV and Node come from one recipe for every project; only the version is an argument the project
  may set. `.ddev/` and the provisioning profiles stay in the project.
- A warm template per project shortens the start; it changes nothing above (see below).

Before, the kits lived unversioned in a directory outside the repository on one host, where no
sandbox run could read or change them.

### Warm template per project

A template per stack would still pull and build each project's own images. A template per
project, built from its own `provision_up` profile, holds them, and stays generic: the addon runs
the profile, never a stack command. Projects never share one (customers), so its name hashes the
project name with its Git root (the main clone; a name is unique only per workspace, the host's template store is
shared), `image`, the kits with their arguments and the profile.

Docker's [template docs](https://docs.docker.com/ai/sandboxes/customize/templates/) exclude mounted
paths from a saved template, the Docker store `/var/lib/docker` included. So the addon saves the
images separately with `docker save` into one archive per project and `docker load`s it in each
new sandbox; the template keeps the VM disk, tool caches included. A stale template is harmless,
since `provision_up` still runs: no cache key, only an age (`maxAgeDays`) and `sbx template rm`.

Unverified on cw-framework, pending a person with host `sbx`: whether the template already holds
the images (then the archive goes), template size and `template save`/`create -t` durations, what
the warm-up leaves behind, and the cold vs. warm time to a finished `provision_up`.

## Publishing

`sbx kit push` packs v1 and v2 kits only. v3 kits are ordinary OCI images published with
`docker buildx build ./<kit> -f ./<kit>/<kit>.yaml -t <ref> --push`
([Docker docs, distribute kits](https://docs.docker.com/ai/sandboxes/customize/author/distribute/)).
No CI job publishes them yet: machines use them as local directories (`kit.allowLocalKits`,
default `true`). Publishing per release (e.g. `ghcr.io/bakers-build/kit-ddev:<version>`) is
follow-up work.

## Not measured

Whether trimming right after a run slows the next run noticeably; Windows and macOS hosts.
