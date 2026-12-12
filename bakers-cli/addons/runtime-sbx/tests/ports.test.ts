import { mkdirSync, mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { beforeEach, expect, it } from 'vitest';
import { type SbxDeps, sandboxPrefix } from '../src/backend.js';
import { hostPortIn, sbxPortHooks } from '../src/ports.js';

let cachePath: string;
let calls: string[][];
/** sandbox port → host port, as the fake sbx publishes them. */
let published: Map<number, number>;
const worktree = '/work/bb-7';
const signal = new AbortController().signal;

// `sbx ports <name> [--json]` as sbx v0.51.0 prints it (recorded on cw-framework).
const exec: SbxDeps['exec'] = async (file, args) => {
  calls.push([file, ...args]);
  const [verb, , flag, spec] = args;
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
});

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
