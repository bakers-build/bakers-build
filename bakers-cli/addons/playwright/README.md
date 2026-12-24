# @bakers-build/addon-playwright

Offers the kit `playwright` ([kits](../../../docs/addons/build/kits.md)): Chromium and `playwright-cli`
for a ticket VM of the sbx and microsandbox runtimes, without a container. Use:
[the addon's page](../../../docs/addons/playwright.md).

- **Source:** everything comes from `mcr.microsoft.com/playwright:v<version>-jammy`; no browser is
  downloaded beside it. `jammy`, because its libraries need glibc 2.35 and a Debian 12 VM has 2.36;
  those of `noble` need a newer one.
- **`/opt/playwright/browsers`:** `chromium`, `chromium_headless_shell` and `ffmpeg`. Each binary is
  renamed to `<name>.bin`; a wrapper in its place points it at the libraries.
- **`/opt/playwright/lib`:** the browsers' libraries without glibc's own files. Only the wrappers use
  them, so the VM's libraries stay as they are.
- **`/usr/local/bin/playwright-cli`:** `@playwright/cli` with `PLAYWRIGHT_MCP_EXECUTABLE_PATH` set to
  that Chromium, because its own playwright-core expects another revision. A wrapper, because
  microsandbox refuses a kit that sets `ENV`.
- **`/usr/share/fonts/playwright`:** the image's fonts. `/opt/playwright/fontconfig` is its
  `/etc/fonts`, which the VM lacks; the wrappers set `FONTCONFIG_PATH` to it.

`preset.js` is plain JavaScript, so a project can list this folder by path without a build.

## Bump

The image version, `@playwright/test` of the suite and `playwright` of the theme change together;
`@playwright/cli` has versions of its own and only has to drive that Chromium.

1. Set the version in `playwright.dockerfile` (`FROM`), in `provides` of `playwright.yaml`, in
   `tests/playwright/package.json`, in `web/themes/custom/bb_theme/package.json`, in
   `docker/e2e/Dockerfile` and in `docs/addons/playwright.md`; update both lock files. For a new
   `@playwright/cli`, set it in `playwright.dockerfile`.
2. Build it: `docker build -t kit-playwright -f playwright.dockerfile .` in `kits/playwright`. The
   build fails when a library or a browser is missing.
3. In a ticket VM, unpack `/opt`, `/usr/local/bin` and `/usr/share` of that image into `/`, then run
   `playwright-cli open <site>/user/login`, `snapshot` and `screenshot`.
4. Set the tested pair in `tests/contract/ddev-provision.sh`, case `playwright-image`. It fails as
   long as one of the versions differs.
