# DDEV login links for test personas

Read when a run checks or hands over a web surface as a named persona.

A persona is a test account by name (`north-lead`), listed in `test_accounts` of
`.bakers/project.config.js` and in the `link` tool's *Test accounts* block, with `expect` for the
ones to be denied ([Test accounts](../configuration/project/test-accounts.md)). The project's
`login` link takes them as its `user` values and signs one in on this worktree's site, starting a
stopped site first. The link gets 25 seconds; when a cold start times out, run `ddev_start` and
call it again:

```text
link('login', { user: 'north-lead', path: '/bakers/tickets' })
```

It returns two URLs. The direct URL, a one-time login already on the running tunnel or marked
local only, is for the run's own checks. A reviewer gets the entry point it returns beside it, which
creates a fresh link each time they open it:

```text
Entry point (for people: comments, outtakes, questions and testing instructions): <ticket url>/link/login?user=north-lead&path=%2Fbakers%2Ftickets
Direct URL (own checks only, never in comments): <one-time login URL> (local only — no tunnel runs)
```

Without a ticket URL the result says that no entry point exists; then report it, never build one.

The entry point opens for everyone who may update the ticket; the ticket's *Addons* card offers the
same login as the *Links* form. `anonymous` gets the entry point that `link('preview')` returns. A persona whose
`expect` is `denied` or `read-only` still gets its entry point: the denial is what the reviewer
should see. A person may also use the ticket's *Test as* message. A persona outside
`test_accounts` is reported as **missing**; never log in as an administrator or another persona
instead, and create no account here.

Hand over one entry point per persona and page, with persona and environment, and update it in place
when the page changes; one-time URLs expire and stay out of comments and evidence.

Without the `link` tool, `provision_exec('uli', ['north-lead', '<url>'])` issues the one-time link
against a base URL the reviewer can reach, the tunnel from `ports_status` when one runs.
