# Add a new agent harness

Implement the adapter between bakers.build and an agent program that has no bakers.build integration yet. A **harness** tells bakers.build how to launch that program and collect its run transcript.

This example targets `my-agent`, a hypothetical CLI with the contract below. The adapter is complete for that contract; the agent program itself is something you provide. No Claude addon or other existing harness is loaded.

## The agent program's API

| Operation | Required behavior of `my-agent` |
|---|---|
| `my-agent --session <id> --prompt <text>` | Start an interactive session in the current working directory. Treat the prompt as one argument. |
| `my-agent` | Start without an initial prompt. |
| Transcript | Write the session's transcript to `.my-agent/<id>.log` in that working directory. Flush it before reporting the ticket step complete. |
| Existing session ID | Reopen that session rather than refusing or creating an unrelated transcript. |

Replace this command and transcript format with your program's actual API when adapting the example. Node.js and your agent executable must be available to the runner user. Configure its model and authentication in the agent's own settings.

## The bakers.build API {#the-bakers-api}

The public interfaces are exported from `@bakers-build/conductor/contract`. JavaScript packages implement their methods directly; TypeScript authors can import `AgentPlugin`, `BbAgent`, `AgentRunIdentity` and `AgentFootprint` as types.

| Part | What bakers.build calls or reads |
|---|---|
| Preset `agents(acc)` | Return the previous candidates plus your candidate. |
| Candidate `{ alias, agent }` | Give the integration a selectable name and its plugin. |
| `AgentPlugin.createAgent(config)` | Construct a `BbAgent`. |
| `launchCommand(prompt, run?, workspacePath?, tools?, env?, …, askApprovals?)` | Return the shell command; the executor starts it in the worktree. `askApprovals`, the eighth argument, is `true` for a [thread](/get-started/daily-work/talk-in-a-thread) on the host of a machine that isolates ticket runs: start `yolo` as `system`, so the harness's own settings decide; keep every other mode. |
| `launchesReadOnly` (optional) | `true` when `launchCommand` honours `readOnly`, its ninth argument, in every mode, also `yolo`: no file can be written and no command can write one, while the `tools` server stays usable. Without it, only threads with their own worktree or in a runtime that isolates run. |
| `transcriptDir` (optional) | The directory inside the worktree where the harness keeps transcripts, so they do not count as work when a thread's worktree is removed. |
| `holdsConversation` (optional) | `true` when the command stays open for more messages after the first answer. Only such an agent runs threads. |
| `resumesConversation` (optional) | `true` when `launchCommand` honours `run.resume` and the agent implements `sessionExists`: with `resume: true` and an empty prompt, open the existing conversation `run.sessionId` with every other argument unchanged, and send nothing. Only such an agent can [resume an ended thread](/get-started/daily-work/resume-a-thread). |
| `getRunLog(worktreePath, run?)` | Return only the named run's transcript; return `''` when unavailable. |
| `parseFootprint(log)` | Return usage metrics without throwing on missing or partial logs. |
| `secretEnv` (optional, on the agent and its plugin) | Names the variables its runs may receive from the [env files](/configuration/env-files) or the runner's shell. `prepareRun` gets the values in `context.secrets` and reads no env file or `process.env` for them; an undeclared machine-file value never reaches a run. |

If the program reads its settings and login from a folder in the user's home, implement the optional `prepareRun(context)` and return `stageHome(context, layout)` from the same contract. It builds that folder in the run's private home: `source` is the folder on the host, `home` its name in the run's home, and `homeEnv` the variable that points your program at it. `copy` names writable copies, `share` read-only links, `persist` transcript folders kept on the host, `secrets` the variables to forward, and `sharedLogins` the login files. `dirs` maps a folder to the mode it is created with before anything is put in it, such as `{ credentials: 0o700 }`. A login is mounted from the host, never copied, and a forwarded secret never replaces one the run already sets. `RunHomeLayout` is the type of `layout`.

The preset registers the harness; it does not start it. During dispatch, bakers.build selects the candidate, constructs the adapter and asks for a launch command. During finalization it reads the transcript and metrics.

## Create the package

Create `~/.bakers/addons/my-agent/package.json`:

```json
{
  "name": "example-my-agent",
  "version": "0.0.0",
  "private": true,
  "type": "module",
  "main": "./preset.js",
  "exports": {
    ".": "./preset.js",
    "./preset": "./preset.js"
  }
}
```

Create `~/.bakers/addons/my-agent/preset.js`:

```js
import { readFile } from 'node:fs/promises';
import { join } from 'node:path';

export const scopes = ['machine'];

const quote = (value) => "'" + value.replaceAll("'", "'\\''") + "'";

const plugin = {
  kind: 'agent',
  id: 'my-agent',
  requiredModules: [],
  async createAgent() {
    return {
      id: 'my-agent',
      launchCommand(prompt, run) {
        const args = ['my-agent'];
        if (run) {
          if (!/^[a-zA-Z0-9_-]+$/.test(run.sessionId)) {
            throw new Error('Invalid session ID');
          }
          args.push('--session', quote(run.sessionId));
        }
        if (prompt !== '') args.push('--prompt', quote(prompt));
        return args.join(' ');
      },
      async getRunLog(worktreePath, run) {
        const ids = run?.attemptFamily ?? (run ? [run.sessionId] : []);
        for (const id of [...ids].reverse()) {
          if (!/^[a-zA-Z0-9_-]+$/.test(id)) continue;
          try {
            return await readFile(join(worktreePath, '.my-agent', id + '.log'), 'utf8');
          } catch {
            // A missing or unreadable transcript must not break finalization.
          }
        }
        return '';
      },
      parseFootprint() {
        return {
          tokens: 0, duration_s: 0, agent_turns: 0,
          tool_calls: 0, user_prompts: 0, user_prompt_words: 0, active_s: 0,
        };
      },
    };
  },
};

export const agents = (acc) => [
  ...acc,
  { alias: 'my-agent', agent: plugin },
];
```

## Enable and verify

Append `'./addons/my-agent'` to `addons` in `~/.bakers/machine.config.js`. If you maintain an explicit `agents.catalog`, add `{ harness: './addons/my-agent', alias: 'my-agent' }` to it. Keep the remaining settings.

```sh
bakers config check --scope machine --online
bakers agents
```

Restart the runner and expect the `my-agent` alias with harness ID `my-agent`. With your CLI installed, dispatch a disposable ticket labelled `agent:my-agent`: check that it receives the prompt, writes the run's transcript and completes the ticket through your normal bakers.build workflow.

## Limits and responsibilities

This adapter reports zero metrics because the example transcript API supplies no usage data. Implement `parseFootprint` for your program's format to collect them. It does not configure MCP or implement an OS sandbox: the program runs with the runner user's access. See [run security](/agents/permissions-and-isolation) before enabling a real harness.

The optional `tools` argument is an object with a `url` field: `tools.url` is the run's runner MCP URL. Its bearer token is provided in `BAKERS_CONDUCTOR_TOKEN`; use your program's MCP configuration mechanism without putting tokens in command arguments or logs. A program that cannot use MCP can call `bakers tools` from its run environment.

An agent that refuses reused session IDs also implements `sessionExists(worktreePath, sessionId)`. bakers.build can then choose a new attempt identity. Transcript lookup must respect `run.attemptFamily`; selecting the newest file in a directory can attach another run's transcript.

Remove the addon/catalog entry and restart the runner before deleting this package.

Continue with [Add a new client](/addons/build/connect-a-new-client) or the [preset API](/addons/build/addon-api-reference).
