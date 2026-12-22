# Configure addons

Enable an existing addon without writing one. Choose it in the [catalog](/addons/available-addons), check its prerequisites, then append its entry to the correct file. The runner installs addon packages you [list beside that file](#install-addon-packages); it never installs the tools an addon needs, such as an agent's CLI.

## AI first

Ask your agent to read the selected addon's guide and existing configuration, explain the owning file, apply the smallest change and run its documented checks.

## Which file takes `addons`

| Contributions | Configuration |
|---|---|
| Agent harnesses | Machine only: `~/.bakers/machine.config.js`. |
| herdr, server remote, Git workspace | Project only: `.bakers/project.config.js`. |
| Ports, DDEV, herdr-core, Orca, Artifacts | Machine or project; follow the integration's guide. |
| Authentication and connection plugins | Your private [connection file](/configuration/connection). |

Append entries; keep existing identity and engine settings. Use a package name for defaults, or `{ use, with }` for options:

```js
addons: [
  '@bakers-build/addon-bakers-ui-artifacts',
  {
    use: '@bakers-build/addon-ports',
    with: {
      transport: { use: '@bakers-build/addon-ports-cloudflare-quick' },
    },
  },
],
```

The package must resolve from the configuration directory, working directory or CLI installation. Local paths resolve relative to the configuration file.

**Machine/project precedence:** the same package and alias become one entry. A machine `with` replaces the project `with` as a whole; absent machine options preserve project options. [Ports](/addons/ports-services#options) merges service rules by key; that merge is deprecated and warns. Agent and runtime options a project may change are [slot keys](/configuration/slot-catalogs#slot-keys), set in the `agents` and `runtime` blocks without listing the addon. Wrong-scope entries warn and do not load; online checks report an error. Missing machine packages warn and are skipped; missing project or connection packages fail loading.

UI entries layer in machine, connection, project order and deduplicate resolved modules. See the [API reference](/addons/build/addon-api-reference#addon-entry-fields) for aliases and author declarations.

## Install addon packages

The addons in the catalog ship with bakers.build. For any other addon, name its package in a `package.json` beside the config that lists it:

| | Project | Machine |
|---|---|---|
| Package list | `.bakers/package.json` | `~/.bakers/package.json` |
| Installed to | `.bakers/node_modules` | `~/.bakers/node_modules` |
| Listed in | `project.config.js` | `machine.config.js` |

1. Write the list. npm can install from a Git repository, so no registry is needed:

   ```json
   {
     "private": true,
     "type": "module",
     "dependencies": {
       "@agency/bakers-addon": "git+ssh://git@github.com/agency/bakers-addon.git#v1.4.0"
     }
   }
   ```

2. Create the lock file in the same folder, and again after every change to the list:

   ```sh
   npm install --package-lock-only --ignore-scripts
   ```

3. Add the package to `addons` in the config.
4. For a project, add `/.bakers/node_modules*` to `.gitignore` and commit `package.json` and `package-lock.json`. The `*` also covers the runner's temporary folder and lock.

The runner installs exactly the locked versions before it loads the config, at `bakers runner start` and `once`, and [again when the lock file changes](/cli/runner#restart-on-change). An unchanged lock file needs no npm and no network. `bakers config check`, `bakers ui` and `bakers runner start --dry-run` install nothing; they name a missing addon and its folder.

- **Private packages:** npm runs as your user, with your npm and Git access. An `.npmrc` beside the `package.json` applies too.
- **Built files:** install scripts do not run, so an addon from Git must have its built files committed.
- **Local addons:** list their path in `addons`. A `file:` entry in `package.json` is refused.
- **Worktrees:** nothing is installed from a ticket's worktree. A changed list applies once it is in the project checkout.
- **Failure:** the message names the folder and npm's reason, and packages installed earlier stay in place. An addon that still cannot be found follows the rules above: a project addon stops the start, a machine addon is skipped with a warning.

## Connection defaults

Keep generated Essentials configuration: it supplies rendering, schema and name resolution. Do not enable its constituent packages separately.

Type, recipe and label names are resolved or created in the ticket's workspace through the [named tools](/cli/tools#tools). Environment names must already exist in the ticket's project; an unknown name stops the write.

For UI workspace selection, use the [connection's `workspace_id`](/configuration/connection#fields) or `bakers ui --workspace`. It does not scope ordinary CLI calls or replace the runner's project/workspace configuration.

## Check

```sh
bakers config check --scope machine --online
bakers config check --scope project --online
```

Check the scope you changed, restart the runner or UI, then follow the addon's success check. Old `agents.addons` and top-level `ports` settings require [configuration migration](/configuration/guides/update-bakers-build).
