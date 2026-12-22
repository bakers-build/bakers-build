import { mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { checked, syncOptions } from '../src/command.js';
import { tailscaleHook } from '../src/index.js';

let home: string;
beforeEach(() => {
  home = mkdtempSync(join(tmpdir(), 'tailscale-sync-'));
  vi.stubEnv('BAKERS_HOME', home);
  vi.stubEnv('VPN_API_KEY', undefined);
});
afterEach(() => vi.unstubAllEnvs());

const config = (entry: string) => {
  const path = join(home, 'machine.config.js');
  writeFileSync(path, `export default ({ env }) => ({ addons: [${entry}] });`);
  return path;
};
const listed = (sync: string) =>
  config(`{ use: '@bakers-build/addon-tailscale', with: { ${sync} } }`);

describe('syncOptions', () => {
  it('takes the API key from .bakers.env through env()', async () => {
    writeFileSync(join(home, '.bakers.env'), 'VPN_API_KEY=key-1\n', {
      mode: 0o600,
    });
    const path = listed(
      "sync: { workspace: 'acme', url: 'https://vpn.test', api_key: env('VPN_API_KEY') }",
    );
    expect(await syncOptions(path)).toEqual({
      workspace: 'acme',
      url: 'https://vpn.test',
      api_key: 'key-1',
    });
  });

  it('names a variable that is set nowhere', async () => {
    const path = listed(
      "sync: { workspace: 'acme', url: 'https://vpn.test', api_key: env('VPN_API_KEY') }",
    );
    await expect(syncOptions(path)).rejects.toThrow("env('VPN_API_KEY')");
  });

  it.each([
    "'@bakers-build/addon-tailscale'",
    "{ use: '@bakers-build/addon-tailscale', with: { ssh_user: 'x' } }",
    '',
  ])('is undefined without a sync entry: %s', async (entry) => {
    expect(await syncOptions(config(entry))).toBeUndefined();
  });
});

it.each([
  ['workspace', undefined],
  ['url', { workspace: 'acme', api_key: 'k' }],
  ['api_key', { workspace: 'acme', url: 'u', api_key: 1 }],
])('names the missing with.sync.%s', (key, sync) => {
  expect(() => checked(sync as never)).toThrow(`with.sync.${key}`);
});

it('gives the daemon work only where sync is set', () => {
  const sync = { workspace: 'acme', url: 'u', api_key: 'k' };
  expect(tailscaleHook({ sync }).daemon_started).toBeTypeOf('function');
  expect(tailscaleHook(undefined).daemon_started).toBeUndefined();
});
