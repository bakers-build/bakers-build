import { execFile } from 'node:child_process';
import { isIP } from 'node:net';
import type { HookListener } from '@bakers-build/conductor/contract';
import { homeBbDir, isValidMachineConnectionUrl } from '@bakers-build/core';
import { sshUserOf } from './policy.js';
import { checkVpn, joinedHost, joinVpn } from './vpn.js';

export interface TailscaleOptions {
  /** Account in the published Tailscale IPv4 address; without it none is published. The private network ignores it. */
  ssh_user?: string;
  ssh_port?: number;
  /** The runners' OAuth client secret; without it the machine asks to be admitted. */
  client_secret?: string;
  /** What `bakers tailscale sync` serves; the runner itself does not read it. */
  sync?: { api_key: string };
}

export function tailscaleHook(
  options: TailscaleOptions | undefined,
): HookListener {
  const port = options?.ssh_port ?? 22;
  if (
    (options?.ssh_user !== undefined &&
      (typeof options.ssh_user !== 'string' ||
        !options.ssh_user ||
        /[\s\p{Cc}:/?#@\\]/u.test(options.ssh_user))) ||
    !Number.isInteger(port) ||
    port < 1 ||
    port > 65535
  ) {
    throw new Error(
      'Tailscale requires a valid ssh_user and SSH port (1–65535)',
    );
  }
  return {
    id: 'tailscale',
    ...(options?.sync
      ? {
          daemon_started: async ({ resolveBases, log }) => {
            const { runSync } = await import('./command.js');
            await runSync(
              { resolveBases },
              options.sync,
              (line) => log(`tailscale sync: ${line}`),
              // The machine's own connection, never a project's.
              { cwd: homeBbDir() },
            );
          },
        }
      : {}),
    runner_started: (ctx) => joinVpn(ctx, options?.client_secret),
    runner_check: async (ctx) => [await checkVpn(ctx, options?.client_secret)],
    async before_conductor_start(machine, { vpn }) {
      if (machine.connection_url !== undefined) return;
      const joined = await joinedHost();
      if (joined !== undefined) {
        let user: string | undefined;
        try {
          user = sshUserOf((await vpn?.session())?.ssh_user);
        } catch {
          console.warn('tailscale: ssh_user_unknown');
        }
        // Unknown: the stored address stays, instead of a wrong one.
        if (user === undefined) return;
        // Tailscale SSH listens on 22 of the tailnet name.
        const url = `ssh://${user}@${joined}`;
        if (isValidMachineConnectionUrl(url)) machine.connection_url = url;
        return;
      }
      if (options?.ssh_user === undefined) return;
      const address = await new Promise<string | undefined>((resolve) => {
        execFile(
          'tailscale',
          ['ip', '-4'],
          { encoding: 'utf8', timeout: 3000, maxBuffer: 4096 },
          (error, stdout) => {
            if (error) {
              console.warn('tailscale: discovery_failed');
              resolve(undefined);
              return;
            }
            const ip = stdout.trim();
            if (isIP(ip) !== 4) {
              console.warn('tailscale: invalid_address');
              resolve(undefined);
              return;
            }
            resolve(ip);
          },
        );
      });
      if (address === undefined) return;
      const url = `ssh://${encodeURIComponent(options.ssh_user)}@${address}:${port}`;
      if (isValidMachineConnectionUrl(url)) machine.connection_url = url;
      else console.warn('tailscale: invalid_url');
    },
  };
}
