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

## Verification

Unverified on sbx 0.51; to be checked on a host with `sbx`, the results replacing this list:

1. **Template save of a running sandbox:** `sbx create --name w claude <dir> && sbx template save w
   bakers-warm/probe` succeeds without `sbx stop w` first.
2. **`--kit` on a saved template:** `sbx create --pull never -t bakers-warm/probe --kit <kit dir>
   --name w2 claude <dir>`, then `sbx exec w2 ddev --version` shows the kit's tool.
3. **Docker images in the template:** after `docker pull alpine` in `w` and the save,
   `sbx exec w2 docker image ls` lists `alpine`; if so, the image archive goes.
