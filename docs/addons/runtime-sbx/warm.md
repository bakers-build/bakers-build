# sbx warm template

Under the [sbx runtime](/addons/runtime-sbx), a warm template starts new ticket sandboxes with the project's Docker images and tool caches inside,
so their `provision_up` only catches up. The machine turns it on, for every project it runs:

```js
// ~/.bakers/machine.config.js, the runtime-sbx entry
with: { warm: { maxAgeDays: 7 } } // or warm: {}
```

The project names the `provision_up` profile that prepares its template, by runtime alias:

```js
// .bakers/project.config.js
runtime: { sbx: { warm: 'recipe-test' } },
```

Without either, sandboxes start cold. `warm` takes one profile; for several steps, add a
profile that runs them in order. A `provision_up` that is one command needs no name. A profile
`provision_up` does not have warns and starts cold. A CLI older than this key refuses the project
config, so update every runner of the project first.

- **Build:** a clean sandbox (never a ticket's) mounts only its warm directory (a shallow clone of the project), runs the
  project's warm profile and nothing else, writes every Docker image into one archive,
  then stops the sandbox and `sbx template save` keeps it as `bakers-warm/<project>-<hash>`. The hash covers the project
  name and its Git root (the main clone, also from a linked worktree), `image`, the kits with their
  arguments and the profile, so projects never share a template, even two with the same name in different
  workspaces.
- **Use:** a new `claude` ticket sandbox is created with `--pull never -t <template>`, mounts the
  archive's directory read-only and `docker load`s it; `memory`, `cpus`, kits and their arguments apply
  as before. Its `provision_up` still runs.
- **Rebuild:** a missing template, or one older than `warm.maxAgeDays` (default 7), is rebuilt in
  the background; that ticket starts cold, or from the old template. Refresh on demand with
  `sbx template rm bakers-warm/<name>`. A failed warm-up warns and is retried after an hour.
- **Never fails a run:** a failed warm create falls back to the cold create, and new sandboxes
  start cold for an hour while the template is rebuilt; a failed image load only warns.
- **Holds no secrets:** credentials, agent homes, ticket workspaces and the archive are mounts or
  host files, which a template excludes; the warm-up gets secret placeholders only.
- **Disk:** the archive (`~/.cache/bakers/runtime-sbx/warm-<name>/images.tar`) is about the size of
  the project's images, plus the template in sbx's store. Nothing prunes a template whose name
  changed (other `image`, kits, arguments, profile or root): remove it with `sbx template rm
  bakers-warm/<old>` and `rm -r ~/.cache/bakers/runtime-sbx/warm-<old>*`.

A profile that needs more than the project's files and secret placeholders fails the warm-up.

## Verification

Checked on a host with sbx 0.51 (2026-12-21):

1. **Template save of a running sandbox:** refused. sbx asks to stop the sandbox first and fails
   without a terminal, so the warm-up runs `sbx stop` before `sbx template save`.
2. **`--kit` on a saved template:** works.
   `sbx create --pull never -t bakers-warm/<name> --kit <kit dir> …` starts the sandbox with the
   kit's tools (`ddev --version` shows the kit's version).
3. **Docker images in the template:** not kept. An image pulled before the save is missing in a
   sandbox created from the template, so the image archive stays.

`sbx template ls` lists a template as `docker.io/bakers-warm/<name>`, its tag in a column of its
own; the runner matches both forms.
