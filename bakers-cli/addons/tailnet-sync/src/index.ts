import { setTimeout as sleep } from 'node:timers/promises';
import {
  type BbCommandPlugin,
  createBbConnectionClient,
  loadBbConfig,
} from '@bakers-build/core';
import { syncNetworkOnce } from './network.js';
import { message, TIMEOUT_MS } from './sync.js';

const vpnSyncCommand: BbCommandPlugin = {
  kind: 'command',
  name: 'vpn-sync',
  describe: "keep a workspace's own Headscale in step with bakers.build",
  register(program, host) {
    program
      .command('vpn-sync <workspace>')
      .description(
        "Write access rules, admit machines and remove leavers' devices in the workspace's own Headscale, until stopped. Needs VPN_API_URL and VPN_API_KEY in the environment.",
      )
      .option('--config <path>', 'connection config path')
      .option('--connection <id>', 'named connection')
      .action(
        async (
          workspace: string,
          options: { config?: string; connection?: string },
        ) => {
          const env = {
            VPN_API_URL: variable('VPN_API_URL').replace(/\/+$/, ''),
            VPN_API_KEY: variable('VPN_API_KEY'),
          };
          const connection = await loadBbConfig(host, {
            ...(options.config ? { explicit: options.config } : {}),
            ...(options.connection ? { connection: options.connection } : {}),
          });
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
          const log = (line: string) => console.log(line);
          const handled = new Set<string>();
          for (;;) {
            await syncNetworkOnce(env, issuer, read, fetch, log, handled).catch(
              (error: unknown) => log(`sync failed: ${message(error)}`),
            );
            await sleep(15_000);
          }
        },
      );
  },
};

function variable(name: string): string {
  const value = process.env[name];
  if (!value) throw new Error(`vpn-sync: set ${name} in the environment`);
  return value;
}

export default vpnSyncCommand;
