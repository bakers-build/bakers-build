# node kit

Adds Node.js to a ticket VM ([kits](../../../../../docs/addons/build/kits.md)). An sbx sandbox needs
it for the agent launch; the microsandbox image has a Node of its own.

- **Contents:** `node`, `npm`, `npx` and `corepack` with their `lib`, `include` and `share` trees under
  `/usr/local`, from `node-v<version>-linux-<arch>.tar.xz` (x64, arm64), checked against the
  release's `SHASUMS256.txt`.

Not Node 26: its official binary needs `libatomic.so.1`, which the claude kit sandbox lacks
(`node: error while loading shared libraries`, measured 2026-12-15).

## Bump

1. Pick a release from `https://nodejs.org/dist/index.json` with `lts` set whose binary runs in the
   claude kit (`ldd node` shows nothing `not found`).
2. Set the default `version` in `node.yaml` and in the table of the kits page.
3. On a host with sbx, create one sandbox with it and run `node --version`.
