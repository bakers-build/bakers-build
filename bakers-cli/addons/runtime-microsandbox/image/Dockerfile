# The run image of @bakers-build/addon-runtime-microsandbox: runtime-docker's image
# (BASE, built locally, never pulled) plus the two tools the VM's start script needs.
ARG BASE
FROM ${BASE}
USER root
# socat relays the guest's tool port to the host over vsock; setpriv drops root to the run user.
RUN apt-get update \
 && apt-get install -y --no-install-recommends socat \
 && (command -v setpriv || apt-get install -y --no-install-recommends setpriv) \
 && rm -rf /var/lib/apt/lists/*
