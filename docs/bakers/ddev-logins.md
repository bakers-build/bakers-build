# DDEV login links for test personas

Read when a run checks or hands over a web surface as a named persona.

A persona is a test account by name (`north-lead`), listed in `test_accounts` of
`.bakers/project.config.js` and in the `link` tool's *Test accounts* block, with `expect` for the
ones to be denied ([Test accounts](../configuration/project/test-accounts.md)). The project's
`login` link takes them as its `user` values and signs one in on this worktree's site, starting a
stopped site first. The link gets 25 seconds; when a cold start times out, start the site (with the
`ddev` tool `ddev(['start'])` when it is offered, otherwise `ddev_start`) and call it again:

```text
link('login', { user: 'north-lead', path: '/bakers/tickets' })
```

It returns a one-time login URL, already on the running tunnel or marked local only. That URL is
for the run's own checks. A reviewer gets the ticket's entry point instead, which creates a fresh
link each time they open it:

```text
<ticket url>/link/login?user=north-lead&path=/bakers/tickets
```

The entry point opens for everyone who may update the ticket; the ticket's *Addons* card offers the
same login as the *Links* form. `anonymous` gets the `<ticket url>/link/preview` entry point. A persona whose
`expect` is `denied` or `read-only` still gets its entry point: the denial is what the reviewer
should see. A person may also use the ticket's *Test as* message. A persona outside
`test_accounts` is reported as **missing**; never log in as an administrator or another persona
instead, and create no account here.

Hand over one entry point per persona and page, with persona and environment, and update it in place
when the page changes; one-time URLs expire and stay out of comments and evidence.

Without the `link` tool, `ddev(['drush', 'uli', '--name=north-lead', '--uri=<url>'])` when the `ddev` tool is
offered, otherwise `provision_exec('uli', ['north-lead', '<url>'])`, issues the one-time link against a base URL
the reviewer can reach, the tunnel from `ports_status` when one runs.
