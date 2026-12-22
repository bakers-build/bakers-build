# ddev kit

sbx mixin kit (spec v3) that adds the DDEV CLI to a ticket sandbox of the
[sbx runtime](../../../../../docs/addons/runtime-sbx/kits.md).

- **Version:** DDEV v1.25.6.
- **Contents:** `ddev`, `ddev-hostname` and `mkcert` in `/usr/local/bin`, from the release tarball
  `ddev_linux-<arch>.v1.25.6.tar.gz`, checked against the release's `checksums.txt`:

  | Architecture | sha256 |
  |---|---|
  | amd64 | `6bb2e9f136f34d13c1a2b3d96d2e52e9cadc76c10e6962ec5f65ec9db4570f4f` |
  | arm64 | `45373c8809ba6f60df9bd7f6be6cf2ff5b3abee9ab1902ad98f01a081c28bb8e` |

  Docker itself comes with the sandbox; this kit adds only the CLI.

## Bump

1. Read `https://github.com/ddev/ddev/releases/download/v<version>/checksums.txt` and take the
   lines `ddev_linux-amd64.v<version>.tar.gz` and `ddev_linux-arm64.v<version>.tar.gz`.
2. Set `DDEV_VERSION`, `DDEV_SHA256_AMD64` and `DDEV_SHA256_ARM64` in `ddev.dockerfile`, the
   `provides` version in `ddev.yaml` and the table above.
3. On a host with sbx: `sbx kit validate <absolute path of this directory>`, then create one
   sandbox with it and run `ddev version`.
