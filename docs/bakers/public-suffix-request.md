# Public Suffix List request: bakers.run

The hosted preview server serves every preview one label below `bakers.run`
(`<ticket>-<link>-<hash>.bakers.run`), each a different customer's app. Listing the
domain on the [Public Suffix List](https://publicsuffix.org/) keeps one preview from setting
cookies for another, or for the domain itself. The domain is not under `bakers.build`, so
previews never share cookies with the app.

## Before filing

A person does these; none can be done from the repository:

1. Register `bakers.run`, with a renewal period of at least two years (the list's
   guidelines require it to outlast the review).
2. Point `bakers.run` and `*.bakers.run` at the prod host, and add the DNS-01
   resolver `letsencrypt-dns` to that host's Traefik (see `komodo/bakers.toml`, stack
   `bakers-prod`).
3. Create the mailbox `abuse@bakers.build`, named as the abuse contact in
   `docs/self-hosting/previews.md`.
4. Open the pull request below against
   [publicsuffix/list](https://github.com/publicsuffix/list), then add the TXT record
   `_psl.bakers.run` with the pull request URL as its value
   (`https://github.com/publicsuffix/list/pull/<number>`).

Approval can take weeks. Previews work before it; until then they are only as separated as
separate hosts are.

## Pull request text

Title: `bakers.build: add bakers.run`

Change to `public_suffix_list.dat`, in the PRIVATE section, sorted by organization:

```
// bakers.build : https://bakers.build
// Submitted by bakers.build <abuse@bakers.build>
bakers.run
```

Description:

```
Organization: bakers.build (https://bakers.build), a service that runs AI coding agents
on software tickets.

Reason: bakers.run hosts preview deployments of customer applications. Each
preview gets its own subdomain (<ticket>-<link>-<hash>.bakers.run), assigned by
our server and served by a different customer's machine through a tunnel. These
subdomains are mutually untrusting: one customer's preview must not be able to set
cookies for another's, or read cookies scoped to bakers.run. Browsers enforce
this only for public suffixes.

Number of users: every customer preview of the hosted service.

DNS verification: _psl.bakers.run TXT "https://github.com/publicsuffix/list/pull/<number>"

Registration: bakers.run is registered until <date, at least two years ahead>.

Contact: abuse@bakers.build

We have read and follow the guidelines at https://github.com/publicsuffix/list/wiki/Guidelines,
and the domain is not used for anything but previews.
```
