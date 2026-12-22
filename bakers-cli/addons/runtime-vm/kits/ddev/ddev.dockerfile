# syntax=docker/dockerfile:1
# DDEV_VERSION comes from the descriptor's `version` argument (ddev.yaml).
FROM --platform=$BUILDPLATFORM alpine:3.22 AS fetch
ARG TARGETARCH
ARG DDEV_VERSION
RUN set -eu; cd /tmp; \
    file="ddev_linux-${TARGETARCH}.v${DDEV_VERSION}.tar.gz"; \
    release="https://github.com/ddev/ddev/releases/download/v${DDEV_VERSION}"; \
    wget -q "$release/checksums.txt" "$release/$file"; \
    awk -v file="$file" '$2 == file' checksums.txt > sum; \
    [ -s sum ] || { echo "ddev kit: $release/checksums.txt does not list $file" >&2; exit 1; }; \
    sha256sum -c sum; \
    mkdir /out; \
    tar -xzf "$file" -C /out ddev ddev-hostname mkcert

# A mixin carries only the files it adds.
FROM scratch
COPY --from=fetch /out/ /usr/local/bin/
