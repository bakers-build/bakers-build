# microsandbox warm start

With `warm: {}` a new VM starts from a disk snapshot of a clean VM that ran the `provision_up`
profile the project names in `runtime.<alias>.warm`: images, containers and volumes are already
there. The snapshot holds no credential, agent home or ticket clone, is rebuilt in the background
when it is older than `maxAgeDays`, under a new name when the image, a
[kit](/addons/build/kits) or a kit argument changes, and serves Claude runs only. To refresh it now, remove it with
`msb snapshot remove <group> --all`.

The option belongs to the [microsandbox runtime](/addons/runtime-microsandbox#options).
