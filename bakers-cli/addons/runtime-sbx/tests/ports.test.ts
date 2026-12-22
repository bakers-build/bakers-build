import { mkdirSync, mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { ensureSlot } from '@bakers-build/addon-runtime-vm';
import { beforeEach, describe, expect, it } from 'vitest';
import { type SbxDeps, sandboxPrefix } from '../src/backend.js';
import { hostPortIn, sbxPortHooks, vmPortOf } from '../src/ports.js';

let cachePath: string;
let calls: string[][];
/** sandbox port → host port, as the fake sbx publishes them. */
let published: Map<number, number>;
/** What `docker inspect` prints inside the sandbox; `undefined` fails the command. */
let inspect: string | undefined;
let status: string;
const worktree = '/work/bb-7';
const signal = new AbortController().signal;

// `sbx ports <name> [--json]` as sbx v0.51.0 prints it (recorded on cw-framework).
const exec: SbxDeps['exec'] = async (file, args) => {
  calls.push([file, ...args]);
  const [verb, , flag, spec] = args;
  if (verb === 'exec' && args.at(-1)?.startsWith('docker inspect')) {
    if (inspect === undefined) throw new Error('docker: no containers');
    return { stdout: inspect };
  }
  if (verb === 'ls')
    return { stdout: JSON.stringify([{ name: name(), status }]) };
  if (verb !== 'ports') return { stdout: '' };
  const port = Number(spec?.split('/')[0]);
  if (flag === '--publish') {
    const host = 32797 + published.size;
    published.set(port, host);
    return { stdout: `Published 127.0.0.1:${host} -> ${port}/tcp4\n` };
  }
  if (flag === '--unpublish') {
    published.delete(port);
    return {
      stdout: `Unpublish requested for all host ports -> ${port}/tcp4\n`,
    };
  }
  const rows = [...published].map(([inside, host]) => ({
    host_ip: '127.0.0.1',
    host_port: host,
    sandbox_port: inside,
    protocol: 'tcp4',
  }));
  if (flag === '--json') return { stdout: JSON.stringify(rows, null, 2) };
  return {
    stdout: rows.length
      ? `HOST IP     HOST PORT   SANDBOX PORT   PROTOCOL\n${rows.map((r) => `127.0.0.1   ${r.host_port}       ${r.sandbox_port}           tcp4`).join('\n')}\n`
      : 'No published ports\n',
  };
};

beforeEach(() => {
  cachePath = mkdtempSync(join(tmpdir(), 'bb-sbx-ports-'));
  mkdirSync(cachePath, { recursive: true });
  const name = `${sandboxPrefix(cachePath)}bb-7`;
  writeFileSync(
    join(cachePath, `${name}.json`),
    JSON.stringify({ name, worktreePath: worktree }),
  );
  calls = [];
  published = new Map();
  inspect = undefined;
  status = 'running';
});

/** `docker inspect` of DDEV's web container at 172.18.0.4, its :80 bound on `hostIp`:`vmPort` in the VM. */
const webContainer = (vmPort: number, hostIp = '0.0.0.0') =>
  JSON.stringify([
    {
      Name: '/ddev-site-db',
      NetworkSettings: {
        Networks: { ddev_default: { IPAddress: '172.18.0.3' } },
        Ports: { '3306/tcp': [{ HostIp: '0.0.0.0', HostPort: '25100' }] },
      },
    },
    {
      Name: '/ddev-site-web',
      NetworkSettings: {
        Networks: { ddev_default: { IPAddress: '172.18.0.4' } },
        Ports: {
          '80/tcp': [
            { HostIp: hostIp, HostPort: String(vmPort) },
            { HostIp: '::', HostPort: String(vmPort) },
          ],
          '443/tcp': null,
        },
      },
    },
  ]);

const hooks = () => sbxPortHooks({ exec, cachePath });
const name = () => `${sandboxPrefix(cachePath)}bb-7`;
const web = {
  worktreePath: worktree,
  key: 'web',
  service: 'https://127.0.0.1:443',
  hostHeader: 'site.ddev.site',
  signal,
};

it('publishes the sandbox port and returns the host port sbx bound, the scheme kept', async () => {
  expect(await hooks().expose_port?.(web)).toEqual({
    service: 'https://127.0.0.1:32797',
  });
  expect(calls).toContainEqual([
    'sbx',
    'ports',
    name(),
    '--publish',
    '443/tcp4',
  ]);
});

it('refuses a stopped sandbox: publishing would start it outside maxSandboxes', async () => {
  status = 'stopped';
  await expect(hooks().expose_port?.(web)).rejects.toThrow(
    `sandbox ${name()} is not running`,
  );
  expect(calls.filter((c) => c[1] !== 'ls')).toEqual([]);
});

it('lets no claim stop the sandbox while its port is published', async () => {
  const results: unknown[] = [];
  const { expose_port } = sbxPortHooks({
    cachePath,
    exec: async (file, args) => {
      if (args.includes('--publish') || args[0] === 'exec')
        results.push(
          await ensureSlot(cachePath, 'bb-rival', 1, {
            running: async () => new Map([[name(), false]]),
            stop: async () => {},
            pid: process.pid,
            now: () => Date.now(),
          }),
        );
      return exec(file, args);
    },
  });
  inspect = webContainer(25213);
  await expose_port?.({ ...web, direct: 'http://172.18.0.4:80' });
  expect(results).toEqual(['full', 'full', 'full']);
});

it('reuses an existing publication of the same port', async () => {
  await hooks().expose_port?.(web);
  expect(await hooks().expose_port?.(web)).toEqual({
    service: 'https://127.0.0.1:32797',
  });
  expect(calls.filter((c) => c.includes('--publish'))).toHaveLength(1);
});

it('leaves a worktree without a sandbox, and any target but a loopback http(s) port, alone', async () => {
  for (const ctx of [
    { ...web, worktreePath: '/work/other' },
    { ...web, service: 'https://10.0.0.5:443' },
    { ...web, service: 'tcp://127.0.0.1:443' },
  ])
    expect(await hooks().expose_port?.(ctx)).toBeUndefined();
  expect(calls).toEqual([]);
});

it('unpublishes the sandbox port, and does nothing when it is not published', async () => {
  const { hostHeader: _, ...down } = web;
  await hooks().unexpose_port?.(down);
  expect(calls.filter((c) => c.includes('--unpublish'))).toEqual([]);
  await hooks().expose_port?.(web);
  await hooks().unexpose_port?.(down);
  expect(calls).toContainEqual([
    'sbx',
    'ports',
    name(),
    '--unpublish',
    '443/tcp4',
  ]);
  expect(published.size).toBe(0);
});

it('reads the loopback host port of the sandbox port from the recorded `sbx ports --json`', () => {
  const recorded = `[
  {
    "host_ip": "127.0.0.1",
    "host_port": 32797,
    "sandbox_port": 8443,
    "protocol": "tcp4"
  }
]`;
  expect(hostPortIn(recorded, 8443)).toBe(32797);
  expect(hostPortIn(recorded, 443)).toBeUndefined();
  expect(hostPortIn('[]', 8443)).toBeUndefined();
  expect(
    hostPortIn(
      '[{"host_ip":"0.0.0.0","host_port":1,"sandbox_port":8443,"protocol":"tcp4"}]',
      8443,
    ),
  ).toBeUndefined();
  // The plain table never parses as a listing.
  expect(
    hostPortIn(
      'HOST IP     HOST PORT   SANDBOX PORT   PROTOCOL\n127.0.0.1   32797       8443           tcp4\n',
      8443,
    ),
  ).toBeUndefined();
});

describe('the container origin', () => {
  const withDirect = { ...web, direct: 'http://172.18.0.4:80' };

  it('publishes the VM port DDEV bound for the web container and returns it as the direct origin', async () => {
    inspect = webContainer(25213);
    expect(await hooks().expose_port?.(withDirect)).toEqual({
      service: 'https://127.0.0.1:32797',
      direct: 'http://127.0.0.1:32798',
    });
    expect(calls).toContainEqual([
      'sbx',
      'ports',
      name(),
      '--publish',
      '25213/tcp4',
    ]);
  });

  it('keeps the router path alone when the web port is bound on VM loopback, no container matches, or docker fails', async () => {
    for (const found of [
      webContainer(25213, '127.0.0.1').replaceAll('"::"', '"::1"'),
      webContainer(25213).replace('172.18.0.4', '172.18.0.9'),
      undefined,
    ]) {
      published = new Map();
      inspect = found;
      expect(await hooks().expose_port?.(withDirect)).toEqual({
        service: 'https://127.0.0.1:32797',
      });
    }
    expect(await hooks().expose_port?.(web)).toEqual({
      service: 'https://127.0.0.1:32797',
    });
    expect(
      calls.filter((c) => c.includes('--publish')).map((c) => c.at(-1)),
    ).toEqual(['443/tcp4', '443/tcp4', '443/tcp4']);
  });

  it('finds the port again on every expose, so a DDEV restart is picked up', async () => {
    inspect = webContainer(25213);
    await hooks().expose_port?.(withDirect);
    inspect = webContainer(25999);
    expect((await hooks().expose_port?.(withDirect))?.direct).toBe(
      `http://127.0.0.1:${published.get(25999)}`,
    );
  });

  it('unexpose unpublishes the sandbox port behind the direct origin and the router port', async () => {
    inspect = webContainer(25213);
    const up = await hooks().expose_port?.(withDirect);
    const { hostHeader: _, ...down } = web;
    await hooks().unexpose_port?.({ ...down, direct: up?.direct });
    expect(
      calls.filter((c) => c.includes('--unpublish')).map((c) => c.at(-1)),
    ).toEqual(['25213/tcp4', '443/tcp4']);
    expect(published.size).toBe(0);
  });
});

it('reads the VM host port of a container origin from `docker inspect`', () => {
  expect(vmPortOf(webContainer(25213), '172.18.0.4', 80)).toBe(25213);
  expect(vmPortOf(webContainer(25213, ''), '172.18.0.4', 80)).toBe(25213);
  expect(
    vmPortOf(
      webContainer(25213, '127.0.0.1').replaceAll('"::"', '"::1"'),
      '172.18.0.4',
      80,
    ),
  ).toBeUndefined();
  expect(vmPortOf(webContainer(25213), '172.18.0.4', 443)).toBeUndefined();
  expect(vmPortOf(webContainer(25213), '172.18.0.3', 80)).toBeUndefined();
  expect(vmPortOf('not json', '172.18.0.4', 80)).toBeUndefined();
  expect(vmPortOf('{}', '172.18.0.4', 80)).toBeUndefined();
});
