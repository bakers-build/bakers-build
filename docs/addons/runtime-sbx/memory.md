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
  floor((host RAM − 8 GiB) / `memory`), at least 1 (6 on a 60 GiB host with `8g`). Each sandbox
  holds a slot in `~/.cache/bakers/runtime-sbx/slots.json`, shared by every conductor of the user,
  from its first start until `sbx rm`; it stays running after its run, so its preview and login
  links work. A new sandbox at the limit stops (`sbx stop`) the least recently used one whose run
  has ended, and takes its slot; that sandbox's links answer again with its next run. With every
  sandbox busy the run is held for five minutes: `runtime-sbx: <n> of <n> sandboxes run on this host
  (maxSandboxes); held`. A warm-up that finds no room is skipped until the next cold create.
  Command and link tools on a stopped sandbox restart it outside the bound until its next run.
- **Rule of thumb:** `max_parallel` ≈ usable RAM / 8 GiB, usable RAM being the host's RAM minus
  what the host itself needs: about 6 tickets on a 60 GiB host with an 8 GiB reserve.

Measured on a 60 GiB host: one sandbox held 11.6 GiB page cache next to 2.4 GiB of processes;
a trim brought the cache to 1.0 GiB and the VM's host memory from 11.6 to 5.5 GiB.

A sandbox kept 4.5–5.4 GiB after a Drupal setup before trimming existed.
