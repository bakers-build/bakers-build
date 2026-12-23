# sbx kits

A ticket sandbox of the [sbx runtime](/addons/runtime-sbx) starts from sbx's claude kit, which has
no DDEV and no Node. The tools come from **mixin kits** (sbx kit spec v3), one `--kit` each in
`sbx create`, layered in the order of the `kits` option. Each kit is a directory with a descriptor
`<name>.yaml` and its recipe `<name>.dockerfile`.

## Available kits

They live in the bakers repository under `bakers-cli/addons/runtime-sbx/kits/`, ship in the addon's npm package and are versioned
with it; each directory's `README.md` names its version, contents and bump steps.

| Kit | Version | Contents |
|---|---|---|
| `ddev` | DDEV v1.25.6 | `ddev`, `ddev-hostname`, `mkcert` in `/usr/local/bin`, from the release tarball checked against its sha256 |
| `node` | Node.js v24.24.0 (LTS) | `node`, `npm`, `npx`, `corepack` under `/usr/local`, from the official tarball checked against its sha256; the agent launch needs it |

Both recipes pick the amd64 or arm64 tarball by the build's architecture; built and run so far on amd64 only.

## Use them

The kits ship in the npm package of this addon. Name them in the `kits` option; the runner uses
them from the installed package, so they move with the CLI version:

```js
// ~/.bakers/machine.config.js
{
  use: '@bakers-build/addon-runtime-sbx',
  with: { kits: ['ddev', 'node'] },
}
```

- **Version** = the installed CLI's. sbx builds a local kit at `sbx create`, in its shared
  `sbx-kit-builder` sandbox, so a CLI update reaches new sandboxes only. Each sandbox records its
  local kits as `<directory name>#<hash of its files but README.md>`: after an update that changed
  a kit, an existing sandbox is held (below) and the [warm template](./warm.md) is rebuilt under a
  new name; a moved install path (a Node upgrade) or a switch from a path to the bundled name of the
  same kit changes nothing.
- **Links:** the runner hands sbx each bundled kit as a link,
  `~/.cache/bakers/runtime-sbx/kits/<installation>/<kit>` (below `$XDG_CACHE_HOME` when set). sbx
  names a local kit after its path and cuts that path at `@`, which npm's `@bakers-build` folder has.
- **Own kits:** any other entry is passed to sbx as given: an absolute local directory (also
  hashed; its path must not contain `@`), a Git reference or an OCI image.
- **Existing sandboxes** were created with the kits of their time. A sandbox whose recorded `kits`
  differ from the configured ones (another list, or a local kit whose files changed) is held,
  naming `sbx rm <name>`.
- **Check a kit** before configuring it: `sbx kit validate <absolute path of the kit directory>`.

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
no CI job publishes the bakers kits per release yet, so `kits` takes the bundled names above.

## Ask for a missing kit

A project that needs another tool in every sandbox (a database client, a language runtime) first
checks whether `provision_up` can install it per ticket. If every ticket needs it before the agent
starts, open a ticket in the bakers project naming the tool, its version and why provisioning cannot
bring it; the kit then lands next to `ddev` and `node`. Until then, a machine can point `kits` at a
kit directory of its own.
