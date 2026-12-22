# microsandbox or sbx for ticket VMs

- **Status:** Proposed 2026-12-22; accepted when the change that adds this page is merged.
- **Scope:** which runtime a machine should use to run a ticket's agent, worktree and DDEV in one VM.
- **Where measured:** cw-framework (Debian 13, KVM, Ryzen 9 7940HS with 16 threads, 60 GiB RAM), msb 0.8.7,
  sbx 0.51.0, DDEV v1.25.6, 2026-12-22, beside other work on the machine.

## Decision

**microsandbox complements sbx and is the first choice on Linux with KVM.** It is faster, needs less
memory and no Docker account. sbx stays supported for machines microsandbox does not cover. Both run
on the [same base addon](isolated-vm-base-addon.md), so keeping sbx costs one backend.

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
| Two sites at once | 212 and 219 | stopped: less than 10 GB left on the host |
| Three sites at once | 242, 249 and 261 | not run |

Three of the microsandbox runs came before the sbx runs and three after, so a slower network in between
does not explain the gap.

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

- The site's login page answered 403 in all three sbx runs and 200 in every microsandbox run. The cause
  is unknown, so the sbx times are for a site whose login page was not reachable from inside its VM.
- Compared was the site setup, not one ticket run under both runtimes.
- sbx memory comes from the run with two sandboxes. It counts the guest's file cache, and the image
  archive lay in the host's memory (`/tmp`).
- sbx was slower than on 2026-12-07, when the `recipe-test` step took 124–137 s. The cause is unknown.
- Not measured: cold starts, disk per sbx sandbox, two or three sbx sandboxes to the end, macOS.
- The runner check used a small test project, not this repository's site, and without the `ddev` tool.

## Consequences

- msb is beta, so the addon accepts exactly one version and each update needs a check.
- msb does not report refused hosts; sbx does. A missing host shows only as a failed download.
- Every ticket still installs its site. Reusing the installed site from the template is the largest
  saving left for both runtimes.
