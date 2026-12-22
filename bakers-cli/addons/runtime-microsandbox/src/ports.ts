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
      ([, slot, address]) => ({ slot: Number(slot), address }),
    );
  };
  const slotOf = async (name: string, target: string) =>
    (await relays(name)).find((r) => r.address === addressOf(target))?.slot;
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
      const used = (await relays(name)).map((r) => r.slot);
      const slot = PORT_SLOTS.find((s) => !used.includes(s));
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
      // Bracketed, so the pattern does not match this shell itself.
      if (slot !== undefined)
        await inVm(name, `pkill -f '[s]ocat TCP-LISTEN:${slot},'`);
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
