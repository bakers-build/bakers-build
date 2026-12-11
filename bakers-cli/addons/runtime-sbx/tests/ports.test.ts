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

// shortcut: the `sbx ports` output format is assumed (sbx 0.51 unverified); the host check on cw-framework confirms it.
const exec: SbxDeps['exec'] = async (file, args) => {
  calls.push([file, ...args]);
  const [verb, , flag, spec] = args;
  if (verb !== 'ports') return { stdout: '' };
  const port = Number(spec?.split('/')[0]);
  if (flag === '--publish') {
    published.set(port, 32770 + published.size);
    return { stdout: '' };
  }
  if (flag === '--unpublish') published.delete(port);
  return {
    stdout: [...published]
      .map(([inside, host]) => `127.0.0.1:${host} -> ${inside}/tcp`)
      .join('\n'),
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
    service: 'https://127.0.0.1:32770',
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
    service: 'https://127.0.0.1:32770',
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

it('reads the host port from either listing direction, never from a longer port number', () => {
  expect(hostPortIn('443/tcp -> 127.0.0.1:32770', 443)).toBe(32770);
  expect(hostPortIn('127.0.0.1:32771   8026/tcp4', 8026)).toBe(32771);
  expect(hostPortIn('127.0.0.1:4443 -> 8443/tcp', 443)).toBeUndefined();
  expect(hostPortIn('SANDBOX PORT  HOST\n', 443)).toBeUndefined();
});
