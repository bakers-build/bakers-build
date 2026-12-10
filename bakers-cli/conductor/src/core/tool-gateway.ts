// The run-facing tool port. A small detached process per conductor that
// forwards every request to the runner's tool server on a Unix socket, so a
// runner restart never fails an agent's connection: an agent harness drops
// its MCP server after one refused request and never reconnects.
//
// Imports only node: built-ins, so a CLI upgrade replacing files on disk
// cannot break a gateway that is already running. It knows no tools, tokens
// or secrets, and ends itself once the runner socket stayed away too long.

import { spawn as spawnProcess } from 'node:child_process';
import { createHash } from 'node:crypto';
import {
  createServer,
  type IncomingHttpHeaders,
  type IncomingMessage,
  request,
  type Server,
  type ServerResponse,
} from 'node:http';
import { connect, createServer as createNetServer } from 'node:net';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { parseArgs } from 'node:util';

export const RESTARTED_DURING_CALL =
  'runner restarted during this call; call it again';

const HOLD_MS = 120_000;
const IDLE_EXIT_MS = 600_000;
// sun_path holds 104 bytes on macOS, 108 on Linux, the terminator included.
const SOCKET_PATH_MAX = 103;

interface GatewayLogger {
  warn(obj: object, msg: string): void;
}

export interface ToolGateway {
  url: string;
  port: number;
  close(): Promise<void>;
}

export interface ToolGatewayOptions {
  /** 0 picks a free port. */
  port: number;
  /** Further addresses beside 127.0.0.1, on the same port. */
  hosts: string[];
  socketPath: string;
  /** How long a request waits for an absent runner before 503. */
  holdMs?: number;
  /** How long the runner socket may stay unreachable before onIdle. */
  idleExitMs?: number;
  onIdle?: () => void;
}

/** `<home>/conductors/<id>.sock`, or a hashed name where that is too long for a socket. */
export function socketPathOf(bakersHome: string, conductorId: string): string {
  const plain = join(bakersHome, 'conductors', `${conductorId}.sock`);
  if (Buffer.byteLength(plain) <= SOCKET_PATH_MAX) return plain;
  const hash = createHash('sha256').update(conductorId).digest('hex');
  const hashed = join(bakersHome, 'conductors', `${hash.slice(0, 16)}.sock`);
  if (Buffer.byteLength(hashed) <= SOCKET_PATH_MAX) return hashed;
  return join(tmpdir(), `bakers-${hash.slice(0, 16)}.sock`);
}

const sleep = (ms: number) => new Promise((r) => setTimeout(r, ms));

type Forwarded =
  | { status: number; headers: IncomingHttpHeaders; body: IncomingMessage }
  | { delivered: boolean };

/** One attempt; `delivered` tells whether the runner may have acted on it. */
function forwardOnce(
  socketPath: string,
  req: IncomingMessage,
  body: Buffer,
  onUpstream: (abort: () => void) => void,
): Promise<Forwarded> {
  const {
    connection: _c,
    'keep-alive': _k,
    ...headers
  } = req.headers as IncomingHttpHeaders & { 'keep-alive'?: string };
  return new Promise((done) => {
    let connected = false;
    const up = request(
      { socketPath, method: req.method, path: req.url, headers, agent: false },
      (res) =>
        done({
          status: res.statusCode ?? 502,
          headers: res.headers,
          body: res,
        }),
    );
    up.on('socket', (s) => s.once('connect', () => (connected = true)));
    up.on('error', () => done({ delivered: connected }));
    onUpstream(() => up.destroy());
    up.end(body);
  });
}

function jsonRpcOf(body: Buffer): { id?: unknown; method?: unknown } {
  try {
    const msg: unknown = JSON.parse(body.toString('utf8'));
    return msg && typeof msg === 'object' ? msg : {};
  } catch {
    return {};
  }
}

function sendJson(res: ServerResponse, status: number, body: unknown): void {
  res.writeHead(status, { 'content-type': 'application/json' });
  res.end(JSON.stringify(body));
}

