# Env files

Beside the machine's [secrets file](/configuration/machine#secrets-file), the runner looks for one env file per level, from general to specific. Every file that exists is loaded; a later file overrides an earlier one per variable. A missing file is no error.

| Level | File | Key |
|---|---|---|
| Machine | `~/.bakers/.bakers.env` | the secrets file |
| Project | `~/.bakers/envs/project/.bakers-<project>.env` | `project.name` in `project.config.js`, e.g. `.bakers-bakers.env` |
| Runtime | `~/.bakers/envs/runtime/.bakers-<runtime>.env` | the run's runtime alias, e.g. `.bakers-system.env` |
| Agent addon | `~/.bakers/envs/agent/.bakers-<harness>.env` | the harness id, e.g. `.bakers-claude.env` |
| Agent alias | `~/.bakers/envs/agent/.bakers-<alias>.env` | the agent alias, e.g. `.bakers-opus.env` |

There are no combined files. An alias equal to its harness id is the same file and loads once. A key that is empty or contains `/` or `\` has no file. `BAKERS_HOME` moves all of them.

- **Rules**: format, bad line, permissions (`chmod 600`), redaction and restart on change are those of the secrets file, for every file. The runner loads every file under `~/.bakers/envs/` at start, so a bad file of any project stops the start. It creates the three folders and restarts when a `.bakers-*.env` file in them is written or created; a file written while the runner starts counts only on its next write.
- **Hand-out**: a variable the agent addon declares reaches the run from the most specific file that sets it. A variable in a project, runtime or agent file reaches the run even when undeclared; one only in the machine file does not. A non-empty value exported in the runner's shell wins over every file, and a host run keeps the shell's own value. A variable the runner sets for the run itself, such as `HOME` or a `BAKERS_*` value, is never overridden.
- **Addons**: an agent or runtime addon reads only the values the runner hands it, never an env file or the runner's environment.
- **Addon credentials**: a variable an addon option ending in `_env` names, such as the forge's `token_env` or `private_key_env`, counts as declared for that addon alone. It resolves like a run's env without the runtime and agent files: a non-empty shell value, then the project file, then the machine file. The addon gets only its own names, and nothing is written to the runner's environment. A run still gets a project-file value as above, so keep a credential agents must not see in the machine file. A name set nowhere fails the addon's first call with an error naming the variable and the files searched. The start log and `bakers agents` (`addon_env`) show each name's source, never its value.

## Value references

An addon option whose whole value is `$env.NAME` takes the value of `NAME` when the runner loads its config. `NAME` is a variable name: letters, digits and `_`, not starting with a digit.

```js
// project.config.js
addons: [
  { use: '@acme/addon-deploy', with: { api: { token: '$env.DEPLOY_TOKEN' } } },
],
```

- **Where**: any `with` in `addons[]`, the runtime and agent catalogs, and a slot descriptor (`server`, `executor`, `worktree`, the connection's `server`), at any depth, arrays included. Only a whole value is a reference: `'a $env.X'`, `'$env.a-b'` and `'$env.'` stay literal.
- **Order**: like an `_env` option: a non-empty shell value, then the project file, then the machine file. Runtime and agent files do not count.
- **Unset**: a name set nowhere stops the config load with the option's path, the variable and the files searched. A config without references reads no env file at load.
- **Escape**: a value starting with `$$env.` reaches the addon with one `$` removed: `'$$env.X'` gives `'$env.X'`.
- **Hidden**: `bakers config check`, `slot_options` and the config files keep `$env.NAME`. The start log and `bakers agents` (`addon_env`) list each name with its source, never its value; names in the connection's `server` are not listed there. Errors name paths and variables, never values.
- **Checks**: `bakers config check` validates an addon's `with` against its options schema with the references resolved; a name it cannot resolve is an `env_unset` warning, and that entry's options stay unchecked.
- **Versus `_env`**: an `_env` option names a variable the addon resolves at each call. A reference is resolved once at load and works for every option of every addon. Both keep working.
