# syntax=docker/dockerfile:1
# jammy, not noble: its libraries need glibc 2.35, and a Debian 12 VM has 2.36.
# Built for the VM's platform, never $BUILDPLATFORM: ldd runs the browser's own loader.
FROM mcr.microsoft.com/playwright:v1.61.1-jammy AS collect
SHELL ["/bin/bash", "-euo", "pipefail", "-c"]
WORKDIR /opt/playwright
RUN mkdir browsers lib; \
    cp -a /ms-playwright/{chromium,chromium_headless_shell,ffmpeg}-* browsers/; \
    find browsers -type f \( -perm -u+x -o -name '*.so*' \) | while read -r file; do \
      if head -c4 "$file" | grep -qa ELF; then echo "$file"; fi; \
    done > /tmp/elf; \
    # NSS loads these by name, so ldd does not list them. \
    find /usr/lib -name 'libsoftokn3.so' -o -name 'libfreebl*3.so' -o -name 'libnssckbi.so' > /tmp/nss; \
    grep -q libsoftokn3 /tmp/nss; \
    # ldd fails for a static binary such as ffmpeg, which needs nothing. \
    cat /tmp/elf /tmp/nss | while read -r file; do ldd "$file" 2>&1 || true; done > /tmp/ldd; \
    if grep 'not found' /tmp/ldd; then echo 'playwright kit: a library is missing' >&2; exit 1; fi; \
    # The VM's own glibc stays in charge: none of its files are copied. \
    dpkg -L libc6 | xargs -n1 basename | sort -u > /tmp/glibc; \
    { cat /tmp/nss; awk '$2 == "=>" && $3 ~ /^\// { print $3 }' /tmp/ldd; } | sort -u \
      | while read -r library; do \
          case "$library" in /opt/playwright/*) continue ;; esac; \
          grep -qxF "$(basename "$library")" /tmp/glibc || cp -L "$library" lib/; \
        done
# The VM has no /etc/fonts, and without one every generic family renders as monospace.
RUN cp -rL /etc/fonts fontconfig
# Libraries and font configuration stay private: only these wrappers point the browsers at them.
# On arm64 Playwright names the headless shell headless_shell.
RUN for name in chrome 'chrome-headless-shell|headless_shell' ffmpeg-linux; do \
      found=0; \
      for binary in $(find /opt/playwright/browsers -type f -regextype posix-extended -regex ".*/($name)"); do \
        mv "$binary" "$binary.bin"; \
        printf '#!/bin/sh\nexport FONTCONFIG_PATH="${FONTCONFIG_PATH:-/opt/playwright/fontconfig}"\nLD_LIBRARY_PATH=/opt/playwright/lib${LD_LIBRARY_PATH:+:$LD_LIBRARY_PATH} exec %s.bin "$@"\n' "$binary" > "$binary"; \
        chmod 755 "$binary"; found=1; \
      done; \
      [ "$found" = 1 ] || { echo "playwright kit: no $name in the image" >&2; exit 1; }; \
    done
# playwright-cli bundles its own playwright-core, which would look for another Chromium revision.
RUN npm install --prefix cli --no-audit --no-fund @playwright/cli@0.1.23; \
    chrome="$(find /opt/playwright/browsers/chromium-* -name chrome)"; \
    printf '#!/bin/sh\nexport PLAYWRIGHT_MCP_EXECUTABLE_PATH="${PLAYWRIGHT_MCP_EXECUTABLE_PATH:-%s}"\nexec node /opt/playwright/cli/node_modules/@playwright/cli/playwright-cli.js "$@"\n' "$chrome" > /usr/local/bin/playwright-cli; \
    chmod 755 /usr/local/bin/playwright-cli; \
    chmod -R a+rX /opt/playwright

# A kit carries only the files it adds.
FROM scratch
COPY --from=collect /opt/playwright/ /opt/playwright/
COPY --from=collect /usr/local/bin/playwright-cli /usr/local/bin/playwright-cli
COPY --from=collect /usr/share/fonts/ /usr/share/fonts/playwright/
