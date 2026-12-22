# ddev kit

Adds the DDEV CLI to a ticket VM of the sbx and microsandbox runtimes
([kits](../../../../../docs/addons/build/kits.md)).

- **Contents:** `ddev`, `ddev-hostname` and `mkcert` in `/usr/local/bin`, from the release tarball
  `ddev_linux-<arch>.v<version>.tar.gz` (amd64, arm64), checked against the release's
  `checksums.txt`. Docker comes with the VM.
- **At every start:** adds `<name>.ddev.site` to `/etc/hosts` for each site in the run user's
  `~/.ddev/project_list.yaml`. A VM start may reset that file.

## Bump

Set the default `version` in `ddev.yaml` and in the table of the kits page. Then build it once:
`docker build --build-arg DDEV_VERSION=<version> -f ddev.dockerfile .`
