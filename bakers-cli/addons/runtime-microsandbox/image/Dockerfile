# The VM image of @bakers-build/addon-runtime-microsandbox: runtime-docker's image for the agent
# (BASE, built locally, never pulled) plus Docker, DDEV and the relay a ticket's VM needs.
ARG BASE
FROM alpine:3.22 AS ddev
ARG DDEV_VERSION=v1.25.6
ARG DDEV_SHA256=6bb2e9f136f34d13c1a2b3d96d2e52e9cadc76c10e6962ec5f65ec9db4570f4f
RUN set -eu; \
 wget -qO /tmp/ddev.tgz "https://github.com/ddev/ddev/releases/download/${DDEV_VERSION}/ddev_linux-amd64.${DDEV_VERSION}.tar.gz"; \
 echo "${DDEV_SHA256}  /tmp/ddev.tgz" | sha256sum -c -; \
 mkdir /out; tar -xzf /tmp/ddev.tgz -C /out ddev ddev-hostname mkcert

FROM ${BASE}
USER root
ARG RUN_UID=1000
ARG RUN_GID=1000
# socat relays the tool port and the preview ports. The run user may use sudo and Docker: the
# boundary is the VM, not the user.
RUN set -eu; \
 apt-get update; \
 apt-get install -y --no-install-recommends curl ca-certificates socat sudo iptables iproute2 procps kmod xz-utils jq; \
 install -m 0755 -d /etc/apt/keyrings; \
 curl -fsSL https://download.docker.com/linux/debian/gpg -o /etc/apt/keyrings/docker.asc; \
 . /etc/os-release; \
 echo "deb [arch=amd64 signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/debian $VERSION_CODENAME stable" > /etc/apt/sources.list.d/docker.list; \
 apt-get update; \
 apt-get install -y --no-install-recommends docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin; \
 rm -rf /var/lib/apt/lists/*; \
 groupmod -o -g "$RUN_GID" node; usermod -o -u "$RUN_UID" -g "$RUN_GID" -aG docker node; \
 chown -R "$RUN_UID:$RUN_GID" /home/node; \
 echo 'node ALL=(ALL) NOPASSWD:ALL' > /etc/sudoers.d/node
COPY --from=ddev /out/ /usr/local/bin/
