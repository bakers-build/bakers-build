# The VM image of @bakers-build/addon-runtime-microsandbox: runtime-docker's image for the agent
# (BASE, built locally, never pulled) plus Docker and the relay every ticket's VM needs. Other
# tools come as kits, in layers on top (@bakers-build/addon-runtime-vm).
ARG BASE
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
