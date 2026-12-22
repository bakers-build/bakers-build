# syntax=docker/dockerfile:1
# NODE_VERSION comes from the descriptor's `version` argument (node.yaml).
FROM --platform=$BUILDPLATFORM alpine:3.22 AS fetch
ARG TARGETARCH
ARG NODE_VERSION
RUN set -eu; cd /tmp; \
    case "$TARGETARCH" in \
      amd64) arch=x64 ;; \
      *) arch="$TARGETARCH" ;; \
    esac; \
    file="node-v${NODE_VERSION}-linux-${arch}.tar.xz"; \
    release="https://nodejs.org/dist/v${NODE_VERSION}"; \
    apk add --no-cache xz; \
    wget -q "$release/SHASUMS256.txt" "$release/$file"; \
    awk -v file="$file" '$2 == file' SHASUMS256.txt > sum; \
    [ -s sum ] || { echo "node kit: $release/SHASUMS256.txt does not list $file" >&2; exit 1; }; \
    sha256sum -c sum; \
    mkdir /out; \
    tar -xJf "$file" -C /out --strip-components=1; \
    rm -f /out/CHANGELOG.md /out/LICENSE /out/README.md

# A mixin carries only the files it adds: bin/, include/, lib/, share/ under /usr/local.
FROM scratch
COPY --from=fetch /out/ /usr/local/
