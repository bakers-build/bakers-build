import { join } from 'node:path';
import { setTimeout as sleep } from 'node:timers/promises';
import {
  type BbCommandHost,
  type BbCommandPlugin,
  type BbConnectionLoadOptions,
  createBbConnectionClient,
  homeBbDir,
  loadBbConfig,
  machineUiConfigPath,
  readConfigAddons,
} from '@bakers-build/core';
import type { TailscaleOptions } from './index.js';
import { Stop, syncNetworkOnce } from './network.js';
import { type Log, message, TIMEOUT_MS } from './sync.js';
import { runUp } from './up.js';

const ADDON = '@bakers-build/addon-tailscale';

type Sync = NonNullable<TailscaleOptions['sync']>;

const tailscaleCommand: BbCommandPlugin = {
  kind: 'command',
  name: 'tailscale',
  describe: "the workspace's private network",
  register(program, host) {
    const tailscale = program
      .command('tailscale')
      .description(
        "Join the workspace's private network, or serve its Headscale",
      );
    tailscale
      .command('up')
      .description(
        "Join this computer to the workspace's private network: runs `tailscale up` with the address from the workspace and opens the sign-in in the browser. Needs the tailscale client, no key.",
      )
      .option(
        '--workspace <name|uuid>',
        'workspace whose network to join (default: workspace_id of the connection, else the only one with a network)',
      )
      .option('--config <path>', 'connection config path')
      .option('--connection <id>', 'named connection')
      .action(
        async (options: {
          workspace?: string;
          config?: string;
          connection?: string;
        }) => {
          await runUp(host, (line) => console.log(line), options);
        },
      );
    tailscale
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

/** Keeps the Headscale of the account's workspace in step with bakers until the process ends; a failed cycle is logged and retried. */
export async function runSync(
  host: BbCommandHost,
  sync: Sync | undefined,
  log: Log,
  load: BbConnectionLoadOptions = {},
): Promise<never> {
  const key = apiKey(sync);
  const connection = await loadBbConfig(host, load);
  const issuer = `${connection.site.base_url.replace(/\/+$/, '')}/`;
  // A new client per cycle picks up a renewed sign-in.
  const read = async (workspace?: string) => {
    const client = await createBbConnectionClient(connection, {
      signal: AbortSignal.timeout(TIMEOUT_MS),
    });
    const answer = (await client
      .post('bakers/vpn/sync', {
        data: { attributes: workspace ? { workspace } : {} },
      })
      .catch((error: unknown) => {
        const { status, body } = error as {
          status?: number;
          body?: { errors?: { detail?: string }[] };
        };
        if (status !== 409) throw error;
        throw new Stop(body?.errors?.[0]?.detail ?? message(error));
      })) as { data?: { id?: string; attributes?: object } } | undefined;
    return { ...answer?.data?.attributes, workspace: answer?.data?.id };
  };
  const file = join(homeBbDir(), 'vpn-sync.json');
  const handled = new Set<string>();
  for (;;) {
    try {
      await syncNetworkOnce(key, issuer, file, read, fetch, log, handled);
    } catch (error) {
      if (error instanceof Stop) throw error;
      log(`sync failed: ${message(error)}`);
    }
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

/** Throws when it is missing: the options reach this unchecked. */
export function apiKey(sync: Sync | undefined): string {
  if (typeof sync?.api_key !== 'string' || !sync.api_key)
    throw new Error(
      `with.sync.api_key of '${ADDON}' is not set in addons[] of ${machineUiConfigPath()}`,
    );
  return sync.api_key;
}

export default tailscaleCommand;
