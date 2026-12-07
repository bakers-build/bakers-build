import { readFileSync } from 'node:fs';
import { expect, it } from 'vitest';
import { preflight } from '../src/index.js';
import { runtimes, scopes } from '../src/preset.js';

it('contributes an isolating runtime only at machine scope', () => {
  expect(scopes).toEqual(['machine']);
  const plugins = runtimes!([], {});
  expect(plugins).toHaveLength(1);
  expect(plugins[0]).toMatchObject({
    kind: 'runtime',
    id: 'sbx',
    isolates: true,
  });
  expect(runtimes!([], { shared: true })[0]?.shared).toBe(true);
});

it('declares allowHosts, memory, cpus and shared as its only options', () => {
  const schema = JSON.parse(
    readFileSync(new URL('../options.schema.json', import.meta.url), 'utf8'),
  );
  expect(Object.keys(schema.properties).sort()).toEqual([
    'allowHosts',
    'cpus',
    'memory',
    'shared',
  ]);
});

it('refuses a host without Linux, KVM access or sbx, naming the runtime', () => {
  const host = {
    platform: 'linux' as NodeJS.Platform,
    kvmAccess: () => true,
    sbxVersion: () => 'sbx version v0.51.0',
  };
  expect(() => preflight(host)).not.toThrow();
  expect(() => preflight({ ...host, platform: 'darwin' })).toThrow(
    /runtime-sbx: requires Linux with KVM/,
  );
  expect(() => preflight({ ...host, kvmAccess: () => false })).toThrow(
    /runtime-sbx: \/dev\/kvm/,
  );
  expect(() =>
    preflight({
      ...host,
      sbxVersion: () => {
        throw new Error('ENOENT');
      },
    }),
  ).toThrow(/runtime-sbx: install sbx, run `sbx login`/);
});
