# microsandbox or sbx for ticket VMs

- **Status:** Proposed 2026-12-22; accepted when the change that adds this page is merged.
- **Scope:** which runtime a machine should use to run a ticket's agent, worktree and DDEV in one VM.
- **Where measured:** cw-framework (Debian 13, KVM, Ryzen 9 7940HS with 16 threads, 60 GiB RAM), msb 0.8.7,
  sbx 0.51.0, DDEV v1.25.6, 2026-12-22, beside other work on the machine.

## Decision

**microsandbox complements sbx and is the first choice on Linux with KVM.** It is faster, needs less
memory and no Docker account. sbx stays for machines that already use it. Both run on the
[same base addon](isolated-vm-base-addon.md), so keeping sbx costs one backend. What a machine without
microsandbox uses is decided in [microsandbox is the default sandbox](default-sandbox.md).

## Measured

The `recipe-test` site of this repository: a new ticket VM from the warm template, 8 GiB and 4 CPUs,
until the site is installed. Seconds, median and range.

| | microsandbox (6 runs) | sbx (3 runs) |
|---|---|---|
| VM ready for the agent | 7 (6–15) | 95 (77–96) |
| `provision_up` | 132 (121–167) | 304 (249–324) |
| **Total** | **141 (129–183)** | **412 (342–436)** |
| Stopped VM, until DDEV is up again | 19 (17–36) | 19 (18–20) |
| `composer install` | 8 (7–18) | 10 (8–13) |
| `git status` | 1.6 (0.8–2.5) | 2.0 (1.2–2.2) |
| Building the template, once | 860 | 823 |
| Highest memory of one VM on the host | 3.2 GiB | 8.6 GiB |
| Three sites at once | 242, 249 and 261 | not run |

Three of the microsandbox runs came before the sbx runs and three after, so a slower network in between
does not explain the gap.

### The same ticket under both

One ticket text at the same revision (`63aec7fb7`), later the same day: set the site up, then Claude reads
four accounts' roles with `drush`, documents them, checks the login page and runs PHPCS. One run each,
microsandbox with the image the addon builds by default, both from a warm template.

| | microsandbox | sbx |
|---|---|---|
| VM ready for the agent | 7 s | 91 s |
| `provision_up` | 142 s | 255 s |
| **Site ready** | **152 s** | **357 s** |
| The agent's run after that | 35 s | 40 s |
| Disk the ticket's VM adds | 1.7 GiB | 13.3 GiB |
| Host memory used at the peak | 3.1 GiB | 8.8 GiB |
| Two sites at once: each ready after | 201 and 206 s | 441 and 495 s |
| Two sites at once: disk, peak memory | 3.5 GiB, 6.4 GiB | 26.2 GiB, 17.4 GiB |

Memory is the drop in the host's available memory, so other work on the machine blurs it.

**Setup on a new machine:** microsandbox needs the `msb` binary, KVM access and a root-created `MSB_HOME`;
Docker on the host builds the image. sbx needs its package, KVM access, and a Docker account with
`sbx login`. A DDEV project needs the `ddev` [kit](../addons/build/kits.md) on both; only sbx also needs
`node`.

**Likely reasons:** a microsandbox snapshot holds the unpacked images and the build cache. sbx loads
its images from a 2 GB archive into every new sandbox, and its build cache was empty there, so the project's
images are built again. This was seen in one sandbox and not isolated in a test.

## Checked with real VMs

- A runner with microsandbox claimed a ticket, Claude worked in the VM and changed the ticket's state,
  and the next run started in the same VM. After `msb stop` and a state change the runner started the VM
  again; the site's database was still there. The agent then called `provision_up` itself, and its commit
  reached the host.
- The site's preview link answered on the host.
- The site's snapshot held none of the credentials used to build it.
- An sbx sandbox made by release 0.30.0 kept working with the shared base: same sandbox, commit and
  Docker volume, also after a stop.

## Limits of the comparison

- The ticket counts once per runtime, through a test harness and not a runner. microsandbox ran it twice: the
  first run, with the site ready after 162.5 s, was dropped because its branch already held sbx's commit.
- In the counted run the microsandbox agent made its change but no commit, because the VM had no Git author.
  The runtime now passes the host's Git name and email into each run. sbx commits had an author
  `agent@….docker.internal`: Git most likely derives it from the full host name of an sbx VM.
- The template build times are from the first pair. A second pair took 1389 s (microsandbox) and 1099 s (sbx).
- In the first sbx runs the login page's check returned 403, in the later ones 200. sbx sets `HTTP_PROXY` in
  its VM without `*.ddev.site` in `NO_PROXY`, and its proxy answers 403 ("Approval required") for that
  host. The site itself answered: a request past the proxy gets 200.
- The first table's sbx memory comes from a run with two sandboxes. It counts the guest's file cache, and the image
  archive lay in the host's memory (`/tmp`).
- sbx was slower than on 2026-12-07, when the `recipe-test` step took 124–137 s. The cause is unknown.
- Not measured: cold starts, three sbx sandboxes at once, macOS.
- The runner check used a small test project, not this repository's site, and without the `ddev` tool.

## Consequences

- msb is beta, so the addon accepts exactly one version and each update needs a check.
- msb does not report refused hosts; sbx does. A missing host shows only as a failed download.
- Every ticket still installs its site. Reusing the installed site from the template is the largest
  saving left for both runtimes.
