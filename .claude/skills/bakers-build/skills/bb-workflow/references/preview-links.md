# Local preview links

Read before sharing the URL of a local service or a persona login.

## Project links

When the `link` tool is offered, the project's links (`hooks.links`) own preview and login URLs.
`link(<key>, {<arg>: <value>})` returns two URLs. The **direct URL**, on a running tunnel or marked
**local-only**, is for your own checks. The **entry point** is for people: it creates a fresh link
each time someone who may update the ticket opens it. Comments, outtakes, questions and testing
instructions carry that entry point as returned, at most one per account and target, updated in
place. When the result says no entry point exists, say so too.

`test_as` names accounts from the project's `test_accounts`, listed in the `link` tool's
*Test accounts* block; an account's `expect` (`denied`, `read-only`) is its denial check. A person
gets the ticket's *Test as* message or the entry point. An account outside the block is **missing**,
never substituted. Without the block, the accounts are the `login` key's enum values.

## Tunnels

Without the `link` tool:

1. Read the run-provided `BAKERS_TUNNEL`: `1`/`true` enables, `0`/`false` disables.
   Absent or unrecognized means policy unknown.
2. Enabled: inspect tunnels, share addon-claimed services and remove tunnels through the
   [tool discovery and fallback](tools.md#choose-an-operation). Use only an addon-claimed service key,
   never a raw port. Use the returned public origin and preserve path/query/fragment; verify
   links and redirects. For multiple aliased hosts, use the full per-host service key.
   The project owns public-hostname login. Apply the shared fallback when tools are unavailable.
   A protected frp URL asks for credentials shown nowhere: a person reaches it only through a link
   entry point, so without project links name the service in frp's `public` list or report it
   unreachable for people.
3. Disabled: share locally. Unknown policy or failure: state the reason and label the URL
   **local-only**.

Durable records identify service, worktree and reproduction command; ephemeral tunnel hostnames
are access instructions, not durable evidence.
