// BB-681 Task 3 — frp as a `PortsTransport`, wired to real Node I/O. The
// factory reads and strictly validates the operator's frpc config BEFORE
// returning a transport (spec: reject before any mutation), then hands
// `reconcileFrp` real fs/fetch/clock/delay seams.

import { join } from 'node:path';
import type { PortsTransport } from '@bakers-build/addon-ports/transport';
import {
  type FrpSettings,
  validateClientConfig,
  validateSettings,
} from './frp.js';
import { nodeFrpDeps, validateData } from './node-deps.js';
import {
  derivePreviewPassword,
  type FrpDeps,
  type FrpReconcileConfig,
  reconcileFrp,
} from './reconcile.js';
import { loadPreviewSalt } from './salt.js';

export type { FrpSettings } from './frp.js';
export { FrpConfigError, FrpUnverifiedHttpsError, toFrpProxy } from './frp.js';
export type { FrpDeps, FrpReconcileConfig } from './reconcile.js';
export { reconcileFrp } from './reconcile.js';

export default async function createTransport(
  settings: unknown,
  context: { readonly home: string },
): Promise<PortsTransport> {
  const cfg: FrpSettings = validateSettings(settings);
  const routesPath = join(context.home, 'frp', 'routes.json');

  let rawConfig: unknown;
  try {
    rawConfig = JSON.parse(await nodeFrpDeps.readFile(cfg.clientConfigPath));
  } catch {
    // BB-681 review M5: a fixed message, never the raw fs/JSON.parse
    // error — that error can embed filesystem details (permissions, other
    // paths probed) this client has no business repeating into CLI/inbox
    // output. The configured path alone is enough for the operator to fix.
    throw new Error(
      `frp transport cannot read or parse client_config_path '${cfg.clientConfigPath}' as JSON`,
    );
  }
  const clientIdentity = validateClientConfig(rawConfig, routesPath);

  const reconcileCfg: FrpReconcileConfig = {
    routesPath,
    identity: `${cfg.clientConfigPath}/${clientIdentity.server}/${clientIdentity.user}/${cfg.zone}`,
    adminBase: `http://127.0.0.1:${cfg.adminPort}`,
    adminUser: cfg.adminUser,
    adminPassword: cfg.adminPassword,
    publicKeys: cfg.publicKeys,
    gate: cfg.gate,
  };

  // Loaded on first use, so building a transport (validation) writes nothing.
  const saltPath = join(context.home, 'frp', 'preview-salt');
  let salt: Promise<Buffer> | undefined;
  const deps: FrpDeps = {
    ...nodeFrpDeps,
    previewSecret: async (ticket, key) => {
      salt ??= loadPreviewSalt(saltPath).catch((err: unknown) => {
        salt = undefined;
        throw err;
      });
      return derivePreviewPassword(await salt, ticket, key);
    },
  };

  return {
    id: 'frp',
    identity: reconcileCfg.identity,
    zone: cfg.zone,
    validateData,
    reconcile: (records, { checkpoint }) =>
      reconcileFrp(records, reconcileCfg, deps, { checkpoint }),
  };
}
