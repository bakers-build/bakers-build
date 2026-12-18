// The managed frpc binary: one pinned release, verified by sha256 before it is
// unpacked, cached per version. frp is Apache-2.0; the tarball's LICENSE is
// not kept beside the cached binary, which is never redistributed.

import { execFile } from 'node:child_process';
import { createHash, randomUUID } from 'node:crypto';
import {
  access,
  chmod,
  mkdir,
  mkdtemp,
  rename,
  rm,
  writeFile,
} from 'node:fs/promises';
import { join } from 'node:path';
import { promisify } from 'node:util';

/** Same version as the preview server's frps. */
export const FRPC_VERSION = '0.72.1';

/** sha256 of each release tarball, from the release's frp_sha256_checksums.txt. */
export const FRPC_PINS: Readonly<Record<string, string>> = {
  'linux/amd64':
    '2cd1ea94ad059d457d52a74a5346fa7807ed196187405e834f5547df20ee4394',
  'linux/arm64':
    '3e871c34999cc25a20078fe3ccd3e58c6bdd339abe7a07320c5431cb08f0ce2d',
  'darwin/amd64':
    '01fd607f73775a79dc7dd4288413b5e0f8efcf790182f05b6ea979e7d88ae039',
  'darwin/arm64':
    '05b04f1b23ada78c1bd683f510914e4631e8726a3c069a2ab0327600b0aea6cc',
};

export interface BinaryDeps {
  /** `process.platform` and `process.arch`. */
  readonly platform: string;
  readonly arch: string;
  /** `$XDG_CACHE_HOME`, else `~/.cache`. */
  readonly cacheDir: string;
  fetch(url: string): Promise<Uint8Array>;
}

const OS: Record<string, string> = {
  linux: 'linux',
  darwin: 'darwin',
  win32: 'windows',
};
const ARCH: Record<string, string> = { x64: 'amd64', arm64: 'arm64' };

/** The cached frpc path; downloads and verifies it on first use. */
export async function ensureFrpc(
  deps: BinaryDeps,
  pins: Readonly<Record<string, string>> = FRPC_PINS,
): Promise<string> {
  const platform = `${OS[deps.platform] ?? deps.platform}/${ARCH[deps.arch] ?? deps.arch}`;
  const pin = pins[platform];
  if (pin === undefined)
    throw new Error(`no pinned frpc ${FRPC_VERSION} for ${platform}`);
  const dir = join(deps.cacheDir, 'bakers', 'frpc', FRPC_VERSION);
  const target = join(dir, 'frpc');
  if (await exists(target)) return target;
  await mkdir(dir, { recursive: true });
  const name = `frp_${FRPC_VERSION}_${platform.replace('/', '_')}`;
  const body = await deps.fetch(
    `https://github.com/fatedier/frp/releases/download/v${FRPC_VERSION}/${name}.tar.gz`,
  );
  if (createHash('sha256').update(body).digest('hex') !== pin)
    throw new Error(
      `frpc download checksum mismatch for ${name}.tar.gz; nothing was installed`,
    );
  const work = await mkdtemp(join(dir, `.${randomUUID()}-`));
  try {
    await writeFile(join(work, 'frp.tgz'), body, { mode: 0o600 });
    await promisify(execFile)('tar', [
      '-xzf',
      join(work, 'frp.tgz'),
      '-C',
      work,
      `${name}/frpc`,
    ]);
    await chmod(join(work, name, 'frpc'), 0o755);
    await rename(join(work, name, 'frpc'), target);
  } finally {
    await rm(work, { recursive: true, force: true });
  }
  return target;
}

async function exists(path: string): Promise<boolean> {
  try {
    await access(path);
    return true;
  } catch {
    return false;
  }
}
