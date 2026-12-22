# DDEV login links for test personas

Read when a run checks or hands over a web surface as a named persona.

A persona is a test account by name (`north-lead`), listed in `test_accounts` of
`.bakers/project.config.js` and in the `link` tool's *Test accounts* block, with `expect` for the
ones to be denied ([Test accounts](../configuration/project/test-accounts.md)). The project's
`login` link takes them as its `user` values:

```text
link('login', { user: 'north-lead', path: '/bakers/tickets' })
```

It returns one URL, the entry point, and runs nothing. A reviewer who opens it is signed in on this
worktree's site with a fresh login each time, the site started first; the login gets 25 seconds, so
start a stopped site (with the `ddev` tool `ddev(['start'])` when it is offered, otherwise
`ddev_start`) before handing the entry point over:

```text
Entry point (for people: comments, outtakes, questions and testing instructions): <ticket url>/link/login?user=north-lead&path=%2Fbakers%2Ftickets
```

Without a ticket URL the result says that no entry point exists; then report it, never build one.

The entry point opens for everyone who may update the ticket; the ticket's *Addons* card offers the
same login as the *Links* form. `anonymous` gets the entry point that `link('preview')` returns. A persona whose
`expect` is `denied` or `read-only` still gets its entry point: the denial is what the reviewer
should see. A person may also use the ticket's *Test as* message. A persona outside
`test_accounts` is reported as **missing**; never log in as an administrator or another persona
instead, and create no account here.

Hand over one entry point per persona and page, with persona and environment, and update it in place
when the page changes; request the ones in the testing instruction with `save: true`, which stores them
under the ticket's *Test links*; one-time URLs expire and stay out of comments and evidence.

Without the `link` tool, `ddev(['drush', 'uli', '--name=north-lead', '--uri=<url>'])` when the `ddev` tool is
offered, otherwise `provision_exec('uli', ['north-lead', '<url>'])`, issues the one-time link against a base URL
the reviewer can reach, the tunnel from `ports_status` when one runs.
