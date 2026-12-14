---
title: Test accounts
description: Declare the accounts a ticket is tested as in test_accounts, reference them from a link arg, and hand a person their login through the ticket's Test as message.
---

# Test accounts

`test_accounts` in `.bakers/project.config.js` lists the accounts a ticket is tested as (`test_as`). Agents pick accounts from this list, derive denial checks from `expect` and hand a person a login through a [link](/configuration/project/links).

## Configuration

`test_accounts` maps account names to `{ label, authenticate, expect?, state? }`:

| Key | Meaning |
|---|---|
| `label` | Required. The name a person sees. |
| `authenticate` | Required. The `hooks.links` key that signs the account in. That link needs an arg with `test_account: true` and no other required arg. |
| `expect` | `denied` or `read-only`: what the account should see on the ticket's change. Agents turn it into a denial check. Without it, the account has access. |
| `state` | A trait the account is expected to be in, such as an unfinished onboarding. Declarative only: the project's own setup puts the account into that state. |

A link arg with `test_account: true` takes the account names as its allowed values and their labels as choices; an account outside the list is refused before the command runs. `test_account` and `enum` exclude each other. A link's own command may accept fewer names than the key pattern allows; this repository's `provision.sh` accepts no `_`. This repository's config, abridged:

```js
test_accounts: {
  'north-lead': { label: 'Northside lead', authenticate: 'login' },
  'north-guest': { label: 'Northside guest', authenticate: 'login', expect: 'read-only' },
  'south-lead': { label: 'Southside lead', authenticate: 'login', expect: 'denied' },
  'no-bakery': { label: 'No bakery', authenticate: 'login', expect: 'denied' },
},
hooks: {
  links: {
    login: {
      command: 'bash .bakers/provision.sh link login',
      description: 'Log in as a test account',
      secret: true,
      args: {
        user: { description: 'Test account', test_account: true },
        path: { description: 'Page to open after login', pattern: '^/', optional: true },
      },
    },
  },
},
```

`bakers config check` and the runner's config load refuse:

- an account without `label` or `authenticate`;
- an `expect` other than `denied` or `read-only`;
- an `authenticate` naming a missing link, a link without a `test_account` arg, or a link with another required arg;
- a `test_account` arg together with `enum`, or a link with more than one `test_account` arg;
- a `test_account` arg without `test_accounts`.

## Where accounts appear

| Where | Who | Gets |
|---|---|---|
| The [tool](/addons/build/tools) `link` | Agents in a run of the ticket | A *Test accounts (test_as)* block in its description: `<name> (<label>) via <authenticate>`, plus `expect` and `state` when set. An account outside the block is reported as missing, never replaced. |
| *Test as* in the ticket's *Addons* card | Anyone who may update the ticket | One form with the accounts as choices. The answer reads ``Test here as <label> (`<account>`) with this login link: [<link description>](<url>)``. Guests of the ticket don't see it. |
| `<ticket url>/link/<authenticate>?<arg>=<account>` | Anyone who may update the ticket | The [entry point](/configuration/project/links#where-links-open), a fresh login on every open. |

Without `test_accounts`, nothing changes: agents read the accounts from the login link's `enum`.

## Verify

Run `bakers config check --scope project`. On a ticket the runner works, open *Test as* in the *Addons* card as someone who may update the ticket and follow the link.
