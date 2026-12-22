import { createHash } from 'node:crypto';
import { existsSync, readdirSync, readFileSync, statSync } from 'node:fs';
import { basename, isAbsolute, join } from 'node:path';

/** A bare name in `kits` names a kit shipped in this package's `kits/`. */
const BUNDLED = /^[a-z][a-z0-9-]*$/;

/** `kits` as `sbx create --kit` takes them: bundled names become their installed directory. */
export function resolveKits(kits: string[], bundledRoot: string): string[] {
  return kits.map((kit) => {
    if (!BUNDLED.test(kit)) return kit;
    const dir = join(bundledRoot, kit);
    if (!existsSync(dir))
      throw new Error(
        `runtime-sbx: no bundled kit ${kit}; bundled: ${readdirSync(bundledRoot).join(', ')}`,
      );
    return dir;
  });
}

const filesOf = (dir: string, prefix = ''): string[] =>
  readdirSync(dir)
    .sort()
    .flatMap((name) =>
      statSync(join(dir, name)).isDirectory()
        ? filesOf(join(dir, name), `${prefix}${name}/`)
        : name === 'README.md'
          ? []
          : [`${prefix}${name}`],
    );

/**
 * What a sandbox records of its kits: a local directory as `<name>#<hash of its files but README>`,
 * so an updated CLI (same installed path, new kit) is noticed and a moved install path (a Node
 * upgrade) is not; other references as given.
 */
export const kitIds = (kits: string[]) =>
  kits.map((kit) => {
    if (!isAbsolute(kit) || !existsSync(kit) || !statSync(kit).isDirectory())
      return kit;
    const hash = createHash('sha256');
    for (const file of filesOf(kit))
      hash
        .update(file)
        .update('\0')
        .update(readFileSync(join(kit, file)));
    return `${basename(kit)}#${hash.digest('hex').slice(0, 8)}`;
  });

/** Whether recorded kits match the configured ones; a record from before hashes matches by path. */
export const sameKits = (recorded: string[], ids: string[]) =>
  recorded.length === ids.length &&
  recorded.every(
    (kit, i) =>
      kit === ids[i] ||
      (!kit.includes('#') && ids[i]?.startsWith(`${basename(kit)}#`)),
  );
