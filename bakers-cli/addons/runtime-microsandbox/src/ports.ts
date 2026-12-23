// msb adds no port to a running VM. The VM is created with a fixed set of published guest ports,
// and a socat inside connects one of them to the service. The guest's process list is the record,
// so a stop ends every relay by itself.

import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { vmPortHooks } from '@bakers-build/addon-runtime-vm';
import type { HookListener } from '@bakers-build/conductor/contract';
import { type MicrosandboxDeps, msbList, PORT_SLOTS } from './backend.js';

export function msbPortHooks({
  exec,
  cachePath,
  msbHome,
}: Pick<MicrosandboxDeps, 'exec' | 'cachePath' | 'msbHome'>): HookListener {
  const msb = (args: string[]) =>
    exec('msb', args, { env: { MSB_HOME: msbHome } });
  const list = msbList(msb);
  const inVm = (name: string, script: string, flag = '--no-stdin') =>
    msb(['exec', flag, name, '--', 'sh', '-c', script]);
  const addressOf = (target: string) =>
    target.includes(':') ? target : `127.0.0.1:${target}`;
  const hostPorts = (name: string): Record<string, number> =>
    JSON.parse(readFileSync(join(cachePath, `${name}.ports`), 'utf8'));
  /** Guest port → address of every relay; `msb exec` would start a stopped VM, which has none. */
  const relays = async (name: string) => {
    if (!(await list()).some((vm) => vm.name === name && vm.running)) return [];
    const { stdout } = await inVm(name, 'pgrep -ax socat || true');
    return [...stdout.matchAll(/TCP-LISTEN:(\d+)\S* TCP:(\S+)/g)].map(
      ([, slot, address = '']) => ({ slot: Number(slot), address }),
    );
  };
  const slotOf = async (name: string, target: string) =>
    (await relays(name)).find((r) => r.address === addressOf(target))?.slot;
  const end = (name: string, slot: number) =>
    // Bracketed, so the pattern does not match this shell itself.
    inVm(name, `pkill -f '[s]ocat TCP-LISTEN:${slot},'`);
  /** Ends one relay to a container address that no longer answers, as a DDEV restart moves it; its slot. */
  const freeStale = async (
    name: string,
    open: Awaited<ReturnType<typeof relays>>,
  ) => {
    for (const { slot, address } of open) {
      if (address.startsWith('127.0.0.1:')) continue;
      const { stdout } = await inVm(
        name,
        `socat -u OPEN:/dev/null TCP:${address},connect-timeout=1 2>/dev/null || echo gone`,
      );
      if (stdout.trim() !== 'gone') continue;
      await end(name, slot);
      return slot;
    }
    return undefined;
  };
  return vmPortHooks({
    id: 'runtime-microsandbox',
    cli: 'msb',
    cachePath,
    list,
    async hostPort(name, target) {
      const slot = await slotOf(name, target);
      return slot === undefined ? undefined : hostPorts(name)[slot];
    },
    async publish(name, target) {
      const open = await relays(name);
      const slot =
        PORT_SLOTS.find((s) => !open.some((r) => r.slot === s)) ??
        (await freeStale(name, open));
      if (slot === undefined)
        throw new Error(
          `all ${PORT_SLOTS.length} preview ports of ${name} are in use`,
        );
      await inVm(
        name,
        `exec socat TCP-LISTEN:${slot},fork,reuseaddr TCP:${addressOf(target)}`,
        '-d',
      );
      // The relay is a process of its own; the caller looks for it next.
      await inVm(
        name,
        `timeout 5 sh -c 'until ss -Hltn sport = :${slot} | grep -q .; do sleep .05; done'`,
      );
    },
    async unpublish(name, target) {
      const slot = await slotOf(name, target);
      if (slot !== undefined) await end(name, slot);
    },
    async targetOf(name, host) {
      const slot = Object.entries(hostPorts(name)).find(
        ([, port]) => port === host,
      )?.[0];
      return (await relays(name)).find((r) => String(r.slot) === slot)?.address;
    },
    // The relay runs beside the containers, so it dials theirs directly.
    direct: async (_name, { host, port }) => `${host}:${port}`,
  });
}
