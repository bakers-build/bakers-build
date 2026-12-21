# sbx kits

A ticket sandbox of the [sbx runtime](/addons/runtime-sbx) starts from sbx's claude kit, which has
no DDEV and no Node. The tools come from **mixin kits** (sbx kit spec v3), one `--kit` each in
`sbx create`, layered in the order of the `kits` option. Each kit is a directory with a descriptor
`<name>.yaml` and its recipe `<name>.dockerfile`.

## Available kits

They live in the bakers repository under `bakers-cli/addons/runtime-sbx/kits/` and are versioned
with it; each directory's `README.md` names its version, contents and bump steps.

| Kit | Version | Contents |
|---|---|---|
| `ddev` | DDEV v1.25.6 | `ddev`, `ddev-hostname`, `mkcert` in `/usr/local/bin`, from the release tarball checked against its sha256 |
| `node` | Node.js v24.24.0 (LTS) | `node`, `npm`, `npx`, `corepack` under `/usr/local`, from the official tarball checked against its sha256; the agent launch needs it |

Both recipes pick the amd64 or arm64 tarball by the build's architecture; built and run so far on amd64 only.

## Use them

sbx 0.51 takes a kit as an absolute local directory, a Git reference or an OCI image. The bakers
kits are not published to a registry yet, so a machine uses them as local directories, from one
detached checkout of the bakers repository per release, outside every working copy:

```sh
git clone https://github.com/bakers-build/bakers-build ~/.bakers/kits/<version>
git -C ~/.bakers/kits/<version> checkout --detach <release commit>
```

```js
// ~/.bakers/machine.config.js
{
  use: '@bakers-build/addon-runtime-sbx',
  with: {
    kits: [
      '/home/<user>/.bakers/kits/<version>/bakers-cli/addons/runtime-sbx/kits/ddev',
      '/home/<user>/.bakers/kits/<version>/bakers-cli/addons/runtime-sbx/kits/node',
    ],
  },
}
```

- **Pin a version** with that path: a kit moves only with a new directory and the changed `kits`
  lines. A changed path also changes the [warm template](./warm.md)'s name, and sandboxes
  created with the old kits are held, so nothing runs a mix. Remove an old directory once no
  sandbox and no template uses it. sbx builds a local kit at `sbx create`, in its shared
  `sbx-kit-builder` sandbox; a checkout that moves in place (a `git pull` in a working copy)
  reaches new sandboxes unnoticed, which the per-release directory avoids.
- **Existing sandboxes** were created with the kits of their time. A sandbox whose recorded `kits`
  differ from the configured ones is held, naming `sbx rm <name>`; a changed directory content
  under the same path is not detected.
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
no CI job publishes the bakers kits per release yet, so `kits` takes the local directories above.

## Ask for a missing kit

A project that needs another tool in every sandbox (a database client, a language runtime) first
checks whether `provision_up` can install it per ticket. If every ticket needs it before the agent
starts, open a ticket in the bakers project naming the tool, its version and why provisioning cannot
bring it; the kit then lands next to `ddev` and `node`. Until then, a machine can point `kits` at a
kit directory of its own.
