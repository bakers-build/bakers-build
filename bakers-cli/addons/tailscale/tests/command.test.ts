import { mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { apiKey, runSync, syncOptions } from '../src/command.js';
import { tailscaleHook } from '../src/index.js';

let home: string;
beforeEach(() => {
  home = mkdtempSync(join(tmpdir(), 'tailscale-sync-'));
  vi.stubEnv('BAKERS_HOME', home);
  vi.stubEnv('VPN_API_KEY', undefined);
});
afterEach(() => {
  vi.unstubAllEnvs();
  vi.unstubAllGlobals();
});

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
    const path = listed("sync: { api_key: env('VPN_API_KEY') }");
    expect(await syncOptions(path)).toEqual({ api_key: 'key-1' });
  });

  it('names a variable that is set nowhere', async () => {
    const path = listed("sync: { api_key: env('VPN_API_KEY') }");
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
  [undefined],
  [{}],
  [{ api_key: 1 }],
])('names the missing API key: %j', (sync) => {
  expect(() => apiKey(sync as never)).toThrow('with.sync.api_key');
});

it('stops and names the workspaces when several name a login server', async () => {
  vi.stubEnv('XDG_CONFIG_HOME', home);
  writeFileSync(
    join(home, 'auth.mjs'),
    "export default () => ({ id: 'auth', authProvider: { id: 'auth', default: true, capabilities: { login: false }, createAdapter: () => ({ apply: async (request) => request }) } });",
  );
  const connection = join(home, 'connection.config.js');
  writeFileSync(
    connection,
    "// @bakers-schema-version 1\nexport default { schema_version: 1, site: { base_url: 'https://bakers.test', jsonapi_prefix: '/jsonapi' }, plugins: [{ plugin: './auth.mjs' }] };",
    { mode: 0o600 },
  );
  const requests: string[] = [];
  vi.stubGlobal('fetch', async (input: string | URL | Request) => {
    requests.push(input instanceof Request ? input.url : String(input));
    return new Response(
      JSON.stringify({ errors: [{ detail: 'Acme, Other name one.' }] }),
      {
        status: 409,
        headers: { 'content-type': 'application/vnd.api+json' },
      },
    );
  });
  await expect(
    runSync({ resolveBases: [] }, { api_key: 'k' }, () => {}, {
      explicit: connection,
    }),
  ).rejects.toThrow('Acme, Other name one.');
  expect(requests).toEqual(['https://bakers.test/jsonapi/bakers/vpn/sync']);
});

it('gives the daemon work only where sync is set', () => {
  const sync = { api_key: 'k' };
  expect(tailscaleHook({ sync }).daemon_started).toBeTypeOf('function');
  expect(tailscaleHook(undefined).daemon_started).toBeUndefined();
});
