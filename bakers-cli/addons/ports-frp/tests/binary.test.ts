import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import {
  mkdirSync,
  mkdtempSync,
  readdirSync,
  readFileSync,
  statSync,
  writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import { ensureFrpc, FRPC_PINS, FRPC_VERSION } from '../src/binary.js';

/** A real release-shaped tarball holding a fake frpc. */
function tarball(): Buffer {
  const dir = mkdtempSync(join(tmpdir(), 'frpc-src-'));
  const inner = `frp_${FRPC_VERSION}_linux_amd64`;
  mkdirSync(join(dir, inner));
  writeFileSync(join(dir, inner, 'frpc'), '#!/bin/sh\necho frpc\n');
  execFileSync('tar', ['-czf', join(dir, 'out.tgz'), '-C', dir, inner]);
  return readFileSync(join(dir, 'out.tgz'));
}

function setup(body: Buffer, pin?: string) {
  const cacheDir = mkdtempSync(join(tmpdir(), 'frpc-cache-'));
  const fetched: string[] = [];
  const deps = {
    platform: 'linux',
    arch: 'x64',
    cacheDir,
    fetch: async (url: string) => {
      fetched.push(url);
      return new Uint8Array(body);
    },
  };
  const pins = {
    'linux/amd64': pin ?? createHash('sha256').update(body).digest('hex'),
  };
  return { cacheDir, fetched, deps, pins };
}

describe('ensureFrpc', () => {
  it('downloads, verifies and installs frpc at the versioned cache path, mode 755', async () => {
    const { cacheDir, fetched, deps, pins } = setup(tarball());
    const path = await ensureFrpc(deps, pins);
    expect(path).toBe(join(cacheDir, 'bakers', 'frpc', FRPC_VERSION, 'frpc'));
    expect(statSync(path).mode & 0o777).toBe(0o755);
    expect(fetched).toEqual([
      `https://github.com/fatedier/frp/releases/download/v${FRPC_VERSION}/frp_${FRPC_VERSION}_linux_amd64.tar.gz`,
    ]);
  });

  it('reuses a cached binary without downloading', async () => {
    const { fetched, deps, pins } = setup(tarball());
    await ensureFrpc(deps, pins);
    await ensureFrpc(deps, pins);
    expect(fetched).toHaveLength(1);
  });

  it('throws on a checksum mismatch and leaves no file behind', async () => {
    const { cacheDir, deps, pins } = setup(tarball(), '0'.repeat(64));
    await expect(ensureFrpc(deps, pins)).rejects.toThrow(
      'frpc download checksum mismatch',
    );
    const dir = join(cacheDir, 'bakers', 'frpc', FRPC_VERSION);
    expect(readdirSync(dir)).toEqual([]);
  });

  it('throws for an unpinned platform, naming it', async () => {
    const { deps, pins } = setup(tarball());
    await expect(
      ensureFrpc({ ...deps, platform: 'win32', arch: 'x64' }, pins),
    ).rejects.toThrow('windows/amd64');
  });

  it('pins the four release tarballs of linux and darwin', () => {
    expect(Object.keys(FRPC_PINS).sort()).toEqual([
      'darwin/amd64',
      'darwin/arm64',
      'linux/amd64',
      'linux/arm64',
    ]);
    expect(FRPC_PINS['linux/amd64']).toBe(
      '2cd1ea94ad059d457d52a74a5346fa7807ed196187405e834f5547df20ee4394',
    );
  });
});
