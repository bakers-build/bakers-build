# syntax=docker/dockerfile:1
# Bump: README.md. The version and both checksums change together.
FROM --platform=$BUILDPLATFORM alpine:3.22 AS fetch
ARG TARGETARCH
ARG NODE_VERSION=24.24.0
ARG NODE_SHA256_X64=e18f625c59096773a08eabc889e41a9b44a265478ca3ad36441b66f8216dde17
ARG NODE_SHA256_ARM64=1d72b6c0f94bed300f455af7a57c373b1b899cf6768c51176b336a200db5de31
RUN set -eu; \
    case "$TARGETARCH" in \
      amd64) arch=x64; sum="$NODE_SHA256_X64" ;; \
      arm64) arch=arm64; sum="$NODE_SHA256_ARM64" ;; \
      *) echo "node kit: unsupported architecture $TARGETARCH" >&2; exit 1 ;; \
    esac; \
    apk add --no-cache xz; \
    wget -qO /tmp/node.tar.xz "https://nodejs.org/dist/v${NODE_VERSION}/node-v${NODE_VERSION}-linux-${arch}.tar.xz"; \
    echo "$sum  /tmp/node.tar.xz" | sha256sum -c -; \
    mkdir /out; \
    tar -xJf /tmp/node.tar.xz -C /out --strip-components=1; \
    rm -f /out/CHANGELOG.md /out/LICENSE /out/README.md

# A mixin carries only the files it adds: bin/, include/, lib/, share/ under /usr/local.
FROM scratch
COPY --from=fetch /out/ /usr/local/
