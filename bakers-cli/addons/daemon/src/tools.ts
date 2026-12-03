// The daemon tools, served by this machine's conductors; `bakers daemon`
// calls the same functions.

import type { ToolHandler } from '@bakers-build/conductor/contract';
import { nodeDaemonDeps } from './deps-node.js';
import { type DaemonDeps, install, status, uninstall } from './install.js';

export function daemonTools(
  deps: () => DaemonDeps,
): Record<string, ToolHandler> {
  const json = async (run: (d: DaemonDeps) => Promise<unknown>) => ({
    text: JSON.stringify(await run(deps())),
  });
  return {
    daemon_install: () => json(install),
    daemon_uninstall: () => json(uninstall),
    daemon_status: () => json((d) => status(d)),
  };
}

export function toolsFor(_options?: unknown): Record<string, ToolHandler> {
  return daemonTools(() => nodeDaemonDeps());
}
