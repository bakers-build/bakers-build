# sbx memory

Under the [sbx runtime](/addons/runtime-sbx) each sandbox is a VM with its own page cache. The guest kernel fills free RAM with it (Docker
images, composer and npm caches, builds), and the host cannot take that memory back on its own.
Without a limit, sbx gives a sandbox half the host's RAM (up to 32 GiB) and every CPU; a few busy
sandboxes then push the host into swap and OOM kills.

- **Limit:** each new sandbox gets `memory: '8g'` and `cpus: 4` unless the options set other
  values.
- **Trimming:** after each run and after each `provision_up` the runner runs
  `sync; echo 3 > /proc/sys/vm/drop_caches` as root (`sudo -n`) in the ticket's sandbox; sbx then
  returns the freed pages to the host within about a minute. A failed trim only logs a warning (at
  run end) or prints `runtime-sbx: page cache trim failed in <name>` to `provision_up`'s output; its
  exit code stays. `trimPageCache: false` turns both off.
- **Existing sandboxes** keep the limits they were created with; `sbx rm <name>` applies new ones on
  the ticket's next run. The runner does not hold them.
- **Bound:** at most `maxSandboxes` sandboxes run at once on the host, warm-ups included; default
  floor((host RAM − 8 GiB) / `memory`), at least 1 (6 on a 60 GiB host with `8g`). Every running
  `bb-…` sandbox counts, those of other runners and of older versions too. A sandbox stays running
  after its run, so its preview and login links work. A run, warm-up or command tool that would
  start one beyond the limit first stops (`sbx stop`) the least recently used idle ones. A stopped
  sandbox's login links start it again when opened; its tunnel links end and need its site started
  (`provision_up`) and `ports_up` again. A sandbox is busy, and never stopped, while its
  runner holds a run in it, an `sbx exec` process works in it or still boots it, or a command was let into it less
  than ten seconds ago, so an agent that outlives its runner keeps its sandbox. With too few idle, a run is held for five minutes:
  `runtime-sbx: <n> of <n> sandboxes run on this host (maxSandboxes); held`; a command or link fails
  with the same count, and a warm-up is skipped until the next cold create. Nothing else starts a
  stopped sandbox: `bakers runner check` runs nothing in one, the trim after a run reaches only running ones, and
  the ports tools refuse a stopped one until its site is started again; their recheck of every tunnel
  on the machine drops its tunnels and leaves other sandboxes alone. When `sbx ls` fails, the recheck
  keeps the tunnels. The runners of a user
  share the record of last use in `~/.cache/bakers/runtime-sbx/slots.json`.
- **Rule of thumb:** `max_parallel` ≈ usable RAM / 8 GiB, usable RAM being the host's RAM minus
  what the host itself needs: about 6 tickets on a 60 GiB host with an 8 GiB reserve.

Measured on a 60 GiB host: one sandbox held 11.6 GiB page cache next to 2.4 GiB of processes;
a trim brought the cache to 1.0 GiB and the VM's host memory from 11.6 to 5.5 GiB.

A sandbox kept 4.5–5.4 GiB after a Drupal setup before trimming existed.
