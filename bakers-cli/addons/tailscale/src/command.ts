import { setTimeout as sleep } from 'node:timers/promises';
import {
  type BbCommandHost,
  type BbCommandPlugin,
  type BbConnectionLoadOptions,
  createBbConnectionClient,
  loadBbConfig,
  machineUiConfigPath,
  readConfigAddons,
} from '@bakers-build/core';
import type { TailscaleOptions } from './index.js';
import { syncNetworkOnce } from './network.js';
import { type Log, message, TIMEOUT_MS } from './sync.js';

const ADDON = '@bakers-build/addon-tailscale';

type Sync = NonNullable<TailscaleOptions['sync']>;

const tailscaleCommand: BbCommandPlugin = {
  kind: 'command',
  name: 'tailscale',
  describe: "a workspace's own Headscale",
  register(program, host) {
    program
      .command('tailscale')
      .description("Serve a workspace's own Headscale")
      .command('sync')
      .description(
        `Write access rules, admit machines and remove leavers' devices in the workspace's own Headscale, until stopped. Reads with.sync of ${ADDON} in the machine config; \`bakers daemon\` does the same in the background.`,
      )
      .option('--config <path>', 'connection config path')
      .option('--connection <id>', 'named connection')
      .action(async (options: { config?: string; connection?: string }) => {
        await runSync(host, await syncOptions(), (line) => console.log(line), {
          ...(options.config ? { explicit: options.config } : {}),
          ...(options.connection ? { connection: options.connection } : {}),
        });
      });
  },
};

/** Keeps the workspace's Headscale in step with bakers until the process ends; a failed cycle is logged and retried. */
export async function runSync(
  host: BbCommandHost,
  sync: Sync | undefined,
  log: Log,
  load: BbConnectionLoadOptions = {},
): Promise<never> {
  const { workspace, url, api_key } = checked(sync);
  const env = { VPN_API_URL: url.replace(/\/+$/, ''), VPN_API_KEY: api_key };
  const connection = await loadBbConfig(host, load);
  const issuer = `${connection.site.base_url.replace(/\/+$/, '')}/`;
  // A new client per cycle picks up a renewed sign-in.
  const read = async () => {
    const client = await createBbConnectionClient(connection, {
      signal: AbortSignal.timeout(TIMEOUT_MS),
    });
    const answer = (await client.post('bakers/vpn/sync', {
      data: { attributes: { workspace } },
    })) as { data?: { attributes?: unknown } } | undefined;
    return answer?.data?.attributes;
  };
  const handled = new Set<string>();
  for (;;) {
    await syncNetworkOnce(env, issuer, read, fetch, log, handled).catch(
      (error: unknown) => log(`sync failed: ${message(error)}`),
    );
    await sleep(15_000);
  }
}

/** `with.sync` of the addon's entry in the machine config. */
export async function syncOptions(
  path = machineUiConfigPath(),
): Promise<Sync | undefined> {
  const entry = (await readConfigAddons(path)).find(
    (addon) => typeof addon !== 'string' && addon.use === ADDON,
  ) as { with?: TailscaleOptions } | undefined;
  return entry?.with?.sync;
}

/** Throws naming what is missing: the options reach this unchecked. */
export function checked(sync: Sync | undefined): Sync {
  for (const key of ['workspace', 'url', 'api_key'] as const)
    if (typeof sync?.[key] !== 'string' || !sync[key])
      throw new Error(
        `with.sync.${key} of '${ADDON}' is not set in addons[] of ${machineUiConfigPath()}`,
      );
  return sync as Sync;
}

export default tailscaleCommand;
