// Background work of addons: the daemon calls `daemon_started` of every addon in
// the machine config and knows none of them by name.

import { dirname } from 'node:path';
import { pathToFileURL } from 'node:url';
import type { HookListener } from '@bakers-build/conductor/contract';
import {
  discoverScoped,
  hideEnvValues,
  machineUiConfigPath,
  readConfigAddons,
  scopeAddons,
} from '@bakers-build/core';

/** Resolves once every addon was called; a failing one is logged and stops neither the others nor the daemon. */
export async function startAddons(
  resolveBases: string[],
  print: (line: string) => void,
  path = machineUiConfigPath(),
): Promise<void> {
  const log = (line: string) => print(hideEnvValues(line));
  const bases = [pathToFileURL(`${dirname(path)}/`).href, ...resolveBases];
  for (const entry of await readConfigAddons(path)) {
    const name = typeof entry === 'string' ? entry : entry.use;
    const failed = (err: unknown) =>
      log(
        `bakers daemon: ${name} failed: ${err instanceof Error ? err.message : String(err)}`,
      );
    try {
      const { addons } = await scopeAddons([
        { scope: 'machine', path, entries: [entry], bases },
      ]);
      const { hooks } = await discoverScoped(addons, 'conductor', {
        only: ['hooks'],
      });
      for (const listener of hooks as HookListener[])
        if (listener.daemon_started)
          // Not awaited: the work may last as long as the daemon.
          void Promise.resolve(
            listener.daemon_started({ resolveBases, log }),
          ).catch(failed);
    } catch (err) {
      failed(err);
    }
  }
}
