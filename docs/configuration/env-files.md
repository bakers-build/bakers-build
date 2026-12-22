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
- **Hand-out**: a variable the agent addon declares reaches the run from the most specific file that sets it. A variable in a project, runtime or agent file reaches the run even when undeclared; one only in the machine file does not. A non-empty value exported in the runner's shell wins over every file, and a host run keeps the shell's own value. A variable the runner sets for the run itself, such as `HOME` or a `BAKERS_*` value, is never overridden. Under the [sbx](/addons/runtime-sbx) and [microsandbox](/addons/runtime-microsandbox) runtimes a run takes nothing from the runtime file but the agent's model credential, not even declared names; give a sandbox other credentials through the runtime's `secrets` option ([sbx](/addons/runtime-sbx/secrets), [microsandbox](/addons/runtime-microsandbox/network)), which hands them over only as placeholders.
- **Addons**: an agent or runtime addon reads only the values the runner hands it, never an env file or the runner's environment.
- **Addon credentials**: a variable an addon option ending in `_env` names, such as the forge's `token_env` or `private_key_env`, counts as declared for that addon alone. It resolves like a run's env without the runtime and agent files: a non-empty shell value, then the project file, then the machine file. The addon gets only its own names, and nothing is written to the runner's environment. A run still gets a project-file value as above, so keep a credential agents must not see in the machine file. A name set nowhere fails the addon's first call with an error naming the variable and the files searched. The start log and `bakers agents` (`addon_env`) show each name's source, never its value.

## Values in config files

`machine.config.js` and `project.config.js` may export a function instead of an object. The runner calls it with `env`, and `env('NAME')` returns the value of `NAME`. The value can go anywhere in the file, for example deep inside an addon's `with`:

```js
// @bakers-schema-version 1
export default ({ env }) => ({
  schema_version: 1,
  project: { name: 'demo' },
  addons: [
    { use: '@acme/addon-tunnel', with: { transport: { with: { password: env('TUNNEL_PASSWORD') } } } },
  ],
});
```

- **Order**: a non-empty shell value, then the project file, then the machine file, like an `_env` option. The project is the one `project.config.js` names. For `machine.config.js` it is the runner's project; other readers, such as `bakers ui`, take `BAKERS_PROJECT`, else the project config above the working directory, else no project file.
- **Unset**: a name set nowhere fails the load with an error that names the variable and the files searched.
- **Hidden**: errors, log lines, `bakers runner check` and `bakers agents` show `env('NAME')` in place of a value `env()` returned. Values shorter than 4 characters are not hidden. `addon_env` in `bakers agents` and the start log list each name read under `config`, with its source and never its value. An addon still gets the real value and can print it itself.
- **Form**: write `({ env }) => ({ … })`, an arrow function that returns an object literal. `bakers config check`, `bakers config` edits and the `project.name` reader read that object without running the file. A value from `env()` counts as computed: config check reports it as checked when the runner loads the file, and the schema then checks the value. A function with a block body cannot be read statically and fails as an unsupported source shape.
- **Plain objects** and `_env` options work as before. An object config reads no env file at load.