export async function startToolGateway(
  options: ToolGatewayOptions,
): Promise<ToolGateway> {
  const { socketPath, hosts } = options;
  const holdMs = options.holdMs ?? HOLD_MS;
  const idleExitMs = options.idleExitMs ?? IDLE_EXIT_MS;
  let lastUp = Date.now();

  const forward = async (req: IncomingMessage, res: ServerResponse) => {
    const chunks: Buffer[] = [];
    for await (const chunk of req) chunks.push(chunk as Buffer);
    const body = Buffer.concat(chunks);
    const rpc = jsonRpcOf(body);
    // Only these act on the world; anything else is safe to send twice.
    const once = req.url === '/call' || rpc.method === 'tools/call';
    let abort = () => {};
    res.on('close', () => {
      if (!res.writableFinished) abort();
    });
    const deadline = Date.now() + holdMs;
    for (let attempt = 0; ; attempt++) {
      const got = await forwardOnce(socketPath, req, body, (a) => (abort = a));
      if (res.destroyed) return;
      if ('status' in got) {
        lastUp = Date.now();
        res.writeHead(got.status, got.headers);
        got.body.pipe(res);
        got.body.on('error', () => res.destroy());
        return;
      }
      if (got.delivered && once) {
        if (req.url === '/call')
          return sendJson(res, 502, { error: RESTARTED_DURING_CALL });
        return sendJson(res, 200, {
          jsonrpc: '2.0',
          id: rpc.id ?? null,
          result: {
            isError: true,
            content: [{ type: 'text', text: RESTARTED_DURING_CALL }],
          },
        });
      }
      if (Date.now() >= deadline)
        return sendJson(res, 503, {
          error: 'runner unavailable; call it again later',
        });
      await sleep(Math.min(1000, 50 * 2 ** attempt, deadline - Date.now()));
    }
  };

  const handler = (req: IncomingMessage, res: ServerResponse) => {
    if (req.method === 'GET' && req.url === '/gateway')
      return sendJson(res, 200, { gateway: 1, hosts });
    forward(req, res).catch(() => {
      if (!res.headersSent) sendJson(res, 502, { error: 'gateway error' });
      else res.destroy();
    });
  };
  const bound = ['127.0.0.1', ...hosts].map(
    (host) => [host, createServer(handler)] as const,
  );
  const servers = bound.map(([, s]) => s);
  const listen = (host: string, server: Server, port: number) =>
    new Promise<void>((done, fail) => {
      server.once('error', fail);
      server.listen(port, host, () => {
        server.off('error', fail);
        done();
      });
    });
  let port = options.port;
  try {
    // The first listen settles a port 0; the hosts share it.
    for (const [host, server] of bound) {
      await listen(host, server, port);
      port = (server.address() as { port: number }).port;
    }
  } catch (err) {
    for (const s of servers) s.close();
    throw err;
  }
  const close = async () => {
    clearInterval(idleTimer);
    await Promise.all(
      servers.map((s) => {
        s.closeAllConnections();
        return new Promise<void>((done) => s.close(() => done()));
      }),
    );
  };

  const idleTimer = setInterval(
    () => {
      const probe = connect(socketPath);
      probe.once('connect', () => {
        lastUp = Date.now();
        probe.destroy();
      });
      probe.once('error', () => {
        if (Date.now() - lastUp < idleExitMs) return;
        void close().then(() => options.onIdle?.());
      });
    },
    Math.min(idleExitMs / 4, 15_000),
  );
  idleTimer.unref();

  return { url: `http://127.0.0.1:${port}`, port, close };
}

/** What a port answers: our gateway, nothing, or something else. */
async function probe(
  port: number,
): Promise<{ gateway: { hosts: string[] } } | 'free' | 'taken'> {
  try {
    const res = await fetch(`http://127.0.0.1:${port}/gateway`, {
      signal: AbortSignal.timeout(2000),
    });
    const body = (await res.json().catch(() => undefined)) as
      | { gateway?: unknown; hosts?: unknown }
      | undefined;
    if (res.ok && body?.gateway === 1)
      return {
        gateway: { hosts: Array.isArray(body.hosts) ? body.hosts : [] },
      };
    return 'taken';
  } catch (err) {
    const code = (err as { cause?: { code?: string } }).cause?.code;
    return code === 'ECONNREFUSED' ? 'free' : 'taken';
  }
}

async function freePort(): Promise<number> {
  const s = createNetServer();
  await new Promise<void>((done) => s.listen(0, '127.0.0.1', done));
  const { port } = s.address() as { port: number };
  await new Promise<void>((done) => s.close(() => done()));
  return port;
}

export type SpawnGateway = (port: number) => unknown;

export interface EnsureGatewayOptions {
  /** The persisted port; absent: a free one. */
  port?: number;
  hosts: string[];
  socketPath: string;
  /** Starts a gateway on the port; default a detached `node tool-gateway.js`. */
  spawn?: SpawnGateway;
  logger?: GatewayLogger;
}

/** Reuses the gateway on the persisted port, or starts one; waits until it answers. */
export async function ensureGateway(
  options: EnsureGatewayOptions,
): Promise<{ url: string; port: number; spawned: boolean }> {
  const { hosts, socketPath, logger } = options;
  let port = options.port;
  if (port) {
    const found = await probe(port);
    if (typeof found === 'object') {
      const missing = hosts.filter((h) => !found.gateway.hosts.includes(h));
      // shortcut: a living gateway keeps its hosts; upgrade if runtime networks change while runs are active.
      if (missing.length)
        logger?.warn(
          { port, missing },
          'tool gateway does not listen on every runtime host; it picks them up once it has ended itself',
        );
      return { url: `http://127.0.0.1:${port}`, port, spawned: false };
    }
    if (found === 'taken') {
      logger?.warn(
        { port },
        'tool server port taken, falling back to a random port',
      );
      port = undefined;
    }
  }
  port ??= await freePort();
  await (options.spawn ?? spawnDetached(hosts, socketPath))(port);
  for (const deadline = Date.now() + 10_000; Date.now() < deadline; ) {
    const found = await probe(port);
    if (typeof found === 'object')
      return { url: `http://127.0.0.1:${port}`, port, spawned: true };
    await sleep(50);
  }
  throw new Error(`tool gateway did not start on port ${port}`);
}

const spawnDetached =
  (hosts: string[], socketPath: string): SpawnGateway =>
  (port) =>
    spawnProcess(
      process.execPath,
      [
        fileURLToPath(import.meta.url),
        '--port',
        String(port),
        '--hosts',
        hosts.join(','),
        '--socket',
        socketPath,
      ],
      { detached: true, stdio: 'ignore' },
    ).unref();

if (
  process.argv[1] &&
  import.meta.url === pathToFileURL(process.argv[1]).href
) {
  const { values } = parseArgs({
    options: {
      port: { type: 'string' },
      hosts: { type: 'string', default: '' },
      socket: { type: 'string' },
    },
  });
  if (!values.port || !values.socket) {
    process.stderr.write(
      'usage: tool-gateway --port <n> --socket <path> [--hosts a,b]\n',
    );
    process.exit(2);
  }
  await startToolGateway({
    port: Number(values.port),
    hosts: values.hosts.split(',').filter(Boolean),
    socketPath: values.socket,
    onIdle: () => process.exit(0),
  });
}
