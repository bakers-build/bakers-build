// The machine's preview-password salt: 32 random bytes, base64url, mode 0600.
// It never leaves this machine; deleting the file rotates every preview
// password derived from it.

import { randomBytes, randomUUID } from 'node:crypto';
import { link, mkdir, readFile, unlink, writeFile } from 'node:fs/promises';
import { dirname } from 'node:path';

const SALT_BYTES = 32;

async function readSalt(path: string): Promise<Buffer> {
  const salt = Buffer.from((await readFile(path, 'utf8')).trim(), 'base64url');
  if (salt.length < SALT_BYTES) {
    throw new Error(
      `${path} holds no valid preview salt — delete it to create a new one (rotates every preview password on this machine)`,
    );
  }
  return salt;
}

/** Reads the salt, creating it once when missing. The file is published with
 *  `link`, so a concurrent creator that loses reads the winner's complete file. */
export async function loadPreviewSalt(path: string): Promise<Buffer> {
  try {
    return await readSalt(path);
  } catch (err) {
    if ((err as NodeJS.ErrnoException).code !== 'ENOENT') throw err;
  }
  await mkdir(dirname(path), { recursive: true });
  const tmp = `${path}.${randomUUID()}.tmp`;
  await writeFile(tmp, randomBytes(SALT_BYTES).toString('base64url'), {
    mode: 0o600,
  });
  try {
    await link(tmp, path);
  } catch (err) {
    if ((err as NodeJS.ErrnoException).code !== 'EEXIST') throw err;
  } finally {
    await unlink(tmp);
  }
  return readSalt(path);
}
