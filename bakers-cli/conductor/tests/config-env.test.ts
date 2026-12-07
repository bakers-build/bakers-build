import { chmodSync, mkdirSync, mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { hideEnvValues, readMachineContext } from '@bakers-build/core';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { loadConductorConfig } from '../src/config.js';

// `export default ({ env }) => ({ … })` on every path that hands options to an addon.
// Each test gets its own BAKERS_HOME with a project env file for `demo`.

let home: string;
let dir: string;
const SECRET = 'secret-value-123';

function envFile(path: string, body: string, mode = 0o600): void {
  mkdirSync(join(path, '..'), { recursive: true });
  writeFileSync(path, body);
  chmodSync(path, mode);
}

const MACHINE = `machine_id: 'm1', label: 'M1', addons: ['@bakers-build/addon-codex']`;

beforeEach(() => {
  home = mkdtempSync(join(tmpdir(), 'bakers-cfgenv-home-'));
  vi.stubEnv('BAKERS_HOME', home);
  vi.stubEnv('DEMO_SECRET', '');
  vi.stubEnv('BAKERS_PROJECT', 'demo');
  writeFileSync(
    join(home, 'machine.config.js'),
    `export default { ${MACHINE} };`,
  );
  envFile(
    join(home, 'envs/project/.bakers-demo.env'),
    `DEMO_SECRET=${SECRET}\n`,
  );
  dir = mkdtempSync(join(tmpdir(), 'bakers-cfgenv-cfg-'));
  mkdirSync(join(dir, 'demo'));
  writeFileSync(
    join(dir, 'demo', 'package.json'),
    JSON.stringify({ name: '@x/addon-demo', version: '0.3.0', type: 'module' }),
  );
  writeFileSync(
    join(dir, 'fixture.js'),
    `export const mkRemote = (opts) => ({ kind: 'server', id: opts?.id ?? 'r', requiredModules: [] });
export const mkBad = (opts) => { throw new Error('bad id ' + opts.id); };`,
  );
});
afterEach(() => vi.unstubAllEnvs());

function preset(body: string): void {
  writeFileSync(join(dir, 'demo', 'preset.js'), body);
}

/** A project config exported as a function of `env`. */
function config(body: string): string {
  const file = join(dir, 'project.config.js');
  writeFileSync(
    file,
    `export default ({ env }) => ({ project: { name: 'demo' }, states: ['working'], ${body} });`,
  );
  return file;
}

const BASE_ADDONS = `'@bakers-build/addon-remote-drupal', '@bakers-build/addon-herdr'`;
const DEMO = `{ use: './demo/preset.js', with: { nested: { greeting: env('DEMO_SECRET') } } }`;

describe('env() in a config function reaches every addon path', () => {
  it('a tools addon gets the value', async () => {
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
    expect(cfg.addon_env).toEqual({ config: ['DEMO_SECRET'] });
  });

  it('an inbox addon gets the value', async () => {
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

  it('a runner slot descriptor gets the value', async () => {
    const cfg = await loadConductorConfig(
      config(
        `addons: [${BASE_ADDONS}], server: { use: './fixture.js', export: 'mkRemote', with: { id: env('DEMO_SECRET') } }`,
      ),
    );
    expect(cfg.remote?.id).toBe(SECRET);
  });

  it('the server addon in addons[] gets the value', async () => {
    preset(
      `export const servers = (acc, opts) => [...acc, { kind: 'server', id: opts?.nested?.greeting, requiredModules: [] }];`,
    );
    const cfg = await loadConductorConfig(
      config(`addons: ['@bakers-build/addon-herdr', ${DEMO}]`),
    );
    expect(cfg.remote?.id).toBe(SECRET);
  });

  it('a machine config function reads the project file when the conductor knows the project', async () => {
    writeFileSync(
      join(home, 'machine.config.js'),
      `export default ({ env }) => ({ machine_id: 'm1', label: env('DEMO_SECRET'), addons: ['@bakers-build/addon-codex'] });`,
    );
    expect(
      (await readMachineContext(undefined, { project: 'demo' })).label,
    ).toBe(SECRET);
    vi.stubEnv('BAKERS_PROJECT', 'other');
    await expect(readMachineContext()).rejects.toThrow(
      `env('DEMO_SECRET') is set in none of: shell, ${join(home, 'envs/project/.bakers-other.env')}, ${join(home, '.bakers.env')}`,
    );
    vi.stubEnv('BAKERS_PROJECT', 'demo');
    const cfg = await loadConductorConfig(config(`addons: [${BASE_ADDONS}]`));
    expect(cfg.addon_env).toEqual({ config: ['DEMO_SECRET'] });
  });

  it('an unset name fails the load naming the variable and files, never a value', async () => {
    const error = await loadConductorConfig(
      config(
        `addons: [${BASE_ADDONS}], prompt: env('DEMO_SECRET') + env('NOPE_UNSET')`,
      ),
    ).catch((e: Error) => e);
    expect((error as Error).message).toBe(
      `env('NOPE_UNSET') is set in none of: shell, ${join(home, 'envs/project/.bakers-demo.env')}, ${join(home, '.bakers.env')}`,
    );
  });

  it('a load error that quotes a value shows env(NAME) instead', async () => {
    const error = await loadConductorConfig(
      config(
        `addons: [${BASE_ADDONS}], server: { use: './fixture.js', export: 'mkBad', with: { id: env('DEMO_SECRET') } }`,
      ),
    ).catch((e: Error) => e);
    expect((error as Error).message).toContain("bad id env('DEMO_SECRET')");
    expect(String((error as Error).stack)).not.toContain(SECRET);
  });

  it('a rejected project slot value is warned as env(NAME), never the value', async () => {
    const warn = vi.spyOn(console, 'warn').mockImplementation(() => {});
    try {
      const cfg = await loadConductorConfig(
        config(
          `addons: [${BASE_ADDONS}], runtime: { image: env('DEMO_SECRET') }`,
        ),
      );
      const lines = warn.mock.calls.map((c) => String(c[0]));
      expect(lines.some((l) => l.includes('runtime.image'))).toBe(true);
      expect(lines.join('\n')).not.toContain(SECRET);
      expect(cfg.slot_options_rejected).toEqual([
        { slot: 'runtime', key: 'image', value: SECRET },
      ]);
    } finally {
      warn.mockRestore();
    }
  });

  it('an allowed project slot value from env() is hidden where slot_options is printed', async () => {
    writeFileSync(
      join(home, 'machine.config.js'),
      `export default { ${MACHINE}, runtime: { allow: ['image'] } };`,
    );
    const cfg = await loadConductorConfig(
      config(
        `addons: [${BASE_ADDONS}], runtime: { image: env('DEMO_SECRET') }`,
      ),
    );
    const printed = JSON.stringify(cfg.slot_options);
    expect(printed).toContain(SECRET);
    expect(hideEnvValues(printed)).not.toContain(SECRET);
    expect(hideEnvValues(printed)).toContain("env('DEMO_SECRET')");
  });

  it('a skipped inbox addon whose error quotes a value logs env(NAME)', async () => {
    preset(`export const inbox = {
  contract: 2,
  label: 'Demo',
  messages: { ping: { label: 'Ping', access: 'view' } },
  handlers: async (options) => { throw new Error('no ' + options?.nested?.greeting); },
};`);
    const error = vi.spyOn(console, 'error').mockImplementation(() => {});
    try {
      await loadConductorConfig(config(`addons: [${BASE_ADDONS}, ${DEMO}]`));
      const lines = error.mock.calls.map((c) => String(c[0])).join('\n');
      expect(lines).toContain("no env('DEMO_SECRET')");
      expect(lines).not.toContain(SECRET);
    } finally {
      error.mockRestore();
    }
  });

  it('an object config loads as before despite a bad env file', async () => {
    envFile(join(home, '.bakers.env'), 'X=1\n', 0o644);
    const file = join(dir, 'project.config.js');
    writeFileSync(
      file,
      `export default { project: { name: 'demo' }, states: ['working'], addons: [${BASE_ADDONS}] };`,
    );
    const cfg = await loadConductorConfig(file);
    expect(cfg.remote?.kind).toBe('server');
    expect(cfg.addon_env).toEqual({});
  });
});
