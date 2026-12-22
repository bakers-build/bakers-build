---
title: Links
description: Configure hooks.links, the commands that print a URL for a ticket's worktree, and how agents, the ticket's Links form and its entry point open them.
---

# Links

A link is a command in the top-level `hooks` object of `.bakers/project.config.js` that prints a URL for the ticket's worktree, such as a one-time login to its site. Agents, the ticket's *Links* form and the ticket's entry point open it; nobody but the maintainer picks the command.

## Configuration

`hooks.links` maps keys (lowercase letters, digits, `_`, `-`) to `{ command, description, secret?, args? }`. `args` maps names (lowercase letters, digits, `_`) to `{ description?, enum?, test_account?, pattern?, optional? }`: `enum` maps each allowed value to the label a person sees; `test_account: true` takes the names of the [test accounts](/configuration/project/test-accounts) instead; an arg without `enum` is free text up to 2,048 characters, checked against `pattern` when set. Every arg is required unless `optional: true`. `secret: true` marks a URL that grants access, so agents use it themselves and never copy it into comments.

```js
hooks: {
  links: {
    preview: { command: 'bash .bakers/provision.sh link preview', description: 'Open the site' },
  },
},
```

[Lifecycle hooks](/configuration/project/hooks#links) shows this repository's `login` link, [DDEV](/addons/ddev#agent-tools) its command.

## How the command runs

The command runs on the host through `sh -c` in the worktree, with the environment of `provision_up`. Each declared arg arrives as the variable `BAKERS_LINK_<NAME>` (uppercased, empty when an optional arg is absent), never as an argument or shell text. An unknown arg, a missing required one, a value outside `enum` or the test accounts, or one that fails `pattern` is refused before the command runs.

The command may start its environment first and has 25 seconds; a slower cold start is cut off, so start the environment first (for DDEV `ddev_start`) and open the link again. The last output line that is an `http://` or `https://` URL is the link; no URL or a non-zero exit is an error whose output shows URLs cut to their origin. When an addon such as [Ports](/addons/ports) has a tunnel running for the URL's origin, the link uses the tunnel origin with the same path and query. With the machine's [`tunnel: true`](/configuration/machine#preview-link-tunnels) and no tunnel yet, Ports first shares the one service of this worktree the URL points at; if that fails, the link stays local only and the runner logs a warning. Otherwise it is local only.

## Where links open

| Where | Who | Gets |
|---|---|---|
| The [tool](/addons/build/tools) `link(key, args?)` | Agents in a run of the ticket | One URL, the entry point for people (comments, outtakes, questions and testing instructions), built from the ticket's URL, the key and the set args in declared order without running the command; a call that names its ticket by identifier only reads the URL from the server. Without a ticket URL it says that no entry point exists. With `save: true` the runner also stores the entry point under the ticket's *Test links*, titled `Log in as <account label>` for a test account, else the key (`Preview`); a repeat stores nothing new and a failed write only logs a warning. Agents store entry points only this way: the runner refuses an entry link in their own ticket link writes. Its description lists the keys, args and enum labels. |
| *Links* under the ticket's *More → Addons* | Anyone who may update the ticket | One form per key, enum labels as choices. The answer links to the URL and is visible only to the sender, the runner's owner and site administrators. |
| `<ticket url>/link/<key>?<arg>=<value>…` | Anyone who may update the ticket | A page that says the link is being generated and then goes to a fresh URL by itself, on every open. |

The entry point is the link to hand to a person: it stays valid, never carries a token and opens only for people who may update the ticket. A guest of the ticket sees no *Links* form and gets no link. The runner needs the ticket's worktree; without `hooks.links` there is no tool and no form, and the entry point says that the link is not set up.

### What the entry point shows

Opening it sends one request to the runner and shows *Link is being generated* with one status line: *Waiting for the runner*, then *Starting the environment and creating the link*. As soon as the link is there, the page opens it by itself, also without JavaScript. Reloading the page sends nothing new. Only the person who opened the link, the runner's owner and site administrators can read it. It ends in one of these:

| Page | Meaning | What to do |
|---|---|---|
| *(redirect)* | The link is ready | Nothing; a gated preview takes you through its gate to the clean URL. |
| *The preview asks for a password* | The link is ready behind an ungated tunnel's basic auth. | Copy the user and password, press *Open*, enter them when the browser asks. |
| *The runner is offline* | No runner, or not online. No request was sent. | Start the runner, then open the link again. |
| *This link is not set up* | The runner offers no link with this key. No request was sent. | Add the key to `hooks.links` and restart the runner. |
| *This link cannot be opened* | The account or an argument is not allowed, or the runner no longer serves the workspace. No request was sent. | Use an entry point the `link` tool returns, or ask the runner's owner. |
| *The runner could not create the link* | The runner reported a failure, for example the command failed or the ticket has no worktree there; the page shows why. | Fix the cause, then *Try again*. |
| *The runner answered without a link* | The answer holds no `http(s)` URL. | Check the command's last output line, then *Try again*. |
| *The runner did not answer in time* | No answer within 180 seconds. | *Try again*. |
| *This link works only on the runner's machine* | No tunnel shares the URL. | On that machine, *Open on this machine*. Elsewhere, set [`tunnel: true`](/configuration/machine#preview-link-tunnels) or run `bakers ports up` there, then *Try again*. |

A failed link shows the command's output, URLs cut to their origin, to the person who opened it, so a link command prints nothing secret besides the URL.

## Verify

Run `bakers config check --scope project`, then run each link's command in a worktree with its `BAKERS_LINK_*` variables set and open the URL it prints last. On a ticket the runner works, call `link(<key>, args)` and open the entry point it returns as someone who may update the ticket.
