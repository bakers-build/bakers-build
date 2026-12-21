# sbx warm template

Under the [sbx runtime](/addons/runtime-sbx), the `warm` option starts new ticket sandboxes with the project's Docker images and tool caches inside,
so their `provision_up` only catches up. Off without it:

```js
with: { warm: { profile: 'recipe-test', maxAgeDays: 7 } }
```

- **Build:** a clean sandbox (never a ticket's) mounts only its warm directory (a shallow clone of the project), runs the
  `warm.profile` of `provision_up` and nothing else, writes every Docker image into one archive,
  then `sbx template save` keeps it as `bakers-warm/<project>-<hash>`. The hash covers the project
  name and its Git root (the main clone, also from a linked worktree), `image`, `kits` and
  `warm.profile`, so projects never share a template, even two with the same name in different
  workspaces.
- **Use:** a new `claude` ticket sandbox is created with `--pull never -t <template>`, mounts the
  archive's directory read-only and `docker load`s it; `memory`, `cpus`, `kits` and `kitArgs` apply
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
  changed (other `image`, `kits`, profile or root): remove it with `sbx template rm
  bakers-warm/<old>` and `rm -r ~/.cache/bakers/runtime-sbx/warm-<old>*`.

A profile that needs more than the project's files and secret placeholders fails the warm-up.

Unverified on sbx 0.51: `sbx template save` of a running sandbox, `--kit` on a saved template, and
whether a template already holds the Docker images (then the archive goes).
