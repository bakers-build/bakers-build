# sbx kits

A ticket sandbox of the [sbx runtime](/addons/runtime-sbx) starts from sbx's claude kit, which has
Docker but no DDEV and no Node. Tools come from [kits](/addons/build/kits), which that page
explains; this one covers what is special to sbx.

```js
// ~/.bakers/machine.config.js
{
  use: '@bakers-build/addon-runtime-sbx',
  with: { kits: ['ddev', 'node'], kitArgs: { 'ddev.version': '1.25.6' } },
}
```

- **`node` is needed:** the agent launch runs `node`. A sandbox without it is held, naming a Node kit.
- **More sources:** besides names, `kits` takes an absolute local directory (its path must not
  contain `@`), a Git reference or an OCI image; sbx itself resolves these. When one of them is
  configured, sbx alone checks `requires`.
- **Do not point `kits` into the installed CLI.** The bundled kits moved to another package; use
  the names `ddev` and `node`, which follow the CLI. The kit's id stays the same.
- **Arguments** go to sbx as `--kit-arg`: the machine's as written, the project's as
  `<kit>.<name>`.
- **Links:** sbx names a local kit after its path and cuts the path at `@`. So the runner hands it a
  link, `~/.cache/bakers/runtime-sbx/kits/<folder hash>/<kit>` (below `$XDG_CACHE_HOME` when set).
- **Startup commands:** sbx runs them and only warns when one fails. The runner reads
  `/var/log/sbx-kit-startup.log`, stops the sandbox and holds the run. A failure in a kit whose
  descriptor it cannot read (OCI, Git, sbx's own claude kit) stays sbx's warning.
- **Build:** sbx builds a local kit at `sbx create`, in its shared `sbx-kit-builder` sandbox.
- **Check a kit** before using it: `sbx kit validate <absolute path of the kit directory>`.

## What sbx accepts

sbx's own settings decide which kit sources it takes (`sbx settings set <key> <value>`):

| Setting | Default | Meaning |
|---|---|---|
| `kit.allowLocalKits` | `true` | Local directories and ZIP files; the bakers kits need it. |
| `kit.allowedSources` | `["docker.io/"]` (the options schema, written against 0.51, also names `dhi.io/`) | Remote prefixes (OCI and Git) allowed; the value replaces the whole list, e.g. `sbx settings set kit.allowedSources '["docker.io/","ghcr.io/bakers-build/"]'`. |
| `kit.requireSignature` | `false` | Only signed kits; local directories and Git sources cannot be signed, so the bakers kits then need a published, signed image. |

Defaults as documented by Docker ([settings](https://docs.docker.com/ai/sandboxes/configuration/settings/#kits));
unverified per setting on sbx 0.51.

## Publishing

`sbx kit push` packs v1 and v2 kits only; a v3 kit is an ordinary OCI image built with Buildx
from its descriptor
([Docker docs](https://docs.docker.com/ai/sandboxes/customize/author/distribute/)):

```sh
docker buildx build ./ddev -f ./ddev/ddev.yaml \
  --platform linux/amd64,linux/arm64 -t ghcr.io/<org>/kit-ddev:1.25.6 --push
```

sbx cannot use an image from the host's local Docker store; it has to be in a registry. **Gap:**
no CI job publishes the bakers kits per release yet; use the bundled names.
