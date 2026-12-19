import {
  existsSync,
  mkdtempSync,
  readFileSync,
  statSync,
  writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import {
  CA_BUNDLES,
  caBundle,
  checkManagedFrp,
  ensureToken,
  managedDir,
  managedTransport,
  startManagedFrp,
  writeManagedConfig,
} from '../src/managed.js';

const SESSION = {
  zone: 'preview.test',
  server_addr: 'frp.preview.test',
  server_port: 443,
  protocol: 'wss',
};

function preview(token = 'tok-1', zone: string | null = 'preview.test') {
  const calls: string[] = [];
  return {
    calls,
    session: async (issue: boolean) => {
      calls.push(`session:${issue}`);
      return { ...SESSION, zone, token: issue && zone ? token : null };
    },
    host: async (ticket: string, key: string) => {
      calls.push(`host:${ticket}/${key}`);
      return `${ticket.toLowerCase()}-${key}-abcdefgh.preview.test`;
    },
  };
}

const tmp = () => mkdtempSync(join(tmpdir(), 'frp-managed-'));

describe('managedDir', () => {
  it('keeps each runner apart under ~/.bakers/frp, path-safe', () => {
    expect(managedDir('/h/.bakers', 'cw-host-Northside shop/x')).toBe(
      '/h/.bakers/frp/cw-host-Northside_shop_x',
    );
  });
});

describe('ensureToken', () => {
  it('issues a token when none is stored and writes it mode 600', async () => {
    const dir = tmp();
    const p = preview();
    const got = await ensureToken(dir, p);
    expect(got?.token).toBe('tok-1');
    expect(got?.session.zone).toBe('preview.test');
    expect(p.calls).toEqual(['session:true']);
    expect(readFileSync(join(dir, 'token'), 'utf8')).toBe('tok-1');
    expect(statSync(join(dir, 'token')).mode & 0o777).toBe(0o600);
  });

  it('reuses a stored token and never issues again', async () => {
    const dir = tmp();
    writeFileSync(join(dir, 'token'), 'stored\n', { mode: 0o600 });
    const p = preview();
    const got = await ensureToken(dir, p);
    expect(got?.token).toBe('stored');
    expect(p.calls).toEqual(['session:false']);
  });

  it('answers nothing and writes nothing without a server zone', async () => {
    const dir = tmp();
    expect(await ensureToken(dir, preview('x', null))).toBeUndefined();
    expect(existsSync(join(dir, 'token'))).toBe(false);
  });
});

describe('caBundle', () => {
  it('takes the first bundle the OS has', () => {
    expect(caBundle((p) => p === CA_BUNDLES[1])).toBe(CA_BUNDLES[1]);
    expect(caBundle(() => true)).toBe(CA_BUNDLES[0]);
  });

  it('fails when the OS has none', () => {
    expect(() => caBundle(() => false)).toThrow(/no system CA bundle/);
  });
});

describe('writeManagedConfig', () => {
  const admin = { port: 41234, password: 'pw' };

  it('writes frpc.json mode 600 with token, admin API on loopback and the routes include', async () => {
    const dir = tmp();
    const path = await writeManagedConfig(
      dir,
      SESSION,
      'tok',
      admin,
      '/ca.pem',
    );
    expect(path).toBe(join(dir, 'frpc.json'));
    expect(statSync(path).mode & 0o777).toBe(0o600);
    expect(JSON.parse(readFileSync(path, 'utf8'))).toEqual({
      serverAddr: 'frp.preview.test',
      serverPort: 443,
      loginFailExit: false,
      metadatas: { token: 'tok' },
      transport: {
        protocol: 'wss',
        tls: {
          enable: true,
          trustedCaFile: '/ca.pem',
          serverName: 'frp.preview.test',
        },
      },
      webServer: {
        addr: '127.0.0.1',
        port: 41234,
        user: 'bakers',
        password: 'pw',
      },
      log: { to: join(dir, 'frpc.log'), level: 'info', maxDays: 3 },
      includes: [join(dir, 'routes.json')],
    });
    expect(JSON.parse(readFileSync(join(dir, 'routes.json'), 'utf8'))).toEqual({
      proxies: [],
    });
  });

  it('adds no TLS block for plain websocket', async () => {
    const dir = tmp();
    const path = await writeManagedConfig(
      dir,
      { ...SESSION, protocol: 'websocket' },
      'tok',
      admin,
    );
    expect(JSON.parse(readFileSync(path, 'utf8')).transport).toEqual({
      protocol: 'websocket',
    });
  });

  it('keeps existing routes', async () => {
    const dir = tmp();
    writeFileSync(join(dir, 'routes.json'), '{"proxies":[{"name":"a"}]}');
    await writeManagedConfig(dir, SESSION, 'tok', admin, '/ca.pem');
    expect(readFileSync(join(dir, 'routes.json'), 'utf8')).toBe(
      '{"proxies":[{"name":"a"}]}',
    );
  });
});

describe('managedTransport', () => {
  it('names hosts through the server and stays stable across admin passwords', async () => {
    const p = preview();
    const a = managedTransport('/d', 'c1', SESSION, p, {
      port: 1,
      password: 'a',
    });
    const b = managedTransport('/d', 'c1', SESSION, p, {
      port: 2,
      password: 'b',
    });
    expect(a.zone).toBe('preview.test');
    expect(a.identity).toBe(b.identity);
    expect(await a.hostname?.('BAKERS-1', 'web')).toBe(
      'bakers-1-web-abcdefgh.preview.test',
    );
    expect(p.calls).toEqual(['host:BAKERS-1/web']);
  });
});

describe('runner check after a failed start', () => {
  it('fails with the start error instead of reading as stopped', async () => {
    const home = tmp();
    const logger = { info() {}, warn() {}, error() {} };
    const working = preview();
    const failing = {
      ...working,
      session: async (issue: boolean) => {
        if (issue) throw new Error('token issue refused: HTTP 403');
        return working.session(issue);
      },
    };
    const ctx = { conductorId: 'r1', home, logger, preview: failing };
    await expect(startManagedFrp(ctx as never)).rejects.toThrow('HTTP 403');
    expect(await checkManagedFrp(ctx as never)).toEqual([
      {
        text: 'tunnel: frpc not started: token issue refused: HTTP 403',
        ok: false,
      },
    ]);
  });
});
