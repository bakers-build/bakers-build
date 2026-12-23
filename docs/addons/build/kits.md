# Kits

A **kit** adds a tool to every ticket VM: DDEV, Node or one of your own. The
[sbx](/addons/runtime-sbx) and [microsandbox](/addons/runtime-microsandbox) runtimes take the same
kits. A kit adds files to the VM's image and may run a command at each start; services and
project dependencies belong in `provision_up`.

## Choose kits for a project

```js
// .bakers/project.config.js
runtime: {
  kits: {
    ddev: { version: '1.25.6' }, // argument values; {} takes the defaults
    'my-tool': {},               // .bakers/kits/my-tool/, or a kit of an addon
  },
},
```

The project needs no permission from the machine for this. A machine can add kits for all its
projects with the runtime's `kits` and `kitArgs` options.

- **Order:** the machine's kits first, then the project's others. A kit both name is added once.
- **Which kit a name means:** `kits/<name>/` beside the project config, else the kit of an
  [addon](#share-kits-from-an-addon), else the bundled one.
- **Which value an argument gets:** the machine's `kitArgs` (`ddev.version` before `version`), then
  the project's, then the kit's default.
- **DDEV version:** without a value the kit's default is used if it satisfies
  `ddev_version_constraint` in `.ddev/config.yaml`. If it does not, runs are held and the
  message asks for `runtime.kits.ddev.version`.
- **When it applies:** the runner reads config and kits from the project checkout, never from a
  ticket's worktree, so a change takes effect once it is merged there.

::: warning Update the runners first
A CLI older than `runtime.kits` refuses a project config that contains it.
:::

## Bundled kits

| Kit | Argument | Default | Adds |
|---|---|---|---|
| `ddev` | `version` | 1.25.6 | `ddev`, `ddev-hostname`, `mkcert` |
| `node` | `version` | 24.24.0 | `node`, `npm`, `npx`, `corepack` |

Both check the download against the list its release publishes (`checksums.txt`,
`SHASUMS256.txt`), for amd64 and arm64. This catches a broken download, not a compromised release.
At each start `ddev` also makes the `*.ddev.site` names of the VM's known sites resolve.

## Write a kit

A kit is a folder with two files named after it. The format is sbx's own, a
[v3 mixin](https://github.com/docker/sandbox-kit-spec/blob/main/docs/spec/SPEC-v3.md).

`.bakers/kits/my-tool/my-tool.yaml`, starting with exactly this line:

```yaml
# syntax=docker/sandbox-kit:3
schemaVersion: "3"
kind: mixin
displayName: My tool
description: What it adds
args:
  version:
    default: "2.1.0"
    pattern: '^[0-9]+\.[0-9]+\.[0-9]+$'
    buildArg: MY_TOOL_VERSION
provides: ["my-tool@${{ kit.args.version }}"]
requires: ["docker"]
capabilities:
  - type: com.docker.sandbox/lifecycle@1
    config:
      startup:
        - command: [sh, -c, "mkdir -p ~/.my-tool"]
```

`.bakers/kits/my-tool/my-tool.dockerfile`:

```dockerfile
# syntax=docker/dockerfile:1
FROM alpine:3.22 AS fetch
ARG MY_TOOL_VERSION
RUN mkdir /out && wget -qO /out/my-tool "https://example.com/my-tool-${MY_TOOL_VERSION}" \
  && chmod 755 /out/my-tool

# Only the files the kit adds.
FROM scratch
COPY --from=fetch /out/ /usr/local/bin/
```

| Field | Meaning |
|---|---|
| `args.<name>` | A value a project may set: `default` or `required`, `pattern` or `enum`, and the `buildArg` that hands it to the Dockerfile. |
| `provides` | `<name>@<version>` each; the version is required. |
| `requires` | `<name>` or `<name> >= 1.2, < 2` each. Another kit or the runtime must provide it: both bring `docker`, microsandbox also `node`. |
| `startup` | Commands run in the VM at **every** start, so each must bear repeating. They run as the run's user, who has `sudo`, unless `user` names another. |

- A failing startup command stops the run and names the kit. The next try runs it again.
- A kit folder holds plain files only; a symlink is refused.
- A kit that does not work as configured holds the runs of that runtime only, with the reason.
- sbx accepts the format's other fields and capabilities too. microsandbox takes only the
  files of the last build stage: it refuses a kit that uses other fields or sets `ENV` there, and
  names what it cannot apply.
- The runner's host builds the kit, so review `.bakers/kits` like the project's hooks.

## Share kits from an addon

An addon can bring kits for several projects. Its preset exports `kits`, and each entry names a kit
folder in the format above:

```js
// preset.js of @agency/bakers-addon
import { fileURLToPath } from 'node:url';

const dir = (name) => fileURLToPath(new URL(`./kits/${name}`, import.meta.url));

export const kits = (acc) => [
  ...acc,
  { alias: 'agency-tool', description: 'Our shared tool', kit: dir('agency-tool') },
];
```

The package holds `kits/agency-tool/agency-tool.yaml` and `agency-tool.dockerfile`. Its
`package.json` exports the preset and, when published, ships the folder:

```json
{
  "name": "@agency/bakers-addon",
  "version": "1.0.0",
  "type": "module",
  "exports": { "./preset": "./preset.js" },
  "files": ["preset.js", "kits"]
}
```

List the addon in the project or the machine config, and name the kit:

```js
// .bakers/project.config.js
addons: ['@agency/bakers-addon'],
runtime: { kits: { ddev: {}, 'agency-tool': { version: '1.2.0' } } },
```

- **Listing is not choosing:** a listed addon only offers its kits. A VM gets those that
  `runtime.kits` or the machine's `kits` option names. The runner
  [installs the package](/configuration/guides/install-addon-packages) from beside the config.
- **`kit`** is the absolute path of the folder, and the folder's name must be the `alias`.
- **Two addons with one alias:** the last one wins, and a warning at start names both. A project's
  addon comes after a machine's; one listed in both keeps the machine's place.
- **Replacing a bundled kit:** an addon kit called `ddev` or `node` is used instead of the bundled
  one, without a warning.
- **A broken kit** holds the runs once it is chosen, and the message names the kit and its addon. No
  other kit of that name takes its place.
- **Trust:** the runner's host builds the kits of addons too, so list only addons whose
  Dockerfiles you would run there.

::: warning Update the runners first
A CLI older than this contribution does not load an addon that exports only `kits`.
:::

## Changes

The runner [restarts itself](/cli/runner#restart-on-change) when a file in the project's `kits`
folder, in the kit folder of a listed addon or in `.ddev/config.yaml` changes, as soon as the
project or the machine names a kit.

A changed kit file or argument means a new image and a new warm template. A VM made before the
change is held, with the command that removes it. Removing it loses its uncommitted files and DDEV
data. A kit's `README.md` does not count.
