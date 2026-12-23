import { mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { sandboxPrefix } from '@bakers-build/addon-runtime-vm';
import { beforeEach, expect, it } from 'vitest';
import { PORT_SLOTS } from '../src/backend.js';
import { msbPortHooks } from '../src/ports.js';

const worktreePath = '/work/bb-7';
const web = {
  worktreePath,
  key: 'web',
  service: 'https://127.0.0.1:443',
  signal: new AbortController().signal,
};
let cachePath: string;
let name: string;
let status: string;
/** The guest's socat relays: published guest port → target. */
let relays: Map<number, string>;
/** Container addresses nothing listens on any more. */
let gone: string[];
let calls: string[][];
let env: Record<string, string> | undefined;

const hooks = () =>
  msbPortHooks({
    cachePath,
    msbHome: '/srv/msb',
    async exec(_file, args, opts) {
      calls.push(args);
      env = opts?.env;
      if (args[0] === 'ls')
        return { stdout: JSON.stringify([{ name, status }]) };
      if (status !== 'Running') throw new Error('exec would start the VM');
      const script = args.at(-1) as string;
      const added = /TCP-LISTEN:(\d+)\S* TCP:(\S+)/.exec(script);
      if (args.includes('-d') && added)
        relays.set(Number(added[1]), added[2] as string);
      const probed = /OPEN:\/dev\/null TCP:([^,]+),/.exec(script);
      if (probed)
        return { stdout: gone.includes(probed[1] as string) ? 'gone' : '' };
      const ended = /pkill .*TCP-LISTEN:(\d+)/.exec(script);
      if (ended) relays.delete(Number(ended[1]));
      return {
        stdout: [...relays]
          .map(([p, t]) => `12 socat TCP-LISTEN:${p},fork,reuseaddr TCP:${t}`)
          .join('\n'),
      };
    },
  });

beforeEach(() => {
  cachePath = mkdtempSync(join(tmpdir(), 'bb-msb-ports-'));
  name = `${sandboxPrefix(cachePath)}bb-7`;
  writeFileSync(
    join(cachePath, `${name}.json`),
    JSON.stringify({ name, worktreePath }),
  );
  writeFileSync(
    join(cachePath, `${name}.ports`),
    JSON.stringify(
      Object.fromEntries(PORT_SLOTS.map((slot, i) => [slot, 41000 + i])),
    ),
  );
  status = 'Running';
  relays = new Map();
  gone = [];
  calls = [];
});

it('relays a published port to the service and the container origin, once each', async () => {
  const up = { ...web, direct: 'http://172.18.0.4:80' };
  const exposed = {
    service: 'https://127.0.0.1:41000',
    direct: 'http://127.0.0.1:41001',
  };
  expect(await hooks().expose_port?.(up)).toEqual(exposed);
  expect(await hooks().expose_port?.(up)).toEqual(exposed);
  expect([...relays.values()]).toEqual(['127.0.0.1:443', '172.18.0.4:80']);
  expect(env).toEqual({ MSB_HOME: '/srv/msb' });
});

it('ends the relays at unexpose, so their ports are free again', async () => {
  const up = await hooks().expose_port?.({
    ...web,
    direct: 'http://172.18.0.4:80',
  });
  await hooks().unexpose_port?.({ ...web, direct: up?.direct });
  expect(relays.size).toBe(0);
});

it('never starts a stopped VM', async () => {
  status = 'Stopped';
  await expect(hooks().expose_port?.(web)).rejects.toThrow(
    `sandbox ${name} is not running`,
  );
  await hooks().unexpose_port?.(web);
  expect(calls.every(([verb]) => verb === 'ls')).toBe(true);
});

it('says so when every published port is taken', async () => {
  for (const slot of PORT_SLOTS) relays.set(slot, `127.0.0.1:${slot - 40000}`);
  await expect(hooks().expose_port?.(web)).rejects.toThrow(
    `all ${PORT_SLOTS.length} preview ports of ${name} are in use`,
  );
});

it('reuses the ports of containers that moved, and only those', async () => {
  const [first, second, ...rest] = PORT_SLOTS as [number, number, ...number[]];
  relays.set(first, '127.0.0.1:443');
  relays.set(second, '172.18.0.4:80');
  for (const slot of rest) relays.set(slot, `172.18.0.9:${slot}`);
  gone = ['172.18.0.4:80'];
  expect(
    await hooks().expose_port?.({ ...web, direct: 'http://172.18.0.5:80' }),
  ).toEqual({
    service: 'https://127.0.0.1:41000',
    direct: 'http://127.0.0.1:41001',
  });
  expect(relays.get(second)).toBe('172.18.0.5:80');
  expect(relays.size).toBe(PORT_SLOTS.length);
});

it('leaves another worktree and any target but a loopback http(s) port alone', async () => {
  for (const over of [
    { worktreePath: '/work/other' },
    { service: 'https://10.0.0.5:443' },
    { service: 'tcp://127.0.0.1:443' },
  ])
    expect(await hooks().expose_port?.({ ...web, ...over })).toBeUndefined();
  expect(calls).toEqual([]);
});
