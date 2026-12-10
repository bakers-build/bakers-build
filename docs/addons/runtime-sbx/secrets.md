# sbx secrets

Under the [sbx runtime](/addons/runtime-sbx) no credential but a subscription token enters a sandbox in plain
text: each reaches it only as a placeholder, and the sbx proxy on the host puts the real value into the
request headers sent to its hosts. Configure them in `secrets`, normally
with [`env()`](/configuration/env-files#values-in-config-files), so `.bakers.env` stays their
single source:

```js
// ~/.bakers/machine.config.js
export default ({ env }) => ({
  addons: [
    {
      use: '@bakers-build/addon-runtime-sbx',
      with: {
        secrets: {
          KEYTEC_REGISTRY_TOKEN: { value: env('KEYTEC_REGISTRY_TOKEN'), hosts: ['git.key-tec.de'] },
        },
      },
    },
  ],
});
```

- **Placeholder:** the agent, `provision_up` and `provision_exec` see `NAME=bakers-sbx-NAME`, in
  new and existing sandboxes; a value of `NAME` from an env file never reaches them. The sbx
  proxy on the host puts the real value into request headers to the listed `hosts`.
- **Sync:** at each runner start (a config or env-file change restarts it) the runner runs
  `sbx secret set-custom` per entry, the value on stdin only, and removes entries it created that
  are no longer configured; others stay. A refused call holds dispatch 5 minutes, naming the
  command and `sbx version`.
- **Hosts:** each listed host is allowed in every sandbox without repeating it in `allowHosts`.
- **DDEV:** with `secrets` set, DDEV's global `web_environment` in the sandbox gets each
  placeholder, `HTTP(S)_PROXY` pointing at the sbx proxy, a `NO_PROXY` that keeps
  DDEV-internal traffic direct, and `SSL_CERT_FILE`,
  `CURL_CA_BUNDLE`, `NODE_EXTRA_CA_CERTS` and `REQUESTS_CA_BUNDLE` on a bundle of the system CAs,
  the proxy CA and mkcert's root, shipped through `homeadditions`. It takes effect at the next
  `ddev start` or `ddev restart`.

## Model credential

An API key (`ANTHROPIC_API_KEY`, `OPENAI_API_KEY`, `CODEX_API_KEY`) goes in as the sbx
`anthropic` or `openai` service secret of the ticket's sandbox; the agent sees the dummy
`sk-bakers-sbx-proxy`, approved for Claude in its run home. A subscription token
(`CLAUDE_CODE_OAUTH_TOKEN`) is the one exception: the sbx proxy strips it
(measured on sbx 0.51), so it stays in the agent's environment. With both set, the API key
wins and the token stays out of the sandbox.

From `~/.bakers/envs/runtime/.bakers-sbx.env` a run takes only the agent's model credential;
every other variable there is ignored, declared names included, and the start log names each one.

## Limits

- Secrets: the proxy replaces a placeholder only in request headers, unchanged, to a listed host.
  Basic Auth (Base64 first), signatures computed from the secret (AWS SigV4, HMAC), non-HTTP use
  (database passwords, SSH keys, git over SSH) and values in a URL or body do not work; such a
  credential stays on the host for a host-side tool, as `forge_push` does.
- Secrets are global on the machine: every sandbox may use a placeholder, which is useless off its
  hosts. `sbx secret set-custom` is experimental in sbx 0.51.
- `NO_PROXY` keeps DDEV's own and common add-on services (`solr`, `elasticsearch`, `opensearch`,
  `chrome`, `selenium-*`, `mailpit`, `varnish`) direct; HTTP to another service or a custom
  `project_tld` goes through the proxy.
- Each sandbox's DDEV picks the setup up only at its next `ddev start` or `ddev restart`.
- The runner syncs the sbx store at its first sbx run, not at its start. Removing the addon
  leaves its entries: remove each with `sbx secret rm --placeholder bakers-sbx-NAME`.

The flags used here are those of sbx 0.51's `--help`. Unverified on a live host: the DDEV proxy
setup against a registry, and an agent authenticating through the `anthropic` service secret.
