# sbx memory

Under the [sbx runtime](/addons/runtime-sbx) each sandbox is a VM with its own page cache. The guest kernel fills free RAM with it (Docker
images, composer and npm caches, builds), and the host cannot take that memory back on its own.
Without a limit, sbx gives a sandbox half the host's RAM (up to 32 GiB) and every CPU; a few busy
sandboxes then push the host into swap and OOM kills.

- **Limit:** each new sandbox gets `memory: '8g'` and `cpus: 4` unless the options set other
  values. A Drupal setup with Storybook completes in 4 GiB.
- **Trimming:** after each run and after each `provision_up` the runner runs
  `sync; echo 3 > /proc/sys/vm/drop_caches` as root (`sudo -n`) in the ticket's sandbox; sbx then
  returns the freed pages to the host within about a minute. A failed trim only logs a warning (at
  run end) or prints `runtime-sbx: page cache trim failed in <name>` to `provision_up`'s output; its
  exit code stays. `trimPageCache: false` turns both off.
- **Existing sandboxes** keep the limits they were created with; `sbx rm <name>` applies new ones on
  the ticket's next run. The runner does not hold them.
- **Rule of thumb:** `max_parallel` ≈ usable RAM / 8 GiB, usable RAM being the host's RAM minus
  what the host itself needs: about 6 tickets on a 60 GiB host with an 8 GiB reserve.

Measured on a 60 GiB host: one sandbox held 11.6 GiB page cache next to 2.4 GiB of processes;
a trim brought the cache to 1.0 GiB and the VM's host memory from 11.6 to 5.5 GiB.

A sandbox kept 4.5–5.4 GiB after a Drupal setup before trimming existed.
