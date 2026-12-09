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

it('declares allowHosts, memory, cpus, image, kits, kitArgs and shared as its only options', () => {
  const schema = JSON.parse(
    readFileSync(new URL('../options.schema.json', import.meta.url), 'utf8'),
  );
  expect(Object.keys(schema.properties).sort()).toEqual([
    'allowHosts',
    'cpus',
    'image',
    'kitArgs',
    'kits',
    'memory',
    'shared',
  ]);
});

it('reports a host without Linux, KVM access, sbx or a usable daemon, with a fix', () => {
  const host = {
    platform: 'linux' as NodeJS.Platform,
    kvmAccess: () => true,
    sbx: () => '',
  };
  const failing = (verb: string) => (args: string[]) => {
    if (args[0] === verb) throw new Error('not logged in');
    return '';
  };
  expect(preflight(host)).toEqual({ ok: true });
  expect(preflight({ ...host, platform: 'darwin' })).toMatchObject({
    ok: false,
    cause: expect.stringMatching(/requires Linux with KVM/),
  });
  expect(preflight({ ...host, kvmAccess: () => false })).toMatchObject({
    ok: false,
    fix: expect.stringMatching(/group kvm/),
  });
  expect(preflight({ ...host, sbx: failing('version') })).toMatchObject({
    ok: false,
    fix: expect.stringMatching(/install sbx/),
  });
  expect(preflight({ ...host, sbx: failing('ls') })).toEqual({
    ok: false,
    cause: 'sbx ls failed: not logged in',
    fix: expect.stringMatching(
      /sbx login.*sbx daemon start --detach.*gnome-keyring-daemon --replace --unlock/,
    ),
  });
});

it('offers that check to `bakers runner check`', () => {
  expect(runtimes!([], {})[0]?.preflight).toBeTypeOf('function');
});
