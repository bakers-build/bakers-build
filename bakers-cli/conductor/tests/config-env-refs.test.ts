import { chmodSync, mkdirSync, mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { composeConductorConfig, loadConductorConfig } from '../src/config.js';

// `$env.NAME` option values on every path that hands options to an addon.
// Each test gets its own BAKERS_HOME with a project env file for `demo`.

let home: string;
let dir: string;
const SECRET = 'secret-value-123';

function envFile(path: string, body: string, mode = 0o600): void {
  mkdirSync(join(path, '..'), { recursive: true });
  writeFileSync(path, body);
  chmodSync(path, mode);
}

beforeEach(() => {
  home = mkdtempSync(join(tmpdir(), 'bakers-envref-home-'));
  vi.stubEnv('BAKERS_HOME', home);
  vi.stubEnv('DEMO_SECRET', '');
  vi.stubEnv('BAKERS_PROJECT', 'demo');
  writeFileSync(
    join(home, 'machine.config.js'),
    `export default { machine_id: 'm1', label: 'M1', addons: ['@bakers-build/addon-codex'] };`,
  );
  envFile(
    join(home, 'envs/project/.bakers-demo.env'),
    `DEMO_SECRET=${SECRET}\n`,
  );
  dir = mkdtempSync(join(tmpdir(), 'bakers-envref-cfg-'));
  mkdirSync(join(dir, 'demo'));
  writeFileSync(
    join(dir, 'demo', 'package.json'),
    JSON.stringify({ name: '@x/addon-demo', version: '0.3.0', type: 'module' }),
  );
  writeFileSync(
    join(dir, 'fixture.js'),
    `export const mkRemote = (opts) => ({ kind: 'server', id: opts?.id ?? 'r', requiredModules: [] });`,
  );
});
afterEach(() => vi.unstubAllEnvs());

function preset(body: string): void {
  writeFileSync(join(dir, 'demo', 'preset.js'), body);
}

function config(body: string): string {
  const file = join(dir, 'project.config.js');
  writeFileSync(
    file,
    `export default { project: { name: 'demo' }, states: ['working'], ${body} };`,
  );
  return file;
}

const BASE_ADDONS = `'@bakers-build/addon-remote-drupal', '@bakers-build/addon-herdr'`;
const DEMO = `{ use: './demo/preset.js', with: { nested: { greeting: '$env.DEMO_SECRET' } } }`;

describe('$env references reach every addon path', () => {
  it('a tools addon gets $env resolved', async () => {
    preset(`export const tools = {
  contract: 1,
  tools: { demo_echo: { description: 'Echo' } },
  handlers: async (options) => ({
    demo_echo: async () => ({ text: options?.nested?.greeting }),
  }),
};`);
    const cfg = await loadConductorConfig(
      config(`addons: [${BASE_ADDONS}, ${DEMO}]`),
    );
    expect(
      await cfg.tools?.call('demo_echo', {}, { worktreePath: '/w' }),
    ).toEqual({ text: SECRET });
    expect(cfg.addon_env).toEqual({ demo: ['DEMO_SECRET'] });
    expect(JSON.stringify(cfg.slot_options ?? {})).not.toContain(SECRET);
  });

  it('an inbox addon gets $env resolved', async () => {
    preset(`export const inbox = {
  contract: 2,
  label: 'Demo',
  messages: { ping: { label: 'Ping', access: 'view' } },
  handlers: async (options) => ({
    ping: async () => ({ markdown: options?.nested?.greeting }),
  }),
};`);
    const cfg = await loadConductorConfig(
      config(`addons: [${BASE_ADDONS}, ${DEMO}]`),
    );
    const ping = cfg.inboxAddons?.[0]?.handlers.ping;
    expect(await ping?.({} as never)).toEqual({ markdown: SECRET });
  });

  it('a runner slot descriptor gets $env resolved and listed', async () => {
    const cfg = await loadConductorConfig(
      config(
        `addons: [${BASE_ADDONS}], server: { use: './fixture.js', export: 'mkRemote', with: { id: '$env.DEMO_SECRET' } }`,
      ),
    );
    expect(cfg.remote?.id).toBe(SECRET);
    expect(cfg.addon_env).toEqual({ './fixture.js': ['DEMO_SECRET'] });
  });

  it('a runner slot descriptor unescapes an escape-only $$env. value', async () => {
    const cfg = await loadConductorConfig(
      config(
        `addons: [${BASE_ADDONS}], server: { use: './fixture.js', export: 'mkRemote', with: { id: '$$env.KEEP' } }`,
      ),
    );
    expect(cfg.remote?.id).toBe('$env.KEEP');
  });

  it('the server addon in addons[] gets $env resolved', async () => {
    preset(
      `export const servers = (acc, opts) => [...acc, { kind: 'server', id: opts?.nested?.greeting, requiredModules: [] }];`,
    );
    const cfg = await loadConductorConfig(
      config(`addons: ['@bakers-build/addon-herdr', ${DEMO}]`),
    );
    expect(cfg.remote?.id).toBe(SECRET);
    expect(cfg.addon_env).toEqual({ demo: ['DEMO_SECRET'] });
  });

  it("the connection's server slot gets $env resolved with the project", async () => {
    const engine = await loadConductorConfig(
      config(`addons: ['@bakers-build/addon-herdr']`),
    );
    const composed = await composeConductorConfig(
      { ...engine, project: 'demo' },
      {
        site: { base_url: 'https://x.test' },
        plugins: [],
        config_path: join(dir, 'connection.config.js'),
        server: {
          use: './fixture.js',
          export: 'mkRemote',
          with: { id: '$env.DEMO_SECRET' },
        },
      } as never,
    );
    expect(composed.remote.id).toBe(SECRET);
  });

  it('an unset name fails the load naming the variable and files, never a value', async () => {
    const error = await loadConductorConfig(
      config(
        `addons: [${BASE_ADDONS}], server: { use: './fixture.js', export: 'mkRemote', with: { id: '$env.NOPE_UNSET', other: '$env.DEMO_SECRET' } }`,
      ),
    ).catch((e: Error) => e);
    expect((error as Error).message).toContain(
      `with.id: $env.NOPE_UNSET is set in none of: shell, ${join(home, 'envs/project/.bakers-demo.env')}, ${join(home, '.bakers.env')}`,
    );
    expect((error as Error).message).not.toContain(SECRET);
  });

  it('a config without refs loads despite a bad env file', async () => {
    envFile(join(home, '.bakers.env'), 'X=1\n', 0o644);
    const cfg = await loadConductorConfig(config(`addons: [${BASE_ADDONS}]`));
    expect(cfg.remote?.kind).toBe('server');
    expect(cfg.addon_env).toEqual({});
  });
});
