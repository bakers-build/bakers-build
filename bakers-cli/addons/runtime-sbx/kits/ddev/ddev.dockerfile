# syntax=docker/dockerfile:1
# Bump: README.md. The version and both checksums change together.
FROM --platform=$BUILDPLATFORM alpine:3.22 AS fetch
ARG TARGETARCH
ARG DDEV_VERSION=1.25.6
ARG DDEV_SHA256_AMD64=6bb2e9f136f34d13c1a2b3d96d2e52e9cadc76c10e6962ec5f65ec9db4570f4f
ARG DDEV_SHA256_ARM64=45373c8809ba6f60df9bd7f6be6cf2ff5b3abee9ab1902ad98f01a081c28bb8e
RUN set -eu; \
    case "$TARGETARCH" in \
      amd64) sum="$DDEV_SHA256_AMD64" ;; \
      arm64) sum="$DDEV_SHA256_ARM64" ;; \
      *) echo "ddev kit: unsupported architecture $TARGETARCH" >&2; exit 1 ;; \
    esac; \
    wget -qO /tmp/ddev.tar.gz "https://github.com/ddev/ddev/releases/download/v${DDEV_VERSION}/ddev_linux-${TARGETARCH}.v${DDEV_VERSION}.tar.gz"; \
    echo "$sum  /tmp/ddev.tar.gz" | sha256sum -c -; \
    mkdir /out; \
    tar -xzf /tmp/ddev.tar.gz -C /out ddev ddev-hostname mkcert

# A mixin carries only the files it adds.
FROM scratch
COPY --from=fetch /out/ /usr/local/bin/
