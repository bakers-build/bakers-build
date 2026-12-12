import { hostname } from 'node:os';
import type { AuthContext, DropSHPlugin, HttpRequest } from 'dropsh/plugin';
import { describe, expect, it } from 'vitest';
import {
  cleanMachineLabel,
  labelDeviceLogin,
  machineLabel,
} from '../../src/cli/device-label.js';

const DEVICE_URL = 'https://bakers.test/oauth/device_authorization';
const descriptor = {
  plugin: '@dropsh/plugin-oauth2',
  with: { type: 'oauth2_device_code', device_authorization_url: DEVICE_URL },
};

/** A provider whose login sends the requests a device login sends. */
function fakePlugin(): DropSHPlugin {
  return {
    id: 'oauth2:bakers',
    authProvider: {
      id: 'bakers',
      displayName: 'device',
      capabilities: { login: true, logout: true, status: true },
      async login(ctx: AuthContext) {
        await ctx.http.send({
          method: 'POST',
          url: DEVICE_URL,
          body: 'client_id=bakers-cli&scope=bb%3Asession',
        });
        await ctx.http.send({
          method: 'POST',
          url: 'https://bakers.test/oauth/token',
          body: 'grant_type=x',
        });
        return { kind: 'bearer', token: 't' } as never;
      },
      async logout() {},
      async status() {
        return {} as never;
      },
    },
  } as unknown as DropSHPlugin;
}

async function login(plugin: unknown): Promise<HttpRequest[]> {
  const seen: HttpRequest[] = [];
  const ctx = {
    http: {
      send: async (req: HttpRequest) => {
        seen.push(req);
        return { status: 200, headers: {}, body: '{}' };
      },
    },
  } as unknown as AuthContext;
  await (plugin as DropSHPlugin).authProvider?.login(ctx);
  return seen;
}

describe('labelDeviceLogin', () => {
  it('adds machine_label to the device authorization POST only', async () => {
    const wrapped = labelDeviceLogin(
      descriptor,
      fakePlugin(),
      async () => 'cw-framework',
    );
    const [device, token] = await login(wrapped);
    const params = new URLSearchParams(String(device?.body));
    expect(params.get('client_id')).toBe('bakers-cli');
    expect(params.get('scope')).toBe('bb:session');
    expect(params.get('machine_label')).toBe('cw-framework');
    expect(token?.body).toBe('grant_type=x');
  });

  it('sends no field when there is no label', async () => {
    const [device] = await login(
      labelDeviceLogin(descriptor, fakePlugin(), async () => undefined),
    );
    expect(device?.body).toBe('client_id=bakers-cli&scope=bb%3Asession');
  });

  it('leaves other plugins and non-device profiles untouched', () => {
    const plugin = fakePlugin();
    const label = async () => 'x';
    expect(
      labelDeviceLogin(
        {
          plugin: '@dropsh/plugin-oauth2',
          with: { type: 'oauth2_client_credentials' },
        },
        plugin,
        label,
      ),
    ).toBe(plugin);
    expect(
      labelDeviceLogin(
        { plugin: '@bakers-build/addon-essentials' },
        plugin,
        label,
      ),
    ).toBe(plugin);
  });
});

describe('machine label source', () => {
  it('uses the machine label, else the short hostname', async () => {
    expect(await machineLabel(async () => ({ label: 'cw-framework' }))).toBe(
      'cw-framework',
    );
    const short = hostname().split('.')[0];
    expect(await machineLabel(async () => ({}))).toBe(short || undefined);
    expect(await machineLabel(async () => ({ label: '  ' }))).toBe(
      short || undefined,
    );
    expect(
      await machineLabel(async () => {
        throw new Error('broken machine config');
      }),
    ).toBe(short || undefined);
  });

  it('trims, strips control characters and cuts to 255 characters', () => {
    expect(cleanMachineLabel('  box\u0007\n1 ')).toBe('box1');
    expect(cleanMachineLabel(' \t ')).toBeUndefined();
    expect(cleanMachineLabel(undefined)).toBeUndefined();
    const long = cleanMachineLabel('ä'.repeat(300));
    expect([...(long ?? '')]).toHaveLength(255);
  });
});
