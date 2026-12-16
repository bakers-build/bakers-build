# node kit

sbx mixin kit (spec v3) that adds Node.js to a ticket sandbox of the
[sbx runtime](../../../../../docs/addons/runtime-sbx/kits.md). The agent launch of the bakers CLI needs
`node` inside.

- **Version:** Node.js v24.24.0 (LTS "Krypton", 2026-12-07).
- **Contents:** `node`, `npm`, `npx` and `corepack` with their `lib`, `include` and `share` trees under
  `/usr/local`, from `node-v24.24.0-linux-<arch>.tar.xz`, checked against the release's
  `SHASUMS256.txt`:

  | Architecture | sha256 |
  |---|---|
  | x64 (amd64) | `e18f625c59096773a08eabc889e41a9b44a265478ca3ad36441b66f8216dde17` |
  | arm64 | `1d72b6c0f94bed300f455af7a57c373b1b899cf6768c51176b336a200db5de31` |

Not Node 26: its official binary needs `libatomic.so.1`, which the claude kit sandbox lacks
(`node: error while loading shared libraries`, measured 2026-12-15).

## Bump

1. Pick a release from `https://nodejs.org/dist/index.json` with `lts` set whose binary runs in the
   claude kit (`ldd node` shows nothing `not found`).
2. Read `https://nodejs.org/dist/v<version>/SHASUMS256.txt` and take the lines
   `node-v<version>-linux-x64.tar.xz` and `node-v<version>-linux-arm64.tar.xz`.
3. Set `NODE_VERSION`, `NODE_SHA256_X64` and `NODE_SHA256_ARM64` in `node.dockerfile`, the
   `provides` version in `node.yaml` and the version and table above.
4. On a host with sbx: `sbx kit validate <absolute path of this directory>`, then create one
   sandbox with it and run `node --version`.
