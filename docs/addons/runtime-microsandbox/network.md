# microsandbox network and credentials

What a ticket VM of the [microsandbox runtime](/addons/runtime-microsandbox) can reach, and what it sees
of your secrets.

## Reachable hosts

Only the model API, the hosts Docker and DDEV pull from, `allowHosts`, `network.allow` and the
hosts of `secrets` are reachable, on ports 443 and 80 unless an entry names another. Private
networks and the host's loopback are not. msb does not report which host it refused.

A DDEV project that builds a Playwright image also needs `mcr.microsoft.com`,
`*.data.mcr.microsoft.com`, `cdn.playwright.dev`, `playwright.download.prss.microsoft.com` and
`storage.googleapis.com`.

## Credentials

The model credential and `secrets` stay on the host: the VM sees the placeholder `$MSB_<NAME>`, and
msb puts the value into request headers to that secret's hosts. A changed model credential restarts
the VM; a run whose agent takes it from another variable replaces the VM, with its database. DDEV's
containers do not get the placeholders.

The run token stays on the host too: the VM sees `msb-relay`, and the launcher puts the real token
into each request to the runner tools. While the run lasts, any process in the VM can call those
tools, but none can take the token away.

Agents sign in as listed under the Docker runtime's
[Before the first run](/addons/runtime-docker#before-the-first-run); one that needs a mounted login
file is refused.
