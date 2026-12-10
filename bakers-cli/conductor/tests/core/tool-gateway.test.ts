import { chmodSync, mkdirSync, mkdtempSync, statSync } from 'node:fs';
import {
  createServer,
  type IncomingMessage,
  type Server,
  type ServerResponse,
} from 'node:http';
import { createServer as createNetServer } from 'node:net';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { afterEach, describe, expect, it } from 'vitest';
import {
  ensureGateway,
  RESTARTED_DURING_CALL,
  socketPathOf,
  startToolGateway,
  type ToolGateway,
} from '../../src/core/tool-gateway.js';

const cleanups: (() => Promise<void> | void)[] = [];
afterEach(async () => {
  for (const c of cleanups.splice(0).reverse()) await c();
});

const socketIn = () =>
  join(mkdtempSync(join(tmpdir(), 'bb-gw-')), 'conductor.sock');

/** A fake runner tool server on the socket; `seen` counts delivered requests. */
async function upstream(
  socketPath: string,
  handle: (req: IncomingMessage, body: string, res: ServerResponse) => void,
) {
  const seen: string[] = [];
  const server: Server = createServer((req, res) => {
    let body = '';
    req.on('data', (c) => {
      body += c;
    });
    req.on('end', () => {
      seen.push(body);
      handle(req, body, res);
    });
  });
  await new Promise<void>((done) => server.listen(socketPath, done));
  const close = () =>
    new Promise<void>((done) => {
      server.closeAllConnections();
      server.close(() => done());
    });
  cleanups.push(close);
  return { seen, close };
}

const echo = (req: IncomingMessage, body: string, res: ServerResponse) => {
  res.writeHead(200, { 'content-type': 'application/json' });
  res.end(
    JSON.stringify({
      method: req.method,
      url: req.url,
      auth: req.headers.authorization,
      body,
    }),
  );
};

async function gateway(
  socketPath: string,
  opts: { holdMs?: number; idleExitMs?: number; onIdle?: () => void } = {},
): Promise<ToolGateway> {
  const gw = await startToolGateway({
    port: 0,
    hosts: [],
    socketPath,
    ...opts,
  });
  cleanups.push(() => gw.close());
  return gw;
}

const toolsCall = JSON.stringify({
  jsonrpc: '2.0',
  id: 7,
  method: 'tools/call',
  params: { name: 'provision_exec', arguments: {} },
});

const post = (url: string, body: string, path = '/') =>
  fetch(new URL(path, url), {
    method: 'POST',
    headers: {
      authorization: 'Bearer run-token',
      'content-type': 'application/json',
    },
    body,
  });

describe('tool gateway', () => {
  it('forwards a request with its headers and body to the runner socket', async () => {
    const socketPath = socketIn();
    await upstream(socketPath, echo);
    const gw = await gateway(socketPath);

    const res = await post(gw.url, '{"a":1}', '/call');
    expect(res.status).toBe(200);
    expect(await res.json()).toEqual({
      method: 'POST',
      url: '/call',
      auth: 'Bearer run-token',
      body: '{"a":1}',
    });
  });

  it('holds a request while the runner is away and answers once it is back', async () => {
    const socketPath = socketIn();
    const gw = await gateway(socketPath);

    const pending = post(gw.url, toolsCall);
    await new Promise((r) => setTimeout(r, 300));
    await upstream(socketPath, echo);
    const res = await pending;
    expect(res.status).toBe(200);
    expect((await res.json()).body).toBe(toolsCall);
  });

  it('answers 503 once the hold limit passes without a runner', async () => {
    const gw = await gateway(socketIn(), { holdMs: 200 });
    const res = await post(gw.url, toolsCall);
    expect(res.status).toBe(503);
  });

  it('never replays a delivered tool call the runner dropped: a retry error instead', async () => {
    const socketPath = socketIn();
    const { seen } = await upstream(socketPath, (req) => req.socket.destroy());
    const gw = await gateway(socketPath);

    const res = await post(gw.url, toolsCall);
    expect(res.status).toBe(200);
    expect(await res.json()).toEqual({
      jsonrpc: '2.0',
      id: 7,
      result: {
        isError: true,
        content: [{ type: 'text', text: RESTARTED_DURING_CALL }],
      },
    });
    expect(seen).toHaveLength(1);
  });

  it('never replays a delivered batch the runner dropped', async () => {
    const socketPath = socketIn();
    const { seen } = await upstream(socketPath, (req) => req.socket.destroy());
    const gw = await gateway(socketPath);

    const res = await post(gw.url, `[${toolsCall}]`);
    expect(res.status).toBe(502);
    expect(await res.json()).toEqual({ error: RESTARTED_DURING_CALL });
    expect(seen).toHaveLength(1);
  });

  it('sends a delivered tools/list again once the runner is back', async () => {
    const socketPath = socketIn();
    let first = true;
    const { seen } = await upstream(socketPath, (req, body, res) => {
      if (first) {
        first = false;
        req.socket.destroy();
        return;
      }
      echo(req, body, res);
    });
    const gw = await gateway(socketPath);

    const list = JSON.stringify({
      jsonrpc: '2.0',
      id: 1,
      method: 'tools/list',
    });
    const res = await post(gw.url, list);
    expect(res.status).toBe(200);
    expect(seen).toHaveLength(2);
  });

  it('passes a 401 from the runner through unchanged', async () => {
    const socketPath = socketIn();
    await upstream(socketPath, (_req, _body, res) => {
      res.writeHead(401, { 'content-type': 'application/json' });
      res.end('{"error":"unknown run token"}');
    });
    const gw = await gateway(socketPath);
    const res = await post(gw.url, toolsCall);
    expect(res.status).toBe(401);
    expect(await res.json()).toEqual({ error: 'unknown run token' });
  });

  it('identifies itself and its hosts on GET /gateway', async () => {
    const gw = await gateway(socketIn());
    const res = await fetch(new URL('/gateway', gw.url));
    expect(await res.json()).toEqual({ gateway: 1, hosts: [] });
  });

  it('ends itself once the runner socket stayed unreachable for the idle limit', async () => {
    let idled = false;
    await gateway(socketIn(), {
      idleExitMs: 200,
      onIdle: () => {
        idled = true;
      },
    });
    await new Promise((r) => setTimeout(r, 600));
    expect(idled).toBe(true);
  });

  it('stays up while the runner socket answers', async () => {
    const socketPath = socketIn();
    await upstream(socketPath, echo);
    let idled = false;
    await gateway(socketPath, {
      idleExitMs: 200,
      onIdle: () => {
        idled = true;
      },
    });
    await new Promise((r) => setTimeout(r, 600));
    expect(idled).toBe(false);
  });
});

