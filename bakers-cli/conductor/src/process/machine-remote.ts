import {
  type BbCommandHost,
  homeBbDir,
  loadBbConnectionBootstrap,
} from '@bakers-build/core';
import { authStatus } from 'dropsh';
import { DEFAULT_SERVER_ADDON } from '../cli/config-templates.js';
import { resolveSlot } from '../config.js';
import type { RemotePlugin } from '../plugins/plugins.js';
import type { BbRemote } from '../plugins/remote.js';
import type { ConductorFileConfig } from '../types.js';

/**
 * The remote of this machine's own connection, with no project: what the
 * daemon lists conductors through. Rejects with a fix hint when the
 * connection or its login is missing, like `ensureAuthenticated`.
 */
export async function machineRemote(
  host: BbCommandHost = { resolveBases: [import.meta.url] },
): Promise<BbRemote> {
  // Resolved from the home dir, so a project's connection never applies.
  const connection = await loadBbConnectionBootstrap(host, {
    cwd: homeBbDir(),
  });
  const { base_url } = connection.site;
  const st = await authStatus({
    baseUrl: base_url,
    plugins: connection.plugins,
  });
  if (!st.loggedIn)
    throw new Error(
      `not logged in against ${base_url} — run 'bakers auth login'`,
    );
  const plugin = await resolveSlot<RemotePlugin>(
    connection.server ?? { use: DEFAULT_SERVER_ADDON },
    'server',
    connection.config_path,
  );
  // A remote reads only the connection half of the config; no project is selected.
  // shortcut: one site per daemon, take a site list when a machine serves several sites
  return plugin.createRemote({
    site: connection.site,
    plugins: connection.plugins,
  } as ConductorFileConfig);
}
