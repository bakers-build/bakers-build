# Install addon packages

The addons in the [catalog](/addons/available-addons) ship with bakers.build. For any other addon, name its package in a `package.json` beside the config that lists it, and the runner installs it on every machine. It does not install the tools an addon needs, such as an agent's CLI.

**You need:** npm on the `PATH` of the machine that runs the runner.

| | Project | Machine |
|---|---|---|
| Package list | `.bakers/package.json` | `~/.bakers/package.json` |
| Installed to | `.bakers/node_modules` | `~/.bakers/node_modules` |
| Listed in | `project.config.js` | `machine.config.js` |

## List and lock a package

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

2. Create the lock file in the same folder, and again after every change to the list. The runner refuses a lock file that does not match, but cannot see a change under `overrides`:

   ```sh
   npm install --package-lock-only --ignore-scripts
   ```

3. Add the package to `addons` in the config.
4. For a project, add `/.bakers/node_modules*` to `.gitignore` and commit `package.json` and `package-lock.json`. The `*` also covers the runner's temporary folder and lock.

## When the runner installs

The runner installs exactly the locked versions before it loads the config, at `bakers runner start` and `once`, and [again when the lock file changes](/cli/runner#restart-on-change). While `package.json` and the lock file are unchanged, it needs no npm and no network. `bakers config check`, `bakers ui` and `bakers runner start --dry-run` install nothing; they name a missing addon and its folder.

## Rules and limits

- **Private packages:** npm runs as your user, with your npm and Git access. An `.npmrc` beside the `package.json` applies too.
- **Built files:** install scripts do not run, so an addon from Git must have its built files committed.
- **Local addons:** list their path in `addons`. A `file:` entry in `package.json` is refused.
- **Other folders:** beside a config outside `.bakers`, the runner installs nothing; install its addons there yourself.
- **Worktrees:** nothing is installed from a ticket's worktree or any other linked Git worktree; the start says so. A changed list applies once it is in the project checkout.
- **Failure:** the message names the folder and npm's reason, and packages installed earlier stay in place. An addon that still cannot be found follows the [usual rules](/addons/configure-addons#which-file-takes-addons): a project addon stops the start, a machine addon is skipped with a warning.

## Check

```sh
bakers config check --scope all
bakers runner start
```

Before the first start, the check warns `addon_not_installed` for the new package. After it, the warning is gone. Next: [configure the addon](/addons/configure-addons).
