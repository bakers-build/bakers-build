# MicroVM providers as run runtimes

- **Status:** Proposed 2026-12-03 as a survey result. A later ticket accepts or rejects it.
- **Scope:** which microVM providers and hosted agent sandboxes are worth a `runtime` addon next to
  `runtime-bwrap`, `runtime-docker` and the host. Builds on [run isolation](run-isolation.md): its `sbx` measurements
  ([§4–§6][ri]) and its micro-VM row ([§5][ri5]: Firecracker/Kata "about a second", KVM only, "Kata as
  a Docker runtime reuses `runtime-docker`") are cited here, not measured again. No product code.

## Recommendation

| # | Pick | Kind | Why (table columns) | Effort |
|---|---|---|---|---|
| 1 | **Kata Containers as a `runtime-docker` option** | local, Linux | Own guest kernel per run behind the OCI runtime that `runtime-docker` already drives, as run isolation §5 foresaw ([ri5]) (*Control API/CLI fit*); runs the shipped image unchanged (*Agent CLIs*); virtio-fs bind mounts keep the run clone at its path (*Worktree*); Apache-2.0, release 4.4.0 on 2026-11-17 (*License*, *Maturity*). | **3 person-days** |
| 2 | **microsandbox as `runtime-microsandbox`** | local, Linux + macOS | One tool for Linux/KVM, Apple silicon and Windows WHP (*Linux*, *macOS*, *Windows*); OCI images, so the `runtime-docker` image is reused (*Agent CLIs*); `-v` read-write mounts, `-p` ports on 127.0.0.1, a `host` network profile and `--vsock` to a host socket (*Worktree*, *Ports*, *Tool server route*); `exec -t` PTY and a TypeScript SDK (*Control API/CLI fit*, *herdr*); guest boot under 100 ms on an M1, image pull excluded (*Start time*). | **12 person-days** |
| 3 | **E2B as `runtime-e2b`** | hosted | Firecracker microVM per sandbox (*Linux*); PTY API with resize (*herdr*); Docker template (*Docker/DDEV*); egress allowlists and an egress proxy that injects secrets, so they never enter the sandbox (*Data/secrets*); infra Apache-2.0 and self-hostable on one KVM host (*License*); per-second pricing (*Cost*). | **15 person-days** |

Effort scale: `runtime-docker` has 672 and `runtime-bwrap` 411 lines of non-test TypeScript
(`measured: find bakers-cli/addons/runtime-*/src -name '*.ts' ! -name '*.test.ts' | xargs wc -l`).

- **Kata (3 pd)** adds an OCI-runtime option to `runtime-docker` (0.5 pd) that rejects
  `network: 'host'` (Kata has no `--net=host`), so runs use the existing `allowlist` mode, whose proxy is
  a separate container on a Docker network, and `toolServerHosts()` (1 pd), adds a `kata-runtime check` preflight (0.5 pd), and needs a live run
  with herdr detection (1 pd). It reuses the runtime slot interface, the image, the mount/env plumbing
  in `args.ts` and the herdr launcher unchanged.
- **microsandbox (12 pd)** is a new addon about the size of `runtime-docker`: `prepareRun` for the
  private home and `wrap` building `msb run -v … -p …` from the same mounts and env (2 pd); the
  `isolates: true` run clone, with `gitDir` mounted over `<workspace>/.git`, `sharedObjects` and every
  `readPaths` entry read-only (1.5 pd); the tool server route through the `host` profile or a vsock relay,
  with `toolsUrl` (2 pd); the model credential through secret placeholders or a proxy (1.5 pd); `cleanup`
  and stale-sandbox reaping (1 pd); preflight and options schema (1 pd); unit tests, which in
  `runtime-bwrap` outweigh its source (661 vs 411 lines) (1 pd); live verification on Linux and macOS
  (2 pd). It reuses the slot interface, the image and the herdr launcher.
- **E2B (15 pd)** needs parts no local runtime has: the run clone goes in as an upload or a clone of the
  pushed branch, and commits come back as a bundle that the host checks like the run-clone transfer
  (5 pd); the tool server must be reachable from the internet, through `addon-ports`/frp with the run
  token or a provider egress rule (4 pd); DDEV inside through the Docker template (2 pd); the PTY bridge
  into the herdr pane (2 pd); cost limits and cleanup of paused sandboxes (2 pd).

Not picked: **Firecracker** and **Cloud Hypervisor** directly need our own exec agent, TAP/NAT set up
as root, and (Firecracker) cannot share the worktree; **libkrun/krunvm** is a fallback if microsandbox
stalls, since it is the same idea at a lower level; **Lima, Tart, Apple `container`** are macOS-only
or heavy per run; **OrbStack** runs all machines on one shared kernel; **Daytona** sandboxes are
containers by default and its repository is archived; **Modal** defaults to gVisor; **Fly Machines**'
exec API has no PTY; **Vercel Sandbox** is the hosted alternative to E2B (Firecracker, Docker, PTY over
WebSocket, GA), held back only by the missing self-host path; **Cloudflare** runs only behind a Worker;
**`sbx`** stays as decided in run isolation §6; **gVisor** is no VM.

## Comparison table

Sources are reference links (see [Sources](#sources), accessed 2026-12-03). `unknown` means no primary
source read states it. "infer." marks a conclusion drawn from the cited fact. Rex has no agent detection
for any row ([b364]); the last column is about herdr and herdr-core.

| Provider | Linux, KVM, nested virt | macOS (Apple silicon) | Windows / WSL2 | Start time | Memory overhead | Density | Worktree share, write-back | Ports via `addon-ports`/frp | Docker/DDEV inside | Agent CLIs | Tool server route | Caches | Control API/CLI fit | License | Maturity | Cost | Data and secrets | herdr detection, OSC 7501 |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| Firecracker (+ firecracker-containerd, flintlock) | needs rw `/dev/kvm`; EC2 only `.metal` or nested [fc-start] | no, Linux only [fc-faq] | `unknown` | ≤125 ms to guest userspace [fc-spec] | ≤5 MiB VMM per 1 vCPU/128 MiB guest [fc-spec] | no claim [fc-spec] | no virtio-fs or 9p, block devices only [fc-faq]; flintlock gets virtio-fs only via Cloud Hypervisor [flintlock] | TAP + NAT set up as root; no port forwarding [fc-net] | `unknown` | any rootfs; OCI via firecracker-containerd [fc-ctrd] | vsock to a host Unix socket, needs a relay to 127.0.0.1 [fc-vsock] | extra block drives [fc-faq] | REST on a Unix socket, no exec or PTY [fc-faq]; flintlock gRPC [flintlock] | Apache-2.0; flintlock MPL-2.0 [fc-faq] [flintlock] | v1.18.0; firecracker-containerd archived 2026-11-10 [fc-rel] [fc-ctrd] | self-hosted, none [fc-faq] | local [fc-faq] | launcher applies [b364]; serial console only, OSC `unknown` [fc-faq] |
| Cloud Hypervisor | KVM or MSHV, host kernel ≥ 6.8; nested `unknown` [ch] | no, Linux only [ch] | `unknown` | <100 ms to userspace [ch-site] | "minimal", no figure [ch-site] | `unknown` | virtio-fs via virtiofsd with `CAP_SYS_ADMIN` [ch-fs] | TAP; forwarding `unknown` [ch] | `unknown` | any disk image, no OCI [ch] | vsock to a host Unix socket, relay needed [ch-vsock] | block disks or virtio-fs [ch-fs] | REST + D-Bus, no exec [ch-site] | `unknown` (LICENSES dir) [ch] | v55.0 [ch-rel] | self-hosted, none [ch] | local [ch] | launcher applies [b364]; OSC `unknown` |
| Kata Containers | needs bare metal or nested virt [kata-inst]; `measured: cat /sys/module/kvm_amd/parameters/nested` → 1 on cw-framework (spike record) | `unknown` | `unknown` | no figure [kata] | no figure [kata] | no claim [kata] | virtio-fs host shares (not with Firecracker) [kata-virt] | Docker/CNI bridge, no `--net=host` [kata-lim] | privileged containers [kata-priv]; DDEV `unknown` | any OCI image, so the `runtime-docker` image [kata-lim] | no host network, so bridge address + `toolServerHosts()` (infer.) [kata-lim] | Docker volumes, hostPath [kata-lim] | OCI runtime under Docker/containerd = `runtime-docker`'s `docker run` [kata-lim] | Apache-2.0 [kata] | 4.4.0, 2026-11-17 [kata-rel] | self-hosted, none [kata] | local [kata] | `docker` client in the pane, launcher applies [b364]; `-t` PTY `unknown` |
| libkrun / krunvm / muvm | KVM; nested `unknown` [krun] | ARM64 via HVF; krunkit macOS 14+ [krunkit] | WHP planned [krun] | "fast", no figure [krunvm] | no figure [krunvm] | `unknown` | virtio-fs, read-write default [krun-h] | TSI or passt/gvproxy, `guest:host` forwards [krun] | `unknown` | OCI via krunvm/buildah; `podman --runtime=krun` [krunvm] | vsock-to-Unix-socket maps; TSI to host loopback `unknown` [krun-h] | krunvm volumes [krunvm] | C library; muvm `-t` TTY [muvm] | Apache-2.0 [krun] | libkrun 1.19.8; 2.0 in development [krun-rel] | self-hosted, none [krun] | local [krun] | launcher applies [b364]; TTY console [krun-h], OSC `unknown` |
| microsandbox | KVM; `--nested-virt` flag [msb-cli] | Apple silicon; macOS version and nested virt `unknown` [msb] | WHP [msb] | <100 ms average, M1 [msb] | `unknown` | `unknown` | `-v host:guest`, `:ro` optional [msb-cli] | `-p`, bound to 127.0.0.1 [msb-cli] | "Docker in a Sandbox" guide linked from the README; DDEV unproven [msb] | any OCI image [msb] | `host` network profile or `--vsock` to a host socket [msb-cli] | named volumes under `~/.microsandbox` [msb-vol] | `msb` run/exec/stop/rm; TS SDK; no daemon [msb] | Apache-2.0 [msb] | v0.8.4 beta, 2026-11-30; repo moved org [msb-rel] | self-hosted, none [msb] | local; secrets as host-side placeholders [msb-sec] | launcher applies [b364]; `exec -t` PTY [msb-cli], OSC `unknown` |
| QEMU `microvm` | KVM in examples; nested `unknown` [qemu-mvm] | no (x86 only) [qemu-mvm] | WHPX exists, microvm `unknown` [qemu-intro] | "optimized", no figure [qemu-mvm] | "optimized", no figure [qemu-mvm] | `unknown` | virtio-mmio only, virtio-fs `unknown` [qemu-mvm] | slirp `hostfwd` or passt, no root [qemu-net] | `unknown` | any rootfs, no OCI [qemu-mvm] | slirp gateway 10.0.2.2, loopback mapping `unknown` [qemu-net] | block devices [qemu-mvm] | command line, no exec [qemu-mvm] | GPLv2 [qemu-lic] | QEMU 11.1.4, 2026-11-28 [qemu] | self-hosted, none [qemu-lic] | local [qemu] | launcher applies [b364]; OSC `unknown` |
| Lima (`vz`) | QEMU driver; KVM `unknown` [lima-inst] | macOS 13+, default from 13.5 [lima-vz] | `wsl2` driver; `hcs` experimental [lima-23] | `unknown` | `unknown` | `unknown` | virtiofs default for `vz` [lima-mnt] | auto-forward of guest localhost [lima-port] | yes, `template:docker` [lima] | full distro or `nerdctl` [lima] | `host.lima.internal` = host 127.0.0.1 [lima-net] | instance disk or mounts [lima-mnt] | `limactl`; full VM per run is heavy (infer.) [lima] | Apache-2.0, CNCF [lima] | v2.3.0, 2026-11-06 [lima-rel] | free [lima] | local [lima] | launcher applies [b364]; `limactl shell` PTY `unknown` |
| Tart | not a host [tart-qs] | Apple silicon, macOS 13+; nested M3+/macOS 15+ [tart-faq] | `unknown` | no figure [tart] | `unknown` | 2 macOS guests (licence); Linux `unknown` [tart-faq] | virtiofs `--dir`, read-write default [tart-qs] | NAT, `tart ip` [tart-faq] | `unknown` | Linux VM images, not containers [tart-qs] | host 0.0.0.0 only, not 127.0.0.1 [tart-faq] | `~/.tart` with pruning [tart-faq] | CLI; `tart exec` PTY via guest agent [tart-ga] | FSL-1.1-ALv2 [tart-lic] | 2.42.0; ownership change unverified [tart-rel] | free for internal use [tart] | local [tart-faq] | launcher applies [b364]; PTY [tart-ga], OSC `unknown` |
| OrbStack | no [orb-faq] | macOS 14+ [orb-faq] | no [orb-faq] | 2 s app start [orb] | "less memory", no figure [orb] | one shared VM and kernel, no VM per run [orb-arch] | virtiofs, Mac at `/mnt/mac` [orb-arch] | auto-forward to Mac localhost [orb-net] | engine in the shared VM [orb-arch] | distro machines + OCI [orb-mach] | `host.orb.internal` [orb-net] | persistent machines/volumes [orb-mach] | `orb create`, `orb -m`; PTY `unknown` [orb-mach] | proprietary [orb-faq] | v2.2.5, 2026-10-23 [orb-rel] | $8/seat/month commercial [orb-price] | local [orb] | launcher applies [b364]; OSC `unknown` |
| Apple `container` | no [apc] | Apple silicon, macOS 26+ [apc] | no [apc] | "comparable to a shared VM" [apc-tech] | freed guest memory not returned [apc-tech] | one VM per container [apc-tech] | bind mounts, read-write [apc-vol] | `--publish` from host loopback [apc-net] | `unknown` | OCI images [apc] | host 127.0.0.1 only via a sudo DNS rule [apc-host] | named volumes [apc-vol] | `run --rm`, `exec -it`, `delete` [apc-cmd] | Apache-2.0 [apc] | 1.7.1 [apc-rel] | free [apc] | local [apc-vol] | launcher applies [b364]; `-t` TTY [apc-cmd], OSC `unknown` |
| E2B | Firecracker, hosted [e2b-infra]; self-host on one KVM host [e2b-infra] | client only, CLI via Homebrew [e2b-cli] | `unknown` | ~1 s resume from pause [e2b-pers] | sizes from 128 MiB [e2b-price] | 10 / 100 / 1,100 concurrent by plan [e2b-price] | upload/download API; clone inside [e2b-up] [e2b-git] | public `<port>-<id>.e2b.app` instead [e2b-url] | Docker template, `sudo docker` [e2b-docker] | custom templates [e2b-tpl] | public URL or tunnel needed [e2b-net] | pause, snapshots, volumes (beta) [e2b-pers] | JS/Python SDK, PTY with resize [e2b-pty] | Apache-2.0 infra [e2b-infra] | GA date `unknown` | $0.000014/vCPU-s, $0.0000045/GiB-s [e2b-price] | EU cluster on request; egress proxy injects secrets [e2b-eu] [e2b-sec] | launcher applies [b364]; "escape sequences" via PTY [e2b-pty], OSC 7501 `unknown` |
| Fly Machines (+ Sprites) | Firecracker, hosted [fly-fc] | flyctl on macOS [fly-inst] | flyctl on Windows [fly-inst] | existing <1 s, new low double-digit s [fly-ov] | up to 2 GB per shared CPU [fly-size] | best effort per region [fly-ov] | no upload API; `config.files` or clone [fly-api] | app services, public hostname [fly-ov] | daemon self-installed (forum) [fly-dind] | any OCI image [fly-docker] | public URL or tunnel (infer.) [fly-api] | volumes; rootfs reset on start [fly-api] | REST exec without PTY [fly-oapi] | proprietary platform `unknown` | core product [fly-ov] | ~$6.70/month shared-1x 1 GB [fly-price] | EU regions ams/arn/cdg/fra [fly-reg] | launcher applies [b364]; no PTY over API [fly-oapi] |
| Modal Sandboxes | gVisor default; VM runtime optional [modal] | client `unknown` | `unknown` | `unknown` | from 0.125 core / 128 MiB [modal-price] | 250 / 10,000 by plan [modal-price] | filesystem API, volumes [modal-files] | TCP tunnels `*.w.modal.host` [modal-net] | only with the VM runtime [modal] | custom images [modal] | public URL or tunnel; egress policies [modal-net] | snapshots, 30 days [modal-snap] | Python/JS/Go; `exec(pty=True)` [modal-ref] | client Apache-2.0, not self-hostable [modal-client] | GA `unknown` | $0.00003942/core-s [modal-price] | EU regions at a multiplier [modal-reg] | launcher applies [b364]; PTY [modal-ref], OSC `unknown` |
| Daytona | **containers** by default, VM optional [day-iso] | client `unknown` | `unknown` | <90 ms (containers) [day-sb] | default 1 vCPU / 1 GiB [day-sb] | pooled per tier [day-lim] | filesystem and git APIs [day-sb] | `{port}-{id}` preview URLs [day-prev] | DinD snapshot images [day-snap] | OCI snapshots [day-sb] | public URL or tunnel; egress by tier [day-net] | volumes, snapshots [day-sb] | five SDKs, PTY [day-pty] | repo archived, license empty [day-gh] | hosted docs v2.1; repo archived [day-gh] | $0.0504/vCPU-h [day-price] | `us` and `eu` targets [day-sb] | launcher applies [b364]; PTY [day-pty], OSC `unknown` |
| Vercel Sandbox | Firecracker, hosted [vsb] | client `unknown` | `unknown` | "milliseconds" [vsb] | 2 GB per vCPU [vsb-price] | 10 / 10,000 by plan [vsb-price] | from git URL, tarball, snapshot [vsb-sdk] | `sandbox.domain(port)`, 15 ports [vsb-sdk] | Docker supported [vsb] | OCI images; Node LTS default [vsb] | public URL or tunnel; egress rules [vsb-sdk] | persistent by default, snapshots 30 days [vsb-price] | JS/Python, `openInteractive()` PTY [vsb-sdk] | SDK Apache-2.0, not self-hostable [vsb-gh] | GA 2026-01-30 [vsb-ga] | $0.128/CPU-h [vsb-price] | EU regions fra1, cdg1, … [vsb-reg] | launcher applies [b364]; PTY over WebSocket [vsb-sdk], OSC `unknown` |
| Cloudflare Containers / Sandbox | VM per instance, technology unnamed [cf-sb] | Worker-only client [cf-ct] | Worker-only client [cf-ct] | `unknown` | lite 256 MiB upward [cf-lim] | account caps 15,000 vCPU [cf-lim] | Files API, R2 mounts; clone inside [cf-files] | Worker previews [cf-prev] | DinD as root, `--iptables=false` [cf-dind] | Dockerfile images [cf-ct] | Worker outbound handler [cf-sec] | snapshots, R2 backups; disk lost on stop [cf-life] | TS SDK behind a Worker [cf-cmd] | SDK Apache-2.0 [cf-gh] | GA 2026-04-13 [cf-ga] | $0.000020/vCPU-s [cf-price] | "Region:Earth"; EU residency `unknown` [cf-sec] | launcher applies [b364]; OSC `unknown` |
| Northflank Sandboxes (found on the way) | Kata + Cloud Hypervisor (vendor blog) [nf-blog] | client `unknown` | `unknown` | <1 s [nf] | plan sizes [nf] | `unknown` | `unknown` | `unknown` | `unknown` | Docker images [nf] | `unknown` | `unknown` | JS/Python, exec with resize [nf] | BYOC [nf-price] | `unknown` | $0.01667/vCPU-h [nf-price] | `unknown` | launcher applies [b364]; OSC `unknown` |
| Docker Sandboxes (`sbx`) | KVM, Ubuntu 24.04+; Debian via `.deb` [ri] | macOS 14+, Apple silicon [sbx-inst] | Windows 11 with WHP [sbx-inst] | 6.1–6.4 s, 45 s first pull [ri] | `unknown` | `unknown` | extra workspaces at host paths [ri] | host 127.0.0.1 unreachable [ri] | own engine per sandbox [ri] | Docker agent kits [ri] | MCP gateway, run token outside [ri] | `unknown` | `sbx` CLI, `exec -it` under herdr [ri] | proprietary `unknown` | 0.51.0 tested [ri] | Docker account [ri] | Docker sign-in; cloud option [sbx] | herdr launch watch passed with `sbx exec -it` [ri]; OSC `unknown` |
| gVisor (contrast, not a VM) | systrap needs no KVM [gv-plat] | no [gv] | `unknown` | "a few seconds" (Cloudflare) [gv-adopt] | `unknown` | `unknown` | gofer bind mounts, read-write [gv-fs] | Docker `-p` via `runsc` [gv-net] | yes with `--net-raw` [gv-dind] | OCI runtime [gv] | `--network=host` [gv-net] | volumes [gv-fs] | `runsc` as a Docker runtime [gv] | Apache-2.0 [gv] | release-20261130.0 [gv-rel] | self-hosted, none [gv] | local [gv] | launcher applies [b364]; OSC `unknown` |

## Spike record

Candidate: **microsandbox**, the top local pick that runs without root. The top pick, Kata, was not
spiked: it needs the Kata shim and a containerd/Docker runtime entry installed as root, and this run's
rules allow no sudo and no system install.

Host: cw-framework, Debian 13, kernel 6.12.118+deb13-amd64, AMD Ryzen 9 7940HS, 16 CPUs, 62 GB RAM.
Raw log: `assets-ai/BAKERS-436/spike/log.txt` (gitignored).

| Step | Command | Observation |
|---|---|---|
| Host probe | `uname -a; ls -l /dev/kvm; id; nproc; free -m` | `/dev/kvm` is `root:kvm 0660`; the run user is in group `kvm`; `/dev/vhost-vsock` and `/dev/vhost-net` exist. |
| KVM reachable | `python3 -I kvm-probe.py` (below) | `KVM_GET_API_VERSION 12`; `KVM_CREATE_VM` returned a VM fd; 16 vCPUs. |
| Nested virt | `cat /sys/module/kvm_*/parameters/nested` | `1`. |
| Host tools | `claude --version; ddev version; docker info` | Claude Code 2.1.335, DDEV v1.25.5; Docker has only `runc`, no Kata runtime. |
| Start one VM | — | `not_run`: needs a downloaded VMM, kernel or rootfs. The run's instructions exclude fetching or running external binaries, so a maintainer runs it. |
| Mount the worktree, write back | — | `not_run`: depends on the VM. |
| `claude --version` inside | — | `not_run`: depends on the VM. |
| `ddev start` inside | — | `not_run`: depends on the VM. |

`kvm-probe.py`, the whole probe:

```python
import fcntl, os
fd = os.open('/dev/kvm', os.O_RDWR)
print('KVM_GET_API_VERSION', fcntl.ioctl(fd, 0xAE00))   # 12
vm = fcntl.ioctl(fd, 0xAE01, 0)                          # KVM_CREATE_VM
print('KVM_CREATE_VM fd', vm)
print('KVM_CAP_NR_VCPUS', fcntl.ioctl(fd, 0xAE03, 9))   # KVM_CHECK_EXTENSION
os.close(vm); os.close(fd)
```

The host meets the prerequisites for every local KVM pick without sudo. The VM steps are drafted
as follow-up 2.

## Risks per pick

**Kata (pick 1)**
- No `--net=host`: the tool server must listen on the bridge (`toolServerHosts()`), which exposes it to
  that network ([kata-lim]).
- Root install of the Kata shim and containerd config on each host; Linux only; cloud hosts need nested
  virtualization ([kata-inst]).
- DDEV inside is unproven: privileged containers work ([kata-priv]), Docker-in-Kata is not documented.
- herdr sees the `docker` client, so the BAKERS-364 launcher is required ([b364]).
- Allowlist mode requires the agent's model API metadata, so only agents that declare it (Claude today)
  can run under Kata; Docker 22.06 or newer is needed for `--runtime io.containerd.kata.v2`
  ([kata-lim]).

**microsandbox (pick 2)**
- Beta (v0.8.4) and the repository moved organisation in 2026 ([msb-rel]); its API may change.
- Docker inside has a guide ([msb]), but DDEV inside is unproven; nested virtualization and the macOS
  version needed are undocumented.
- Whether `-v` handles nested mounts (`gitDir` over `<workspace>/.git`, read-only `readPaths` inside the
  read-write workspace) is `unknown`. There is no counterpart to `runtime-docker`'s allowlist proxy, so
  the model credential enters the VM unless microsandbox's secret placeholders cover it ([msb-sec]).
- The `host` network profile weakens the boundary; the vsock route needs a host relay we write.
- Most cells come from a docs mirror of the old repository ([msb-cli]); recheck before building.

**E2B (pick 3)**
- The tool server must be reachable from the internet: a public `addon-ports`/frp URL with the
  run token, or a provider-side gateway ([e2b-net]).
- The run clone, `forge_push` and the host's check of returned commits assume a local file system
  ([run isolation](run-isolation.md#run-clone-and-protected-paths)); a hosted return path is new.
- Code, model credential and run token leave the machine; EU only on request ([e2b-eu]).
- Session limits of 1 h (Hobby) and 24 h (Pro) ([e2b-price]); cost per run is unbounded without limits.
- PTY escape sequences are claimed but OSC passthrough is unverified ([e2b-pty]).

## Follow-up drafts

Not created; the maintainer decides which to file.

1. **Run `runtime-docker` runs inside Kata Containers.** Goal: a per-run guest kernel for Linux hosts
   through the existing Docker runtime. Scope: a `runtime` option passed as `docker run --runtime`,
   rejecting `network: 'host'` and requiring allowlist mode (agents with model API metadata, Docker 22.06+),
   bridge networking with `toolServerHosts()`, a `kata-runtime check` preflight, a live Claude run with
   herdr detection and DDEV attempted; Linux only.
2. **Spike microsandbox on Linux and macOS.** Goal: back pick 2 with measurements. Scope: on a
   maintainer machine, start one sandbox from the `runtime-docker` image, mount a run clone read-write
   and write back, `claude --version`, `ddev start`, call a stand-in tool server through the `host`
   profile and through `--vsock`, check OSC titles in a herdr pane; record times and memory.
3. **Build `runtime-microsandbox`.** Goal: a microVM runtime for Linux and macOS. Scope: after 2 passes;
   `wrap`/`cleanup`/preflight, image reuse, tool server route, herdr launcher; no Windows.
4. **Design a hosted runtime on E2B.** Goal: decide whether hosted runs are worth their cost. Scope: run
   clone in and checked commits back, tool server reachability and token exposure, secret injection,
   DDEV in a Docker template, PTY bridge into herdr, cost limits; compare with Vercel Sandbox; design
   only.

## Sources

Accessed 2026-12-03. Vendor claims (start times, prices) are as published on that date. The keys
below are the link targets of the table's reference links.

[b364]: https://app.bakers.build/bakers/ticket/bakers-364
[ri]: run-isolation.md#6-runtime-sbx-evaluation
[ri5]: run-isolation.md#5-alternatives
[fc-spec]: https://github.com/firecracker-microvm/firecracker/blob/main/SPECIFICATION.md
[fc-faq]: https://github.com/firecracker-microvm/firecracker/blob/main/FAQ.md
[fc-rel]: https://github.com/firecracker-microvm/firecracker/releases
[fc-start]: https://github.com/firecracker-microvm/firecracker/blob/main/docs/getting-started.md
[fc-vsock]: https://github.com/firecracker-microvm/firecracker/blob/main/docs/vsock.md
[fc-net]: https://github.com/firecracker-microvm/firecracker/blob/main/docs/network-setup.md
[fc-ctrd]: https://github.com/firecracker-microvm/firecracker-containerd
[flintlock]: https://github.com/liquidmetal-dev/flintlock
[ch]: https://github.com/cloud-hypervisor/cloud-hypervisor
[ch-rel]: https://github.com/cloud-hypervisor/cloud-hypervisor/releases
[ch-fs]: https://github.com/cloud-hypervisor/cloud-hypervisor/blob/main/docs/fs.md
[ch-vsock]: https://github.com/cloud-hypervisor/cloud-hypervisor/blob/main/docs/vsock.md
[ch-site]: https://www.cloudhypervisor.org/
[kata]: https://katacontainers.io/
[kata-virt]: https://github.com/kata-containers/kata-containers/blob/main/docs/design/virtualization.md
[kata-rel]: https://github.com/kata-containers/kata-containers/releases
[kata-priv]: https://github.com/kata-containers/kata-containers/blob/main/docs/how-to/privileged.md
[kata-lim]: https://github.com/kata-containers/kata-containers/blob/main/docs/Limitations.md
[kata-inst]: https://github.com/kata-containers/kata-containers/blob/main/docs/install/README.md
[krun]: https://github.com/containers/libkrun
[krun-rel]: https://github.com/containers/libkrun/releases
[krun-h]: https://github.com/containers/libkrun/blob/main/include/libkrun.h
[krunvm]: https://github.com/containers/krunvm
[krunkit]: https://github.com/containers/krunkit
[muvm]: https://github.com/AsahiLinux/muvm
[msb]: https://github.com/zerocore-ai/microsandbox
[msb-rel]: https://github.com/superradcompany/microsandbox/releases
[msb-cli]: https://cdn.jsdelivr.net/gh/zerocore-ai/microsandbox@main/docs/cli/sandbox-commands.mdx
[msb-vol]: https://cdn.jsdelivr.net/gh/zerocore-ai/microsandbox@main/docs/cli/volume-commands.mdx
[msb-sec]: https://cdn.jsdelivr.net/gh/zerocore-ai/microsandbox@main/docs/sandboxes/secrets.mdx
[qemu-mvm]: https://www.qemu.org/docs/master/system/i386/microvm.html
[qemu-net]: https://www.qemu.org/docs/master/system/devices/net.html
[qemu-intro]: https://www.qemu.org/docs/master/system/introduction.html
[qemu-lic]: https://www.qemu.org/docs/master/about/license.html
[qemu]: https://www.qemu.org/
[gv-plat]: https://gvisor.dev/docs/architecture_guide/platforms/
[gv-dind]: https://gvisor.dev/docs/tutorials/docker-in-gvisor/
[gv-net]: https://gvisor.dev/docs/user_guide/networking/
[gv-fs]: https://gvisor.dev/docs/user_guide/filesystem/
[gv]: https://github.com/google/gvisor
[gv-rel]: https://github.com/google/gvisor/releases
[gv-adopt]: https://github.com/google/gvisor/blob/master/ADOPTERS.md
[lima]: https://github.com/lima-vm/lima
[lima-rel]: https://github.com/lima-vm/lima/releases
[lima-inst]: https://lima-vm.io/docs/installation/
[lima-vz]: https://lima-vm.io/docs/config/vmtype/vz/
[lima-mnt]: https://lima-vm.io/docs/config/mount/
[lima-net]: https://lima-vm.io/docs/config/network/user/
[lima-port]: https://lima-vm.io/docs/config/port/
[lima-23]: https://cncf.io/blog/2026/11/08/lima-v2-3-native-on-windows-vmnet-on-linux-and-menu-tui
[tart]: https://tart.run/
[tart-qs]: https://tart.run/quick-start/
[tart-faq]: https://tart.run/faq/
[tart-ga]: https://github.com/cirruslabs/tart-guest-agent
[tart-lic]: https://github.com/cirruslabs/tart/blob/main/LICENSE
[tart-rel]: https://github.com/cirruslabs/tart/releases
[orb]: https://docs.orbstack.dev/
[orb-faq]: https://docs.orbstack.dev/faq
[orb-arch]: https://docs.orbstack.dev/architecture
[orb-mach]: https://docs.orbstack.dev/machines/
[orb-net]: https://docs.orbstack.dev/machines/network
[orb-rel]: https://docs.orbstack.dev/release-notes
[orb-price]: https://orbstack.dev/pricing
[apc]: https://github.com/apple/container
[apc-rel]: https://github.com/apple/container/releases
[apc-tech]: https://github.com/apple/container/blob/main/docs/technical-overview.md
[apc-net]: https://github.com/apple/container/blob/main/docs/networking.md
[apc-host]: https://github.com/apple/container/blob/main/docs/host-integration.md
[apc-vol]: https://github.com/apple/container/blob/main/docs/volumes.md
[apc-cmd]: https://github.com/apple/container/blob/main/docs/command-reference.md
[sbx]: https://docs.docker.com/ai/sandboxes/
[sbx-inst]: https://docs.docker.com/ai/sandboxes/install/
[e2b-infra]: https://github.com/e2b-dev/infra
[e2b-cli]: https://docs.e2b.dev/cli.md
[e2b-pers]: https://docs.e2b.dev/sandbox/persistence.md
[e2b-price]: https://e2b.dev/pricing
[e2b-up]: https://docs.e2b.dev/filesystem/upload.md
[e2b-git]: https://docs.e2b.dev/migration/git-deprecation.md
[e2b-url]: https://docs.e2b.dev/network/public-url.md
[e2b-docker]: https://docs.e2b.dev/template/examples/docker.md
[e2b-tpl]: https://docs.e2b.dev/template/quickstart.md
[e2b-net]: https://docs.e2b.dev/network/internet-access.md
[e2b-pty]: https://docs.e2b.dev/sandbox/pty.md
[e2b-eu]: https://docs.e2b.dev/faq/eu-region.md
[e2b-sec]: https://docs.e2b.dev/secrets.md
[fly-fc]: https://fly.io/learn/firecracker-vm/
[fly-inst]: https://docs.fly.io/flyctl/install
[fly-ov]: https://docs.fly.io/machines/overview
[fly-size]: https://docs.fly.io/machines/guides-examples/machine-sizing
[fly-api]: https://docs.fly.io/machines/api/machines-resource
[fly-oapi]: https://docs.fly.io/api/machines/openapi.json
[fly-dind]: https://community.fly.io/t/docker-in-docker/14216
[fly-docker]: https://docs.fly.io/blueprints/working-with-docker
[fly-price]: https://docs.fly.io/about/pricing
[fly-reg]: https://docs.fly.io/reference/regions
[modal]: https://modal.com/docs/guide/sandboxes
[modal-price]: https://modal.com/pricing
[modal-files]: https://modal.com/docs/guide/sandbox-files
[modal-net]: https://modal.com/docs/guide/sandbox-networking
[modal-snap]: https://modal.com/docs/guide/sandbox-snapshots
[modal-ref]: https://modal.com/docs/reference/modal.Sandbox
[modal-client]: https://github.com/modal-labs/modal-client
[modal-reg]: https://modal.com/docs/guide/region-selection
[day-iso]: https://www.daytona.io/docs/en/isolation
[day-sb]: https://www.daytona.io/docs/en/sandboxes
[day-lim]: https://www.daytona.io/docs/en/limits
[day-prev]: https://www.daytona.io/docs/en/preview
[day-snap]: https://www.daytona.io/docs/en/snapshots/
[day-net]: https://www.daytona.io/docs/en/network-limits
[day-pty]: https://www.daytona.io/docs/en/pty
[day-gh]: https://github.com/daytonaio/daytona
[day-price]: https://www.daytona.io/pricing
[vsb]: https://vercel.com/docs/vercel-sandbox
[vsb-price]: https://vercel.com/docs/vercel-sandbox/pricing
[vsb-sdk]: https://vercel.com/docs/sandbox/sdk-reference
[vsb-gh]: https://github.com/vercel/sandbox
[vsb-ga]: https://vercel.com/changelog/vercel-sandboxes-ga
[vsb-reg]: https://vercel.com/docs/sandbox/concepts/regions
[cf-sb]: https://developers.cloudflare.com/sandbox/
[cf-ct]: https://developers.cloudflare.com/containers/
[cf-lim]: https://developers.cloudflare.com/containers/platform-details/limits/
[cf-files]: https://developers.cloudflare.com/sandbox/files/
[cf-prev]: https://developers.cloudflare.com/sandbox/previews/
[cf-dind]: https://developers.cloudflare.com/changelog/post/2026-02-17-docker-in-docker/
[cf-sec]: https://developers.cloudflare.com/sandbox/concepts/security/
[cf-life]: https://developers.cloudflare.com/sandbox/concepts/lifetime/
[cf-cmd]: https://developers.cloudflare.com/sandbox/commands/
[cf-gh]: https://github.com/cloudflare/sandbox-sdk
[cf-ga]: https://developers.cloudflare.com/changelog/post/2026-04-13-containers-sandbox-ga/
[cf-price]: https://developers.cloudflare.com/containers/platform/pricing/
[nf]: https://northflank.com/docs/v1/application/sandboxes
[nf-blog]: https://northflank.com/blog/best-microvm-sandboxes-for-ai-coding-agents
[nf-price]: https://northflank.com/pricing
