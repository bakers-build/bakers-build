# Playwright

**Puts Chromium and `playwright-cli` into every ticket VM, so an agent opens pages, takes screenshots and runs browser tests without a Playwright container.**

The addon offers the [kit](/addons/build/kits) `playwright` for the [sbx](/addons/runtime-sbx) and [microsandbox](/addons/runtime-microsandbox) runtimes. Docker and Bubblewrap runs get no kits.

## Enable it

List the addon and name the kit:

```js
// .bakers/project.config.js
addons: ['@bakers-build/addon-playwright'],
runtime: { kits: { playwright: {} } },
```

The addon has no options.

The kit needs Node: microsandbox has it, sbx takes it from the [`node` kit](/addons/runtime-sbx/kits).

## Use it in a run

| Task | Command in the VM |
|---|---|
| Walk a page | `playwright-cli open <url>`, then `playwright-cli snapshot` or `screenshot` |
| Run a Playwright suite | `PLAYWRIGHT_BROWSERS_PATH=/opt/playwright/browsers npx playwright test` |

The browser belongs to Playwright 1.61.1. A suite finds it only with that version of `@playwright/test`; `playwright-cli` works with any project. `npx playwright install` is not needed.

## Check it works

In a new ticket VM, `playwright-cli open https://example.com` prints the page title, if the VM's [network rules](/addons/runtime-microsandbox/network) allow that host.

## Good to know

- Chromium only, headless; no Firefox or WebKit.
- The kit adds about 760 MB to the VM's image. The runner's host pulls it from `mcr.microsoft.com`; the VM downloads nothing.
- A local HTTPS site with its own certificate needs `ignoreHTTPSErrors`: for `playwright-cli` under `browser.contextOptions` in `.playwright/cli.config.json`.
- A VM made before the kit was added is held; see [Changes](/addons/build/kits#changes).

Package source in a checkout: `bakers-cli/addons/playwright`.