describe('socketPathOf', () => {
  it('names the socket after the conductor id beside its endpoint file', () => {
    expect(socketPathOf('/home/u/.bakers', 'cw-bakers')).toBe(
      '/home/u/.bakers/conductors/cw-bakers.sock',
    );
  });

  it('stays within the 104-byte socket path limit for a long id with spaces', () => {
    const path = socketPathOf(
      '/Users/someone/.bakers',
      `cw-framework-Northside shop-conductor-${'x'.repeat(200)}`,
    );
    expect(Buffer.byteLength(path)).toBeLessThan(104);
    expect(path).not.toContain(' ');
  });

  it('falls back to a private per-user folder when the home is too long', () => {
    const tmp = mkdtempSync(join(tmpdir(), 'bb-gw-tmp-'));
    const path = socketPathOf(`/${'h'.repeat(120)}`, 'cw-bakers', tmp);
    expect(Buffer.byteLength(path)).toBeLessThan(104);
    expect(dirname(path)).toBe(join(tmp, `bakers-${process.getuid?.()}`));
    expect(statSync(dirname(path)).mode & 0o777).toBe(0o700);
  });

  it('refuses a fallback folder others can write to', () => {
    const tmp = mkdtempSync(join(tmpdir(), 'bb-gw-tmp-'));
    const dir = join(tmp, `bakers-${process.getuid?.()}`);
    mkdirSync(dir);
    chmodSync(dir, 0o777);
    expect(() => socketPathOf(`/${'h'.repeat(120)}`, 'cw-bakers', tmp)).toThrow(
      /not private/,
    );
  });
});

describe('ensureGateway', () => {
  const inProcess = (socketPath: string) => async (port: number) => {
    const gw = await startToolGateway({ port, hosts: [], socketPath });
    cleanups.push(() => gw.close());
  };

  it('adds the runtime hosts a running gateway lacks, on its port', async () => {
    const socketPath = socketIn();
    await upstream(socketPath, echo);
    const gw = await gateway(socketPath);
    const got = await ensureGateway({
      port: gw.port,
      hosts: ['127.0.0.2'],
      socketPath,
      spawn: () => {
        throw new Error('must not spawn');
      },
    });
    expect(got.spawned).toBe(false);
    const res = await post(`http://127.0.0.2:${gw.port}`, '{}', '/call');
    expect(res.status).toBe(200);
  });

  it('refuses to add an unspecified address', async () => {
    const gw = await gateway(socketIn());
    const res = await fetch(new URL('/gateway', gw.url), {
      method: 'POST',
      body: JSON.stringify({ hosts: ['0.0.0.0'] }),
    });
    expect(res.status).toBe(400);
  });

  it('starts a gateway when none answers, on the persisted port', async () => {
    const socketPath = socketIn();
    const free = createNetServer();
    await new Promise<void>((done) => free.listen(0, '127.0.0.1', done));
    const port = (free.address() as { port: number }).port;
    await new Promise<void>((done) => free.close(() => done()));

    const got = await ensureGateway({
      port,
      hosts: [],
      socketPath,
      spawn: inProcess(socketPath),
    });
    expect(got).toEqual({
      url: `http://127.0.0.1:${port}`,
      port,
      spawned: true,
    });
  });

  it('reuses the gateway already on the port', async () => {
    const socketPath = socketIn();
    const gw = await gateway(socketPath);
    const got = await ensureGateway({
      port: gw.port,
      hosts: [],
      socketPath,
      spawn: () => {
        throw new Error('must not spawn');
      },
    });
    expect(got).toEqual({ url: gw.url, port: gw.port, spawned: false });
  });

  it('moves to another port with a warning when something else holds it', async () => {
    const socketPath = socketIn();
    const blocker = createNetServer((s) => s.end('HTTP/1.1 404 x\r\n\r\n'));
    await new Promise<void>((done) => blocker.listen(0, '127.0.0.1', done));
    cleanups.push(() => void blocker.close());
    const taken = (blocker.address() as { port: number }).port;
    const warnings: string[] = [];

    const got = await ensureGateway({
      port: taken,
      hosts: [],
      socketPath,
      spawn: inProcess(socketPath),
      logger: { warn: (_: unknown, msg: string) => void warnings.push(msg) },
    });
    expect(got.port).not.toBe(taken);
    expect(got.spawned).toBe(true);
    expect(warnings).toEqual([
      'tool server port taken, falling back to a random port',
    ]);
  });
});
