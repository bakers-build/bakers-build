import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import type { SbxDeps, SbxOptions } from './backend.js';

/** What a sandbox sees instead of the value; the sbx proxy swaps it on the secret's hosts. */
export const placeholderOf = (name: string) => `bakers-sbx-${name}`;

/**
 * Keeps sbx's global custom secrets in line with `secrets`: each value goes in on stdin only,
 * and entries this runner created that are no longer configured are removed. The record
 * holds names, never values; entries it does not name are never touched.
 */
export async function syncSecrets(
  secrets: SbxOptions['secrets'],
  deps: Pick<SbxDeps, 'exec' | 'cachePath'>,
): Promise<void> {
  const file = join(deps.cachePath, 'custom-secrets.json');
  let recorded: string[] = [];
  try {
    recorded = JSON.parse(readFileSync(file, 'utf8'));
  } catch {
    // No record yet: this runner owns nothing.
  }
  const owned = new Set(recorded);
  const save = () => {
    mkdirSync(deps.cachePath, { recursive: true, mode: 0o700 });
    writeFileSync(file, JSON.stringify([...owned].sort()), { mode: 0o600 });
  };
  const sbx = async (args: string[], input?: string) => {
    try {
      await deps.exec('sbx', args, input === undefined ? undefined : { input });
    } catch (err) {
      const version = await deps.exec('sbx', ['version']).then(
        (r) => r.stdout.trim(),
        () => 'unknown',
      );
      throw new Error(
        `runtime-sbx: sbx ${args.join(' ')} failed: ${err instanceof Error ? err.message : String(err)} (${version})`,
      );
    }
  };
  const configured = secrets ?? {};
  for (const name of recorded) {
    if (name in configured) continue;
    await sbx([
      'secret',
      'rm',
      '--placeholder',
      placeholderOf(name),
      '--force',
    ]);
    owned.delete(name);
    save();
  }
  for (const [name, { value, hosts }] of Object.entries(configured)) {
    // unverified (sbx 0.51): whether set-custom replaces an entry's hosts; removing first is sure.
    if (owned.has(name))
      await deps
        .exec('sbx', [
          'secret',
          'rm',
          '--placeholder',
          placeholderOf(name),
          '--force',
        ])
        .catch(() => {});
    await sbx(
      [
        'secret',
        'set-custom',
        '--no-input',
        '--placeholder',
        placeholderOf(name),
        '--env',
        name,
        ...hosts.flatMap((host) => ['--host', host]),
        '--value-stdin',
      ],
      value,
    );
    owned.add(name);
    save();
  }
}
