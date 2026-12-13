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
| The [tool](/addons/build/tools) `link(key, args?)` | Agents in a run of the ticket | Two URLs. The entry point, for people (comments, outtakes, questions and testing instructions), built from the ticket's URL, the key and the set args in declared order; without a ticket URL it says that no entry point exists. The direct URL, for the agent's own checks only, marked `(local only — no tunnel runs)` without a tunnel. Its description lists the keys, args and enum labels. |
| *Links* under the ticket's *More → Addons* | Anyone who may update the ticket | One form per key, enum labels as choices. The answer links to the URL and is visible only to the sender, the runner's owner and site administrators. |
| `<ticket url>/link/<key>?<arg>=<value>…` | Anyone who may update the ticket | A redirect to a fresh URL on every open. An offline runner, an unknown key or invalid arguments show a notice; a failed or timed-out answer, or one without a usable link, shows a notice with a retry. |

The entry point is the link to hand to a person: it stays valid, never carries a token and opens only for people who may update the ticket. A guest of the ticket sees no *Links* form and gets no redirect. The runner needs the ticket's worktree; without `hooks.links` there is no tool and no form, and the entry point answers with a notice that the link cannot be opened.

A failed link shows the command's output, URLs cut to their origin, to the person who opened it, so a link command prints nothing secret besides the URL.

## Verify

Run `bakers config check --scope project`, then run each link's command in a worktree with its `BAKERS_LINK_*` variables set and open the URL it prints last. On a ticket the runner works, call `link(<key>, args)` and open the entry point it returns as someone who may update the ticket.
